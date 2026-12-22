<?php
declare(strict_types=1);

namespace App\Infrastructure;

use App\Application\{AccessException, AccessPolicy, Input};
use App\Domain\Form\Decimal;
use App\Infrastructure\Persistence\StoredRow;
use PDO;

/**
 * @phpstan-type Charge array{key:string,member:string,name:string,title:string,cents:int,problem:string,version:string,status:string,address:string,description:string}
 */
final readonly class TripInvoiceExport
{
    private const QUERY = '{id,contact_details{id,name,date_of_birth}}';

    public function __construct(private PDO $db, private AccessPolicy $policy, private EasyVereinApi $api) {}

    private function identity(string $name, string $birth): string
    {
        return mb_strtolower(trim((string)preg_replace('/\s+/u', ' ', $name))).'|'.$birth;
    }

    /** @return array{charges:list<Charge>} */
    public function preview(int $trip): array
    {
        $this->authorize($trip);
        $records = EasyVereinData::collection(new EasyVereinReadHttpClient($this->api), 'member/', ['query'=>self::QUERY]);
        return ['charges'=>$this->snapshot($trip,$records)];
    }

    private function authorize(int $trip): void
    {
        $this->policy->admin();
        $this->policy->trip($trip, 'registration.manage', true);
    }

    /** @param list<array<array-key,mixed>> $records
     * @return list<Charge> */
    private function snapshot(int $trip,array $records,?string $only=null): array
    {
        $byId = $byPerson = [];
        foreach ($records as $record) {
            $contact = $record['contact_details'] ?? null;
            if (!is_array($contact) || !is_string($contact['name'] ?? null) || trim($contact['name'])==='') continue;
            $id = EasyVereinData::id($record['id'] ?? null,'member');
            $birth = Input::text($contact['date_of_birth'] ?? '');
            $identity = $this->identity($contact['name'],$birth);
            $byId[$id] = ['address'=>EasyVereinData::id($contact,'contact-details'),'name'=>$contact['name'],'identity'=>$identity];
            if ($birth !== '') $byPerson[$identity][] = $id;
        }
        $ledger = $this->db->prepare('SELECT source_key,invoice_id FROM trip_invoice_exports WHERE trip_id=?');
        $ledger->execute([$trip]);
        $used = [];
        foreach (StoredRow::fetchAll($ledger) as $entry) {
            $used[(string)$entry['source_key']] = (string)($entry['invoice_id'] ?? '?');
        }

        // Preserve the original first participant even if their participation was subsequently cancelled.
        $query = $this->db->prepare("SELECT t.name AS trip_name,t.start_date,r.id,r.managed_booking,r.billing_total,
            p.id AS person,p.name,p.birth_date,p.member_reference,p.external_price,p.sync_status,
            p.external_reference,p.participation_status,p.guest_approval_id FROM registrations r JOIN trips t ON t.id=r.trip_id
            JOIN registration_participants p ON p.registration_id=r.id
            WHERE r.trip_id=? ORDER BY r.id,p.id");
        $query->execute([$trip]);
        $groups = [];
        foreach (StoredRow::fetchAll($query) as $row) {
            $key = 'registration-'.$row['id'];
            if ($only === null || $only === $key) $groups[$key][] = $row;
        }
        $charges = [];
        foreach ($groups as $key=>$rows) {
            $first = $rows[0];
            $confirmed = array_filter($rows,static fn(array $p): bool => $p['participation_status']==='confirmed');
            if (!$confirmed) continue;
            $identity = $this->identity((string)$first['name'],(string)$first['birth_date']);
            $matches = $byPerson[$identity] ?? [];
            $id = (string)($first['member_reference'] ?? (count($matches)===1 ? $matches[0] : ''));
            $recipient = $byId[$id] ?? null;
            $problem = '';
            // A companion's reference points to their host and must never be used as their identity.
            if ($first['guest_approval_id'] !== null || !$recipient ||
                ($first['birth_date'] && $recipient['identity'] !== $identity)) {
                $problem = 'Erster Teilnehmer in easyVerein nicht eindeutig gefunden';
            } elseif ($first['participation_status'] !== 'confirmed') {
                $problem = 'Erster Teilnehmer ist nicht bestätigt';
            }
            $cents = 0;
            if ($first['managed_booking']) {
                foreach ($confirmed as $p) {
                    $price = Decimal::normalize($p['external_price']);
                    if ($price===null || !preg_match('/^[0-9]{1,10}(?:[.][0-9]{1,2})?$/D',$price)
                        || $p['sync_status']!=='synced' || $p['external_reference']===null) {
                        $problem = $problem ?: 'Bestätigten Preis aus easyVerein importieren';
                        break;
                    }
                    $cents += (int)round((float)$price*100);
                }
            } else {
                $cents = (int)round((float)$first['billing_total']*100);
            }
            if ($cents<=0) $problem = $problem ?: 'Kein positiver Betrag – Abrechnung prüfen';
            $charges[] = [
                'key'=>$key, 'member'=>$id, 'name'=>$recipient['name'] ?? (string)$first['name'],
                'address'=>$recipient['address'] ?? '', 'title'=>implode(', ',array_column($confirmed,'name')),
                'description'=>$first['trip_name'].' · '.$first['start_date'].' · FuF-'.$trip.'-'.$first['id'],
                'cents'=>$cents, 'problem'=>$problem, 'status'=>$used[$key] ?? '',
                'version'=>hash('sha256',json_encode([$rows,$id,$recipient],JSON_THROW_ON_ERROR)),
            ];
        }
        return $charges;
    }

    /** @return array{status:string,id?:string} */
    public function create(int $trip,string $key,string $version,string $member): array
    {
        $this->authorize($trip);
        $id = EasyVereinData::id($member,'member');
        $record = (new EasyVereinReadHttpClient($this->api))->get("member/$id/", ['query'=>self::QUERY]);
        if (EasyVereinData::id($record['id'] ?? null,'member')!==$id) throw new AccessException('recipient_changed',409);

        // Reserve before POST. A crash or lost response leaves the entry locked for review.
        $body = $this->policy->writeTrip($trip, 'registration.manage', function () use ($trip,$key,$version,$record): string {
            $this->policy->admin();
            $charge = $this->snapshot($trip,[$record],$key)[0] ?? null;
            if (!$charge || $charge['problem']!=='' || $charge['version']!==$version || $charge['status']!=='') {
                throw new AccessException('invoice_changed',409);
            }
            $reserve = $this->db->prepare('INSERT INTO trip_invoice_exports(trip_id,address,source_key,actor_id,created_at) VALUES(?,?,?,?,?)');
            $reserve->execute([$trip,$charge['address'],$key,$this->policy->actorId(),gmdate(DATE_ATOM)]);
            $price = number_format($charge['cents']/100,2,'.','');
            return json_encode(['related_address'=>(int)$charge['address'],'kind'=>'revenue','is_draft'=>true,
                'date'=>(new \DateTimeImmutable('now', new \DateTimeZone('Europe/Berlin')))->format('Y-m-d'),
                'description'=>$charge['description'],'gross'=>true,'total_price'=>$price,
                'invoice_items'=>[['title'=>$charge['description'],'description'=>$charge['title'],
                    'quantity'=>'1','gross'=>true,'unit_price'=>$price]]], JSON_THROW_ON_ERROR);
        });

        try {
            $response = $this->api->request('POST','https://easyverein.com/api/v3.0/invoice/create-invoice/', $body);
            if (in_array($response->status,[400,401,403,429],true)) {
                return $this->reject($trip,$key,(string)$response->status);
            }
            if (!in_array($response->status,[200,201],true) || !is_string($response->body)) return ['status'=>'unknown'];
            $result = Input::map(json_decode($response->body,true,64,JSON_THROW_ON_ERROR));
            $invoice = EasyVereinData::id($result['id'] ?? null,'invoice');
            if (($result['is_draft'] ?? null)!==true) return ['status'=>'unknown'];
        } catch (\Throwable $e) {
            if ($e instanceof AccessException && $e->error==='provider_rate_limited') return $this->reject($trip,$key,'429');
            return ['status'=>'unknown'];
        }
        $this->db->prepare('UPDATE trip_invoice_exports SET invoice_id=? WHERE trip_id=? AND source_key=?')->execute([$invoice,$trip,$key]);
        return ['status'=>'created','id'=>$invoice];
    }

    /** @return array{status:string} */
    private function reject(int $trip,string $key,string $reason): array
    {
        $this->db->prepare('DELETE FROM trip_invoice_exports WHERE trip_id=? AND source_key=? AND invoice_id IS NULL')->execute([$trip,$key]);
        return ['status'=>$reason];
    }
}

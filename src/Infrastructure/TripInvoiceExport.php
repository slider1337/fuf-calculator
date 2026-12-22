<?php
declare(strict_types=1);

namespace App\Infrastructure;

use App\Application\{AccessException, AccessPolicy, Input};
use App\Domain\Form\Decimal;
use App\Domain\Service\RegistrationBillingService;
use App\Infrastructure\Persistence\StoredRow;
use PDO;

/**
 * @phpstan-type Item array{name:string,cents:int}
 * @phpstan-type Charge array{key:string,member:string,name:string,title:string,items:list<Item>,cents:int,problem:string,version:string,status:string,deletedDraft:string,invoiceNotice:string,address:string,description:string}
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
        $charges = $this->snapshot($trip,$records);
        $ids = array_values(array_filter(array_column($charges,'status'),static fn(string $id): bool => $id!=='' && $id!=='?'));
        foreach (array_chunk($ids,50) as $batch) {
            $states = $this->invoiceStates($batch);
            foreach ($charges as $index=>$charge) {
                $id = $charge['status'];
                if (!in_array($id,$batch,true)) continue;
                $state = $states[$id] ?? 'unknown';
                if ($state==='deleted') {
                    $charges[$index]['deletedDraft'] = $id;
                    $charges[$index]['status'] = '';
                } elseif ($state==='unknown') {
                    $charges[$index]['invoiceNotice'] = 'Löschung nicht bestätigt. Bitte in easyVerein prüfen und Status aktualisieren.';
                }
            }
        }
        return ['charges'=>$charges];
    }

    /**
     * Only a matching draft in the wastebasket proves deletion. Absence, lost
     * access and provider errors must never release the duplicate guard.
     * @param list<string> $ids
     * @return array<int|string,string>
     */
    private function invoiceStates(array $ids): array
    {
        $reader = new EasyVereinReadHttpClient($this->api);
        $states = [];
        try {
            $query = ['id__in'=>implode(',', $ids),'query'=>'{id,is_draft}'];
            foreach (EasyVereinData::collection($reader,'invoice/',$query) as $row) {
                $states[EasyVereinData::id($row['id'] ?? null,'invoice')] = 'active';
            }
            $missing = array_diff($ids,array_keys($states));
            if ($missing) {
                $query['id__in'] = implode(',', $missing);
                foreach (EasyVereinData::collection($reader,'wastebasket/invoice/',$query) as $row) {
                    $id = EasyVereinData::id($row['id'] ?? null,'invoice');
                    if (!in_array($id,$missing,true)) continue;
                    $states[$id] = !isset($states[$id]) && ($row['is_draft'] ?? null)===true ? 'deleted' : 'unknown';
                }
            }
        } catch (AccessException) {
            return [];
        }
        return $states;
    }

    private function authorize(int $trip): void
    {
        $this->policy->admin();
        $this->policy->trip($trip, 'registration.manage', true);
    }

    /**
     * Billing persists each base price followed by its optional spa tax adjustment.
     * Match in participant order so even identical names retain separate prices.
     * @param list<array<string,scalar|null>> $lines
     * @param list<string> $names
     * @return list<Item>
     */
    private function billingItems(array $lines, array $names): array
    {
        $items = [];
        $index = 0;
        foreach ($names as $name) {
            $base = $lines[$index++] ?? null;
            if (!$base || $base['participant_name'] !== $name ||
                !in_array($base['category_type'], ['ADULT','ADULT_DOUBLE','ADULT_MULTI','CHILD'], true)) {
                return [];
            }
            $cents = (int)round((float)$base['price'] * 100);
            $next = $lines[$index] ?? null;
            if ($next && in_array($next['category_type'], [
                RegistrationBillingService::CATEGORY_SPA_TAX,
                RegistrationBillingService::CATEGORY_SPA_TAX_CREDIT,
            ], true)) {
                if ($next['participant_name'] !== $name) return [];
                $cents += (int)round((float)$next['price'] * 100);
                $index++;
            }
            $items[] = ['name'=>$name,'cents'=>$cents];
        }
        return $index === count($lines) ? $items : [];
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
        $billing = $this->db->prepare('SELECT b.registration_id,b.participant_name,b.category_type,b.price
            FROM registration_billing_items b JOIN registrations r ON r.id=b.registration_id
            WHERE r.trip_id=? AND r.managed_booking=0 ORDER BY b.id');
        $billing->execute([$trip]);
        $lines = [];
        foreach (StoredRow::fetchAll($billing) as $line) {
            $lines['registration-'.$line['registration_id']][] = $line;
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
            $names = array_values(array_map(static fn(array $p): string => (string)$p['name'], $confirmed));
            $items = [];
            if ($first['managed_booking']) {
                foreach ($confirmed as $p) {
                    $price = Decimal::normalize($p['external_price']);
                    if ($price===null || !preg_match('/^[0-9]{1,10}(?:[.][0-9]{1,2})?$/D',$price)
                        || $p['sync_status']!=='synced' || $p['external_reference']===null) {
                        $problem = $problem ?: 'Bestätigten Preis aus easyVerein importieren';
                        break;
                    }
                    $items[] = ['name'=>(string)$p['name'],'cents'=>(int)round((float)$price*100)];
                }
            } else {
                $items = $this->billingItems($lines[$key] ?? [], $names);
            }
            $cents = array_sum(array_column($items,'cents'));
            if (count($items)!==count($names) || (!$first['managed_booking'] && $cents!==(int)round((float)$first['billing_total']*100))) {
                $problem = $problem ?: 'Einzelpreise fehlen oder passen nicht zur Abrechnung. Bitte neu berechnen.';
                $items = [];
                $cents = 0;
            }
            if ($cents<=0) $problem = $problem ?: 'Kein positiver Betrag – Abrechnung prüfen';
            $charges[] = [
                'key'=>$key, 'member'=>$id, 'name'=>$recipient['name'] ?? (string)$first['name'],
                'address'=>$recipient['address'] ?? '', 'title'=>implode(', ',$names),'items'=>$items,
                'description'=>$first['trip_name'].' · '.$first['start_date'].' · FuF-'.$trip.'-'.$first['id'],
                'cents'=>$cents, 'problem'=>$problem, 'status'=>$used[$key] ?? '', 'deletedDraft'=>'', 'invoiceNotice'=>'',
                'version'=>hash('sha256',json_encode([$rows,$id,$recipient,$items,$used[$key] ?? ''],JSON_THROW_ON_ERROR)),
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

        $previous = $this->db->prepare('SELECT invoice_id FROM trip_invoice_exports WHERE trip_id=? AND source_key=?');
        $previous->execute([$trip,$key]);
        $old = $previous->fetchColumn();
        if ($old!==false && (!is_string($old) || ($this->invoiceStates([$old])[$old] ?? '')!=='deleted')) {
            throw new AccessException('invoice_changed',409);
        }
        $replacement = $old===false ? '' : $old;

        // Reserve before POST. A crash or lost response leaves the entry locked for review.
        $body = $this->policy->writeTrip($trip, 'registration.manage', function () use ($trip,$key,$version,$record,$replacement): string {
            $this->policy->admin();
            $charge = $this->snapshot($trip,[$record],$key)[0] ?? null;
            if (!$charge || $charge['problem']!=='' || $charge['version']!==$version || $charge['status']!==$replacement) {
                throw new AccessException('invoice_changed',409);
            }
            if ($replacement!=='') {
                $remove = $this->db->prepare('DELETE FROM trip_invoice_exports WHERE trip_id=? AND source_key=? AND invoice_id=?');
                $remove->execute([$trip,$key,$replacement]);
                if ($remove->rowCount()!==1) throw new AccessException('invoice_changed',409);
            }
            $reserve = $this->db->prepare('INSERT INTO trip_invoice_exports(trip_id,address,source_key,actor_id,created_at) VALUES(?,?,?,?,?)');
            $reserve->execute([$trip,$charge['address'],$key,$this->policy->actorId(),gmdate(DATE_ATOM)]);
            $price = number_format($charge['cents']/100,2,'.','');
            return json_encode(['related_address'=>(int)$charge['address'],'kind'=>'revenue','is_draft'=>true,
                'date'=>(new \DateTimeImmutable('now', new \DateTimeZone('Europe/Berlin')))->format('Y-m-d'),
                'description'=>$charge['description'],'gross'=>true,'total_price'=>$price,
                'invoice_items'=>array_map(static fn(array $item): array => [
                    'title'=>$item['name'],'description'=>$charge['description'],
                    'quantity'=>'1','gross'=>true,'unit_price'=>number_format($item['cents']/100,2,'.',''),
                ], $charge['items'])], JSON_THROW_ON_ERROR);
        });

        try {
            $response = $this->api->request('POST','https://easyverein.com/api/v3.0/invoice/create-invoice/', $body);
            if (in_array($response->status,[400,401,403,429],true)) {
                return $this->reject($trip,$key,$replacement,(string)$response->status);
            }
            if (!in_array($response->status,[200,201],true) || !is_string($response->body)) return ['status'=>'unknown'];
            $result = Input::map(json_decode($response->body,true,64,JSON_THROW_ON_ERROR));
            $invoice = EasyVereinData::id($result['id'] ?? null,'invoice');
            if (($result['is_draft'] ?? null)!==true) return ['status'=>'unknown'];
        } catch (\Throwable $e) {
            if ($e instanceof AccessException && $e->error==='provider_rate_limited') return $this->reject($trip,$key,$replacement,'429');
            return ['status'=>'unknown'];
        }
        $this->db->prepare('UPDATE trip_invoice_exports SET invoice_id=? WHERE trip_id=? AND source_key=?')->execute([$invoice,$trip,$key]);
        return ['status'=>'created','id'=>$invoice];
    }

    /** @return array{status:string} */
    private function reject(int $trip,string $key,string $replacement,string $reason): array
    {
        if ($replacement==='') {
            $this->db->prepare('DELETE FROM trip_invoice_exports WHERE trip_id=? AND source_key=? AND invoice_id IS NULL')->execute([$trip,$key]);
        } else {
            $this->db->prepare('UPDATE trip_invoice_exports SET invoice_id=? WHERE trip_id=? AND source_key=? AND invoice_id IS NULL')
                ->execute([$replacement,$trip,$key]);
        }
        return ['status'=>$reason];
    }
}

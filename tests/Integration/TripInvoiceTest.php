<?php
declare(strict_types=1);

namespace Tests\Integration;

use App\Application\AccessPolicy;
use App\Infrastructure\{EasyVereinApi,EasyVereinResponse,EasyVereinTokenStore,TripInvoiceExport};

final class TripInvoiceTest extends ApiTestCase
{
    private array $members = [
        ['id'=>7,'contact_details'=>['id'=>71,'name'=>'Max Test','date_of_birth'=>'1985-03-07']],
        ['id'=>8,'contact_details'=>['id'=>81,'name'=>'Lisa Test','date_of_birth'=>'2015-04-08']],
    ];
    private array $posts = [];
    private int $status = 200;
    private string $path;
    private \PDO $db;

    protected function setUp(): void
    {
        parent::setUp();
        $container = $this->app->getContainer();
        $this->db = $container->get(\PDO::class);
        $api = new EasyVereinApi(new EasyVereinTokenStore(getenv('DB_PATH').'.token','fake'),null,
            function ($method,$url,$token,$body) {
                if ($method==='GET') {
                    $data = str_contains($url,'/member/7/') ? $this->members[0] : ['results'=>$this->members,'next'=>null];
                    return new EasyVereinResponse(200,json_encode($data));
                }
                $this->posts[] = [ $url,json_decode($body,true) ];
                return new EasyVereinResponse($this->status,'{"id":91,"is_draft":true}');
            });
        $container->set(TripInvoiceExport::class,new TripInvoiceExport($this->db,$container->get(AccessPolicy::class),$api));
        $trip = json_decode((string)$this->dispatch('POST','/api/trips',$this->validTripPayload())->getBody(),true)['id'];
        $this->path = "/api/trips/$trip/invoices";
        $r = $this->dispatch('POST',"/api/trips/$trip/registrations",['roomCategory'=>'3-Bettzimmer','participants'=>[
            ['name'=>'Max Test','birthDate'=>'1985-03-07'],['name'=>'Lisa Test','birthDate'=>'2015-04-08']]]);
        self::assertSame(201,$r->getStatusCode());
    }

    protected function tearDown(): void
    {
        @unlink(getenv('DB_PATH').'.token.lock');
        parent::tearDown();
    }

    private function preview(): array
    {
        $r = $this->dispatch('GET',$this->path);
        self::assertSame(200,$r->getStatusCode(),(string)$r->getBody());
        return json_decode((string)$r->getBody(),true)['charges'][0];
    }

    public function testFirstParticipantOnlyAndNoReplay(): void
    {
        $row = $this->preview();
        self::assertSame('7',$row['member']);
        $row['member']='8';
        $row['cents']=1;
        $r = $this->dispatch('POST',$this->path,$row);
        self::assertSame(200,$r->getStatusCode(),(string)$r->getBody());
        self::assertSame(409,$this->dispatch('POST',$this->path,$row)->getStatusCode());
        self::assertCount(1,$this->posts);
        [$url,$payload]=$this->posts[0];
        self::assertStringEndsWith('/invoice/create-invoice/',$url);
        self::assertSame(71,$payload['related_address']);
        self::assertTrue($payload['is_draft']);
        self::assertSame(['Max Test','Lisa Test'],array_column($payload['invoice_items'],'title'));
        self::assertSame(['1','1'],array_column($payload['invoice_items'],'quantity'));
        self::assertSame($row['items'],array_map(static fn($item)=>[
            'name'=>$item['title'],'cents'=>(int)round(100*$item['unit_price'])
        ],$payload['invoice_items']));
        self::assertSame('91',$this->preview()['status']);
        self::assertSame($this->preview()['cents'],(int)round(100*$payload['total_price']));
    }

    public function testMissingOrAmbiguousFirstNeverFallsBackToSecond(): void
    {
        $max = array_shift($this->members);
        foreach ([[$this->members[0]],[$max,['id'=>12]+$max]] as $list) {
            $this->members=$list;
            $row=$this->preview();
            self::assertNotEmpty($row['problem']);
            self::assertSame(409,$this->dispatch('POST',$this->path,$row)->getStatusCode());
        }
        self::assertSame([],$this->posts);
    }

    public function testStaleAndUnclearResults(): void
    {
        $row=$this->preview();
        $this->db->exec('UPDATE registrations SET billing_total=123.45');
        self::assertSame(409,$this->dispatch('POST',$this->path,$row)->getStatusCode());
        self::assertNotEmpty($this->preview()['problem']);
        $this->db->exec('UPDATE registrations SET billing_total=(SELECT SUM(price) FROM registration_billing_items)');
        $this->status=400;
        $this->dispatch('POST',$this->path,$this->preview());
        self::assertSame('',$this->preview()['status']);
        $this->status=503;
        $this->dispatch('POST',$this->path,$this->preview());
        self::assertSame('?',$this->preview()['status']);
        self::assertCount(2,$this->posts);
    }

    public function testImportedPricesAndCancelledFirst(): void
    {
        $this->db->exec("UPDATE registrations SET managed_booking=1;
            UPDATE registration_participants SET external_price='23.45',external_reference=id,sync_status='synced'");
        $row=$this->preview();
        self::assertSame(4690,$row['cents']);
        $this->dispatch('POST',$this->path,$row);
        self::assertSame(['23.45','23.45'],array_column($this->posts[0][1]['invoice_items'],'unit_price'));
        $this->db->exec("UPDATE registration_participants SET participation_status='cancelled' WHERE name='Max Test'");
        self::assertNotEmpty($this->preview()['problem']);
    }

    public function testTaxCorrectionsStayWithEachPersonAndChangedSplitInvalidatesPreview(): void
    {
        $this->db->exec("UPDATE registrations SET billing_total=150;
            DELETE FROM registration_billing_items;
            INSERT INTO registration_billing_items(registration_id,participant_name,category_type,price) VALUES
            (1,'Max Test','ADULT_MULTI',100),(1,'Max Test','SPA_TAX_CREDIT',-2),
            (1,'Lisa Test','CHILD',50),(1,'Lisa Test','SPA_TAX',2)");
        $row=$this->preview();
        self::assertSame([9800,5200],array_column($row['items'],'cents'));
        $this->db->exec("UPDATE registration_billing_items SET price=price*2 WHERE category_type LIKE 'SPA_TAX%'");
        self::assertSame(409,$this->dispatch('POST',$this->path,$row)->getStatusCode());
        self::assertSame([],$this->posts);
        $this->dispatch('POST',$this->path,$this->preview());
        self::assertSame(['96.00','54.00'],array_column($this->posts[0][1]['invoice_items'],'unit_price'));
    }
}

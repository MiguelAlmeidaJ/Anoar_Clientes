<?php
namespace Tests\Feature;

use App\Models\User;
use App\Services\Asaas;
use App\Services\AsaasBilling;
use App\Services\AsaasCustomer;
use App\Services\AsaasEvents;
use App\Services\BrazilianDocument;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

class AsaasIntegrationTest extends TestCase
{
    use RefreshDatabase;
    private int $client;
    private int $entry;
    private string $env = 'sandbox';
    private array $payment;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(now()->setDate(2026, 12, 16)->setTime(15, 0));
        config(['asaas.enabled'=>true,'asaas.environment'=>'sandbox','asaas.key'=>'fake-test-key','asaas.webhook_token'=>'fake-webhook-token']);
        Http::preventStrayRequests();
        $this->client = DB::table('clients')->insertGetId(['company'=>'Cliente teste','contact_name'=>'Teste','document'=>'529.982.247-25','email'=>'teste@example.test','status'=>'active','created_at'=>now(),'updated_at'=>now()]);
        $this->entry = DB::table('receivables')->insertGetId(['client_id'=>$this->client,'description'=>'Hospedagem','amount'=>'100.00','due_at'=>'2026-12-20','status'=>'pending','created_at'=>now(),'updated_at'=>now()]);
        $this->payment = ['id'=>'pay_test','customer'=>'cus_test','externalReference'=>'anoar-test','billingType'=>'PIX','value'=>100,'netValue'=>98.50,'dueDate'=>'2026-12-20','status'=>'PENDING','invoiceUrl'=>'https://sandbox.asaas.com/i/test','deleted'=>false];
    }

    private function production(): void
    {
        $this->env = 'production';
        config(['asaas.environment'=>'production','asaas.production_authorized'=>true]);
        $this->payment['invoiceUrl'] = 'https://www.asaas.com/i/test';
    }
    private function linked(): void
    {
        DB::table('receivables')->where('id',$this->entry)->update(['asaas_environment'=>$this->env,'asaas_state'=>'linked','asaas_reference'=>'anoar-test','asaas_payment_id'=>'pay_test','asaas_customer_id'=>'cus_test']);
    }
    private function fake(): void
    {
        Http::swap(new \Illuminate\Http\Client\Factory());
        Http::preventStrayRequests();
        Http::fake(fn () => Http::response($this->payment));
    }
    private function refreshPayment(): void
    {
        app(AsaasBilling::class)->refresh($this->entry);
    }
    private function admin(): User
    {
        return User::create(['name'=>'Admin','email'=>'admin@example.test','password'=>'test-password-123']);
    }
    private function event(string $id = 'evt_test', string $event = 'PAYMENT_RECEIVED'): array
    {
        return ['id'=>$id,'event'=>$event,'payment'=>['id'=>'pay_test','value'=>99999,'status'=>'RECEIVED']];
    }

    public function test_reuses_customer_by_valid_document_and_keeps_environment_link(): void
    {
        Http::fake(['*customers*'=>Http::response(['data'=>[['id'=>'cus_test','cpfCnpj'=>'52998224725']],'hasMore'=>false])]);
        $this->assertSame('cus_test',app(AsaasCustomer::class)->resolve($this->client));
        $this->assertSame('cus_test',app(AsaasCustomer::class)->resolve($this->client));
        Http::assertNotSent(fn($r)=>$r->method()==='POST');
        $this->assertDatabaseHas('asaas_customers',['client_id'=>$this->client,'environment'=>'sandbox','customer_id'=>'cus_test']);
    }

    public static function billingTypes(): array {return [['PIX'], ['BOLETO'], ['CREDIT_CARD'], ['UNDEFINED']];}
    #[DataProvider('billingTypes')]
    public function test_creates_missing_customer_and_charge_without_manual_id(string $billingType): void
    {
        $this->payment['billingType']=$billingType;
        $customerPosts = 0; $paymentPosts = 0;
        Http::fake(function($r) use (&$customerPosts,&$paymentPosts) {
            if(str_contains($r->url(),'customers')) {
                if($r->method()==='POST') {$customerPosts++;return Http::response(['id'=>'cus_test','cpfCnpj'=>'52998224725']);}
                return Http::response(['data'=>[],'hasMore'=>false]);
            }
            if($r->method()==='POST') {
                $paymentPosts++;$this->payment['externalReference']=$r['externalReference'];
                return Http::response($this->payment);
            }
            return Http::response(['data'=>[$this->payment],'hasMore'=>false]);
        });
        $this->actingAs($this->admin())->post('/financeiro/asaas/'.$this->entry.'/criar',['billing_type'=>$billingType])->assertSessionHasNoErrors();
        $this->assertSame(1,$customerPosts);$this->assertSame(1,$paymentPosts);
        $this->assertDatabaseHas('receivables',['id'=>$this->entry,'status'=>'pending','asaas_payment_id'=>'pay_test','asaas_state'=>'linked','asaas_fee'=>'1.5']);
        try {app(AsaasBilling::class)->create($this->entry,'PIX');$this->fail('Duplicata permitida');} catch(RuntimeException) {}
        $this->assertSame(1,$paymentPosts);
    }

    public static function invalidDocuments(): array
    {
        return [[''],['111.111.111-11'],['52998224724'],['123'],['11222333000180']];
    }
    #[DataProvider('invalidDocuments')]
    public function test_invalid_document_never_contacts_api(string $document): void
    {
        DB::table('clients')->where('id',$this->client)->update(['document'=>$document]);
        try {app(AsaasCustomer::class)->resolve($this->client);$this->fail('Documento inválido aceito');} catch(RuntimeException) {}
        Http::assertNothingSent();
    }
    public function test_cnpj_check_digits(): void
    {
        $this->assertSame('11222333000181',BrazilianDocument::normalize('11.222.333/0001-81'));
    }
    public function test_ambiguous_customer_is_not_chosen_or_created(): void
    {
        Http::fake(fn()=>Http::response(['data'=>[['id'=>'cus_a'],['id'=>'cus_b']],'hasMore'=>false]));
        try {app(AsaasCustomer::class)->resolve($this->client);$this->fail('Ambiguidade aceita');} catch(RuntimeException $e) {$this->assertStringContainsString('ambígua',$e->getMessage());}
        Http::assertNotSent(fn($r)=>$r->method()==='POST');
    }
    public function test_customer_timeout_is_recovered_by_lookup_without_second_post(): void
    {
        $exists = false; $posts = 0;
        Http::fake(function($r) use (&$exists,&$posts) {
            if($r->method()==='POST') {$posts++;$exists=true;throw new ConnectionException('timeout');}
            return Http::response(['data'=>$exists?[['id'=>'cus_test','cpfCnpj'=>'52998224725']]:[],'hasMore'=>false]);
        });
        try {app(AsaasCustomer::class)->resolve($this->client);} catch(\Throwable) {}
        $this->assertSame('cus_test',app(AsaasCustomer::class)->resolve($this->client));
        $this->assertSame(1,$posts);
    }
    public function test_payment_timeout_keeps_reference_and_never_reissues_even_if_lookup_empty(): void
    {
        $paymentPosts=0;
        Http::fake(function($r) use (&$paymentPosts) {
            if(str_contains($r->url(),'customers'))return Http::response(['data'=>[['id'=>'cus_test','cpfCnpj'=>'52998224725']],'hasMore'=>false]);
            if($r->method()==='POST') {$paymentPosts++;$this->payment['externalReference']=$r['externalReference'];throw new ConnectionException('timeout');}
            return Http::response(['data'=>[],'hasMore'=>false]);
        });
        try {app(AsaasBilling::class)->create($this->entry,'BOLETO');}catch(RuntimeException){}
        $ref=DB::table('receivables')->find($this->entry)->asaas_reference;
        $this->assertNotEmpty($ref);
        try {$this->refreshPayment();}catch(RuntimeException){}
        try {app(AsaasBilling::class)->create($this->entry,'BOLETO');}catch(RuntimeException){}
        $this->assertDatabaseHas('receivables',['id'=>$this->entry,'asaas_reference'=>$ref,'asaas_state'=>'uncertain','status'=>'pending']);
        $this->assertSame(1,$paymentPosts);
        Http::swap(new \Illuminate\Http\Client\Factory());
        Http::preventStrayRequests();
        Http::fake(fn()=>Http::response(['data'=>[$this->payment],'hasMore'=>false]));
        $this->refreshPayment();
        $this->assertDatabaseHas('receivables',['id'=>$this->entry,'asaas_state'=>'linked','asaas_payment_id'=>'pay_test']);
    }

    public function test_webhook_authentication_persistence_and_duplicate_envelope(): void
    {
        $this->postJson('/webhooks/asaas',$this->event())->assertUnauthorized();
        $this->withHeader('asaas-access-token','wrong')->postJson('/webhooks/asaas',$this->event())->assertUnauthorized();
        $this->withHeader('asaas-access-token','fake-webhook-token')->postJson('/webhooks/asaas',$this->event())->assertOk();
        $this->postJson('/webhooks/asaas',$this->event())->assertOk();
        $this->assertDatabaseCount('asaas_events',1);
        $payload=json_decode(DB::table('asaas_events')->first()->payload,true);
        $this->assertArrayNotHasKey('value',$payload['payment']);
        $this->postJson('/webhooks/asaas',$this->event(event:'PAYMENT_DELETED'))->assertConflict();
        Http::assertNothingSent();
    }
    public function test_duplicate_and_out_of_order_events_use_api_and_only_settle_once(): void
    {
        $this->production();$this->linked();
        $this->payment+=['paymentDate'=>'2026-12-16','creditDate'=>'2026-12-16'];$this->payment['status']='RECEIVED';$this->fake();
        foreach(['evt_1'=>'PAYMENT_RECEIVED','evt_2'=>'PAYMENT_CREATED'] as $id=>$event) {
            $this->withHeader('asaas-access-token','fake-webhook-token')->postJson('/webhooks/asaas',$this->event($id,$event))->assertOk();
        }
        $this->artisan('asaas:process-events')->assertExitCode(0);
        $this->artisan('asaas:process-events')->assertExitCode(0);
        $this->assertDatabaseHas('receivables',['id'=>$this->entry,'status'=>'paid','paid_at'=>'2026-12-16','asaas_net_amount'=>'98.5']);
        $this->assertDatabaseCount('asaas_financial_audits',1);
        $this->assertSame(2,DB::table('asaas_events')->where('status','done')->count());
    }
    public function test_failed_event_can_be_retried_without_losing_history(): void
    {
        $this->linked();Http::fake(fn()=>Http::response([],503));
        $this->withHeader('asaas-access-token','fake-webhook-token')->postJson('/webhooks/asaas',$this->event())->assertOk();
        $id=DB::table('asaas_events')->value('id');
        $this->assertFalse(app(AsaasEvents::class)->process($id));
        $this->assertDatabaseHas('asaas_events',['id'=>$id,'status'=>'failed','attempts'=>1]);
        $this->fake();$this->assertTrue(app(AsaasEvents::class)->process($id));
        $this->assertDatabaseHas('asaas_events',['id'=>$id,'status'=>'done','attempts'=>2]);
    }
    public function test_sandbox_receipt_never_counts_real_money(): void
    {
        $this->linked();$this->payment['status']='RECEIVED';$this->payment['paymentDate']='2026-12-16';$this->fake();
        $this->refreshPayment();
        $this->assertDatabaseHas('receivables',['id'=>$this->entry,'status'=>'pending','paid_at'=>null,'asaas_status'=>'RECEIVED']);
        $this->assertDatabaseCount('asaas_financial_audits',0);
    }
    public function test_confirmed_is_not_available_cash(): void
    {
        $this->production();$this->linked();$this->payment['status']='CONFIRMED';$this->fake();$this->refreshPayment();
        $this->assertDatabaseHas('receivables',['id'=>$this->entry,'status'=>'pending','paid_at'=>null]);
    }
    public function test_environment_isolation_and_production_gate(): void
    {
        config(['asaas.environment'=>'production']);
        $this->assertFalse(app(Asaas::class)->enabled());
        $this->linked();config(['asaas.environment'=>'sandbox']);$this->production();
        try {$this->refreshPayment();$this->fail('Ambiente incorreto aceito');}catch(RuntimeException){}
        Http::assertNothingSent();
    }
    public function test_customer_ids_are_separate_for_each_environment(): void
    {
        Http::fake(fn()=>Http::response(['data'=>[['id'=>config('asaas.environment')==='sandbox'?'cus_sandbox':'cus_production','cpfCnpj'=>'52998224725']],'hasMore'=>false]));
        $this->assertSame('cus_sandbox',app(AsaasCustomer::class)->resolve($this->client));
        $this->production();$this->assertSame('cus_production',app(AsaasCustomer::class)->resolve($this->client));
        $this->assertDatabaseCount('asaas_customers',2);
    }
    public function test_manual_receipt_without_asaas_works_when_disabled_and_cannot_repeat(): void
    {
        config(['asaas.enabled'=>false]);$this->actingAs($this->admin());
        $url='/financeiro/receivables/'.$this->entry.'/pagar';
        $this->post($url,['paid_at'=>'2026-12-16','method'=>'pix'])->assertSessionHasNoErrors();
        $this->post($url,['paid_at'=>'2026-12-16','method'=>'cash'])->assertSessionHasErrors('finance');
        $this->assertDatabaseHas('receivables',['id'=>$this->entry,'status'=>'paid','method'=>'pix']);Http::assertNothingSent();
    }
    public function test_external_manual_receipt_and_undo_are_synced_with_official_api(): void
    {
        $this->production();$this->linked();$posts=[];
        Http::fake(function($r) use (&$posts) {
            if($r->method()==='POST') {
                $posts[]=$r->url();
                if(str_ends_with($r->url(),'/receiveInCash')) {
                    $this->assertFalse($r['notifyCustomer']);$this->assertEquals(100,$r['value']);
                    $this->payment['billingType']='RECEIVED_IN_CASH';$this->payment['status']='RECEIVED';$this->payment['paymentDate']=$r['paymentDate'];
                } else {$this->payment['billingType']='PIX';$this->payment['status']='PENDING';unset($this->payment['paymentDate']);}
            }
            return Http::response($this->payment);
        });
        $this->actingAs($this->admin())->post('/financeiro/receivables/'.$this->entry.'/pagar',['paid_at'=>'2026-12-16','method'=>'transfer'])->assertSessionHasNoErrors();
        $this->assertDatabaseHas('receivables',['id'=>$this->entry,'status'=>'paid','method'=>'transfer','settlement_source'=>'manual_asaas']);
        $this->post('/financeiro/asaas/'.$this->entry.'/desfazer-baixa')->assertSessionHasNoErrors();
        $this->assertDatabaseHas('receivables',['id'=>$this->entry,'status'=>'pending','paid_at'=>null]);
        $this->assertCount(2,$posts);$this->assertDatabaseCount('asaas_financial_audits',2);
    }
    public function test_manual_timeout_reconciles_but_never_posts_again(): void
    {
        $this->production();$this->linked();$posts=0;
        Http::fake(function($r) use (&$posts) {
            if($r->method()==='POST') {$posts++;$this->payment['billingType']='RECEIVED_IN_CASH';$this->payment['status']='RECEIVED';$this->payment['paymentDate']='2026-12-16';throw new ConnectionException('timeout');}
            return Http::response($this->payment);
        });
        try {app(AsaasBilling::class)->operate($this->entry,'receive',['paid_at'=>'2026-12-16','method'=>'pix']);}catch(RuntimeException){}
        $this->assertDatabaseHas('receivables',['id'=>$this->entry,'status'=>'pending','asaas_state'=>'uncertain']);
        $this->refreshPayment();
        try {app(AsaasBilling::class)->operate($this->entry,'receive',['paid_at'=>'2026-12-16','method'=>'pix']);}catch(RuntimeException){}
        $this->assertSame(1,$posts);$this->assertDatabaseHas('receivables',['id'=>$this->entry,'status'=>'paid','method'=>'pix']);
    }
    public function test_linked_receipt_is_blocked_if_integration_disabled(): void
    {
        $this->linked();config(['asaas.enabled'=>false]);
        $this->actingAs($this->admin())->post('/financeiro/receivables/'.$this->entry.'/pagar',['paid_at'=>'2026-12-16','method'=>'pix'])->assertSessionHasErrors('finance');
        $this->assertDatabaseHas('receivables',['id'=>$this->entry,'status'=>'pending']);Http::assertNothingSent();
    }
    public function test_cancel_and_restore_follow_current_api_state(): void
    {
        $this->production();$this->linked();
        Http::fake(function($r) {if($r->method()==='DELETE')$this->payment['deleted']=true;return Http::response($this->payment);});
        app(AsaasBilling::class)->operate($this->entry,'cancel');
        $this->assertDatabaseHas('receivables',['id'=>$this->entry,'status'=>'cancelled']);
        $this->payment['deleted']=false;$this->refreshPayment();
        $this->assertDatabaseHas('receivables',['id'=>$this->entry,'status'=>'pending']);
    }
    public static function reversalStates(): array
    {
        return [['REFUNDED','refunded'],['REFUND_REQUESTED','review'],['REFUND_IN_PROGRESS','review'],['CHARGEBACK_REQUESTED','review'],['CHARGEBACK_DISPUTE','review'],['AWAITING_CHARGEBACK_REVERSAL','review']];
    }
    #[DataProvider('reversalStates')]
    public function test_reversals_do_not_keep_real_receipt_counted(string $remote,string $local): void
    {
        $this->production();$this->linked();$this->payment['status']='RECEIVED';$this->payment['paymentDate']='2026-12-16';$this->fake();$this->refreshPayment();
        $this->payment['status']=$remote;$this->refreshPayment();
        $this->assertDatabaseHas('receivables',['id'=>$this->entry,'status'=>$local,'paid_at'=>null]);
        $this->assertDatabaseCount('asaas_financial_audits',2);
    }
    public function test_partial_refund_requires_review(): void
    {
        $this->production();$this->linked();$this->payment['status']='RECEIVED';$this->payment['paymentDate']='2026-12-16';$this->fake();$this->refreshPayment();
        $this->payment['refunds']=[['status'=>'DONE','value'=>10]];$this->refreshPayment();
        $this->assertDatabaseHas('receivables',['id'=>$this->entry,'status'=>'review','asaas_state'=>'review','paid_at'=>null]);
    }
    public function test_value_or_identity_divergence_cannot_settle(): void
    {
        $this->production();$this->linked();$this->payment['value']=101;$this->payment['status']='RECEIVED';$this->payment['paymentDate']='2026-12-16';$this->fake();$this->refreshPayment();
        $this->assertDatabaseHas('receivables',['id'=>$this->entry,'status'=>'pending','amount'=>'100','asaas_state'=>'review']);
        $this->payment['customer']='cus_other';$this->expectException(RuntimeException::class);$this->refreshPayment();
    }
    public function test_csrf_exemption_is_only_webhook(): void
    {
        // Laravel ignora CSRF em testes: forçar ambiente local durante esta requisição.
        $this->app['env']='local';
        $this->withHeader('asaas-access-token','fake-webhook-token')->postJson('/webhooks/asaas',$this->event())->assertOk();
        $this->post('/login',['email'=>'test@example.test','password'=>'fake'])->assertStatus(419);
    }
    public function test_finance_is_authenticated_and_customer_id_not_required(): void
    {
        $this->post('/financeiro/asaas/'.$this->entry.'/criar',['billing_type'=>'PIX'])->assertRedirect('/login');
        $this->actingAs($this->admin())->get('/financeiro')->assertOk();
    }

    public function test_external_receipt_status_enum_is_supported(): void
    {
        $this->production();$this->linked();$this->payment['status']='RECEIVED_IN_CASH';
        $this->payment['paymentDate']='2026-12-16';$this->fake();$this->refreshPayment();
        $this->assertDatabaseHas('receivables',['id'=>$this->entry,'status'=>'paid','settlement_source'=>'manual_asaas','asaas_status'=>'RECEIVED_IN_CASH']);
        Http::swap(new \Illuminate\Http\Client\Factory());
        Http::fake(function($r) {
            if($r->method()==='POST')$this->payment['status']='PENDING';
            return Http::response($this->payment);
        });
        app(AsaasBilling::class)->operate($this->entry,'undo');
        $this->assertDatabaseHas('receivables',['id'=>$this->entry,'status'=>'pending','paid_at'=>null]);
    }
    public function test_dispute_reversal_restores_receipt_from_current_api(): void
    {
        $this->production();$this->linked();$this->payment['status']='CHARGEBACK_DISPUTE';
        $this->payment['chargeback']=['status'=>'IN_DISPUTE'];$this->fake();$this->refreshPayment();
        $this->assertDatabaseHas('receivables',['id'=>$this->entry,'status'=>'review']);
        $this->payment['chargeback']['status']='REVERSED';$this->payment['status']='RECEIVED';$this->payment['paymentDate']='2026-12-16';
        $this->refreshPayment();$this->assertDatabaseHas('receivables',['id'=>$this->entry,'status'=>'paid']);
    }
    public function test_unknown_event_is_stored_and_ignored(): void
    {
        $this->withHeader('asaas-access-token','fake-webhook-token')->postJson('/webhooks/asaas',$this->event(event:'PAYMENT_NEW_FUTURE_EVENT'))->assertOk();
        $this->assertDatabaseHas('asaas_events',['event'=>'PAYMENT_NEW_FUTURE_EVENT','status'=>'ignored']);Http::assertNothingSent();
    }
    public function test_different_local_clients_cannot_create_same_document_twice(): void
    {
        Http::fake(fn()=>Http::response(['data'=>[['id'=>'cus_test','cpfCnpj'=>'52998224725']],'hasMore'=>false]));
        app(AsaasCustomer::class)->resolve($this->client);
        $other=DB::table('clients')->insertGetId(['company'=>'Duplicado','contact_name'=>'Teste','document'=>'52998224725','status'=>'active']);
        $this->expectException(RuntimeException::class);app(AsaasCustomer::class)->resolve($other);
    }
    public function test_mutation_with_unconfirmed_outcome_cannot_be_reposted(): void
    {
        $this->production();$this->linked();$posts=0;
        Http::fake(function($r) use (&$posts) {
            if($r->method()==='POST') {$posts++;throw new ConnectionException('timeout');}
            return Http::response($this->payment);
        });
        for($i=0;$i<2;$i++) {
            try {app(AsaasBilling::class)->operate($this->entry,'receive',['paid_at'=>'2026-12-16','method'=>'cash']);} catch(RuntimeException) {}
        }
        $this->assertSame(1,$posts);$this->assertDatabaseHas('receivables',['id'=>$this->entry,'status'=>'pending','asaas_operation'=>'receive','asaas_state'=>'uncertain']);
    }
    public function test_sandbox_linked_external_receipt_is_only_simulated(): void
    {
        $this->linked();
        Http::fake(function($r) {
            if($r->method()==='POST') {$this->payment['status']='RECEIVED_IN_CASH';$this->payment['paymentDate']='2026-12-16';}
            return Http::response($this->payment);
        });
        $this->actingAs($this->admin())->post('/financeiro/receivables/'.$this->entry.'/pagar',['paid_at'=>'2026-12-16','method'=>'cash'])->assertSessionHasNoErrors();
        $this->assertDatabaseHas('receivables',['id'=>$this->entry,'status'=>'pending','paid_at'=>null,'asaas_status'=>'RECEIVED_IN_CASH']);
    }

    public function test_second_creation_is_blocked_while_first_post_is_in_flight(): void
    {
        $posts=0;$secondBlocked=false;
        Http::fake(function($r) use (&$posts,&$secondBlocked) {
            if(str_contains($r->url(),'customers'))return Http::response(['data'=>[['id'=>'cus_test','cpfCnpj'=>'52998224725']],'hasMore'=>false]);
            if($r->method()==='POST') {
                $posts++;
                try {app(AsaasBilling::class)->create($this->entry,'PIX');}catch(RuntimeException) {$secondBlocked=true;}
                $this->payment['externalReference']=$r['externalReference'];return Http::response($this->payment);
            }
            return Http::response(['data'=>[$this->payment],'hasMore'=>false]);
        });
        app(AsaasBilling::class)->create($this->entry,'PIX');
        $this->assertTrue($secondBlocked);$this->assertSame(1,$posts);
        $this->assertDatabaseHas('receivables',['id'=>$this->entry,'asaas_state'=>'linked']);
    }
    public function test_manual_existing_payment_is_not_overwritten_by_remote_receipt(): void
    {
        $this->production();$this->linked();
        DB::table('receivables')->where('id',$this->entry)->update(['status'=>'paid','paid_at'=>'2026-12-10','method'=>'cash']);
        $this->payment['status']='RECEIVED';$this->payment['paymentDate']='2026-12-16';$this->fake();$this->refreshPayment();
        $this->assertDatabaseHas('receivables',['id'=>$this->entry,'status'=>'paid','paid_at'=>'2026-12-10','method'=>'cash','asaas_state'=>'review']);
        $this->assertDatabaseCount('asaas_financial_audits',0);
    }
}

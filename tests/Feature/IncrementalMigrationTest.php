<?php
namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class IncrementalMigrationTest extends TestCase
{
    public function test_existing_clients_paid_receivables_and_expenses_are_preserved(): void
    {
        if (config('database.default') === 'mysql') {
            // Este teste destrutivo só aceita o banco explicitamente reservado à suíte.
            $this->assertSame('anoar_test', DB::connection()->getDatabaseName());
            Schema::dropAllTables();
        } else {
            config(['database.default'=>'sqlite','database.connections.sqlite.database'=>':memory:']);
            DB::purge('sqlite');
        }
        $paths=glob(database_path('migrations/*.php'));
        foreach($paths as $path) {
            if(!str_contains($path,'complete_asaas')) (require $path)->up();
        }
        $client=DB::table('clients')->insertGetId(['company'=>'Cliente existente','contact_name'=>'Contato','document'=>'52998224725','status'=>'active']);
        $receivable=DB::table('receivables')->insertGetId(['client_id'=>$client,'description'=>'Recebimento antigo','amount'=>125,'due_at'=>'2026-12-10','status'=>'paid','paid_at'=>'2026-12-10','method'=>'pix']);
        $expense=DB::table('expenses')->insertGetId(['description'=>'Despesa existente','category'=>'hosting','amount'=>50,'due_at'=>'2026-12-10','status'=>'paid','paid_at'=>'2026-12-10']);
        (require database_path('migrations/2026_12_16_000004_complete_asaas_integration.php'))->up();
        $this->assertDatabaseHas('clients',['id'=>$client,'company'=>'Cliente existente']);
        $this->assertDatabaseHas('receivables',['id'=>$receivable,'status'=>'paid','amount'=>125,'paid_at'=>'2026-12-10','method'=>'pix','asaas_state'=>null]);
        $this->assertDatabaseHas('expenses',['id'=>$expense,'status'=>'paid','amount'=>50]);
        $this->assertTrue(Schema::hasTable('asaas_events'));
        $this->assertTrue(Schema::hasColumn('receivables','asaas_net_amount'));
    }
}

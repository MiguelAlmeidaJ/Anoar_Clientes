<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
return new class extends Migration {
 public function up(): void {
  Schema::table('receivables',function(Blueprint $t){
   $t->string('asaas_environment',20)->nullable();
   $t->string('asaas_state',30)->nullable();
   $t->string('asaas_reference',80)->nullable()->unique();
   $t->string('asaas_payment_id',100)->nullable()->unique();
   $t->string('asaas_customer_id',100)->nullable();
   $t->string('asaas_invoice_url',1000)->nullable();
   $t->string('asaas_status',50)->nullable();
  });
 }
 public function down(): void {Schema::table('receivables',function(Blueprint $t){$t->dropUnique(['asaas_reference']);$t->dropUnique(['asaas_payment_id']);$t->dropColumn(['asaas_environment','asaas_state','asaas_reference','asaas_payment_id','asaas_customer_id','asaas_invoice_url','asaas_status']);});}
};

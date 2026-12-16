<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
return new class extends Migration {
 public function up(): void {
  Schema::create('receivables',function(Blueprint $t){$t->id();$t->foreignId('client_id')->constrained()->restrictOnDelete();$t->foreignId('client_service_id')->nullable()->constrained()->restrictOnDelete();$t->string('description',200);$t->decimal('amount',12,2);$t->date('due_at')->index();$t->string('period_key',20)->nullable();$t->string('status',20)->default('pending');$t->date('paid_at')->nullable();$t->string('method',30)->nullable();$t->foreignId('recorded_by')->nullable()->constrained('users')->nullOnDelete();$t->timestamps();$t->unique(['client_service_id','period_key']);});
  Schema::create('expenses',function(Blueprint $t){$t->id();$t->string('description',200);$t->string('category',40);$t->decimal('amount',12,2);$t->date('due_at')->index();$t->string('status',20)->default('pending');$t->date('paid_at')->nullable();$t->foreignId('recorded_by')->nullable()->constrained('users')->nullOnDelete();$t->timestamps();});
 }
 public function down(): void {Schema::dropIfExists('expenses');Schema::dropIfExists('receivables');}
};

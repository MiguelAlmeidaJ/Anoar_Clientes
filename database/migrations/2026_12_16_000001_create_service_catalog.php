<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
return new class extends Migration {
 public function up(): void {
  Schema::create('services',function(Blueprint $t){$t->id();$t->string('name',150);$t->string('category',40);$t->text('description')->nullable();$t->decimal('price',12,2);$t->string('cycle',20);$t->boolean('active')->default(true);$t->timestamps();});
  Schema::create('client_services',function(Blueprint $t){$t->id();$t->foreignId('client_id')->constrained()->restrictOnDelete();$t->foreignId('service_id')->constrained()->restrictOnDelete();$t->decimal('price',12,2);$t->string('cycle',20);$t->date('starts_at');$t->date('ends_at')->nullable();$t->string('status',20)->default('active');$t->text('notes')->nullable();$t->timestamps();});
 }
 public function down(): void {Schema::dropIfExists('client_services');Schema::dropIfExists('services');}
};

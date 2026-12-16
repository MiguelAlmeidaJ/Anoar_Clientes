<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
return new class extends Migration {
 public function up(): void {
  Schema::create('hosting_accounts',function(Blueprint $t){$t->id();$t->string('username')->unique();$t->timestamp('synced_at')->nullable();$t->timestamps();});
  Schema::create('hosting_domains',function(Blueprint $t){$t->id();$t->string('hostname')->unique();$t->foreignId('hosting_account_id')->constrained();$t->foreignId('client_id')->nullable()->constrained()->nullOnDelete();$t->decimal('disk_mb',16,6)->nullable();$t->decimal('traffic_mb',16,6)->nullable();$t->boolean('suspended')->nullable();$t->boolean('ssl_enabled')->nullable();$t->timestamp('synced_at')->nullable();$t->timestamps();});
 }
 public function down(): void {Schema::dropIfExists('hosting_domains');Schema::dropIfExists('hosting_accounts');}
};

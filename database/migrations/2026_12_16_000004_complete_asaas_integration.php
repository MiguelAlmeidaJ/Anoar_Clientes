<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('asaas_customers', function (Blueprint $t) {
            $t->id();
            $t->foreignId('client_id')->constrained()->restrictOnDelete();
            $t->string('environment', 20);
            $t->string('document', 14);
            $t->string('customer_id', 100)->nullable();
            $t->string('state', 20)->default('new');
            $t->timestamps();
            $t->unique(['client_id', 'environment']);
            $t->unique(['environment', 'document']);
            $t->unique(['environment', 'customer_id']);
        });
        Schema::table('receivables', function (Blueprint $t) {
            // O mesmo identificador pode existir em contas/ambientes diferentes.
            $t->dropUnique(['asaas_payment_id']);
            $t->unique(['asaas_environment', 'asaas_payment_id']);
            $t->decimal('asaas_amount', 12, 2)->nullable();
            $t->decimal('asaas_net_amount', 12, 2)->nullable();
            $t->decimal('asaas_fee', 12, 2)->nullable();
            $t->date('asaas_due_at')->nullable();
            $t->date('asaas_received_at')->nullable();
            $t->string('asaas_billing_type', 40)->nullable();
            $t->timestamp('asaas_synced_at')->nullable();
            $t->string('asaas_error', 500)->nullable();
            $t->string('asaas_operation', 20)->nullable();
            $t->json('asaas_operation_data')->nullable();
            $t->string('settlement_source', 30)->nullable();
        });
        Schema::create('asaas_events', function (Blueprint $t) {
            $t->id();
            $t->string('environment', 20);
            $t->string('event_id', 200);
            $t->string('event', 80);
            $t->string('payment_id', 100);
            $t->json('payload'); // Envelope mínimo; sem tokens de cartão ou dados pessoais.
            $t->string('status', 20)->default('pending')->index();
            $t->unsignedInteger('attempts')->default(0);
            $t->string('error', 500)->nullable();
            $t->timestamp('next_attempt_at')->nullable()->index();
            $t->timestamp('processed_at')->nullable();
            $t->timestamps();
            $t->unique(['environment', 'event_id']);
        });
        Schema::create('asaas_financial_audits', function (Blueprint $t) {
            $t->id();
            $t->foreignId('receivable_id')->constrained()->restrictOnDelete();
            $t->string('environment', 20);
            $t->string('reason', 80);
            $t->json('before');
            $t->json('after');
            $t->timestamp('created_at');
        });
    }

    public function down(): void
    {
        // Rollback destrutivo intencionalmente bloqueado: preservar histórico financeiro.
        throw new RuntimeException('Migração financeira irreversível. Restaure backup validado em manutenção.');
    }
};

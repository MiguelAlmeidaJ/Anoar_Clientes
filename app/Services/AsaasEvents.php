<?php
namespace App\Services;

use Illuminate\Support\Facades\DB;
use Throwable;

class AsaasEvents
{
    public const EVENTS = [
        'PAYMENT_CREATED', 'PAYMENT_UPDATED', 'PAYMENT_CONFIRMED', 'PAYMENT_RECEIVED',
        'PAYMENT_OVERDUE', 'PAYMENT_DELETED', 'PAYMENT_RESTORED', 'PAYMENT_REFUNDED',
        'PAYMENT_REFUND_IN_PROGRESS', 'PAYMENT_RECEIVED_IN_CASH_UNDONE', 'PAYMENT_CHARGEBACK_REQUESTED',
        'PAYMENT_PARTIALLY_REFUNDED', 'PAYMENT_REFUND_DENIED', 'PAYMENT_CHARGEBACK_DISPUTE',
        'PAYMENT_AWAITING_CHARGEBACK_REVERSAL', 'PAYMENT_DUNNING_RECEIVED',
    ];

    public function __construct(private Asaas $api, private AsaasBilling $billing) {}

    public function process(int $id): bool
    {
        try {
            return DB::transaction(function () use ($id) {
                $event = DB::table('asaas_events')->where('id', $id)->lockForUpdate()->first();
                if (!$event || in_array($event->status, ['done', 'ignored'], true)) return true;
                $this->api->assertEnvironment($event->environment);
                // A API é a fonte atual, inclusive para notificações atrasadas ou fora de ordem.
                $p = $this->api->request('GET', 'payments/'.$event->payment_id);
                if (($p['id'] ?? null) !== $event->payment_id || empty($p['externalReference'])) throw new \RuntimeException('Identidade inválida.');
                $row = DB::table('receivables')->where('asaas_environment', $event->environment)
                    ->where('asaas_reference', $p['externalReference'])->lockForUpdate()->first();
                if ($row) {
                    if ($row->asaas_payment_id && $row->asaas_payment_id !== $event->payment_id) throw new \RuntimeException('Vínculo divergente.');
                    $this->billing->refresh($row->id);
                }
                DB::table('asaas_events')->where('id', $id)->update([
                    'status' => $row ? 'done' : 'ignored', 'attempts' => $event->attempts + 1,
                    'error' => null, 'processed_at' => now(), 'updated_at' => now(),
                ]);
                return true;
            });
        } catch (Throwable $e) {
            // O rollback reverte também eventual baixa e auditoria; novo processamento é seguro.
            DB::table('asaas_events')->where('id', $id)->whereNotIn('status', ['done', 'ignored'])->update([
                'status' => 'failed', 'attempts' => DB::raw('attempts + 1'),
                'error' => 'Falha ao validar/conciliar pela API. Confira ambiente, chave, vínculo e disponibilidade.',
                'next_attempt_at' => now()->addMinutes(5), 'updated_at' => now(),
            ]);
            return false;
        }
    }
}

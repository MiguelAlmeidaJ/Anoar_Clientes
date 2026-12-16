<?php
namespace App\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

class AsaasBilling
{
    public function __construct(private Asaas $api, private AsaasCustomer $customers) {}

    public function create(int $id, string $billingType): void
    {
        $env = $this->api->environment();
        $this->api->assertEnvironment($env);
        if (!in_array($billingType, ['PIX', 'BOLETO', 'CREDIT_CARD', 'UNDEFINED'], true)) throw new RuntimeException('Forma de pagamento inválida.');
        $row = DB::table('receivables')->find($id);
        if (!$row || $row->status !== 'pending' || $row->asaas_state || $row->due_at < now('America/Sao_Paulo')->toDateString()) {
            throw new RuntimeException('Selecione um lançamento pendente, sem vínculo Asaas e com vencimento atual ou futuro.');
        }
        $customer = $this->customers->resolve($row->client_id);
        $ref = 'anoar-'.Str::uuid();
        // Compare-and-swap também impede corrida com baixa/cancelamento manual.
        $claimed = DB::table('receivables')->where('id', $id)->where('status', 'pending')->whereNull('asaas_state')->update([
            'asaas_environment' => $env, 'asaas_state' => 'creating', 'asaas_reference' => $ref,
            'asaas_customer_id' => $customer, 'asaas_operation' => 'create',
            'asaas_billing_type' => $billingType, 'updated_at' => now(),
        ]);
        if (!$claimed) throw new RuntimeException('Lançamento alterado ou emissão em andamento. Consulte o status.');
        try {
            $this->api->request('POST', 'payments', [
                'customer' => $customer, 'billingType' => $billingType, 'value' => (float) $row->amount,
                'dueDate' => $row->due_at, 'description' => $row->description, 'externalReference' => $ref,
            ]);
            // Reconsulta independente; nunca liquidar com dados enviados pelo navegador/webhook.
            $this->refresh($id);
        } catch (Throwable $e) {
            $this->uncertain($id);
            throw new RuntimeException('Emissão não confirmada. Use Consultar Asaas; nenhuma nova emissão será permitida para este lançamento.', previous: $e);
        }
    }

    public function refresh(int $id): void
    {
        // Serializa leituras + aplicação para impedir que uma resposta antiga sobrescreva outra nova.
        DB::transaction(function () use ($id) {
            $row = DB::table('receivables')->where('id', $id)->lockForUpdate()->first();
            if (!$row || !$row->asaas_reference) throw new RuntimeException('Lançamento sem vínculo Asaas.');
            $this->api->assertEnvironment($row->asaas_environment);
            if ($row->asaas_payment_id) $p = $this->api->request('GET', 'payments/'.$row->asaas_payment_id);
            else {
                $result = $this->api->request('GET', 'payments', ['externalReference' => $row->asaas_reference, 'limit' => 2]);
                if (!isset($result['data']) || !is_array($result['data']) || count($result['data']) !== 1 || !array_key_exists('hasMore', $result) || $result['hasMore']) {
                    throw new RuntimeException('Não foi localizada uma cobrança única. Revise a referência no painel Asaas; não emita novamente.');
                }
                $p = $result['data'][0];
            }
            $this->apply($row, $p);
        });
    }

    private function cents(mixed $value): int
    {
        if (!is_numeric($value) || (float) $value < 0 || (float) $value > 9999999999.99) throw new RuntimeException('Valor Asaas inválido.');
        return (int) round((float) $value * 100);
    }

    private function date(mixed $value): ?string
    {
        if ($value === null) return null;
        if (!is_string($value) || !preg_match('/^\d{4}-\d{2}-\d{2}$/D', $value)) throw new RuntimeException('Data Asaas inválida.');
        [$y, $m, $d] = array_map('intval', explode('-', $value));
        if (!checkdate($m, $d, $y)) throw new RuntimeException('Data Asaas inválida.');
        return $value;
    }

    private function apply(object $row, array $p): void
    {
        if (!is_string($p['id'] ?? null) || !preg_match('/^pay_[a-zA-Z0-9_]+$/D', $p['id'] ?? '')
            || ($p['externalReference'] ?? null) !== $row->asaas_reference
            || ($p['customer'] ?? null) !== $row->asaas_customer_id
            || ($row->asaas_payment_id && $row->asaas_payment_id !== $p['id'])) {
            throw new RuntimeException('Identidade da cobrança divergente. Nenhuma baixa foi aplicada.');
        }
        if ((isset($p['refunds']) && !is_array($p['refunds'])) || (isset($p['chargeback']) && !is_array($p['chargeback'])) || (isset($p['deleted']) && !is_bool($p['deleted']))) throw new RuntimeException('Resposta de cobrança inválida.');
        $gross = $this->cents($p['value'] ?? null);
        $net = isset($p['netValue']) ? $this->cents($p['netValue']) : null;
        if ($net !== null && $net > $gross) throw new RuntimeException('Valor líquido divergente.');
        $due = $this->date($p['dueDate'] ?? null);
        if (!$due || !is_string($p['status'] ?? null) || !is_string($p['billingType'] ?? null)) throw new RuntimeException('Resposta de cobrança incompleta.');
        $status = $p['status'];
        $deleted = ($p['deleted'] ?? false) === true;
        $cash = $p['billingType'] === 'RECEIVED_IN_CASH' || $status === 'RECEIVED_IN_CASH';
        $received = in_array($status, ['RECEIVED', 'RECEIVED_IN_CASH', 'DUNNING_RECEIVED'], true) && !$deleted;
        $receivedAt = $received ? $this->date($cash ? ($p['paymentDate'] ?? null) : ($p['creditDate'] ?? $p['paymentDate'] ?? null)) : null;
        $url = $p['invoiceUrl'] ?? null;
        $hosts = $row->asaas_environment === 'sandbox' ? ['sandbox.asaas.com', 'www.sandbox.asaas.com'] : ['asaas.com', 'www.asaas.com'];
        if (!is_string($url) || parse_url($url, PHP_URL_SCHEME) !== 'https' || !in_array(parse_url($url, PHP_URL_HOST), $hosts, true) || parse_url($url, PHP_URL_USER) !== null) $url = null;
        $review = $gross !== $this->cents($row->amount) || $due !== $row->due_at;
        $error = $review ? 'Valor ou vencimento divergente. Conciliação manual necessária; lançamento local preservado.' : null;
        $intent = json_decode($row->asaas_operation_data ?? '{}', true) ?: [];
        $operationDone = match ($row->asaas_operation) {
            'create', null => true,
            'receive' => $received && $cash && $receivedAt === ($intent['paid_at'] ?? null),
            'cancel' => $deleted,
            'undo' => !$cash && !$deleted && in_array($status, ['PENDING', 'OVERDUE'], true),
            default => false,
        };
        $changes = [
            'asaas_payment_id' => $p['id'], 'asaas_invoice_url' => $url,
            'asaas_status' => $deleted ? 'DELETED' : substr($status, 0, 50),
            'asaas_amount' => $gross / 100, 'asaas_net_amount' => $net === null ? null : $net / 100,
            'asaas_fee' => $net === null ? null : ($gross - $net) / 100,
            'asaas_due_at' => $due, 'asaas_received_at' => $receivedAt,
            'asaas_billing_type' => substr($p['billingType'], 0, 40), 'asaas_synced_at' => now(),
            'asaas_state' => $review ? 'review' : ($operationDone ? 'linked' : 'uncertain'),
            'asaas_error' => $error ?? ($operationDone ? null : 'Operação ainda não confirmada pela API. Consulte novamente; não repita o envio.'),
            'updated_at' => now(),
        ];
        if ($operationDone) {
            $changes['asaas_operation'] = null;
            $changes['asaas_operation_data'] = null;
        }
        // Sandbox atualiza somente metadados. Nunca entra nos totais reais.
        if ($row->asaas_environment === 'production' && !$review) {
            $owned = in_array($row->settlement_source, ['asaas', 'manual_asaas'], true);
            $source = $cash ? 'manual_asaas' : 'asaas';
            if ($received && $receivedAt && $receivedAt <= now('America/Sao_Paulo')->toDateString()) {
                if (($row->status === 'pending' || $owned) && !$this->hasRefundOrDispute($p)) {
                    $changes += ['status' => 'paid', 'paid_at' => $receivedAt,
                        'method' => $cash ? ($intent['method'] ?? ($row->method ?: 'other')) : (['PIX' => 'pix', 'BOLETO' => 'boleto', 'CREDIT_CARD' => 'card'][$p['billingType']] ?? 'other'),
                        'settlement_source' => $source];
                } else {
                    $changes['asaas_state'] = 'review';
                    $changes['asaas_error'] = 'Recebimento com baixa local incompatível, estorno parcial ou contestação. Revisão necessária.';
                    if ($owned) $changes += ['status' => 'review', 'paid_at' => null];
                }
            } elseif ($owned || $row->status === 'pending' || ($row->status === 'cancelled' && $row->settlement_source === 'asaas')) {
                $local = match (true) {
                    $deleted => 'cancelled',
                    $status === 'REFUNDED' => 'refunded',
                    $this->hasRefundOrDispute($p) => 'review',
                    in_array($status, ['PENDING', 'OVERDUE', 'CONFIRMED', 'DUNNING_REQUESTED'], true) => 'pending',
                    default => 'review',
                };
                $changes += ['status' => $local, 'paid_at' => null, 'settlement_source' => 'asaas'];
                if ($local === 'review') {
                    $changes['asaas_state'] = 'review';
                    $changes['asaas_error'] = 'Estorno, contestação ou status não conciliável. Confira o painel Asaas.';
                }
            }
        }
        if (isset($changes['status']) && $operationDone && isset($intent['recorded_by'])) $changes['recorded_by'] = $intent['recorded_by'];
        if (isset($changes['status']) && ($changes['status'] !== $row->status || ($changes['paid_at'] ?? null) !== $row->paid_at)) {
            DB::table('asaas_financial_audits')->insert([
                'receivable_id' => $row->id, 'environment' => $row->asaas_environment,
                'reason' => $changes['asaas_status'],
                'before' => json_encode(['status' => $row->status, 'paid_at' => $row->paid_at, 'method' => $row->method, 'source' => $row->settlement_source]),
                'after' => json_encode(array_intersect_key($changes, array_flip(['status', 'paid_at', 'method', 'settlement_source', 'recorded_by']))),
                'created_at' => now(),
            ]);
        }
        DB::table('receivables')->where('id', $row->id)->update($changes);
    }

    private function hasRefundOrDispute(array $p): bool
    {
        $refunds = array_filter($p['refunds'] ?? [], fn ($refund) => !in_array($refund['status'] ?? null, ['CANCELLED', 'DENIED'], true));
        $chargeback = !empty($p['chargeback']) && ($p['chargeback']['status'] ?? null) !== 'REVERSED';
        return !empty($refunds) || $chargeback || in_array($p['status'], [
            'REFUND_REQUESTED', 'REFUND_IN_PROGRESS', 'CHARGEBACK_REQUESTED', 'CHARGEBACK_DISPUTE', 'AWAITING_CHARGEBACK_REVERSAL',
        ], true);
    }

    public function operate(int $id, string $operation, array $data = []): void
    {
        if (!in_array($operation, ['receive', 'cancel', 'undo'], true)) throw new RuntimeException('Operação inválida.');
        $this->refresh($id);
        $row = DB::transaction(function () use ($id, $operation, $data) {
            $row = DB::table('receivables')->where('id', $id)->lockForUpdate()->first();
            $this->api->assertEnvironment($row->asaas_environment);
            if ($row->asaas_state !== 'linked' || $row->asaas_operation || !$row->asaas_payment_id) throw new RuntimeException('Vínculo pendente de conciliação. Consulte o status.');
            $allowed = $operation === 'undo'
                ? ($row->asaas_status === 'RECEIVED_IN_CASH' || ($row->asaas_billing_type === 'RECEIVED_IN_CASH' && $row->asaas_status === 'RECEIVED'))
                : $row->status === 'pending' && in_array($row->asaas_status, ['PENDING', 'OVERDUE'], true);
            if (!$allowed) throw new RuntimeException('Operação incompatível com o status atual. Pagamentos confirmados, estornos e contestações exigem revisão.');
            DB::table('receivables')->where('id', $id)->update([
                'asaas_state' => 'creating', 'asaas_operation' => $operation,
                'asaas_operation_data' => json_encode($data), 'updated_at' => now(),
            ]);
            return $row;
        });
        try {
            $path = 'payments/'.$row->asaas_payment_id;
            if ($operation === 'receive') $this->api->request('POST', $path.'/receiveInCash', [
                'paymentDate' => $data['paid_at'], 'value' => (float) $row->amount, 'notifyCustomer' => false,
            ]);
            elseif ($operation === 'undo') $this->api->request('POST', $path.'/undoReceivedInCash');
            else $this->api->request('DELETE', $path);
            $this->refresh($id);
        } catch (Throwable $e) {
            $this->uncertain($id);
            throw new RuntimeException('Operação não confirmada. A baixa/cancelamento local depende da confirmação Asaas. Use Consultar Asaas e não repita o envio.', previous: $e);
        }
    }

    public function uncertain(int $id): void
    {
        DB::table('receivables')->where('id', $id)->update([
            'asaas_state' => 'uncertain', 'asaas_error' => 'Falha de comunicação ou conciliação. Consulte o status; não repita a operação.', 'updated_at' => now(),
        ]);
    }
}

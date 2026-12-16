<?php
namespace App\Services;

use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

class AsaasCustomer
{
    public function __construct(private Asaas $api) {}

    public function resolve(int $clientId): string
    {
        $env = $this->api->environment();
        $this->api->assertEnvironment($env);
        $client = DB::table('clients')->find($clientId);
        if (!$client || !trim($client->company)) throw new RuntimeException('Informe o nome/razão social do cliente.');
        $document = BrazilianDocument::normalize($client->document);
        DB::table('asaas_customers')->insertOrIgnore([
            'client_id' => $clientId, 'environment' => $env, 'document' => $document,
            'state' => 'new', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $link = DB::table('asaas_customers')->where('client_id', $clientId)->where('environment', $env)->first();
        if (!$link || $link->document !== $document) {
            throw new RuntimeException('Documento já vinculado a outro cliente ou alterado após sincronização. Revise o vínculo Asaas antes de emitir.');
        }
        $previous = $link->state;
        if ((in_array($previous, ['checking', 'creating'], true) && $link->updated_at > now()->subMinutes(5)->toDateTimeString()) || !DB::table('asaas_customers')->where('id', $link->id)->where('state', $previous)->update(['state' => 'checking', 'updated_at' => now()])) {
            throw new RuntimeException('Sincronização do cliente em andamento. Aguarde e consulte novamente.');
        }
        try {
            // Limite 2 permite detectar duplicidades sem escolher arbitrariamente o primeiro.
            $result = $this->api->request('GET', 'customers', ['cpfCnpj' => $document, 'limit' => 2]);
            $matches = $result['data'] ?? null;
            if (!is_array($matches) || !array_key_exists('hasMore', $result) || $result['hasMore'] || count($matches) > 1) {
                throw new RuntimeException('Consulta de cliente ambígua. Unifique os cadastros no Asaas e consulte novamente.');
            }
            if (count($matches) === 0) {
                if ($previous !== 'new') throw new RuntimeException('Cadastro do cliente não confirmado. Confira o Asaas antes de qualquer nova criação.');
                // Marca persistente ANTES do POST; timeout/crash nunca autoriza outro POST.
                DB::table('asaas_customers')->where('id', $link->id)->update(['state' => 'creating', 'updated_at' => now()]);
                $customer = $this->api->request('POST', 'customers', array_filter([
                    'name' => $client->company, 'cpfCnpj' => $document,
                    'email' => $client->email, 'phone' => preg_replace('/\D/', '', $client->phone ?? ''),
                    'externalReference' => 'anoar-client-'.$clientId,
                ], fn ($v) => $v !== null && $v !== ''));
            } else $customer = $matches[0];
            if (!is_string($customer['id'] ?? null) || !is_string($customer['cpfCnpj'] ?? null) || !preg_match('/^cus_[a-zA-Z0-9_]+$/D', $customer['id'] ?? '')
                || ($customer['deleted'] ?? false)
                || BrazilianDocument::normalize($customer['cpfCnpj'] ?? '') !== $document
                || ($link->customer_id && $link->customer_id !== $customer['id'])) {
                throw new RuntimeException('Cadastro Asaas divergente. Revise o CPF/CNPJ e o vínculo existente.');
            }
            DB::table('asaas_customers')->where('id', $link->id)->update(['state' => 'linked', 'customer_id' => $customer['id'], 'updated_at' => now()]);
            return $customer['id'];
        } catch (Throwable $e) {
            DB::table('asaas_customers')->where('id', $link->id)->update(['state' => 'uncertain', 'updated_at' => now()]);
            throw $e;
        }
    }
}

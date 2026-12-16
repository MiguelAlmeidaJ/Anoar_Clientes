<?php
namespace App\Services;

use Illuminate\Support\Facades\Http;
use RuntimeException;

class Asaas
{
    public function environment(): string
    {
        $env = config('asaas.environment');
        if (!in_array($env, ['sandbox', 'production'], true)) {
            throw new RuntimeException('Ambiente Asaas inválido. Use sandbox ou production.');
        }
        return $env;
    }

    public function enabled(): bool
    {
        return (bool) config('asaas.enabled') && (bool) config('asaas.key')
            && in_array(config('asaas.environment'), ['sandbox', 'production'], true)
            && (config('asaas.environment') === 'sandbox' || config('asaas.production_authorized') === true);
    }

    public function assertEnvironment(string $environment): void
    {
        if (!$this->enabled() || $this->environment() !== $environment) {
            throw new RuntimeException('Integração desativada, ambiente diferente ou produção ainda não autorizada.');
        }
    }

    // Nunca repetir automaticamente uma escrita: timeout pode significar operação concluída.
    public function request(string $method, string $path, array $data = []): array
    {
        $this->assertEnvironment($this->environment());
        $base = $this->environment() === 'sandbox' ? 'https://api-sandbox.asaas.com/v3/' : 'https://api.asaas.com/v3/';
        $http = Http::acceptJson()->asJson()->withHeaders([
            'access_token' => config('asaas.key'), 'User-Agent' => 'ANOAR Clientes/1.0',
        ])->withoutRedirecting()->connectTimeout(5)->timeout(15);
        try {
            $response = $http->send($method, $base.$path, $method === 'GET' ? ['query' => $data] : ['json' => $data]);
        } catch (\Illuminate\Http\Client\ConnectionException $e) {
            throw new RuntimeException('Falha de comunicação com o Asaas. Consulte o status antes de repetir.', previous: $e);
        }
        if (!$response->successful() || !is_array($response->json())) {
            // Não expor chave, documentos ou respostas financeiras em mensagens/logs.
            throw new RuntimeException('Asaas indisponível ou operação recusada. Confira o cadastro, as permissões da chave e consulte o status antes de repetir.');
        }
        return $response->json();
    }
}

<?php
namespace App\Services;
use Illuminate\Support\Facades\Http;
use RuntimeException;
class Asaas {
 public function enabled(): bool {return config('asaas.enabled') && config('asaas.environment')==='sandbox' && (bool)config('asaas.key');}
 public function request(string $method,string $path,array $data=[]): array {
  if(!$this->enabled()) throw new RuntimeException('Integração sandbox desativada.');
  $http=Http::acceptJson()->asJson()->withHeaders(['access_token'=>config('asaas.key'),'User-Agent'=>'ANOAR Clientes'])->withoutRedirecting()->connectTimeout(5)->timeout(15);
  $response=$method==='GET'?$http->get('https://api-sandbox.asaas.com/v3/'.$path,$data):$http->post('https://api-sandbox.asaas.com/v3/'.$path,$data);
  if(!$response->successful() || !is_array($response->json())) throw new RuntimeException('Resposta da API inválida ou recusada.');
  return $response->json();
 }
}

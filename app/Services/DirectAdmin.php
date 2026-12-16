<?php
namespace App\Services;
use Illuminate\Support\Facades\Http;
use RuntimeException;
class DirectAdmin
{
 public function configured(): bool {
   return (bool)(config('directadmin.url') && config('directadmin.username') && config('directadmin.key'));
 }
 private function read(string $command, array $query=[]): array {
   if (!$this->configured()) throw new RuntimeException('Configure a conexão DirectAdmin no arquivo .env.');
   $url=rtrim(config('directadmin.url'),'/');
   if (!preg_match('~^https://[a-zA-Z0-9.-]+(?::[0-9]+)?$~D',$url)) throw new RuntimeException('URL DirectAdmin inválida; utilize HTTPS.');
   $r=Http::withBasicAuth(config('directadmin.username'),config('directadmin.key'))->withoutRedirecting()->connectTimeout(5)->timeout(10)->get($url.'/'.$command,$query);
   if (!$r->successful()) throw new RuntimeException('DirectAdmin recusou a consulta (HTTP '.$r->status().'). Verifique a chave e permissões.');
   $body=trim($r->body());
   if ($body!=='' && (str_contains($body,'<') || !str_contains($body,'='))) throw new RuntimeException('Resposta inesperada do DirectAdmin.');
   // parse_str rewrites dots in keys, so preserve domain names explicitly.
   $data=[];
   foreach (explode('&',$body) as $pair) {
     if ($pair==='') continue;
     [$k,$v]=array_pad(explode('=',$pair,2),2,'');
     $k=urldecode($k); $v=urldecode($v);
     if ($k==='list[]' || preg_match('/^list\[\d+\]$/D',$k)) $data['list'][]=$v;
     else $data[$k]=$v;
   }
   if (isset($data['error']) && $data['error']!=='0') throw new RuntimeException('API recusou '.$command.'. Verifique as permissões da Login Key.');
   return $data;
 }
 public function inventory(): array {
   $own=config('directadmin.username');
   $users=$this->read('CMD_API_SHOW_USERS');
   if ($users && !isset($users['list']) && $users!==['error'=>'0']) throw new RuntimeException('Lista de contas não reconhecida.');
   $accounts=array_unique(array_merge([$own],$users['list']??[]));
   $domains=[]; $warnings=[]; $seen=[];
   foreach ($accounts as $user) {
     if (!preg_match('/^[a-zA-Z0-9_]+$/D',$user)) continue;
     try {
       $rows=$this->read('CMD_API_SHOW_USER_DOMAINS',['user'=>$user]);
       foreach ($rows as $name=>$stats) {
         if (!filter_var($name,FILTER_VALIDATE_DOMAIN,FILTER_FLAG_HOSTNAME) || !str_contains($name,'.') || !is_string($stats)) continue;
         $p=explode(':',$stats);
         if (count($p)<10) throw new RuntimeException('Formato de estatísticas não reconhecido.');
         $domains[strtolower($name)]=['hostname'=>strtolower($name),'account'=>$user,'disk_mb'=>is_numeric($p[2])?(float)$p[2]:null,'traffic_mb'=>is_numeric($p[0])?(float)$p[0]:null,'suspended'=>strtolower($p[5])==='yes','ssl_enabled'=>strtoupper($p[7])==='ON'];
       }
       $seen[]=$user;
     } catch (\Exception $e) {
       if ($user===$own) {
         try {
           $rows=$this->read('CMD_API_SHOW_DOMAINS');
           foreach ($rows['list']??[] as $name) {
             if (!filter_var($name,FILTER_VALIDATE_DOMAIN,FILTER_FLAG_HOSTNAME)||!str_contains($name,'.')) continue;
             $domains[strtolower($name)]=['hostname'=>strtolower($name),'account'=>$user,'disk_mb'=>null,'traffic_mb'=>null,'suspended'=>null,'ssl_enabled'=>null];
           }
           $seen[]=$user; $warnings[]='Conta principal: estatísticas indisponíveis; somente nomes importados.';
         } catch (\Exception $ignored) { $warnings[]='Não foi possível consultar a conta principal.'; }
       } else $warnings[]='Não foi possível consultar a conta '.$user.'.';
     }
   }
   if (!$seen) throw new RuntimeException('Nenhuma conta pôde ser consultada.');
   return ['accounts'=>$seen,'domains'=>array_values($domains),'warnings'=>$warnings];
 }
}

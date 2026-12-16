<?php
namespace App\Http\Controllers;
use App\Models\Client;
use App\Services\DirectAdmin;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Cache;
use Inertia\Inertia;
class HostingController
{
 public function index(Request $request, DirectAdmin $da) {
  $ready=Schema::hasTable('hosting_accounts') && Schema::hasTable('hosting_domains');
  $search=$request->validate(['search'=>'nullable|string|max:150'])['search']??'';
  $domains=$ready?DB::table('hosting_domains as d')->join('hosting_accounts as a','a.id','=','d.hosting_account_id')->leftJoin('clients as c','c.id','=','d.client_id')->select('d.*','a.username','c.company')->when($search,fn($q)=>$q->where(fn($q)=>$q->where('d.hostname','like','%'.$search.'%')->orWhere('a.username','like','%'.$search.'%')->orWhere('c.company','like','%'.$search.'%')))->orderBy('d.hostname')->paginate(25)->withQueryString():['data'=>[],'total'=>0,'prev_page_url'=>null,'next_page_url'=>null];
  return Inertia::render('Hosting',['ready'=>$ready,'configured'=>$da->configured(),'domains'=>$domains,'accounts'=>$ready?DB::table('hosting_accounts as a')->leftJoin('hosting_domains as d','d.hosting_account_id','=','a.id')->select('a.id','a.username','a.synced_at')->selectRaw('count(d.id) as domain_count')->groupBy('a.id','a.username','a.synced_at')->orderBy('a.username')->get():[],'clients'=>Client::orderBy('company')->get(['id','company']),'search'=>$search,'mode'=>$request->routeIs('domains.index')?'domains':'hosting']);
 }
 public function sync(DirectAdmin $da) {
  abort_unless(Schema::hasTable('hosting_domains'),503);
  $lock=Cache::lock('directadmin-inventory',300);
  if (!$lock->get()) return back()->withErrors(['sync'=>'Já existe uma sincronização em andamento.']);
  try {
   $inventory=$da->inventory();
   DB::transaction(function() use($inventory){
    $now=now();
    foreach($inventory['accounts'] as $username) DB::table('hosting_accounts')->upsert([['username'=>$username,'synced_at'=>$now,'created_at'=>$now,'updated_at'=>$now]],['username'],['synced_at','updated_at']);
    foreach($inventory['domains'] as $domain){
     $account=DB::table('hosting_accounts')->where('username',$domain['account'])->value('id');
     unset($domain['account']);
     DB::table('hosting_domains')->upsert([array_merge($domain,['hosting_account_id'=>$account,'synced_at'=>$now,'created_at'=>$now,'updated_at'=>$now])],['hostname'],['hosting_account_id','disk_mb','traffic_mb','suspended','ssl_enabled','synced_at','updated_at']);
    }
   });
   return back()->with('success',count($inventory['domains']).' domínio(s) consultado(s). '.implode(' ',$inventory['warnings']));
  } catch (\Throwable $e) {
   return back()->withErrors(['sync'=>'Falha na sincronização. Verifique a conexão, permissões e formato da API. Nenhuma exclusão foi realizada.']);
  } finally {$lock->release();}
 }
 public function link(Request $request,int $domain) {
  $data=$request->validate(['client_id'=>'present|nullable|integer|exists:clients,id']);
  abort_unless(DB::table('hosting_domains')->where('id',$domain)->exists(),404);
  DB::table('hosting_domains')->where('id',$domain)->update(['client_id'=>$data['client_id'],'updated_at'=>now()]);
  return back()->with('success','Vínculo atualizado.');
 }
}

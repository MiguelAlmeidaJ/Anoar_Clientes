<?php
namespace App\Http\Controllers;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
class FinanceController
{
 private function ready(): bool {return Schema::hasTable('receivables') && Schema::hasTable('expenses');}
 private function today(): CarbonImmutable {return CarbonImmutable::today('America/Sao_Paulo');}
 public function index(Request $r) {
  $month=$r->validate(['month'=>'nullable|date_format:Y-m','tab'=>'nullable|in:receivables,expenses'])['month']??$this->today()->format('Y-m');
  $tab=$r->input('tab','receivables'); $ready=$this->ready();
  $start=CarbonImmutable::createFromFormat('!Y-m',$month,'America/Sao_Paulo');$end=$start->endOfMonth()->toDateString();$first=$start->toDateString();$today=$this->today()->toDateString();
  $summary=['received'=>0,'spent'=>0,'pending'=>0,'overdue'=>0,'balance'=>0];
  $rows=['data'=>[],'total'=>0,'prev_page_url'=>null,'next_page_url'=>null];
  if($ready){
   $summary['received']=(float)DB::table('receivables')->where('status','paid')->whereBetween('paid_at',[$first,$end])->sum('amount');
   $summary['spent']=(float)DB::table('expenses')->where('status','paid')->whereBetween('paid_at',[$first,$end])->sum('amount');
   $summary['pending']=(float)DB::table('receivables')->where('status','pending')->whereBetween('due_at',[$first,$end])->sum('amount');
   $summary['overdue']=(float)DB::table('receivables')->where('status','pending')->where('due_at','<',$today)->sum('amount');
   $summary['balance']=round($summary['received']-$summary['spent'],2);
   $q=$tab==='expenses'?DB::table('expenses as f')->select('f.*'):DB::table('receivables as f')->join('clients as c','c.id','=','f.client_id')->select('f.*','c.company','c.document');
   $rows=$q->where(fn($q)=>$q->whereBetween('f.due_at',[$first,$end])->orWhere(fn($q)=>$q->where('f.status','paid')->whereBetween('f.paid_at',[$first,$end])))->orderBy('f.due_at')->orderBy('f.id')->paginate(25)->withQueryString();
  }
  return Inertia::render('Finance',['asaasEnabled'=>$ready && Schema::hasColumn('receivables','asaas_operation') && app(\App\Services\Asaas::class)->enabled(),'asaasEnvironment'=>config('asaas.environment'),'ready'=>$ready,'month'=>$month,'tab'=>$tab,'today'=>$today,'summary'=>$summary,'rows'=>$rows,'clients'=>$ready?DB::table('clients')->orderBy('company')->get(['id','company']):[]]);
 }
 public function store(Request $r,string $kind) {
  abort_unless($this->ready(),503);abort_unless(in_array($kind,['receivables','expenses'],true),404);
  $rules=['description'=>'required|string|max:200','amount'=>'required|numeric|decimal:0,2|min:0.01|max:9999999999.99','due_at'=>'required|date_format:Y-m-d'];
  $rules+= $kind==='receivables'?['client_id'=>'required|integer|exists:clients,id']:['category'=>'required|in:hosting,software,marketing,operations,taxes,other'];
  $data=$r->validate($rules);
  DB::table($kind)->insert($data+['status'=>'pending','recorded_by'=>$r->user()->id,'created_at'=>now(),'updated_at'=>now()]);
  return back()->with('success','Lançamento cadastrado.');
 }
 public function settle(Request $r,string $kind,int $id) {
  abort_unless($this->ready(),503);abort_unless(in_array($kind,['receivables','expenses'],true),404);
  $rules=['paid_at'=>'required|date_format:Y-m-d|before_or_equal:'.$this->today()->toDateString()];
  if($kind==='receivables')$rules['method']='required|in:pix,transfer,card,cash,boleto,other';
  $data=$r->validate($rules);
  if($kind==='receivables' && DB::table($kind)->where('id',$id)->whereNotNull('asaas_state')->exists()) {
   try {app(\App\Services\AsaasBilling::class)->operate($id,'receive',$data+['recorded_by'=>$r->user()->id]);}
   catch(\RuntimeException $e){return back()->withErrors(['finance'=>$e->getMessage()]);}
   return back()->with('success','Recebimento consultado no Asaas. Confira a sincronização; Sandbox não altera o caixa.');
  }
  $query=DB::table($kind)->where('id',$id)->where('status','pending');
  if($kind==='receivables')$query->whereNull('asaas_state');
  $updated=$query->update($data+['status'=>'paid','recorded_by'=>$r->user()->id,'updated_at'=>now()]);
  if(!$updated) return back()->withErrors(['finance'=>'Lançamento inexistente ou já liquidado/cancelado.']);
  return back()->with('success','Pagamento registrado.');
 }
 public function cancel(Request $r,string $kind,int $id) {
  abort_unless($this->ready(),503);abort_unless(in_array($kind,['receivables','expenses'],true),404);
  if($kind==='receivables' && DB::table($kind)->where('id',$id)->whereNotNull('asaas_state')->exists()) {
   try {app(\App\Services\AsaasBilling::class)->operate($id,'cancel',['recorded_by'=>$r->user()->id]);}
   catch(\RuntimeException $e){return back()->withErrors(['finance'=>$e->getMessage()]);}
   return back()->with('success','Cancelamento consultado no Asaas. Confira a sincronização.');
  }
  $query=DB::table($kind)->where('id',$id)->where('status','pending');
  if($kind==='receivables')$query->whereNull('asaas_state');
  $updated=$query->update(['status'=>'cancelled','recorded_by'=>$r->user()->id,'updated_at'=>now()]);
  return $updated?back()->with('success','Lançamento cancelado; histórico preservado.'):back()->withErrors(['finance'=>'Somente lançamentos pendentes podem ser cancelados.']);
 }
 public function generate(Request $r) {
  abort_unless($this->ready() && Schema::hasTable('client_services'),503);
  $month=$r->validate(['month'=>'required|date_format:Y-m'])['month'];
  $start=CarbonImmutable::createFromFormat('!Y-m',$month,'America/Sao_Paulo');$end=$start->endOfMonth();
  if($start->lt($this->today()->startOfMonth()) || $start->gt($this->today()->startOfMonth()->addMonths(12))) throw ValidationException::withMessages(['month'=>'Gere cobranças do mês atual ou dos próximos 12 meses.']);
  $count=DB::transaction(function() use($start,$end,$month,$r){
   $count=0;
   $contracts=DB::table('client_services as cs')->join('services as s','s.id','=','cs.service_id')->where('cs.status','active')->where('cs.starts_at','<=',$end->toDateString())->where(fn($q)=>$q->whereNull('cs.ends_at')->orWhere('cs.ends_at','>=',$start->toDateString()))->select('cs.*','s.name')->lockForUpdate()->get();
   foreach($contracts as $c){
    $anchor=CarbonImmutable::parse($c->starts_at,'America/Sao_Paulo');
    $delta=($start->year-$anchor->year)*12+$start->month-$anchor->month;
    $step=['monthly'=>1,'quarterly'=>3,'yearly'=>12,'once'=>0][$c->cycle]??null;
    if($step===null || $delta<0 || ($step===0?$delta!==0:$delta%$step!==0) || (float)$c->price<=0) continue;
    $due=$start->day(min($anchor->day,$start->daysInMonth));
    if($due->lt($anchor)||($c->ends_at && $due->toDateString()>$c->ends_at))continue;
    if(DB::table('receivables')->where('client_service_id',$c->id)->where('period_key',$month)->exists())continue;
    DB::table('receivables')->insert(['client_id'=>$c->client_id,'client_service_id'=>$c->id,'description'=>mb_substr($c->name.' - '.$month,0,200),'amount'=>$c->price,'due_at'=>$due->toDateString(),'period_key'=>$month,'status'=>'pending','recorded_by'=>$r->user()->id,'created_at'=>now(),'updated_at'=>now()]);$count++;
   }
   return $count;
  },3);
  return back()->with('success',$count.' cobrança(s) gerada(s). Registros existentes preservados.');
 }
}

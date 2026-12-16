<?php
namespace App\Http\Controllers;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Inertia\Inertia;
class ServiceController
{
 public function index(Request $request) {
  $ready=Schema::hasTable('services') && Schema::hasTable('client_services');
  $mode=$request->routeIs('contracts.index')?'contracts':'catalog';
  $search=$request->validate(['search'=>'nullable|string|max:150'])['search']??'';
  $services=$ready?DB::table('services')->when($search && $mode==='catalog',fn($q)=>$q->where('name','like','%'.$search.'%'))->orderBy('name')->get():[];
  $contracts=$ready?DB::table('client_services as cs')->join('clients as c','c.id','=','cs.client_id')->join('services as s','s.id','=','cs.service_id')->select('cs.*','c.company','s.name as service_name')->when($search && $mode==='contracts',fn($q)=>$q->where(fn($q)=>$q->where('c.company','like','%'.$search.'%')->orWhere('s.name','like','%'.$search.'%')))->orderByDesc('cs.id')->paginate(20)->withQueryString():['data'=>[],'total'=>0,'prev_page_url'=>null,'next_page_url'=>null];
  return Inertia::render('Services',['ready'=>$ready,'mode'=>$mode,'search'=>$search,'services'=>$services,'contracts'=>$contracts,'clients'=>$ready?DB::table('clients')->orderBy('company')->get(['id','company']):[]]);
 }
 private function catalogData(Request $r): array {
  return $r->validate(['name'=>'required|string|max:150','category'=>'required|in:hosting,development,marketing,design,support,other','description'=>'nullable|string|max:5000','price'=>'required|numeric|decimal:0,2|min:0|max:9999999999.99','cycle'=>'required|in:once,monthly,quarterly,yearly','active'=>'required|boolean']);
 }
 private function contractData(Request $r): array {
  return $r->validate(['client_id'=>'required|integer|exists:clients,id','service_id'=>'required|integer|exists:services,id','price'=>'required|numeric|decimal:0,2|min:0|max:9999999999.99','cycle'=>'required|in:once,monthly,quarterly,yearly','starts_at'=>'required|date_format:Y-m-d','ends_at'=>'nullable|date_format:Y-m-d|after_or_equal:starts_at','status'=>'required|in:active,paused,cancelled,completed','notes'=>'nullable|string|max:5000']);
 }
 public function store(Request $r) {
  abort_unless(Schema::hasTable('services'),503);
  DB::table('services')->insert($this->catalogData($r)+['created_at'=>now(),'updated_at'=>now()]);
  return back()->with('success','Serviço cadastrado.');
 }
 public function update(Request $r,int $id) {
  abort_unless(DB::table('services')->where('id',$id)->exists(),404);
  DB::table('services')->where('id',$id)->update($this->catalogData($r)+['updated_at'=>now()]);
  return back()->with('success','Serviço atualizado.');
 }
 public function attach(Request $r) {
  abort_unless(Schema::hasTable('client_services'),503);
  $data=$this->contractData($r);
  if (!DB::table('services')->where('id',$data['service_id'])->where('active',true)->exists()) return back()->withErrors(['service_id'=>'Selecione um serviço ativo.']);
  DB::table('client_services')->insert($data+['created_at'=>now(),'updated_at'=>now()]);
  return back()->with('success','Serviço contratado registrado.');
 }
 public function updateContract(Request $r,int $id) {
  $current=DB::table('client_services')->where('id',$id)->first();abort_unless($current,404);
  $data=$this->contractData($r);
  if ((int)$data['service_id']!==(int)$current->service_id && !DB::table('services')->where('id',$data['service_id'])->where('active',true)->exists()) return back()->withErrors(['service_id'=>'Selecione um serviço ativo.']);
  DB::table('client_services')->where('id',$id)->update($data+['updated_at'=>now()]);
  return back()->with('success','Serviço contratado atualizado.');
 }
 public static function monthly(): ?float {
  if (!Schema::hasTable('client_services')) return null;
  $today=now('America/Sao_Paulo')->toDateString();
  $rows=DB::table('client_services')->where('status','active')->where('starts_at','<=',$today)->where(fn($q)=>$q->whereNull('ends_at')->orWhere('ends_at','>=',$today))->whereIn('cycle',['monthly','quarterly','yearly'])->get(['price','cycle']);
  return round($rows->sum(fn($row)=>(float)$row->price/(['monthly'=>1,'quarterly'=>3,'yearly'=>12][$row->cycle])),2);
 }
}

<?php
namespace App\Http\Controllers;
use App\Services\Asaas;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
class AsaasController {
 public function create(Request $r,int $id,Asaas $api) {
  abort_unless($api->enabled() && Schema::hasColumn('receivables','asaas_state'),503);
  $data=$r->validate(['customer'=>'required|string|regex:/^cus_[a-zA-Z0-9]+$/|max:100','billing_type'=>'required|in:UNDEFINED,PIX,BOLETO,CREDIT_CARD']);
  $row=DB::table('receivables')->where('id',$id)->first();abort_unless($row,404);
  if($row->status!=='pending'||$row->asaas_state!==null||$row->due_at<now('America/Sao_Paulo')->toDateString())return back()->withErrors(['finance'=>'A cobrança precisa estar pendente, sem vínculo Asaas e com vencimento não passado.']);
  try{
   $customer=$api->request('GET','customers/'.$data['customer']);
   $client=DB::table('clients')->where('id',$row->client_id)->first();
   $document=preg_replace('/\D/','',(string)$client->document);
   if(!in_array(strlen($document),[11,14],true)||$document!==preg_replace('/\D/','',(string)($customer['cpfCnpj']??''))||($customer['id']??null)!==$data['customer'])return back()->withErrors(['finance'=>'CPF/CNPJ do cliente local e do cliente de teste Asaas devem coincidir.']);
  }catch(\Throwable $e){return back()->withErrors(['finance'=>'Não foi possível validar o cliente no Asaas Sandbox. Confira a chave e o identificador.']);}
  $ref='anoar-'.Str::uuid();
  $claimed=DB::table('receivables')->where('id',$id)->where('status','pending')->whereNull('asaas_state')->update(['asaas_environment'=>'sandbox','asaas_state'=>'creating','asaas_reference'=>$ref,'asaas_customer_id'=>$data['customer'],'updated_at'=>now()]);
  if(!$claimed)return back()->withErrors(['finance'=>'Já existe uma tentativa de cobrança. Consulte o status.']);
  try{
   $payment=$api->request('POST','payments',['customer'=>$data['customer'],'billingType'=>$data['billing_type'],'value'=>(float)$row->amount,'dueDate'=>$row->due_at,'description'=>$row->description,'externalReference'=>$ref]);
   $this->persist($id,$ref,$payment);
   return back()->with('success','Cobrança de teste criada no Asaas. Nenhum recebimento real foi registrado.');
  }catch(\Throwable $e){
   DB::table('receivables')->where('id',$id)->where('asaas_state','creating')->update(['asaas_state'=>'uncertain','updated_at'=>now()]);
   return back()->withErrors(['finance'=>'Criação não confirmada. Não repita o envio: use Consultar Asaas para localizar a cobrança pela referência.']);
  }
 }
 private function persist(int $id,string $ref,array $p): void {
  $row=DB::table('receivables')->where('id',$id)->first();
  if(!$row || ($p['externalReference']??null)!==$ref || ($p['customer']??null)!==$row->asaas_customer_id || !preg_match('/^pay_[a-zA-Z0-9_]+$/D',(string)($p['id']??'')) || (int)round((float)($p['value']??-1)*100)!==(int)round((float)$row->amount*100) || ($row->asaas_payment_id && $row->asaas_payment_id!==$p['id']))throw new \RuntimeException('Dados divergentes.');
  $url=$p['invoiceUrl']??null;
  if(!is_string($url)||parse_url($url,PHP_URL_SCHEME)!=='https'||!in_array(parse_url($url,PHP_URL_HOST),['sandbox.asaas.com','www.sandbox.asaas.com','asaas.com','www.asaas.com'],true))$url=null;
  DB::table('receivables')->where('id',$id)->where('asaas_reference',$ref)->update(['asaas_state'=>'linked','asaas_payment_id'=>$p['id'],'asaas_invoice_url'=>$url,'asaas_status'=>substr((string)($p['status']??'UNKNOWN'),0,50),'updated_at'=>now()]);
 }
 public function refresh(int $id,Asaas $api) {
  abort_unless($api->enabled() && Schema::hasColumn('receivables','asaas_state'),503);
  $row=DB::table('receivables')->where('id',$id)->first();abort_unless($row && $row->asaas_environment==='sandbox' && $row->asaas_reference,404);
  try{
   if($row->asaas_payment_id){$p=$api->request('GET','payments/'.$row->asaas_payment_id);}
   else{
    $result=$api->request('GET','payments',['externalReference'=>$row->asaas_reference,'limit'=>2]);
    $matches=$result['data']??[];
    if(count($matches)!==1 || !empty($result['hasMore']))return back()->withErrors(['finance'=>'Não foi localizada uma cobrança única. Confira a referência no painel Asaas antes de qualquer nova emissão.']);
    $p=$matches[0];
   }
   $this->persist($id,$row->asaas_reference,$p);
   return back()->with('success','Status de teste atualizado. O financeiro local não foi liquidado.');
  }catch(\Throwable $e){return back()->withErrors(['finance'=>'Não foi possível consultar ou conciliar a cobrança de teste.']);}
 }
}

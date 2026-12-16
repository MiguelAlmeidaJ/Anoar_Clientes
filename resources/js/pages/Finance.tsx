import {Link, router, useForm, usePage} from '@inertiajs/react';
import {useState, type FormEvent} from 'react';
import AdminLayout from '../components/AdminLayout';

const money = (n: number|string) => Number(n).toLocaleString('pt-BR', {style: 'currency', currency: 'BRL'});
const cats = {hosting:'Hospedagem', software:'Software', marketing:'Marketing', operations:'Operação', taxes:'Impostos', other:'Outros'};
const methods = {pix:'Pix direto', transfer:'Transferência', card:'Cartão', cash:'Dinheiro', boleto:'Boleto', other:'Outro'};
const localStatus: Record<string,string> = {paid:'Pago', cancelled:'Cancelado', refunded:'Estornado', review:'Revisão necessária'};
const syncStatus: Record<string,string> = {creating:'Em andamento', linked:'Sincronizado', uncertain:'Confirmação pendente', review:'Revisão necessária'};
const remoteStatus: Record<string,string> = {PENDING:'Pendente', OVERDUE:'Vencido', CONFIRMED:'Confirmado · aguardando saldo', RECEIVED:'Recebido', RECEIVED_IN_CASH:'Recebimento externo', DELETED:'Cancelado', REFUNDED:'Estornado', REFUND_REQUESTED:'Estorno solicitado', REFUND_IN_PROGRESS:'Estorno em andamento', CHARGEBACK_REQUESTED:'Contestação', CHARGEBACK_DISPUTE:'Contestação em disputa', AWAITING_CHARGEBACK_REVERSAL:'Aguardando reversão'};
type Entry = {
  id:number; description:string; company?:string; document?:string; category?:string;
  amount:string; due_at:string; status:string; paid_at:string|null; method?:string;
  asaas_state?:string|null; asaas_status?:string|null; asaas_reference?:string|null;
  asaas_environment?:string|null; asaas_invoice_url?:string|null; asaas_error?:string|null;
  asaas_amount?:string|null; asaas_net_amount?:string|null; asaas_fee?:string|null;
  asaas_due_at?:string|null; asaas_received_at?:string|null; asaas_synced_at?:string|null;
  asaas_billing_type?:string|null; asaas_operation?:string|null;
};
type Props = {
  asaasEnabled:boolean; asaasEnvironment:string; ready:boolean; month:string; tab:string; today:string;
  summary:{received:number; spent:number; pending:number; overdue:number; balance:number};
  rows:{data:Entry[]; total:number; prev_page_url:string|null; next_page_url:string|null};
  clients:{id:number; company:string}[];
};
export default function Finance({asaasEnabled, asaasEnvironment, ready, month, tab, today, summary, rows, clients}:Props) {
  const {flash, errors} = usePage<{flash?:{success?:string}; errors?:Record<string,string>}>().props;
  const [selectedMonth,setMonth] = useState(month), [open,setOpen] = useState(false);
  const [settling,setSettling] = useState<Entry|null>(null), [asaasEntry,setAsaasEntry] = useState<Entry|null>(null);
  const [busy,setBusy] = useState(false), [copyMessage,setCopyMessage] = useState('');
  const asaas = useForm({billing_type:'UNDEFINED'});
  const form = useForm({description:'', amount:'', due_at:today, client_id:'', category:'hosting'});
  const pay = useForm({paid_at:today, method:'pix'});
  const receivable = tab === 'receivables', path = '/financeiro/'+tab;
  const blocked = busy || form.processing || pay.processing || asaas.processing;
  const opts = {preserveScroll:true, onStart:()=>setBusy(true), onFinish:()=>setBusy(false)};
  const canSync = (r:Entry) => asaasEnabled && r.asaas_environment === asaasEnvironment;
  function closeEditors() {setOpen(false); setSettling(null); setAsaasEntry(null);}
  function filter(e:FormEvent) {e.preventDefault(); closeEditors(); router.get('/financeiro',{month:selectedMonth,tab});}
  function save(e:FormEvent) {e.preventDefault(); form.post(path,{preserveScroll:true,onSuccess:()=>{form.reset();setOpen(false);}});}
  function settle(e:FormEvent) {e.preventDefault(); if(settling) pay.post(path+'/'+settling.id+'/pagar',{preserveScroll:true,onSuccess:()=>setSettling(null)});}
  async function copy(url:string) {
    try {await navigator.clipboard.writeText(url);setCopyMessage('Link da cobrança copiado.');}
    catch {setCopyMessage('Não foi possível copiar. Abra a fatura e copie o endereço.');}
  }
  return <AdminLayout title="Financeiro">
    <div className="clients-heading"><div><span className="overline">GESTÃO FINANCEIRA</span><h1>Financeiro</h1><p className="muted">Contas a receber, despesas e fluxo de caixa registrado.</p></div>
      <button className="action-button" disabled={!ready||blocked} onClick={()=>{closeEditors();form.reset();form.clearErrors();setOpen(true);}}>+ {receivable?'Nova cobrança':'Nova despesa'}</button></div>
    <form className="client-filter" onSubmit={filter}><input aria-label="Competência" required type="month" value={selectedMonth} onChange={e=>setMonth(e.target.value)}/><button className="secondary-button">Consultar mês</button></form>
    {!ready&&<div className="client-message">Execute as migrações para ativar o financeiro.</div>}
    <div className="metrics" style={{marginBottom:20}}>{[['Recebido no mês',summary.received],['Despesas pagas no mês',summary.spent],['Saldo de caixa do mês',summary.balance],['A receber no mês',summary.pending],['Vencido (todos os meses)',summary.overdue]].map(([label,value])=><article className="metric" key={label}><p>{label}</p><strong style={{fontSize:24}}>{ready?money(value):'—'}</strong></article>)}</div>
    <div className="client-actions finance-actions">
      <Link href={'/financeiro?month='+month+'&tab=receivables'} onClick={closeEditors} className={receivable?'action-button':'secondary-button'}>A receber</Link>
      <Link href={'/financeiro?month='+month+'&tab=expenses'} onClick={closeEditors} className={!receivable?'action-button':'secondary-button'}>Despesas</Link>
      {receivable&&<button className="secondary-button" disabled={!ready||blocked} onClick={()=>{if(window.confirm('Gerar cobranças dos contratos ativos para '+month+'? Nenhuma cobrança será enviada ao cliente.'))router.post('/financeiro/gerar',{month},opts);}}>Gerar cobranças dos contratos</button>}
    </div>
    {flash?.success&&<div className="client-message" role="status">{flash.success}</div>}
    {(errors?.finance||errors?.month)&&<div className="client-message error" role="alert">{errors.finance||errors.month}</div>}
    {copyMessage&&<div className="client-message" role="status">{copyMessage}</div>}
    {receivable&&<div className="client-message">Recebimentos manuais continuam disponíveis. {asaasEnabled ? (asaasEnvironment==='sandbox'?'Asaas Sandbox ativo: todas as operações vinculadas são simulações e não alteram o caixa real.':'Asaas em produção: operações vinculadas dependem de confirmação pela API.') : 'Emissão Asaas desativada. Vínculos existentes exigem conciliação no ambiente correspondente.'}</div>}
    {receivable&&asaasEntry&&<section className="panel client-editor"><h2>Criar cobrança Asaas</h2>
      <p>{asaasEntry.description} · {money(asaasEntry.amount)} · {asaasEntry.due_at}</p>
      <div className="billing-context"><strong>{asaasEntry.company}</strong><span>CPF/CNPJ: {asaasEntry.document||'Não cadastrado'}</span><span className="client-status">{asaasEnvironment==='sandbox'?'Sandbox · teste sem efeito no caixa':'Produção'}</span></div>
      <p className="muted">O cadastro será localizado pelo CPF/CNPJ ou criado automaticamente no Asaas. O pagamento é realizado na fatura do Asaas.</p>
      <form onSubmit={e=>{e.preventDefault();asaas.post('/financeiro/asaas/'+asaasEntry.id+'/criar',{preserveScroll:true,onSuccess:()=>setAsaasEntry(null)});}}>
        <div className="client-fields"><label>Forma de pagamento<select value={asaas.data.billing_type} onChange={e=>asaas.setData('billing_type',e.target.value)}><option value="UNDEFINED">Cliente escolhe</option><option value="PIX">Pix</option><option value="BOLETO">Boleto bancário</option><option value="CREDIT_CARD">Cartão de crédito</option></select></label></div>
        {Object.values(asaas.errors).map((v,i)=><p className="error" key={i}>{v}</p>)}
        <div className="client-actions"><button type="button" className="secondary-button" disabled={blocked} onClick={()=>setAsaasEntry(null)}>Voltar</button><button className="action-button" disabled={blocked}>Criar {asaasEnvironment==='sandbox'?'cobrança de teste':'cobrança'}</button></div>
      </form></section>}
    {open&&<section className="panel client-editor"><h2>{receivable?'Nova cobrança manual':'Nova despesa'}</h2><form onSubmit={save}><div className="client-fields">
      {receivable?<label>Cliente<select required value={form.data.client_id} onChange={e=>form.setData('client_id',e.target.value)}><option value="">Selecione</option>{clients.map(c=><option key={c.id} value={c.id}>{c.company}</option>)}</select></label>:<label>Categoria<select value={form.data.category} onChange={e=>form.setData('category',e.target.value)}>{Object.entries(cats).map(([k,v])=><option key={k} value={k}>{v}</option>)}</select></label>}
      <label>Descrição<input required maxLength={200} value={form.data.description} onChange={e=>form.setData('description',e.target.value)}/></label>
      <label>Valor (R$)<input required type="number" min=".01" step=".01" value={form.data.amount} onChange={e=>form.setData('amount',e.target.value)}/></label>
      <label>Vencimento<input required type="date" value={form.data.due_at} onChange={e=>form.setData('due_at',e.target.value)}/></label>
    </div>{Object.values(form.errors).map((v,i)=><p className="error" key={i}>{v}</p>)}<div className="client-actions"><button type="button" className="secondary-button" disabled={blocked} onClick={()=>setOpen(false)}>Cancelar</button><button className="action-button" disabled={blocked}>Salvar lançamento</button></div></form></section>}
    {settling&&<section className="panel client-editor"><h2>Registrar recebimento {settling.asaas_environment==='sandbox'?'simulado ':''}— {money(settling.amount)}</h2><p>{settling.description}</p>
      {settling.asaas_state&&<p className="muted">Recebimento externo será informado ao Asaas. A baixa depende da confirmação. {settling.asaas_environment==='sandbox'&&'Teste: nenhum valor será contabilizado no caixa real.'}</p>}
      <form onSubmit={settle}><div className="client-fields"><label>Data do pagamento<input required type="date" max={today} value={pay.data.paid_at} onChange={e=>pay.setData('paid_at',e.target.value)}/></label>
        {receivable&&<label>Forma de pagamento<select value={pay.data.method} onChange={e=>pay.setData('method',e.target.value)}>{Object.entries(methods).map(([k,v])=><option key={k} value={k}>{v}</option>)}</select></label>}
      </div>{Object.values(pay.errors).map((v,i)=><p className="error" key={i}>{v}</p>)}<div className="client-actions"><button type="button" className="secondary-button" disabled={blocked} onClick={()=>setSettling(null)}>Voltar</button><button className="action-button" disabled={blocked}>Confirmar pagamento integral</button></div></form></section>}
    <section className="panel"><div className="client-table-wrap"><table className="client-table finance-table"><thead><tr><th>Descrição</th><th>{receivable?'Cliente':'Categoria'}</th><th>Valor bruto</th><th>Vencimento</th><th>Status</th><th>Ações e sincronização</th></tr></thead><tbody>
      {rows.data.map(r=><tr key={r.id}><td><strong>{r.description}</strong>{receivable&&<small>{r.asaas_state?'Asaas · '+(r.asaas_environment==='sandbox'?'Sandbox / teste':'Produção'):'Cobrança manual'}</small>}</td>
        <td>{r.company??cats[r.category as keyof typeof cats]}</td><td>{money(r.amount)}{r.asaas_amount!=null&&<small>Asaas: {money(r.asaas_amount)}</small>}{r.asaas_fee!=null&&<small>Taxas: {money(r.asaas_fee)}</small>}{r.asaas_net_amount!=null&&<small>Líquido: {money(r.asaas_net_amount)}</small>}</td>
        <td>{r.due_at}{r.asaas_due_at&&r.asaas_due_at!==r.due_at&&<small>Asaas: {r.asaas_due_at}</small>}</td>
        <td>{localStatus[r.status]??(r.due_at<today?'Vencido':'Pendente')}{r.paid_at&&<small>Recebido: {r.paid_at}</small>}{r.asaas_received_at&&<small>Asaas {r.asaas_environment==='sandbox'?'simulado':''}: {r.asaas_received_at}</small>}{r.asaas_status&&<small>{remoteStatus[r.asaas_status]??r.asaas_status}</small>}</td>
        <td><div className="billing-actions">
          {receivable&&asaasEnabled&&r.status==='pending'&&!r.asaas_state&&<button className="secondary-button" disabled={blocked} onClick={()=>{closeEditors();asaas.reset();asaas.clearErrors();setAsaasEntry(r);}}>Criar cobrança Asaas</button>}
          {receivable&&r.asaas_state&&<div className="billing-sync"><strong>{syncStatus[r.asaas_state]??r.asaas_state}</strong><small>{r.asaas_reference}</small>{r.asaas_synced_at&&<small>Consulta: {r.asaas_synced_at}</small>}{r.asaas_error&&<p className="error" role="alert">{r.asaas_error}</p>}
            <div className="billing-actions">{r.asaas_invoice_url&&<><a className="secondary-button" href={r.asaas_invoice_url} target="_blank" rel="noopener noreferrer">Abrir fatura</a><button className="secondary-button" disabled={blocked} onClick={()=>copy(r.asaas_invoice_url!)}>Copiar link</button></>}
            {canSync(r)&&<button className="secondary-button" disabled={blocked} onClick={()=>router.post('/financeiro/asaas/'+r.id+'/consultar',{},opts)}>Consultar Asaas</button>}</div>
          </div>}
          {r.status==='pending'&&(!r.asaas_state||(canSync(r)&&r.asaas_state==='linked'&&!r.asaas_operation&&['PENDING','OVERDUE'].includes(r.asaas_status??'')))&&<>
            <button className="secondary-button" disabled={blocked} onClick={()=>{closeEditors();pay.reset();pay.clearErrors();setSettling(r);}}>{r.asaas_state?'Recebimento externo':'Baixar'}</button>
            <button className="secondary-button" disabled={blocked} onClick={()=>{if(window.confirm(r.asaas_state?'Cancelar a cobrança no Asaas?':'Cancelar este lançamento?'))router.post(path+'/'+r.id+'/cancelar',{},opts);}}>Cancelar</button></>}
          {receivable&&canSync(r)&&r.asaas_state==='linked'&&(r.asaas_status==='RECEIVED_IN_CASH'||(r.asaas_billing_type==='RECEIVED_IN_CASH'&&r.asaas_status==='RECEIVED'))&&<button className="secondary-button" disabled={blocked} onClick={()=>{if(window.confirm('Desfazer a baixa externa no Asaas e conciliar o lançamento?'))router.post('/financeiro/asaas/'+r.id+'/desfazer-baixa',{},opts);}}>Desfazer baixa externa</button>}
        </div></td></tr>)}
    </tbody></table>{!rows.data.length&&<div className="client-empty">Nenhum lançamento para o mês.</div>}</div>
      <div className="client-pagination"><span>{rows.total} lançamento(s)</span><div>{rows.prev_page_url&&<Link className="secondary-button" href={rows.prev_page_url}>Anterior</Link>}{rows.next_page_url&&<Link className="secondary-button" href={rows.next_page_url}>Próxima</Link>}</div></div>
      <p className="muted">O saldo mostra recebimentos reais registrados, sem simulações. Estornos e contestações ficam fora dos recebidos enquanto exigirem revisão. A lista inclui vencimentos e pagamentos do mês. O saldo representa fluxo registrado, não lucro contábil.</p>
    </section>
  </AdminLayout>;
}

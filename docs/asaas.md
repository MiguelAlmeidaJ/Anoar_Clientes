# Asaas opcional — operação e homologação

## Comportamento implementado

- Financeiro manual preservado. Sem integração, cadastros, contratos, geração, baixas e cancelamentos manuais continuam disponíveis.
- O cliente vem de `receivables.client_id`. Validação dos dígitos verificadores de CPF/CNPJ, busca por documento com detecção de duplicidade/paginação, criação automática quando não existe e armazenamento em `asaas_customers` por cliente, documento e ambiente.
- Um documento não pode pertencer a dois clientes locais no mesmo ambiente. Alteração de documento após vínculo exige revisão. Cadastros existentes no Asaas são reutilizados; nunca escolher arbitrariamente entre múltiplos resultados.
- Pix, boleto, cartão e escolha do cliente (`UNDEFINED`) por fatura hospedada no Asaas. O ANOAR não coleta dados de cartão.
- Referência UUID persistida antes da emissão; reserva atômica do lançamento impede duas emissões. Nenhuma escrita é repetida automaticamente. Após timeout/crash, consultar pela referência ou ID. Zero ou múltiplos resultados mantêm a emissão bloqueada.
- Recebimentos externos vinculados usam `POST /payments/{id}/receiveInCash`, com data, valor integral e `notifyCustomer=false`. Pix direto, transferência, dinheiro e outros meios mantêm a forma local informada. O retorno é validado por uma nova consulta antes da baixa.
- Desfazer baixa externa usa `POST /payments/{id}/undoReceivedInCash`. Cancelar uma cobrança pendente vinculada usa `DELETE /payments/{id}`, com confirmação posterior pela API. Não há exclusão de lançamentos.
- Intenções de baixa/cancelamento/desfazimento são persistidas antes da escrita remota. Enquanto o resultado for incerto, somente consultas são permitidas. Uma falha após o efeito remoto pode ser recuperada por consulta ou webhook sem repetir a escrita.
- `CONFIRMED` significa pagamento confirmado, saldo ainda indisponível: não baixa o caixa. `RECEIVED`/`DUNNING_RECEIVED` com data válida registra recebimento; `RECEIVED_IN_CASH` também é reconhecido como baixa externa. A compatibilidade cobre o status documentado no OpenAPI e o `billingType` descrito no guia de eventos.
- Exclusão e restauração seguem o estado atual da API. Estornos integrais passam a `refunded`; parciais, em andamento, contestações e estados não conciliáveis passam a `review`, fora dos totais recebidos. Um chargeback revertido pode restaurar a baixa após confirmação da API. Estornos cancelados/negados não são considerados estornos ativos.
- O histórico de mudanças financeiras fica em `asaas_financial_audits`. Dados originais do lançamento, valores e vínculos não são apagados.
- Sandbox só atualiza metadados; nunca altera `status`, `paid_at` ou totais de caixa por simulações. Um recebimento externo em lançamento vinculado ao Sandbox é também uma simulação. Para registrar dinheiro real sem Asaas, use um lançamento manual sem vínculo.
- Os totais existentes do financeiro mantêm os valores brutos dos lançamentos. Taxas e líquido são exibidos por cobrança; não é um extrato bancário nem livro contábil com lançamentos de despesas de tarifas.

## Configuração

No `.env` privado da aplicação:

```dotenv
ASAAS_ENABLED=false
ASAAS_ENV=sandbox
ASAAS_API_KEY=
ASAAS_WEBHOOK_TOKEN=
```

Use a chave da conta Sandbox e um token de webhook forte e exclusivo desse ambiente. Preencha os valores privadamente, nunca no Git. Execute `php artisan optimize:clear` após alterar configuração. Para homologar, use `ASAAS_ENABLED=true` e `ASAAS_ENV=sandbox`.

`ASAAS_ENV` aceita somente `sandbox` e `production`. A chave e o token correspondem ao ambiente ativo. Não reutilize credenciais entre contas. IDs de clientes, cobranças e eventos são isolados por ambiente. A URL base é fixa por ambiente, sem URL configurável pelo usuário.

**Produção permanece bloqueada** por `production_authorized=false` em `config/asaas.php`, mesmo com `ASAAS_ENABLED=true` e `ASAAS_ENV=production`. Somente uma mudança revisada após autorização explícita pode liberar essa configuração. Os testes de produção usam respostas simuladas e substituem a configuração apenas na memória do processo de teste.

Não mudar o ambiente de registros existentes. Um lançamento vinculado ao Sandbox não pode ser promovido nem reemitido em produção. Faça homologação em instalação/banco de testes com dados fictícios. Antes de ativar produção, preserve e identifique os lançamentos de testes para não duplicar contas a receber.

## Endpoint e processamento do webhook

Endpoint final:

```text
POST https://clientes.anoar.com.br/webhooks/asaas
asaas-access-token: <mesmo valor privado de ASAAS_WEBHOOK_TOKEN>
Content-Type: application/json
```

Somente `webhooks/asaas` está dispensado de CSRF. Login e todas as demais rotas mantêm proteção. O endpoint dispensa login porque usa token próprio, comparado em tempo constante; token ausente, vazio ou incorreto retorna 401. Integração desativada retorna 503.

O endpoint persiste primeiro e retorna 200. A combinação ambiente + ID do evento é única. Reentregas retornam 200 sem duplicar. Mesmo ID com tipo ou pagamento diferente retorna 409. Payload inválido retorna 422 e tamanho acima de 256 KiB retorna 413. Eventos desconhecidos com envelope de cobrança válido são armazenados como `ignored`.

O banco guarda um envelope mínimo (`id`, `event`, `payment.id`), sem dados pessoais ou tokens de cartão. Nenhum valor/status do corpo recebido pode baixar o financeiro. O processador busca a cobrança diretamente na API e valida ambiente, referência, ID, cliente, valor e vencimento. Assim, notificações atrasadas não restauram um estado financeiro antigo.

Configure no painel Asaas Sandbox um webhook para essa URL, com envio sequencial, token privado e os eventos:

```text
PAYMENT_CREATED
PAYMENT_UPDATED
PAYMENT_CONFIRMED
PAYMENT_RECEIVED
PAYMENT_OVERDUE
PAYMENT_DELETED
PAYMENT_RESTORED
PAYMENT_REFUNDED
PAYMENT_REFUND_IN_PROGRESS
PAYMENT_RECEIVED_IN_CASH_UNDONE
PAYMENT_CHARGEBACK_REQUESTED
PAYMENT_PARTIALLY_REFUNDED
PAYMENT_REFUND_DENIED
PAYMENT_CHARGEBACK_DISPUTE
PAYMENT_AWAITING_CHARGEBACK_REVERSAL
PAYMENT_DUNNING_RECEIVED
```

A aplicação deve estar publicada e o cron instalado antes de habilitar o webhook. Habilitar apenas no painel não processa eventos no ANOAR.

Execução manual (na pasta `app`):

```sh
php artisan asaas:process-events --limit=100
```

Na ValueHost, configure um cron por minuto, com caminho de PHP 8.3 e usuário da hospedagem. Exemplo, adaptando o usuário e confirmando os caminhos:

```cron
* * * * * flock -n /home/USUARIO/domains/clientes.anoar.com.br/.deploy/asaas-events.lock /bin/bash -lc 'cd /home/USUARIO/domains/clientes.anoar.com.br/app && /usr/local/php83/bin/php artisan asaas:process-events --limit=100' >> /home/USUARIO/domains/clientes.anoar.com.br/app/storage/logs/asaas-events.log 2>&1
```

Não colocar esse log em `public_html`. O comando só lê/processa eventos do ambiente ativo, com bloqueios por linha. Aplicação financeira, auditoria e conclusão do evento ocorrem na mesma transação. Falhas ficam como `failed`, com tentativas e mensagem sem segredos, e são reprocessadas após cinco minutos. Monitore falhas recorrentes e a fila pendente; o código de saída é 1 se houver falha no lote.

Consulta operacional em banco privado:

```sql
SELECT id, environment, event_id, event, status, attempts, error, next_attempt_at
FROM asaas_events WHERE status IN ('pending', 'failed') ORDER BY id;
SELECT id, asaas_environment, asaas_reference, asaas_state, asaas_operation, asaas_error
FROM receivables WHERE asaas_state IN ('creating', 'uncertain', 'review');
```

Depois de corrigir configuração/dados, execute o comando novamente após a janela de retry. Se o vínculo financeiro não existir nesta instalação, o evento é `ignored`; não cria contas a receber automaticamente.

## Atualização da ValueHost

Esta entrega abre PR `develop` → `main`; não faz merge nem publica. O workflow de deploy e os scripts existentes permanecem preservados. O novo workflow `verify.yml` executa testes, TypeScript e build em pushes da develop e PRs, sem deploy.

1. Validar o PR e este roteiro; fazer backup do banco e dos arquivos privados. Deixar `ASAAS_ENABLED=false` durante a atualização.
2. Somente após aprovação e merge, aguardar o pacote da main em Releases. Usar o `pull-deploy.sh` **já instalado fora de app/public_html**, conforme o README. Não copiar a develop diretamente para produção.
3. Após o pacote aplicado, na pasta privada da aplicação:

```sh
cd "$HOME/domains/clientes.anoar.com.br/app"
composer install --no-dev --optimize-autoloader --no-interaction --prefer-dist
php artisan migrate --force
php artisan optimize:clear
php artisan route:list --path=asaas
```

O script de deploy já instala dependências; o comando acima permite conferir a instalação pelo `composer.lock`. Os assets vêm compilados pelo GitHub Actions. Não é necessário Node na hospedagem. Confirme PHP 8.3 e extensões exigidas pelo Composer.

4. Configurar `.env`, cron e webhook de Sandbox; só então habilitar `ASAAS_ENABLED=true`.
5. Conferir `/up`, autenticação e `/financeiro`. Executar um lote do processador e revisar logs/fila. Credenciais devem permanecer fora dos arquivos versionados e releases.

A migration é incremental: acrescenta campos/tabelas e troca a unicidade do ID de cobrança para ambiente + ID, sem remover registros. O `down()` dessa migration é bloqueado para preservar o histórico. Se a migração falhar no MariaDB (DDL não é transacional), interrompa o deploy e revise o estado antes de repetir. Restauração exige backup validado e manutenção; não usar `migrate:fresh`, `db:wipe` ou rollback de migrations antigas na hospedagem.

## Roteiro de testes Sandbox

Use uma instalação de homologação e dados fictícios válidos. Nenhum teste automatizado requer chave real. Não usar CPF/CNPJ de pessoas sem autorização.

1. `composer install`, `composer test`, `npm ci`, `npm run typecheck`, `npm run build`. Confirmar que não há falhas.
2. Com integração desativada, criar lançamento manual e baixar por Pix direto, dinheiro e transferência. Confirmar totais e impedir segunda baixa. Cadastrar também uma despesa para verificar o fluxo preservado.
3. Ativar Sandbox. Cliente sem documento ou com dígitos inválidos deve receber mensagem clara, sem emissão. Corrigir e criar uma cobrança Pix. Verificar cadastro automático, referência e fatura, sem campo `cus_`.
4. Criar outro lançamento do mesmo cliente: deve reutilizar o cadastro Asaas. Criar previamente um cliente no painel Sandbox e verificar reutilização por documento. Duplicidades no painel ou CPF/CNPJ duplicado entre clientes locais devem bloquear a emissão.
5. Repetir criação com boleto, cartão e escolha do cliente. Abrir a fatura de teste e copiar o link. Pagar cartão somente no ambiente Sandbox, com dados de teste indicados pelo Asaas. Verificar desktop, celular e temas claro/escuro.
6. Simular confirmação/recebimento pelo painel Sandbox ou endpoints oficiais de simulação. Confirmar evento persistido, executar o processador, verificar status remoto, bruto, taxas, líquido e data. `paid_at` e recebido real local devem continuar sem alteração.
7. Reenviar exatamente o mesmo evento pelos logs do webhook. Deve existir apenas uma linha e nenhum efeito duplicado. Enviar notificação atrasada: estado final deve corresponder à consulta atual da API.
8. Enviar sem token e com token incorreto: 401. Com token correto e payload inválido: 422. Confirmar que `/login` continua exigindo CSRF. Não enviar tokens reais em histórico de terminal ou logs públicos.
9. Em cobrança pendente, usar Recebimento externo, selecionar data e Pix direto/transferência/dinheiro. Conferir baixa externa no Sandbox e ausência de caixa real local. Desfazer baixa externa e verificar retorno ao estado pendente remoto.
10. Cancelar uma cobrança pendente pelo ANOAR; restaurar no painel e consultar. Pagamentos já confirmados/recebidos não podem ser cancelados por esse fluxo: estorno deve ser feito pelo painel autorizado.
11. Simular estorno integral, parcial, estorno em andamento, contestação e reversão da disputa. Conferir metadados e notificações. Nos testes simulados de produção, recebimentos ficam fora dos totais quando estornados/em revisão; no Sandbox os totais locais permanecem intocados.
12. Com mocks automatizados, provocar timeout depois da criação remota de cliente/cobrança e de baixa externa. Confirmar que uma nova ação não envia outro POST e que Consultar recupera o resultado. Zero/múltiplos resultados mantém bloqueio. Não interromper rede de produção para esse teste.
13. Tornar a API indisponível por mock: evento deve ficar `failed`, com retry, sem baixa. Corrigir a resposta e reprocessar; validar um único efeito financeiro/auditoria.
14. Confirmar bloqueio de vínculo de outro ambiente e IDs distintos de cliente por ambiente. `ASAAS_ENV=production` com o bloqueio padrão deve continuar sem emitir. Nunca usar chave real para testar esse bloqueio.
15. Após homologação, registrar evidências, limpar somente configuração de testes conforme política da equipe e manter registros financeiros/histórico preservados.

## Limitações e condições para produção

- Testes automatizados usam respostas simuladas. A conta real Sandbox, webhook HTTPS da hospedagem, permissões, notificações/custos Asaas e modos de pagamento precisam de homologação com a conta ANOAR. Credenciais não são fornecidas nesta entrega.
- Cobranças são integrais e avulsas; não há parcelamento, captura de cartão no ANOAR, split, antecipação, envio de estorno/contestação pela aplicação nem conciliação de extrato bancário. Estornos e disputas são acompanhados por API; ações financeiras correspondentes são realizadas no painel Asaas autorizado.
- Parcial/estorno em revisão não é contabilizado proporcionalmente. É segregado para revisão; o sistema não inventa uma baixa integral ou um saldo parcial. Confirmar política contábil e de tarifas antes de produção.
- Valor ou vencimento alterado no Asaas gera revisão, preservando o lançamento local. A correção deve ser feita com análise do lançamento e painel, seguida de consulta. Não sobrescrever valores automaticamente.
- A API não é tratada como fornecedora de chave idempotente para criação. A segurança vem da intenção persistida, reserva única e ausência de retry de escrita. Uma tentativa sem resultado visível não pode ser liberada automaticamente, pois pode aparecer mais tarde. Investigar no painel/suporte antes de qualquer recuperação administrativa. Não zerar `asaas_reference`, estado ou intenção para tentar novamente.
- Cliente com sincronização interrompida há mais de cinco minutos pode ser consultado novamente, sem novo cadastro remoto quando há incerteza. Mudança de documento, múltiplos resultados e ausência após tentativa exigem revisão. O mesmo documento não é duplicado automaticamente.
- O processador depende do cron e de monitoramento. Não existe tela dedicada de administração da fila; os estados de sincronização aparecem no financeiro e o diagnóstico detalhado fica em banco/log privado.
- Validar migrations e concorrência no MariaDB usado na hospedagem, carga de webhook, índices, limites de API, backup/restauração, contas de produção e segregação de dados de homologação.
- Para produção: resolver todas as falhas/riscos, concluir homologação, confirmar política de bruto/líquido/estornos e obter autorização explícita. Então revisar a liberação em `config/asaas.php`, trocar credenciais privadamente, configurar token/webhook de produção, limpar cache e monitorar uma cobrança piloto autorizada. Não liberar apenas alterando o `.env`.

## Fontes oficiais consultadas

- [Eventos de cobranças e payloads](https://docs.asaas.com/docs/webhook-para-cobrancas)
- [Idempotência e persistência antes do processamento](https://docs.asaas.com/docs/como-implementar-idempotencia-em-webhooks)
- [Listagem de clientes por documento](https://docs.asaas.com/reference/list-customers)
- [Criação de cliente](https://docs.asaas.com/reference/create-new-customer)
- [Criação de cobrança](https://docs.asaas.com/reference/criar-nova-cobranca)
- [Consulta por referência externa](https://docs.asaas.com/reference/listar-cobrancas)
- [Recebimento externo](https://docs.asaas.com/reference/confirm-cash-receipt)
- [Desfazer recebimento externo](https://docs.asaas.com/reference/undo-cash-receipt-confirmation)

## Validação desta entrega

Executada com PHP 8.3.12:

- SQLite em memória: **45 testes, 130 verificações**, sem falhas.
- MariaDB 10.11: **45 testes, 131 verificações**, sem falhas, incluindo migration incremental com registros preexistentes.
- `composer validate --strict`: válido; `composer audit`: sem alertas de vulnerabilidade.
- `npm run typecheck` e `npm run build`: concluídos.
- Playwright headless com Chromium: login, financeiro, formulário com cliente automático, ausência de ID manual, tema claro/escuro e viewport de 390 px, sem overflow da página nem erros JavaScript. A tabela mantém rolagem horizontal em telas pequenas.
- `git diff --check`: sem problemas de whitespace.

As consultas/escritas Asaas dos testes foram simuladas; não houve emissão real nem acesso à conta financeira ANOAR. O workflow de verificação reproduz SQLite, MariaDB, TypeScript e build no GitHub Actions.

## Arquivos criados e modificados

### Criados

- `.github/workflows/verify.yml`
- `app/Http/Controllers/AsaasWebhookController.php`
- `app/Services/AsaasBilling.php`
- `app/Services/AsaasCustomer.php`
- `app/Services/AsaasEvents.php`
- `app/Services/BrazilianDocument.php`
- `composer.lock`
- `database/migrations/2026_12_16_000004_complete_asaas_integration.php`
- `docs/asaas.md`
- `package-lock.json`
- `phpunit.xml`
- `resources/js/vite-env.d.ts`
- `tests/Feature/AsaasIntegrationTest.php`
- `tests/Feature/IncrementalMigrationTest.php`
- `tests/TestCase.php`
- `tsconfig.json`

### Modificados

- `.env.example`
- `.gitignore`
- `README.md`
- `app/Http/Controllers/AsaasController.php`
- `app/Http/Controllers/FinanceController.php`
- `app/Services/Asaas.php`
- `bootstrap/app.php`
- `composer.json`
- `config/asaas.php`
- `package.json`
- `resources/js/pages/Finance.tsx`
- `resources/js/style.css`
- `routes/console.php`
- `routes/web.php`

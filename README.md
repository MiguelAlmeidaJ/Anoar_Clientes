# ANOAR Clientes

Laravel 12 + Inertia + React + TypeScript. PHP 8.3+, Composer, Node para build local e MariaDB.

## Publicação ValueHost (pull HTTPS)

O GitHub Actions compila a main e publica um pacote público por SHA em Releases. Nunca inclua .env, dados de clientes ou credenciais em arquivos versionados. A hospedagem consulta a main por HTTPS e baixa somente o pacote correspondente. O script verifica SHA-256 e commit; o checksum detecta corrupção, não substitui a confiança no repositório e no workflow.

Desative o deploy nativo do DirectAdmin. Instale scripts/pull-deploy.sh fora de app e public_html em uma pasta privada, revise e execute manualmente antes de agendar via cron. O script exige bash, git, curl, tar, sha256sum, flock, rsync, composer e PHP. Preserva .env, storage e index.php público. Não remove arquivos antigos nem executa migrações automaticamente. Uma cópia parcial do código anterior fica em .deploy/previous; não é um rollback completo. Atualizações são feitas no local e podem causar indisponibilidade em caso de falha. Faça backup antes da primeira execução. Proteja a main.

Após a primeira publicação da autenticação, execute em app:

    php artisan migrate --force
    php artisan anoar:admin
    php artisan optimize:clear

Não há cadastro público; usuários criados neste estágio são administradores. Use HTTPS válido e SESSION_SECURE_COOKIE=true. Revogue credenciais potencialmente expostas.

## Desenvolvimento local

composer install; configure .env; php artisan key:generate; npm install; npm run build; php artisan migrate; php artisan anoar:admin; php artisan serve.

develop para desenvolvimento, main para publicação, commits agrupados por funcionalidade.

## Asaas opcional

Consulte [operação, webhook, atualização e roteiro Sandbox](docs/asaas.md). Produção bloqueada por padrão.

Validação: `composer install`, `composer test`, `npm ci`, `npm run typecheck`, `npm run build`. Testes usam API simulada e SQLite em memória, sem credenciais reais.

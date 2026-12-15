# ANOAR Clientes

Laravel 12 + Inertia + React + TypeScript. PHP 8.2+, Composer, Node para build local e MySQL/MariaDB.

## Instalação local

```bash
composer install
cp .env.example .env
php artisan key:generate
npm install
npm run build
php artisan migrate
php artisan anoar:admin
php artisan serve
```

Configure um banco exclusivo antes das migrações. O comando interativo anoar:admin cria um administrador com senha protegida por hash. Não existe cadastro público. Todos os usuários criados nesta fase são administradores. Os módulos do painel ainda estão em desenvolvimento.

## Publicação ValueHost

O workflow Build and deploy compila na main e envia para a estrutura existente app/ + public_html/. Configure os seis secrets SSH conforme o ambiente e desative o deploy nativo concorrente. Nunca envie .env ao GitHub.

Antes de acessar o login pela primeira vez, faça backup do banco e execute na pasta privada app:

```bash
php artisan migrate --force
php artisan anoar:admin
php artisan optimize:clear
```

Use HTTPS válido e SESSION_SECURE_COOKIE=true em produção. Revogue credenciais que possam ter sido expostas anteriormente. O workflow preserva .env, storage e o index.php público adaptado. Não executa migrações automaticamente nem remove arquivos antigos. Proteja main e restrinja a chave de deploy.

## Fluxo Git

develop para desenvolvimento, main para publicação, commits agrupados por funcionalidade.

# ANOAR Clientes

Fundação Laravel 12 + Inertia + React + TypeScript para hospedagem compartilhada DirectAdmin. PHP 8.2+ (preferencialmente 8.3 ou superior), Composer, Node para build local e MySQL.

## Desenvolvimento local

```bash
composer install
cp .env.example .env
php artisan key:generate
npm install
npm run build
php artisan serve
```

Configure o banco no `.env` antes de implementar persistência. A tela inicial é pública e não contém dados reais. Autenticação e módulos administrativos ainda não implementados.

## Deploy

A raiz web deve apontar exclusivamente para `public/`. Nunca envie `.env` ao GitHub. Gere os assets localmente; não é necessário manter Node rodando em produção. Valide extensões PHP, Composer, permissões e cron com o provedor antes do deploy.

## Fluxo Git

- `main`: versões estáveis.
- `develop`: desenvolvimento.
- Agrupar alterações relacionadas em commits funcionais; usar squash merge quando apropriado.

## Próximas etapas

Autenticação administrativa, clientes, serviços, contratos e integração DirectAdmin somente leitura com Login Key restrita. Não realizar operações sobre hospedagens reais antes da validação de permissões e testes.

## Automated deployment

Disable DirectAdmin automatic deployment before using GitHub Actions. Configure SSH_HOST, SSH_PORT, SSH_USERNAME, SSH_PRIVATE_KEY, SSH_KNOWN_HOSTS (verified host key) and DEPLOY_PATH. The workflow builds on main and publishes to the existing private app and public_html layout. It requires rsync and composer on the host. It preserves .env, storage, the public entrypoint and .htaccess. Database migrations and HTTPS validation remain manual until configured. No deletion of stale files is performed. Protect main and restrict the deploy key/account; SSH access to this shared account can affect other sites.

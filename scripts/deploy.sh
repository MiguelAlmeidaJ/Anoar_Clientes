#!/usr/bin/env bash
set -euo pipefail
root="${1:?Missing deployment root}"
[[ "$root" == "$HOME/domains/clientes.anoar.com.br" ]]
cd "$root/app"
test -f .env
test -s public/build/manifest.json
test -f "$root/public_html/index.php"
chmod 600 .env
mkdir -p storage/framework/{cache/data,sessions,views} storage/logs bootstrap/cache
composer install --no-dev --optimize-autoloader --no-interaction --prefer-dist
php artisan optimize:clear
# No automatic database migrations until migration and backup policy is configured.
php artisan route:list
# Publish hashed assets first; manifest last. Preserve existing assets for in-flight requests.
mkdir -p "$root/public_html/build"
rsync -a --exclude=manifest.json public/build/ "$root/public_html/build/"
install -m 644 public/build/manifest.json "$root/public_html/build/manifest.json.next"
mv -f "$root/public_html/build/manifest.json.next" "$root/public_html/build/manifest.json"
echo "Deployment files updated. Validate HTTPS and /up separately."

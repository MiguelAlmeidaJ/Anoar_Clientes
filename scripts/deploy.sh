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
rsync -a --chmod=D755,F644 --exclude=manifest.json public/build/ "$root/public_html/build/"
find "$root/public_html/build" -type d -exec chmod 755 {} +
find "$root/public_html/build" -type f -exec chmod 644 {} +
install -m 644 public/build/manifest.json "$root/public_html/build/manifest.json.next"
mv -f "$root/public_html/build/manifest.json.next" "$root/public_html/build/manifest.json"
php -r '$m=json_decode(file_get_contents($argv[1]),true,512,JSON_THROW_ON_ERROR); foreach($m as $entry){foreach(array_merge([$entry["file"]],$entry["css"]??[],$entry["assets"]??[]) as $file){echo $file,PHP_EOL;}}' "$root/public_html/build/manifest.json" | while IFS= read -r asset; do
  curl -fsS --max-time 20 -o /dev/null "https://clientes.anoar.com.br/build/$asset"
done
echo "Deployment files updated and public assets verified."

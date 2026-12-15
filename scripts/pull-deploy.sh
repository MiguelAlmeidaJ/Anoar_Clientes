#!/usr/bin/env bash
set -euo pipefail
umask 077
export PATH="/usr/local/php83/bin:$HOME/.local/bin:$HOME/bin:/usr/local/bin:/usr/bin:/bin:$PATH"
root="$HOME/domains/clientes.anoar.com.br"
repo="MiguelAlmeidaJ/Anoar_Clientes"
cd "$root"
test -f app/.env
test -f public_html/index.php
test ! -L app
test ! -L public_html
mkdir -p .deploy
exec 9>.deploy/lock
flock -n 9 || exit 0
sha=$(git ls-remote "https://github.com/$repo.git" refs/heads/main | cut -f1)
[[ "$sha" =~ ^[0-9a-f]{40}$ ]]
if [[ -f .deploy/current ]] && [[ "$(cat .deploy/current)" == "$sha" ]]; then exit 0; fi
tmp=$(mktemp -d "$root/.deploy/stage.XXXXXX")
trap 'rm -rf -- "$tmp"' EXIT
url="https://github.com/$repo/releases/download/deploy-$sha"
fetch() { curl --proto '=https' --proto-redir '=https' -fsSL --retry 2 --connect-timeout 15 --max-time 180 "$1" -o "$2"; }
if ! fetch "$url/anoar-clientes.tar.gz.sha256" "$tmp/anoar-clientes.tar.gz.sha256"; then
  echo "Build ainda indisponível para $sha; nenhuma alteração aplicada."
  exit 0
fi
fetch "$url/anoar-clientes.tar.gz" "$tmp/anoar-clientes.tar.gz"
(cd "$tmp" && sha256sum -c anoar-clientes.tar.gz.sha256)
mkdir "$tmp/source"
tar -xzf "$tmp/anoar-clientes.tar.gz" -C "$tmp/source"
test "$(cat "$tmp/source/DEPLOY_COMMIT")" = "$sha"
test -s "$tmp/source/public/build/manifest.json"
test -f "$tmp/source/scripts/deploy.sh"
test ! -e "$tmp/source/.env"
# Keep the previous code snapshot outside the document root; do not copy secrets.
mkdir -p .deploy/previous
rsync -a --exclude='/.env' --exclude='/.env.*' --exclude='/storage/' --exclude='/vendor/' --exclude='/bootstrap/cache/' --exclude='/.git/' app/ .deploy/previous/
rsync -a --exclude='/.env' --exclude='/.env.*' --exclude='/storage/' --exclude='/vendor/' --exclude='/bootstrap/cache/' --exclude='/.git/' "$tmp/source/" app/
bash app/scripts/deploy.sh "$root"
curl -fsS --max-time 20 https://clientes.anoar.com.br/up >/dev/null
printf '%s\n' "$sha" > .deploy/current.next
mv .deploy/current.next .deploy/current
echo "Publicado: $sha"

#!/usr/bin/env bash
# Test de bout en bout de pull-deploy.sh (mode « static ») sur Linux :
# dépôt simulé, branche de release, serveur web local sur la version active.
set -Eeuo pipefail
HERE="$(cd "$(dirname "$0")" && pwd)"
W="$(mktemp -d)"; trap 'kill "${WEB_PID:-0}" 2>/dev/null || true; rm -rf "$W"' EXIT
export HOME="$W/home"; mkdir -p "$HOME"
git config --global user.email test@example.test; git config --global user.name test; git config --global init.defaultBranch main

ORIGIN="$W/origin.git"; git init -q --bare "$ORIGIN"
publish() { # $1 = nom de l'asset, $2 = contenu index (vide = page cassée)
  local d="$W/pub"; rm -rf "$d"; mkdir -p "$d/site/assets" "$d/deploy"
  cp "$HERE/pull-deploy.sh" "$d/deploy/"
  echo "console.log('$1')" > "$d/site/assets/$1.js"
  if [ "${2:-ok}" = ok ]; then echo "<html><script src=\"/assets/$1.js\"></script></html>" > "$d/site/index.html"
  else echo "<html>page sans asset</html>" > "$d/site/index.html"; fi
  git -C "$d" init -q && git -C "$d" add -A && git -C "$d" commit -qm "release $1" && git -C "$d" push -q --force "$ORIGIN" HEAD:refs/heads/release/production
}

BASE="$HOME/app"; PORT=18765
cat > "$W/app.conf" <<EOF
KIND=static
REPO_URL=$ORIGIN
BRANCH=release/production
SOURCE_DIR=$HOME/deploy-src/app
BASE_DIR=$BASE
HEALTHCHECK_URL=http://127.0.0.1:$PORT/current/site
KEEP=2
EOF
run() { bash "$HOME/deploy-src/app/deploy/pull-deploy.sh" "$W/app.conf" "$@"; }

# Serveur web qui résout le lien « current » à chaque requête, comme Apache
mkdir -p "$BASE"
python3 -m http.server "$PORT" --bind 127.0.0.1 --directory "$BASE" >/dev/null 2>&1 &
WEB_PID=$!; sleep 1
URL="http://127.0.0.1:$PORT/current/site/"
ok() { echo "OK $1"; }
ko() { echo "ÉCHEC $1"; exit 1; }
serves() { curl -fsS "$URL" | grep -q "$1.js"; }

publish v1
git clone -q --depth 1 --branch release/production "$ORIGIN" "$HOME/deploy-src/app"
run; [ "$(basename "$(readlink "$BASE/current")")" = "$(cat "$BASE/.deployed")" ] || ko "1 : lien current incorrect"
serves v1 && ok "1 : première version en ligne" || ko "1 : v1 non servie"

run; [ "$(wc -l < "$BASE/deploy.log")" -eq 2 ] && ok "2 : aucune action sans nouvelle version" || ko "2 : redéploiement inutile"

publish v2; run; serves v2 && ok "3 : nouvelle version déployée (bascule atomique)" || ko "3 : v2 non servie"

publish v3 broken
if run; then echo "ÉCHEC : une version cassée a été acceptée"; exit 1; fi
serves v2 && ok "4 : version cassée refusée, retour automatique à v2" || ko "4 : pas de retour à v2"

publish v4; run; serves v4 || ko "5 : v4 non servie"; run --rollback; serves v2 && ok "5 : retour manuel à la version précédente" || ko "5 : retour manuel inopérant"
n=$(ls -1 "$BASE/releases" | wc -l); { [ "$n" -le 3 ] && [ -d "$(cat "$BASE/.previous")" ]; } && ok "6 : anciennes versions nettoyées, version de secours conservée ($n)" || ko "6 : nettoyage incorrect ($n)"

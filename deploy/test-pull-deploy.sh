#!/usr/bin/env bash
# Test de bout en bout de pull-deploy.sh (mode « static ») sur Linux :
# dépôt simulé, branche de release, serveur web local sur public_html.
# Arborescence vérifiée : le code vit hors de public_html, qui ne contient
# que des liens symboliques vers <app>/current/site.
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

BASE="$HOME/remontada/app"; WEBROOT="$HOME/public_html"; PORT=18765
conf() { # $1 = fichier, $2 = lien public, $3 = BASE_DIR, $4 = chemin web (app), $5 = GO_LIVE (yes)
  {
    echo "KIND=static"
    echo "REPO_URL=$ORIGIN"
    echo "BRANCH=release/production"
    echo "SOURCE_DIR=$HOME/remontada/src/app"
    echo "BASE_DIR=$3"
    echo "PUBLIC_LINK=$2"
    echo "HEALTHCHECK_URL=http://127.0.0.1:$PORT/${4:-app}"
    echo "KEEP=2"
    echo "GO_LIVE=${5:-yes}"
  } > "$1"
}
conf "$W/app.conf" "$WEBROOT/app" "$BASE"
run() { bash "$HOME/remontada/src/app/deploy/pull-deploy.sh" "${CONF:-$W/app.conf}" "$@"; }

# Serveur web sur public_html qui suit les liens à chaque requête, comme Apache.
# cPanel crée un dossier vide à la création du sous-domaine : le script doit le remplacer.
mkdir -p "$WEBROOT/app"
python3 -m http.server "$PORT" --bind 127.0.0.1 --directory "$WEBROOT" >/dev/null 2>&1 &
WEB_PID=$!; sleep 1
URL="http://127.0.0.1:$PORT/app/"
ok() { echo "OK $1"; }
ko() { echo "ÉCHEC $1"; exit 1; }
serves() { curl -fsS "$URL" | grep -q "$1.js"; }

publish v1
git clone -q --depth 1 --branch release/production "$ORIGIN" "$HOME/remontada/src/app"
# Session au umask restrictif (ex. après « umask 077 ») : Apache doit quand même lire le site.
( umask 077; run ); [ "$(basename "$(readlink "$BASE/current")")" = "$(cat "$BASE/.deployed")" ] || ko "1 : lien current incorrect"
serves v1 && ok "1 : première version en ligne" || ko "1 : v1 non servie"
if [ -L "$WEBROOT/app" ] && [ "$(readlink "$WEBROOT/app")" = "$BASE/current/site" ] && [ -z "$(find "$WEBROOT" -mindepth 1 ! -type l)" ]; then
  ok "1 : public_html ne contient que le lien app -> current/site"
else ko "1 : public_html incorrect"; fi
o() { local m; m="$(stat -c %a "$1")"; echo "${m: -1}"; }   # droits « autres » (Apache)
web_readable() { # $1 = version installée
  local d
  for d in "$BASE" "$BASE/releases" "$1" "$1/site" "$1/site/assets"; do [ $(( $(o "$d") & 1 )) -ne 0 ] || return 1; done
  [ $(( $(o "$1/site/index.html") & 4 )) -ne 0 ] && [ "$(o "$1/deploy/pull-deploy.sh")" = 0 ]
}
web_readable "$(readlink "$BASE/current")" \
  && ok "1 : droits : site lisible par Apache malgré umask 077, reste de la version privé" || ko "1 : droits incorrects"

run; [ "$(wc -l < "$BASE/deploy.log")" -eq 3 ] && ok "2 : aucune action sans nouvelle version" || ko "2 : redéploiement inutile"

publish v2; run; serves v2 && ok "3 : nouvelle version déployée (bascule atomique)" || ko "3 : v2 non servie"

publish v3 broken
if run; then echo "ÉCHEC : une version cassée a été acceptée"; exit 1; fi
serves v2 && ok "4 : version cassée refusée, retour automatique à v2" || ko "4 : pas de retour à v2"

publish v4; run; serves v4 || ko "5 : v4 non servie"; run --rollback; serves v2 && ok "5 : retour manuel à la version précédente" || ko "5 : retour manuel inopérant"
n=$(ls -1 "$BASE/releases" | wc -l); { [ "$n" -le 3 ] && [ -d "$(cat "$BASE/.previous")" ]; } && ok "6 : anciennes versions nettoyées, version de secours conservée ($n)" || ko "6 : nettoyage incorrect ($n)"

# 7. Un vrai dossier non vide dans public_html n'est jamais supprimé
mkdir -p "$WEBROOT/autre" && echo garde > "$WEBROOT/autre/index.html"
conf "$W/autre.conf" "$WEBROOT/autre" "$HOME/remontada/autre"
if CONF="$W/autre.conf" run >/dev/null 2>&1; then ko "7 : dossier non vide remplacé"; fi
[ "$(cat "$WEBROOT/autre/index.html")" = garde ] && ok "7 : dossier non vide de public_html laissé intact" || ko "7 : contenu perdu"

# 8. Le code ne doit jamais être installé dans public_html
conf "$W/dedans.conf" "$WEBROOT/dedans" "$WEBROOT/code"
if CONF="$W/dedans.conf" run >/dev/null 2>&1; then ko "8 : code accepté dans public_html"; fi
{ [ ! -e "$WEBROOT/dedans" ] && [ ! -e "$WEBROOT/code" ]; } && ok "8 : installation du code dans public_html refusée" || ko "8 : public_html modifié"

# 9. Préparation (GO_LIVE=no) : le site actuel de public_html reste servi,
#    la nouvelle version est installée et vérifiée sur le serveur seulement.
mkdir -p "$WEBROOT/bo/assets" && echo '<html><script src="/assets/ancien.js"></script></html>' > "$WEBROOT/bo/index.html"
echo "console.log('ancien')" > "$WEBROOT/bo/assets/ancien.js"
conf "$W/bo.conf" "$WEBROOT/bo" "$HOME/remontada/bo" bo no
BO="http://127.0.0.1:$PORT/bo/"
CONF="$W/bo.conf" run >/dev/null || ko "9 : préparation refusée"
{ [ -d "$WEBROOT/bo" ] && [ ! -L "$WEBROOT/bo" ] && curl -fsS "$BO" | grep -q ancien.js && [ -s "$HOME/remontada/bo/.deployed" ]; }   && ok "9 : préparation : nouvelle version installée, site actuel toujours servi" || ko "9 : préparation incorrecte"

# 10. Bascule : l'ancien site part dans legacy/, GO_LIVE=yes, le lien remplace le dossier
mkdir -p "$HOME/remontada/legacy" && mv "$WEBROOT/bo" "$HOME/remontada/legacy/bo"
conf "$W/bo.conf" "$WEBROOT/bo" "$HOME/remontada/bo" bo yes
CONF="$W/bo.conf" run >/dev/null || ko "10 : bascule refusée"
CONF="$W/bo.conf" run --check >/dev/null || ko "10 : --check en échec après bascule"
{ [ -L "$WEBROOT/bo" ] && curl -fsS "$BO" | grep -q v4.js; } && ok "10 : bascule : public_html/bo -> nouvelle version, --check OK" || ko "10 : bascule incorrecte"

# 11. Retour à l'ancien site en deux commandes
rm "$WEBROOT/bo" && mv "$HOME/remontada/legacy/bo" "$WEBROOT/bo"
curl -fsS "$BO" | grep -q ancien.js && ok "11 : retour à l'ancien site" || ko "11 : retour impossible"

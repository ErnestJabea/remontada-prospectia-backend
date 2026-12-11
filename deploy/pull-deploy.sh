#!/usr/bin/env bash
# =============================================================================
#  Déploiement « pull » pour cPanel — Remontada Prospectia
#
#  Le serveur va chercher la dernière version publiée par GitHub Actions sur la
#  branche release/<environnement>, l'installe dans un nouveau dossier, bascule
#  dessus de façon atomique (lien symbolique « current »), vérifie que le site
#  répond, et revient automatiquement à la version précédente sinon.
#  GitHub n'a besoin d'aucun accès au serveur ; le serveur n'a qu'une clé en
#  lecture seule (deploy key) sur le dépôt.
#
#  Usage (cron, toutes les 5 minutes) :
#    */5 * * * * bash $HOME/remontada/src/<app>/deploy/pull-deploy.sh $HOME/remontada/conf/<app>.conf
#
#  Arborescence : tout le code vit HORS de public_html ; public_html ne contient
#  que des liens symboliques vers le dossier web de la version active :
#    ~/remontada/<app>/releases/<commit>/     versions installées
#    ~/remontada/<app>/current -> releases/<commit>
#    ~/public_html/<app> -> ~/remontada/<app>/current/public   (laravel)
#    ~/public_html/<app> -> ~/remontada/<app>/current/site     (static)
#
#  Fichier de configuration (variables bash) :
#    KIND=laravel | static
#    REPO_URL=git@github-remontada-api:ErnestJabea/remontada-prospectia-backend.git
#    BRANCH=release/production
#    SOURCE_DIR=$HOME/remontada/src/api              # clone léger de la branche
#    BASE_DIR=$HOME/remontada/api                    # releases/, shared/, current
#    PUBLIC_LINK=$HOME/public_html/remontada-api     # lien créé/vérifié par le script
#    HEALTHCHECK_URL=https://remontada-api-test.ippc-cm.com/api/v1/health
#    PHP_BIN=/usr/local/bin/php                      # laravel uniquement (PHP 8.3+)
#    KEEP=5                                          # versions conservées
#    GO_LIVE=no                                      # préparation (voir plus bas) ; yes = en ligne
#
#  GO_LIVE=no (préparation, avant la bascule) : la version est installée et
#  vérifiée sur le serveur seulement (Laravel : php artisan remontada:check ;
#  statique : index.html et ses fichiers présents). Aucune vérification par
#  l'adresse publique, et un dossier existant de public_html est conservé tel
#  quel : le site actuel continue de fonctionner.
#  GO_LIVE=yes (par défaut) : vérification par l'adresse publique et retour
#  automatique à la version précédente en cas d'échec.
#
#  Options : --force (redéploie même version), --rollback (revient à la précédente),
#            --check (vérifie la version active, y compris par l'adresse publique)
# =============================================================================
set -Eeuo pipefail
# Droits prévisibles quel que soit le umask de la session (cron, SSH) : le code
# reste privé, seul le dossier web est rendu lisible par Apache (voir plus bas).
umask 027

CONF="${1:?Chemin du fichier de configuration attendu}"
ACTION="${2:-}"

# Le script se trouve dans le dépôt qu'il met à jour : on s'exécute depuis une
# copie temporaire pour ne jamais lire un fichier en cours de remplacement.
if [ -z "${PULL_DEPLOY_COPY:-}" ]; then
  tmp="$(mktemp "${TMPDIR:-/tmp}/pull-deploy.XXXXXX")"
  cp "$0" "$tmp"
  PULL_DEPLOY_COPY="$tmp" exec bash "$tmp" "$@"
fi
trap 'rm -f "$PULL_DEPLOY_COPY"' EXIT

# shellcheck source=/dev/null
source "$CONF"
: "${KIND:?}" "${REPO_URL:?}" "${BRANCH:?}" "${SOURCE_DIR:?}" "${BASE_DIR:?}" "${HEALTHCHECK_URL:?}"
KEEP="${KEEP:-5}"
PHP_BIN="${PHP_BIN:-php}"
GO_LIVE="${GO_LIVE:-yes}"
if [ "$KIND" = laravel ]; then WEB_SUBDIR=public; else WEB_SUBDIR=site; fi
# Le code ne doit jamais être installé dans le dossier web (public_html).
if [ -n "${PUBLIC_LINK:-}" ]; then
  case "$BASE_DIR/" in "$(dirname "$PUBLIC_LINK")/"*)
    echo "ÉCHEC : le code ($BASE_DIR) doit rester hors de $(dirname "$PUBLIC_LINK")" >&2; exit 1 ;;
  esac
fi
LOG="$BASE_DIR/deploy.log"
mkdir -p "$BASE_DIR/releases"

log() { printf '%s [%s] %s\n' "$(date '+%Y-%m-%d %H:%M:%S')" "$(basename "$BASE_DIR")" "$*" | tee -a "$LOG"; }
fail() { log "ÉCHEC : $*"; exit 1; }
if [ "$KIND" = laravel ] && ! command -v "$PHP_BIN" >/dev/null 2>&1; then
  fail "PHP introuvable : $PHP_BIN (corriger PHP_BIN dans $CONF ; sur CloudLinux : /usr/local/bin/php)"
fi

# Un seul déploiement à la fois (mkdir est atomique, flock n'existe pas partout).
LOCK="$BASE_DIR/.deploy.lock"
if ! mkdir "$LOCK" 2>/dev/null; then
  # Verrou abandonné depuis plus d'une heure : on le reprend.
  if [ -n "$(find "$LOCK" -maxdepth 0 -mmin +60 2>/dev/null)" ]; then rm -rf "$LOCK"; mkdir "$LOCK"; else exit 0; fi
fi
trap 'rm -rf "$LOCK"; rm -f "$PULL_DEPLOY_COPY"' EXIT

# Vérification sur le serveur seulement, sans passer par l'adresse publique.
local_check() { # $1 = dossier de la version
  if [ "$KIND" = laravel ]; then
    ( cd "$1" && "$PHP_BIN" artisan remontada:check ) >> "$LOG" 2>&1
  else
    local asset
    asset="$(grep -oE '/assets/[^"]+\.js' "$1/site/index.html" | head -1 || true)"
    [ -n "$asset" ] && [ -s "$1/site$asset" ]
  fi
}

health() {
  [ "$GO_LIVE" = yes ] || { local_check "$BASE_DIR/current"; return; }
  local _attempt
  for _attempt in 1 2 3 4 5 6; do
    if [ "$KIND" = laravel ]; then
      curl -fsS --max-time 10 "$HEALTHCHECK_URL" 2>/dev/null | grep -q '"status":"ok"' && return 0
    else
      local asset
      asset="$(grep -oE '/assets/[^"]+\.js' "$BASE_DIR/current/site/index.html" | head -1 || true)"
      [ -n "$asset" ] || return 1   # page sans script : version invalide
      curl -fsS --max-time 10 -H 'Cache-Control: no-cache' "$HEALTHCHECK_URL/?v=$(date +%s)" 2>/dev/null | grep -qF "$asset" \
        && curl -fsS -o /dev/null --max-time 10 "$HEALTHCHECK_URL$asset" && return 0
    fi
    sleep 5
  done
  return 1
}

switch_to() { ln -sfn "$1" "$BASE_DIR/current.tmp" && mv -Tf "$BASE_DIR/current.tmp" "$BASE_DIR/current"; }

# public_html ne contient que le lien vers <BASE_DIR>/current/<dossier web>.
# Ce lien ne change jamais : c'est « current » qui bascule d'une version à l'autre.
ensure_public_link() {
  [ -n "${PUBLIC_LINK:-}" ] || return 0
  local target="$BASE_DIR/current/$WEB_SUBDIR"
  if [ -L "$PUBLIC_LINK" ]; then
    [ "$(readlink "$PUBLIC_LINK")" = "$target" ] && return 0
  elif [ -d "$PUBLIC_LINK" ] && [ "$GO_LIVE" != yes ] && [ -n "$(ls -A "$PUBLIC_LINK")" ]; then
    return 0   # préparation : le site actuel reste en place jusqu'à la bascule
  elif [ -d "$PUBLIC_LINK" ]; then
    # cPanel crée un dossier vide à la création du sous-domaine : on le remplace.
    # Un dossier non vide n'est jamais supprimé.
    rmdir "$PUBLIC_LINK" 2>/dev/null || fail "$PUBLIC_LINK est un vrai dossier non vide : déplacer son contenu hors de public_html, puis relancer"
  elif [ -e "$PUBLIC_LINK" ]; then
    fail "$PUBLIC_LINK existe et n'est pas un dossier"
  fi
  mkdir -p "$(dirname "$PUBLIC_LINK")"
  ln -sfn "$target" "$PUBLIC_LINK.tmp" && mv -Tf "$PUBLIC_LINK.tmp" "$PUBLIC_LINK"
  log "Lien public : $PUBLIC_LINK -> $target"
}
ensure_public_link

if [ "$ACTION" = "--check" ]; then
  [ -e "$BASE_DIR/current" ] || fail "aucune version installée"
  local_check "$BASE_DIR/current" || fail "vérification sur le serveur (détail dans $LOG)"
  GO_LIVE=yes
  health || fail "$HEALTHCHECK_URL ne sert pas la version active"
  log "Vérification OK : version $(cat "$BASE_DIR/.deployed" 2>/dev/null || true) servie par $HEALTHCHECK_URL"; exit 0
fi

if [ "$ACTION" = "--rollback" ]; then
  prev="$(cat "$BASE_DIR/.previous" 2>/dev/null || true)"
  [ -n "$prev" ] && [ -d "$prev" ] || fail "aucune version précédente disponible"
  switch_to "$prev"; basename "$prev" > "$BASE_DIR/.deployed"
  log "Retour manuel à $(basename "$prev")"; exit 0
fi

# 1. Récupération de la dernière version publiée (clone léger, lecture seule)
if [ ! -d "$SOURCE_DIR/.git" ]; then
  git clone -q --depth 1 --branch "$BRANCH" "$REPO_URL" "$SOURCE_DIR" || fail "clone impossible de $REPO_URL ($BRANCH)"
fi
git -C "$SOURCE_DIR" fetch -q --depth 1 origin "$BRANCH" || fail "lecture impossible de la branche $BRANCH"
NEW="$(git -C "$SOURCE_DIR" rev-parse FETCH_HEAD)"
CURRENT="$(cat "$BASE_DIR/.deployed" 2>/dev/null || true)"
[ "$NEW" = "$CURRENT" ] && [ "$ACTION" != "--force" ] && exit 0

REL="$BASE_DIR/releases/$NEW"
MODE_LABEL=""; [ "$GO_LIVE" = yes ] || MODE_LABEL=" — mode préparation"
log "Nouvelle version $NEW ($(git -C "$SOURCE_DIR" log -1 --format=%s FETCH_HEAD))$MODE_LABEL"
rm -rf "$REL" && mkdir -p "$REL"
git -C "$SOURCE_DIR" archive FETCH_HEAD | tar -x -C "$REL" || fail "extraction de la version"
# Apache (autre utilisateur que le compte) doit traverser le chemin et lire le
# dossier web ; le reste de la version (vendor, config, .env) reste privé.
chmod go+x "$(dirname "$BASE_DIR")" "$BASE_DIR" "$BASE_DIR/releases" "$REL"
chmod -R go+rX "$REL/$WEB_SUBDIR" 2>/dev/null || true

# 2. Préparation selon le type d'application
if [ "$KIND" = laravel ]; then
  mkdir -p "$BASE_DIR/shared/storage/"{app/private,framework/cache/data,framework/sessions,framework/views,logs}
  [ -f "$BASE_DIR/shared/.env" ] || fail "créer d'abord $BASE_DIR/shared/.env (voir le guide)"
  rm -rf "$REL/storage"
  ln -s "$BASE_DIR/shared/storage" "$REL/storage"
  ln -s "$BASE_DIR/shared/.env" "$REL/.env"
  # Valide le .env et la configuration AVANT toute bascule.
  (
    cd "$REL" || exit 1
    # Suspension temporaire en recette, y compris avec APP_ENV=production.
    # Le .env partagé reste intact ; production conserve sa configuration.
    if [ "$BRANCH" = release/staging ]; then
      case "${STAGING_LOGIN_LOCKOUT_DISABLED:-true}" in
        true|false) export LOGIN_LOCKOUT_DISABLED="${STAGING_LOGIN_LOCKOUT_DISABLED:-true}" ;;
        *) echo "STAGING_LOGIN_LOCKOUT_DISABLED doit valoir true ou false" >&2; exit 1 ;;
      esac
    fi
    "$PHP_BIN" artisan config:cache >/dev/null && "$PHP_BIN" artisan about --only=environment >/dev/null
  ) \
    || { rm -rf "$REL"; fail "configuration Laravel invalide, version non activée"; }
  # PHP, .env, base (schéma), droits et réponse de l'API : bloquant avant toute bascule.
  local_check "$REL" || { rm -rf "$REL"; fail "php artisan remontada:check a échoué (détail dans $LOG), version non activée"; }
else
  [ -f "$REL/site/index.html" ] || { rm -rf "$REL"; fail "version sans site/index.html"; }
fi

# 3. Bascule atomique, puis vérification en ligne
PREV="$(readlink "$BASE_DIR/current" 2>/dev/null || true)"
switch_to "$REL"
if health; then
  [ -n "$PREV" ] && echo "$PREV" > "$BASE_DIR/.previous"
  echo "$NEW" > "$BASE_DIR/.deployed"
  if [ "$GO_LIVE" = yes ]; then log "En ligne : $NEW"; else log "Prête (préparation, vérifiée sur le serveur) : $NEW"; fi
else
  if [ -n "$PREV" ] && [ -d "$PREV" ]; then switch_to "$PREV"; log "Retour automatique à $(basename "$PREV")"; fi
  echo "$NEW" > "$BASE_DIR/.failed"
  rm -rf "$REL"
  fail "la vérification $HEALTHCHECK_URL n'a pas répondu correctement"
fi

# 4. Mise à jour du script lui-même et ménage
git -C "$SOURCE_DIR" checkout -q --force FETCH_HEAD
# On garde toujours la version active et la version de secours (.previous).
KEEP_CURRENT="$(readlink -f "$BASE_DIR/current")"
KEEP_PREVIOUS="$(readlink -f "$(cat "$BASE_DIR/.previous" 2>/dev/null || echo /nonexistent)" 2>/dev/null || true)"
ls -1dt "$BASE_DIR"/releases/*/ 2>/dev/null | tail -n +"$((KEEP + 1))" | while read -r old; do
  old="$(readlink -f "$old")"
  [ "$old" = "$KEEP_CURRENT" ] || [ "$old" = "$KEEP_PREVIOUS" ] || rm -rf "$old"
done

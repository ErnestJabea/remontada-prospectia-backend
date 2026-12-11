#!/usr/bin/env bash
# Exerce le vrai déploiement avec un Artisan simulé, sans base ni serveur public.
set -Eeuo pipefail
HERE="$(cd "$(dirname "$0")" && pwd)"
W="$(mktemp -d)"
trap 'rm -rf "$W"' EXIT
export GIT_CONFIG_GLOBAL=/dev/null GIT_CONFIG_NOSYSTEM=1
export GIT_AUTHOR_NAME=test GIT_COMMITTER_NAME=test
export GIT_AUTHOR_EMAIL=test@example.test GIT_COMMITTER_EMAIL=test@example.test
unset LOGIN_LOCKOUT_DISABLED STAGING_LOGIN_LOCKOUT_DISABLED

mkdir -p "$W/repo/public"
touch "$W/repo/public/index.php"
git -C "$W/repo" init -q
git -C "$W/repo" add .
git -C "$W/repo" commit -qm fixture
git -C "$W/repo" branch release/staging
git -C "$W/repo" branch release/production

cat > "$W/php" <<'PHP'
#!/usr/bin/env bash
set -eu
case "$2" in
  config:cache)
    # Simule la priorité de l'environnement du processus sur le .env Laravel.
    value="${LOGIN_LOCKOUT_DISABLED-$(sed -n 's/^LOGIN_LOCKOUT_DISABLED=//p' .env)}"
    printf '%s' "$value" > cached-lockout
    ;;
  about|remontada:check) test -s cached-lockout ;;
  *) exit 1 ;;
esac
PHP
chmod +x "$W/php"

check() { # nom, branche, valeur .env, override recette, valeur attendue
  local name="$1" branch="$2" env_value="$3" override="$4" expected="$5"
  local base="$W/$name"
  mkdir -p "$base/shared"
  printf 'LOGIN_LOCKOUT_DISABLED=%s\n' "$env_value" > "$base/shared/.env"
  cat > "$W/$name.conf" <<EOF
KIND=laravel
REPO_URL='$W/repo'
BRANCH='$branch'
SOURCE_DIR='$W/src-$name'
BASE_DIR='$base'
HEALTHCHECK_URL=http://unused.invalid
PHP_BIN='$W/php'
GO_LIVE=no
STAGING_LOGIN_LOCKOUT_DISABLED='$override'
EOF
  if [ "$expected" = invalid ]; then
    if bash "$HERE/pull-deploy.sh" "$W/$name.conf"; then
      echo 'ÉCHEC : configuration invalide acceptée'; exit 1
    fi
    test ! -e "$base/current"
  else
    bash "$HERE/pull-deploy.sh" "$W/$name.conf"
    test "$(cat "$base/current/cached-lockout")" = "$expected"
  fi
  test "$(cat "$base/shared/.env")" = "LOGIN_LOCKOUT_DISABLED=$env_value"
  echo "OK : $name"
}

check staging-default release/staging false '' true
check staging-reenabled release/staging true false false
check production-enabled release/production false '' false
check production-explicit-disable release/production true '' true
check staging-invalid release/staging false invalid invalid

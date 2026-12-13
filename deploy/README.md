# Mise en ligne sur cPanel — le serveur va chercher les versions sur GitHub

Ce guide est identique dans les trois dépôts (API, backoffice, PWA).

## Principe

```
 PR ──► CI verte ──► merge sur main ──► « Release » publie la version construite
                                          sur la branche release/staging (auto)
                                          ou release/production (à la main, approbation)
                                                       │
 Serveur cPanel  ◄── cron toutes les 5 min : deploy/pull-deploy.sh
   1. lit la branche avec une clé en LECTURE SEULE (deploy key)
   2. installe la version dans releases/<commit>, hors de public_html
   3. la vérifie sur le serveur (PHP, .env, base, droits, réponse de l'API)
   4. bascule le lien « current » d'un coup
   5. vérifie que le site répond — sinon revient à la version précédente
```

GitHub n'a **aucun accès** au serveur et ne stocke **aucun secret** cPanel. Les secrets de l'application (base de données, JWT, SMTP) restent dans le `.env` du serveur.

## Sous-domaines (inchangés)

| Application | Dépôt | Sous-domaine | Racine web (cPanel → *Domains*) |
|---|---|---|---|
| API | `remontada-prospectia-backend` | `remontada-api-test.ippc-cm.com` | `public_html/remontada-api` (lien) |
| Backoffice | `remontada-backoffice` | `remontada-prospectia-backoffice.ippc-cm.com` | **inchangée** : son dossier actuel dans `public_html` |
| PWA terrain | `remontada-pwa` | `remontada-prospectia.ippc-cm.com` | **inchangée** : son dossier actuel dans `public_html` |

Dossiers relevés dans cPanel → *Domains*, colonne *Document Root* (`uapi DomainInfo domains_data`). L'API, autrefois sur un VPS, est recréée sur cPanel sous le **même nom**.

## Arborescence sur le serveur

Tout le code vit **hors** de `public_html`, qui ne contient **que des liens symboliques** (créés et vérifiés par le script) :

```
~/remontada/
├── conf/      api.conf  bo.conf  pwa.conf
├── src/       copies légères des branches release
├── data/uploads/                                   pièces jointes (hors versions)
├── legacy/    anciens sites, gardés pour revenir en arrière
├── api/   releases/<commit>/  shared/(.env, storage/)  current -> releases/<commit>
├── bo/    releases/  current
└── pwa/   releases/  current

~/public_html/
├── remontada-api  -> ~/remontada/api/current/public
├── remontada-prospectia-backoffice   -> ~/remontada/bo/current/site      (après la bascule)
└── remontada-prospectia  -> ~/remontada/pwa/current/site     (après la bascule)
```

Les liens de `public_html` ne changent jamais : c'est `current` qui passe d'une version à l'autre. Pour l'API, seul `public/` est exposé ; `.env`, `vendor/` et `storage/` restent inaccessibles depuis le web. Apache suit ces liens (`SymLinksIfOwnerMatch`, actif par défaut sur cPanel) car lien et cible appartiennent au même utilisateur.

Garde-fous du script : un dossier **vide** (créé par cPanel avec le sous-domaine) est remplacé par le lien ; un dossier **non vide** n'est jamais supprimé ; un code placé dans `public_html` est refusé.

## Deux modes : préparation, puis mise en ligne

| `GO_LIVE` | Ce que fait le script | Sites actuels |
|---|---|---|
| `no` (préparation) | installe chaque nouvelle version et la vérifie **sur le serveur seulement** : `php artisan remontada:check` pour l'API, présence de `index.html` et de ses fichiers pour les frontends | **intacts** : le dossier actuel de `public_html` est conservé |
| `yes` (en ligne) | crée le lien dans `public_html`, vérifie par l'adresse publique, revient seul à la version précédente si elle ne répond pas | remplacés par le lien |

`php artisan remontada:check` contrôle : version et extensions PHP, `APP_KEY`, secrets JWT, origines autorisées, `APP_DEBUG`/cookies en production, configuration e-mail, droits d'écriture (`storage`, pièces jointes), connexion à la base, **compatibilité du schéma** (chaque table et colonne attendue par le code) et réponse de l'API à travers toute la pile Laravel. Une seule ligne « ÉCHEC » bloque la version.

## 1. GitHub (une fois par dépôt)

1. *Settings → Environments* : créer `production` et cocher **Required reviewers** (toi). `staging` est créé automatiquement.
2. Backoffice et PWA — *Environments → production → Variables* : `VITE_API_URL` = `https://remontada-api-test.ippc-cm.com/api/v1` (déjà fait pour `staging`).
3. *Settings → Deploy keys → Add deploy key* : coller la clé publique générée à l'étape 2.2, **sans** cocher « Allow write access ».

## 2. Serveur cPanel (une fois, en SSH)

**2.1 PHP** — *MultiPHP Manager* : PHP 8.3 pour `remontada-api-test.ippc-cm.com` (extensions `pdo_mysql`, `mbstring`, `intl`, `gd`, `zip`, `bcmath`, `fileinfo`). En SSH, `/usr/local/bin/php -v` doit afficher 8.3 ou plus : c'est le PHP choisi pour le compte (CloudLinux), utilisé ci-dessous pour `PHP_BIN` et la tâche cron.

**2.2 Une clé de lecture par dépôt** :

```bash
for app in api bo pwa; do ssh-keygen -t ed25519 -N "" -C "cpanel-remontada-$app" -f ~/.ssh/remontada_$app; done
cat >> ~/.ssh/config <<'EOF'
Host github-remontada-api
  HostName github.com
  User git
  IdentityFile ~/.ssh/remontada_api
  IdentitiesOnly yes
Host github-remontada-bo
  HostName github.com
  User git
  IdentityFile ~/.ssh/remontada_bo
  IdentitiesOnly yes
Host github-remontada-pwa
  HostName github.com
  User git
  IdentityFile ~/.ssh/remontada_pwa
  IdentitiesOnly yes
EOF
chmod 600 ~/.ssh/config
cat ~/.ssh/remontada_api.pub ~/.ssh/remontada_bo.pub ~/.ssh/remontada_pwa.pub   # à coller dans GitHub (étape 1.3)
ssh -T github-remontada-bo   # après l'étape 1.3 : « Hi ErnestJabea/remontada-backoffice! … »
```

**2.3 Configuration** — en **préparation** (`GO_LIVE=no`). `release/staging` = recette, `release/production` = production.

**Blocage des comptes pendant la recette :** le script suspend temporairement le
blocage après plusieurs mots de passe incorrects pour `release/staging`, lors de
`config:cache`, même si le `.env` partagé utilise `APP_ENV=production`.
Le mot de passe, les comptes inactifs, la MFA et les limites de requêtes restent
vérifiés. Le `.env` partagé n'est pas modifié. Pour réactiver le blocage en recette,
ajouter `STAGING_LOGIN_LOCKOUT_DISABLED=false` dans `api.conf` et redéployer avec
`--force`. Les autres branches conservent la valeur de `LOGIN_LOCKOUT_DISABLED`
du serveur (blocage actif par défaut).

Le script se met à jour à la fin d'un déploiement : après la première installation
de cette correction par l'ancien script, relancer le script mis à jour avec
`--force` pour appliquer la suspension à la même release. Une reconstruction
manuelle du cache sans le script utilise à nouveau le `.env` partagé. Pour une
suspension persistante même dans ce cas, définir `LOGIN_LOCKOUT_DISABLED=true`
dans ce `.env`, puis exécuter `php artisan config:cache` dans la version active.

```bash
mkdir -p ~/remontada/conf ~/remontada/src ~/remontada/data/uploads ~/remontada/legacy
cat > ~/remontada/conf/api.conf <<'EOF'
KIND=laravel
REPO_URL=git@github-remontada-api:ErnestJabea/remontada-prospectia-backend.git
BRANCH=release/staging
SOURCE_DIR=$HOME/remontada/src/api
BASE_DIR=$HOME/remontada/api
PUBLIC_LINK=$HOME/public_html/remontada-api
HEALTHCHECK_URL=https://remontada-api-test.ippc-cm.com/api/v1/health
PHP_BIN=/usr/local/bin/php
KEEP=5
GO_LIVE=no
EOF
cat > ~/remontada/conf/bo.conf <<'EOF'
KIND=static
REPO_URL=git@github-remontada-bo:ErnestJabea/remontada-backoffice.git
BRANCH=release/staging
SOURCE_DIR=$HOME/remontada/src/bo
BASE_DIR=$HOME/remontada/bo
PUBLIC_LINK=$HOME/public_html/remontada-prospectia-backoffice
HEALTHCHECK_URL=https://remontada-prospectia-backoffice.ippc-cm.com
KEEP=5
GO_LIVE=no
EOF
cat > ~/remontada/conf/pwa.conf <<'EOF'
KIND=static
REPO_URL=git@github-remontada-pwa:ErnestJabea/remontada-pwa.git
BRANCH=release/staging
SOURCE_DIR=$HOME/remontada/src/pwa
BASE_DIR=$HOME/remontada/pwa
PUBLIC_LINK=$HOME/public_html/remontada-prospectia
HEALTHCHECK_URL=https://remontada-prospectia.ippc-cm.com
KEEP=5
GO_LIVE=no
EOF
chmod 600 ~/remontada/conf/*.conf
```

**2.4 `.env` de l'API** — `~/remontada/api/shared/.env`. Le bloc ci-dessous génère `APP_KEY` et de **nouveaux** secrets JWT directement dans le fichier (les anciens ont figuré dans l'historique public), crée le dossier des pièces jointes et demande la base MySQL de production (`c2815109c_…`, celle qui contient les tables `crm_…`) et le compte SMTP ; les mots de passe ne s'affichent pas.

```bash
ENVF=~/remontada/api/shared/.env; mkdir -p "$(dirname "$ENVF")" ~/remontada/data/uploads
[ -s "$ENVF" ] && cp "$ENVF" "$ENVF.bak-$(date +%Y%m%d%H%M)"
q() { case "$1" in *"'"*) printf '"%s"' "$(printf '%s' "$1" | sed 's/[\\"$]/\\&/g')";; *) printf "'%s'" "$1";; esac; }
read -p  "Base MySQL cPanel (ex. c2815109c_xxx) : " DBN
read -p  "Utilisateur MySQL : " DBU
read -s -p "Mot de passe MySQL : " DBP; echo
read -p  "Serveur SMTP (ex. mail.ippc-cm.com) : " SMH
read -p  "Port SMTP [587] : " SMPORT; SMPORT=${SMPORT:-587}
read -p  "Compte SMTP (adresse e-mail) : " SMU
read -s -p "Mot de passe SMTP : " SMP; echo
read -p  "Adresse d'expédition [$SMU] : " SMF; SMF=${SMF:-$SMU}
umask 077; cat > "$ENVF" <<EOF
APP_NAME="Remontada Prospectia API"
APP_ENV=production
APP_KEY=base64:$(php -r 'echo base64_encode(random_bytes(32));')
APP_DEBUG=false
APP_URL=https://remontada-api-test.ippc-cm.com
APP_TIMEZONE=Africa/Douala
APP_LOCALE=fr
APP_FALLBACK_LOCALE=fr
LOG_CHANNEL=stack
LOG_STACK=daily
LOG_LEVEL=info

DB_CONNECTION=mysql
DB_HOST=localhost
DB_PORT=3306
DB_DATABASE=$(q "$DBN")
DB_USERNAME=$(q "$DBU")
DB_PASSWORD=$(q "$DBP")
DB_WALL_TIMEZONE=Africa/Douala

SESSION_DRIVER=array
CACHE_STORE=file
QUEUE_CONNECTION=sync

JWT_SECRET=$(php -r 'echo bin2hex(random_bytes(32));')
JWT_EXPIRES_IN=1h
JWT_REFRESH_SECRET=$(php -r 'echo bin2hex(random_bytes(32));')
JWT_REFRESH_EXPIRES_IN=7d

ALLOWED_ORIGINS=
FRONTEND_ORIGINS=https://remontada-prospectia-backoffice.ippc-cm.com,https://remontada-prospectia.ippc-cm.com
COOKIE_SECURE=true
COOKIE_SAMESITE=lax
TRUST_PROXY_HOPS=0
API_BODY_LIMIT=512kb
API_RATE_LIMIT_DISABLED=false

MISSION_VERIFICATION_PUBLIC_URL=https://remontada-api-test.ippc-cm.com
BACKOFFICE_PUBLIC_URL=https://remontada-prospectia-backoffice.ippc-cm.com
PWA_PUBLIC_URL=https://remontada-prospectia.ippc-cm.com
NODE_TZ_LABEL="West Africa Standard Time"
UPLOAD_ROOT=$HOME/remontada/data/uploads

MAIL_MAILER=smtp
MAIL_HOST=$(q "$SMH")
MAIL_PORT=$SMPORT
MAIL_USERNAME=$(q "$SMU")
MAIL_PASSWORD=$(q "$SMP")
MAIL_ENCRYPTION=tls
MAIL_FROM_ADDRESS=$(q "$SMF")
MAIL_FROM_NAME="Remontada Prospectia"
LOG_DEV_OTP=false

NOTIFICATIONS_STREAM_MODE=snapshot
NOTIFICATIONS_STREAM_RETRY_MS=20000
NOTIFICATION_DELIVERY_FREQUENCY=minute

VAPID_PUBLIC_KEY=
VAPID_PRIVATE_KEY=
VAPID_SUBJECT=
EOF
unset DBP SMP; chmod 600 "$ENVF"
```

Le fichier peut ensuite être modifié à la main (`nano ~/remontada/api/shared/.env`) : garder les apostrophes autour des valeurs. Reprendre les clés `VAPID_*` de l'ancienne API permet aux téléphones déjà abonnés de continuer à recevoir les notifications push.

Copier dans `~/remontada/data/uploads` le dossier `uploads/` de l'ancien VPS (`missions/`, `opportunities/`, `reports/`) si possible.

**2.5 Sous-domaine de l'API** — *Domains → Create A New Domain* : `remontada-api-test.ippc-cm.com`, racine `public_html/remontada-api` (cPanel crée un dossier vide, le script le remplacera par le lien). Ne pas toucher aux deux autres sous-domaines.

## 3. Préparation : tout installer et vérifier, sans rien basculer

```bash
git clone -q --depth 1 -b release/staging git@github-remontada-api:ErnestJabea/remontada-prospectia-backend.git ~/remontada/src/api
git clone -q --depth 1 -b release/staging git@github-remontada-bo:ErnestJabea/remontada-backoffice.git ~/remontada/src/bo
git clone -q --depth 1 -b release/staging git@github-remontada-pwa:ErnestJabea/remontada-pwa.git ~/remontada/src/pwa
for app in api bo pwa; do bash ~/remontada/src/$app/deploy/pull-deploy.sh ~/remontada/conf/$app.conf; done
tail -n 40 ~/remontada/*/deploy.log
```

Attendu : « Prête (préparation, vérifiée sur le serveur) » pour les trois, et pour l'API le détail de `remontada:check` sans aucune ligne « ÉCHEC ». Pour relancer la vérification seule :

```bash
cd ~/remontada/api/current && /usr/local/bin/php artisan remontada:check
```

**Si `remontada:check` signale un schéma incomplet** (base de production antérieure à certaines évolutions), appliquer les mises à niveau de `database/schema/upgrades/`. Elles ne font qu'**ajouter** (colonnes, tables, valeurs autorisées), ne touchent à aucune donnée existante et peuvent être rejouées sans risque. Sauvegarder d'abord :

```bash
read -p "Base : " DBN; read -p "Utilisateur MySQL : " DBU
mysqldump -u "$DBU" -p --single-transaction --routines "$DBN" > ~/remontada/data/sauvegarde-$(date +%Y%m%d-%H%M).sql   # sauvegarde complète
for f in ~/remontada/src/api/database/schema/upgrades/*.sql; do echo "== $f"; mysql -u "$DBU" -p "$DBN" < "$f" || break; done
bash ~/remontada/src/api/deploy/pull-deploy.sh ~/remontada/conf/api.conf --force
```

(Le mot de passe MySQL est demandé à chaque commande. Sans SSH : phpMyAdmin → la base → *Exporter*, puis *Importer* chaque fichier de `upgrades/`.)

**Villes du Cameroun** : `upgrades/2026-12-villes-du-cameroun.sql` ajoute ce qui manque parmi les 10 régions, 58 départements et 376 villes (les 361 communes et les grandes villes). À appliquer une fois, même si `remontada:check` ne signale rien : sans ces villes, les commerciaux ne peuvent choisir que les quelques villes déjà en base pour déclarer un prospect.

**Tester l'API comme un utilisateur, avant tout le monde** (si l'enregistrement DNS de `remontada-api-test` pointe encore vers l'ancien VPS) : sur ton PC, ajouter au fichier `C:\Windows\System32\drivers\etc\hosts` (Bloc-notes lancé en administrateur) la ligne `<IP du serveur cPanel> remontada-api-test.ippc-cm.com`. Ton navigateur seul utilise alors la nouvelle API ; les sites actuels du backoffice et de la PWA l'appellent déjà. Ouvrir `https://remontada-api-test.ippc-cm.com/api/v1/health` (accepter l'avertissement de certificat tant qu'AutoSSL n'a pas tourné), puis se connecter au backoffice et à la PWA et parcourir les écrans. Retirer la ligne après le test.

## 4. Bascule, application par application

**4.1 API** — faire pointer l'enregistrement DNS A de `remontada-api-test.ippc-cm.com` vers le serveur cPanel (si la zone est gérée dans cPanel, c'est déjà fait à la création du sous-domaine), lancer AutoSSL, puis :

```bash
sed -i 's/^GO_LIVE=no/GO_LIVE=yes/' ~/remontada/conf/api.conf
bash ~/remontada/src/api/deploy/pull-deploy.sh ~/remontada/conf/api.conf --check
```

Les frontends actuels retrouvent leur API à ce moment-là.

**4.2 Backoffice, puis PWA** — l'ancien site part dans `legacy/`, le lien prend sa place (exemple pour le backoffice) :

```bash
mv ~/public_html/remontada-prospectia-backoffice ~/remontada/legacy/bo-$(date +%Y%m%d)
sed -i 's/^GO_LIVE=no/GO_LIVE=yes/' ~/remontada/conf/bo.conf
bash ~/remontada/src/bo/deploy/pull-deploy.sh ~/remontada/conf/bo.conf           # crée public_html/remontada-prospectia-backoffice -> ~/remontada/bo/current/site
bash ~/remontada/src/bo/deploy/pull-deploy.sh ~/remontada/conf/bo.conf --check   # le site public sert bien la nouvelle version
```

Retour à l'ancien site, en deux commandes : `rm ~/public_html/remontada-prospectia-backoffice && mv ~/remontada/legacy/bo-<date> ~/public_html/remontada-prospectia-backoffice` (et remettre `GO_LIVE=no`).

**4.3 Tâches cron** (cPanel → *Cron Jobs*), une fois la bascule faite :

```
*/5 * * * * bash $HOME/remontada/src/api/deploy/pull-deploy.sh $HOME/remontada/conf/api.conf
*/5 * * * * bash $HOME/remontada/src/bo/deploy/pull-deploy.sh $HOME/remontada/conf/bo.conf
*/5 * * * * bash $HOME/remontada/src/pwa/deploy/pull-deploy.sh $HOME/remontada/conf/pwa.conf
* * * * * cd $HOME/remontada/api/current && /usr/local/bin/php artisan schedule:run >> /dev/null 2>&1
```

Le script ne fait rien tant qu'aucune nouvelle version n'est publiée. En cas d'échec, cron envoie la sortie à l'adresse e-mail du compte cPanel.

## 5. Publier une version

- **Recette** : automatique après chaque merge sur `main` (branche `release/staging`).
- **Production** : *Actions → Release → Run workflow → production*, puis approuver ; dans les `.conf`, `BRANCH=release/production`. Le serveur l'installe en 5 minutes au plus ; suivi dans `~/remontada/*/deploy.log`.

## 6. Revenir en arrière

- Version précédente, immédiatement : `bash ~/remontada/src/api/deploy/pull-deploy.sh ~/remontada/conf/api.conf --rollback`
- Durable : relancer *Release* avec le champ **ref** = commit précédent.
- Une version qui ne passe pas `remontada:check`, ou qui ne répond pas après la bascule, n'est jamais laissée en ligne.

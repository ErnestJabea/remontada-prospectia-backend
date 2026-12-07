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
   3. bascule le lien « current » d'un coup
   4. vérifie que le site répond — sinon revient à la version précédente
```

GitHub n'a **aucun accès** au serveur et ne stocke **aucun secret** cPanel. Les secrets de l'application (base de données, JWT, SMTP) restent dans le `.env` du serveur.

## Arborescence sur le serveur

Tout le code vit **hors** de `public_html`. `public_html` ne contient **que des liens symboliques**, créés et vérifiés par le script :

```
~/remontada/
├── conf/            api.conf  bo.conf  pwa.conf     configuration du déploiement
├── src/             api/  bo/  pwa/                 copies légères des branches release
├── data/uploads/                                    fichiers envoyés (hors versions)
├── api/
│   ├── releases/<commit>/                           versions installées (5 gardées)
│   ├── shared/      .env  storage/                  communs à toutes les versions
│   └── current -> releases/<commit>                 version active
├── bo/   releases/  current -> releases/<commit>
└── pwa/  releases/  current -> releases/<commit>

~/public_html/
├── remontada-api -> ~/remontada/api/current/public  (lien)
├── remontada-bo  -> ~/remontada/bo/current/site     (lien)
└── remontada-pwa -> ~/remontada/pwa/current/site    (lien)
```

| Application | Dépôt | Sous-domaine | Racine web (cPanel → *Domains*) |
|---|---|---|---|
| API | `remontada-prospectia-backend` | `remontada-api-test.ippc-cm.com` | `public_html/remontada-api` |
| Backoffice | `remontada-backoffice` | `bo-remontada.ippc-cm.com` | `public_html/remontada-bo` |
| PWA | `remontada-pwa` | `pwa.ippc-cm.com` | `public_html/remontada-pwa` |

Les liens de `public_html` ne changent jamais : c'est `current` qui bascule d'une version à l'autre. Pour l'API, seul `public/` (avec `index.php`) est exposé ; `.env`, `vendor/` et `storage/` restent inaccessibles depuis le web.

Garde-fous du script :
- si cPanel a créé un dossier **vide** à la création du sous-domaine, il est remplacé par le lien ;
- un dossier **non vide** n'est jamais supprimé : le script s'arrête et demande de déplacer son contenu ;
- un `BASE_DIR` placé dans `public_html` est refusé.

Apache suit ces liens avec l'option `SymLinksIfOwnerMatch` (active par défaut sur cPanel) parce que le lien et sa cible appartiennent au même utilisateur. Ne pas créer les liens en root.

## 1. GitHub (une fois par dépôt)

1. *Settings → Environments* : créer `production` et cocher **Required reviewers** (toi). `staging` est créé automatiquement.
2. Backoffice et PWA uniquement — *Environments → staging / production → Variables* : `VITE_API_URL` = `https://remontada-api-test.ippc-cm.com/api/v1` (déjà fait pour `staging`).
3. *Settings → Deploy keys → Add deploy key* : coller la clé publique générée à l'étape 2.2, **sans** cocher « Allow write access ».

## 2. Serveur cPanel (une fois, en SSH)

**2.1 Version de PHP** — *MultiPHP Manager* : PHP 8.3 pour le sous-domaine de l'API (extensions `pdo_mysql`, `mbstring`, `intl`, `gd`, `zip`, `bcmath`, `fileinfo`). Vérifier le chemin : `ls /opt/cpanel/ea-php83/root/usr/bin/php`.

**2.2 Une clé de lecture par dépôt** (GitHub n'accepte une deploy key que sur un seul dépôt) :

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
```

**2.3 Configuration des trois applications** (remplacer `release/production` par `release/staging` pour la recette) :

```bash
mkdir -p ~/remontada/conf ~/remontada/src ~/remontada/data/uploads
cat > ~/remontada/conf/api.conf <<'EOF'
KIND=laravel
REPO_URL=git@github-remontada-api:ErnestJabea/remontada-prospectia-backend.git
BRANCH=release/production
SOURCE_DIR=$HOME/remontada/src/api
BASE_DIR=$HOME/remontada/api
PUBLIC_LINK=$HOME/public_html/remontada-api
HEALTHCHECK_URL=https://remontada-api-test.ippc-cm.com/api/v1/health
PHP_BIN=/opt/cpanel/ea-php83/root/usr/bin/php
KEEP=5
EOF
cat > ~/remontada/conf/bo.conf <<'EOF'
KIND=static
REPO_URL=git@github-remontada-bo:ErnestJabea/remontada-backoffice.git
BRANCH=release/production
SOURCE_DIR=$HOME/remontada/src/bo
BASE_DIR=$HOME/remontada/bo
PUBLIC_LINK=$HOME/public_html/remontada-bo
HEALTHCHECK_URL=https://bo-remontada.ippc-cm.com
KEEP=5
EOF
cat > ~/remontada/conf/pwa.conf <<'EOF'
KIND=static
REPO_URL=git@github-remontada-pwa:ErnestJabea/remontada-pwa.git
BRANCH=release/production
SOURCE_DIR=$HOME/remontada/src/pwa
BASE_DIR=$HOME/remontada/pwa
PUBLIC_LINK=$HOME/public_html/remontada-pwa
HEALTHCHECK_URL=https://pwa.ippc-cm.com
KEEP=5
EOF
chmod 600 ~/remontada/conf/*.conf
```

**2.4 Fichier `.env` de l'API** : `~/remontada/api/shared/.env`, à partir de `laravel/.env.example`. En production : `APP_ENV=production`, `APP_DEBUG=false`, `DB_HOST=localhost` avec la base cPanel, `COOKIE_SECURE=true`, `FRONTEND_ORIGINS=https://bo-remontada.ippc-cm.com,https://pwa.ippc-cm.com`, `UPLOAD_ROOT=/home/<utilisateur>/remontada/data/uploads`, `NOTIFICATIONS_STREAM_MODE=snapshot`. Générer **de nouveaux** secrets (les anciens ont figuré dans l'historique public) :

```bash
mkdir -p ~/remontada/api/shared && touch ~/remontada/api/shared/.env && chmod 600 ~/remontada/api/shared/.env
php -r 'echo "APP_KEY=base64:".base64_encode(random_bytes(32)).PHP_EOL."JWT_SECRET=".bin2hex(random_bytes(32)).PHP_EOL."JWT_REFRESH_SECRET=".bin2hex(random_bytes(32)).PHP_EOL;'
# compléter ~/remontada/api/shared/.env avec ces valeurs et celles de .env.example
```

**2.5 Sous-domaines** — *Domains → Create A New Domain* : pour chacun, saisir la racine web du tableau (`public_html/remontada-api`, …). cPanel crée un dossier vide ; le premier passage du script le remplace par le lien. Faire pointer l'enregistrement DNS A de `remontada-api-test.ippc-cm.com` vers le serveur cPanel, puis lancer AutoSSL.

**2.6 Premier passage puis tâches cron** — après une première publication (étape 3) :

```bash
git clone -q --depth 1 -b release/production git@github-remontada-api:ErnestJabea/remontada-prospectia-backend.git ~/remontada/src/api
git clone -q --depth 1 -b release/production git@github-remontada-bo:ErnestJabea/remontada-backoffice.git ~/remontada/src/bo
git clone -q --depth 1 -b release/production git@github-remontada-pwa:ErnestJabea/remontada-pwa.git ~/remontada/src/pwa
for app in api bo pwa; do bash ~/remontada/src/$app/deploy/pull-deploy.sh ~/remontada/conf/$app.conf; done
ls -l ~/public_html | grep remontada     # trois liens « -> ~/remontada/.../current/... »
tail ~/remontada/*/deploy.log
```

*Cron Jobs* (cPanel) :

```
*/5 * * * * bash $HOME/remontada/src/api/deploy/pull-deploy.sh $HOME/remontada/conf/api.conf
*/5 * * * * bash $HOME/remontada/src/bo/deploy/pull-deploy.sh $HOME/remontada/conf/bo.conf
*/5 * * * * bash $HOME/remontada/src/pwa/deploy/pull-deploy.sh $HOME/remontada/conf/pwa.conf
* * * * * cd $HOME/remontada/api/current && /opt/cpanel/ea-php83/root/usr/bin/php artisan schedule:run >> /dev/null 2>&1
```

Le script ne fait rien tant qu'aucune nouvelle version n'est publiée. En cas d'échec, cron envoie la sortie à l'adresse e-mail du compte cPanel.

## 3. Publier une version

- **Recette** : automatique après chaque merge sur `main` (branche `release/staging`).
- **Production** : *Actions → Release → Run workflow → production*, puis approuver. Le serveur l'installe en 5 minutes au plus ; suivi dans `~/remontada/*/deploy.log`.

## 4. Revenir en arrière

- Immédiat, sur le serveur : `bash ~/remontada/src/api/deploy/pull-deploy.sh ~/remontada/conf/api.conf --rollback`
- Durable : relancer *Release* vers `production` avec le champ **ref** = commit précédent.
- Une version qui ne répond pas après la bascule est annulée automatiquement.

## 5. Bascule depuis l'ancienne API Node

1. Sauvegarder la base (phpMyAdmin → Exporter) et récupérer si possible `uploads/` de l'ancien VPS dans `~/remontada/data/uploads`.
2. Vider la file hors-ligne des PWA (demander aux commerciaux de synchroniser).
3. Une seule source de tâches planifiées : n'activer le cron `schedule:run` qu'une fois l'ancienne API arrêtée.

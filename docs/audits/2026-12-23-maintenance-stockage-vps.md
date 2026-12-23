# BL-133 — Maintenance du stockage du VPS : exécution du 2026-12-23

Suite de l'audit en lecture seule du 2026-12-22 ([`2026-12-22-audit-stockage-vps.md`](2026-12-22-audit-stockage-vps.md)).
L'utilisateur a autorisé, le 2026-12-23, quatre opérations de nettoyage limitées à SurgicalHub
(phase 3). Il a aussi demandé un inventaire de sécurisation (phase 2), une inspection en lecture seule des volumes
orphelins et du legacy (phase 4), une politique de rétention à ne pas appliquer encore (phase 5) et un
audit de D-164 sans installation (phase 6).

Ce qui n'a pas été fait : aucun `docker system prune`, `docker image prune` ni `docker volume prune` ;
aucune suppression de volume ni de sauvegarde ; aucun redémarrage de conteneur ; aucune modification
de configuration (compose, crontab, scripts, `.env`, Traefik, daemon Docker). Aucune ressource d'une
autre application n'a été touchée. Chaque suppression a été faite **par nom ou par identifiant**,
après un nouveau contrôle d'éligibilité ressource par ressource, puis mesurée et suivie de contrôles de santé.

Le dépôt étant public, les autres applications hébergées ne sont citées qu'en agrégé.

## 1. Résultat

| | Avant (08:01 UTC) | Après (08:52 UTC) |
|---|---|---|
| Disque `/` (96 Go) | 83,72 Go utilisés, **82 %**, 19,15 Go libres | 65,77 Go utilisés, **64 %**, 37,10 Go libres |
| Images Docker | 311 (65,5 Go) | 233 (48,4 Go) |
| Cache de build | 790 entrées, 25,47 Go | 741 entrées, 25,10 Go |
| `/opt/stack/apps/surgicalhub` | 1,2 Go | 360 Mo |

**Gain réel : 17,95 Go**, mesuré par `df -B1` avant et après chaque étape.

| Étape | Ressources supprimées | Gain mesuré (`df`) |
|---|---|---|
| 1. Images `rollback-<sha>` (d'avant D-163) | 26 images (13 paires php/nginx) | **5,58 Go** |
| 2. Images des anciennes releases | 52 images (26 paires) | **11,27 Go** |
| 3. `releases/` et `incoming/` des mêmes 26 releases | 26 dossiers (529 Mo) + 26 archives (189 Mo) | **0,86 Go** |
| 4. Cache de build propre à SurgicalHub, inutilisé depuis plus de 30 jours | 49 entrées | **0,25 Go** |

## 2. Inventaire de sécurisation (phase 2, lecture seule)

### Conteneurs et images

- **41 conteneurs, tous en service, aucun conteneur arrêté.** Les images qu'ils utilisent ont été relevées
  par identifiant (`docker inspect .Image`). Aucune image supprimée n'en faisait partie.
- **SurgicalHub** : `surgicalhub-php` (service `php` et `worker`) et `surgicalhub-nginx`, tous deux sur le tag `:local`.
  Ce tag pointe sur les mêmes identifiants que `:a9f8465…`, la release active `v2026.12.22-prod` (OFFICIAL).
- Magasin d'images : containerd (snapshotter), Docker 29.5.3.

### Volumes associés

| Conteneur | Volumes |
|---|---|
| `surgicalhub-php`, `surgicalhub-worker` | `surgicalhub_uploads`, `surgicalhub_var` |
| `surgicalhub-nginx` | `surgicalhub_uploads` |
| `mysql` (partagé ; seul le schéma `surgicalhub` y est peuplé — correction du 2026-12-23, voir `2026-12-23-d164-reprise-sauvegardes.md` §1) | `mysql_data` + configuration montée depuis `/opt/stack/mysql` |
| `redis`, `portainer` | `redis_data`, `portainer_data` |
| `traefik` (partagé) | fichiers montés depuis `/opt/stack/traefik` (dont `logs/`) |
| Autres applications | 25 volumes nommés de leurs projets compose |

Les 33 volumes en service n'ont pas été touchés. Les 22 volumes orphelins sont détaillés au §5.

### Versions nécessaires au rollback et à la restauration

`deploy.sh rollback <sha>` exige deux choses : `releases/<sha>/.release` et une image `surgicalhub-php:<sha>`
dont le fichier `REVISION` vaut ce SHA (`deploy/remote.sh`). Le rollback `legacy` exige les images
`rollback-legacy` et `deploy-backups/20261023_053708/`.

Une restauration de base (procédure C de `production.md`) remet ensuite **le code qui a le même nombre de
migrations** que le dump. Pour les dumps locaux et du Drive (30 jours), ce nombre est de 99, 100 ou 101 :

| Migrations | Dumps concernés | Release conservée |
|---|---|---|
| 99 | jusqu'au 2026-12-05 | `fb82cd47` |
| 100 | 2026-12-05 → 2026-12-08 | `0e5f22f7`, `ae04c57a` |
| 101 | depuis le 2026-12-08 | `b075c029`, `aa18f356`, `a9f84655` |

Les archives mensuelles plus anciennes (immuables, sur le Drive) se restaurent avec le code reconstruit
depuis le tag Git (`deploy.sh prepare/stage/build <sha>`). Les 26 commits supprimés du serveur restent tous
sur GitHub : 25 portent un tag `*-prod` ; `1e45953` est un commit de `main`.

### Dépendances des scripts de sauvegarde

| Script (crontab `deploy`) | Dépend de |
|---|---|
| `backup_mysql.sh` (03:00) | conteneur `mysql`, `/opt/stack/mysql/.env` |
| `backup_uploads.sh` (03:15) | **image `alpine`** (`docker run --rm -v <volume>:/data:ro alpine tar`), volumes `surgicalhub_uploads` et deux volumes d'autres applications |
| `sync_gdrive.sh` (03:30) | `rclone` (`~/bin`), remote `gdrive:` |
| `rotate_backups.sh` (04:00) | — (suppression des fichiers de plus de 30 jours) |
| `archive_mysql_weekly.sh` (dimanche 02:30) | `rclone`, remote `gdrive:` (copie immuable, jamais de suppression) |
| `deploy/remote.sh` (`activate`) | `backup_mysql.sh` (variable `BACKUP_MYSQL`) |
| D-164 (non installé) | `alpine:latest`, `mysql:8.0`, gpg, rclone |

Les scripts de sauvegarde des autres applications utilisent leurs propres conteneurs de base de données et
des images utilitaires. Aucune de ces images n'a été touchée.

### Ressources partagées entre applications

- Conteneurs `mysql`, `redis`, `traefik`, `phpmyadmin` et `portainer`.
- Images de base communes : `alpine`, `mariadb`, `postgres`, `nginx`, `axllent/mailpit`.
- Le dump nocturne `all_*.sql.gz` contient toutes les bases du conteneur `mysql` : en pratique `surgicalhub` et les schémas système, les autres schémas étant vides (correction du 2026-12-23).
- Le dossier `/home/deploy/backups`, avec les sous-dossiers des autres applications.
- Le cache de build (§4).
- **Images** : chaque image supprimée avait un seul tag et un identifiant que ne partageait aucune image
  conservée ni aucun conteneur. Les couches communes restent référencées par les images qui les utilisent.

### Disponibilité des sauvegardes (vérifiée le 2026-12-23, ~08:05 UTC)

| Sauvegarde | Locale | Hors serveur (Google Drive) |
|---|---|---|
| Dump MySQL nocturne | `all_20261223_030002.sql.gz` (3,8 Mo) : `gzip -t` OK, 114 tables, « Dump completed » | `…/mysql` : même fichier présent (48 fichiers, 118 Mo) |
| Dumps de déploiement du 2026-12-22 | `all_20261222_071609` et `all_20261222_071637` | présents dans `…/mysql` |
| Uploads | `surgicalhub_20261223_031502.tar.gz` (11,2 Mo) | présent dans `…/uploads` |
| Archive immuable | — | `…/archive-mysql` : 58 fichiers (84 Mo), dernière copie 2026-12-08 ; `…/archive-mysql-20261023` : 184 fichiers (164 Mo) |
| Code / `.env` | `backups/code` (dernier : `pre_a9f8465_20261222_071609/`) | **aucune copie hors serveur** |

## 3. Opérations réalisées (phase 3)

Tous les scripts ont tourné sur le serveur sous `nohup`, avec un journal par étape. Pour chaque ressource,
ils ont d'abord vérifié qu'elle :

- n'était pas dans la liste conservée ;
- n'était pas la release active ;
- n'était utilisée par aucun conteneur, même arrêté ;
- n'avait pas le même identifiant qu'une image conservée.

Aucune ressource n'a été refusée ou en échec.

### Versions conservées (8 releases + `rollback-legacy`)

| Release | Rôle | `releases/` | Image php (`REVISION`) | Image nginx |
|---|---|---|---|---|
| `a9f84655` | active, `v2026.12.22-prod` (OFFICIAL) | ✓ | ✓ | ✓ |
| `aa18f356` | officielle précédente, `v2026.12.20-prod` | ✓ | ✓ | ✓ |
| `b075c029` | officielle, `v2026.12.08-prod` | ✓ | ✓ | ✓ |
| `0e5f22f7` | officielle, `v2026.12.05-prod` | ✓ | ✓ | ✓ |
| `fb82cd47` | officielle, `v2026.12.04-prod` | ✓ | ✓ | ✓ |
| `ae04c57a` | release corrective (D-192) | ✓ | ✓ | ✓ |
| `38b4469a` | version de repli de D-178 (branche `rollback/d178-compat`), citée par le registre | ✓ | ✓ | ✓ |
| `be3e4f19` | version de repli de D-177 (branche `rollback/d177`), citée par `production.md` | ✓ | ✓ | ✓ |
| `rollback-legacy` (`20aa821`) | configuration d'avant D-163 | `src/` + `deploy-backups/20261023_053708/` | ✓ | ✓ |

Les versions `38b4469a` et `be3e4f19` sont conservées en application de la règle « toute version encore
nécessaire à une procédure de restauration » : des procédures de repli documentées les désignent encore.
Leur sort est à décider (§7). Après le nettoyage, `deploy.sh status` liste ces 8 releases, et
`deploy.sh compat aa18f356…` répond « compatible : 71 colonne(s) d'énumération vérifiée(s) ». Le rollback
immédiat reste donc possible.

### Ressources supprimées

**Étape 1 — images `surgicalhub-php:rollback-<sha>` et `surgicalhub-nginx:rollback-<sha>`** (13 paires) :
`12695c2`, `222e17e`, `247fa34`, `4fe4422`, `574d8c8`, `6e96135`, `7157ffb`, `bd9b748`, `c0d56ee`, `dd5adac`,
`de2b4fb`, `e332a75`, `f1ee401`.

Preuves de leur inutilité :

- Elles ont été créées du 2026-10-10 au 2026-10-21, toutes avant la première activation D-163 (2026-10-23).
  Elles sont aussi antérieures à `rollback-legacy`, conservée.
- `deploy.sh rollback` n'accepte qu'un SHA complet ou `legacy`. Seule la procédure manuelle « A » de
  `production.md`, d'avant D-163, nommait ces tags.
- Aucun conteneur ne les utilise, et aucune image conservée ne partage leur identifiant.
- Leur code compte 76 à 89 migrations, contre 101 en base : elles ne savent plus lire le schéma actuel.

**Étape 2 — images `surgicalhub-{php,nginx}:<sha>`** des 26 releases suivantes, toutes remplacées depuis :

| Tag | Commit | | Tag | Commit |
|---|---|---|---|---|
| `v2026.10.23-prod` | `e948f0f` | | `v2026.11.04-prod` | `0fe67fb` |
| `v2026.10.23-prod-2` | `2a32d0b` | | `v2026.11.04-prod-2` | `4da6308` |
| `v2026.10.24-prod` | `fd91eaf` | | `v2026.11.04-prod-3` | `e97d879` |
| `v2026.10.24-prod-2` | `9c26bf1` | | `v2026.11.05-prod` | `8707cd1` |
| `v2026.10.25-prod` | `9345655` | | `v2026.11.06-prod` | `ad45ef6` |
| `v2026.10.29-prod` | `8b3a962` | | `v2026.11.06-prod-2` | `2d2d37e` |
| `v2026.10.29-prod-2` | `23cb707` | | `v2026.11.07-prod` | `e24a8f9` |
| `v2026.10.30-prod` | `d32dbe7` | | `v2026.11.07-prod-2` | `451562a` |
| `v2026.10.31-prod` | `953ce9a` | | `v2026.11.08-prod` | `03a55d2` |
| `v2026.10.31-prod-2` | `9e922c7` | | `v2026.11.10-prod` | `f8c7f33` |
| `v2026.11.01-prod` | `304d607` | | `v2026.11.15-prod` | `691231d` |
| `v2026.11.01-prod-2` | `d9e6ee9` | | `v2026.11.24-prod` | `1ce2f01` |
| `v2026.11.03-prod` | `c154f18` | | (sans tag, activée le 2026-11-02) | `1e45953` |

**Étape 3** — pour ces mêmes 26 SHA : `releases/<sha>/` et `incoming/surgicalhub-<sha>.tar.gz`. Il reste
8 releases, leurs 8 archives et `incoming/enum-compat.php`. `deploy-backups/` n'a pas été touché
(32 dossiers ; celui du 2026-10-23 est nécessaire au rollback `legacy`).

**Étape 4** — 49 entrées du cache de build (§4), supprimées une à une par
`docker builder prune -f --filter id=<id>`, des feuilles vers la racine.

### Contrôles de santé (après chaque étape)

Contrôles identiques à l'état de référence (08:01 UTC) après chacune des 4 étapes :

- **Conteneurs** : 41/41 en service, même état et même santé.
- **Compteurs de redémarrage** : inchangés, hors cycle horaire des workers (`messenger:consume
  --time-limit=3600`, politique `unless-stopped`). Les redémarrages relevés datent tous d'avant le
  début des opérations (08:45 UTC).
- **SurgicalHub** :
  - `REVISION` = `a9f84655…` dans `php` et `worker` ;
  - `messenger:consume` présent ;
  - aucune erreur PHP critique ni réponse 5xx dans nginx (fenêtre de 10 min) ;
  - `https://surgicalhub.be/` et `www` répondent 200, `/healthz` 200, `/.env` 404, `POST /api/auth/login {}` 400.
- **Autres applications** : les 11 URL publiques des autres applications renvoient les mêmes codes HTTP
  qu'avant. Une API répondait déjà en échec de connexion avant toute opération : ce problème est
  préexistant et étranger à la maintenance.

## 4. Cache de build : analyse du partage

Chaque entrée a été rattachée à une application d'après sa chaîne parent / enfant et les étapes de son
Dockerfile.

- **Les 21,5 Go inutilisés depuis plus de 30 jours appartiennent aux autres applications.** On y trouve
  leurs images de base, `npm ci --no-audit`, `install-php-extensions` et `COPY --from=vendor`. Toutes ces
  entrées sont partagées avec des images existantes : les supprimer ne libérerait rien. Elles n'ont pas été touchées.
- Une fois les images de l'étape 2 supprimées, **49 entrées privées de plus de 30 jours (0,36 Go)** sont
  apparues. Toutes appartiennent à la chaîne nginx de SurgicalHub (`FROM nginx:alpine`,
  `COPY docker/nginx/prod.conf`, `COPY backend/public …`, `COPY --from=frontend-build …`) et aucune autre
  application n'en dépend. Ce sont les seules entrées supprimées.
- Il reste **3,4 Go de cache privé propre à SurgicalHub**, utilisé il y a moins de 30 jours (`npm ci`,
  `php:8.2-fpm`, `composer`, `apt-get`). Les builds D-163 sont lancés avec `--no-cache` : ce cache n'est
  jamais réutilisé et pourrait être supprimé sans effet. Il n'entre pas dans le périmètre autorisé (plus
  de 30 jours) : il est proposé au §7.
- Une commande `docker builder prune --filter until=…` sans filtre d'identifiant toucherait le cache des
  autres applications. Elle est à proscrire, y compris dans la politique automatisée (§6).

## 5. Volumes orphelins et legacy (phase 4, lecture seule — rien supprimé)

Chaque volume a été monté en lecture seule (`:ro`) dans un conteneur `alpine` jetable, sans réseau,
lancé avec `--rm`.

### Volumes de SurgicalHub (5 volumes, ≈ 0,54 Go)

| Volume | Créé | Taille | Contenu | Dernière écriture | Origine | Importance pour une restauration |
|---|---|---|---|---|---|---|
| `8e9e7f6d4ee7…` (anonyme) | 2026-10-10 12:02 | 198 Mo | répertoire de données MySQL 8, base `surgicalhub` **vide** (0 table) | 2026-10-10 12:02 | origine probable : conteneur MySQL 8 jetable, lancé sans `--rm` le jour de `v2026.10.10-prod` (vérification d'un dump) ; pas de libellé compose | aucune |
| `d513034b5f27…` (anonyme) | 2026-10-10 12:02 | 227 Mo | répertoire de données MySQL 8, base `surgicalhub` (65 fichiers de tables) : **copie en clair des données du 2026-10-10** | 2026-10-10 12:03 | idem | aucune : les dumps d'octobre sont dans l'archive immuable (`archive-mysql-20261023`). C'est aussi une copie non chiffrée de données personnelles : la supprimer réduit l'exposition |
| `src_vendor_data` | 2026-10-13 11:11 | 98 Mo | `vendor/` Composer (10 433 fichiers) | 2026-10-13 | libellé compose `project=src` : lancement ponctuel, dans `src/`, du compose de **développement** du dépôt (`docker-compose.yml`, qui déclare `vendor_data`, `composer_cache` et `redis_data`) | aucune : régénérable, inutilisé par le compose legacy de production |
| `src_composer_cache` | 2026-10-13 11:11 | 19 Mo | cache Composer | 2026-10-13 | idem | aucune |
| `src_redis_data` | 2026-10-13 11:11 | 4 Ko | vide | — | idem | aucune |

Aucun conteneur, même arrêté, ne référence ces volumes, et aucun script ni aucune crontab ne les cite.
**Proposition : les supprimer tous les cinq** (`docker volume rm <nom>`, un par un), sur validation explicite de cette liste.

### Volumes d'autres applications (17 volumes, ≈ 4,2 Go) — hors périmètre

17 répertoires de données MariaDB 11.8, créés du 2026-10-05 au 2026-11-08. Ce sont des restaurations de test
et des bases de migration d'une autre application hébergée : son script de test de restauration lance
`docker run -d … mariadb:11.8` sans `--rm`, ce qui laisse un volume anonyme à chaque test. Ils contiennent
des **copies déchiffrées** de ses sauvegardes. À signaler à son propriétaire, à qui revient la décision ;
corriger le script (`--rm` ou `docker rm -v`) éviterait d'en accumuler d'autres.

### Infrastructure legacy (d'avant D-163)

| Élément | Taille | Dépendances | Constat |
|---|---|---|---|
| Images `surgicalhub-{php,nginx}:rollback-legacy` (`20aa821`, `v2026.10.21-prod-2`) | ~0,4 Go | `deploy.sh rollback legacy` | 89 migrations contre 101 en base : un retour exigerait d'abord le `down()` de 12 migrations (procédure B), ce qui le rend inutilisable en pratique |
| `deploy-backups/20261023_053708/` | ~3 Mo (dont `src.tar.gz`) | rollback `legacy` (compose d'avant D-163) | seul dossier à `previous_release = legacy` |
| `src/` | 55 Mo | contexte de build du compose legacy | dernière modification 2026-10-21 ; aucune crontab ni aucun script ne le cite |
| `backups/code/src_pre_deploy_*.tar.gz` | 67 archives (~0,9 Go avec les autres fichiers de `backups/code`) | procédure A de `production.md` | dernière archive 2026-10-21 |

Le legacy n'a aucune autre dépendance : aucun conteneur, aucune crontab, aucun script. Sa suppression
(images, `src/`, dossier de `deploy-backups`) rend `rollback legacy` impossible : c'est une décision à
prendre explicitement (§7).

## 6. Politique de rétention automatisée proposée (phase 5 — non appliquée)

Sans rotation, chaque déploiement ajoute environ **0,43 Go** :

- les images de la release (11,27 Go mesurés pour 26 releases) ;
- environ 30 Mo de `releases/` et d'`incoming/` ;
- environ 8 Mo de dumps et de sauvegardes de configuration.

Au rythme de novembre (~10 déploiements par mois), cela représente environ 4 à 5 Go par mois.

| Ressource | Règle proposée | Mise en œuvre | Préserve |
|---|---|---|---|
| Images `surgicalhub-*:<sha>` | Conserver : la release active ; la précédente ; les **4 dernières releases OFFICIAL** (registre `app:release:show`) ; une liste explicite (`KEEP_EXTRA_RELEASES`, aujourd'hui `ae04c57a`, `38b4469a`, `be3e4f19`) ; `:local` ; `rollback-legacy` tant qu'il n'y a pas de décision ; toute image utilisée par un conteneur | `rotate_backups.sh` de D-164 (dry-run par défaut), **à adapter** : il garde aujourd'hui les 5 plus récentes par date de création, sans notion d'officielle ni de liste explicite | rollback D-163 et restauration C |
| `releases/<sha>/` | mêmes SHA que les images, toujours supprimés ensemble | déjà dans le script D-164 | condition de `deploy.sh rollback` |
| `incoming/surgicalhub-<sha>.tar.gz` | mêmes SHA (ou suppression après une activation réussie, l'archive étant reproductible par `deploy.sh prepare`) | **à ajouter** au script D-164 (il ne traite pas `incoming/`) | `enum-compat.php` jamais supprimé |
| `deploy-backups/<horodatage>/` | les 10 plus récents + celui du legacy tant qu'il est conservé | déjà dans D-164 (`KEEP_DEPLOY_BACKUPS=10`) | rollback legacy |
| `backups/code` | les 10 dernières archives `pre_*` (`KEEP_CODE`), les 10 dernières copies de `.env` (`KEEP_ENV_COPIES`) ; noms hors format signalés, jamais supprimés | déjà dans D-164 | archive de la release active et des précédentes |
| Cache de build | **SurgicalHub seul** : (a) recommandé — builder buildx dédié `surgicalhub`, élagué par `docker buildx prune --builder surgicalhub --filter until=720h` sans toucher les autres ; ou (b) élagage par identifiant des entrées rattachées à SurgicalHub, comme à l'étape 4. **Jamais** `docker builder prune --filter until=…` global (le script D-164 actuel le fait au-delà de 8 Go : à corriger) | à développer (PR) | autres applications |
| Journaux Traefik (`/opt/stack/traefik/logs/access.log`, 166 Mo, propriété root, jamais tourné) | rotation hebdomadaire, 8 semaines, compressée, `copytruncate` (ou signal `USR1`, que Traefik gère pour rouvrir ses journaux) : **aucun redémarrage** | `/etc/logrotate.d/traefik`, par un administrateur root (le compte `deploy` n'a pas de sudo) | historique de 8 semaines |
| Journaux des conteneurs (json-file sans limite sur 38 conteneurs sur 41) | `max-size: 10m`, `max-file: 5` | SurgicalHub : bloc `logging:` dans `deploy/production/docker-compose.yml`, appliqué à la prochaine activation (les conteneurs sont alors recréés : **aucun redémarrage supplémentaire**). Autres applications : leurs propriétaires. Défaut global (`/etc/docker/daemon.json`) : redémarrage du démon, donc maintenance planifiée | — |
| Volumes anonymes | conteneurs jetables toujours lancés avec `--rm` ; contrôle mensuel en lecture seule des volumes orphelins, jamais `docker volume prune` | consigne + rapport | données persistantes |
| Dumps MySQL et uploads | inchangés tant que D-164 n'est pas installé (30 jours + archive mensuelle immuable) ; puis la rétention validée de D-164 (14 jours, 8 semaines, 12 mois ; 10 dumps de déploiement) | — | aucune sauvegarde de base supprimée hors de cette règle |

**Exécution proposée :**

- une crontab hebdomadaire en **dry-run**, qui écrit son rapport dans `backup.log` ;
- l'application réelle (`--apply`) sur accord, puis mensuelle, après un test de restauration réussi
  depuis moins de 35 jours (garde-fou déjà présent dans D-164) ;
- une alerte dans le journal quand `/` dépasse 80 %.

## 7. Opérations restant à valider

1. **Volumes SurgicalHub orphelins (5, ≈ 0,54 Go)** : `8e9e7f6d4ee7…`, `d513034b5f27…`, `src_vendor_data`,
   `src_composer_cache`, `src_redis_data` (§5). Suppression par nom, sur validation de cette liste.
2. **Cache de build SurgicalHub de moins de 30 jours (≈ 3,4 Go)**, jamais réutilisé par les builds `--no-cache`.
   Suppression par identifiant.
3. **Versions de repli `38b4469a` (D-178) et `be3e4f19` (D-177)** (≈ 0,6 Go) : les conserver ou les retirer.
   Si on les retire, il faut aussi mettre à jour les procédures qui les citent ; elles restent reconstructibles
   depuis `rollback/d178-compat` et `rollback/d177`.
4. **Legacy** : images `rollback-legacy`, `src/` et `deploy-backups/20261023_053708/` (~0,45 Go). Leur suppression
   abandonne définitivement `rollback legacy`.
5. **`backups/code`** (~0,9 Go récupérables) : règle D-164 (10 archives, 10 `.env`), après une copie hors serveur
   du `.env` de production.
6. **Rotation Traefik** (root) et **limites de journaux** (compose SurgicalHub par PR ; autres applications : propriétaires).
7. **Politique automatisée** (§6) : adapter le script de rotation de D-164 (versions officielles, liste explicite,
   `incoming/`, cache limité à SurgicalHub), par PR, puis l'installer avec D-164.
8. **Autres applications**, à soumettre à leurs propriétaires :
   - environ 9,5 Go d'images inutilisées ;
   - 17 volumes MariaDB de tests de restauration (≈ 4,2 Go) ;
   - 21,5 Go de cache de build (partagé avec leurs images, donc sans gain tant qu'elles existent).

## 8. Audit de D-164 (phase 6 — rien d'installé)

### État d'avancement exact

- **Dépôt : terminé.**
  - Scripts dans `deploy/server/backup/` : `lib.sh`, `backup_mysql.sh`, `backup_volumes.sh`, `backup_offsite.sh`,
    `rotate_backups.sh`, `restore_test.sh`, `install.sh`, ainsi que `crontab.proposed` et `backup.conf.example`.
  - Fusion : PR #36 et PR #38 (`7cc1e828`, 2026-10-25).
  - CI `backup-d164.yml` : rotation 31/31, copie hors serveur 20/20, e2e Docker 21/21.
  - ADR D-164 et avenant du 2026-10-24.
- **Serveur, vérifié en lecture seule le 2026-12-23** :

| Prérequis | État |
|---|---|
| Passphrase `~/.surgicalhub-backup-passphrase` | présente (600, 65 o, créée le 2026-10-25 par l'utilisateur) |
| gpg / rclone / remote `gdrive:` | gpg 2.4.4, rclone 1.74.3 (`~/bin`), remote `gdrive:` opérationnel |
| Conteneur `mysql`, images `mysql:8.0` et `alpine` | présents (`alpine` conservé) |
| `/home/deploy/scripts/surgicalhub-backup/` | **absent** |
| `~/.config/surgicalhub-backup.conf` | absent (facultatif : valeurs par défaut) |
| Dossier Drive `surgicalhub-chiffre` | absent (il serait créé par la première copie) |
| Sauvegardes `surgicalhub_var` (`backups/surgicalhub-var/`) | **absentes : jamais sauvegardé** |
| Crontab | toujours les 4 anciennes lignes (03:00, 03:15, 03:30, 04:00) + l'archive hebdomadaire |
| `deploy/remote.sh` | appelle toujours l'ancien `backup_mysql.sh` (dumps de déploiement en clair) |
| Test de restauration | aucune trace dans `backup.log` |

### Raisons de la non-installation

Ce ne sont pas des problèmes techniques, mais des validations en attente
(registre `D-164`, `pendingOps`) :

1. La confirmation, par l'utilisateur seul, qu'une copie de la passphrase est conservée hors du serveur (sans
   elle, aucune sauvegarde chiffrée n'est restaurable), ainsi que la conservation du `.env` hors serveur.
2. La décision sur `archive_mysql_weekly.sh`. Ce script a été ajouté hors dépôt le 2026-10-23 par un autre
   chantier ; il copie chaque semaine, de façon immuable, les dumps en clair. Il faut l'adapter aux `*.gpg`
   ou l'arrêter.
3. Une installation par étapes, chacune sur accord explicite : scripts, premier cycle manuel avec restauration
   locale puis depuis le Drive, crontab, rotation réelle.

Depuis le 2026-10-25, aucune de ces validations n'a été demandée ni donnée. Le chantier est resté au
statut « fusionné » pendant le gel des chantiers du 2026-12-12.

### Différences avec le système actuel

| | Actuel | D-164 |
|---|---|---|
| Dumps | `--all-databases` en clair, quotidiens + avant chaque déploiement | chiffrés gpg AES-256, relus (déchiffrement, gzip, « Dump completed ») avant publication, `.sha256` |
| Uploads | `surgicalhub_uploads` + deux volumes d'autres applications, en clair | idem, chiffrés, vérifiés à distance volume par volume |
| `surgicalhub_var` (clés JWT, registre des versions) | **jamais sauvegardé** | sauvegardé et chiffré |
| Copie hors serveur | `rclone sync` miroir, en clair : une suppression locale efface la copie distante | `rclone copy` des seuls fichiers chiffrés, vérifiée par `rclone check`, dossier distinct, rétention distante indépendante (30 j, 12 semaines, 24 mois) |
| Rétention locale | tout fichier de plus de 30 jours supprimé (y compris les dumps manuels) ; `backups/code`, images et releases jamais tournés | 14 jours, 8 semaines, 12 mois ; 10 dumps de déploiement ; 10 archives de code ; 10 `.env` ; images et releases ; dry-run par défaut |
| Garde-fou | aucun | `--apply` refusé sans test de restauration réussi depuis moins de 35 jours |
| Test de restauration | aucun | `restore_test.sh` : MySQL jetable sans réseau, appariement des clés JWT, registre des versions, uploads ; local et depuis le Drive |
| Scripts | hors dépôt | versionnés, installés par `install.sh` (diff d'abord) |

### Risques couverts et non couverts aujourd'hui

- **Couverts :**
  - perte d'une base (dump quotidien de 30 jours, local et Drive, avec archive mensuelle immuable) ;
  - perte des uploads (30 jours) ;
  - perte du serveur pour la base et les uploads (copie Drive).
- **Non couverts :**
  - **perte des clés JWT et du registre des versions** (`surgicalhub_var`) ;
  - **perte du `.env` de production** : aucune copie hors serveur ;
  - suppression accidentelle ou malveillante sur le serveur, répercutée sur le Drive par `rclone sync`
    (seule l'archive hebdomadaire immuable protège : dumps manuels et un dump par mois) ;
  - **confidentialité** : dumps et uploads en clair sur le Drive (dumps : SurgicalHub seulement ; uploads : aussi ceux d'une autre application) ;
  - **restaurabilité jamais prouvée** : aucun test de restauration ;
  - aucune alerte en cas d'échec d'une sauvegarde : il faut lire `backup.log`, dont les lignes sont
    d'ailleurs écrites deux fois.

### Travaux nécessaires à la mise en service

1. L'utilisateur confirme la copie hors serveur de la passphrase et du `.env`.
2. Décision sur `archive_mysql_weekly.sh` : l'adapter aux `*.gpg` ou l'arrêter.
3. Une PR d'adaptation du script de rotation de D-164 :
   - versions officielles et liste explicite, `incoming/` ;
   - **cache de build limité à SurgicalHub** (§6) ;
   - et, si les deux autres applications en sont d'accord, retrait de leurs volumes d'uploads de la sauvegarde SurgicalHub.
4. `install.sh --apply-scripts`, puis un premier cycle manuel :
   - `backup_mysql.sh`, `backup_volumes.sh` ;
   - `restore_test.sh` ;
   - `backup_offsite.sh` ;
   - `restore_test.sh --from-remote`.
5. `install.sh --apply-crontab`, qui remplace les 4 anciennes lignes, avec la rotation en dry-run.
6. Faire pointer `BACKUP_MYSQL` de `deploy/remote.sh` sur le nouveau `backup_mysql.sh`.
7. Après plusieurs dry-runs relus, rotation réelle (`--apply`), locale puis distante.

Chaque étape demande un accord explicite. Aucune sauvegarde existante n'est supprimée tant que la rotation
réelle n'est pas autorisée.

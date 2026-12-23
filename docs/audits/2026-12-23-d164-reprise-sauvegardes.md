# D-164 — Reprise des sauvegardes : compatibilité, corrections et plan d'installation (2026-12-23)

Reprise de D-164 (PR #36 et #38, fusionnées) **sans réimplémentation**. Le travail se limite à :

- vérifier, en lecture seule sur le serveur, que la chaîne reste compatible avec l'infrastructure
  actuelle ;
- corriger ce qui ne l'est plus ;
- préparer une installation progressive.

**Rien n'est installé ni activé par ce lot** : ni passphrase, ni script sur le serveur, ni ligne de
crontab. L'ancien système continue de tourner tel quel.

Aucun secret n'apparaît dans ce document. Pour les fichiers secrets, seuls les noms de variables,
les droits et les tailles ont été lus.

## 1. État réel du serveur (lecture seule, 2026-12-23)

| Élément | Constat |
|---|---|
| Scripts D-164 sur le serveur | **absents** (`/home/deploy/scripts/surgicalhub-backup/` n'existe pas) |
| Configuration `~/.config/surgicalhub-backup.conf` | absente |
| Passphrase `~/.surgicalhub-backup-passphrase` | **présente** (600, 65 octets, 2026-10-25) ; sa copie hors serveur n'a pas pu être vérifiée par l'agent |
| Dossier Drive `…/surgicalhub-chiffre/` | absent |
| Sauvegarde du volume `surgicalhub_var` (clés JWT, registre des versions) | **aucune**, hormis la copie faite par `deploy/remote.sh` dans `deploy-backups/<horodatage>/` à chaque déploiement |
| Test de restauration | **jamais exécuté** par D-164 |
| Ancien système (crontab) | `backup_mysql.sh` 03:00, `backup_uploads.sh` 03:15, `sync_gdrive.sh` 03:30 (`rclone sync`), `rotate_backups.sh` 04:00 (30 jours), `archive_mysql_weekly.sh` dimanche 02:30 (`copy --immutable`) |
| Copies hors serveur actuelles | Drive `…/mysql` 48 fichiers, `…/uploads`, `…/archive-mysql` 58 fichiers, `…/archive-mysql-20261023` 184 fichiers |
| Outils | gpg 2.4.4, rclone 1.74.3 (`~/bin`), `logger` et `curl` présents ; **aucun client de messagerie** (`mail`, `sendmail`, `msmtp`) |
| Images nécessaires | `alpine:latest` et `mysql:8.0` présentes (conservées par BL-133) |
| `.env` de production | droits **664** (lisible par le groupe et les autres comptes du serveur) : voir §7 |

### MySQL partagé (correction du rapport BL-133)

Le rapport du 2026-12-23 (`2026-12-23-maintenance-stockage-vps.md`, §2 et §8) affirmait que les
dumps `all_*` contiennent les bases d'autres applications. **C'est inexact.**

- Le MySQL partagé ne contient qu'un schéma peuplé, `surgicalhub` (78 tables, environ 35 Mo).
- Les autres schémas présents sont vides.
- Les autres applications utilisent leurs propres conteneurs de base et leurs propres sauvegardes.

`--all-databases` reste utilisé, car il inclut aussi les comptes et les droits MySQL. Ce choix ne
touche la politique d'aucune autre application.

### Ce que l'ancien système fait pour d'autres que SurgicalHub

`backup_uploads.sh` archive, en plus de `surgicalhub_uploads`, le volume d'uploads d'une autre
application. Cette archive est ensuite tournée par `rotate_backups.sh` et copiée par
`sync_gdrive.sh`.

**Ces trois scripts ne sont donc pas propres à SurgicalHub** : D-164 ne les modifie pas et ne les
retire jamais. Seuls deux anciens scripts sont propres à SurgicalHub : `backup_mysql.sh` et
`archive_mysql_weekly.sh`.

## 2. Écarts entre D-164 (2026-10) et l'infrastructure actuelle, et corrections

| # | Écart | Correction (ce lot) |
|---|---|---|
| 1 | `rotate_backups.sh` lançait un **`docker builder prune` global** dès que le cache dépassait 8 Go. Il touchait donc le cache de toutes les applications. Il supprimait aussi des images et `releases/` selon une règle « 5 plus récentes » qui ne correspond pas à la politique BL-133 (active + précédente + 4 officielles + liste protégée), et il ignorait `incoming/`. | Images, `releases/`, `incoming/` et cache de build **retirés du périmètre** de la rotation des sauvegardes. Ils relèvent de la maintenance du stockage (BL-133), qui n'utilise jamais de nettoyage global. Plus aucune commande Docker de suppression dans la chaîne de sauvegarde (testé). |
| 2 | `UPLOAD_VOLUMES` incluait par défaut les uploads de deux autres applications. | Par défaut : `surgicalhub_uploads` seulement. |
| 3 | Les `*.gpg` devaient être écrits dans `backups/mysql` et `backups/uploads`, à côté des fichiers en clair de l'ancien système. `sync_gdrive.sh` les aurait alors dupliqués sur le Drive, et la rotation D-164 aurait aussi géré les dumps en clair. | Arborescence propre `backups/surgicalhub-chiffre/{mysql,uploads,surgicalhub-var,secrets,status}`. La rotation ne gère plus que les `*.gpg`. Les fichiers en clair de l'ancien système ne sont jamais touchés (testé). |
| 4 | `install.sh --apply-crontab` **remplaçait** les quatre anciennes lignes, dont celles qui servent aussi une autre application. | La phase 1 **ajoute** le bloc D-164 à côté de l'ancien système. La phase 3 (`--retire-old`) ne fait que **commenter** les deux anciennes lignes propres à SurgicalHub, avec une copie préalable de la crontab, et seulement si le contrôle quotidien est au vert et qu'un test de restauration depuis le Drive a réussi. |
| 5 | Aucune alerte : un échec n'était visible que dans `backup.log`. | Pour chaque script, statut dans `status/<script>.status` et journal système. `ALERT_CMD` facultatif (message sans secret). Nouveau `check_backups.sh` quotidien : fraîcheur de chaque série, statuts, âge des tests de restauration, passphrase. Il appelle une URL de battement de cœur facultative. |
| 6 | Le `.env` de production n'avait **aucune copie hors serveur**. Or sans lui, les clés JWT restaurées sont inutilisables (`JWT_PASSPHRASE`). | Copie quotidienne **chiffrée** du `.env` (`secrets/surgicalhub_env_*.gpg`, chiffrée avant toute écriture sur disque), copiée hors serveur. Le test de restauration vérifie le déchiffrement et la présence des variables attendues (noms seulement). |
| 7 | `archive_mysql_weekly.sh` ne traite que les dumps en clair. | Remplacement progressif : `backup_offsite.sh` alimente `…/surgicalhub-chiffre/archive/` en `copy --immutable` avec le premier dump chiffré de chaque mois et chaque dump d'avant déploiement. Aucune rotation n'y supprime quoi que ce soit (testé, y compris le refus d'écraser un fichier archivé). |
| 8 | Horaires : les nouvelles tâches à 03:00–04:00 seraient tombées exactement sur les anciennes. | Chaîne D-164 de 01:10 à 01:55 UTC, tests le dimanche à 00:30 (local) et 00:45 (Drive, premier dimanche du mois), contrôle quotidien à 07:00 UTC. Aucune collision avec les tâches existantes. |
| 9 | `backups/code` et `deploy-backups/` étaient tournés. | **Conservés** (décision du 2026-12-23) : calculés et affichés, jamais supprimés tant que `ROTATE_CODE=0`. |

Tests : rotation 33, hors serveur 24 et bout en bout 26 contrôles, tous verts.

- `rotation` et `hors serveur` tournent sous Linux, avec un faux Docker et un faux rclone.
- Le test de bout en bout tourne sur un vrai Docker jetable : MySQL, volumes, restauration locale
  puis depuis la copie hors serveur sans aucune copie locale, refus d'une sauvegarde altérée,
  alertes.

## 3. Politique de sauvegarde visée

| Exigence | Mise en œuvre |
|---|---|
| Chiffrement | AES-256 (gpg symétrique), passphrase en 600. Chaque fichier est relu après écriture et accompagné de son `.sha256`. |
| Copie hors serveur à l'abri des suppressions locales | `rclone copy` uniquement, jamais `sync` : une suppression locale ne se répercute jamais. La rotation distante est **indépendante** (30 j / 12 sem. / 24 mois ; volumes 90 j). Elle ne s'applique que si la dernière copie est vérifiée. L'archive immuable n'est jamais tournée. |
| Bases | dump quotidien chiffré, plus un dump chiffré avant chaque déploiement (phase 3, §5) |
| Uploads | archive quotidienne chiffrée de `surgicalhub_uploads` |
| Clés JWT et registre des versions | archive quotidienne chiffrée de `surgicalhub_var`, sans `cache/` ni `log/` |
| `.env` | copie quotidienne chiffrée, hors serveur chiffrée ; plus une copie hors du VPS gérée par l'utilisateur (§4) |
| Intégrité | SHA-256 à l'écriture, relecture du déchiffrement, `rclone check` de la dernière copie distante, contrôles du test de restauration |
| Tests de restauration | chaque dimanche en local ; le premier dimanche du mois **depuis le Drive**, sans copie locale. Toute rotation réelle est refusée sans test réussi depuis moins de 35 jours. |
| Alertes | statut par script, journal système, `ALERT_CMD`, `check_backups.sh` quotidien, battement de cœur facultatif |
| Rétention locale | dumps 14 j / 8 sem. / 12 mois ; avant déploiement 10 ; volumes et `.env` 30 j, minimum 3 ; `backups/code` et `deploy-backups` conservés |

## 4. Ce que l'utilisateur doit conserver hors du VPS

Pour une restauration complète après la perte totale du serveur, il faut, **en dehors du VPS et du
compte Google qui reçoit les copies** :

1. **La passphrase des sauvegardes**, entrée « SurgicalHub — passphrase des sauvegardes D-164 » d'un
   gestionnaire de mots de passe, avec son empreinte courte. Sans elle, aucune sauvegarde chiffrée
   n'est lisible.
2. **Le `.env` de production**, comme pièce jointe ou note sécurisée du même gestionnaire. La copie
   chiffrée sur le Drive le contient aussi, mais elle dépend de la passphrase : la copie
   personnelle évite le point de défaillance unique.
3. **Le `.env` du MySQL partagé** (`/opt/stack/mysql/.env`, mot de passe root). Il est nécessaire
   pour recréer le service de base.
4. **L'accès au compte Google du Drive** (mot de passe et méthode de secours de la double
   authentification). La configuration `rclone` se recrée à partir de ce compte : inutile de la
   copier.
5. **L'accès au VPS et au registre DNS** : clé SSH ou accès de secours de l'hébergeur, compte
   du fournisseur de domaine.
6. Le dépôt Git, déjà hors du VPS (GitHub). Il redonne le code et les scripts de déploiement.

Méthode recommandée, sans jamais faire passer un secret par une conversation, un ticket ou Git :

- l'utilisateur ouvre lui-même un terminal sur le serveur (**pas** via le préfixe `!` de Claude Code) ;
- il affiche le fichier avec `less`, puis le copie dans le gestionnaire de mots de passe ;
- il note l'empreinte courte `sha256sum <fichier> | cut -c1-16`.

Pour vérifier plus tard, il suffit de comparer les empreintes. Une fois par an, il vérifie qu'il sait
déchiffrer une sauvegarde téléchargée du Drive à partir du seul gestionnaire de mots de passe.

## 5. Plan d'installation (chaque étape sur accord explicite, avec vérification et retour arrière)

Retour arrière commun : l'ancien système n'est jamais désinstallé. Chaque modification de crontab
est précédée d'une copie dans `backups/cron/crontab_before_d164_<phase>_<horodatage>.txt` ; revenir
en arrière consiste à la recharger (`crontab <copie>`). Aucun fichier de sauvegarde n'est jamais
supprimé par l'installation.

| Étape | Action | Par qui | Vérification | Retour arrière |
|---|---|---|---|---|
| 0 | Mettre la passphrase, le `.env` de production et celui du MySQL dans le gestionnaire de mots de passe (§4). Choisir le canal d'alerte (§7, décision 1). | utilisateur | l'utilisateur confirme ; l'agent ne voit que droits et taille | — |
| 1 | Fusion de cette PR | utilisateur | CI verte (`backup-d164`, backend, inventaire) | revert |
| 2 | `install.sh` (différences), puis `install.sh --apply-scripts` : scripts dans `/home/deploy/scripts/surgicalhub-backup/` (700) | agent | liste des fichiers « nouveau », crontab inchangée | supprimer le dossier (aucun effet) |
| 3 | `~/.config/surgicalhub-backup.conf` (600) d'après `backup.conf.example` : `ALERT_CMD` et/ou `HEARTBEAT_URL` selon la décision 1 | agent, valeur fournie par l'utilisateur hors conversation si c'est un jeton | droits 600, aucune valeur affichée | supprimer le fichier |
| 4 | Premier cycle **manuel** : `backup_mysql.sh`, `backup_volumes.sh`, `restore_test.sh`, `backup_offsite.sh`, `restore_test.sh --from-remote`, `check_backups.sh` | agent | voir le détail sous ce tableau | rien à défaire : dossiers nouveaux, ancien système intact |
| 5 | **Phase 1** : `install.sh --apply-crontab`, qui ajoute le bloc à côté de l'ancien ; les rotations restent en dry-run | agent | après 2 nuits : statuts `ok`, `check_backups.sh` au vert, dry-run de rotation relu, anciennes tâches toujours exécutées | recharger la copie de la crontab |
| 6 | Marche en parallèle **au moins 2 semaines**, dont un test du dimanche et un test mensuel depuis le Drive | — | contrôle quotidien au vert ; une alerte volontaire de test reçue (décision 1) | — |
| 7 | **Phase 2** : `install.sh --enable-rotation` (rotation locale et distante réelles des seuls `*.gpg`), refusée sans les deux marqueurs de test | agent, sur accord | dry-run présenté juste avant ; le lendemain, journal des suppressions | recharger la copie de la crontab |
| 8 | **Phase 3** (voir le détail sous ce tableau) | agent, sur accord | — | revert de la PR ; recharger la crontab ; les anciens scripts sont toujours présents |
| 9 | Plus tard, sur décision : les anciens dossiers en clair du Drive et les dumps en clair locaux (§7, décision 4) | utilisateur | — | — |

**Étape 4, vérifications :**

- tous les fichiers `*.gpg` ont leur `.sha256` ;
- le test local réussit ;
- le dossier Drive `surgicalhub-chiffre/` n'est accessible qu'au propriétaire ;
- le test depuis le Drive réussit sans copie locale ;
- le contrôle quotidien est au vert, sauf « rotate jamais exécuté ».

**Étape 8, phase 3, actions :**

- a) Faire passer `deploy/remote.sh` à `BACKUP_MYSQL=/home/deploy/scripts/surgicalhub-backup/backup_mysql.sh`
  avec `--pre-deploy <tag>`. C'est une PR dédiée, qui modifie D-163. Le dump d'avant déploiement
  devient alors chiffré et archivé de façon immuable.
- b) `install.sh --retire-old` : seules les lignes `backup_mysql.sh` (ancien) et
  `archive_mysql_weekly.sh` sont commentées.
- c) Retirer la ligne `surgicalhub_uploads` d'`backup_uploads.sh`, ce qui arrête l'archive en clair
  de SurgicalHub. La ligne de l'autre application reste intacte.

**Étape 8, vérifications :**

- le dump d'avant déploiement est chiffré au déploiement suivant ;
- l'ancienne archive hebdomadaire n'archive plus rien (aucun dump en clair nouveau) ;
- l'autre application garde ses uploads sauvegardés.

`sync_gdrive.sh` et l'ancien `rotate_backups.sh` restent actifs : ils servent aussi l'autre
application. Avec la phase 3, ils ne voient plus de nouveau fichier en clair de SurgicalHub. Les
anciens fichiers en clair disparaissent d'eux-mêmes après 30 jours, en local comme dans le miroir
`…/mysql`. L'archive `…/archive-mysql` reste intacte.

**Remplacement d'`archive_mysql_weekly.sh`.**

1. Dès la phase 1, l'archive immuable chiffrée fonctionne **en double** de l'ancienne.
2. L'ancienne n'est commentée qu'en phase 3, une fois que le dump d'avant déploiement passe par
   la chaîne chiffrée (étape 8a). C'est le seul flux qui justifiait encore une archive en clair.
3. Le script et ses archives ne sont jamais supprimés.

**Écart d'archive constaté (20/12 contre 08/12) : expliqué.** Le dernier passage d'`archive_mysql_weekly.sh`,
le 2026-12-20 à 02:30 UTC, n'avait rien à archiver. Les dumps manuels du 2026-12-20 (07:34 et 07:43)
et du 2026-12-22 sont postérieurs ; ils seront archivés le dimanche 2026-12-27. Le fichier archivé
le plus récent est donc celui du 2026-12-08, copié le 2026-12-13. Les deux constats étaient exacts :
l'un portait sur la date d'exécution du script, l'autre sur la date du fichier archivé le plus récent.

## 6. Risques résiduels

- **Le jeton rclone du serveur permet aussi de supprimer à distance.** Un attaquant qui contrôle le
  VPS pourrait effacer le Drive. `copy --immutable` empêche l'écrasement, pas la suppression. Deux
  parades possibles : une copie périodique de `…/surgicalhub-chiffre/archive` vers un emplacement
  que le jeton du serveur ne peut pas écrire (seconde destination ou copie manuelle), et la
  corbeille du Drive (30 jours). Décision 3.
- **La passphrase est sur le serveur**, nécessairement, pour chiffrer sans intervention. Un
  attaquant qui contrôle le VPS lit donc les sauvegardes, comme il lirait la base. Le chiffrement
  protège la copie **hors** serveur.
- **Alertes sans canal de sortie** tant que la décision 1 n'est pas prise : seuls le journal système
  et les fichiers de statut existent. Le battement de cœur est le seul moyen d'être alerté si le
  serveur lui-même tombe (lien avec BL-001, supervision externe).

## 7. Décisions attendues

1. **Canal d'alerte** :
   - (a) un service de battement de cœur (`HEARTBEAT_URL`), recommandé : il alerte aussi quand rien
     ne tourne ;
   - (b) une notification push (`ALERT_CMD` vers un sujet privé) ;
   - (c) les deux.

   Aucun client de messagerie n'est installé sur le serveur, et en installer un modifierait la
   configuration du serveur.
2. **Droits du `.env` de production : 664 aujourd'hui.** Recommandation : 600, qui suffit à Docker
   Compose, lancé par le même compte. C'est une modification de configuration de production, à
   faire sur accord.
3. **Copie hors de portée du jeton du serveur** (§6) : oui ou non, et vers quel emplacement.
4. **Sort des anciens dossiers en clair** (Drive `…/mysql`, `…/uploads`, `…/archive-mysql*` ;
   locaux `backups/mysql`, `backups/uploads`) : conservation recommandée au moins 12 mois après la
   phase 3. Toute suppression fera l'objet d'une liste soumise pour décision.
5. **`backups/code` et `deploy-backups/`** : conservés pour l'instant (`ROTATE_CODE=0`). Leur
   rotation (10 dernières, plus la sauvegarde legacy tant que `rollback-legacy` existe) attend une
   décision.

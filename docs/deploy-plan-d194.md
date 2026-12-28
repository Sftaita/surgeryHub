# Plan de mise en production — D-194 (postes libres récurrents, Batches 02 et 03)

Préparé le 2026-12-28. **Rien n'est exécuté sans l'accord explicite de l'utilisateur**, à chaque
étape marquée « accord » : fusion, migration, déploiement, activation du cron. Ce document suit
`docs/deployment-versioning.md` (§2 à §7), `docs/production-checklist.md` et `deploy/deploy.sh`
(D-163, D-187). Il ne précise que ce qui est propre à D-194.

Interdits pendant toute la procédure :
- aucune donnée métier fictive en production (aucun poste libre, aucune réservation de test) ;
- aucune modification automatique des affiliations hospitalières ;
- jamais `migrations:migrate prev` ni `down()` : ils suppriment les lignes `FREE_POST` ;
- jamais de retour direct à la production antérieure après la première date `WITHDRAWN`
  (`enum-compat.php` répond `exit 3`) : le retour arrière passe par la release de repli.

## 0. Versions

| Élément | Commit complet | Remarque |
|---|---|---|
| Production active (au dernier relevé) | `a9f8465563b683e9a85d0972f37063517592e810` | `v2026.12.22-prod`, à relire sur le serveur (§2) |
| `main` | `34b396dc10eb8b1a15abba08dc7d9345f4b5088e` | `a9f8465..34b396dc` : documentation seulement |
| Release de repli D-187 | `c61f91c184ec07cf97cd4b9ec69b97bf630457c1` | branche `rollback/d194-compat`, **jamais fusionnée** ; base `34b396dc` + 2 migrations D-194 + lecture des données D-194 |
| PR #134 (Batch 02) | `7feb395a51b4b18da6bc43d454771c26971e7287` | base `main` |
| PR #135 (Batch 03) | tête de `feat/d194-batch03-reservation` | base `feat/d194-postes-libres`, à repointer sur `main` après #134 |
| Release D-194 | `$SHA_D194` | commit de fusion de #135 sur `main`, noté après la fusion |

## 1. Fusion (accord)

Préalable : A-06 (BL-138) arbitré. Soit une PR distincte, fusionnée et testée avant la mise en
production, soit une acceptation explicite du risque.

1. Vérifier que `main` n'a pas évolué de façon incompatible : `git log 34b396dc..origin/main`. Tout
   commit nouveau est relu ; en cas de conflit ou de changement touchant le planning, les
   migrations ou `deploy/`, **arrêt** et nouvel accord.
2. Fusionner #134 (commit de fusion). La CI de `main` doit être verte.
3. Repointer la base de #135 sur `main` (pas automatique : `delete_branch_on_merge` est désactivé).
   Contrôler que le diff de la PR ne contient plus que le Batch 03.
4. Relancer la CI (backend, frontend, registre) sur la tête finale de #135, puis fusionner #135.
5. Noter `SHA_D194` (commit de fusion). Contrôles :
   - l'arbre de `SHA_D194` est identique à celui de la tête testée de #135 (`git diff --stat <tête> $SHA_D194` vide) ;
   - A-01 à A-05 et O-3 sont présents (§8) ;
   - `deploy/deploy.sh pending $SHA_D194` est relu.

## 2. Contrôle préalable en lecture seule (le jour J)

```bash
ssh surgicalhub-prod 'readlink /opt/stack/apps/surgicalhub/current'          # attendu : releases/a9f8465…
ssh surgicalhub-prod 'docker exec surgicalhub-php php bin/console app:release:show'   # OFFICIAL, v2026.12.22-prod
ssh surgicalhub-prod 'docker exec surgicalhub-php php bin/console doctrine:migrations:status --env=prod'
#   attendu : Executed 101, New 0, dernière Version20261207100000. Toute autre valeur : arrêt.
```

```sql
-- docker exec -i mysql sh -c 'mysql -uroot -p"$MYSQL_ROOT_PASSWORD" surgicalhub'
SHOW TABLES LIKE 'free_schedule_post';                         -- attendu : vide
SHOW TABLES LIKE 'room_reservation_cancellation_request';      -- attendu : vide
SHOW COLUMNS FROM released_operating_room_slot LIKE 'source';  -- attendu : vide
-- La migration 20261226100000 crée un index UNIQUE sur takeover_mission_id : attendu, aucune ligne.
SELECT takeover_mission_id, COUNT(*) FROM released_operating_room_slot
 WHERE takeover_mission_id IS NOT NULL GROUP BY takeover_mission_id HAVING COUNT(*) > 1;
```

**Empreintes avant** (à garder dans le rapport, à recomparer en §6) :

```sql
SELECT 'mission' t, COUNT(*) n, BIT_XOR(CRC32(CONCAT_WS('|', id, status, surgeon_id, IFNULL(instrumentist_id,'-'), site_id, start_at, end_at))) fp FROM mission
UNION ALL SELECT 'released_operating_room_slot', COUNT(*), BIT_XOR(CRC32(CONCAT_WS('|', id, status, occurrence_date, IFNULL(claimed_by_id,'-'), IFNULL(takeover_mission_id,'-')))) FROM released_operating_room_slot
UNION ALL SELECT 'surgeon_mission_request', COUNT(*), BIT_XOR(CRC32(CONCAT_WS('|', id, status))) FROM surgeon_mission_request
UNION ALL SELECT 'mission_publication', COUNT(*), BIT_XOR(CRC32(CONCAT_WS('|', id, IFNULL(mission_id,'-')))) FROM mission_publication
UNION ALL SELECT 'site_membership', COUNT(*), BIT_XOR(CRC32(CONCAT_WS('|', id, user_id, site_id))) FROM site_membership;
```

## 3. Sauvegarde vérifiée et restauration contrôlée (accord)

1. `ssh surgicalhub-prod "/home/deploy/scripts/backup_mysql.sh"` ; noter le chemin exact du dump.
2. Vérifier le dump : taille non nulle, `zcat … | tail -1` = `-- Dump completed`, présence de la base
   `surgicalhub`.
3. **Restauration contrôlée** : restaurer la seule base `surgicalhub` du dump dans une base jetable
   (`surgicalhub_restore_check`, jamais `surgicalhub`), suivant `docs/backup-and-restore.md`
   § « Restaurer la base MySQL ». Comparer les empreintes du §2 entre la base jetable et la
   production, puis supprimer la base jetable.
4. `activate` refait ses propres sauvegardes avant chaque bascule (`backup_before_switch`).

## 4. Release de repli, puis migrations (accord, hors activité)

La release de repli est installée **en premier** : elle porte les deux migrations et sait lire toutes
les données D-194. Une fois installée, un retour arrière a toujours une cible compatible.

```bash
SHA_COMPAT=c61f91c184ec07cf97cd4b9ec69b97bf630457c1
export DEPLOY_MAIN_REF=origin/rollback/d194-compat      # commit validé hors de main (précédent : rollback/d178-compat)
deploy/deploy.sh prepare  "$SHA_COMPAT"
deploy/deploy.sh upload   "$SHA_COMPAT"
deploy/deploy.sh stage    "$SHA_COMPAT"
deploy/deploy.sh build    "$SHA_COMPAT"
deploy/deploy.sh migrations "$SHA_COMPAT"   # dry-run : relire le SQL (2 migrations, aucun DROP/DELETE/TRUNCATE dans up())
deploy/deploy.sh compat   "$SHA_COMPAT"     # attendu : « compatible »
deploy/deploy.sh activate "$SHA_COMPAT"     # sauvegardes, bascule, redémarrage php + worker, contrôle REVISION
deploy/deploy.sh migrate  "$SHA_COMPAT"     # aussitôt après activate (constat F-2 : quelques secondes de 500 possibles)
unset DEPLOY_MAIN_REF
```

Attendu après `migrate` : `Executed 103, New 0`, dernière `Version20261226100000`. Les deux
migrations sont additives :
- `Version20261224100000` : table `free_schedule_post` ; colonnes `source` (défaut
  `ABSENCE_RELEASE`), `free_post_id`, `withdrawn_*` ; `post_id` nullable ; index unique
  `(free_post_id, occurrence_date)` ;
- `Version20261226100000` : table `room_reservation_cancellation_request` ; index unique sur
  `takeover_mission_id`.

Tests de santé courts (§6, lignes 1 à 8), puis une salle libérée par absence s'affiche chez un
chirurgien concerné, s'il en existe. La release de repli reste `PENDING_VALIDATION`, sans tag.

## 5. Release D-194 (accord)

```bash
deploy/deploy.sh prepare  "$SHA_D194"
deploy/deploy.sh upload   "$SHA_D194"
deploy/deploy.sh stage    "$SHA_D194"
deploy/deploy.sh build    "$SHA_D194"
deploy/deploy.sh migrations "$SHA_D194"   # attendu : aucune migration nouvelle
deploy/deploy.sh compat   "$SHA_D194"     # attendu : « compatible »
deploy/deploy.sh activate "$SHA_D194"
```

`deploy/deploy.sh migrate "$SHA_D194"` ne doit rien exécuter (`New 0`) ; le lancer seulement s'il
faut vider le cache et redémarrer comme d'habitude.

## 6. Contrôles après déploiement (lecture seule, sans donnée fictive)

1. Tests de santé de `docs/deployment-versioning.md` §5 : frontend 200, login 400 sur corps vide,
   `.env` 404, conteneurs `Up`, migrations à jour, `app:release:show` = `SHA_D194` en
   `PENDING_VALIDATION`, `deploy.sh status`, en-têtes de cache.
2. Journaux : `docker logs surgicalhub-php --tail 50` sans `CRITICAL` ; `docker logs
   surgicalhub-worker --tail 30` : consommateur actif, aucune erreur de désérialisation. D-194
   n'ajoute aucune classe de message.
3. Empreintes du §2 : identiques. `released_operating_room_slot` peut seulement gagner des lignes
   nouvelles si une absence est déclarée pendant l'opération ; dans ce cas, les relever.
4. Aucune ligne D-194 n'a été créée par le déploiement :
   ```sql
   SELECT COUNT(*) FROM free_schedule_post;                       -- 0
   SELECT source, COUNT(*) FROM released_operating_room_slot GROUP BY source;   -- ABSENCE_RELEASE seulement
   SELECT COUNT(*) FROM room_reservation_cancellation_request;    -- 0
   ```
5. Navigation, avec un compte manager réel, sans rien enregistrer : Planning → Configuration →
   Postes affiche la section des postes libres, vide. Avec un compte chirurgien : « Salles
   disponibles » se charge et ne montre que les salles libérées par absence.
6. Ancien frontend en cache (A-04) : le serveur refuse une réservation de poste libre sans
   `firmCommitmentAcknowledged` (`409 FREE_POST_COMMITMENT_NOT_ACKNOWLEDGED`). Aucun poste libre
   n'existant à ce stade, rien n'est à tester en production. Le cas est couvert par la recette
   (A04-R) et par les tests.
7. `deploy/deploy.sh mark "$SHA_D194" v2026.MM.JJ-prod` seulement après validation et tag Git poussé
   (§7 de `deployment-versioning.md`). Puis `docs/production.md`, le registre `D-194` (BL-074) et le
   rapport final (§6 de `deployment-versioning.md`).

Le premier poste libre réel est créé par un manager, quand il le décide. Prérequis métier : les
chirurgiens qui opèrent au site doivent y être affiliés par un manager, rien n'est automatique.

## 7. Retour arrière (accord) — jamais destructif

| Situation | Action |
|---|---|
| Problème avec la release D-194 | 1. retirer la ligne cron (§9) ; 2. `deploy/deploy.sh rollback c61f91c184ec07cf97cd4b9ec69b97bf630457c1` (contrôle `enum-compat` : « compatible ») ; 3. tests de santé |
| Problème pendant l'étape §4, avant toute donnée D-194 | `deploy/deploy.sh rollback a9f8465563b683e9a85d0972f37063517592e810` : ce code (identique à `34b396dc`) tourne sur le schéma migré tant qu'aucune valeur `WITHDRAWN` n'existe (vérifié en local : RB-01, RB-02, `enum-compat` « compatible ») ; sinon `exit 3`, utiliser la release de repli |
| Réinstaller D-194 après un repli | `deploy/deploy.sh rollback "$SHA_D194"` ou `activate` : 0 migration, données intactes, puis remettre la ligne cron |

Ce que fait la release de repli (`c61f91c1`) :
- elle masque les dates de poste libre et refuse toute action dessus ;
- elle garde les réservations, missions et demandes d'annulation, et sait les lire ;
- D-124 et les missions issues d'un poste libre restent exploitables.

Le worker de la release de repli ignore les notifications `ROOM_CANCELLATION_*` encore en file :
`default` du gestionnaire, aucune erreur.

## 8. Contenu final attendu (contrôle avant fusion de #135)

| Correctif | Où | Test |
|---|---|---|
| A-01 double création de poste | #134 | test frontend du formulaire, S5-09-R1/R2 |
| A-05 retrait à tort au-delà de l'horizon | #134 | `FreeSchedulePostFunctionalTest`, R4-03-R |
| A-02 message « réservée » | #135 | A02-R |
| A-03 liste chirurgien paginée | #135 | A03-R |
| A-04 engagement exigé par le serveur | #135 | A04-R, A04-NR |
| O-3 aucune réservation différée hors ligne | #135 | `ReleasedRoomCard.test.tsx`, O3-01-R2, O3-02 |

## 9. Cron `app:free-posts:materialize` (accord distinct)

Le cron prolonge chaque jour l'horizon de 13 semaines des postes libres actifs. La création ou la
modification d'un poste matérialise déjà ses dates. Sans cron, l'horizon recule d'un jour par jour.
La commande est idempotente et jamais destructive : elle ne retire pas une date réservée.

| | |
|---|---|
| Commande | `php bin/console app:free-posts:materialize --env=prod` ; `--dry-run` : prévisualisation sans écriture |
| Fréquence | quotidienne, **00:20 Europe/Brussels** : juste après le changement de jour métier ; hors des heures de changement d'heure (02:00–03:00) et des sauvegardes (03:00) |
| Fuseau | `CRON_TZ=Europe/Brussels` pour cette ligne, puis `CRON_TZ=UTC` remis juste après : un `CRON_TZ` vaut pour toutes les lignes qui suivent. L'horizon est calculé en Europe/Brussels par la commande elle-même |
| Concurrence | `flock -n` sur `/home/deploy/locks/free-posts-materialize.lock` (un run à la fois). Côté base, verrou `PESSIMISTIC_WRITE` par poste et index unique `(free_post_id, occurrence_date)` : pas de doublon même face à une création par un manager (`FreePostMaterializationConcurrencyTest`) |
| Journal | `/home/deploy/logs/free-posts-materialize.log` : sortie de la commande (« N occurrence(s) créée(s) jusqu'au JJ/MM/AAAA »), puis `OK — exit=0`, `ERREUR — exit=N` ou `SKIP` |
| Erreur | une transaction par poste : les postes déjà traités restent faits, la commande s'arrête en code non nul, le run suivant reprend (idempotent). Aucune alerte automatique aujourd'hui (BL-001) : lire le journal |

Script `/home/deploy/scripts/free_posts_materialize.sh` (`750`), sur le modèle de D-177 :

```bash
#!/bin/bash
# free_posts_materialize.sh — D-194 (D-9) : prolonge chaque jour l'horizon des postes libres actifs
# (app:free-posts:materialize). Idempotent, jamais destructif. RETIRÉ de la crontab avant tout repli.
set -uo pipefail

LOG=/home/deploy/logs/free-posts-materialize.log
LOCK=/home/deploy/locks/free-posts-materialize.lock
PROJECT_DIR=/opt/stack/apps/surgicalhub
CONTAINER=surgicalhub-php
DOCKER=/usr/bin/docker
FLOCK=/usr/bin/flock

mkdir -p "$(dirname "$LOG")" "$(dirname "$LOCK")"
log() { echo "[$(date '+%Y-%m-%d %H:%M:%S')] $*" >> "$LOG"; }

exec 200>"$LOCK"
if ! "$FLOCK" -n 200; then
  log "[free-posts-materialize] SKIP — exécution précédente encore en cours (lock actif)"
  exit 0
fi

cd "$PROJECT_DIR" || { log "[free-posts-materialize] ERREUR : $PROJECT_DIR introuvable"; exit 1; }

if ! "$DOCKER" inspect -f '{{.State.Running}}' "$CONTAINER" 2>/dev/null | grep -q true; then
  log "[free-posts-materialize] ERREUR : conteneur $CONTAINER non démarré"
  exit 1
fi

OUTPUT=$("$DOCKER" compose exec -T php php bin/console app:free-posts:materialize --env=prod 2>&1)
RC=$?
echo "$OUTPUT" >> "$LOG"
if [[ $RC -eq 0 ]]; then log "[free-posts-materialize] OK — exit=$RC"; else log "[free-posts-materialize] ERREUR — exit=$RC"; fi
exit "$RC"
```

Activation, sur accord :

```bash
# 1. prévisualisation, dans la release D-194 active
cd /opt/stack/apps/surgicalhub && docker compose exec -T php php bin/console app:free-posts:materialize --dry-run --env=prod
# 2. ajout à la fin de la crontab de deploy (et de deploy/production/server-reference/crontab.txt)
( crontab -l; cat <<'CRON'
# D-194 — prolongation quotidienne de l'horizon des postes libres (00:20 Europe/Brussels)
CRON_TZ=Europe/Brussels
20 0 * * * /home/deploy/scripts/free_posts_materialize.sh >> /home/deploy/logs/free-posts-materialize.log 2>&1
CRON_TZ=UTC
CRON
) | crontab -
crontab -l | grep -c free_posts_materialize.sh      # 1
```

Contrôle de l'horizon, le lendemain puis chaque semaine :

```sql
-- horizon = aujourd'hui (Europe/Brussels) + 90 jours ; chaque poste actif doit avoir sa dernière date
-- dans la dernière période de sa récurrence avant l'horizon (7 jours en hebdomadaire, 14 une semaine sur deux)
SELECT p.id, p.title, p.recurrence_frequency, p.recurrence_interval, MAX(s.occurrence_date) AS derniere_date,
       DATE_ADD(CURDATE(), INTERVAL 90 DAY) AS horizon
  FROM free_schedule_post p
  LEFT JOIN released_operating_room_slot s ON s.free_post_id = p.id
 WHERE p.status = 'ACTIVE' AND (p.end_date IS NULL OR p.end_date >= CURDATE())
 GROUP BY p.id;
```

**Désactivation**, toujours en premier avant un repli vers `c61f91c1` (la commande n'y existe pas) :

```bash
crontab -l | grep -v 'free_posts_materialize.sh' | crontab -
```

Les deux lignes `CRON_TZ` restent sans effet : la seconde rétablit UTC. Remettre la ligne du script
après réinstallation de D-194.

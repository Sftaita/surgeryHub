# Plan de mise en production — D-194 (postes libres récurrents, Batches 02 et 03) et BL-138

Préparé le 2026-12-28, actualisé le même jour après la correction d'A-06 (BL-138, PR #136). **Exécuté le 2026-12-28** : `v2026.12.28-prod` (`962d4f54`) ; compte rendu dans `docs/production.md`. **Rien n'est exécuté sans l'accord explicite de l'utilisateur**, à chaque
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
| Release de repli D-187 | `a30d375ad76c5000954e4febb509f94f8349a3c5` | branche `rollback/d194-compat`, **jamais fusionnée** ; base `34b396dc` + 2 migrations D-194 + lecture des données D-194 (`c61f91c1`) + lecture des alertes `SURGEON_UNAFFILIATED` de BL-138 (`a30d375a`). `c61f91c1` n'est plus une cible : `enum-compat` le refuse dès qu'une telle alerte existe |
| PR #134 (Batch 02) | `7feb395a51b4b18da6bc43d454771c26971e7287` | base `main` |
| PR #135 (Batch 03) | tête de `feat/d194-batch03-reservation` | base `feat/d194-postes-libres`, à repointer sur `main` après #134 |
| PR #136 (BL-138) | tête de `fix/bl138-retrait-affiliation-chirurgien` | base `feat/d194-batch03-reservation`, à repointer sur `main` après #135 |
| Release D-194 | `$SHA_D194` | commit de fusion de **#136** sur `main` (contient #134, #135 et BL-138), noté après la fusion |

## 1. Fusion (accord)

A-06 est corrigé par la PR dédiée #136 (BL-138), décision de l'utilisateur du 2026-12-28. Les trois
PR sont livrées ensemble : la demande d'annulation D-2, que BL-138 doit laisser au chirurgien
désaffilié, n'existe que dans #135. Ordre : #134, puis #135, puis #136.

1. Vérifier que `main` n'a pas évolué de façon incompatible : `git log 34b396dc..origin/main`. Tout
   commit nouveau est relu ; en cas de conflit ou de changement touchant le planning, les
   migrations ou `deploy/`, **arrêt** et nouvel accord.
2. Fusionner #134 (commit de fusion). La CI de `main` doit être verte.
3. Repointer la base de #135 sur `main` (pas automatique : `delete_branch_on_merge` est désactivé).
   Contrôler que le diff de la PR ne contient plus que le Batch 03.
4. Relancer la CI (backend, frontend, registre) sur la tête finale de #135, puis fusionner #135.
5. Repointer la base de #136 sur `main`. Contrôler que son diff ne contient plus que BL-138, relancer
   la CI, puis fusionner #136.
6. Noter `SHA_D194` (commit de fusion de #136). Contrôles :
   - l'arbre de `SHA_D194` est identique à celui de la tête testée de #136 (`git diff --stat <tête> $SHA_D194` vide) ;
   - A-01 à A-05, O-3 et BL-138 sont présents (§8) ;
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
-- BL-138 n'ajoute ni table ni colonne : planning_alert.type est un VARCHAR(24), le nouveau type en fait 20.
SELECT CHARACTER_MAXIMUM_LENGTH FROM information_schema.COLUMNS
 WHERE TABLE_SCHEMA = 'surgicalhub' AND TABLE_NAME = 'planning_alert' AND COLUMN_NAME = 'type';   -- 24
```

**Doublons avant l'index unique.** Si la requête sur `takeover_mission_id` renvoie une ligne, la
migration échouerait au milieu de la fenêtre de maintenance : **arrêt avant §3**. Ne rien corriger
en production ; relever les lignes en lecture seule (créneaux, missions, statuts) et demander une
décision. Le code n'écrit jamais deux créneaux pour une même mission (reprise sous verrou, D-124),
d'où le résultat vide attendu.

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

## 4. Release de repli, puis migrations (accord, fenêtre de maintenance courte)

La release de repli est installée **en premier** : elle porte les deux migrations et sait lire toutes
les données D-194 et BL-138. Une fois installée, un retour arrière a toujours une cible compatible.

**Migrations avant l'activation : non conforme à la procédure existante.** Le code de production
actuel fonctionne sur le schéma migré : vérifié en local (RB-01, RB-02, `enum-compat`
« compatible »). Les migrations pourraient donc techniquement passer avant la bascule. Mais
`deploy/remote.sh migrate` refuse toute release qui n'est pas active (« la release active n'est pas
<sha> : migrations refusées »). La procédure D-163 n'exécute les migrations réelles qu'après le
dry-run et l'activation. Les lancer avant imposerait une commande hors procédure
(`compose run` sur l'image non active) ou une modification de `deploy/`. Ce plan ne fait ni l'un ni
l'autre.

**Retenu : une fenêtre de maintenance courte et contrôlée.**
- **Quand.** En dehors de l'activité : soir ou week-end, sans bloc en cours. Les utilisateurs
  concernés (managers) sont prévenus.
- **Étendue.** De `activate` à la fin de `migrate`. Le code de repli lit les nouvelles colonnes de
  `released_operating_room_slot`. Avant la migration, les écrans qui lisent ces salles (salles
  disponibles, planning) peuvent répondre 500. Un message du worker qui touche ces salles échoue,
  puis il est rejoué par Messenger.
- **Durée attendue.** Le redémarrage de `php` et du worker, puis environ 1 s de migration : 0,8 s
  mesurées sur l'instantané de recette. Les deux migrations modifient une seule petite table et
  créent deux tables.
- **Exécution.** Les deux commandes sont enchaînées sur la même ligne, sans pause. Un échec de
  `migrate` est traité tout de suite, selon le §7.

```bash
SHA_COMPAT=a30d375ad76c5000954e4febb509f94f8349a3c5
export DEPLOY_MAIN_REF=origin/rollback/d194-compat      # commit validé hors de main (précédent : rollback/d178-compat)
deploy/deploy.sh prepare  "$SHA_COMPAT"
deploy/deploy.sh upload   "$SHA_COMPAT"
deploy/deploy.sh stage    "$SHA_COMPAT"
deploy/deploy.sh build    "$SHA_COMPAT"
deploy/deploy.sh migrations "$SHA_COMPAT"   # dry-run : relire le SQL (2 migrations, aucun DROP/DELETE/TRUNCATE dans up())
deploy/deploy.sh compat   "$SHA_COMPAT"     # attendu : « compatible »
# ── début de la fenêtre de maintenance ──
deploy/deploy.sh activate "$SHA_COMPAT" && deploy/deploy.sh migrate "$SHA_COMPAT"
# ── fin de la fenêtre : Executed 103, New 0 ──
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
| Problème avec la release D-194 | 1. retirer la ligne cron (§9) ; 2. `deploy/deploy.sh rollback a30d375ad76c5000954e4febb509f94f8349a3c5` (contrôle `enum-compat` : « compatible ») ; 3. tests de santé |
| Problème pendant l'étape §4, avant toute donnée D-194 | `deploy/deploy.sh rollback a9f8465563b683e9a85d0972f37063517592e810` : ce code (identique à `34b396dc`) tourne sur le schéma migré tant qu'aucune valeur `WITHDRAWN` ni alerte `SURGEON_UNAFFILIATED` n'existe (vérifié en local : RB-01, RB-02, `enum-compat` « compatible ») ; sinon `exit 3`, utiliser la release de repli |
| Réinstaller D-194 après un repli | `deploy/deploy.sh rollback "$SHA_D194"` ou `activate` : 0 migration, données intactes, puis remettre la ligne cron |

Ce que fait la release de repli (`a30d375a`) :
- elle masque les dates de poste libre et refuse toute action dessus ;
- elle garde les réservations, missions et demandes d'annulation, et sait les lire ;
- elle lit et liste les alertes `SURGEON_UNAFFILIATED` (action « à revoir »), sans les modifier ;
- D-124 et les missions issues d'un poste libre restent exploitables ;
- un retrait d'affiliation de chirurgien fait pendant le repli ne lève pas d'alerte : c'est le
  comportement de la production actuelle, rétabli à la réinstallation de D-194.

Messages en file Messenger au moment du repli :
- les notifications `ROOM_CANCELLATION_*` sont ignorées sans erreur (`default` du gestionnaire) ;
- un `PlanningAlertRaisedMessage` d'une alerte `SURGEON_UNAFFILIATED` est traité normalement :
  notification au manager, file vide, 0 échec (recette RB-01).

| Repli rejoué en recette (2026-12-28, base isolée, données fictives) | Résultat |
|---|---|
| `enum-compat` : ancien repli `c61f91c1` sur une base contenant des alertes BL-138 | `exit 3` (`planning_alert.type = SURGEON_UNAFFILIATED`) |
| `enum-compat` : repli `a30d375a` | `exit 0`, 72 colonnes vérifiées |
| RB-01 : message BL-138 laissé en file par le worker arrêté, consommé par le worker de repli | PASS |
| RB-02-R : alertes BL-138 et D-196 lues par le manager (API 200, 0 erreur JS, libellé de notification) | PASS |
| RB-03-R : planning et salles disponibles des chirurgiens | PASS |
| RB-04-R : 5 alertes et 4 dates inchangées | PASS |

## 8. Contenu final attendu (contrôle avant fusion de #135)

| Correctif | Où | Test |
|---|---|---|
| A-01 double création de poste | #134 | test frontend du formulaire, S5-09-R1/R2 |
| A-05 retrait à tort au-delà de l'horizon | #134 | `FreeSchedulePostFunctionalTest`, R4-03-R |
| A-02 message « réservée » | #135 | A02-R |
| A-03 liste chirurgien paginée | #135 | A03-R |
| A-04 engagement exigé par le serveur | #135 | A04-R, A04-NR |
| O-3 aucune réservation différée hors ligne | #135 | `ReleasedRoomCard.test.tsx`, O3-01-R2, O3-02 |
| BL-138 (A-06) retrait d'affiliation d'un chirurgien : engagements maintenus, alerte `SURGEON_UNAFFILIATED`, réservations visibles et annulation demandable (D-2) | #136 | `FreePostReservationFunctionalTest` (`test_bl138_*`), `AlertCard.test.tsx`, recette B-00 à B-13 |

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
| Erreur | Une transaction par poste : les postes déjà traités restent faits. La commande s'arrête en code non nul et le passage suivant reprend (idempotent) |
| Remontée d'erreur | Sans nouvelle infrastructure, trois signaux : (1) le fichier d'état `/home/deploy/logs/free-posts-materialize.FAILED` (date et cause), présent tant que le dernier passage a échoué et effacé par le passage réussi suivant ; (2) une ligne syslog `surgicalhub-cron` (`journalctl -t surgicalhub-cron`) ; (3) un e-mail au responsable technique par le transport mail de l'application (`bin/console mailer:test`, Symfony), si `ALERT_TO` et `ALERT_FROM` (l'adresse d'expédition déjà utilisée par l'application, `MAILER_FROM_ADDRESS`) sont renseignés dans `/home/deploy/.config/surgicalhub-cron-alert.conf` (`600`, hors dépôt). Si le conteneur `php` est arrêté, l'e-mail ne part pas : (1) et (2) restent. La supervision externe reste BL-001 |

Script `/home/deploy/scripts/free_posts_materialize.sh` (`750`), sur le modèle de D-177 :

```bash
#!/bin/bash
# free_posts_materialize.sh — D-194 (D-9) : prolonge chaque jour l'horizon des postes libres actifs
# (app:free-posts:materialize). Idempotent, jamais destructif. RETIRÉ de la crontab avant tout repli.
# En cas d'échec : fichier d'état .FAILED, syslog (surgicalhub-cron), e-mail au responsable technique
# par le transport mail de l'application (ALERT_TO dans $CONF, hors dépôt).
set -uo pipefail

LOG=/home/deploy/logs/free-posts-materialize.log
FAILED=/home/deploy/logs/free-posts-materialize.FAILED
LOCK=/home/deploy/locks/free-posts-materialize.lock
CONF=/home/deploy/.config/surgicalhub-cron-alert.conf     # ALERT_TO=<responsable technique> ALERT_FROM=<expéditeur de l'application>
PROJECT_DIR=/opt/stack/apps/surgicalhub
CONTAINER=surgicalhub-php
DOCKER=/usr/bin/docker
FLOCK=/usr/bin/flock

mkdir -p "$(dirname "$LOG")" "$(dirname "$LOCK")"
log() { echo "[$(date '+%Y-%m-%d %H:%M:%S')] $*" >> "$LOG"; }

alert() {
  local summary="$1" running="$2"
  { date '+%Y-%m-%d %H:%M:%S'; echo "$summary"; } > "$FAILED"
  logger -t surgicalhub-cron "free-posts-materialize: $summary" 2>/dev/null || true
  ALERT_TO=""; ALERT_FROM=""; [ -r "$CONF" ] && . "$CONF"
  if [ -n "$ALERT_TO" ] && [ -n "$ALERT_FROM" ] && [ "$running" = yes ]; then
    "$DOCKER" compose exec -T php sh -c 'php bin/console mailer:test "$1" --from="$2" --subject="$3" --body="$4" --env=prod' _ \
      "$ALERT_TO" "$ALERT_FROM" "[SurgicalHub] Échec du cron postes libres" \
      "$summary — détail : $LOG. La commande est idempotente : le prochain passage reprend ; relance manuelle : $0" \
      >> "$LOG" 2>&1 && log "[free-posts-materialize] alerte envoyée" || log "[free-posts-materialize] alerte e-mail NON envoyée (voir $FAILED)"
  fi
}

exec 200>"$LOCK"
if ! "$FLOCK" -n 200; then
  log "[free-posts-materialize] SKIP — exécution précédente encore en cours (lock actif)"
  exit 0
fi

cd "$PROJECT_DIR" || { log "[free-posts-materialize] ERREUR : $PROJECT_DIR introuvable"; alert "$PROJECT_DIR introuvable" no; exit 1; }

if ! "$DOCKER" inspect -f '{{.State.Running}}' "$CONTAINER" 2>/dev/null | grep -q true; then
  log "[free-posts-materialize] ERREUR : conteneur $CONTAINER non démarré"
  alert "conteneur $CONTAINER non démarré" no
  exit 1
fi

OUTPUT=$("$DOCKER" compose exec -T php php bin/console app:free-posts:materialize --env=prod --no-ansi 2>&1)
RC=$?
echo "$OUTPUT" >> "$LOG"
if [[ $RC -eq 0 ]]; then
  log "[free-posts-materialize] OK — exit=$RC"
  rm -f "$FAILED"
else
  log "[free-posts-materialize] ERREUR — exit=$RC"
  alert "app:free-posts:materialize a échoué (exit=$RC) : $(echo "$OUTPUT" | grep -v '^[[:space:]]*$' | tail -1)" yes
fi
exit "$RC"
```

Testé en local le 2026-12-28, sur une copie de même logique (`docker compose exec` remplacé par
`php` sur la base de recette, Mailpit en capture) :
- un échec forcé donne `exit=1`, le fichier `.FAILED` et un e-mail « [SurgicalHub] Échec du cron
  postes libres » au destinataire de test ;
- le passage réussi suivant donne `exit=0` et efface `.FAILED`.

**Exécuté le 2026-12-28 — écart avec ce plan :** le cron du serveur (Ubuntu `cron 3.0pl1`) ignore
`CRON_TZ` (BL-140). La ligne installée est `20 22,23 * * *` (UTC), et le script porte une garde :
il ne s'exécute qu'au passage qui tombe à 00:xx Europe/Brussels (`FORCE_RUN=1` pour une relance
manuelle). Détail, contrôles et état réel : `docs/production.md`, « Tâche planifiée — prolongation
de l'horizon des postes libres (D-194) ».

Activation, sur accord (version initiale du plan ; voir l'écart ci-dessus) :

```bash
# 0. destinataire des alertes (une fois ; adresse fournie par l'utilisateur, jamais dans le dépôt)
install -m 600 /dev/null /home/deploy/.config/surgicalhub-cron-alert.conf
printf 'ALERT_TO=%s\nALERT_FROM=%s\n' '<responsable technique>' '<MAILER_FROM_ADDRESS de la production>' > /home/deploy/.config/surgicalhub-cron-alert.conf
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

Contrôle quotidien par le responsable technique, sans outil nouveau : `test -e
/home/deploy/logs/free-posts-materialize.FAILED && cat /home/deploy/logs/free-posts-materialize.FAILED`
(rien = dernier passage réussi), en plus de l'e-mail.

**Désactivation**, toujours en premier avant un repli vers `a30d375a` (la commande n'y existe pas) :

```bash
crontab -l | grep -v 'free_posts_materialize.sh' | crontab -
```

Les deux lignes `CRON_TZ` restent sans effet : la seconde rétablit UTC. Remettre la ligne du script
après réinstallation de D-194.

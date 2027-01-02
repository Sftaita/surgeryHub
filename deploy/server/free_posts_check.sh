#!/bin/bash
# free_posts_check.sh — D-194 : contrôle, en LECTURE SEULE, le passage nocturne de free_posts_materialize.sh.
# Ne matérialise jamais rien : la simulation (`--dry-run`) doit simplement ne plus rien trouver à faire.
# Résultat : une ligne par nuit dans $LOG, et $STATE qui contient « OK » ou la liste des anomalies.
# Lancé à 22:50 et 23:50 UTC ; seul le passage de 00:xx à Bruxelles s'exécute (le cron ignore CRON_TZ, BL-140).
# Relance manuelle à toute heure, sans effet sur les données : FORCE_RUN=1 WINDOW_HOURS=24 <ce script>
set -uo pipefail

if [ "${FORCE_RUN:-0}" != 1 ] && [ "$(TZ=Europe/Brussels date +%H)" != 00 ]; then exit 0; fi

RUN_LOG=${RUN_LOG:-/home/deploy/logs/free-posts-materialize.log}
FAILED=${FAILED:-/home/deploy/logs/free-posts-materialize.FAILED}
LOG=${LOG:-/home/deploy/logs/free-posts-check.log}
STATE=${STATE:-/home/deploy/logs/free-posts-check.STATE}
CONTAINER=${CONTAINER:-surgicalhub-php}
DOCKER=${DOCKER:-/usr/bin/docker}
WINDOW_HOURS=${WINDOW_HOURS:-1}

problems=()
problem() { problems+=("$1"); }
console() { timeout 60 "$DOCKER" exec "$CONTAINER" php bin/console "$@" --env=prod --no-ansi </dev/null 2>&1; }

# 1. Le cron a tourné, une seule fois, avec le code 0. Dates du journal : UTC, comme le serveur.
since=$(date -d "-$WINDOW_HOURS hours" '+%Y-%m-%d %H:%M:%S')
runs=$(awk -v since="$since" -F'[][]' '/\[free-posts-materialize\]/ && $2 >= since' "$RUN_LOG" 2>/dev/null)
count=$(grep -c 'exit=' <<<"$runs")
code=$(grep -o 'exit=[0-9]*' <<<"$runs" | tail -1)
[ "$count" -ge 1 ] || problem "aucun passage terminé depuis $since UTC"
[ "$count" -le 1 ] || [ "$WINDOW_HOURS" -gt 1 ] || problem "$count passages au lieu d'un seul"
[ "$count" -eq 0 ] || [ "$code" = "exit=0" ] || problem "code de retour : $code"
grep -qE 'ERREUR|SKIP' <<<"$runs" && problem "erreur au journal : $(grep -E 'ERREUR|SKIP' <<<"$runs" | tail -1)"
[ ! -e "$FAILED" ] || problem "échec signalé : $(tail -1 "$FAILED")"

# 2. Toutes les dates attendues existent : la simulation ne trouve plus rien à créer, retirer ou rendre.
preview=$(console app:free-posts:materialize --dry-run); rc=$?
if [ $rc -ne 0 ]; then
  problem "simulation impossible (code $rc)"
elif ! grep -q "\[dry-run\] 0 occurrence(s)" <<<"$preview" || grep -q "Retirées" <<<"$preview"; then
  problem "dates manquantes ou en trop : $(tr -s ' \n' ' ' <<<"$preview" | cut -c1-300)"
fi

# 3. Aucun doublon : une seule occurrence par poste libre et par date.
sql="SELECT CONCAT('doublons=', COUNT(*)) r FROM (SELECT 1 FROM released_operating_room_slot WHERE free_post_id IS NOT NULL GROUP BY free_post_id, occurrence_date HAVING COUNT(*) > 1) d"
duplicates=$(console dbal:run-sql "$sql" | grep -o 'doublons=[0-9]*')
case "$duplicates" in
  doublons=0) ;;
  '') problem "contrôle des doublons impossible" ;;
  *)  problem "$duplicates" ;;
esac

counts=$(console dbal:run-sql "SELECT CONCAT('postes_actifs=', (SELECT COUNT(*) FROM free_schedule_post WHERE status = 'ACTIVE'), ';dates_a_venir=', (SELECT COUNT(*) FROM released_operating_room_slot WHERE free_post_id IS NOT NULL AND occurrence_date >= CURDATE() AND status <> 'WITHDRAWN')) r" | grep -o 'postes_actifs=[0-9]*;dates_a_venir=[0-9]*')

now=$(date '+%Y-%m-%d %H:%M:%S')
if [ ${#problems[@]} -eq 0 ]; then
  echo "[$now] OK — $code ; rien à rattraper ; $duplicates ; ${counts:-comptes indisponibles}" | tee "$STATE" >> "$LOG"
  exit 0
fi
{ echo "[$now] ANOMALIE — ${counts:-comptes indisponibles}"; printf '  - %s\n' "${problems[@]}"; } | tee "$STATE" >> "$LOG"
logger -t surgicalhub-cron "free-posts-check: ${problems[*]}" 2>/dev/null || true
exit 1

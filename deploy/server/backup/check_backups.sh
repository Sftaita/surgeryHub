#!/usr/bin/env bash
# SurgicalHub — contrôle quotidien de la chaîne de sauvegarde (D-164, 2026-12-23). LECTURE SEULE.
#   check_backups.sh   vérifie que chaque série est à jour et que les tests de restauration sont
#                      récents ; affiche un rapport ; alerte (lib.sh : alert) et code de sortie 1
#                      au premier écart. Appelle HEARTBEAT_URL (succès) ou HEARTBEAT_URL/fail.
# Ne lit jamais le contenu d'une sauvegarde ni d'un secret : noms, dates et tailles seulement.
set -euo pipefail
LOG_TAG=check
# shellcheck source=lib.sh
. "$(dirname "$(readlink -f "$0")")/lib.sh"

MAX_AGE_HOURS="${MAX_AGE_HOURS:-26}"                       # sauvegardes quotidiennes
RESTORE_TEST_ALERT_DAYS="${RESTORE_TEST_ALERT_DAYS:-8}"    # test local hebdomadaire
REMOTE_RESTORE_ALERT_DAYS="${REMOTE_RESTORE_ALERT_DAYS:-35}"  # test depuis le Drive, mensuel
PROBLEMS=()
ok() { echo "  OK   $*"; }
ko() { echo "  ÉCART $*"; PROBLEMS+=("$*"); }

# fresh <libellé> <dir> <regex> : la plus récente sauvegarde de la série a moins de MAX_AGE_HOURS
# et n'est pas vide.
fresh() {
  local label="$1" dir="$2" re="$3" n e age
  n=$(ls -1 "$dir" 2>/dev/null | grep -E "$re" | LC_ALL=C sort | tail -1 || true)
  [ -n "$n" ] || { ko "$label : aucune sauvegarde dans $dir"; return 0; }
  e=$(stamp_epoch "$n"); [ -n "$e" ] || e=$(stat -c %Y "$dir/$n")
  age=$(( (NOW - e) / 3600 ))
  if [ ! -s "$dir/$n" ]; then ko "$label : $n est vide"
  elif [ ! -f "$dir/$n.sha256" ]; then ko "$label : $n sans empreinte .sha256"
  elif [ "$age" -ge "$MAX_AGE_HOURS" ]; then ko "$label : dernière sauvegarde il y a $age h ($n)"
  else ok "$label : $n (il y a $age h, $(human "$(stat -c %s "$dir/$n")"))"; fi
}

echo "Contrôle des sauvegardes SurgicalHub — $(date -u '+%Y-%m-%d %H:%M') UTC"
fresh "MySQL" "$MYSQL_DIR" '^all_[0-9]{8}_[0-9]{6}\.sql\.gz\.gpg$'
for pair in $UPLOAD_VOLUMES; do
  if "$DOCKER" volume inspect "${pair%%:*}" > /dev/null 2>&1; then
    fresh "Uploads ${pair##*:}" "$UPLOADS_DIR" "^${pair##*:}_[0-9]{8}_[0-9]{6}\\.tar\\.gz\\.gpg\$"
  fi
done
fresh "Volume $VAR_VOLUME" "$VAR_DIR" "^${VAR_VOLUME}_[0-9]{8}_[0-9]{6}\\.tar\\.gz\\.gpg\$"
for pair in $SECRET_FILES; do fresh "Secrets ${pair##*:}" "$SECRETS_DIR" "^${pair##*:}_[0-9]{8}_[0-9]{6}\\.gpg\$"; done

# Dernier statut de chaque script (écrit par lib.sh : record_status).
for t in mysql volumes offsite rotate restore-test; do
  f="$STATUS_DIR/$t.status"
  if [ ! -f "$f" ]; then ko "statut $t : jamais exécuté"; continue; fi
  read -r st when code < "$f" || true
  if [ "$st" = ok ]; then ok "statut $t : ok ($when)"; else ko "statut $t : ÉCHEC le $when (code $code)"; fi
done

# Tests de restauration (marqueurs écrits par restore_test.sh en cas de succès seulement).
marker_age() { [ -f "$1" ] && echo $(( (NOW - $(stat -c %Y "$1")) / 86400 )) || echo ""; }
a=$(marker_age "$BACKUP_ROOT/.restore-test-ok")
if [ -z "$a" ]; then ko "test de restauration local : jamais réussi"
elif [ "$a" -gt "$RESTORE_TEST_ALERT_DAYS" ]; then ko "test de restauration local : dernier succès il y a $a j"
else ok "test de restauration local : réussi il y a $a j"; fi
a=$(marker_age "$BACKUP_ROOT/.restore-test-remote-ok")
if [ -z "$a" ]; then ko "test de restauration depuis le Drive : jamais réussi"
elif [ "$a" -gt "$REMOTE_RESTORE_ALERT_DAYS" ]; then ko "test de restauration depuis le Drive : dernier succès il y a $a j"
else ok "test de restauration depuis le Drive : réussi il y a $a j"; fi

# Passphrase : présente et en 600 (son contenu n'est jamais lu ici).
if [ -f "$PASSFILE" ] && [ "$(stat -c %a "$PASSFILE")" = 600 ]; then ok "passphrase présente (600)"; else ko "passphrase absente ou permissions incorrectes"; fi

if [ "${#PROBLEMS[@]}" -eq 0 ]; then
  echo "Résultat : tout est à jour."
  [ -z "$HEARTBEAT_URL" ] || curl -fsS -m 20 -o /dev/null "$HEARTBEAT_URL" || log "battement de cœur non transmis"
  exit 0
fi
echo "Résultat : ${#PROBLEMS[@]} écart(s)."
alert "${#PROBLEMS[@]} écart(s) : $(printf '%s ; ' "${PROBLEMS[@]}")"
[ -z "$HEARTBEAT_URL" ] || curl -fsS -m 20 -o /dev/null "$HEARTBEAT_URL/fail" || log "battement de cœur (échec) non transmis"
# Statut écrit ici sans repasser par record_status : l'alerte détaillée ci-dessus suffit.
trap - EXIT; mkdir -p "$STATUS_DIR"; echo "fail $(date -u +%FT%TZ) 1" > "$STATUS_DIR/check.status"
exit 1

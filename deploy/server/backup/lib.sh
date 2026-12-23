#!/usr/bin/env bash
# SurgicalHub — bibliothèque commune des sauvegardes serveur (D-164). Sourcée par les scripts
# de deploy/server/backup/, jamais exécutée seule.
#
# Configuration : valeurs par défaut ci-dessous, surchargées par $BACKUP_CONF
# (défaut ~/.config/surgicalhub-backup.conf, modèle : backup.conf.example), puis par
# l'environnement (tests).

BACKUP_CONF="${BACKUP_CONF:-$HOME/.config/surgicalhub-backup.conf}"
# shellcheck disable=SC1090
[ -f "$BACKUP_CONF" ] && . "$BACKUP_CONF"

BACKUP_ROOT="${BACKUP_ROOT:-/home/deploy/backups}"
APP_ROOT="${APP_ROOT:-/opt/stack/apps/surgicalhub}"
# Sauvegardes chiffrées dans leur propre arborescence (2026-12-23) : jamais mêlées aux dumps en
# clair de l'ancien système (mysql/, uploads/), que ses propres scripts continuent de gérer
# pendant la marche en parallèle (sync_gdrive, rotate_backups, archive_mysql_weekly).
ENC_ROOT="${ENC_ROOT:-$BACKUP_ROOT/surgicalhub-chiffre}"
MYSQL_DIR="${MYSQL_DIR:-$ENC_ROOT/mysql}"
UPLOADS_DIR="${UPLOADS_DIR:-$ENC_ROOT/uploads}"
VAR_DIR="${VAR_DIR:-$ENC_ROOT/surgicalhub-var}"
SECRETS_DIR="${SECRETS_DIR:-$ENC_ROOT/secrets}"
STATUS_DIR="${STATUS_DIR:-$ENC_ROOT/status}"
CODE_DIR="${CODE_DIR:-$BACKUP_ROOT/code}"
DEPLOY_BACKUPS="${DEPLOY_BACKUPS:-$APP_ROOT/deploy-backups}"
BACKUP_LOG="${BACKUP_LOG:-$BACKUP_ROOT/backup.log}"
PASSFILE="${PASSFILE:-$HOME/.surgicalhub-backup-passphrase}"
MYSQL_ENV_FILE="${MYSQL_ENV_FILE:-/opt/stack/mysql/.env}"
MYSQL_CONTAINER="${MYSQL_CONTAINER:-mysql}"
# SurgicalHub seulement : les uploads des autres applications relèvent de leur propre politique
# de sauvegarde (2026-12-23), que D-164 ne modifie pas.
UPLOAD_VOLUMES="${UPLOAD_VOLUMES:-surgicalhub_uploads:surgicalhub}"
# Fichiers de configuration secrets sauvegardés CHIFFRÉS (<chemin>:<étiquette>, séparés par des
# espaces). Jamais copiés en clair hors du serveur ; jamais affichés.
SECRET_FILES="${SECRET_FILES:-$APP_ROOT/.env:surgicalhub_env}"
VAR_VOLUME="${VAR_VOLUME:-surgicalhub_var}"
REMOTE_BASE="${REMOTE_BASE:-gdrive:INFORMATIQUE/Base de donnée/surgicalhub-chiffre}"
DOCKER="${DOCKER:-docker}"
RCLONE="${RCLONE:-rclone}"
HELPER_IMAGE="${HELPER_IMAGE:-alpine:latest}"

# Rétention locale (validée le 2026-10-23).
KEEP_DAILY_DAYS="${KEEP_DAILY_DAYS:-14}"     # dumps quotidiens : tous pendant N jours,
KEEP_WEEKLY="${KEEP_WEEKLY:-8}"              # puis le plus récent de chacune des N dernières semaines,
KEEP_MONTHLY="${KEEP_MONTHLY:-12}"           # puis le plus récent de chacun des N derniers mois
KEEP_PRE_DEPLOY="${KEEP_PRE_DEPLOY:-10}"     # dumps d'avant déploiement
KEEP_VOLUME_DAYS="${KEEP_VOLUME_DAYS:-30}"   # archives uploads / var
KEEP_VOLUME_MIN="${KEEP_VOLUME_MIN:-3}"      # … jamais moins des N plus récentes par volume
KEEP_SECRETS_DAYS="${KEEP_SECRETS_DAYS:-30}"  # copies chiffrées de .env (jamais moins de KEEP_VOLUME_MIN)
KEEP_CODE="${KEEP_CODE:-10}"                 # archives de code d'avant déploiement
# backups/code (archives de code et copies de .env d'avant déploiement) : conservées pour l'instant
# (décision du 2026-12-23) — signalées par la rotation, jamais supprimées tant que ROTATE_CODE=0.
ROTATE_CODE="${ROTATE_CODE:-0}"
KEEP_ENV_COPIES="${KEEP_ENV_COPIES:-10}"     # copies de .env
KEEP_DEPLOY_BACKUPS="${KEEP_DEPLOY_BACKUPS:-10}"   # deploy-backups/<horodatage>/
# Images, releases/, incoming/ et cache de build : HORS de ce périmètre (2026-12-23). Ils relèvent
# de la maintenance du stockage (BL-133, deploy/server/maintenance/), qui ne fait jamais de
# nettoyage global de Docker.

# Rétention hors serveur, indépendante (Google Drive), validée le 2026-10-23.
REMOTE_KEEP_DAILY_DAYS="${REMOTE_KEEP_DAILY_DAYS:-30}"
REMOTE_KEEP_WEEKLY="${REMOTE_KEEP_WEEKLY:-12}"
REMOTE_KEEP_MONTHLY="${REMOTE_KEEP_MONTHLY:-24}"
REMOTE_KEEP_VOLUME_DAYS="${REMOTE_KEEP_VOLUME_DAYS:-90}"
# Archive distante IMMUABLE (remplace archive_mysql_weekly.sh) : le premier dump chiffré de chaque
# mois et chaque dump d'avant déploiement, copiés avec --immutable, jamais supprimés par ces scripts.
REMOTE_ARCHIVE="${REMOTE_ARCHIVE:-archive}"

# Alertes (2026-12-23). Tout échec d'un script est écrit dans $STATUS_DIR/<script>.status et dans
# le journal système (logger -t surgicalhub-backup). ALERT_CMD, s'il est défini, est exécuté avec
# le message (sans aucun secret) sur son entrée standard, par exemple :
#   ALERT_CMD='curl -fsS -m 20 --data-binary @- https://ntfy.example/surgicalhub-backup'
# HEARTBEAT_URL (facultatif, service de type « dead man's switch ») est appelé par
# check_backups.sh : <url> si tout est à jour, <url>/fail sinon — une absence d'appel alerte aussi.
ALERT_CMD="${ALERT_CMD:-}"
HEARTBEAT_URL="${HEARTBEAT_URL:-}"

NOW="${RETENTION_NOW:-$(date +%s)}"   # surchargeable pour les tests

log() { echo "[$(date '+%Y-%m-%d %H:%M:%S')] [${LOG_TAG:-backup}] $*" | tee -a "$BACKUP_LOG"; }
die() { log "ERREUR : $*"; exit 1; }

# alert <message> : journal système + ALERT_CMD. Le message ne contient jamais de secret.
alert() {
  local msg="SurgicalHub — sauvegardes ($(hostname -s 2>/dev/null || hostname)) : $*"
  logger -t surgicalhub-backup -p user.err -- "$msg" 2>/dev/null || true
  if [ -n "$ALERT_CMD" ]; then
    printf '%s\n' "$msg" | timeout 30 sh -c "$ALERT_CMD" > /dev/null 2>&1 || log "alerte non transmise (ALERT_CMD en échec)"
  fi
}

# record_status <code de sortie> : $STATUS_DIR/<LOG_TAG>.status = « ok|fail <date UTC> <code> »,
# et alerte en cas d'échec. Appelée à la sortie de chaque script (piège EXIT ci-dessous).
record_status() {
  local rc="$1" st=ok
  [ "$rc" = 0 ] || st=fail
  mkdir -p "$STATUS_DIR" 2>/dev/null && chmod 700 "$STATUS_DIR" 2>/dev/null || true
  echo "$st $(date -u +%FT%TZ) $rc" > "$STATUS_DIR/$LOG_TAG.status" 2>/dev/null || true
  [ "$st" = ok ] || alert "$LOG_TAG en échec (code $rc) — voir $BACKUP_LOG"
}
# Seuls les scripts qui se nomment (LOG_TAG défini AVANT de sourcer lib.sh) enregistrent un statut.
if [ -n "${LOG_TAG:-}" ]; then trap 'record_status $?' EXIT; fi

need_passfile() {
  [ -f "$PASSFILE" ] || die "$PASSFILE absent (passphrase de chiffrement, à conserver AUSSI hors du serveur)."
  [ "$(stat -c %a "$PASSFILE")" = 600 ] || die "$PASSFILE doit être en 600."
}

# encrypt_to <fichier.gpg> : chiffre l'entrée standard (AES-256, passphrase), vérifie que le
# résultat se déchiffre, puis écrit <fichier.gpg> et <fichier.gpg>.sha256 (600). Rien n'est
# laissé à moitié : le .part est supprimé en cas d'échec.
encrypt_to() {
  local out="$1"
  ( umask 077
    gpg --batch --yes --quiet --pinentry-mode loopback --passphrase-file "$PASSFILE" \
      --symmetric --cipher-algo AES256 -o "$out.part" ) || { rm -f "$out.part"; return 1; }
  decrypt "$out.part" > /dev/null || { rm -f "$out.part"; return 1; }
  mv "$out.part" "$out"
  (cd "$(dirname "$out")" && sha256sum "$(basename "$out")" > "$(basename "$out").sha256" && chmod 600 "$(basename "$out").sha256")
}

decrypt() { gpg --batch --quiet --pinentry-mode loopback --passphrase-file "$PASSFILE" -d "$1"; }

# Horodatage contenu dans un nom de fichier (YYYYMMDD_HHMMSS, YYYYMMDDTHHMMSSZ ou YYYYMMDD seul)
# → epoch ; vide si le nom n'en contient pas.
stamp_epoch() {
  local n="$1" d t
  if [[ "$n" =~ ([0-9]{8})[_T]([0-9]{6}) ]]; then d="${BASH_REMATCH[1]}"; t="${BASH_REMATCH[2]}"
  elif [[ "$n" =~ ([0-9]{8}) ]]; then d="${BASH_REMATCH[1]}"; t=000000
  else return 0; fi
  date -u -d "${d:0:4}-${d:4:2}-${d:6:2} ${t:0:2}:${t:2:2}:${t:4:2}" +%s 2>/dev/null || true
}

# gfs_keep <jours> <semaines> <mois> : lit « epoch nom » (une ligne par sauvegarde) et écrit
# les noms à CONSERVER : toutes celles de moins de <jours> jours, la plus récente de chacune
# des <semaines> dernières semaines ISO et de chacun des <mois> derniers mois. La plus récente
# est toujours conservée.
gfs_keep() {
  local days="$1" weeks="$2" months="$3" e n w m first=1
  declare -A seen_w=() seen_m=()
  local nw=0 nm=0
  sort -rn | while read -r e n; do
    [ -n "$n" ] || continue
    w=$(date -u -d "@$e" +%G-W%V); m=$(date -u -d "@$e" +%Y-%m)
    keep=0
    [ "$first" = 1 ] && keep=1; first=0
    [ $(( (NOW - e) / 86400 )) -lt "$days" ] && keep=1
    if [ -z "${seen_w[$w]:-}" ]; then seen_w[$w]=1; nw=$((nw + 1)); [ "$nw" -le "$weeks" ] && keep=1; fi
    if [ -z "${seen_m[$m]:-}" ]; then seen_m[$m]=1; nm=$((nm + 1)); [ "$nm" -le "$months" ] && keep=1; fi
    [ "$keep" = 1 ] && echo "$n"
  done
  return 0   # idem : jamais d'échec dû au dernier élément examiné
}

# newest_keep <n> : lit « epoch nom », écrit les <n> noms les plus récents.
newest_keep() { sort -rn | head -n "$1" | cut -d' ' -f2-; }

# age_keep <jours> <minimum> : lit « epoch nom », écrit les noms de moins de <jours> jours, et
# au moins les <minimum> plus récents.
age_keep() {
  local days="$1" min="$2" i=0 e n
  sort -rn | while read -r e n; do
    i=$((i + 1))
    if [ "$i" -le "$min" ] || [ $(( (NOW - e) / 86400 )) -lt "$days" ]; then echo "$n"; fi
  done
  return 0   # le statut du dernier test de la boucle ne doit jamais faire échouer l'appelant (set -e)
}

human() { numfmt --to=iec --suffix=o "${1:-0}" 2>/dev/null || echo "${1:-0} o"; }

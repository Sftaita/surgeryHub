#!/usr/bin/env bash
# SurgicalHub — rotation des sauvegardes CHIFFRÉES LOCALES (D-164). Remplacera, pour SurgicalHub,
# /home/deploy/scripts/rotate_backups.sh, qui reste en place (il gère aussi les archives d'uploads
# d'une autre application).
#
# Images Docker, releases/, incoming/ et cache de build : HORS périmètre depuis le 2026-12-23 (plus
# aucun « docker builder prune » global ici) : maintenance du stockage BL-133.
#
#   rotate_backups.sh            DRY-RUN (défaut) : ce qui serait supprimé, et l'espace récupéré
#   rotate_backups.sh --list     DRY-RUN avec la liste détaillée des éléments supprimés
#   rotate_backups.sh --apply    suppression réelle — refusée sans test de restauration réussi
#                                récent (restore_test.sh, marqueur $BACKUP_ROOT/.restore-test-ok)
#
# Ne supprime QUE des fichiers dont le nom correspond exactement à un format connu, dans les
# répertoires configurés (jamais de lien symbolique, jamais de récursion). Tout le reste est
# signalé « non géré » et conservé. Seuls les *.gpg sont gérés : les dumps EN CLAIR de l'ancien
# système ne sont jamais concernés. La sauvegarde la plus récente de chaque série est toujours
# conservée. Aucune règle ne s'applique à la copie hors serveur (backup_offsite.sh).
set -euo pipefail
LOG_TAG=rotate
# shellcheck source=lib.sh
. "$(dirname "$(readlink -f "$0")")/lib.sh"

MODE=dry-run; LIST=0
case "${1:-}" in
  --apply) MODE=apply ;;
  --list) LIST=1 ;;
  "") ;;
  *) echo "usage : $0 [--list|--apply]" >&2; exit 2 ;;
esac
RESTORE_TEST_MAX_AGE_DAYS="${RESTORE_TEST_MAX_AGE_DAYS:-35}"

if [ "$MODE" = apply ]; then
  marker="$BACKUP_ROOT/.restore-test-ok"
  [ -f "$marker" ] || die "aucun test de restauration réussi ($marker) : suppression refusée."
  age=$(( (NOW - $(stat -c %Y "$marker")) / 86400 ))
  [ "$age" -le "$RESTORE_TEST_MAX_AGE_DAYS" ] || die "dernier test de restauration il y a $age jours (> $RESTORE_TEST_MAX_AGE_DAYS) : suppression refusée."
fi

TOTAL_BYTES=0
SUMMARY=()

# files_matching <dir> <regex> : « epoch nom » des fichiers réguliers dont le nom correspond.
files_matching() {
  local dir="$1" re="$2" f n e
  [ -d "$dir" ] || return 0
  find "$dir" -maxdepth 1 -type f -printf '%f\n' | LC_ALL=C sort | while IFS= read -r n; do
    [[ "$n" =~ $re ]] || continue
    e=$(stamp_epoch "$n"); [ -n "$e" ] || e=$(stat -c %Y "$dir/$n")
    echo "$e $n"
  done
}

# apply_series <libellé> <dir> <liste candidats « epoch nom »> <liste à conserver>
apply_series() {
  local label="$1" dir="$2" candidates="$3" keep="$4" n del=0 bytes=0 total=0 sz
  while read -r _ n; do
    [ -n "$n" ] || continue
    total=$((total + 1))
    grep -qxF -- "$n" <<< "$keep" && continue
    sz=$(stat -c %s "$dir/$n"); [ -f "$dir/$n.sha256" ] && sz=$((sz + $(stat -c %s "$dir/$n.sha256")))
    del=$((del + 1)); bytes=$((bytes + sz))
    [ "$LIST" = 1 ] && echo "    - $dir/$n ($(human "$sz"))"
    if [ "$MODE" = apply ]; then rm -f -- "$dir/$n" "$dir/$n.sha256"; log "supprimé $dir/$n"; fi
  done <<< "$candidates"
  TOTAL_BYTES=$((TOTAL_BYTES + bytes))
  SUMMARY+=("$(printf '%-42s %5d au total, %5d conservés, %5d à supprimer (%s)' "$label" "$total" $((total - del)) "$del" "$(human "$bytes")")")
}

# ── Dumps MySQL quotidiens : grand-père / père / fils ────────────────────────
c=$(files_matching "$MYSQL_DIR" '^all_[0-9]{8}_[0-9]{6}\.sql\.gz\.gpg$')
apply_series "MySQL quotidiens (${KEEP_DAILY_DAYS} j / ${KEEP_WEEKLY} sem. / ${KEEP_MONTHLY} mois)" "$MYSQL_DIR" "$c" \
  "$(gfs_keep "$KEEP_DAILY_DAYS" "$KEEP_WEEKLY" "$KEEP_MONTHLY" <<< "$c")"

# ── Dumps d'avant déploiement ────────────────────────────────────────────────
c=$(files_matching "$MYSQL_DIR" '^surgicalhub_pre_deploy_.+\.sql\.gz\.gpg$')
apply_series "MySQL d'avant déploiement (${KEEP_PRE_DEPLOY} derniers)" "$MYSQL_DIR" "$c" "$(newest_keep "$KEEP_PRE_DEPLOY" <<< "$c")"

# ── Archives des volumes (par volume) ───────────────────────────────────────
for pair in $UPLOAD_VOLUMES; do
  l="${pair##*:}"
  c=$(files_matching "$UPLOADS_DIR" "^${l}_[0-9]{8}_[0-9]{6}\\.tar\\.gz\\.gpg\$")
  apply_series "Uploads $l (${KEEP_VOLUME_DAYS} j, min. ${KEEP_VOLUME_MIN})" "$UPLOADS_DIR" "$c" "$(age_keep "$KEEP_VOLUME_DAYS" "$KEEP_VOLUME_MIN" <<< "$c")"
done
c=$(files_matching "$VAR_DIR" "^${VAR_VOLUME}_[0-9]{8}_[0-9]{6}\\.tar\\.gz\\.gpg\$")
apply_series "Volume $VAR_VOLUME (${KEEP_VOLUME_DAYS} j, min. ${KEEP_VOLUME_MIN})" "$VAR_DIR" "$c" "$(age_keep "$KEEP_VOLUME_DAYS" "$KEEP_VOLUME_MIN" <<< "$c")"

# ── Copies chiffrées des fichiers secrets (.env) ─────────────────────────────
for pair in $SECRET_FILES; do
  l="${pair##*:}"
  c=$(files_matching "$SECRETS_DIR" "^${l}_[0-9]{8}_[0-9]{6}\\.gpg\$")
  apply_series "Secrets $l (${KEEP_SECRETS_DAYS} j, min. ${KEEP_VOLUME_MIN})" "$SECRETS_DIR" "$c" "$(age_keep "$KEEP_SECRETS_DAYS" "$KEEP_VOLUME_MIN" <<< "$c")"
done

# ── Sauvegardes de code et de configuration : backups/code et deploy-backups/ ─
# Conservées tant que ROTATE_CODE=0 (décision du 2026-12-23) : les séries sont calculées et
# affichées, mais rien n'y est supprimé, même avec --apply.
REAL_MODE="$MODE"; KEPT_TOTAL="$TOTAL_BYTES"; [ "$ROTATE_CODE" = 1 ] || MODE=report
c=$(files_matching "$CODE_DIR" '^(src_pre_deploy|pre)_[0-9]{8}_[0-9]{6}\.tar\.gz$')
apply_series "Archives de code (${KEEP_CODE} dernières)" "$CODE_DIR" "$c" "$(newest_keep "$KEEP_CODE" <<< "$c")"
c=$(files_matching "$CODE_DIR" '^[a-z_]*env_pre_[A-Za-z0-9_.-]+$')
apply_series "Copies de .env (${KEEP_ENV_COPIES} dernières)" "$CODE_DIR" "$c" "$(newest_keep "$KEEP_ENV_COPIES" <<< "$c")"
if [ "$REAL_MODE" = apply ] && [ -d "$CODE_DIR" ]; then
  find "$CODE_DIR" -maxdepth 1 -type f -perm /077 -exec chmod 600 {} +   # secrets : jamais lisibles par d'autres
fi

# ── deploy-backups/<horodatage>/ (D-163) ─────────────────────────────────────
if [ -d "$DEPLOY_BACKUPS" ]; then
  legacy_dir=""
  if "$DOCKER" image inspect surgicalhub-php:rollback-legacy > /dev/null 2>&1; then
    for d in "$DEPLOY_BACKUPS"/*/; do   # nécessaire à « deploy.sh rollback legacy » tant que l'image existe
      [ "$(cat "$d/previous_release" 2>/dev/null)" = legacy ] && legacy_dir=$(basename "$d")
    done
  fi
  c=$(find "$DEPLOY_BACKUPS" -mindepth 1 -maxdepth 1 -type d -printf '%f\n' | grep -E '^[0-9]{8}_[0-9]{6}$' | while read -r n; do echo "$(stamp_epoch "$n") $n"; done || true)
  keep=$(newest_keep "$KEEP_DEPLOY_BACKUPS" <<< "$c"; [ -n "$legacy_dir" ] && echo "$legacy_dir")
  del=0; bytes=0; total=0
  while read -r _ n; do
    [ -n "$n" ] || continue; total=$((total + 1))
    grep -qxF -- "$n" <<< "$keep" && continue
    sz=$(du -sb "$DEPLOY_BACKUPS/$n" | cut -f1); del=$((del + 1)); bytes=$((bytes + sz))
    [ "$LIST" = 1 ] && echo "    - $DEPLOY_BACKUPS/$n/ ($(human "$sz"))"
    if [ "$MODE" = apply ]; then rm -rf -- "${DEPLOY_BACKUPS:?}/$n"; log "supprimé $DEPLOY_BACKUPS/$n/"; fi
  done <<< "$c"
  TOTAL_BYTES=$((TOTAL_BYTES + bytes))
  SUMMARY+=("$(printf '%-42s %5d au total, %5d conservés, %5d à supprimer (%s)' "deploy-backups (${KEEP_DEPLOY_BACKUPS} derniers + legacy)" "$total" $((total - del)) "$del" "$(human "$bytes")")")
fi
[ "$ROTATE_CODE" = 1 ] || SUMMARY+=("  (backups/code et deploy-backups : conservés, ROTATE_CODE=0 — rien n'y est supprimé)")
[ "$ROTATE_CODE" = 1 ] || TOTAL_BYTES="$KEPT_TOTAL"   # rien n'y est récupéré
MODE="$REAL_MODE"

# ── Images, releases/, incoming/, cache de build : hors périmètre (BL-133) ─────
SUMMARY+=("Images, releases/, incoming/, cache de build : hors périmètre (maintenance BL-133)")

# ── Fichiers non gérés (jamais supprimés, signalés pour décision) ────────────
unmanaged=$( { [ -d "$MYSQL_DIR" ] && find "$MYSQL_DIR" -maxdepth 1 -type f ! -name '*.sha256' -printf '%f\n' | grep -vE '^(all_[0-9]{8}_[0-9]{6}|surgicalhub_pre_deploy_.+)\.sql\.gz\.gpg$' || true; \
               [ -d "$CODE_DIR" ] && find "$CODE_DIR" -maxdepth 1 -type f -printf '%f\n' | grep -vE '^((src_pre_deploy|pre)_[0-9]{8}_[0-9]{6}\.tar\.gz|[a-z_]*env_pre_[A-Za-z0-9_.-]+)$' || true; } | wc -l)

echo "Rotation des sauvegardes — mode : $MODE ($(date '+%Y-%m-%d %H:%M'))"
printf '  %s\n' "${SUMMARY[@]}"
echo "  Espace récupéré (fichiers) : $(human "$TOTAL_BYTES")"
echo "  Fichiers non gérés (conservés) : $unmanaged"
[ "$MODE" = apply ] && log "rotation terminée ($(human "$TOTAL_BYTES") de fichiers)"
exit 0

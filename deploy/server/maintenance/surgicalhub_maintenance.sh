#!/usr/bin/env bash
# SurgicalHub — maintenance du stockage du VPS (BL-133). Ne concerne QUE SurgicalHub.
#
#   surgicalhub_maintenance.sh report     LECTURE SEULE (défaut) : disque, releases conservées et
#                                         candidates, cache du builder dédié, journaux ; rapport
#                                         écrit dans $MAINT_DIR/reports/
#   surgicalhub_maintenance.sh disk       LECTURE SEULE : alerte si le disque dépasse DISK_ALERT_PCT
#   surgicalhub_maintenance.sh apply      suppression réelle des candidates (images, releases/,
#                                         incoming/) et élagage du cache du SEUL builder dédié —
#                                         refusée sans test de restauration réussi récent (D-164)
#   surgicalhub_maintenance.sh setup-builder   crée le builder buildx dédié (une fois, sur accord)
#
# Release conservée = active + précédente + les KEEP_OFFICIAL dernières versions OFFICIELLES du
# registre (var/release/releases.json) + PROTECTED_RELEASES + toute release dont une image est
# utilisée par un conteneur (même arrêté) ou porte aussi le tag :local. rollback-legacy et
# deploy-backups/ ne sont jamais touchés.
#
# Garde-fous : aucune commande « prune » globale (système, images, volumes, conteneurs, builder par
# défaut) ; seuls les dépôts surgicalhub-php / surgicalhub-nginx, les chemins
# $APP_ROOT/{releases,incoming} et le builder $SURGICALHUB_BUILDER sont concernés. Chaque
# suppression est revérifiée juste avant, puis tracée dans $MAINT_DIR/journal.tsv.
set -euo pipefail

MAINT_CONF="${MAINT_CONF:-$HOME/.config/surgicalhub-maintenance.conf}"
# shellcheck disable=SC1090
[ -f "$MAINT_CONF" ] && . "$MAINT_CONF"
APP_ROOT="${APP_ROOT:-/opt/stack/apps/surgicalhub}"
MAINT_DIR="${MAINT_DIR:-/home/deploy/backups/surgicalhub-maintenance}"
DOCKER="${DOCKER:-docker}"
PHP_CONTAINER="${PHP_CONTAINER:-surgicalhub-php}"
KEEP_OFFICIAL="${KEEP_OFFICIAL:-4}"
# Versions de repli et correctives conservées par décision (2026-12-23), SHA complets.
PROTECTED_RELEASES="${PROTECTED_RELEASES:-ae04c57a444bc128df49f224ad50417123ac5458 38b4469a95070427bb7ad284a8594dd01a6c5dbc be3e4f194d4537ab0b30869dfe86007d4ae4fc74}"
SURGICALHUB_BUILDER="${SURGICALHUB_BUILDER:-surgicalhub}"
BUILDER_CACHE_UNTIL="${BUILDER_CACHE_UNTIL:-720h}"     # 30 jours
DISK_ALERT_PCT="${DISK_ALERT_PCT:-80}"
RESTORE_MARKER="${RESTORE_MARKER:-/home/deploy/backups/.restore-test-ok}"
RESTORE_TEST_MAX_AGE_DAYS="${RESTORE_TEST_MAX_AGE_DAYS:-35}"
TRAEFIK_LOG_DIR="${TRAEFIK_LOG_DIR:-/opt/stack/traefik/logs}"
TRAEFIK_LOG_ALERT_MB="${TRAEFIK_LOG_ALERT_MB:-500}"
ALERT_CMD="${ALERT_CMD:-}"
NOW="${MAINT_NOW:-$(date +%s)}"
REPOS="surgicalhub-php surgicalhub-nginx"

mode="${1:-report}"
case "$mode" in report|disk|apply|setup-builder) ;; *) echo "usage : $0 [report|disk|apply|setup-builder]" >&2; exit 2 ;; esac
mkdir -p "$MAINT_DIR/reports"; chmod 700 "$MAINT_DIR"
JOURNAL="$MAINT_DIR/journal.tsv"
STAMP=$(date -u +%Y%m%dT%H%M%SZ)

alert() {
  local msg="SurgicalHub — maintenance du stockage ($(hostname -s 2>/dev/null || hostname)) : $*"
  logger -t surgicalhub-maintenance -p user.warning -- "$msg" 2>/dev/null || true
  [ -z "$ALERT_CMD" ] || printf '%s\n' "$msg" | timeout 30 sh -c "$ALERT_CMD" > /dev/null 2>&1 || true
  echo "ALERTE : $*"
}
trace() { printf '%s\t%s\t%s\t%s\t%s\n' "$(date -u +%FT%TZ)" "$mode" "$1" "$2" "$3" >> "$JOURNAL"; }   # action objet détail
die() { echo "ERREUR : $*" >&2; trace refus "-" "$*"; alert "$*"; exit 1; }
human() { numfmt --to=iec --suffix=o "${1:-0}" 2>/dev/null || echo "${1:-0} o"; }

# ── Disque ───────────────────────────────────────────────────────────────────
disk_check() {
  local pct; pct=$(df -P / | awk 'NR==2 { sub("%", "", $5); print $5 }')
  echo "Disque / : ${pct} % utilisés (seuil d'alerte ${DISK_ALERT_PCT} %)"
  if [ "$pct" -ge "$DISK_ALERT_PCT" ]; then alert "disque à ${pct} % (seuil ${DISK_ALERT_PCT} %)"; return 1; fi
  return 0
}
if [ "$mode" = disk ]; then disk_check; exit $?; fi

# ── Builder dédié ────────────────────────────────────────────────────────────
if [ "$mode" = setup-builder ]; then
  if "$DOCKER" buildx inspect "$SURGICALHUB_BUILDER" > /dev/null 2>&1; then echo "builder $SURGICALHUB_BUILDER déjà présent"; exit 0; fi
  "$DOCKER" buildx create --name "$SURGICALHUB_BUILDER" --driver docker-container > /dev/null
  trace creation "builder:$SURGICALHUB_BUILDER" "docker-container"
  echo "builder $SURGICALHUB_BUILDER créé (non utilisé tant que SURGICALHUB_BUILDER n'est pas activé pour deploy/remote.sh)"
  exit 0
fi

# ── Ensemble conservé ────────────────────────────────────────────────────────
is_sha() { [[ "$1" =~ ^[0-9a-f]{40}$ ]]; }
current=$( [ -L "$APP_ROOT/current" ] && basename "$(readlink "$APP_ROOT/current")" || echo legacy)
# Précédente : previous_release de la sauvegarde de déploiement la plus récente (dossiers
# <AAAAMMJJ_HHMMSS> seulement ; les autres dossiers, copies manuelles, sont ignorés).
last_bk=$(find "$APP_ROOT/deploy-backups" -mindepth 1 -maxdepth 1 -type d -printf '%f\n' 2>/dev/null | grep -E '^[0-9]{8}_[0-9]{6}$' | LC_ALL=C sort | tail -1 || true)
previous=$( [ -n "$last_bk" ] && cat "$APP_ROOT/deploy-backups/$last_bk/previous_release" 2>/dev/null || true)
official=$("$DOCKER" exec "$PHP_CONTAINER" php -r '
  $d = json_decode((string) @file_get_contents("var/release/releases.json"), true);
  if (!is_array($d) || !isset($d["releases"])) { exit(3); }
  $r = $d["releases"]; usort($r, fn($a, $b) => strcmp($b["markedAt"] ?? "", $a["markedAt"] ?? ""));
  foreach ($r as $e) { echo ($e["commit"] ?? ""), "\n"; }' 2>/dev/null) || official=""
REGISTRY_OK=1; [ -n "$official" ] || REGISTRY_OK=0
official_kept=$(printf '%s\n' "$official" | awk 'NF && !seen[$0]++' | head -n "$KEEP_OFFICIAL")
# Images protégées : utilisées par un conteneur (même arrêté) ou taguées :local (en service).
compute_protected() { { "$DOCKER" ps -aq | xargs -r "$DOCKER" inspect -f '{{.Image}}'
                        for r in $REPOS; do "$DOCKER" image inspect -f '{{.Id}}' "$r:local" 2>/dev/null || true; done; } | sort -u; }
protected_ids=$(compute_protected)
keep=$(printf '%s\n' "$current" "$previous" $official_kept $PROTECTED_RELEASES | awk 'NF' | sort -u)

# ── Inventaire des releases SurgicalHub (images, releases/, incoming/) ───────
tags=$(for r in $REPOS; do "$DOCKER" image ls --format '{{.Tag}}' "$r"; done | grep -E '^([0-9a-f]{40}|rollback-[0-9a-f]{7,40})$' | sort -u || true)
shas=$( { for t in $tags; do is_sha "$t" && echo "$t"; done
          find "$APP_ROOT/releases" -mindepth 1 -maxdepth 1 -type d -printf '%f\n' 2>/dev/null | grep -E '^[0-9a-f]{40}$' || true
          find "$APP_ROOT/incoming" -mindepth 1 -maxdepth 1 -type f -printf '%f\n' 2>/dev/null | sed -nE 's/^surgicalhub-([0-9a-f]{40})\.tar\.gz$/\1/p'; } | sort -u)
kept_short=$(printf '%s\n' $keep | cut -c1-7)

# release_items <sha> : « type<TAB>objet » de chaque élément appartenant à la release
release_items() {
  local s="$1" t
  for r in $REPOS; do "$DOCKER" image inspect "$r:$s" > /dev/null 2>&1 && printf 'image\t%s\n' "$r:$s"; done
  # Tag rollback-<préfixe> : rattaché à la release, sauf si ce préfixe désigne AUSSI une release
  # conservée (collision de préfixe : on conserve).
  for t in $tags; do [[ "$t" == rollback-* ]] && [[ "$s" == "${t#rollback-}"* ]] \
      && ! grep -q "^${t#rollback-}" <<< "$(printf '%s\n' $keep)" && for r in $REPOS; do
    "$DOCKER" image inspect "$r:$t" > /dev/null 2>&1 && printf 'image\t%s\n' "$r:$t"; done; done
  [ -d "$APP_ROOT/releases/$s" ] && printf 'dir\t%s\n' "$APP_ROOT/releases/$s"
  [ -f "$APP_ROOT/incoming/surgicalhub-$s.tar.gz" ] && printf 'file\t%s\n' "$APP_ROOT/incoming/surgicalhub-$s.tar.gz"
  return 0
}
item_size() { case "$1" in image) "$DOCKER" image inspect -f '{{.Size}}' "$2" 2>/dev/null || echo 0 ;; dir) du -sb "$2" | cut -f1 ;; file) stat -c %s "$2" ;; esac; }
in_use() { [ "$1" = image ] || return 1; local id; id=$("$DOCKER" image inspect -f '{{.Id}}' "$2" 2>/dev/null) || return 1; grep -qxF -- "$id" <<< "$protected_ids"; }
reason_kept() {
  local s="$1"
  [ "$s" = "$current" ] && { echo active; return; }
  [ "$s" = "$previous" ] && { echo précédente; return; }
  grep -qxF -- "$s" <<< "$official_kept" && { echo "officielle (${KEEP_OFFICIAL} dernières)"; return; }
  grep -qxF -- "$s" <<< "$(printf '%s\n' $PROTECTED_RELEASES)" && { echo "liste protégée"; return; }
  echo ""
}

REPORT="$MAINT_DIR/reports/report-$STAMP.txt"
{
  echo "Maintenance du stockage SurgicalHub — mode : $mode — $(date -u '+%Y-%m-%d %H:%M') UTC"
  disk_check || true
  echo "Release active : $current ; précédente : ${previous:-?}"
  [ "$REGISTRY_OK" = 1 ] && echo "Registre des versions officielles : lu ($(printf '%s\n' "$official" | awk NF | wc -l) entrées)" \
                         || echo "Registre des versions officielles : ILLISIBLE — aucune suppression possible"
  echo
  echo "Releases conservées :"
  for s in $shas; do r=$(reason_kept "$s"); [ -n "$r" ] && echo "  = ${s:0:12}  $r"; done
  echo "Releases candidates à la suppression :"
} > "$REPORT"

CAND=(); total=0
for s in $shas; do
  [ -n "$(reason_kept "$s")" ] && continue
  items=$(release_items "$s")
  # Cohérence : si une image de la release est en service (conteneur, même arrêté, ou :local),
  # la release entière est conservée (images, releases/, incoming/).
  busy=""; while IFS=$'\t' read -r typ obj; do [ -n "$typ" ] && in_use "$typ" "$obj" && busy="$obj"; done <<< "$items"
  if [ -n "$busy" ]; then echo "  ! ${s:0:12}  $busy utilisé par un conteneur ou :local : release entière conservée" >> "$REPORT"; continue; fi
  while IFS=$'\t' read -r typ obj; do
    [ -n "$typ" ] || continue
    sz=$(item_size "$typ" "$obj"); total=$((total + sz)); CAND+=("$typ"$'\t'"$obj"$'\t'"$s")
    echo "  - ${s:0:12}  $typ $obj ($(human "$sz"))" >> "$REPORT"
  done <<< "$items"
done
# Tags rollback-<court> sans release connue : conservés s'ils correspondent à une release gardée.
for t in $tags; do
  [[ "$t" == rollback-* ]] || continue
  short="${t#rollback-}"; short="${short:0:7}"
  printf '%s\n' $shas | grep -q "^$short" && continue
  grep -qxF -- "$short" <<< "$kept_short" && continue
  for r in $REPOS; do "$DOCKER" image inspect "$r:$t" > /dev/null 2>&1 || continue
    in_use image "$r:$t" && continue
    sz=$(item_size image "$r:$t"); total=$((total + sz)); CAND+=("image"$'\t'"$r:$t"$'\t'"$t")
    echo "  - $t  image $r:$t ($(human "$sz"))" >> "$REPORT"; done
done
[ "${#CAND[@]}" -gt 0 ] || echo "  (aucune)" >> "$REPORT"

builder_present=0
"$DOCKER" buildx inspect "$SURGICALHUB_BUILDER" > /dev/null 2>&1 && builder_present=1
{
  echo "Espace récupérable (taille apparente, couches partagées comptées une fois par image) : $(human "$total")"
  echo
  if [ "$builder_present" = 1 ]; then
    echo "Cache du builder dédié « $SURGICALHUB_BUILDER » : $("$DOCKER" buildx du --builder "$SURGICALHUB_BUILDER" 2>/dev/null | awk '/^Total:/ { print $2 }')"
  else
    echo "Builder dédié « $SURGICALHUB_BUILDER » : absent (le cache du builder par défaut, partagé, n'est jamais élagué ici)"
  fi
  if [ -d "$TRAEFIK_LOG_DIR" ]; then
    echo "Journaux Traefik :"; find "$TRAEFIK_LOG_DIR" -maxdepth 1 -type f -printf '  %f %s\n' | while read -r n b; do
      echo "  $n $(human "$b")"; [ "$b" -lt $((TRAEFIK_LOG_ALERT_MB * 1024 * 1024)) ] || echo "  ! $n dépasse ${TRAEFIK_LOG_ALERT_MB} Mo : rotation à installer (logrotate-traefik)"; done
  fi
  echo "Limites de journaux des conteneurs SurgicalHub :"
  for c in surgicalhub-php surgicalhub-nginx surgicalhub-worker; do
    echo "  $c : $("$DOCKER" inspect -f '{{.HostConfig.LogConfig.Type}} {{json .HostConfig.LogConfig.Config}}' "$c" 2>/dev/null || echo absent)"
  done
} >> "$REPORT"

if [ "$mode" = report ]; then
  cat "$REPORT"; trace rapport "$REPORT" "${#CAND[@]} candidat(s), $(human "$total")"
  # Rapports : les 26 derniers (6 mois de rapports hebdomadaires).
  ls -1t "$MAINT_DIR/reports"/report-*.txt 2>/dev/null | tail -n +27 | while read -r f; do rm -f -- "$f"; done
  exit 0
fi

# ── apply ────────────────────────────────────────────────────────────────────
cat "$REPORT"
[ "$REGISTRY_OK" = 1 ] || die "registre des versions officielles illisible : aucune suppression."
[ "$current" != legacy ] && is_sha "$current" || die "release active indéterminée : aucune suppression."
[ -f "$RESTORE_MARKER" ] || die "aucun test de restauration réussi ($RESTORE_MARKER) : suppression refusée."
age=$(( (NOW - $(stat -c %Y "$RESTORE_MARKER")) / 86400 ))
[ "$age" -le "$RESTORE_TEST_MAX_AGE_DAYS" ] || die "dernier test de restauration il y a $age jours (> $RESTORE_TEST_MAX_AGE_DAYS) : suppression refusée."
pgrep -f 'compose .*build|buildx build|docker build' > /dev/null 2>&1 && die "un build est en cours : rien n'est fait."

freed=0
for c in "${CAND[@]}"; do
  IFS=$'\t' read -r typ obj rel <<< "$c"
  # Revérification immédiate : jamais une release conservée, jamais une image en service.
  [ -n "$(reason_kept "$rel")" ] && { trace conserve "$obj" "release $rel devenue conservée"; continue; }
  protected_ids=$(compute_protected)
  if in_use "$typ" "$obj"; then trace conserve "$obj" "utilisé par un conteneur"; continue; fi
  sz=$(item_size "$typ" "$obj" 2>/dev/null || echo 0)
  case "$typ" in
    image) case "$obj" in surgicalhub-php:*|surgicalhub-nginx:*) "$DOCKER" image rm "$obj" > /dev/null ;; *) trace refus "$obj" "dépôt hors périmètre"; continue ;; esac ;;
    dir)   case "$obj" in "$APP_ROOT"/releases/[0-9a-f]*) rm -rf -- "$obj" ;; *) trace refus "$obj" "chemin hors périmètre"; continue ;; esac ;;
    file)  case "$obj" in "$APP_ROOT"/incoming/surgicalhub-*.tar.gz) rm -f -- "$obj" ;; *) trace refus "$obj" "chemin hors périmètre"; continue ;; esac ;;
  esac
  freed=$((freed + sz)); trace supprime "$obj" "release $rel, $(human "$sz")"
done
if [ "$builder_present" = 1 ]; then
  out=$("$DOCKER" buildx prune --builder "$SURGICALHUB_BUILDER" --filter "until=$BUILDER_CACHE_UNTIL" -f 2>&1 | tail -1 || true)
  trace elague "builder:$SURGICALHUB_BUILDER" "until=$BUILDER_CACHE_UNTIL ; $out"
fi
echo "Supprimé : $(human "$freed") (journal : $JOURNAL)"
disk_check || true

#!/bin/bash
# Contrôle nocturne des postes libres : chaque panne simulée doit être signalée, aucun appel ne doit matérialiser.
set -u
cd "$(dirname "$0")/../.."
D=$(mktemp -d); trap 'rm -rf "$D"' EXIT
cat > "$D/docker" <<'STUB'
#!/bin/bash
echo "$*" >> "$CALLS"
case "$*" in
  *--dry-run*) echo "$DRY"; exit "${DRYRC:-0}" ;;
  *doublons*) echo " doublons=${DUP-0} " ;;
  *postes_actifs*) echo " postes_actifs=2;dates_a_venir=25 " ;;
esac
STUB
chmod +x "$D/docker"; : > "$D/calls"; bad=0
check() {
  local want=$1 name=$2; shift 2
  env FORCE_RUN=1 CALLS="$D/calls" RUN_LOG="$D/run.log" FAILED="$D/none" LOG="$D/out.log" STATE="$D/state" DOCKER="$D/docker" \
    DRY="[OK] [dry-run] 0 occurrence(s) créée(s) jusqu'au 01/04/2027." "$@" bash deploy/server/free_posts_check.sh >/dev/null 2>&1
  local rc=$?
  if [ $rc -eq "$want" ]; then echo "ok   $name"; else echo "ÉCHEC $name (code $rc)"; cat "$D/state"; bad=1; fi
}
now=$(date '+%Y-%m-%d %H:%M:%S'); old=$(date -d '-1 day' '+%Y-%m-%d %H:%M:%S')
ok="[$now] [free-posts-materialize] OK — exit=0"
echo "$ok" > "$D/run.log"; touch "$D/FAILED"
check 0 "passage normal"
check 1 "doublon" DUP=2
check 1 "contrôle des doublons muet" DUP=
check 1 "dates manquantes" DRY="[OK] [dry-run] 3 occurrence(s) créée(s)"
check 1 "simulation impossible" DRYRC=1
check 1 "fichier .FAILED" FAILED="$D/FAILED"
echo "[$old] [free-posts-materialize] OK — exit=0" > "$D/run.log"; check 1 "aucun passage cette nuit"
echo "[$now] [free-posts-materialize] ERREUR — exit=1" > "$D/run.log"; check 1 "code de retour 1"
printf '%s\n%s\n' "$ok" "$ok" > "$D/run.log"; check 1 "deux passages"
rm "$D/run.log"; check 1 "journal absent"
if grep 'materialize' "$D/calls" | grep -qv -- '--dry-run'; then echo "ÉCHEC une matérialisation réelle a été lancée"; bad=1; else echo "ok   jamais de matérialisation réelle"; fi
exit $bad

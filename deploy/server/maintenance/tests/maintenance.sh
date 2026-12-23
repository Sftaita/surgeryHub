#!/usr/bin/env bash
# BL-133 — tests de surgicalhub_maintenance.sh sur une arborescence factice et un faux docker.
# Ne touche ni au serveur ni au vrai Docker.   bash deploy/server/maintenance/tests/maintenance.sh
set -uo pipefail
HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
T=$(mktemp -d); trap 'rm -rf "$T"' EXIT
PASS=0; FAIL=0
ok() { PASS=$((PASS + 1)); echo "  ok   $*"; }
ko() { FAIL=$((FAIL + 1)); echo "  FAIL $*"; }
check() { local l="$1"; shift; if "$@"; then ok "$l"; else ko "$l"; fi; }
sha() { printf '%08x%032d' $(( $1 * 2654435761 % 4294967296 )) "$1"; }   # SHA factice déterministe, préfixes distincts
export MAINT_CONF=/dev/null APP_ROOT="$T/app" MAINT_DIR="$T/maint" DOCKER="$HERE/tests/docker-stub.sh" STUB="$T/stub"
export RESTORE_MARKER="$T/.restore-test-ok" TRAEFIK_LOG_DIR="$T/traefik" PROTECTED_RELEASES="$(sha 90)"
mkdir -p "$APP_ROOT/releases" "$APP_ROOT/incoming" "$APP_ROOT/deploy-backups" "$STUB/images" "$STUB/containers" "$TRAEFIK_LOG_DIR"
M="$HERE/surgicalhub_maintenance.sh"

# 10 releases : 1 = active, 2 = précédente, 1..6 officielles (du plus récent au plus ancien),
# 90 = protégée, 7..9 non officielles, 8 utilisée par un conteneur arrêté. Plus legacy et :local.
for i in 1 2 3 4 5 6 7 8 9 90; do s=$(sha $i)
  for r in surgicalhub-php surgicalhub-nginx; do echo "id-$r-$i 1000" > "$STUB/images/${r}__$s"; done
  mkdir -p "$APP_ROOT/releases/$s"; echo x > "$APP_ROOT/releases/$s/.release"; echo x > "$APP_ROOT/incoming/surgicalhub-$s.tar.gz"
done
for r in surgicalhub-php surgicalhub-nginx; do echo "id-$r-1 1000" > "$STUB/images/${r}__local"; echo "id-$r-L 1000" > "$STUB/images/${r}__rollback-legacy"; done
echo "id-surgicalhub-php-5x 1000" > "$STUB/images/surgicalhub-php__rollback-$(sha 5 | cut -c1-7)"   # tag rollback d'une release officielle
echo "id-surgicalhub-php-77 1000" > "$STUB/images/surgicalhub-php__rollback-1234567"                   # orphelin
echo "id-autre 1000" > "$STUB/images/autre-app__latest"
ln -s "releases/$(sha 1)" "$APP_ROOT/current"
mkdir -p "$APP_ROOT/deploy-backups/20261201_120000" "$APP_ROOT/deploy-backups/20261222_071000"
echo "$(sha 3)" > "$APP_ROOT/deploy-backups/20261201_120000/previous_release"
echo "$(sha 2)" > "$APP_ROOT/deploy-backups/20261222_071000/previous_release"
mkdir -p "$APP_ROOT/deploy-backups/env-pre-manuel-20261030"   # copie manuelle : ignorée pour « précédente »
printf '%s\n' "$(sha 1)" "$(sha 2)" "$(sha 3)" "$(sha 4)" "$(sha 5)" "$(sha 6)" > "$STUB/registry"
echo "id-surgicalhub-php-1" > "$STUB/containers/surgicalhub-php"
echo "id-surgicalhub-php-8" > "$STUB/containers/vieux-arrete"
echo x > "$TRAEFIK_LOG_DIR/access.log"

snapshot() { (cd "$T" && find app -printf '%p\n' | LC_ALL=C sort; ls "$STUB/images") | sha256sum; }
BEFORE=$(snapshot)

echo "== report (lecture seule)"
check "rapport produit" bash -c "bash '$M' report > '$T/r.out' 2>&1"
check "rien n'est modifié" bash -c "[ '$(snapshot)' = '$BEFORE' ]"
check "active, précédente, 4 officielles et protégée conservées" bash -c "grep -q '= $(sha 1 | cut -c1-12)  active' '$T/r.out' && grep -q '= $(sha 2 | cut -c1-12)  précédente' '$T/r.out' && grep -q '= $(sha 4 | cut -c1-12)  officielle' '$T/r.out' && grep -q '= $(sha 90 | cut -c1-12)  liste protégée' '$T/r.out'"
C=""; for i in 5 6 7 9; do C="$C $(sha $i | cut -c1-12)"; done
check "5e et 6e officielles, 7 et 9 candidates" bash -c "for c in $C; do grep -q -- \"- \$c\" '$T/r.out' || exit 1; done"
check "releases conservées absentes des candidates" bash -c "! grep -q -- '- $(sha 4 | cut -c1-12)' '$T/r.out' && ! grep -q -- '- $(sha 90 | cut -c1-12)' '$T/r.out'"
check "release dont une image est utilisée par un conteneur arrêté : conservée entière (8)" grep -q "! $(sha 8 | cut -c1-12)  surgicalhub-php:$(sha 8) utilisé .* release entière conservée" "$T/r.out"
check "tag rollback orphelin candidat ; legacy jamais listé" bash -c "grep -q 'rollback-1234567  image' '$T/r.out' && ! grep -q rollback-legacy '$T/r.out'"
check "builder dédié absent : cache partagé jamais élagué" grep -q "absent (le cache du builder par défaut" "$T/r.out"
check "rapport conservé et tracé" bash -c "ls '$T/maint/reports' | grep -q '^report-' && grep -q '	report	rapport	' '$T/maint/journal.tsv'"

echo "== apply : garde-fous"
check "refusé sans test de restauration" bash -c "! bash '$M' apply > /dev/null 2>&1 && grep -q '	refus	' '$T/maint/journal.tsv'"
touch -d '2026-01-01' "$RESTORE_MARKER"
check "refusé si le test a plus de 35 jours" bash -c "! bash '$M' apply > /dev/null 2>&1"
touch "$RESTORE_MARKER"
mv "$STUB/registry" "$STUB/registry.off"
check "refusé si le registre des versions est illisible" bash -c "! bash '$M' apply > '$T/a0.out' 2>&1 && grep -q 'registre des versions officielles illisible' '$T/a0.out'"
mv "$STUB/registry.off" "$STUB/registry"
check "… et toujours rien de modifié" bash -c "[ '$(snapshot)' = '$BEFORE' ]"

echo "== apply"
echo surgicalhub > "$STUB/builder"
check "suppression appliquée" bash -c "bash '$M' apply > '$T/a.out' 2>&1"
S="$STUB/images"; A="$APP_ROOT"
K=""; for i in 1 2 3 4 90; do K="$K $(sha $i)"; done; D=""; for i in 5 6 7 9; do D="$D $(sha $i)"; done
check "conservées : images, releases/ et incoming/ de 1, 2, 3, 4 et 90" bash -c "for s in $K; do [ -f '$S/surgicalhub-php__'\$s ] && [ -f '$S/surgicalhub-nginx__'\$s ] && [ -d '$A/releases/'\$s ] && [ -f '$A/incoming/surgicalhub-'\$s.tar.gz ] || exit 1; done"
check "supprimées de façon coordonnée : 5, 6, 7, 9 (images, releases/, incoming/)" bash -c "for s in $D; do [ ! -e '$S/surgicalhub-php__'\$s ] && [ ! -e '$S/surgicalhub-nginx__'\$s ] && [ ! -e '$A/releases/'\$s ] && [ ! -e '$A/incoming/surgicalhub-'\$s.tar.gz ] || exit 1; done"
check "tag rollback de la release 5 retiré avec elle ; orphelin retiré" bash -c "! ls '$S' | grep -q 'rollback-$(sha 5 | cut -c1-7)' && [ ! -e '$S/surgicalhub-php__rollback-1234567' ]"
check "release 8 (image utilisée) conservée entière" bash -c "[ -f '$S/surgicalhub-php__$(sha 8)' ] && [ -f '$S/surgicalhub-nginx__$(sha 8)' ] && [ -d '$A/releases/$(sha 8)' ] && [ -f '$A/incoming/surgicalhub-$(sha 8).tar.gz' ]"
check ":local, rollback-legacy, deploy-backups et images d'autres applications intacts" bash -c "[ -f '$S/surgicalhub-php__local' ] && [ -f '$S/surgicalhub-nginx__rollback-legacy' ] && [ -f '$S/autre-app__latest' ] && [ \$(ls '$A/deploy-backups' | wc -l) = 3 ]"
check "cache élagué sur le SEUL builder dédié" grep -q "buildx prune --builder surgicalhub --filter until=720h -f" "$STUB/docker.log"
check "aucun nettoyage global (system/image/volume/container/builder prune, buildx prune hors builder dédié)" bash -c "! grep -qE 'docker (system|image|volume|container|builder|network) prune' '$STUB/docker.log' && ! grep 'buildx prune' '$STUB/docker.log' | grep -vq -- '--builder surgicalhub '"
check "chaque suppression tracée (4 releases x 4 éléments + 2 tags rollback)" bash -c "[ \$(grep -c '	apply	supprime	' '$T/maint/journal.tsv') = 18 ]"

echo "== disque et builder"
check "alerte disque au-delà du seuil (code 1)" bash -c "! DISK_ALERT_PCT=0 bash '$M' disk > '$T/d.out' 2>&1 && grep -q 'ALERTE : disque' '$T/d.out'"
check "pas d'alerte sous le seuil" bash -c "DISK_ALERT_PCT=100 bash '$M' disk > /dev/null 2>&1"
rm -f "$STUB/builder"
check "setup-builder crée le builder dédié docker-container" bash -c "bash '$M' setup-builder > /dev/null && grep -q 'buildx create --name surgicalhub --driver docker-container' '$STUB/docker.log'"

echo
echo "Résultat : $PASS réussis, $FAIL échoués"
[ "$FAIL" -eq 0 ]

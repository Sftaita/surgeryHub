#!/usr/bin/env bash
# SurgicalHub — installation contrôlée de la maintenance du stockage (BL-133). Depuis le poste de
# déploiement ; chaque option --apply-* exige un accord explicite préalable.
#   install.sh                 différences (scripts, crontab), rien n'est écrit
#   install.sh --apply-scripts copie le script dans $DEST (aucune tâche cron, aucun builder créé)
#   install.sh --apply-crontab ajoute les lignes de PHASE 1 (lecture seule) de crontab.proposed ;
#                              aucune ligne existante n'est modifiée (copie préalable de la crontab)
# La rotation Traefik (logrotate-traefik) s'installe à part, par l'administrateur (root).
set -euo pipefail
HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
HOST="${DEPLOY_HOST:-surgicalhub-prod}"
DEST="${DEST:-/home/deploy/scripts/surgicalhub-maintenance}"
FILES=(surgicalhub_maintenance.sh maintenance.conf.example crontab.proposed logrotate-traefik)
MARK='# BL-133 — maintenance du stockage SurgicalHub (deploy/server/maintenance)'
mode="${1:-diff}"
stage=$(ssh "$HOST" mktemp -d)
trap 'ssh "$HOST" rm -rf "$stage"' EXIT
tar cf - -C "$HERE" "${FILES[@]}" | ssh "$HOST" tar xf - -C "$stage"
echo "== Scripts ($DEST)"
ssh "$HOST" "for f in ${FILES[*]}; do if [ -f '$DEST/'\$f ]; then diff -q '$DEST/'\$f '$stage/'\$f > /dev/null && echo \"  identique  \$f\" || echo \"  modifié    \$f\"; else echo \"  nouveau    \$f\"; fi; done"
echo "== Crontab : lignes ajoutées (phase 1, lecture seule)"
ssh "$HOST" "grep -vE '^\s*(#|$)' '$stage/crontab.proposed' | sed 's/^/  + /'"
case "$mode" in
  diff) echo "(rien n'a été écrit)" ;;
  --apply-scripts)
    ssh "$HOST" "mkdir -p '$DEST' /home/deploy/backups/surgicalhub-maintenance && chmod 700 '$DEST' /home/deploy/backups/surgicalhub-maintenance && cp '$stage'/* '$DEST/' && chmod 700 '$DEST'/*.sh && chmod 600 '$DEST'/maintenance.conf.example '$DEST'/crontab.proposed '$DEST'/logrotate-traefik"
    echo "script installé dans $DEST (aucune tâche cron, aucun builder créé)" ;;
  --apply-crontab)
    ssh "$HOST" "set -e; [ -x '$DEST/surgicalhub_maintenance.sh' ] || { echo 'script non installé (--apply-scripts)'; exit 1; }
      ! crontab -l | grep -qF '$MARK' || { echo 'bloc BL-133 déjà présent : rien à faire'; exit 1; }
      b=/home/deploy/backups/cron/crontab_before_bl133_\$(date +%Y%m%d_%H%M%S).txt; mkdir -p /home/deploy/backups/cron; crontab -l > \"\$b\"
      { crontab -l; echo; echo '$MARK'; echo 'CRON_TZ=UTC'; grep -vE '^\s*(#|$)' '$DEST/crontab.proposed'; } | crontab -
      echo \"bloc BL-133 (lecture seule) ajouté ; ancienne crontab : \$b\"" ;;
  *) echo "option inconnue : $mode" >&2; exit 2 ;;
esac

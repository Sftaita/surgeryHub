#!/usr/bin/env bash
# SurgicalHub — installation contrôlée des sauvegardes D-164 sur le serveur, PAR ÉTAPES.
# Lancé depuis le poste de déploiement. Chaque option --apply-* / --enable-* / --retire-* exige un
# accord explicite préalable. Aucune sauvegarde existante n'est jamais supprimée ni déplacée, et
# aucune ligne de crontab n'est jamais effacée (au plus commentée, avec copie préalable).
#
#   install.sh                  ce qui changerait (scripts, crontab), rien n'est écrit
#   install.sh --apply-scripts  copie les scripts dans $DEST (aucune tâche cron modifiée)
#   install.sh --apply-crontab  PHASE 1 : AJOUTE le bloc crontab.proposed ; les lignes actuelles
#                               restent actives (marche en parallèle)
#   install.sh --enable-rotation  PHASE 2 : rotations réelles (rotate --apply, rotation distante),
#                               refusée sans test de restauration local ET distant réussis
#   install.sh --retire-old     PHASE 3 : commente les deux seules anciennes lignes propres à
#                               SurgicalHub (dump MySQL en clair, archive hebdomadaire) ; refusée
#                               sans contrôle quotidien au vert. backup_uploads.sh, sync_gdrive.sh et
#                               rotate_backups.sh (anciens) ne sont JAMAIS touchés : ils servent
#                               aussi une autre application.
set -euo pipefail
HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
HOST="${DEPLOY_HOST:-surgicalhub-prod}"
DEST="${DEST:-/home/deploy/scripts/surgicalhub-backup}"
FILES=(lib.sh backup_mysql.sh backup_volumes.sh backup_offsite.sh rotate_backups.sh restore_test.sh check_backups.sh backup.conf.example crontab.proposed)
OLD_RETIRABLE='^[^#].*/home/deploy/scripts/(backup_mysql|archive_mysql_weekly)\.sh'
MARK='# D-164 — sauvegardes SurgicalHub (deploy/server/backup)'
mode="${1:-diff}"

stage=$(ssh "$HOST" mktemp -d)
trap 'ssh "$HOST" rm -rf "$stage"' EXIT
tar cf - -C "$HERE" "${FILES[@]}" | ssh "$HOST" tar xf - -C "$stage"

echo "== Scripts ($DEST)"
ssh "$HOST" "for f in ${FILES[*]}; do if [ -f '$DEST/'\$f ]; then diff -q '$DEST/'\$f '$stage/'\$f > /dev/null && echo \"  identique  \$f\" || echo \"  modifié    \$f\"; else echo \"  nouveau    \$f\"; fi; done"
echo "== Crontab : lignes AJOUTÉES en phase 1 (les lignes actuelles restent actives)"
ssh "$HOST" "grep -vE '^\s*(#|$)' '$stage/crontab.proposed' | sed 's/^/  + /'"
echo "== Crontab : lignes qui seraient COMMENTÉES en phase 3 (--retire-old)"
ssh "$HOST" "crontab -l | grep -E '$OLD_RETIRABLE' | sed 's/^/  # /' || echo '  (aucune)'"

backup_crontab() { echo "b=/home/deploy/backups/cron/crontab_before_d164_$1_\$(date +%Y%m%d_%H%M%S).txt; mkdir -p /home/deploy/backups/cron; crontab -l > \"\$b\"; echo \"ancienne crontab : \$b\""; }

case "$mode" in
  diff) echo "(rien n'a été écrit)" ;;
  --apply-scripts)
    ssh "$HOST" "mkdir -p '$DEST' && chmod 700 '$DEST' && cp '$stage'/* '$DEST/' && chmod 700 '$DEST'/*.sh && chmod 600 '$DEST'/backup.conf.example '$DEST'/crontab.proposed"
    echo "scripts installés dans $DEST (aucune tâche cron modifiée)" ;;
  --apply-crontab)
    ssh "$HOST" "set -e; [ -x '$DEST/backup_mysql.sh' ] || { echo 'scripts non installés (--apply-scripts)'; exit 1; }
      [ -f \"\$HOME/.surgicalhub-backup-passphrase\" ] || { echo 'passphrase absente : refus'; exit 1; }
      [ -f \"\$HOME/.config/surgicalhub-backup.conf\" ] || { echo 'configuration absente (~/.config/surgicalhub-backup.conf) : refus'; exit 1; }
      ! crontab -l | grep -qF '$MARK' || { echo 'bloc D-164 déjà présent : rien à faire'; exit 1; }
      $(backup_crontab phase1)
      { crontab -l; echo; echo '$MARK'; echo 'CRON_TZ=UTC'; grep -vE '^\s*(#|$)' '$DEST/crontab.proposed'; } | crontab -
      echo 'bloc D-164 ajouté ; anciennes lignes inchangées (marche en parallèle)'" ;;
  --enable-rotation)
    ssh "$HOST" "set -e; crontab -l | grep -qF '$MARK' || { echo 'phase 1 non installée'; exit 1; }
      for m in .restore-test-ok .restore-test-remote-ok; do [ -f /home/deploy/backups/\$m ] || { echo \"\$m absent : aucun test de restauration réussi, refus\"; exit 1; }; done
      $(backup_crontab phase2)
      crontab -l | sed -E 's#(surgicalhub-backup/rotate_backups\.sh) +>>#\1 --apply >>#; s#(surgicalhub-backup/backup_offsite\.sh) +>>#\1 --apply-remote-rotation >>#' | crontab -
      crontab -l | grep -E 'surgicalhub-backup/(rotate_backups|backup_offsite)'" ;;
  --retire-old)
    ssh "$HOST" "set -e; s=\$(cat /home/deploy/backups/surgicalhub-chiffre/status/check.status 2>/dev/null || true)
      [ \"\${s%% *}\" = ok ] || { echo 'contrôle quotidien (check_backups.sh) pas au vert : refus'; exit 1; }
      [ -f /home/deploy/backups/.restore-test-remote-ok ] || { echo 'aucun test de restauration depuis le Drive : refus'; exit 1; }
      $(backup_crontab phase3)
      crontab -l | sed -E \"s@$OLD_RETIRABLE@#retiré-D164-\$(date +%F) &@\" | crontab -
      crontab -l | grep -n 'retiré-D164' || true" ;;
  *) echo "option inconnue : $mode" >&2; exit 2 ;;
esac

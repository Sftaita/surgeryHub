#!/usr/bin/env bash
# #110 — exécute un lot de la suite backend : <processus> voies en parallèle, chacune avec SA base
# MySQL (TEST_TOKEN=w<N> → base surgicalhub_testw<N>, voir config/packages/doctrine.yaml), un
# processus PHPUnit par fichier (mémoire bornée, jamais d'accumulation sur toute la suite) et un
# délai maximal par fichier.
#
# Usage : run-shard.sh <nb_lots> <processus_par_lot> <lot>
# Variables : OUT_DIR (résultats), FILE_TIMEOUT (secondes, défaut 600).
#
# Chaque fichier est classé d'après le résumé PHPUnit, jamais d'après le seul code de sortie
# (failOnDeprecation=true rend 1 même sans échec) :
#   OK             tous les tests passent, aucun signalement ;
#   AVERTISSEMENT  tous les tests passent, avec des signalements (dépréciations, notices,
#                  avertissements, tests ignorés ou risqués) — listés dans le rapport, non bloquant ;
#   ECHEC          au moins un échec ou une erreur, aucun test exécuté, ou pas de résumé (plantage) ;
#   DELAI          délai dépassé.
# Le lot échoue (code 1) dès qu'un fichier est ECHEC ou DELAI. Rien n'est ignoré en silence.
set -uo pipefail

SHARDS=$1 WORKERS=$2 SHARD=$3
HERE=$(cd "$(dirname "$0")" && pwd)
BACKEND=$(cd "$HERE/../../backend" && pwd)
OUT=${OUT_DIR:?OUT_DIR requis}
FILE_TIMEOUT=${FILE_TIMEOUT:-600}
mkdir -p "$OUT/logs" "$OUT/junit"

classify() { # <log> <code de sortie>
  local log=$1 code=$2
  if [ "$code" -eq 124 ] || [ "$code" -eq 137 ]; then echo DELAI; return; fi
  if grep -qE '^(FAILURES|ERRORS)!$' "$log"; then echo ECHEC; return; fi
  if grep -q '^No tests executed!' "$log"; then echo ECHEC; return; fi
  if grep -qE '^OK \([0-9]+ tests?, ' "$log"; then echo OK; return; fi
  if grep -qE '^OK, but (there were issues|some tests were skipped)!$' "$log"; then
    echo AVERTISSEMENT; return
  fi
  echo ECHEC # aucun résumé PHPUnit : plantage, erreur fatale ou mémoire épuisée
}

run_lane() { # <processus>
  local w=$1 results="$OUT/results-$SHARD-$w.tsv" f slug log start code secs status
  : > "$results"
  while IFS= read -r f; do
    slug=$(echo "$f" | tr '/' '_')
    log="$OUT/logs/$slug.log"
    start=$(date +%s)
    ( cd "$BACKEND" && TEST_TOKEN="w$w" timeout --kill-after=30 "$FILE_TIMEOUT" \
        php vendor/bin/phpunit --colors=never --log-junit "$OUT/junit/$slug.xml" "$f" ) > "$log" 2>&1
    code=$?
    secs=$(( $(date +%s) - start ))
    status=$(classify "$log" "$code")
    printf '%s\t%s\t%s\t%s\n' "$f" "$status" "$secs" "$code" >> "$results"
    printf '[lot %s · voie %s] %-13s %4ss  %s\n' "$SHARD" "$w" "$status" "$secs" "$f"
  done < <(python3 "$HERE/plan.py" "$BACKEND" "$SHARDS" "$WORKERS" "$SHARD" "$w")
}

pids=()
for w in $(seq 1 "$WORKERS"); do
  run_lane "$w" & pids+=($!)
done
for p in "${pids[@]}"; do wait "$p"; done

cat "$OUT"/results-"$SHARD"-*.tsv > "$OUT/results-$SHARD.tsv"
blocking=$(awk -F'\t' '$2=="ECHEC"||$2=="DELAI"' "$OUT/results-$SHARD.tsv" | wc -l)
echo "Lot $SHARD : $(wc -l < "$OUT/results-$SHARD.tsv") fichiers, $blocking bloquant(s)."
[ "$blocking" -eq 0 ]

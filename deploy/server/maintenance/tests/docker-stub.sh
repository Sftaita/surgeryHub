#!/usr/bin/env bash
# Faux `docker` pour tests/maintenance.sh. Images : $STUB/images/<repo>__<tag> = « id taille ».
# Conteneurs : $STUB/containers/<nom> = id d'image. Registre : $STUB/registry (commits, du plus
# récent au plus ancien) ; absent = registre illisible. Builder : $STUB/builder présent ou non.
set -uo pipefail
S="${STUB:?}"; echo "docker $*" >> "$S/docker.log"
img() { echo "$S/images/${1%%:*}__${1#*:}"; }
case "$1 ${2:-}" in
  "ps -aq") ls "$S/containers" 2>/dev/null ;;
  "inspect -f") shift 3; for c in "$@"; do cat "$S/containers/$c" 2>/dev/null || exit 1; done ;;
  "image inspect")
    if [ "$3" = -f ]; then f=$(img "$5"); [ -f "$f" ] || exit 1; read -r id size < "$f"
      case "$4" in *Id*) echo "$id" ;; *Size*) echo "$size" ;; esac
    else [ -f "$(img "$3")" ]; fi ;;
  "image ls") repo="${!#}"; for f in "$S"/images/"${repo}"__*; do [ -f "$f" ] && echo "${f##*__}"; done; exit 0 ;;
  "image rm") rm -f "$(img "$3")" ;;
  "exec "*) [ -f "$S/registry" ] && cat "$S/registry" || exit 3 ;;
  "buildx inspect") [ -f "$S/builder" ] && [ "$3" = "$(cat "$S/builder")" ] ;;
  "buildx du") echo "Total:		1.5GB" ;;
  "buildx prune") echo "Total:	1.2GB" ;;
  "buildx create") echo "$4" > "$S/builder" ;;
  *) exit 0 ;;
esac

#!/usr/bin/env python3
"""#110 — répartition déterministe des fichiers de test backend entre lots et processus.

Usage : plan.py <backend_dir> <nb_lots> <processus_par_lot> <lot> <processus>
Affiche, un par ligne, les fichiers de test attribués au processus <processus> (1..N) du lot
<lot> (1..N). Tous les fichiers tests/**/*Test.php sont attribués exactement une fois : la
somme des listes de tous les (lot, processus) est la suite complète, sans doublon.

Répartition : plus long d'abord (LPT) sur l'ensemble des voies lot × processus, à partir de
test-durations.tsv ; un fichier inconnu (nouveau test) compte DEFAULT_SECONDS. L'ordre est
stable (durée décroissante puis chemin), donc deux exécutions donnent le même plan.
"""
import os
import sys

DEFAULT_SECONDS = 15.0


def load_durations(path):
    durations = {}
    with open(path, encoding='utf-8') as fh:
        for line in fh:
            if not line.strip() or line.startswith('#'):
                continue
            name, seconds = line.rstrip('\n').split('\t')
            durations[name] = float(seconds)
    return durations


def all_test_files(backend_dir):
    found = []
    for root, _dirs, files in os.walk(os.path.join(backend_dir, 'tests')):
        for f in files:
            if f.endswith('Test.php'):
                rel = os.path.relpath(os.path.join(root, f), backend_dir).replace(os.sep, '/')
                found.append(rel)
    return sorted(found)


def plan(files, durations, lanes):
    loads = [0.0] * lanes
    assigned = [[] for _ in range(lanes)]
    ordered = sorted(files, key=lambda f: (-durations.get(f, DEFAULT_SECONDS), f))
    for f in ordered:
        lane = min(range(lanes), key=lambda i: (loads[i], i))
        loads[lane] += durations.get(f, DEFAULT_SECONDS)
        assigned[lane].append(f)
    return assigned, loads


def main():
    backend_dir, shards, workers, shard, worker = sys.argv[1], *map(int, sys.argv[2:6])
    here = os.path.dirname(os.path.abspath(__file__))
    durations = load_durations(os.path.join(here, 'test-durations.tsv'))
    files = all_test_files(backend_dir)
    if not files:
        sys.exit('aucun fichier de test trouvé')
    assigned, _loads = plan(files, durations, shards * workers)
    lane = (shard - 1) * workers + (worker - 1)
    for f in assigned[lane]:
        print(f)


if __name__ == '__main__':
    main()

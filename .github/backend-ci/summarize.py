#!/usr/bin/env python3
"""#110 — rapport de la suite backend à partir des résultats de tous les lots.

Usage : summarize.py <dossier_résultats> <backend_dir>
Écrit le rapport Markdown sur la sortie standard et termine en code 1 si un fichier est en
ECHEC ou en DELAI, ou si un fichier de test n'a pas été exécuté (lot perdu, plan incomplet).
Les avertissements (dépréciations, notices, tests ignorés…) sont inventoriés, jamais bloquants
ni masqués.
"""
import collections
import glob
import os
import re
import sys

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))
from plan import all_test_files  # noqa: E402

SIGNAL_HEADER = re.compile(
    r'^\d+ tests? triggered \d+ (?:PHPUnit )?(deprecation|notice|warning|PHP deprecation|PHP notice|PHP warning)s?:',
)


def read_results(results_dir):
    rows = {}
    for path in glob.glob(os.path.join(results_dir, '**', 'results-*-*.tsv'), recursive=True):
        with open(path, encoding='utf-8') as fh:
            for line in fh:
                parts = line.rstrip('\n').split('\t')
                if len(parts) == 4:
                    rows[parts[0]] = {'status': parts[1], 'secs': int(parts[2]), 'code': parts[3]}
    return rows


def find_log(results_dir, test_file):
    slug = test_file.replace('/', '_') + '.log'
    hits = glob.glob(os.path.join(results_dir, '**', 'logs', slug), recursive=True)
    return hits[0] if hits else None


def failure_excerpt(log, max_lines=40):
    with open(log, encoding='utf-8', errors='replace') as fh:
        lines = fh.read().splitlines()
    for i, line in enumerate(lines):
        if re.match(r'^There (was|were) \d+ (failure|error)s?:', line):
            return '\n'.join(lines[i:i + max_lines])
    return '\n'.join(lines[-max_lines:])


def signals(log):
    """Messages distincts des dépréciations / notices / avertissements signalés par PHPUnit."""
    found = []
    with open(log, encoding='utf-8', errors='replace') as fh:
        lines = fh.read().splitlines()
    for i, line in enumerate(lines):
        m = SIGNAL_HEADER.match(line)
        if not m:
            continue
        kind = m.group(1)
        for j in range(i + 1, min(i + 12, len(lines))):
            text = lines[j].strip()
            if not text or re.match(r'^\d+\) ', text) or text.startswith('/'):
                continue
            # Retire chemins et numéros de ligne : un même message est compté une seule fois.
            text = re.sub(r'\(([A-Za-z0-9_]+\.php):\d+ called by ([A-Za-z0-9_]+\.php):\d+', r'(\1 called by \2', text)
            found.append((kind, text[:300]))
            break
    if any('skipped' in l for l in lines[-3:]) or re.search(r'Skipped: \d+', '\n'.join(lines[-3:])):
        found.append(('test ignoré', 'Au moins un test ignoré (markTestSkipped) — voir le journal du fichier.'))
    return found


def fmt_duration(secs):
    return f'{secs // 60} min {secs % 60:02d} s'


def main():
    results_dir, backend_dir = sys.argv[1], sys.argv[2]
    rows = read_results(results_dir)
    expected = all_test_files(backend_dir)
    missing = [f for f in expected if f not in rows]
    by_status = collections.Counter(r['status'] for r in rows.values())
    blocking = sorted(f for f, r in rows.items() if r['status'] in ('ECHEC', 'DELAI'))
    total_secs = sum(r['secs'] for r in rows.values())

    out = []
    verdict = 'ÉCHEC' if blocking or missing else 'RÉUSSITE'
    out.append(f'## Suite backend (PHPUnit) — {verdict}')
    out.append('')
    out.append('| Fichiers | OK | Avertissement | Échec | Délai dépassé | Non exécutés | Temps PHPUnit cumulé |')
    out.append('|---|---|---|---|---|---|---|')
    out.append(f'| {len(expected)} | {by_status["OK"]} | {by_status["AVERTISSEMENT"]} | {by_status["ECHEC"]} '
               f'| {by_status["DELAI"]} | {len(missing)} | {fmt_duration(total_secs)} |')
    out.append('')

    if blocking:
        out.append('### Échecs (bloquants)')
        for f in blocking:
            r = rows[f]
            out.append(f'<details><summary><b>{r["status"]}</b> — <code>{f}</code> ({r["secs"]} s, code {r["code"]})</summary>')
            out.append('')
            log = find_log(results_dir, f)
            out.append('```')
            out.append(failure_excerpt(log) if log else '(journal introuvable)')
            out.append('```')
            out.append('</details>')
        out.append('')
    if missing:
        out.append('### Fichiers non exécutés (bloquant)')
        out.extend(f'- `{f}`' for f in missing)
        out.append('')

    inventory = collections.defaultdict(set)
    for f, r in rows.items():
        if r['status'] != 'AVERTISSEMENT':
            continue
        log = find_log(results_dir, f)
        for kind, text in (signals(log) if log else [('inconnu', 'journal introuvable')]):
            inventory[(kind, text)].add(f)
    out.append('### Avertissements (non bloquants, à traiter)')
    if not inventory:
        out.append('Aucun.')
    else:
        out.append('| Type | Message | Fichiers |')
        out.append('|---|---|---|')
        for (kind, text), files in sorted(inventory.items(), key=lambda kv: -len(kv[1])):
            escaped = text.replace('|', chr(92) + '|')
            out.append(f'| {kind} | {escaped} | {len(files)} |')
    out.append('')

    slowest = sorted(rows.items(), key=lambda kv: -kv[1]['secs'])[:8]
    out.append('<details><summary>Fichiers les plus longs</summary>')
    out.append('')
    out.extend(f'- {r["secs"]} s — `{f}`' for f, r in slowest)
    out.append('</details>')

    print('\n'.join(out))
    sys.exit(1 if blocking or missing else 0)


if __name__ == '__main__':
    main()

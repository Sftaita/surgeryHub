// BL-110 — tests de deploy/work-inventory/backlog-check.mjs : cohérence entre docs/BACKLOG.md et
// docs/work-registry.json. Fixtures en mémoire, plus un passage sur les vrais fichiers du dépôt.
//   node --test deploy/work-inventory/tests/backlog-check.test.mjs
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { spawnSync } from 'node:child_process';
import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { check, parseBacklog } from '../backlog-check.mjs';

const SCRIPT = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..', 'backlog-check.mjs');

const item = (id, status, extra = {}) => ({ id, status, title: id, description: 'd', userImpact: 'u', nextAction: 'n', priority: 'P2', kind: 'fix', lastReviewed: '2026-12-12', ...extra });
const openOp = { type: 'validation', status: 'en-attente', description: 'à faire' };
const doneOp = { type: 'validation', status: 'fait', description: 'fait', confirmedAt: '2026-12-01', evidence: 'preuve' };

function backlog({ p1 = '', p3 = '', blocked = '', ind = '', closed = '', props = '', mapping = '' } = {}) {
  return `# Backlog

Voir BL-001.

## 1. Chantiers critiques P0

Aucun.

## 2. Chantiers prioritaires P1

### BL-001 — Supervision
- **Module** : infra. **Statut** : \`BLOCKED\` (choix). **Priorité** : P1.
${p1}

## 3. Améliorations P2

### BL-020 — Encodage
- **Module** : encodage. **Statut** : \`TODO\`. **Priorité** : P2.

## 4. Évolutions et dette P3

| ID | Module | Chantier | Statut | Preuve | Prochaine action |
|---|---|---|---|---|---|
| BL-040 | Notif | Fenêtre | TODO | x | y |
${p3}

## 5. Chantiers bloqués

| ID | Module | Chantier | Prio | Bloqué par | Preuve / réf. | Prochaine action |
|---|---|---|---|---|---|---|
| BL-076 | Données | Salles | P2 | Validation | registre | Dry-run |
${blocked}

## 6. Chantiers implémentés mais non déployés

| ID | Chantier | Fusion | Prio | Tests | Dépendances | Prochaine action |
|---|---|---|---|---|---|---|
| BL-060 | D-196 | PR #106 | P1 | t | BL-001 | x |
${ind}

## 7. Chantiers récemment clôturés (avec preuve)

| ID | Chantier | Statut | Preuve |
|---|---|---|---|
| BL-094 | D-192 | DEPLOYED | \`0e5f22f7\` |
${closed}

## 8. Propositions en attente de validation

| ID | Module | Proposition | Origine | Décision attendue |
|---|---|---|---|---|
| BL-111 | Planning | Indicateurs | roadmap | Valider |
${props}

## Correspondance avec le registre D-169

| Registre | Backlog | Lien |
|---|---|---|
| \`D-196\` | BL-060 | livraison |
| \`D-196\` | BL-001 | suite |
| \`D-159\` | BL-076 | livraison |
| \`D-192\` | BL-094 | livraison |
${mapping}

## Correspondance avec les issues GitHub ouvertes

| Issue | Backlog |
|---|---|
| #118 | BL-001 |
`;
}

const registry = (more = []) => ({
  items: [
    item('D-196', 'fusionne', { pendingOps: [openOp] }),
    item('D-159', 'bloque', { blockedReason: 'validation' }),
    item('D-192', 'deploye'),
    item('D-177', 'deploye', { pendingOps: [doneOp] }), // clos : aucun lien exigé
    ...more,
  ],
});

const errorsOf = (b, r = registry()) => check(b, r).errors;

test('fixture cohérente : aucune erreur, sections et statuts lus', () => {
  assert.deepEqual(errorsOf(backlog()), []);
  const { entries } = parseBacklog(backlog());
  assert.equal(entries.get('BL-001').status, 'BLOCKED');
  assert.equal(entries.get('BL-040').status, 'TODO');
  assert.equal(entries.get('BL-076').status, 'BLOCKED');          // imposé par la section 5
  assert.equal(entries.get('BL-060').status, 'IMPLEMENTED_NOT_DEPLOYED'); // section 6
  assert.equal(entries.get('BL-111').status, 'PROPOSED');         // section 8
  assert.equal(entries.get('BL-094').section, 7);
});

test('identifiant BL défini deux fois → erreur', () => {
  const e = errorsOf(backlog({ p3: '| BL-020 | X | Doublon | TODO | x | y |' }));
  assert.ok(e.some((m) => /BL-020 défini deux fois/.test(m)), e.join('\n'));
});

test('BL cité mais jamais défini → erreur', () => {
  const e = errorsOf(backlog({ p1: 'Dépend de BL-999.' }));
  assert.ok(e.some((m) => /BL-999 cité mais défini nulle part/.test(m)), e.join('\n'));
});

test('statut inconnu, ou DONE hors section 7 → erreur', () => {
  assert.ok(errorsOf(backlog({ p3: '| BL-041 | X | Y | Résolu | x | y |' })).some((m) => /BL-041.*statut absent ou inconnu/.test(m)));
  assert.ok(errorsOf(backlog({ p3: '| BL-041 | X | Y | DONE | x | y |' })).some((m) => /BL-041 : statut DONE hors de la section 7/.test(m)));
  assert.ok(errorsOf(backlog({ closed: '| BL-095 | D-191 | TODO | x |' })).some((m) => /BL-095 : section 7/.test(m)));
});

test('élément ouvert du registre sans chantier BL → erreur', () => {
  const e = errorsOf(backlog(), registry([item('TEST-X', 'a-analyser')]));
  assert.ok(e.some((m) => /TEST-X .*aucun chantier BL ne le suit/.test(m)), e.join('\n'));
  // Déployé avec une opération encore ouverte : ouvert aussi.
  const e2 = errorsOf(backlog(), registry([item('D-157', 'deploye', { pendingOps: [openOp] })]));
  assert.ok(e2.some((m) => /D-157 .*opération ouverte.*aucun chantier BL/.test(m)), e2.join('\n'));
  // « fait » sans preuve reste ouvert (même règle que inventory.mjs).
  const e3 = errorsOf(backlog(), registry([item('D-158', 'deploye', { pendingOps: [{ type: 'validation', status: 'fait', description: 'x' }] })]));
  assert.ok(e3.some((m) => /D-158/.test(m)), e3.join('\n'));
});

test('lien vers un identifiant absent du registre, ou vers un BL non défini → erreur', () => {
  assert.ok(errorsOf(backlog({ mapping: '| `D-404` | BL-020 | livraison |' })).some((m) => /D-404.*absent de docs\/work-registry.json/.test(m)));
  assert.ok(errorsOf(backlog({ mapping: '| `D-192` | BL-777 | suite |' })).some((m) => /BL-777/.test(m)));
});

test('livraison : statuts incompatibles → erreur ; second lien livraison → erreur', () => {
  // D-196 « fusionne » rattaché à un chantier TODO.
  const b = backlog().replace('| `D-196` | BL-060 | livraison |', '| `D-196` | BL-020 | livraison |');
  assert.ok(errorsOf(b).some((m) => /statut BL TODO incompatible avec le registre « fusionne »/.test(m)));
  assert.ok(errorsOf(backlog({ mapping: '| `D-196` | BL-020 | livraison |' })).some((m) => /second lien « livraison »/.test(m)));
  // Registre « deploye » mais chantier encore en section 6.
  const r = registry(); r.items[0] = item('D-196', 'deploye', { pendingOps: [openOp] });
  assert.ok(errorsOf(backlog(), r).some((m) => /IMPLEMENTED_NOT_DEPLOYED incompatible avec le registre « deploye »/.test(m)));
});

test('suite : chantier clos alors que l\'opération est ouverte, ou l\'inverse → erreur', () => {
  const closedBl = backlog().replace('| `D-196` | BL-001 | suite |', '| `D-196` | BL-094 | suite |');
  assert.ok(errorsOf(closedBl).some((m) => /BL-094 est clos .*opération ouverte/.test(m)));
  const r = registry(); r.items[0] = item('D-196', 'deploye', { pendingOps: [doneOp] });
  const b = backlog().replace('| `D-196` | BL-060 | livraison |\n', '');
  assert.ok(errorsOf(b, r).some((m) => /plus d'opération ouverte .*BL-001 est encore BLOCKED/.test(m)));
});

test('nature de lien inconnue et lien en double → erreur', () => {
  assert.ok(errorsOf(backlog({ mapping: '| `D-192` | BL-020 | voir |' })).some((m) => /nature « voir » inconnue/.test(m)));
  assert.ok(errorsOf(backlog({ mapping: '| `D-192` | BL-094 | livraison |' })).some((m) => /lien en double/.test(m)));
});

test('CLI : code 1 et liste des incohérences ; code 0 sur une fixture cohérente', () => {
  const dir = fs.mkdtempSync(path.join(os.tmpdir(), 'backlog-check-'));
  const b = path.join(dir, 'BACKLOG.md'); const r = path.join(dir, 'registry.json');
  fs.writeFileSync(b, backlog()); fs.writeFileSync(r, JSON.stringify(registry()));
  let out = spawnSync(process.execPath, [SCRIPT, '--backlog', b, '--registry', r], { encoding: 'utf8' });
  assert.equal(out.status, 0, out.stderr);
  fs.writeFileSync(b, backlog({ p1: 'Voir BL-999.' }));
  out = spawnSync(process.execPath, [SCRIPT, '--backlog', b, '--registry', r], { encoding: 'utf8' });
  assert.equal(out.status, 1);
  assert.match(out.stderr, /BL-999/);
  out = spawnSync(process.execPath, [SCRIPT, '--backlog', path.join(dir, 'absent.md'), '--registry', r], { encoding: 'utf8' });
  assert.equal(out.status, 2);
});

test('dépôt réel : docs/BACKLOG.md et docs/work-registry.json sont cohérents', () => {
  const out = spawnSync(process.execPath, [SCRIPT], { encoding: 'utf8' });
  assert.equal(out.status, 0, out.stderr);
});

#!/usr/bin/env node
// SurgicalHub — cohérence entre le backlog central et le registre technique (BL-110).
//
//   node deploy/work-inventory/backlog-check.mjs [--backlog <fichier>] [--registry <fichier>]
//
// Rôles (décision BL-110, 2026-12-12) :
//   - docs/BACKLOG.md          : référence fonctionnelle et opérationnelle de tous les chantiers ;
//   - docs/work-registry.json  : registre technique structuré (D-169), lu par les contrôles automatisés.
// Les deux ne se recopient pas : le backlog renvoie au registre par la table
// « Correspondance avec le registre D-169 », une ligne par lien :
//   | <id du registre> | BL-NNN | livraison |   le chantier BL est la livraison elle-même
//   | <id du registre> | BL-NNN | suite |       le chantier BL suit une opération en attente (pendingOps)
//
// Contrôles (lecture seule, aucun accès réseau) :
//   1. identifiants BL uniques, chacun défini une seule fois, toute référence BL-NNN définie ;
//   2. chaque entrée a un statut autorisé, cohérent avec sa section (5 bloqués, 6 non déployés,
//      7 clôturés, 8 propositions) ;
//   3. chaque lien de la table vise un identifiant existant du registre et un BL défini ;
//      au plus un lien « livraison » par identifiant du registre ; pas de lien en double ;
//   4. tout élément OUVERT du registre (statut non terminal, ou opération en attente) a un lien ;
//   5. « livraison » : statut BL compatible avec le statut du registre ;
//   6. « suite » : le BL est ouvert si et seulement si le registre a encore une opération ouverte.
// Code de sortie : 0 cohérent, 1 incohérences (listées), 2 fichier absent ou illisible.

import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

export const BL_STATUSES = ['DONE', 'DEPLOYED', 'IMPLEMENTED_NOT_DEPLOYED', 'PARTIAL', 'IN_PROGRESS', 'TODO', 'BLOCKED', 'PROPOSED', 'OBSOLETE', 'UNKNOWN'];
const CLOSED = ['DONE', 'DEPLOYED', 'OBSOLETE'];
// Statut imposé par la section quand la table n'a pas de colonne « Statut ».
const SECTION_STATUS = { 5: 'BLOCKED', 6: 'IMPLEMENTED_NOT_DEPLOYED', 8: 'PROPOSED' };
// Statuts BL acceptés pour une « livraison », selon le statut du registre (inventory.mjs, STATUSES).
export const COMPATIBLE = {
  'a-analyser': ['TODO', 'UNKNOWN', 'PARTIAL', 'BLOCKED', 'PROPOSED', 'IN_PROGRESS'],
  'en-developpement': ['IN_PROGRESS', 'PARTIAL'],
  developpe: ['IN_PROGRESS', 'PARTIAL'],
  teste: ['IN_PROGRESS', 'DONE'],
  'pr-ouverte': ['IN_PROGRESS', 'DONE'],
  fusionne: ['IMPLEMENTED_NOT_DEPLOYED', 'DONE'],
  deploye: ['DEPLOYED'],
  'valide-production': ['DEPLOYED'],
  bloque: ['BLOCKED'],
  abandonne: ['OBSOLETE'],
};
const TERMINAL = ['deploye', 'valide-production', 'abandonne'];
const MAPPING_TITLE = /^##\s+Correspondance avec le registre/;

// Même règle que inventory.mjs : « fait » n'est clos qu'avec une date de confirmation et une preuve.
const opConfirmed = (op) => typeof op.confirmedAt === 'string' && /^\d{4}-\d{2}-\d{2}$/.test(op.confirmedAt) && typeof op.evidence === 'string' && op.evidence.trim() !== '';
export const opOpen = (op) => op.status === 'en-attente' || op.status === 'en-cours' || (op.status === 'fait' && !opConfirmed(op));
export const registryItemOpen = (it) => !TERMINAL.includes(it.status) || (it.pendingOps || []).some(opOpen);
const hasOpenOp = (it) => (it.pendingOps || []).some(opOpen);

const cells = (line) => line.trim().replace(/^\|/, '').replace(/\|$/, '').split('|').map((c) => c.trim());
const statusIn = (text) => {
  const m = text.replace(/`/g, '').match(/^\**\s*([A-Z_]+)/);
  return m && BL_STATUSES.includes(m[1]) ? m[1] : null;
};

/** Lit BACKLOG.md : entrées BL (section, statut, ligne), références et table de correspondance. */
export function parseBacklog(text) {
  const lines = text.split(/\r?\n/);
  const entries = new Map();
  const errors = [];
  const links = [];
  let section = null; // numéro de section « ## N. » ou 'mapping'
  let header = null;  // colonnes de la table courante
  let current = null; // entrée « ### BL-NNN » en cours
  const define = (id, sec, line) => {
    if (entries.has(id)) { errors.push(`${id} défini deux fois (lignes ${entries.get(id).line} et ${line})`); return null; }
    const e = { id, section: sec, line, status: null };
    entries.set(id, e);
    return e;
  };
  lines.forEach((raw, i) => {
    const n = i + 1;
    const l = raw.trim();
    if (/^##\s/.test(l) && !/^###/.test(l)) {
      current = null; header = null;
      const m = l.match(/^##\s+(\d+)\./);
      section = m ? Number(m[1]) : MAPPING_TITLE.test(l) ? 'mapping' : null;
      return;
    }
    const h = l.match(/^###\s+(BL-\d{3})\b/);
    if (h) { current = typeof section === 'number' ? define(h[1], section, n) : null; header = null; return; }
    if (current && current.status === null) {
      const s = l.match(/\*\*Statut\*\*\s*:\s*`?([A-Z_]+)`?/);
      if (s) current.status = s[1];
    }
    if (!l.startsWith('|')) { header = null; return; }
    const c = cells(l);
    if (c.every((x) => /^:?-+:?$/.test(x))) return;
    if (!header) { header = c; return; }
    if (section === 'mapping') {
      if (/^BL-\d{3}$/.test(c[1] || '')) links.push({ registryId: c[0].replace(/`/g, ''), bl: c[1], kind: c[2], line: n });
      else errors.push(`ligne ${n} : correspondance illisible (attendu « | id du registre | BL-NNN | livraison ou suite | »)`);
      return;
    }
    const id = (c[0].match(/^\**(BL-\d{3})\**$/) || [])[1];
    if (!id || typeof section !== 'number') return;
    const e = define(id, section, n);
    if (!e) return;
    const col = header.findIndex((x) => /^statut$/i.test(x));
    e.status = col >= 0 ? statusIn(c[col] || '') : SECTION_STATUS[section] || null;
  });
  const referenced = new Set(text.match(/BL-\d{3}/g) || []);
  return { entries, links, errors, referenced };
}

/** Confronte le backlog et le registre ; renvoie la liste des incohérences. */
export function check(backlogText, registry) {
  const { entries, links, errors, referenced } = parseBacklog(backlogText);
  const errs = [...errors];
  const items = new Map((registry.items || []).map((it) => [it.id, it]));

  for (const id of referenced) if (!entries.has(id)) errs.push(`${id} cité mais défini nulle part`);
  for (const e of entries.values()) {
    if (!e.status) { errs.push(`${e.id} (ligne ${e.line}) : statut absent ou inconnu (${BL_STATUSES.join(', ')})`); continue; }
    if (SECTION_STATUS[e.section] && e.status !== SECTION_STATUS[e.section]) errs.push(`${e.id} : statut ${e.status} dans la section ${e.section} (attendu ${SECTION_STATUS[e.section]})`);
    if (e.section === 7 && !CLOSED.includes(e.status)) errs.push(`${e.id} : section 7 (clôturés) avec le statut ${e.status} (attendu ${CLOSED.join(', ')})`);
    if (e.section !== 7 && ['DONE', 'DEPLOYED'].includes(e.status)) errs.push(`${e.id} : statut ${e.status} hors de la section 7 (clôturés)`);
  }
  if (links.length === 0) errs.push('table « Correspondance avec le registre D-169 » absente ou vide');

  const seen = new Set();
  const delivery = new Map();
  for (const k of links) {
    const where = `correspondance ligne ${k.line} (${k.registryId} → ${k.bl})`;
    const key = `${k.registryId}|${k.bl}`;
    if (seen.has(key)) { errs.push(`${where} : lien en double`); continue; }
    seen.add(key);
    if (!['livraison', 'suite'].includes(k.kind)) { errs.push(`${where} : nature « ${k.kind} » inconnue (livraison, suite)`); continue; }
    const it = items.get(k.registryId);
    const bl = entries.get(k.bl);
    if (!it) { errs.push(`${where} : identifiant absent de docs/work-registry.json`); continue; }
    if (!bl) { errs.push(`${where} : ${k.bl} n'est défini dans aucune section`); continue; }
    if (!bl.status) continue; // déjà signalé
    if (k.kind === 'livraison') {
      if (delivery.has(k.registryId)) { errs.push(`${where} : second lien « livraison » (déjà ${delivery.get(k.registryId)})`); continue; }
      delivery.set(k.registryId, k.bl);
      const ok = COMPATIBLE[it.status] || [];
      if (!ok.includes(bl.status)) errs.push(`${where} : statut BL ${bl.status} incompatible avec le registre « ${it.status} » (attendu ${ok.join(' ou ') || '—'})`);
    } else {
      const blOpen = !CLOSED.includes(bl.status);
      if (hasOpenOp(it) && !blOpen) errs.push(`${where} : ${k.bl} est clos (${bl.status}) mais le registre a encore une opération ouverte`);
      if (!registryItemOpen(it) && blOpen) errs.push(`${where} : le registre n'a plus d'opération ouverte ni de statut ouvert, ${k.bl} est encore ${bl.status}`);
      if (registryItemOpen(it) && !hasOpenOp(it) && TERMINAL.includes(it.status)) errs.push(`${where} : lien « suite » sans opération ouverte dans le registre`);
    }
  }
  const linked = new Set(links.map((k) => k.registryId));
  for (const it of items.values()) {
    if (registryItemOpen(it) && !linked.has(it.id)) errs.push(`${it.id} (registre, « ${it.status} »${hasOpenOp(it) ? ', opération ouverte' : ''}) : aucun chantier BL ne le suit`);
  }
  return { errors: errs, entries: entries.size, links: links.length };
}

function main(argv) {
  const here = path.dirname(fileURLToPath(import.meta.url));
  const repo = path.resolve(here, '..', '..');
  const opt = { backlog: path.join(repo, 'docs', 'BACKLOG.md'), registry: path.join(repo, 'docs', 'work-registry.json') };
  for (let i = 0; i < argv.length; i++) {
    if (argv[i] === '--backlog') opt.backlog = argv[++i];
    else if (argv[i] === '--registry') opt.registry = argv[++i];
    else { console.error(`option inconnue : ${argv[i]}`); return 2; }
  }
  let text, registry;
  try { text = fs.readFileSync(opt.backlog, 'utf8'); registry = JSON.parse(fs.readFileSync(opt.registry, 'utf8')); } catch (e) { console.error(`lecture impossible : ${e.message}`); return 2; }
  const r = check(text, registry);
  if (r.errors.length) {
    console.error(`Backlog et registre incohérents (${r.errors.length}) :`);
    for (const e of r.errors) console.error(`  - ${e}`);
    return 1;
  }
  console.log(`Backlog cohérent avec le registre : ${r.entries} chantier(s) BL, ${r.links} lien(s) vers le registre.`);
  return 0;
}

if (process.argv[1] && path.resolve(process.argv[1]) === fileURLToPath(import.meta.url)) process.exitCode = main(process.argv.slice(2));

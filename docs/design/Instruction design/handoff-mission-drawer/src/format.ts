import { FinanceGroup } from './types';

const MONTHS = ['janvier', 'février', 'mars', 'avril', 'mai', 'juin', 'juillet', 'août', 'septembre', 'octobre', 'novembre', 'décembre'];
const DAYS = ['Dim.', 'Lun.', 'Mar.', 'Mer.', 'Jeu.', 'Ven.', 'Sam.'];

export const hh = (t: string) => t.replace(':', 'h');
export const mins = (t: string) => { const [a, b] = t.split(':').map(Number); return a * 60 + b; };
/** Durée en minutes ; passe minuit si fin <= début. */
export const duration = (s: string, e: string) => { let d = mins(e) - mins(s); if (d <= 0) d += 1440; return d; };
export const fmtDur = (d: number) => `${Math.floor(d / 60)}h${String(d % 60).padStart(2, '0')}`;
export const eur = (n: number) => n.toFixed(2).replace('.', ',') + ' €';
export const initials = (full: string) => full.trim().split(/\s+/).slice(0, 2).map((w) => w[0]).join('').toUpperCase();

export function dayLabel(ddmmyyyy: string) {
  const [d, m, y] = ddmmyyyy.split('/').map(Number);
  return `${DAYS[new Date(y, m - 1, d).getDay()]} ${d} ${MONTHS[m - 1]} ${y}`;
}

export type Tone = { bg: string; fg: string };
export const OK: Tone = { bg: 'var(--green-50)', fg: 'var(--green-800)' };
export const WARN: Tone = { bg: 'var(--amber-50)', fg: 'var(--amber-700)' };
export const PLAN: Tone = { bg: 'var(--gray-150)', fg: 'var(--gray-700)' };

/**
 * Compare planifié / réel. Chaque valeur réelle porte sa propre couleur :
 * début plus tôt, fin plus tard, total plus long → ambre ; sinon vert.
 */
export function compareHours(planStart: string, planEnd: string, real: { start: string; end: string } | null) {
  const pD = duration(planStart, planEnd);
  const base = { pStart: hh(planStart), pEnd: hh(planEnd), pTotal: fmtDur(pD) };
  if (!real) return { ...base, started: false as const, label: 'Pas encore réalisée', labelFg: 'var(--gray-400)' };
  const rD = duration(real.start, real.end);
  return {
    ...base, started: true as const,
    rStart: { v: hh(real.start), ...(mins(real.start) < mins(planStart) ? WARN : OK) },
    rEnd: { v: hh(real.end), ...(mins(real.end) > mins(planEnd) ? WARN : OK) },
    rTotal: { v: fmtDur(rD), ...(rD > pD ? WARN : OK) },
    label: rD > pD ? `Dépasse le planifié de ${fmtDur(rD - pD)}` : 'Conforme au planifié',
    labelFg: rD > pD ? 'var(--amber-700)' : 'var(--green-700)',
  };
}

/* ------------------------------------------------------------------
 * SIGNE FINANCIER — AFFICHAGE UNIQUEMENT.
 * L'API renvoie des montants positifs. On n'écrit JAMAIS ces signes
 * dans les données : firme = entrée (+, vert), instrumentiste = sortie (−, rouge).
 * ------------------------------------------------------------------ */
export const signOf = (g: FinanceGroup) => (g.beneficiary === 'instrumentiste' ? -1 : 1);
export const signed = (amount: number, sign: 1 | -1) => `${sign < 0 ? '−' : '+'} ${eur(Math.abs(amount))}`;
export const signFg = (sign: number) => (sign < 0 ? 'var(--red-600)' : 'var(--green-700)');
export const groupTotal = (g: FinanceGroup) => g.lines.reduce((t, l) => t + l.total, 0);
export const balanceOf = (groups: FinanceGroup[]) => groups.reduce((t, g) => t + signOf(g) * groupTotal(g), 0);

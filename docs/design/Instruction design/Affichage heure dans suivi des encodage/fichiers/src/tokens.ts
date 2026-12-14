import { EncodingState, GapTone } from './types';

/** Pastille d'état. Le rouge est RÉSERVÉ au retard et à l'anomalie — jamais à un état normal. */
export const STATE_TONE: Record<EncodingState, { bg: string; fg: string }> = {
  'À encoder': { bg: 'var(--amber-500)', fg: 'var(--gray-950)' },
  'En cours':  { bg: 'var(--amber-100)', fg: 'var(--amber-700)' },
  'Soumis':    { bg: 'var(--blue-50)',   fg: 'var(--blue-700)' },
  'Validé':    { bg: 'var(--green-100)', fg: 'var(--green-800)' },
};

/** Couleur de la jauge d'heures et du libellé d'écart. */
export const GAP_BAR: Record<GapTone, string> = {
  ok: 'var(--green-500)', warn: 'var(--amber-500)', bad: 'var(--red-600)', muted: 'var(--gray-300)',
};
export const GAP_FG: Record<GapTone, string> = {
  ok: 'var(--green-700)', warn: 'var(--amber-700)', bad: 'var(--red-700)', muted: 'var(--gray-400)',
};
/** Encre du libellé posé SUR la jauge : sombre sur ambre/gris clair (contraste), blanc sur rouge/vert. */
export const GAP_INK: Record<GapTone, string> = {
  ok: '#fff', warn: 'var(--gray-950)', bad: '#fff', muted: 'var(--gray-950)',
};

export const initials = (name: string) =>
  name.replace(/^Dr\s+/, '').split(' ').map((w) => w[0]).join('').slice(0, 2).toUpperCase();

/* ---------- Comparaison heures réelles / planifiées ---------- */
export interface HourValue { v: string; fg: string; bg: string; }
export interface HoursComparison {
  pStart: HourValue; pEnd: HourValue; pTotal: HourValue;
  rStart?: HourValue; rEnd?: HourValue; rTotal?: HourValue;
  started: boolean;
  label: string;
  labelFg: string;
}

const toMin = (s: string) => { const [h, m] = s.trim().split(':').map(Number); return h * 60 + m; };
const fmtDur = (m: number) => `${Math.floor(m / 60)}h${String(m % 60).padStart(2, '0')}`;
const fmtDelta = (m: number) => (m < 60 ? `${m} min` : fmtDur(m));
const OK = { fg: 'var(--green-800)', bg: 'var(--green-100)' };
const OFF = { fg: 'var(--amber-700)', bg: 'var(--amber-100)' };
const PLAN = { fg: 'var(--gray-700)', bg: '#fff' };

/**
 * Règle validée : chaque valeur réelle est VERTE si elle reste dans le planifié,
 * ORANGE si début plus tôt, fin plus tard ou total plus long.
 * Commencer plus tard / finir plus tôt / total plus court = dans le planning → vert.
 * Les valeurs planifiées restent neutres (gris).
 */
export function compareHours(planRange: string, realRange: string): HoursComparison {
  const [ps, pe] = planRange.split('→').map(toMin);
  const pTot = pe - ps;
  const [pS, pE] = planRange.split('→').map((x) => x.trim());
  const base = { pStart: { v: pS, ...PLAN }, pEnd: { v: pE, ...PLAN }, pTotal: { v: fmtDur(pTot), ...PLAN } };
  if (!realRange.includes('→')) return { ...base, started: false, label: 'Pas encore d’heures', labelFg: 'var(--gray-400)' };

  const [rs, re] = realRange.split('→').map(toMin);
  const [rS, rE] = realRange.split('→').map((x) => x.trim());
  const rTot = re - rs;
  const early = rs < ps, late = re > pe, longer = rTot > pTot;
  const issues: string[] = [];
  if (early) issues.push(`début ${fmtDelta(ps - rs)} plus tôt`);
  if (late) issues.push(`fin ${fmtDelta(re - pe)} plus tard`);
  if (longer) issues.push(`+${fmtDelta(rTot - pTot)} au total`);
  return {
    ...base, started: true,
    rStart: { v: rS, ...(early ? OFF : OK) },
    rEnd: { v: rE, ...(late ? OFF : OK) },
    rTotal: { v: fmtDur(rTot), ...(longer ? OFF : OK) },
    label: issues.length ? `Hors planning · ${issues.join(' · ')}` : 'Dans le temps planifié',
    labelFg: issues.length ? 'var(--amber-700)' : 'var(--green-700)',
  };
}

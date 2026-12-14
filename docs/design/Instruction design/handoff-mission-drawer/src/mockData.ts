import { MissionDetailData } from './types';

export const MISSION_1084: MissionDetailData = {
  id: 1084,
  status: 'validee',
  statusLabel: 'Validée',
  type: 'Bloc opératoire',
  site: 'CHIREC — Hôpital Delta',
  start: '23/10/2026 14:00',
  end: '23/10/2026 18:00',
  precision: 'Horaire confirmé',
  surgeon: 'Yorick Berger',
  instrumentiste: 'Françoise Detrembleur',
  real: { start: '14:00', end: '19:00' },
  steps: [
    { label: 'Brouillon', when: null, done: true },
    { label: 'Soumis', when: '23/10 21:13', done: true },
    { label: 'Validé', when: '24/10 08:39', done: true },
  ],
  interventions: [
    { id: 'iv1', name: 'Plastie du ligament fémoro-patellaire médian du genou', firm: 'Arthrex', repLabel: 'Délégué absent', materials: [
      { id: 'm1', name: 'FiberTak® Soft Anchor', ref: 'Arthrex · Réf. Fibertak', qty: 2 },
      { id: 'm2', name: 'Vis Bio-Compression', ref: 'Arthrex · Réf. BIOCOMPOSITE VIS', qty: 1 },
    ] },
    { id: 'iv2', name: 'Mosaic plastie du genou', firm: 'Arthrex', repLabel: 'Délégué absent', materials: [] },
  ],
  finance: {
    stage: 1, version: 'v1', calculatedAt: '24/10 08:41',
    groups: [
      { beneficiary: 'firme', who: 'Arthrex', lines: [
        { id: 'f1', code: '[MPFL]', description: 'Plastie du ligament fémoro-patellaire médian du genou', qtyLabel: '1', unitPrice: 128, total: 128 },
        { id: 'f2', code: '[MOSAICPLASTIE]', description: 'Mosaic plastie du genou', qtyLabel: '1', unitPrice: 85, total: 85 },
      ] },
      { beneficiary: 'instrumentiste', who: 'Françoise Detrembleur', lines: [
        { id: 'i1', code: 'Horaire', description: 'Prestation horaire', qtyLabel: '5 h', unitPrice: 65, total: 325 },
      ] },
    ],
  },
  history: [
    { id: 'h3', when: '24/10 08:41', what: 'Calcul financier généré (v1)', who: 'Samy Ftaita' },
    { id: 'h2', when: '24/10 08:39', what: 'Encodage validé', who: 'Samy Ftaita' },
    { id: 'h1', when: '23/10 21:13', what: 'Encodage soumis', who: 'Françoise Detrembleur' },
  ],
};

/** Mission à venir : pas d'heures réelles, pas d'encodage, pas de calcul. */
export const MISSION_489: MissionDetailData = {
  id: 489, status: 'avenir', statusLabel: 'Assignée', type: 'Bloc opératoire', site: 'CHIREC — Hôpital Delta',
  start: '30/09/2026 13:00', end: '30/09/2026 18:00', precision: 'Horaire à confirmer',
  surgeon: 'Arnaud Deltour', instrumentiste: 'Sophie Collette', real: null,
  steps: [{ label: 'Brouillon', when: null, done: false }, { label: 'Soumis', when: null, done: false }, { label: 'Validé', when: null, done: false }],
  interventions: [], finance: null, history: [],
};

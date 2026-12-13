import { describe, it, expect } from 'vitest';
import { deriveStatus } from './deriveStatus';
import type { MissionStatusInput } from './types';

const NOW = new Date('2026-10-29T15:00:00');
const base: MissionStatusInput = {
  published: true,
  hasInstrumentiste: true,
  start: '2026-10-23T14:00:00',
  end: '2026-10-23T18:00:00',
  encoding: 'none',
};
const s = (o: Partial<MissionStatusInput>) => deriveStatus({ ...base, ...o }, NOW);

describe('deriveStatus — un seul statut par mission', () => {
  it('Brouillon', () => expect(s({ published: false })).toEqual({ key: 'brouillon', label: 'Brouillon', caption: 'Non publiée' }));
  it('Publiée (future, sans instrumentiste)', () =>
    expect(s({ hasInstrumentiste: false, start: '2026-11-03T07:45:00', end: '2026-11-03T18:00:00' }).key).toBe('publiee'));
  it('Assignée (future, avec instrumentiste)', () =>
    expect(s({ start: '2026-11-02T07:45:00', end: '2026-11-02T13:00:00' }).key).toBe('assignee'));
  it('En cours — sans ligne secondaire', () =>
    expect(s({ start: '2026-10-29T13:00:00', end: '2026-10-29T18:00:00' })).toEqual({ key: 'encours', label: 'En cours', caption: '' }));
  it('En cours + encodage commencé → Encodage en cours (encodage possible dès le début)', () =>
    expect(s({ start: '2026-10-29T13:00:00', end: '2026-10-29T18:00:00', encoding: 'draft' }).key).toBe('encodage'));
  it('Non couverte (passée, sans instrumentiste)', () =>
    expect(s({ hasInstrumentiste: false }).key).toBe('noncouverte'));
  it('À encoder (passée, rien encodé)', () =>
    expect(s({}).label).toBe('À encoder'));
  it('Encodage en cours', () =>
    expect(s({ encoding: 'draft', encodingDraftAt: '2026-10-23T19:00:00' }).caption).toBe('Brouillon enregistré le 23/10'));
  it('À valider (soumise)', () =>
    expect(s({ encoding: 'submitted', submittedAt: '2026-10-23T21:13:00' })).toEqual({ key: 'soumise', label: 'À valider', caption: 'Soumise le 23/10 à 21h13' }));
  it('Validée verrouillée — date + initiales, sans heure', () =>
    expect(s({ encoding: 'validated', locked: true, lockedAt: '2026-10-24T08:39:00', lockedBy: 'Samy Ftaita' }).caption).toBe('Verrouillée le 24/10 · S.F.'));
  it('Validée non verrouillée', () =>
    expect(s({ encoding: 'validated', locked: false }).caption).toBe('Non verrouillée · modifiable'));
  it('Annulée l’emporte sur tout', () =>
    expect(s({ cancelledAt: '2026-10-28T10:00:00', encoding: 'validated', locked: true }).key).toBe('annulee'));
});

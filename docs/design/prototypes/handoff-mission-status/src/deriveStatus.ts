import type { MissionStatus, MissionStatusInput } from './types';
import { dayMonth, hhmm, initials } from './format';

/**
 * Calcule LE statut unique d'une mission. Ordre de priorité figé — ne pas réordonner.
 * Fonction pure : passez `now` en paramètre pour les tests.
 */
export function deriveStatus(m: MissionStatusInput, now: Date = new Date()): MissionStatus {
  // 1. Annulée — l'emporte sur tout
  if (m.cancelledAt) {
    return { key: 'annulee', label: 'Annulée', caption: 'Annulée le ' + dayMonth(m.cancelledAt) };
  }
  // 2. Brouillon — mission pas encore publiée
  if (!m.published) {
    return { key: 'brouillon', label: 'Brouillon', caption: 'Non publiée' };
  }
  // 3. Encodage : il prime sur le calendrier dès qu'il existe
  if (m.encoding === 'validated') {
    if (m.locked) {
      let cap = 'Verrouillée';
      if (m.lockedAt) cap += ' le ' + dayMonth(m.lockedAt);
      if (m.lockedBy) cap += ' · ' + initials(m.lockedBy);
      return { key: 'validee', label: 'Validée', caption: cap };
    }
    return { key: 'validee', label: 'Validée', caption: 'Non verrouillée · modifiable' };
  }
  if (m.encoding === 'submitted') {
    return {
      key: 'soumise',
      label: 'À valider',
      caption: m.submittedAt ? 'Soumise le ' + dayMonth(m.submittedAt) + ' à ' + hhmm(m.submittedAt) : 'Soumise',
    };
  }
  if (m.encoding === 'draft') {
    return {
      key: 'encodage',
      label: 'Encodage en cours',
      caption: m.encodingDraftAt ? 'Brouillon enregistré le ' + dayMonth(m.encodingDraftAt) : '',
    };
  }
  // 4. Pas d'encodage : dépend du calendrier et de la couverture
  const t = now.getTime();
  const start = new Date(m.start).getTime();
  const end = new Date(m.end).getTime();

  if (t < start) {
    return m.hasInstrumentiste
      ? { key: 'assignee', label: 'Assignée', caption: 'Instrumentiste confirmé' }
      : { key: 'publiee', label: 'Publiée', caption: 'En attente d’un instrumentiste' };
  }
  if (!m.hasInstrumentiste) {
    return { key: 'noncouverte', label: 'Non couverte', caption: 'Aucun instrumentiste assigné' };
  }
  if (t < end) {
    return { key: 'encours', label: 'En cours', caption: '' };
  }
  return { key: 'aencoder', label: 'À encoder', caption: 'Encodage non commencé' };
}

/** Clés de statut affichées — une seule par mission. */
export type MissionStatusKey =
  | 'brouillon'
  | 'publiee'
  | 'assignee'
  | 'encours'
  | 'noncouverte'
  | 'aencoder'
  | 'encodage'
  | 'soumise'
  | 'validee'
  | 'annulee';

/** État de l'encodage tel que fourni par l'API (à mapper depuis vos champs réels). */
export type EncodingState = 'none' | 'draft' | 'submitted' | 'validated';

/**
 * Entrée minimale de deriveStatus(). Construisez-la avec un adaptateur
 * depuis l'objet mission de l'API (voir CLAUDE.md § 3).
 */
export interface MissionStatusInput {
  published: boolean;
  cancelledAt?: string | null;        // ISO
  hasInstrumentiste: boolean;
  start: string;                      // ISO
  end: string;                        // ISO
  encoding: EncodingState;
  encodingDraftAt?: string | null;    // ISO — dernier enregistrement du brouillon
  submittedAt?: string | null;        // ISO
  locked?: boolean;                   // uniquement pertinent si encoding === 'validated'
  lockedAt?: string | null;           // ISO
  lockedBy?: string | null;           // nom complet du validateur, ex. "Samy Ftaita"
}

export interface MissionStatus {
  key: MissionStatusKey;
  label: string;
  /** Ligne secondaire grise. Chaîne vide = pas de ligne. */
  caption: string;
}

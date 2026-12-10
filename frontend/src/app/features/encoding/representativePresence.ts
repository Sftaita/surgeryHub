/**
 * D-193 (révision du 2026-12-10) — présence du délégué de firme sur une intervention encodée.
 *
 * Le backend sert deux informations distinctes, affichées telles quelles :
 * - `representativePresenceRecorded` : la réponse historiquement enregistrée (PRESENT, ABSENT,
 *   NOT_RECORDED — jamais une absence) ;
 * - `representativePresenceRelevant` : la pertinence de cette présence selon le paramétrage
 *   commercial ACTUEL de la prestation.
 *
 * Ce module ne fait qu'associer ce couple à un libellé (table d'affichage, aucune règle métier) :
 * une réponse enregistrée n'est jamais masquée parce que la prestation ne pose plus la question,
 * elle est affichée avec une mention secondaire visible. Un couple non servi (entrée optimiste,
 * réponse ancienne, draft) n'affiche rien.
 */
export type RepresentativePresenceRecorded = "PRESENT" | "ABSENT" | "NOT_RECORDED";

/** Variante visuelle de la pastille. */
export type RepresentativePresenceTone = "PRESENT" | "ABSENT" | "UNKNOWN" | "NOT_APPLICABLE";

export const REPRESENTATIVE_PRESENCE_WITHOUT_EFFECT = "Sans incidence selon le paramétrage actuel";

export type RepresentativePresenceDisplay = {
  tone: RepresentativePresenceTone;
  label: string;
  /** Mention secondaire, toujours visible (jamais seulement en infobulle). */
  note: string | null;
  description: string;
};

type PresenceSource = {
  kind?: "INTERVENTION" | "DRAFT";
  representativePresenceRecorded?: RepresentativePresenceRecorded | null;
  representativePresenceRelevant?: boolean | null;
};

const RECORDED_VALUES: readonly RepresentativePresenceRecorded[] = ["PRESENT", "ABSENT", "NOT_RECORDED"];

export function representativePresence(entry: PresenceSource): RepresentativePresenceDisplay | null {
  if (entry.kind === "DRAFT") return null;
  const recorded = entry.representativePresenceRecorded;
  const relevant = entry.representativePresenceRelevant;
  if (recorded == null || !RECORDED_VALUES.includes(recorded) || typeof relevant !== "boolean") return null;

  if (relevant) {
    switch (recorded) {
      case "PRESENT":
        return { tone: "PRESENT", label: "Délégué présent", note: null, description: "Un délégué de la firme était présent." };
      case "ABSENT":
        return { tone: "ABSENT", label: "Délégué absent", note: null, description: "Aucun délégué de la firme n'était présent." };
      case "NOT_RECORDED":
        return {
          tone: "UNKNOWN",
          label: "Délégué non renseigné",
          note: null,
          description: "La présence du délégué est requise pour cette prestation mais n'est pas renseignée.",
        };
    }
  }

  switch (recorded) {
    case "PRESENT":
      return {
        tone: "PRESENT",
        label: "Délégué présent",
        note: REPRESENTATIVE_PRESENCE_WITHOUT_EFFECT,
        description: "Réponse enregistrée : un délégué de la firme était présent. La prestation, telle que paramétrée aujourd'hui, ne tient pas compte de cette présence.",
      };
    case "ABSENT":
      return {
        tone: "ABSENT",
        label: "Délégué absent",
        note: REPRESENTATIVE_PRESENCE_WITHOUT_EFFECT,
        description: "Réponse enregistrée : aucun délégué de la firme n'était présent. La prestation, telle que paramétrée aujourd'hui, ne tient pas compte de cette présence.",
      };
    case "NOT_RECORDED":
      return {
        tone: "NOT_APPLICABLE",
        label: "Délégué non applicable",
        note: null,
        description: "La présence du délégué n'est pas pertinente pour cette prestation.",
      };
  }
}

/** Texte des vues de consultation : libellé, suivi de la mention secondaire s'il y en a une (null : rien à afficher). */
export function representativePresenceLabel(entry: PresenceSource): string | null {
  const presence = representativePresence(entry);
  if (presence === null) return null;
  return presence.note ? `${presence.label} · ${presence.note}` : presence.label;
}

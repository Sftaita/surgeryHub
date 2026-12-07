/**
 * D-193 — présence du délégué de firme sur une intervention encodée. L'état est calculé par le
 * backend (donnée enregistrée × politique de la prestation) : le client ne fait que l'afficher.
 * Aucune déduction locale — en particulier, une réponse NULL n'est jamais lue comme une absence,
 * et un état non servi (entrée optimiste, réponse ancienne) n'affiche rien.
 */
export type RepresentativePresenceState = "PRESENT" | "ABSENT" | "UNKNOWN" | "NOT_APPLICABLE";

export const REPRESENTATIVE_PRESENCE_LABELS: Record<RepresentativePresenceState, string> = {
  PRESENT: "Délégué présent",
  ABSENT: "Délégué absent",
  UNKNOWN: "Délégué non renseigné",
  NOT_APPLICABLE: "Délégué non applicable",
};

type PresenceSource = {
  kind?: "INTERVENTION" | "DRAFT";
  representativePresenceState?: RepresentativePresenceState | null;
  representativePresent?: boolean | null;
};

function stateOf(entry: PresenceSource): RepresentativePresenceState | null {
  if (entry.kind === "DRAFT") return null;
  const state = entry.representativePresenceState;
  return state != null && state in REPRESENTATIVE_PRESENCE_LABELS ? state : null;
}

export function representativePresence(entry: PresenceSource): { state: RepresentativePresenceState; label: string; description: string } | null {
  const state = stateOf(entry);
  if (state === null) return null;
  return { state, label: REPRESENTATIVE_PRESENCE_LABELS[state], description: description(state, entry.representativePresent) };
}

/** Libellé court pour les vues de consultation (null : rien à afficher). */
export function representativePresenceLabel(entry: PresenceSource): string | null {
  return representativePresence(entry)?.label ?? null;
}

function description(state: RepresentativePresenceState, recorded: boolean | null | undefined): string {
  switch (state) {
    case "PRESENT":
      return "Un délégué de la firme était présent.";
    case "ABSENT":
      return "Aucun délégué de la firme n'était présent.";
    case "UNKNOWN":
      return "La présence du délégué est requise pour cette prestation mais n'est pas renseignée.";
    case "NOT_APPLICABLE":
      // Donnée historique conservée telle quelle : affichée, jamais effacée ni réinterprétée.
      if (recorded === true) return "Présence non pertinente pour cette prestation (réponse enregistrée : délégué présent, sans effet).";
      if (recorded === false) return "Présence non pertinente pour cette prestation (réponse enregistrée : aucun délégué, sans effet).";
      return "La présence du délégué n'est pas pertinente pour cette prestation.";
  }
}

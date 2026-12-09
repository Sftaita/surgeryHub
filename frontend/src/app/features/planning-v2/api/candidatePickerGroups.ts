// D-196 — grouping of the manager instrumentist pickers. Display only: the group of each
// candidate (`pickerGroup`) and whether it can be picked (`selectable`) come from the server
// (MissionEligibilityService::serializeCandidate()); nothing is decided here.
import type { CandidateEligibility, CandidatePickerGroup } from "./planningV2.types";

export const CANDIDATE_PICKER_GROUP_LABELS: Record<CandidatePickerGroup, string> = {
  AVAILABLE: "Disponibles et éligibles",
  AFFILIATED_UNAVAILABLE: "Affiliés mais indisponibles",
  NOT_AFFILIATED: "Non affiliés au site",
};

export const SHOW_NON_AFFILIATED_LABEL = "Afficher les instrumentistes non affiliés";

const GROUP_ORDER: CandidatePickerGroup[] = ["AVAILABLE", "AFFILIATED_UNAVAILABLE", "NOT_AFFILIATED"];

export interface CandidatePickerSection<T extends CandidateEligibility> {
  group: CandidatePickerGroup;
  label: string;
  candidates: T[];
}

/**
 * Splits the server's candidates into the picker's sections, in a fixed order, keeping the
 * server's order inside each one. The NOT_AFFILIATED section is left out unless
 * `showNonAffiliated`; `hiddenNonAffiliated` tells how many are hidden (for the toggle).
 */
export function groupCandidatesForPicker<T extends CandidateEligibility>(
  candidates: T[],
  showNonAffiliated: boolean,
): { sections: CandidatePickerSection<T>[]; nonAffiliatedCount: number; visible: T[] } {
  const byGroup = new Map<CandidatePickerGroup, T[]>();
  for (const c of candidates) {
    const list = byGroup.get(c.pickerGroup) ?? [];
    list.push(c);
    byGroup.set(c.pickerGroup, list);
  }
  const nonAffiliatedCount = byGroup.get("NOT_AFFILIATED")?.length ?? 0;
  const sections = GROUP_ORDER
    .filter((g) => g !== "NOT_AFFILIATED" || showNonAffiliated)
    .map((g) => ({ group: g, label: CANDIDATE_PICKER_GROUP_LABELS[g], candidates: byGroup.get(g) ?? [] }))
    .filter((s) => s.candidates.length > 0);

  return { sections, nonAffiliatedCount, visible: sections.flatMap((s) => s.candidates) };
}

/** D-196 — the server allows this candidate only as an exceptional, traced administrative correction. */
export function isAdministrativeCorrection(candidate: CandidateEligibility): boolean {
  return candidate.allowedActions.includes("ASSIGN_ADMINISTRATIVE_CORRECTION");
}

export const ADMINISTRATIVE_CORRECTION_LABEL = "Correction administrative";

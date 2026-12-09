// D-196 — SearchableSelect options for a manager instrumentist picker, in the server's sections
// (pickerGroup). Display only: selectability and groups come from the server.
import type { CandidateEligibility } from "../api/planningV2.types";
import { ADMINISTRATIVE_CORRECTION_LABEL, groupCandidatesForPicker, isAdministrativeCorrection } from "../api/candidatePickerGroups";
import type { SearchableOption } from "./SearchableSelect";

/**
 * Non-affiliated candidates are left out unless `showNonAffiliated` — except the one currently
 * selected (an existing assignment stays visible, never silently blanked).
 */
export function candidatePickerOptions<T extends CandidateEligibility>(
  candidates: T[],
  showNonAffiliated: boolean,
  selectedId: number | null,
  toOption: (candidate: T) => SearchableOption,
): { options: SearchableOption[]; nonAffiliatedCount: number } {
  const { sections, nonAffiliatedCount } = groupCandidatesForPicker(candidates, true);
  const options = sections.flatMap((section) =>
    section.candidates
      .filter((c) => section.group !== "NOT_AFFILIATED" || showNonAffiliated || c.id === selectedId)
      .map((c) => ({
        ...toOption(c),
        group: section.label,
        // D-196 — offered only because the server allows an exceptional, traced correction of a
        // mission already over: always said so on the option itself.
        ...(isAdministrativeCorrection(c) ? { badge: `${ADMINISTRATIVE_CORRECTION_LABEL} · mission terminée` } : {}),
      })),
  );

  return { options, nonAffiliatedCount };
}

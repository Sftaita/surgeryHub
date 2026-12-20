import type { RecurrenceFrequency, RecurrenceRuleV2, RecurrenceWeekPattern } from "./planningV2.types";

/**
 * Friendly recurrence presets shown in a single Select (per the handoff spec), mapped
 * onto the model the backend understands. D-197 (BL-123) — "Une semaine sur deux" is ALWAYS a
 * continuous alternation from a reference date (weekPattern ALTERNATING), whatever the year or
 * the ISO week number: the D-195 ISO parity presets ("Semaines ISO paires / impaires") are
 * removed (they inverted the rotations after the 53-week ISO year 2026) and refused by the
 * server. Its reference date ("Date de référence de la rotation") is its own field, a day of the
 * post, independent of the validity start date; editing a post shows the date the server gives
 * (recurrence.referenceDate) and the server keeps the stored anchor while the phase is unchanged.
 *
 * MONTHLY_NTH_WEEKDAY ("Certains jours du mois") generalizes the old fixed MONTHLY_1ST..4TH
 * presets: the backend (Batch 14A/14B) now stores explicit weekdays[] + monthWeeks[] (1-5)
 * on the rule itself instead of deriving the weekday from the post's startDate, and
 * PlanningGeneratorServiceV2's nth-weekday matching is covered by a real test matrix
 * (PlanningGeneratorServiceV2MonthlyTest) — re-enabled in the create/edit picker as of Batch 14C.
 */
export type RecurrencePresetKey =
  | "WEEKLY"
  | "EVERY_OTHER_WEEK"
  | "MONTHLY_NTH_WEEKDAY";

export const RECURRENCE_PRESET_OPTIONS: Array<{ key: RecurrencePresetKey; label: string }> = [
  { key: "WEEKLY", label: "Toutes les semaines" },
  { key: "EVERY_OTHER_WEEK", label: "Une semaine sur deux" },
  { key: "MONTHLY_NTH_WEEKDAY", label: "Certains jours du mois" },
];

/** What the create/edit post form offers. Identical to the full catalogue — nothing is hidden. */
export const LAUNCH_RECURRENCE_PRESET_OPTIONS = RECURRENCE_PRESET_OPTIONS;

/** Placeholder anchor when no date is set yet (the form requires the dates before submitting). */
const FALLBACK_ANCHOR = "2024-01-01";

export function presetIsMonthly(key: RecurrencePresetKey): boolean {
  return key.startsWith("MONTHLY_");
}

export interface RecurrenceRuleInput {
  frequency: RecurrenceFrequency;
  interval: number;
  weekdays: number[];
  anchorDate: string;
  monthWeeks: number[];
  /** D-195 / D-197 — always explicit for WEEKLY presets (EVERY_WEEK or ALTERNATING), null for MONTHLY. */
  weekPattern: RecurrenceWeekPattern | null;
}

/**
 * Builds the recurrence payload for a preset. `weekdays` is required for both the
 * WEEKLY-family presets and MONTHLY_NTH_WEEKDAY; `monthWeeks` only applies to the latter.
 */
export function presetToRecurrence(
  key: RecurrencePresetKey,
  weekdays: number[],
  startDate: string,
  monthWeeks: number[] = [],
  /** D-197 — "Une semaine sur deux": the rotation's reference date (form field), sent as the anchor. */
  referenceDate?: string,
): RecurrenceRuleInput {
  const anchor = startDate || FALLBACK_ANCHOR;
  switch (key) {
    case "WEEKLY":
      return { frequency: "WEEKLY", interval: 1, weekdays, anchorDate: anchor, monthWeeks: [], weekPattern: "EVERY_WEEK" };
    case "EVERY_OTHER_WEEK":
      return { frequency: "WEEKLY", interval: 2, weekdays, anchorDate: referenceDate || anchor, monthWeeks: [], weekPattern: "ALTERNATING" };
    case "MONTHLY_NTH_WEEKDAY":
      return { frequency: "MONTHLY", interval: 1, weekdays, anchorDate: anchor, monthWeeks, weekPattern: null };
  }
}

/** Best-effort reverse mapping, used to pre-select a preset when editing an existing post. */
export function recurrenceToPreset(rule: RecurrenceRuleV2): RecurrencePresetKey {
  if (rule.frequency === "MONTHLY") {
    return "MONTHLY_NTH_WEEKDAY";
  }
  // D-197 — the behaviour the server applies decides (a legacy ISO row is an alternation).
  switch (rule.effectiveWeekPattern ?? rule.weekPattern) {
    case "ISO_EVEN":
    case "ISO_ODD":
    case "ALTERNATING":
      return "EVERY_OTHER_WEEK";
    case "EVERY_WEEK":
      return "WEEKLY";
    default:
      // Unclassified legacy rule: shown as an alternation "à confirmer" (summarizeRecurrence).
      return rule.interval >= 2 ? "EVERY_OTHER_WEEK" : "WEEKLY";
  }
}

/**
 * D-197 — the reference date the edit form starts from: the one the server shows for this
 * rotation (a day of the post, same phase as the stored anchor, which the server keeps when the
 * phase does not change). Empty for any other rule: the manager picks one.
 */
export function referenceDateForEdit(rule: RecurrenceRuleV2 | undefined | null): string {
  return rule?.referenceDate ?? "";
}

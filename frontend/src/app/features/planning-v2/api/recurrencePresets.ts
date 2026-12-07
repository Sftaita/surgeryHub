import type { RecurrenceFrequency, RecurrenceRuleV2, RecurrenceWeekPattern } from "./planningV2.types";

/**
 * Friendly recurrence presets shown in a single Select (per the handoff spec), mapped
 * onto the model the backend understands. D-195: "Semaines paires / impaires" are ISO 8601
 * week parity (weekPattern ISO_EVEN / ISO_ODD — never shifted by a 53-week ISO year), distinct
 * from "Une semaine sur deux" (weekPattern ALTERNATING, counted from the start date).
 *
 * MONTHLY_NTH_WEEKDAY ("Certains jours du mois") generalizes the old fixed MONTHLY_1ST..4TH
 * presets: the backend (Batch 14A/14B) now stores explicit weekdays[] + monthWeeks[] (1-5)
 * on the rule itself instead of deriving the weekday from the post's startDate, and
 * PlanningGeneratorServiceV2's nth-weekday matching is covered by a real test matrix
 * (PlanningGeneratorServiceV2MonthlyTest) — re-enabled in the create/edit picker as of Batch 14C.
 */
export type RecurrencePresetKey =
  | "WEEKLY"
  | "EVEN_WEEKS"
  | "ODD_WEEKS"
  | "EVERY_OTHER_WEEK"
  | "MONTHLY_NTH_WEEKDAY";

export const RECURRENCE_PRESET_OPTIONS: Array<{ key: RecurrencePresetKey; label: string }> = [
  { key: "WEEKLY", label: "Toutes les semaines" },
  { key: "EVEN_WEEKS", label: "Semaines ISO paires" },
  { key: "ODD_WEEKS", label: "Semaines ISO impaires" },
  { key: "EVERY_OTHER_WEEK", label: "Une semaine sur deux (à partir de la date de début)" },
  { key: "MONTHLY_NTH_WEEKDAY", label: "Certains jours du mois" },
];

/** What the create/edit post form offers. Identical to the full catalogue — nothing is hidden. */
export const LAUNCH_RECURRENCE_PRESET_OPTIONS = RECURRENCE_PRESET_OPTIONS;

/** Placeholder anchor when no start date is set yet (ISO rules ignore it; the server normalises). */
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
  /** D-195 — always explicit for WEEKLY presets, null for MONTHLY. */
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
  /** Editing an existing alternation: keep its reference date (never silently re-phase it). */
  keepAlternationAnchor?: string,
): RecurrenceRuleInput {
  const anchor = startDate || FALLBACK_ANCHOR;
  switch (key) {
    case "WEEKLY":
      return { frequency: "WEEKLY", interval: 1, weekdays, anchorDate: anchor, monthWeeks: [], weekPattern: "EVERY_WEEK" };
    case "EVERY_OTHER_WEEK":
      return { frequency: "WEEKLY", interval: 2, weekdays, anchorDate: keepAlternationAnchor || anchor, monthWeeks: [], weekPattern: "ALTERNATING" };
    case "EVEN_WEEKS":
      return { frequency: "WEEKLY", interval: 2, weekdays, anchorDate: anchor, monthWeeks: [], weekPattern: "ISO_EVEN" };
    case "ODD_WEEKS":
      return { frequency: "WEEKLY", interval: 2, weekdays, anchorDate: anchor, monthWeeks: [], weekPattern: "ISO_ODD" };
    case "MONTHLY_NTH_WEEKDAY":
      return { frequency: "MONTHLY", interval: 1, weekdays, anchorDate: anchor, monthWeeks, weekPattern: null };
  }
}

/** Best-effort reverse mapping, used to pre-select a preset when editing an existing post. */
export function recurrenceToPreset(rule: RecurrenceRuleV2): RecurrencePresetKey {
  if (rule.frequency === "MONTHLY") {
    return "MONTHLY_NTH_WEEKDAY";
  }
  // D-195 — the stored pattern decides; the anchor is never used to guess ISO parity.
  switch (rule.weekPattern) {
    case "ISO_EVEN":
      return "EVEN_WEEKS";
    case "ISO_ODD":
      return "ODD_WEEKS";
    case "ALTERNATING":
      return "EVERY_OTHER_WEEK";
    case "EVERY_WEEK":
      return "WEEKLY";
    default:
      // Unclassified legacy rule: shown as an alternation "à confirmer" (summarizeRecurrence).
      return rule.interval >= 2 ? "EVERY_OTHER_WEEK" : "WEEKLY";
  }
}

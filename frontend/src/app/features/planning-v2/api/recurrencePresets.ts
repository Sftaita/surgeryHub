import type { RecurrenceFrequency, RecurrenceRuleV2, RecurrenceWeekPattern } from "./planningV2.types";

/**
 * Friendly recurrence presets shown in a single Select (per the handoff spec), mapped
 * onto the model the backend understands. D-197 (BL-123) — "Une semaine sur deux" is ALWAYS a
 * continuous alternation from a reference date (weekPattern ALTERNATING), whatever the year or
 * the ISO week number: the D-195 ISO parity presets ("Semaines ISO paires / impaires") are
 * removed (they inverted the rotations after the 53-week ISO year 2026) and refused by the
 * server. A legacy ISO_ODD / ISO_EVEN row is shown and edited as the alternation the server
 * applies (effectiveAnchorDate).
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
  { key: "EVERY_OTHER_WEEK", label: "Une semaine sur deux (à partir de la date de début)" },
  { key: "MONTHLY_NTH_WEEKDAY", label: "Certains jours du mois" },
];

/** What the create/edit post form offers. Identical to the full catalogue — nothing is hidden. */
export const LAUNCH_RECURRENCE_PRESET_OPTIONS = RECURRENCE_PRESET_OPTIONS;

/** Placeholder anchor when no start date is set yet (the form requires a start date before submitting). */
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
  /** Editing an existing alternation: keep its reference date (never silently re-phase it). */
  keepAlternationAnchor?: string,
): RecurrenceRuleInput {
  const anchor = startDate || FALLBACK_ANCHOR;
  switch (key) {
    case "WEEKLY":
      return { frequency: "WEEKLY", interval: 1, weekdays, anchorDate: anchor, monthWeeks: [], weekPattern: "EVERY_WEEK" };
    case "EVERY_OTHER_WEEK":
      return { frequency: "WEEKLY", interval: 2, weekdays, anchorDate: keepAlternationAnchor || anchor, monthWeeks: [], weekPattern: "ALTERNATING" };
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
 * D-197 — reference date to keep when editing an existing alternation, so that saving never
 * re-phases it: the anchor the server actually applies (effectiveAnchorDate: the historical
 * preset's for a legacy ISO row), else the stored one. Undefined for any other rule.
 */
export function alternationAnchorToKeep(rule: RecurrenceRuleV2 | undefined | null): string | undefined {
  if (!rule || rule.frequency !== "WEEKLY") return undefined;
  const pattern = rule.effectiveWeekPattern ?? rule.weekPattern ?? (rule.interval >= 2 ? "ALTERNATING" : "EVERY_WEEK");
  if (pattern !== "ALTERNATING" && pattern !== "ISO_EVEN" && pattern !== "ISO_ODD") return undefined;
  return rule.effectiveAnchorDate ?? rule.anchorDate;
}

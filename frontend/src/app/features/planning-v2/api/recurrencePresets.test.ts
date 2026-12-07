import { describe, it, expect } from "vitest";
import { presetToRecurrence, recurrenceToPreset } from "./recurrencePresets";
import { summarizeRecurrence } from "./planningV2.types";
import type { RecurrenceRuleV2 } from "./planningV2.types";

describe("presetToRecurrence() — MONTHLY_NTH_WEEKDAY mapping", () => {
  it("sends weekdays + monthWeeks for a monthly recurrence", () => {
    const payload = presetToRecurrence("MONTHLY_NTH_WEEKDAY", [4], "2026-01-05", [2, 3]);

    expect(payload).toEqual({
      frequency: "MONTHLY",
      interval: 1,
      weekdays: [4],
      anchorDate: "2026-01-05",
      monthWeeks: [2, 3],
      weekPattern: null,
    });
    expect(payload).not.toHaveProperty("monthlyNthWeekday");
  });

  it("falls back to the odd-week anchor when no startDate is set", () => {
    const payload = presetToRecurrence("MONTHLY_NTH_WEEKDAY", [1], "", [1]);
    expect(payload.anchorDate).toBe("2024-01-01");
  });

  it("sends an empty monthWeeks for WEEKLY presets", () => {
    const payload = presetToRecurrence("WEEKLY", [1, 3], "2026-01-05");
    expect(payload.monthWeeks).toEqual([]);
    expect(payload).not.toHaveProperty("monthlyNthWeekday");
  });
});

describe("recurrenceToPreset() — round-tripping existing posts", () => {
  it("maps a MONTHLY rule with a single monthWeeks value back to MONTHLY_NTH_WEEKDAY", () => {
    const rule: RecurrenceRuleV2 = { frequency: "MONTHLY", interval: 1, weekdays: [1], anchorDate: "2026-01-05", monthWeeks: [1] };
    expect(recurrenceToPreset(rule)).toBe("MONTHLY_NTH_WEEKDAY");
  });

  it("maps a MONTHLY rule with several monthWeeks values back to MONTHLY_NTH_WEEKDAY without breaking", () => {
    const rule: RecurrenceRuleV2 = { frequency: "MONTHLY", interval: 1, weekdays: [4], anchorDate: "2026-01-05", monthWeeks: [2, 3] };
    expect(recurrenceToPreset(rule)).toBe("MONTHLY_NTH_WEEKDAY");
  });
});

describe("D-195 — semaines ISO paires / impaires vs alternance stricte", () => {
  const weekly = (extra: Partial<RecurrenceRuleV2>): RecurrenceRuleV2 =>
    ({ frequency: "WEEKLY", interval: 2, weekdays: [4], anchorDate: "2027-01-04", monthWeeks: [], ...extra });

  it("sends an explicit ISO pattern for the parity presets", () => {
    expect(presetToRecurrence("ODD_WEEKS", [4], "2026-12-01").weekPattern).toBe("ISO_ODD");
    expect(presetToRecurrence("EVEN_WEEKS", [1], "2026-12-01").weekPattern).toBe("ISO_EVEN");
    expect(presetToRecurrence("WEEKLY", [1], "2026-12-01")).toMatchObject({ interval: 1, weekPattern: "EVERY_WEEK" });
  });

  it("sends a strict alternation from the start date, or keeps an existing reference date", () => {
    expect(presetToRecurrence("EVERY_OTHER_WEEK", [2], "2026-12-01")).toMatchObject({ interval: 2, anchorDate: "2026-12-01", weekPattern: "ALTERNATING" });
    expect(presetToRecurrence("EVERY_OTHER_WEEK", [2], "2027-03-01", [], "2026-10-19").anchorDate).toBe("2026-10-19");
  });

  it("maps the stored pattern back to its preset, never guessing from the anchor", () => {
    expect(recurrenceToPreset(weekly({ weekPattern: "ISO_ODD" }))).toBe("ODD_WEEKS");
    expect(recurrenceToPreset(weekly({ weekPattern: "ISO_EVEN" }))).toBe("EVEN_WEEKS");
    expect(recurrenceToPreset(weekly({ weekPattern: "ALTERNATING", anchorDate: "2024-01-01" }))).toBe("EVERY_OTHER_WEEK");
    // Unclassified legacy rule built from the old preset anchor: not presented as ISO.
    expect(recurrenceToPreset(weekly({ weekPattern: null, anchorDate: "2024-01-01" }))).toBe("EVERY_OTHER_WEEK");
    expect(recurrenceToPreset(weekly({ interval: 1, weekPattern: undefined }))).toBe("WEEKLY");
  });

  it("summarises each mode distinctly and flags an unclassified alternation", () => {
    expect(summarizeRecurrence(weekly({ weekPattern: "ISO_ODD" }))).toBe("Semaines ISO impaires · jeu");
    expect(summarizeRecurrence(weekly({ weekPattern: "ISO_EVEN" }))).toBe("Semaines ISO paires · jeu");
    expect(summarizeRecurrence(weekly({ weekPattern: "ALTERNATING", anchorDate: "2026-10-19" }))).toBe("Une semaine sur 2 (depuis le 19/10/2026) · jeu");
    expect(summarizeRecurrence(weekly({ weekPattern: null }))).toBe("Une semaine sur 2 (à confirmer) · jeu");
    expect(summarizeRecurrence(weekly({ interval: 1, weekPattern: "EVERY_WEEK" }))).toBe("Toutes les semaines · jeu");
  });
});

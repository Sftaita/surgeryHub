import { describe, it, expect } from "vitest";
import { RECURRENCE_PRESET_OPTIONS, presetToRecurrence, recurrenceToPreset, referenceDateForEdit } from "./recurrencePresets";
import { formatLongDate, formatLongDateWithDay, summarizeRecurrence } from "./planningV2.types";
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

describe("D-197 — alternance continue, plus de semaines ISO paires / impaires", () => {
  const weekly = (extra: Partial<RecurrenceRuleV2>): RecurrenceRuleV2 =>
    ({ frequency: "WEEKLY", interval: 2, weekdays: [4], anchorDate: "2027-01-04", monthWeeks: [], ...extra });

  it("offers « Toutes les semaines », « Une semaine sur deux » and the monthly mode, never an ISO parity", () => {
    expect(RECURRENCE_PRESET_OPTIONS.map((o) => o.key)).toEqual(["WEEKLY", "EVERY_OTHER_WEEK", "MONTHLY_NTH_WEEKDAY"]);
    expect(RECURRENCE_PRESET_OPTIONS.map((o) => o.label)).toEqual(["Toutes les semaines", "Une semaine sur deux", "Certains jours du mois"]);
    expect(RECURRENCE_PRESET_OPTIONS.map((o) => o.label).join(" ")).not.toMatch(/ISO|paires|impaires/);
  });

  it("counts an alternation from its reference date, independent of the start date", () => {
    expect(presetToRecurrence("WEEKLY", [1], "2026-12-01")).toMatchObject({ interval: 1, anchorDate: "2026-12-01", weekPattern: "EVERY_WEEK" });
    expect(presetToRecurrence("EVERY_OTHER_WEEK", [5], "2027-03-01", [], "2027-01-15"))
      .toEqual({ frequency: "WEEKLY", interval: 2, weekdays: [5], anchorDate: "2027-01-15", monthWeeks: [], weekPattern: "ALTERNATING" });
    // Reference date before the start date: kept as is (the server checks it is a day of the post).
    expect(presetToRecurrence("EVERY_OTHER_WEEK", [5], "2027-01-04", [], "2026-01-02").anchorDate).toBe("2026-01-02");
  });

  it("edits an existing rotation from the reference date given by the server (the server keeps the technical anchor)", () => {
    const restored = weekly({ weekPattern: "ALTERNATING", anchorDate: "2024-01-01", weekdays: [5], referenceDate: "2026-12-18" });
    expect(recurrenceToPreset(restored)).toBe("EVERY_OTHER_WEEK");
    expect(referenceDateForEdit(restored)).toBe("2026-12-18");
    const legacyOdd = weekly({ weekPattern: "ISO_ODD", effectiveWeekPattern: "ALTERNATING", effectiveAnchorDate: "2024-01-01", effectiveInterval: 2, referenceDate: "2026-12-24" });
    expect(recurrenceToPreset(legacyOdd)).toBe("EVERY_OTHER_WEEK");
    expect(referenceDateForEdit(legacyOdd)).toBe("2026-12-24");
    expect(referenceDateForEdit(weekly({ interval: 1, weekPattern: "EVERY_WEEK", referenceDate: null }))).toBe("");
  });

  it("writes dates the way the manager reads them", () => {
    expect(formatLongDate("2027-01-15")).toBe("15 janvier 2027");
    expect(formatLongDateWithDay("2027-01-15")).toBe("Vendredi 15 janvier 2027");
    expect(formatLongDateWithDay("2027-03-26")).toBe("Vendredi 26 mars 2027");
  });

  it("maps the stored pattern back to its preset, never guessing from the anchor", () => {
    expect(recurrenceToPreset(weekly({ weekPattern: "ALTERNATING", anchorDate: "2024-01-01" }))).toBe("EVERY_OTHER_WEEK");
    expect(recurrenceToPreset(weekly({ weekPattern: null, anchorDate: "2024-01-01" }))).toBe("EVERY_OTHER_WEEK");
    expect(recurrenceToPreset(weekly({ interval: 1, weekPattern: undefined }))).toBe("WEEKLY");
  });

  it("summarises every alternation explicitly, without technical anchor nor ISO parity", () => {
    expect(summarizeRecurrence(weekly({ weekPattern: "ISO_ODD", effectiveAnchorDate: "2024-01-01", effectiveInterval: 2, weekdays: [5] }))).toBe("Vendredi — Une semaine sur deux");
    expect(summarizeRecurrence(weekly({ weekPattern: "ALTERNATING", anchorDate: "2026-10-19" }))).toBe("Jeudi — Une semaine sur deux");
    expect(summarizeRecurrence(weekly({ weekPattern: "ALTERNATING", interval: 3 }))).toBe("Jeudi — Une semaine sur 3");
    expect(summarizeRecurrence(weekly({ weekPattern: null }))).toBe("Jeudi — Une semaine sur deux (à confirmer)");
    expect(summarizeRecurrence(weekly({ interval: 1, weekPattern: "EVERY_WEEK", weekdays: [1, 4] }))).toBe("Lundi et jeudi — Toutes les semaines");
  });
});

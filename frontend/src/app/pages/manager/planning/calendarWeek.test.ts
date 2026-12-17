import { describe, it, expect } from "vitest";
import { calendarWeekOf } from "./PlanningSchedulePage";

describe("D-197 — semaines du planning publié (affichage seul, jamais une parité)", () => {
  it("groups by Monday so the year change stays chronological", () => {
    // Friday 1 January 2027 belongs to 2026-W53, whose Monday is 28 December 2026.
    expect(calendarWeekOf("2027-01-01")).toEqual({ monday: "2026-12-28", number: 53 });
    expect(calendarWeekOf("2027-01-04")).toEqual({ monday: "2027-01-04", number: 1 });
    expect(calendarWeekOf("2027-01-10")).toEqual({ monday: "2027-01-04", number: 1 });
    expect(calendarWeekOf("2026-12-28").monday < calendarWeekOf("2027-01-04").monday).toBe(true);
    // 2032 is the next 53-week ISO year.
    expect(calendarWeekOf("2033-01-01")).toEqual({ monday: "2032-12-27", number: 53 });
  });
});

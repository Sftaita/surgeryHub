import { describe, it, expect } from "vitest";
import { groupCandidatesForPicker } from "./candidatePickerGroups";
import { candidatePickerOptions } from "../components/candidatePickerOptions";
import type { CandidateEligibility } from "./planningV2.types";

function c(id: number, overrides: Partial<CandidateEligibility>): CandidateEligibility {
  return {
    id, name: `P${id}`, email: `p${id}@x.be`, eligible: true, selectable: true,
    affiliated: true, pickerGroup: "AVAILABLE", allowedActions: ["ASSIGN"], reasons: [], unavailability: null, conflict: null,
    ...overrides,
  };
}

const candidates = [
  c(3, { pickerGroup: "NOT_AFFILIATED", allowedActions: [], affiliated: false, selectable: false, eligible: false, reasons: ["NO_SITE_MEMBERSHIP"] }),
  c(2, { pickerGroup: "AFFILIATED_UNAVAILABLE", allowedActions: [], selectable: false, eligible: false, reasons: ["ABSENT"] }),
  c(1, {}),
];

// D-196 — the server decides the group; the picker only orders and hides.
describe("groupCandidatesForPicker()", () => {
  it("shows the affiliated ones by default, available first, and hides the non-affiliated", () => {
    const { sections, nonAffiliatedCount, visible } = groupCandidatesForPicker(candidates, false);
    expect(sections.map((s) => [s.label, s.candidates.map((x) => x.id)])).toEqual([
      ["Disponibles et éligibles", [1]],
      ["Affiliés mais indisponibles", [2]],
    ]);
    expect(nonAffiliatedCount).toBe(1);
    expect(visible.map((x) => x.id)).toEqual([1, 2]);
  });

  it("adds the non-affiliated ones in their own section on request, still not selectable", () => {
    const { sections } = groupCandidatesForPicker(candidates, true);
    const last = sections[sections.length - 1];
    expect(last.label).toBe("Non affiliés au site");
    expect(last.candidates.map((x) => [x.id, x.selectable])).toEqual([[3, false]]);
  });

  it("never invents a group: an empty section is not shown", () => {
    expect(groupCandidatesForPicker([c(1, {})], true).sections.map((s) => s.group)).toEqual(["AVAILABLE"]);
  });
});

describe("candidatePickerOptions()", () => {
  const toOption = (x: CandidateEligibility) => ({ id: x.id, label: x.name, disabled: !x.selectable });

  it("labels each option with its section and keeps the server's selectability", () => {
    const { options } = candidatePickerOptions(candidates, false, null, toOption);
    expect(options.map((o) => [o.id, o.group, !!o.disabled])).toEqual([
      [1, "Disponibles et éligibles", false],
      [2, "Affiliés mais indisponibles", true],
    ]);
  });

  it("keeps a currently selected non-affiliated person visible (never silently blanked)", () => {
    const { options, nonAffiliatedCount } = candidatePickerOptions(candidates, false, 3, toOption);
    expect(options.map((o) => o.id)).toEqual([1, 2, 3]);
    expect(options[2]).toMatchObject({ group: "Non affiliés au site", disabled: true });
    expect(nonAffiliatedCount).toBe(1);
  });

  it("flags a server-allowed administrative correction on the option itself", () => {
    const admin = c(4, { pickerGroup: "NOT_AFFILIATED", affiliated: false, allowedActions: ["ASSIGN_ADMINISTRATIVE_CORRECTION"] });
    const { options } = candidatePickerOptions([...candidates, admin], true, null, toOption);
    expect(options.find((o) => o.id === 4)).toMatchObject({ disabled: false, badge: "Correction administrative · mission terminée" });
    expect(options.find((o) => o.id === 3)?.badge).toBeUndefined();
  });
});

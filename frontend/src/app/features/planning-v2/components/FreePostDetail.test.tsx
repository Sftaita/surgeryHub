import { render, screen } from "@testing-library/react";
import { describe, expect, it } from "vitest";
import type { FreePostOccurrenceV2, FreePostWithdrawnReason } from "../api/planningV2.types";
import { OccurrenceStatus, preassignmentText } from "./FreePostDetail";

describe("OccurrenceStatus", () => {
  it.each<[FreePostWithdrawnReason, string]>([
    ["MANAGER_EXCEPTION", "Retirée (exception)"],
    ["POST_DEACTIVATED", "Retirée (poste désactivé)"],
    ["POST_CHANGED", "Retirée (récurrence modifiée)"],
    ["RESERVATION_CANCELLED", "Retirée (réservation annulée)"],
  ])("nomme la raison du retrait %s", (withdrawnReason, label) => {
    render(<OccurrenceStatus occurrence={{ status: "WITHDRAWN", withdrawnReason } as FreePostOccurrenceV2} />);
    expect(screen.getByText(label)).toBeInTheDocument();
  });
});

describe("preassignmentText", () => {
  const p = { id: 1, occurrenceId: 1, instrumentist: { id: 2, name: "Anne L." }, respondBy: "2027-01-10T11:00:00Z", releaseOn: "2027-01-20", missionId: null };
  it("dit qui répond, qui a accepté, qui a refusé, et rien après une simple fin", () => {
    expect(preassignmentText({ ...p, status: "PENDING" })).toMatch(/Anne L\. · réponse attendue avant le .*12:00/);
    expect(preassignmentText({ ...p, status: "ACCEPTED" })).toContain("acceptée, libération le 20 janvier 2027");
    expect(preassignmentText({ ...p, status: "REFUSED" })).toBe("Anne L. a refusé cette date");
    expect(preassignmentText({ ...p, status: "ENDED" })).toBeNull();
  });
});

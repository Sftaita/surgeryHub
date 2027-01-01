import { render, screen } from "@testing-library/react";
import { describe, expect, it } from "vitest";
import type { FreePostOccurrenceV2, FreePostWithdrawnReason } from "../api/planningV2.types";
import { OccurrenceStatus } from "./FreePostDetail";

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

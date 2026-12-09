import { describe, it, expect, vi, beforeEach } from "vitest";
import { render, screen, fireEvent } from "@testing-library/react";
import { QueryClient, QueryClientProvider } from "@tanstack/react-query";
import type { CandidateEligibility } from "../../planning-v2/api/planningV2.types";
import type { Mission } from "../api/missions.types";

vi.mock("../api/missions.api", () => ({ fetchMissionById: vi.fn() }));
vi.mock("../../planning-v2/api/planningV2.api", () => ({ fetchMissionEligibleInstrumentists: vi.fn() }));
vi.mock("./reassignment.api", () => ({ reassignMissions: vi.fn(), relayInstant: vi.fn() }));
vi.mock("../dispatch/missionDispatch.api", () => ({ invalidateOperationalPlanning: vi.fn() }));

import * as missionsApi from "../api/missions.api";
import * as planningApi from "../../planning-v2/api/planningV2.api";
import { ChangeInstrumentistDialog } from "./ChangeInstrumentistDialog";

function candidate(o: Partial<CandidateEligibility>): CandidateEligibility {
  return {
    id: 1, name: "Claire Dubois", email: "c@x.be", eligible: true, selectable: true,
    affiliated: true, pickerGroup: "AVAILABLE", allowedActions: ["ASSIGN"],
    reasons: [], unavailability: null, conflict: null, ...o,
  };
}

const mission = {
  id: 77, startAt: "2026-11-20T08:00:00+01:00", endAt: "2026-11-20T13:00:00+01:00",
  site: { id: 3, name: "Basilique" }, surgeon: { id: 9, firstname: "Yorick", lastname: "Berger" },
  instrumentist: { id: 5, firstname: "Anne", lastname: "Actuelle" },
  reassignment: { modes: ["DIRECT"], blockedReason: null, relayWindow: null },
} as unknown as Mission;

function renderDialog(candidates: CandidateEligibility[]) {
  vi.mocked(missionsApi.fetchMissionById).mockResolvedValue(mission);
  vi.mocked(planningApi.fetchMissionEligibleInstrumentists).mockResolvedValue({ missionId: 77, missionStatus: "ASSIGNED", policy: "STRICT_ASSIGNMENT", candidates });
  const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });
  render(<QueryClientProvider client={client}><ChangeInstrumentistDialog missionId={77} open onClose={vi.fn()} /></QueryClientProvider>);
}

// D-196 — administrative correction of a mission already over: offered only when the server says so.
describe("ChangeInstrumentistDialog — correction administrative (D-196)", () => {
  beforeEach(() => vi.clearAllMocks());

  it("past mission: a non-affiliated person the server allows is selectable after the toggle, flagged and explained", async () => {
    renderDialog([
      candidate({ id: 1 }),
      candidate({ id: 2, name: "Nora Externe", affiliated: false, pickerGroup: "NOT_AFFILIATED", allowedActions: ["ASSIGN_ADMINISTRATIVE_CORRECTION"] }),
    ]);

    expect(await screen.findByTestId("candidate-1")).toBeInTheDocument();
    expect(screen.queryByTestId("candidate-2")).not.toBeInTheDocument();

    fireEvent.click(screen.getByLabelText(/Afficher les instrumentistes non affiliés/i));
    const outsider = await screen.findByTestId("candidate-2");
    expect(screen.getByTestId("candidate-admin-correction-2")).toHaveTextContent("Correction administrative");
    expect(outsider).not.toHaveAttribute("aria-disabled", "true");

    fireEvent.click(outsider);
    expect(screen.getByTestId("change-instrumentist-admin-correction")).toHaveTextContent(/exceptionnelle/);
    expect(screen.getByTestId("confirm-reassignment")).not.toBeDisabled();
  });

  it("future mission: a non-affiliated person (no allowed action) stays greyed and never selectable", async () => {
    renderDialog([
      candidate({ id: 1 }),
      candidate({ id: 2, name: "Nora Externe", affiliated: false, selectable: false, eligible: false, pickerGroup: "NOT_AFFILIATED", allowedActions: [], reasons: ["NO_SITE_MEMBERSHIP"] }),
    ]);

    fireEvent.click(await screen.findByLabelText(/Afficher les instrumentistes non affiliés/i));
    const outsider = await screen.findByTestId("candidate-2");
    expect(outsider).toHaveAttribute("aria-disabled", "true");
    expect(screen.queryByTestId("candidate-admin-correction-2")).not.toBeInTheDocument();
    fireEvent.click(outsider);
    expect(screen.queryByTestId("change-instrumentist-admin-correction")).not.toBeInTheDocument();
    expect(screen.getByTestId("confirm-reassignment")).toBeDisabled();
  });

  it("gives the exact reason of an unavailability (who, when), not a generic one", async () => {
    renderDialog([
      candidate({ id: 1 }),
      candidate({
        id: 3, name: "Paula Occupée", eligible: false, selectable: false, pickerGroup: "AFFILIATED_UNAVAILABLE", allowedActions: [],
        reasons: ["SCHEDULE_CONFLICT"],
        conflict: { missionId: 9, siteName: "Delta", surgeonName: "Philippe Schiepers", missionStatus: "ASSIGNED", source: "PERSISTED", startAt: "2026-11-20T07:45:00+01:00", endAt: "2026-11-20T18:00:00+01:00" },
      }),
    ]);
    expect(await screen.findByTestId("candidate-reason-3")).toHaveTextContent("Conflit d'horaire · Dr Philippe Schiepers 07:45–18:00");
  });
});

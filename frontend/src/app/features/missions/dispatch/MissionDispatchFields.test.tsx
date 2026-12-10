import { describe, it, expect, vi, beforeEach } from "vitest";
import { render, screen, waitFor } from "@testing-library/react";
import { QueryClient, QueryClientProvider } from "@tanstack/react-query";
import type { CandidateEligibility } from "../../planning-v2/api/planningV2.types";

vi.mock("./missionDispatch.api", async (orig) => ({
  ...(await orig<typeof import("./missionDispatch.api")>()),
  fetchDispatchCandidates: vi.fn(),
}));

import * as dispatchApi from "./missionDispatch.api";
import MissionDispatchFields from "./MissionDispatchFields";

function candidate(o: Partial<CandidateEligibility>): CandidateEligibility {
  return {
    id: 1, name: "Claire Dubois", email: "c@x.be", eligible: true, selectable: true,
    affiliated: true, pickerGroup: "AVAILABLE", allowedActions: ["ASSIGN"],
    reasons: [], unavailability: null, conflict: null, ...o,
  };
}

function renderWith(candidates: CandidateEligibility[], instrumentistId: number) {
  vi.mocked(dispatchApi.fetchDispatchCandidates).mockResolvedValue(candidates);
  const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });
  render(
    <QueryClientProvider client={client}>
      <MissionDispatchFields
        value={{ mode: "DIRECT", instrumentistId }}
        onChange={vi.fn()}
        slot={{ siteId: 3, startAt: "2026-11-20T13:00:00+01:00", endAt: "2026-11-20T18:00:00+01:00", missionId: 1134 }}
      />
    </QueryClientProvider>,
  );
}

// D-196 — « Attribuer directement » : the exceptional correction is said before « Attribuer ».
describe("MissionDispatchFields — correction administrative (D-196)", () => {
  beforeEach(() => vi.clearAllMocks());

  it("warns explicitly once a server-allowed administrative correction is chosen", async () => {
    renderWith([candidate({ id: 18, name: "Nora Externe", affiliated: false, pickerGroup: "NOT_AFFILIATED", allowedActions: ["ASSIGN_ADMINISTRATIVE_CORRECTION"] })], 18);
    expect(await screen.findByTestId("dispatch-admin-correction")).toHaveTextContent(/exceptionnelle/);
  });

  it("says nothing for an ordinary assignment", async () => {
    renderWith([candidate({ id: 1 })], 1);
    await waitFor(() => expect(dispatchApi.fetchDispatchCandidates).toHaveBeenCalled());
    expect(screen.queryByTestId("dispatch-admin-correction")).not.toBeInTheDocument();
  });
});

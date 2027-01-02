import { beforeEach, describe, expect, it, vi } from "vitest";
import { render, screen } from "@testing-library/react";
import userEvent from "@testing-library/user-event";
import { QueryClient, QueryClientProvider } from "@tanstack/react-query";

vi.mock("../api/planningV2.api", async (orig) => ({ ...(await orig<typeof import("../api/planningV2.api")>()), getPreassignmentCandidates: vi.fn(), offerPreassignment: vi.fn() }));
import * as api from "../api/planningV2.api";
import type { FreeSchedulePostV2 } from "../api/planningV2.types";
import { PreassignmentOfferDialog } from "./PreassignmentOfferDialog";

const date = (occurrenceId: number, day: string, reason: string | null = null) => ({ occurrenceId, date: day, selectable: reason === null, reason });

beforeEach(() => {
  vi.clearAllMocks();
  vi.mocked(api.getPreassignmentCandidates).mockResolvedValue({
    dates: [date(1, "2027-02-03"), date(2, "2027-02-10"), date(3, "2027-02-17"), date(4, "2027-02-24", "déjà réservée")],
    candidates: [
      { id: 7, name: "Anne L.", eligibleCount: 2, total: 3, dates: [date(1, "2027-02-03"), date(2, "2027-02-10"), date(3, "2027-02-17", "Absence")] },
      { id: 8, name: "Sara B.", eligibleCount: 0, total: 1, dates: [date(1, "2027-02-03", "Conflit horaire")] },
    ],
  });
});

describe("PreassignmentOfferDialog", () => {
  it("propose les seules dates cochées et possibles, puis montre celles que le serveur a écartées", async () => {
    vi.mocked(api.offerPreassignment).mockResolvedValue({ offered: [], skipped: [{ occurrenceId: 1, date: "2027-02-03", message: "Réservée entre-temps" }] });
    const onClose = vi.fn();
    render(
      <QueryClientProvider client={new QueryClient({ defaultOptions: { queries: { retry: false } } })}>
        <PreassignmentOfferDialog post={{ id: 5, title: "Mercredi – Delta" } as FreeSchedulePostV2} open onClose={onClose} onOffered={vi.fn()} />
      </QueryClientProvider>,
    );
    expect(await screen.findByRole("radio", { name: /Sara B..*Conflit horaire/ })).toBeDisabled();
    expect(screen.getByText(/déjà réservée/)).toBeInTheDocument();
    await userEvent.click(screen.getByRole("radio", { name: /Anne L..*2\/3/ }));
    expect(screen.getByRole("checkbox", { name: /17 février.*Absence/ })).toBeDisabled();
    await userEvent.click(screen.getByRole("checkbox", { name: /10 février/ }));
    await userEvent.dblClick(screen.getByRole("button", { name: "Proposer 1 date" }));
    expect(api.offerPreassignment).toHaveBeenCalledTimes(1);
    expect(api.offerPreassignment).toHaveBeenCalledWith(5, { instrumentistId: 7, occurrenceIds: [1] });
    expect(await screen.findByText(/Réservée entre-temps/)).toBeInTheDocument();
    expect(onClose).not.toHaveBeenCalled();
  });
});

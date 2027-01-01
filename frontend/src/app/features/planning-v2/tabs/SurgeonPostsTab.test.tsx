import { describe, it, expect, vi } from "vitest";
import { render, screen, within } from "@testing-library/react";
import userEvent from "@testing-library/user-event";
import { QueryClient, QueryClientProvider } from "@tanstack/react-query";

import { SurgeonPostsTab } from "./SurgeonPostsTab";
import type { FreeSchedulePostV2, SurgeonSchedulePostV2 } from "../api/planningV2.types";

const surgeonPost: SurgeonSchedulePostV2 = {
  id: 1, surgeon: { id: 5, email: "martin@x.test", name: "Dr Martin" }, site: { id: 1, name: "Delta" }, type: "BLOCK", period: "JOURNEE",
  instrumentist: null, startDate: "2026-01-01", endDate: null, active: true, nextOccurrence: "2026-12-28",
  recurrence: { frequency: "WEEKLY", interval: 1, weekdays: [1], anchorDate: "2026-01-01", monthWeeks: [], weekPattern: "EVERY_WEEK", effectiveWeekPattern: "EVERY_WEEK" },
};
const freePost: FreeSchedulePostV2 = {
  id: 7, title: "Mercredi – Delta", site: { id: 1, name: "Delta" }, type: "BLOCK", period: "JOURNEE",
  startTime: "08:00", endTime: "18:00", startDate: "2026-12-21", endDate: null, status: "ACTIVE",
  recurrence: { frequency: "WEEKLY", interval: 2, weekdays: [3], anchorDate: "2026-12-23", monthWeeks: [], weekPattern: "ALTERNATING", effectiveWeekPattern: "ALTERNATING", referenceDate: "2026-12-23" },
  counters: { available: 6, reserved: 1, withdrawn: 0, nextAvailable: "2026-12-23" },
  horizonEnd: "2027-03-21", createdAt: "2026-12-21T10:00:00+01:00", createdBy: null,
  allowedActions: { edit: true, deactivate: true, reactivate: false },
};

let posts = [surgeonPost];
const reactivateMock = vi.fn((_id: number) => Promise.resolve({}));
const withdrawMock = vi.fn((_id: number) => Promise.resolve({}));
vi.mock("../api/planningV2.api", () => ({
  getSurgeonPosts: () => Promise.resolve({ items: posts }),
  getFreePosts: () => Promise.resolve({ items: [freePost], horizonEnd: "2027-03-21" }),
  getFreePostOccurrences: () => Promise.resolve({ items: [
    { id: 100, occurrenceDate: "2026-12-23", period: "JOURNEE", startTime: "08:00", endTime: "18:00", status: "AVAILABLE", withdrawnReason: null, reservedBy: null, reservedAt: null, mission: null, allowedActions: { withdraw: true, restore: false, reschedule: true } },
    { id: 101, occurrenceDate: "2027-01-06", period: "JOURNEE", startTime: "08:00", endTime: "18:00", status: "CLAIMED", withdrawnReason: null, reservedBy: { id: 9, name: "Dr Lambert" }, reservedAt: null, mission: { id: 3, status: "OPEN" }, allowedActions: { withdraw: false, restore: false, reschedule: false } },
  ] }),
  withdrawFreePostOccurrence: (id: number) => withdrawMock(id),
  restoreFreePostOccurrence: vi.fn(), rescheduleFreePostOccurrence: vi.fn(),
  deactivateFreePost: vi.fn(), reactivateFreePost: vi.fn(), createFreePost: vi.fn(), updateFreePost: vi.fn(), previewFreePost: vi.fn(),
  createSurgeonPost: vi.fn(), updateSurgeonPost: vi.fn(), deactivateSurgeonPost: vi.fn(), reactivateSurgeonPost: (id: number) => reactivateMock(id),
  getShiftPeriods: () => Promise.resolve({ items: [] }), previewSurgeonPostRecurrence: vi.fn(),
  getPostExceptions: () => Promise.resolve({ items: [] }),
  extractErrorV2: () => "Erreur",
}));
vi.mock("../../sites/api/sites.api", () => ({ fetchSites: () => Promise.resolve([{ id: 1, name: "Delta" }]) }));
vi.mock("../../manager-surgeons/api/surgeons.api", () => ({ getSurgeons: () => Promise.resolve({ items: [{ id: 5, displayName: "Dr Martin" }] }) }));
vi.mock("../../manager-instrumentists/api/instrumentists.api", () => ({ getInstrumentists: () => Promise.resolve({ items: [] }) }));
vi.mock("../../../ui/toast/useToast", () => ({ useToast: () => ({ success: vi.fn(), error: vi.fn(), info: vi.fn(), warning: vi.fn() }) }));

function renderTab() {
  const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });
  return render(<QueryClientProvider client={client}><SurgeonPostsTab /></QueryClientProvider>);
}

describe("SurgeonPostsTab — D-194 accordéons Chirurgiens / Postes libres", () => {
  it("les deux accordéons sont exclusifs et un poste libre s'affiche avec ses dates et les actions permises", async () => {
    const user = userEvent.setup();
    renderTab();

    // Default: « Chirurgiens » open, behaviour unchanged.
    expect((await screen.findAllByText("Dr Martin")).length).toBeGreaterThan(0);
    const surgeonsHeader = screen.getByRole("button", { name: /Chirurgiens · 1/ });
    const freeHeader = screen.getByRole("button", { name: /Postes libres · 1/ });
    expect(surgeonsHeader).toHaveAttribute("aria-expanded", "true");
    expect(freeHeader).toHaveAttribute("aria-expanded", "false");
    expect(screen.queryByTestId("free-post-item-7")).not.toBeInTheDocument();

    await user.click(freeHeader);
    expect(freeHeader).toHaveAttribute("aria-expanded", "true");
    expect(surgeonsHeader).toHaveAttribute("aria-expanded", "false");
    expect(screen.queryByPlaceholderText("Rechercher…")).not.toBeInTheDocument();
    expect(screen.getByTestId("free-post-item-7")).toHaveTextContent("6 disponibles · 1 réservée");
    expect(screen.getByRole("button", { name: /Ajouter un poste libre/ })).toBeInTheDocument();

    // Detail: the reserved date offers no action (server allowedActions), the available one can be withdrawn.
    const reserved = await screen.findByTestId("free-post-occurrence-2027-01-06");
    expect(reserved).toHaveTextContent("Réservée · Dr Lambert");
    expect(within(reserved).queryByRole("button")).not.toBeInTheDocument();

    const available = screen.getByTestId("free-post-occurrence-2026-12-23");
    await user.click(within(available).getByRole("button", { name: "Retirer" }));
    await user.click(await screen.findByRole("button", { name: "Retirer la date" }));
    expect(withdrawMock).toHaveBeenCalledWith(100);
  }, 20000);

  it("un poste désactivé reste accessible et peut être réactivé, même si c'est le seul du chirurgien", async () => {
    posts = [{ ...surgeonPost, active: false }];
    const user = userEvent.setup();
    renderTab();
    await user.click(await screen.findByRole("button", { name: "Afficher les postes désactivés (1)" }));
    expect((await screen.findAllByText("Dr Martin")).length).toBeGreaterThan(0);
    const chip = await screen.findByText("Désactivé");
    await user.click(within(chip.closest(".MuiStack-root")!.parentElement as HTMLElement).getByRole("button"));
    await user.click(await screen.findByRole("menuitem", { name: "Réactiver" }));
    expect(reactivateMock).toHaveBeenCalledWith(1);
    posts = [surgeonPost];
  }, 20000);
});

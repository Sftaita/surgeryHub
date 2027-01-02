import { beforeEach, describe, expect, it, vi } from "vitest";
import { render, screen, within } from "@testing-library/react";
import userEvent from "@testing-library/user-event";
import { QueryClient, QueryClientProvider } from "@tanstack/react-query";
import { MemoryRouter } from "react-router-dom";

const toast = { success: vi.fn(), error: vi.fn(), warning: vi.fn() };
vi.mock("../../ui/toast/useToast", () => ({ useToast: () => toast }));
vi.mock("./preassignments.api", async (orig) => ({
  ...(await orig<typeof import("./preassignments.api")>()),
  fetchMyPreassignments: vi.fn(), answerPreassignments: vi.fn(), withdrawPreassignment: vi.fn(),
}));

import * as api from "./preassignments.api";
import type { MyPreassignment } from "./preassignments.api";
import PreassignmentsPage from "../../pages/instrumentist/PreassignmentsPage";

const make = (over: Partial<MyPreassignment>): MyPreassignment => ({
  id: 1, offerRef: "a", status: "PENDING", title: "Mercredi – Delta", site: { id: 1, name: "Delta" }, date: "2027-02-03", startTime: "08:00", endTime: "13:00",
  respondBy: "2027-01-10T12:00:00+01:00", releaseOn: "2027-01-20", withdrawUntil: "2027-01-20", missionId: null, allowedActions: { answer: true, withdraw: false }, ...over,
});
const show = (items: MyPreassignment[]) => {
  vi.mocked(api.fetchMyPreassignments).mockResolvedValue(items);
  render(<MemoryRouter><QueryClientProvider client={new QueryClient({ defaultOptions: { queries: { retry: false } } })}><PreassignmentsPage /></QueryClientProvider></MemoryRouter>);
};

beforeEach(() => vi.clearAllMocks());

describe("Préaffectations de l'instrumentiste", () => {
  it("accepte une partie des dates et montre la raison de celle qui n'est plus possible", async () => {
    vi.mocked(api.answerPreassignments).mockImplementation(async () => {
      vi.mocked(api.fetchMyPreassignments).mockResolvedValue([make({ id: 2, date: "2027-02-10" })]);
      await new Promise((r) => setTimeout(r, 80));
      return { done: [1], rejected: [{ id: 3, message: "Cette date ne vous est plus proposée." }] };
    });
    show([make({}), make({ id: 2, date: "2027-02-10" }), make({ id: 3, date: "2027-02-17" })]);
    await userEvent.click(await screen.findByRole("checkbox", { name: /10 février/ }));
    await userEvent.dblClick(screen.getByRole("button", { name: "Accepter (2)" }));
    expect(api.answerPreassignments).toHaveBeenCalledTimes(1);
    expect(api.answerPreassignments).toHaveBeenCalledWith([1, 3], true);
    expect(await screen.findByText(/17 février.*Cette date ne vous est plus proposée/)).toBeInTheDocument();
    // The dates left are checked again: they can still be answered.
    expect(await screen.findByRole("button", { name: "Tout refuser" })).toBeEnabled();
  });

  it("une carte par proposition, refusée en entier", async () => {
    vi.mocked(api.answerPreassignments).mockResolvedValue({ done: [2], rejected: [] });
    show([make({}), make({ id: 2, offerRef: "b", date: "2027-02-10" })]);
    const cards = await screen.findAllByTestId("preassignment-offer");
    expect(cards).toHaveLength(2);
    await userEvent.click(within(cards[1]).getByRole("button", { name: "Tout refuser" }));
    expect(api.answerPreassignments).toHaveBeenCalledWith([2], false);
  });

  it("date acceptée : en attente d'un chirurgien, désistement après confirmation seulement s'il est permis", async () => {
    vi.mocked(api.withdrawPreassignment).mockImplementation(() => new Promise((r) => setTimeout(r, 80)));
    show([make({ status: "ACCEPTED", allowedActions: { answer: false, withdraw: true } }), make({ id: 2, date: "2027-01-06", status: "ACCEPTED", allowedActions: { answer: false, withdraw: false } })]);
    expect(await screen.findAllByText(/En attente d'un chirurgien/)).toHaveLength(2);
    await userEvent.click(screen.getByRole("button", { name: "Me désister" }));
    expect(api.withdrawPreassignment).not.toHaveBeenCalled();
    await userEvent.dblClick(within(screen.getByRole("dialog")).getByRole("button", { name: "Me désister" }));
    expect(api.withdrawPreassignment).toHaveBeenCalledTimes(1);
    expect(api.withdrawPreassignment).toHaveBeenCalledWith(1);
  });

  it("date réservée : rappelle que la réservation du chirurgien est conservée", async () => {
    show([make({ status: "CONVERTED", missionId: 9, allowedActions: { answer: false, withdraw: true } })]);
    await userEvent.click(await screen.findByRole("button", { name: "Me désister" }));
    expect(screen.getByText(/sa réservation est conservée/)).toBeInTheDocument();
  });
});

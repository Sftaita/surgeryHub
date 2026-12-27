import { describe, it, expect, vi, beforeEach } from "vitest";
import { render, screen, waitFor, within } from "@testing-library/react";
import userEvent from "@testing-library/user-event";
import { QueryClient, QueryClientProvider } from "@tanstack/react-query";

import { AvailableRoomsTab } from "./AvailableRoomsTab";
import { ToastProvider } from "../../../ui/toast/ToastProvider";
import type { ReleasedRoomSlotV2 } from "../api/planningV2.types";

const getRoomsMock = vi.fn();
const getRequestsMock = vi.fn();
const acceptMock = vi.fn();
const refuseMock = vi.fn();
const cancelReservationMock = vi.fn();
vi.mock("../api/planningV2.api", () => ({
  getAvailableRoomsForManager: (...args: unknown[]) => getRoomsMock(...args),
  getAbsenceCommunicationSettings: () => Promise.resolve({ items: [] }),
  getRoomCancellationRequests: (...args: unknown[]) => getRequestsMock(...args),
  acceptRoomCancellation: (...args: unknown[]) => acceptMock(...args),
  refuseRoomCancellation: (...args: unknown[]) => refuseMock(...args),
  cancelRoomReservation: (...args: unknown[]) => cancelReservationMock(...args),
}));
vi.mock("../../manager-surgeons/api/surgeons.api", () => ({
  getSurgeons: () => Promise.resolve({ items: [] }),
}));

const historyMock = vi.fn();
const liftMock = vi.fn();
vi.mock("../../room-takeover/roomTakeover.api", () => ({
  getReleasedRoomHistory: (...args: unknown[]) => historyMock(...args),
  liftMissionPriority: (...args: unknown[]) => liftMock(...args),
}));

function slot(overrides: Partial<ReleasedRoomSlotV2> = {}): ReleasedRoomSlotV2 {
  return {
    id: 14,
    site: { id: 1, name: "CHIREC - Hôpital Delta" },
    occurrenceDate: "2026-11-04",
    period: "JOURNEE",
    startTime: "07:45",
    endTime: "18:00",
    surgeon: { id: 8, name: "Dr Alain Martin" },
    status: "CLAIMED",
    createdAt: "2026-09-07T10:03:21+00:00",
    claimedBy: { id: 15, name: "Dr Bruno Lambert" },
    claimedAt: "2026-10-30T09:00:00+00:00",
    claimedByMe: false,
    takeoverMission: { id: 1300, status: "OPEN", instrumentist: null },
    allowedActions: { takeOver: false, release: true },
    operational: {
      state: "PRIORITY_PENDING",
      priority: {
        publicationId: 99,
        instrumentist: { id: 18, name: "Marie Dupont" },
        offeredAt: "2026-10-30T09:00:00+00:00",
        expiresAt: "2026-11-01T09:00:00+00:00",
        startsBeforeExpiry: false,
      },
      nextAutomaticAction: { type: "PRIORITY_EXPIRY", at: "2026-11-01T09:00:00+00:00" },
    },
    ...overrides,
  };
}

function renderTab() {
  const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });
  return render(
    <QueryClientProvider client={client}>
      <ToastProvider>
        <AvailableRoomsTab />
      </ToastProvider>
    </QueryClientProvider>,
  );
}

beforeEach(() => {
  getRoomsMock.mockReset();
  getRequestsMock.mockReset();
  getRequestsMock.mockResolvedValue({ items: [] });
  acceptMock.mockReset();
  refuseMock.mockReset();
  cancelReservationMock.mockReset();
  historyMock.mockReset();
  liftMock.mockReset();
});

describe("AvailableRoomsTab — D-177", () => {
  it("affiche la proposition prioritaire avec destinataire et échéance", async () => {
    getRoomsMock.mockResolvedValue({ items: [slot()], page: 1, limit: 25, total: 1 });
    renderTab();

    expect(await screen.findByTestId("room-operational-state")).toHaveTextContent("Proposition prioritaire en attente");
    expect(screen.getByText(/Marie Dupont · jusqu'au/)).toBeInTheDocument();
    expect(screen.queryByTestId("room-priority-imminent")).not.toBeInTheDocument();
  });

  it("alerte quand l'intervention commence avant l'échéance, et lève la priorité avec justification", async () => {
    const imminent = slot();
    imminent.operational!.priority!.startsBeforeExpiry = true;
    getRoomsMock.mockResolvedValue({ items: [imminent], page: 1, limit: 25, total: 1 });
    liftMock.mockResolvedValue(undefined);
    const user = userEvent.setup();
    renderTab();

    expect(await screen.findByTestId("room-priority-imminent")).toBeInTheDocument();
    await user.click(screen.getByTestId("lift-priority-14"));
    const dialog = await screen.findByRole("dialog");
    const confirm = within(dialog).getByRole("button", { name: "Lever et ouvrir le pool" });
    expect(confirm).toBeDisabled();
    await user.type(within(dialog).getByTestId("lift-priority-justification"), "Intervention demain");
    await user.click(confirm);

    await waitFor(() => expect(liftMock).toHaveBeenCalledWith(1300, "Intervention demain"));
  });

  it("ouvre l'historique chronologique du créneau avec la prochaine action automatique", async () => {
    getRoomsMock.mockResolvedValue({ items: [slot()], page: 1, limit: 25, total: 1 });
    historyMock.mockResolvedValue({
      slotId: 14,
      current: slot().operational,
      events: [
        { key: "absence-64", at: "2026-09-06T15:20:24+00:00", type: "ABSENCE_DECLARED", actor: { id: 8, name: "Alain Martin", system: false }, missionId: null, details: { surgeonName: "Dr Alain Martin", dateStart: "2026-10-31", dateEnd: "2026-11-08", reason: "Congé" } },
        { key: "audit-2", at: "2026-10-30T09:00:00+00:00", type: "ROOM_TAKEOVER_PRIORITY_OFFERED", actor: { id: 7, name: "Manon Leroy", system: false }, missionId: 1300, details: { instrumentistName: "Marie Dupont", expiresAt: "2026-11-01T09:00:00+00:00" } },
      ],
    });
    const user = userEvent.setup();
    renderTab();

    await user.click(await screen.findByTestId("room-history-14"));
    const events = await screen.findByTestId("room-history-events");
    expect(within(events).getByText("Absence de Dr Alain Martin")).toBeInTheDocument();
    expect(within(events).getByText("Proposition prioritaire à Marie Dupont")).toBeInTheDocument();
    expect(screen.getByText(/Prochaine action automatique/)).toBeInTheDocument();
    expect(historyMock).toHaveBeenCalledWith(14);
  });
});

describe("AvailableRoomsTab — D-194 origine", () => {
  it("distingue une salle libérée par un chirurgien d'une date de poste libre", async () => {
    getRoomsMock.mockResolvedValue({
      items: [
        slot({ id: 1, status: "AVAILABLE", operational: undefined, takeoverMission: null, claimedBy: null, source: "ABSENCE_RELEASE", freePost: null }),
        slot({ id: 2, status: "AVAILABLE", operational: undefined, takeoverMission: null, claimedBy: null, surgeon: null, source: "FREE_POST", freePost: { id: 7, title: "Mercredi – Delta" } }),
      ],
      page: 1, limit: 25, total: 2,
    });
    renderTab();

    expect(await screen.findByText("Poste libre — Mercredi – Delta")).toBeInTheDocument();
    expect(screen.getByText("Libérée par Dr Alain Martin")).toBeInTheDocument();
    expect(screen.getByText("Origine")).toBeInTheDocument();
  });
});

describe("AvailableRoomsTab — D-194 Batch 03 (D-2 réservation ferme)", () => {
  const freePostClaimed = (overrides: Partial<ReleasedRoomSlotV2> = {}) => slot({
    id: 30, surgeon: null, source: "FREE_POST", freePost: { id: 7, title: "Mercredi – Delta" }, operational: undefined,
    takeoverMission: { id: 1400, status: "OPEN", instrumentist: { id: 18, name: "Marie Dupont" } },
    allowedActions: { takeOver: false, release: false, requestCancellation: false, cancelReservation: true },
    ...overrides,
  });

  function request(overrides = {}) {
    return {
      id: 5, status: "PENDING", reason: "Congrès", requestedBy: { id: 15, name: "Dr Bruno Lambert" }, createdAt: "2026-10-30T09:00:00+00:00",
      decidedBy: null, decidedAt: null, decisionComment: null, reopenRoom: null,
      room: { id: 30, status: "CLAIMED", occurrenceDate: "2026-11-04", startTime: "08:00", endTime: "13:00", site: { id: 1, name: "CHIREC - Hôpital Delta" }, freePost: { id: 7, title: "Mercredi – Delta" } },
      mission: { id: 1400, status: "OPEN", instrumentist: { id: 18, name: "Marie Dupont" } },
      allowedActions: { decide: true },
      ...overrides,
    };
  }

  it("affiche « Réservée par » et propose l'annulation manager seulement si le serveur la permet", async () => {
    getRoomsMock.mockResolvedValue({ items: [freePostClaimed(), freePostClaimed({ id: 31, allowedActions: { takeOver: false, release: false, cancelReservation: false } })], page: 1, limit: 25, total: 2 });
    renderTab();

    expect(await screen.findAllByText(/Réservée par Dr Bruno Lambert/)).toHaveLength(2);
    expect(screen.getByTestId("cancel-reservation-30")).toBeInTheDocument();
    expect(screen.queryByTestId("cancel-reservation-31")).not.toBeInTheDocument();
  });

  it("annulation directe : motif et sort de la salle obligatoires", async () => {
    getRoomsMock.mockResolvedValue({ items: [freePostClaimed()], page: 1, limit: 25, total: 1 });
    cancelReservationMock.mockResolvedValue(freePostClaimed({ status: "WITHDRAWN" }));
    const user = userEvent.setup();
    renderTab();

    await user.click(await screen.findByTestId("cancel-reservation-30"));
    const dialog = await screen.findByRole("dialog");
    expect(within(dialog).getByText(/Marie Dupont en sera informé/)).toBeInTheDocument();
    const confirm = within(dialog).getByRole("button", { name: "Annuler la réservation" });
    expect(confirm).toBeDisabled();
    await user.type(within(dialog).getByLabelText(/Motif/), "Salle fermée");
    expect(confirm).toBeDisabled();
    await user.click(within(dialog).getByLabelText(/Retirer cette date/));
    expect(confirm).toBeEnabled();
    await user.click(confirm);
    await waitFor(() => expect(cancelReservationMock).toHaveBeenCalledWith(30, "Salle fermée", false));
  });

  it("liste les demandes en attente ; accepter exige le choix du sort de la salle ; refuser garde la réservation", async () => {
    getRoomsMock.mockResolvedValue({ items: [freePostClaimed({ cancellationRequest: request() as never })], page: 1, limit: 25, total: 1 });
    getRequestsMock.mockResolvedValue({ items: [request()] });
    acceptMock.mockResolvedValue(request({ status: "ACCEPTED" }));
    refuseMock.mockResolvedValue(request({ status: "REFUSED" }));
    const user = userEvent.setup();
    renderTab();

    const panel = await screen.findByTestId("room-cancellation-requests");
    expect(within(panel).getByText(/Motif : Congrès/)).toBeInTheDocument();
    expect(screen.getByText("Annulation demandée — en attente de décision")).toBeInTheDocument();
    expect(getRequestsMock).toHaveBeenCalledWith("PENDING");

    await user.click(within(panel).getByRole("button", { name: "Accepter" }));
    let dialog = await screen.findByRole("dialog");
    const acceptBtn = within(dialog).getByRole("button", { name: "Accepter et annuler" });
    expect(acceptBtn).toBeDisabled();
    await user.click(within(dialog).getByLabelText(/Remettre la salle à disposition/));
    await user.click(acceptBtn);
    await waitFor(() => expect(acceptMock).toHaveBeenCalledWith(5, true, ""));
    await waitFor(() => expect(screen.queryByRole("dialog")).not.toBeInTheDocument());

    await user.click(within(await screen.findByTestId("room-cancellation-requests")).getByRole("button", { name: "Refuser" }));
    dialog = await screen.findByRole("dialog");
    await user.type(within(dialog).getByLabelText(/Commentaire/), "Maintenu");
    await user.click(within(dialog).getByRole("button", { name: "Refuser la demande" }));
    await waitFor(() => expect(refuseMock).toHaveBeenCalledWith(5, "Maintenu"));
  });

  it("filtre par origine côté serveur", async () => {
    getRoomsMock.mockResolvedValue({ items: [], page: 1, limit: 25, total: 0 });
    const user = userEvent.setup();
    renderTab();

    await screen.findByText(/Aucune salle disponible/);
    await user.click(screen.getByRole("combobox", { name: "Origine" }));
    await user.click(await screen.findByRole("option", { name: "Postes libres" }));
    await waitFor(() => expect(getRoomsMock).toHaveBeenLastCalledWith(expect.objectContaining({ source: "FREE_POST" })));
  });
});

import { describe, it, expect, vi, beforeEach } from "vitest";
import { render, screen, waitFor, within } from "@testing-library/react";
import userEvent from "@testing-library/user-event";
import { QueryClient, QueryClientProvider, onlineManager } from "@tanstack/react-query";

import { FIRM_RESERVATION_WARNING, ReleasedRoomCard } from "./ReleasedRoomCard";
import type { ReleasedRoomSlotV2 } from "../planning-v2/api/planningV2.types";
import { ToastProvider } from "../../ui/toast/ToastProvider";

const takeOverMock = vi.fn();
const releaseMock = vi.fn();
const requestCancellationMock = vi.fn();
vi.mock("../planning-v2/api/planningV2.api", () => ({
  takeOverReleasedRoom: (...a: unknown[]) => takeOverMock(...a),
  releaseReleasedRoom: (...a: unknown[]) => releaseMock(...a),
  requestRoomCancellation: (...a: unknown[]) => requestCancellationMock(...a),
}));
vi.mock("../missions/dispatch/missionDispatch.api", () => ({ invalidateOperationalPlanning: () => Promise.resolve() }));

function slot(overrides: Partial<ReleasedRoomSlotV2> = {}): ReleasedRoomSlotV2 {
  return {
    id: 40,
    site: { id: 1, name: "CHIREC - Hôpital Delta" },
    occurrenceDate: "2026-11-04",
    period: "MATIN",
    startTime: "08:00",
    endTime: "13:00",
    surgeon: null,
    status: "AVAILABLE",
    createdAt: "2026-10-01T10:00:00+00:00",
    claimedBy: null,
    claimedAt: null,
    claimedByMe: false,
    takeoverMission: null,
    allowedActions: { takeOver: true, release: false, requestCancellation: false, cancelReservation: false },
    source: "FREE_POST",
    freePost: { id: 7, title: "Mercredi – Delta" },
    cancellationRequest: null,
    ...overrides,
  };
}

function renderCard(s: ReleasedRoomSlotV2) {
  const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });
  return render(
    <QueryClientProvider client={client}>
      <ToastProvider>
        <ReleasedRoomCard slot={s} />
      </ToastProvider>
    </QueryClientProvider>,
  );
}

const claimed = (overrides: Partial<ReleasedRoomSlotV2> = {}) => slot({
  status: "CLAIMED", claimedByMe: true, claimedBy: { id: 15, name: "Dr Bruno Lambert" }, claimedAt: "2026-10-30T09:00:00+00:00",
  takeoverMission: { id: 1400, status: "OPEN", instrumentist: null },
  allowedActions: { takeOver: false, release: false, requestCancellation: true, cancelReservation: false },
  ...overrides,
});

beforeEach(() => {
  takeOverMock.mockReset();
  releaseMock.mockReset();
  requestCancellationMock.mockReset();
});

describe("ReleasedRoomCard — D-194 poste libre", () => {
  it("présente le poste libre (jamais « absent ») et affiche l'avertissement d'engagement ferme avant de réserver", async () => {
    takeOverMock.mockResolvedValue(claimed());
    const user = userEvent.setup();
    renderCard(slot());

    expect(screen.getByText("Poste libre — Mercredi – Delta")).toBeInTheDocument();
    expect(screen.queryByText(/absent/)).not.toBeInTheDocument();
    await user.click(screen.getByRole("button", { name: "Réserver cette salle" }));
    const dialog = await screen.findByRole("dialog");
    expect(within(dialog).getByTestId("firm-reservation-warning")).toHaveTextContent(FIRM_RESERVATION_WARNING);
    expect(within(dialog).queryByText(/48/)).not.toBeInTheDocument();
    expect(takeOverMock).not.toHaveBeenCalled();
    await user.click(within(dialog).getByRole("button", { name: "Confirmer la réservation" }));
    await waitFor(() => expect(takeOverMock).toHaveBeenCalledWith(40, { firmCommitmentAcknowledged: true }));
  });

  it("recette O-3 — hors ligne, la réservation échoue tout de suite avec un message et ne part jamais au retour du réseau", async () => {
    const onLine = vi.spyOn(window.navigator, "onLine", "get").mockReturnValue(false);
    onlineManager.setOnline(false);
    takeOverMock.mockRejectedValue(Object.assign(new Error("Network Error"), { code: "ERR_NETWORK" }));
    try {
      const user = userEvent.setup();
      renderCard(slot());
      await user.click(screen.getByRole("button", { name: "Réserver cette salle" }));
      await user.click(within(await screen.findByRole("dialog")).getByRole("button", { name: "Confirmer la réservation" }));

      expect(await screen.findByText("Vous êtes hors ligne : la réservation n'a pas été envoyée. Réessayez une fois la connexion rétablie.")).toBeInTheDocument();
      await waitFor(() => expect(screen.queryByRole("dialog")).not.toBeInTheDocument());
      expect(takeOverMock).toHaveBeenCalledTimes(1);

      onLine.mockReturnValue(true);
      onlineManager.setOnline(true);
      await new Promise((r) => setTimeout(r, 50));
      expect(takeOverMock).toHaveBeenCalledTimes(1);
    } finally {
      onLine.mockRestore();
      onlineManager.setOnline(true);
    }
  });

  it("le texte d'avertissement est exactement celui validé (D-2)", () => {
    expect(FIRM_RESERVATION_WARNING).toBe(
      "La réservation de cette salle constitue un engagement ferme. Toute annulation ultérieure devra être soumise à l'approbation d'un manager.",
    );
  });

  it("réservée : aucune libération directe ; la demande d'annulation exige un motif", async () => {
    requestCancellationMock.mockResolvedValue(claimed());
    const user = userEvent.setup();
    renderCard(claimed());

    expect(screen.getByText("Vous avez réservé cette salle")).toBeInTheDocument();
    expect(screen.queryByRole("button", { name: /Libérer/ })).not.toBeInTheDocument();
    await user.click(screen.getByRole("button", { name: "Demander l'annulation" }));
    const dialog = await screen.findByRole("dialog");
    const send = within(dialog).getByRole("button", { name: "Envoyer la demande" });
    expect(send).toBeDisabled();
    await user.type(within(dialog).getByLabelText(/Motif/), "   ");
    expect(send).toBeDisabled();
    await user.type(within(dialog).getByLabelText(/Motif/), "Congrès");
    await user.click(send);
    await waitFor(() => expect(requestCancellationMock).toHaveBeenCalledWith(40, "Congrès"));
  });

  it("demande en attente : état affiché, plus de bouton tant que le serveur ne le permet pas", () => {
    renderCard(claimed({
      allowedActions: { takeOver: false, release: false, requestCancellation: false, cancelReservation: false },
      cancellationRequest: {
        id: 5, status: "PENDING", reason: "Congrès", requestedBy: { id: 15, name: "Dr Bruno Lambert" }, createdAt: "2026-10-30T09:00:00+00:00",
        decidedBy: null, decidedAt: null, decisionComment: null, reopenRoom: null,
      },
    }));

    expect(screen.getByTestId("released-room-cancellation-pending-40")).toHaveTextContent("Annulation demandée");
    expect(screen.queryByRole("button", { name: "Demander l'annulation" })).not.toBeInTheDocument();
  });

  it("demande refusée : le refus et son commentaire sont affichés", () => {
    renderCard(claimed({
      cancellationRequest: {
        id: 5, status: "REFUSED", reason: "Congrès", requestedBy: { id: 15, name: "Dr Bruno Lambert" }, createdAt: "2026-10-30T09:00:00+00:00",
        decidedBy: { id: 3, name: "Manon Leroy" }, decidedAt: "2026-10-31T09:00:00+00:00", decisionComment: "Planning complet", reopenRoom: null,
      },
    }));

    expect(screen.getByTestId("released-room-cancellation-refused-40")).toHaveTextContent("refusée : Planning complet");
  });

  it("une salle libérée par absence garde le parcours D-124", () => {
    renderCard(slot({ source: "ABSENCE_RELEASE", freePost: null, surgeon: { id: 8, name: "Dr Alain Martin" } }));
    expect(screen.getByText("Dr Alain Martin absent")).toBeInTheDocument();
    expect(screen.getByRole("button", { name: "Reprendre cette salle" })).toBeInTheDocument();
  });
});

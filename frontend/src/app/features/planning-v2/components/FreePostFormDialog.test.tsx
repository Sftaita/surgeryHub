import { describe, it, expect, vi, beforeEach } from "vitest";
import { render, screen, waitFor, within } from "@testing-library/react";
import userEvent from "@testing-library/user-event";
import { QueryClient, QueryClientProvider } from "@tanstack/react-query";

import { FreePostFormDialog } from "./FreePostFormDialog";
import type { Site } from "../../sites/api/sites.api";
import type { FreePostPreviewV2, FreeSchedulePostV2 } from "../api/planningV2.types";

const sites: Site[] = [{ id: 1, name: "Delta" }];

const getShiftPeriodsMock = vi.fn((_siteId: number) => Promise.resolve({
  items: ["MATIN", "JOURNEE"].map((period, i) => ({ id: i + 1, site: { id: 1, name: "Delta" }, period, startTime: "08:00", endTime: "18:00", active: true })),
}));
const previewMock = vi.fn((_input: unknown): Promise<FreePostPreviewV2> => Promise.resolve(preview()));

vi.mock("../api/planningV2.api", () => ({
  getShiftPeriods: (siteId: number) => getShiftPeriodsMock(siteId),
  previewFreePost: (input: unknown) => previewMock(input),
  extractErrorV2: (err: { message?: string }) => err?.message ?? "Erreur",
}));

function preview(overrides: Partial<FreePostPreviewV2> = {}): FreePostPreviewV2 {
  return {
    occurrences: ["2026-12-28", "2027-01-04"],
    horizonEnd: "2027-03-21",
    occurrencesInHorizon: 13,
    referenceDate: null,
    suggestedTitle: "Lundi – Delta",
    defaultHours: { startTime: "08:00", endTime: "18:00" },
    impact: null,
    ...overrides,
  };
}

function freePost(): FreeSchedulePostV2 {
  return {
    id: 7, title: "Mercredi – Delta", site: { id: 1, name: "Delta" }, type: "BLOCK", period: "JOURNEE",
    startTime: "08:00", endTime: "18:00", startDate: "2026-12-21", endDate: null, status: "ACTIVE",
    recurrence: { frequency: "WEEKLY", interval: 2, weekdays: [3], anchorDate: "2026-12-23", monthWeeks: [], weekPattern: "ALTERNATING", effectiveWeekPattern: "ALTERNATING", referenceDate: "2026-12-23" },
    counters: { available: 7, reserved: 1, withdrawn: 0, nextAvailable: "2026-12-23" },
    horizonEnd: "2027-03-21", createdAt: "2026-12-21T10:00:00+01:00", createdBy: null,
    allowedActions: { edit: true, deactivate: true, reactivate: false },
  };
}

function renderDialog(editingPost: FreeSchedulePostV2 | null = null) {
  const onSubmit = vi.fn();
  const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });
  render(
    <QueryClientProvider client={client}>
      <FreePostFormDialog open onClose={() => {}} onSubmit={onSubmit} submitting={false} sites={sites} editingPost={editingPost} />
    </QueryClientProvider>,
  );
  return { onSubmit };
}

beforeEach(() => {
  previewMock.mockClear();
  previewMock.mockImplementation(() => Promise.resolve(preview()));
});

describe("FreePostFormDialog — D-194", () => {
  it("crée un poste sans chirurgien : titre proposé et horaires du site viennent du serveur", async () => {
    const user = userEvent.setup();
    const { onSubmit } = renderDialog();

    expect(screen.queryByText("Chirurgien")).not.toBeInTheDocument();
    const siteLabel = screen.getByText("Site");
    await user.click(within(siteLabel.closest("div")!).getByRole("combobox"));
    await user.click(await screen.findByText("Delta"));

    await waitFor(() => expect(screen.getByLabelText("Titre du poste")).toHaveValue("Lundi – Delta"));
    expect(screen.getByLabelText("Heure de début")).toHaveValue("08:00");
    expect(screen.getByText(/13 dates publiées dans « Salles disponibles »/)).toBeInTheDocument();
    expect(previewMock).toHaveBeenCalledWith(expect.objectContaining({ siteId: 1, period: "JOURNEE" }));

    await user.click(screen.getByRole("button", { name: "Créer le poste libre" }));
    expect(onSubmit).toHaveBeenCalledWith(expect.objectContaining({
      title: "Lundi – Delta", siteId: 1, startTime: "08:00", endTime: "18:00", releaseLeadDays: 14,
      recurrence: expect.objectContaining({ frequency: "WEEKLY", interval: 1, weekdays: [1], weekPattern: "EVERY_WEEK" }),
    }));
    expect(onSubmit.mock.calls[0][0]).not.toHaveProperty("surgeonId");
  }, 15000);

  it("double clic sur « Créer le poste libre » : une seule création (recette D-194, A-01)", async () => {
    const user = userEvent.setup();
    const { onSubmit } = renderDialog();
    const siteLabel = screen.getByText("Site");
    await user.click(within(siteLabel.closest("div")!).getByRole("combobox"));
    await user.click(await screen.findByText("Delta"));
    await waitFor(() => expect(screen.getByLabelText("Titre du poste")).toHaveValue("Lundi – Delta"));

    await user.dblClick(screen.getByRole("button", { name: "Créer le poste libre" }));
    expect(onSubmit).toHaveBeenCalledTimes(1);
  }, 15000);

  it("modifie un poste : site figé, date de référence conservée, et réservations conservées annoncées avant d'enregistrer", async () => {
    previewMock.mockImplementation(() => Promise.resolve(preview({
      referenceDate: "2026-12-23",
      impact: { created: 0, withdrawn: 3, restored: 0, retimed: 0, reservedKept: [{ date: "2027-01-13", reservedBy: "Dr Lambert" }], horizonEnd: "2027-03-21" },
    })));
    const user = userEvent.setup();
    const { onSubmit } = renderDialog(freePost());

    expect(screen.getByText(/Le site d'un poste libre ne change pas/)).toBeInTheDocument();
    expect(screen.getByLabelText("Date de référence de la rotation")).toHaveValue("2026-12-23");
    expect(await screen.findByTestId("free-post-reserved-kept")).toHaveTextContent("Dr Lambert");
    expect(screen.getByTestId("free-post-impact")).toHaveTextContent("3 date(s) non réservée(s) retirée(s)");
    expect(previewMock).toHaveBeenCalledWith(expect.objectContaining({ postId: 7 }));

    await user.click(screen.getByRole("button", { name: "Enregistrer" }));
    expect(onSubmit).toHaveBeenCalledWith(expect.objectContaining({
      title: "Mercredi – Delta",
      recurrence: expect.objectContaining({ interval: 2, anchorDate: "2026-12-23", weekPattern: "ALTERNATING" }),
    }));
  }, 15000);

  it("bloque l'enregistrement quand le serveur refuse la configuration", async () => {
    previewMock.mockImplementation(() => Promise.reject(new Error("La date de référence doit tomber un mercredi.")));
    renderDialog(freePost());

    expect(await screen.findByText("La date de référence doit tomber un mercredi.")).toBeInTheDocument();
    expect(screen.getByRole("button", { name: "Enregistrer" })).toBeDisabled();
  }, 15000);
});

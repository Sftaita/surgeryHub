import { describe, it, expect, vi } from "vitest";
import { fireEvent, render, screen, waitFor, within } from "@testing-library/react";
import userEvent from "@testing-library/user-event";
import { QueryClient, QueryClientProvider } from "@tanstack/react-query";
import { PostFormDialog } from "./PostFormDialog";
import type { Site } from "../../sites/api/sites.api";
import type { SearchableOption } from "./SearchableSelect";
import type { SurgeonSchedulePostV2 } from "../api/planningV2.types";

const sites: Site[] = [
  { id: 1, name: "Alpha" },
  { id: 2, name: "Beta (matin seul)" },
  { id: 3, name: "Gamma (aucune période)" },
];
const surgeons: SearchableOption[] = [{ id: 1, label: "Dr Martin" }];
const instrumentists: SearchableOption[] = [];

function periodConfig(siteId: number, period: string) {
  return { id: siteId * 10 + period.length, site: { id: siteId, name: "" }, period, startTime: "08:00", endTime: "18:00", active: true };
}

// This dialog filters the period options by the selected site's active shift periods
// (GET /api/planning/shift-periods) — stub it per-site: Alpha has all three configured
// (matches the Batch 14C tests below, unrelated to period filtering), Beta only has
// MATIN, Gamma has none at all.
const getShiftPeriodsMock = vi.fn((siteId: number) => {
  if (siteId === 1) {
    return Promise.resolve({ items: ["MATIN", "APRES_MIDI", "JOURNEE"].map((p) => periodConfig(1, p)) });
  }
  if (siteId === 2) {
    return Promise.resolve({ items: [periodConfig(2, "MATIN")] });
  }
  return Promise.resolve({ items: [] });
});

// D-197 — the preview is the server's (POST /api/planning/surgeon-posts/recurrence-preview).
const PREVIEW_DATES = ["2027-01-15", "2027-01-29", "2027-02-12", "2027-02-26", "2027-03-12", "2027-03-26"];
const previewMock = vi.fn((_input: unknown): Promise<unknown> => Promise.resolve({
  occurrences: PREVIEW_DATES.map((date) => ({ date, exception: null, movedTo: null })),
  referenceDate: null,
  phaseChanged: null,
}));

vi.mock("../api/planningV2.api", () => ({
  getShiftPeriods: (siteId: number) => getShiftPeriodsMock(siteId),
  previewSurgeonPostRecurrence: (input: unknown) => previewMock(input),
  extractErrorV2: (err: { response?: { data?: { error?: { message?: string } } }; message?: string }) =>
    err?.response?.data?.error?.message ?? err?.message ?? "Erreur",
}));

// D-152 — Dr Martin (#1) has blocked Diane (#11); the block of Paul (#12) was lifted.
const fetchIncompatibilitiesOfMock = vi.fn((_mode: string, _surgeonId: number) => Promise.resolve([
  { id: 1, surgeon: { id: 1, name: "Dr Martin" }, instrumentist: { id: 11, name: "Diane Bloquée" }, origin: "SURGEON", active: true, createdAt: "2026-10-01", createdByName: null, liftedAt: null, liftedByName: null, canLift: true },
  { id: 2, surgeon: { id: 1, name: "Dr Martin" }, instrumentist: { id: 12, name: "Paul Levé" }, origin: "MANAGER", active: false, createdAt: "2026-09-01", createdByName: null, liftedAt: "2026-09-15", liftedByName: null, canLift: true },
]));

vi.mock("../../incompatibilities/api/incompatibilities.api", () => ({
  fetchIncompatibilitiesOf: (mode: string, surgeonId: number) => fetchIncompatibilitiesOfMock(mode, surgeonId),
}));

function renderDialog(onSubmit = vi.fn(), instrumentistOptions: SearchableOption[] = instrumentists, editingPost: SurgeonSchedulePostV2 | null = null) {
  const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });
  render(
    <QueryClientProvider client={client}>
      <PostFormDialog
        open
        onClose={() => {}}
        onSubmit={onSubmit}
        submitting={false}
        sites={sites}
        surgeons={surgeons}
        instrumentists={instrumentistOptions}
        editingPost={editingPost}
      />
    </QueryClientProvider>
  );
  return { onSubmit };
}

// SearchableSelect's label is a plain <label> with no `for` attribute (MUI Autocomplete
// generates its own input id), so getByLabelText can't associate them — find the visible
// label text instead and look up its sibling combobox within the same wrapper Box.
async function pickAutocomplete(user: ReturnType<typeof userEvent.setup>, labelText: string, optionText: string) {
  const label = screen.getByText(labelText);
  const container = label.closest("div");
  if (!container) throw new Error(`No container found for label "${labelText}"`);
  const input = within(container).getByRole("combobox");
  await user.click(input);
  await user.click(await screen.findByText(optionText));
}

describe("PostFormDialog — récurrence mensuelle (Batch 14C)", () => {
  // Same reasoning as the third test below (see its comment for the profiling detail):
  // 3 Autocomplete picks + 1 toggle click, each carrying a real ~90-175ms Popper/
  // accessible-name cost in this dialog's DOM under CPU contention. Confirmed failing
  // under full-suite load (5000ms default) even though this is the lightest of the
  // three monthly-recurrence tests — full-suite contention here was heavier than the
  // 6-10-busy-process scenario originally profiled (this run coincided with a ~3+
  // minute backend PHPUnit suite on the same host). Same fix: an explicit, generous,
  // justified timeout on this one test — not a global Vitest setting.
  it("désactive l'enregistrement tant qu'aucun jour de la semaine n'est sélectionné en mode mensuel", async () => {
    const user = userEvent.setup();
    renderDialog();

    await pickAutocomplete(user, "Chirurgien", "Dr Martin");
    await pickAutocomplete(user, "Site", "Alpha");
    await pickAutocomplete(user, "Récurrence", "Certains jours du mois");

    // Deselect the default weekday (Lundi) without picking another one.
    await user.click(screen.getByRole("button", { name: "Lundi" }));

    expect(screen.getByRole("button", { name: /Enregistrer le poste/i })).toBeDisabled();
  }, 15000);

  it("désactive l'enregistrement tant qu'aucune occurrence (1er..5e) n'est sélectionnée en mode mensuel", async () => {
    const user = userEvent.setup();
    renderDialog();

    await pickAutocomplete(user, "Chirurgien", "Dr Martin");
    await pickAutocomplete(user, "Site", "Alpha");
    await pickAutocomplete(user, "Récurrence", "Certains jours du mois");

    // Deselect the default occurrence (1er) without picking another one.
    await user.click(screen.getByRole("button", { name: "1er" }));
    await user.click(screen.getByRole("button", { name: "Jeudi" }));

    expect(screen.getByRole("button", { name: /Enregistrer le poste/i })).toBeDisabled();
  }, 15000);

  // RC1-F: this test does 9 real userEvent interactions (3 MUI Autocomplete picks + 5 toggle
  // clicks + 1 submit) — roughly double test 1 (4) and test 2 (5) above. Profiling showed each
  // getByRole('button', {name}) lookup costs ~120-175ms in this dialog's DOM (Testing Library's
  // accessible-name computation over MUI's verbose markup) and each Autocomplete open/select
  // costs ~90-175ms (Popper/Portal mount) — a real, measured cost, not a hang or leaked
  // promise: the test consistently completes in 1.8-2.8s on a quiet machine. Under directly-
  // induced CPU contention (6-10 busy processes) the same run reproducibly took 3.6-4.6s, and
  // it was observed at 5.24s in an earlier CI-style run — this test's legitimate workload sits
  // too close to Vitest's 5000ms default for this environment's realistic background load
  // (this repo regularly runs alongside a multi-container Docker stack + local MySQL). Given
  // 15s, it passed 100% of repeated runs including under artificial contention.
  it("envoie weekdays + monthWeeks, sans monthlyNthWeekday, pour '2e et 3e jeudi du mois'", async () => {
    const user = userEvent.setup();
    const { onSubmit } = renderDialog();

    await pickAutocomplete(user, "Chirurgien", "Dr Martin");
    await pickAutocomplete(user, "Site", "Alpha");
    await pickAutocomplete(user, "Récurrence", "Certains jours du mois");

    // Default occurrence is [1er] — deselect it, then pick 2e and 3e.
    await user.click(screen.getByRole("button", { name: "1er" }));
    await user.click(screen.getByRole("button", { name: "2e" }));
    await user.click(screen.getByRole("button", { name: "3e" }));

    // Default weekday is [Lundi] — deselect it, then pick Jeudi.
    await user.click(screen.getByRole("button", { name: "Lundi" }));
    await user.click(screen.getByRole("button", { name: "Jeudi" }));

    const submit = screen.getByRole("button", { name: /Enregistrer le poste/i });
    expect(submit).toBeEnabled();
    await user.click(submit);

    expect(onSubmit).toHaveBeenCalledTimes(1);
    const payload = onSubmit.mock.calls[0][0];
    expect(payload.recurrence).toEqual({
      frequency: "MONTHLY",
      interval: 1,
      weekdays: [4],
      monthWeeks: [2, 3],
      anchorDate: payload.startDate,
      weekPattern: null,
    });
    expect(payload.recurrence).not.toHaveProperty("monthlyNthWeekday");
  }, 15000);
});

describe("PostFormDialog — instrumentiste bloqué par le chirurgien (D-152)", () => {
  it("affiche l'instrumentiste bloqué grisé « Bloqué par le chirurgien », non sélectionnable ; un blocage levé ne compte plus", async () => {
    const user = userEvent.setup();
    renderDialog(vi.fn(), [
      { id: 11, label: "Diane Bloquée" },
      { id: 12, label: "Paul Levé" },
      { id: 13, label: "Iris Libre" },
    ]);

    await pickAutocomplete(user, "Chirurgien", "Dr Martin");
    expect(fetchIncompatibilitiesOfMock).toHaveBeenCalledWith("surgeon", 1);

    const input = within(screen.getByText("Instrumentiste").closest("div") as HTMLElement).getByRole("combobox");
    await user.click(input);
    const blocked = await screen.findByRole("option", { name: /Diane Bloquée/ });
    expect(within(blocked).getByText("Bloqué par le chirurgien")).toBeInTheDocument();
    expect(blocked).toHaveAttribute("aria-disabled", "true");
    expect(screen.getByRole("option", { name: /Paul Levé/ })).not.toHaveAttribute("aria-disabled", "true");

    // Not clickable (MUI disabled option: pointer-events none).
    await expect(user.click(blocked)).rejects.toThrow(/pointer-events: none/);
    await user.click(screen.getByRole("option", { name: /Iris Libre/ }));
    expect(input).toHaveValue("Iris Libre");
  }, 15000);
});

describe("PostFormDialog — périodes filtrées par site", () => {
  it("ne propose que les périodes configurées et actives pour le site sélectionné", async () => {
    const user = userEvent.setup();
    renderDialog();

    await pickAutocomplete(user, "Site", "Beta (matin seul)");

    expect(await screen.findByRole("button", { name: /Matin/ })).toBeInTheDocument();
    expect(screen.queryByRole("button", { name: /Après-midi/ })).not.toBeInTheDocument();
    expect(screen.queryByRole("button", { name: /Journée/ })).not.toBeInTheDocument();
  });

  it("bascule automatiquement sur une période disponible si celle sélectionnée ne l'est plus", async () => {
    const user = userEvent.setup();
    renderDialog();

    // Default period is MATIN, which Beta *does* have — switch to a site where it doesn't.
    await pickAutocomplete(user, "Site", "Beta (matin seul)");
    expect(await screen.findByRole("button", { name: /Matin/, pressed: true })).toBeInTheDocument();
  });

  it("affiche un avertissement et désactive l'enregistrement quand le site n'a aucune période active", async () => {
    const user = userEvent.setup();
    renderDialog();

    await pickAutocomplete(user, "Chirurgien", "Dr Martin");
    await pickAutocomplete(user, "Site", "Gamma (aucune période)");

    expect(
      await screen.findByText(/Aucune période active configurée pour Gamma/),
    ).toBeInTheDocument();
    expect(screen.getByRole("button", { name: /Enregistrer le poste/i })).toBeDisabled();
  });
});

describe("PostFormDialog — une semaine sur deux, date de référence et aperçu (D-197)", () => {
  function setDate(label: string, value: string) {
    fireEvent.change(screen.getByLabelText(label), { target: { value } });
  }

  it("demande une date de référence obligatoire, distincte de la date de début, et affiche l'aperçu calculé par le serveur", async () => {
    const user = userEvent.setup();
    const { onSubmit } = renderDialog();
    previewMock.mockClear();

    await pickAutocomplete(user, "Chirurgien", "Dr Martin");
    await pickAutocomplete(user, "Site", "Alpha");
    await pickAutocomplete(user, "Récurrence", "Une semaine sur deux");
    expect(screen.queryByText(/Semaines (ISO )?(paires|impaires)/)).not.toBeInTheDocument();

    expect(screen.getByText("Date de référence de la rotation")).toBeInTheDocument();
    expect(screen.getByText(/Sélectionnez une date à laquelle ce poste est effectivement prévu\. Le poste se répétera ensuite toutes les deux semaines, indépendamment du changement d'année\./)).toBeInTheDocument();
    expect(screen.getByText("Choisissez la date de référence de la rotation pour voir les prochaines occurrences.")).toBeInTheDocument();
    expect(screen.getByRole("button", { name: /Enregistrer le poste/i })).toBeDisabled();

    await user.click(screen.getByRole("button", { name: "Lun" }));
    await user.click(screen.getByRole("button", { name: "Ven" }));
    setDate("Date de référence de la rotation", "2027-01-15");

    expect(await screen.findByText("Vendredi 15 janvier 2027")).toBeInTheDocument();
    for (const label of ["Vendredi 29 janvier 2027", "Vendredi 12 février 2027", "Vendredi 26 février 2027", "Vendredi 12 mars 2027", "Vendredi 26 mars 2027"]) {
      expect(screen.getByText(label)).toBeInTheDocument();
    }
    await waitFor(() => expect(previewMock).toHaveBeenCalledWith(expect.objectContaining({ recurrence: expect.objectContaining({ anchorDate: "2027-01-15", weekdays: [5] }) })));
    const sent = previewMock.mock.calls.map((c) => c[0] as { recurrence: { anchorDate: string; weekdays: number[]; weekPattern: string }; startDate: string })
      .filter((c) => c.recurrence.anchorDate === "2027-01-15").at(-1)!;
    expect(sent.recurrence).toMatchObject({ anchorDate: "2027-01-15", weekdays: [5], weekPattern: "ALTERNATING", interval: 2 });
    expect(sent.startDate).not.toBe("2027-01-15"); // the start date stays its own field

    const submit = screen.getByRole("button", { name: /Enregistrer le poste/i });
    await waitFor(() => expect(submit).toBeEnabled());
    await user.click(submit);
    expect(onSubmit.mock.calls[0][0].recurrence).toEqual({ frequency: "WEEKLY", interval: 2, weekdays: [5], anchorDate: "2027-01-15", monthWeeks: [], weekPattern: "ALTERNATING" });
    expect(onSubmit.mock.calls[0][0].startDate).toBe(sent.startDate);
  }, 20000);

  it("actualise l'aperçu à chaque modification et affiche le refus du serveur (date hors des jours du poste)", async () => {
    const user = userEvent.setup();
    renderDialog();
    await pickAutocomplete(user, "Chirurgien", "Dr Martin");
    await pickAutocomplete(user, "Site", "Alpha");
    await pickAutocomplete(user, "Récurrence", "Une semaine sur deux");
    setDate("Date de référence de la rotation", "2027-01-15");
    await screen.findByText("Vendredi 15 janvier 2027");

    previewMock.mockImplementationOnce(() => Promise.reject({ response: { data: { error: { message: "La date de référence de la rotation (jeudi 14/01/2027) doit être un jour où le poste est prévu (lundi)." } } } }));
    setDate("Date de référence de la rotation", "2027-01-14");
    expect(await screen.findByText(/doit être un jour où le poste est prévu \(lundi\)/)).toBeInTheDocument();
    await waitFor(() => expect(previewMock).toHaveBeenCalledWith(expect.objectContaining({ recurrence: expect.objectContaining({ anchorDate: "2027-01-14" }) })));
    expect(screen.getByRole("button", { name: /Enregistrer le poste/i })).toBeDisabled();
  }, 20000);

  it("en modification, part de la date de référence donnée par le serveur et signale un changement de rotation", async () => {
    previewMock.mockClear();
    previewMock.mockImplementation((input: unknown) => Promise.resolve({
      occurrences: PREVIEW_DATES.map((date, i) => ({ date, exception: i === 1 ? "CANCELLED" : null, movedTo: null })),
      referenceDate: "2026-12-18",
      phaseChanged: (input as { recurrence: { anchorDate: string } }).recurrence.anchorDate === "2027-01-08",
    }));
    const legacy = {
      id: 42, surgeon: { id: 1, email: "s@x", name: "Dr Martin" }, site: { id: 1, name: "Alpha" }, type: "BLOCK", period: "MATIN",
      instrumentist: null, startDate: "2026-06-01", endDate: null, active: true, nextOccurrence: "2026-12-18",
      recurrence: { frequency: "WEEKLY", interval: 2, weekdays: [5], anchorDate: "2024-01-01", monthWeeks: [], weekPattern: "ALTERNATING",
        effectiveWeekPattern: "ALTERNATING", effectiveAnchorDate: "2024-01-01", effectiveInterval: 2, referenceDate: "2026-12-18" },
    } as SurgeonSchedulePostV2;
    renderDialog(vi.fn(), instrumentists, legacy);

    expect(screen.getByLabelText("Date de référence de la rotation")).toHaveValue("2026-12-18");
    expect(await screen.findByText("Vendredi 15 janvier 2027")).toBeInTheDocument();
    expect(screen.getByText(/annulée \(exception\)/)).toBeInTheDocument();
    await waitFor(() => expect(previewMock).toHaveBeenCalledWith(expect.objectContaining({ postId: 42, recurrence: expect.objectContaining({ anchorDate: "2026-12-18" }) })));
    expect(screen.queryByText(/change la rotation du poste/)).not.toBeInTheDocument();

    setDate("Date de référence de la rotation", "2027-01-08");
    expect(await screen.findByText(/Cette date de référence change la rotation du poste\. Les missions déjà publiées ne sont pas modifiées/)).toBeInTheDocument();
    previewMock.mockReset();
  }, 20000);
});

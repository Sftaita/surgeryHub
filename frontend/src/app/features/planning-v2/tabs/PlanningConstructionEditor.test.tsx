import { beforeEach, describe, expect, it, vi } from "vitest";
import { fireEvent, render, screen, waitFor, within } from "@testing-library/react";
import userEvent from "@testing-library/user-event";
import { MemoryRouter } from "react-router-dom";
import { QueryClient, QueryClientProvider } from "@tanstack/react-query";
import { GeneratePlanningTab } from "./GeneratePlanningTab";
import type { PlanningAdjustmentsInput, PlanningLineIssue, PreviewLineV2, UnresolvedAdjustment } from "../api/planningV2.types";
import { composeLines } from "./constructionServer.testutil";

/** D-198 — the construction editor, against a stand-in server that replays the adjustments. */
vi.setConfig({ testTimeout: 30_000 });

const toast = vi.hoisted(() => ({ success: vi.fn(), error: vi.fn(), warning: vi.fn() }));
vi.mock("../../../ui/toast/useToast", () => ({ useToast: () => toast }));
vi.mock("../../sites/api/sites.api", () => ({
  fetchSites: vi.fn().mockResolvedValue([{ id: 1, name: "Delta" }, { id: 2, name: "Oméga" }, { id: 3, name: "Hors groupe" }]),
}));
vi.mock("../../planning-manager/api/planning.api", () => ({
  listPlanningVersions: vi.fn().mockResolvedValue({ items: [], total: 0, page: 1, limit: 10 }),
  getAbsences: vi.fn().mockResolvedValue([]),
}));
const api = vi.hoisted(() => ({
  previewPlanningV2: vi.fn(), generatePlanningV2: vi.fn(), reopenDraft: vi.fn(), evaluateDraft: vi.fn(), updateDraft: vi.fn(), deployPlanningV2: vi.fn(),
}));
vi.mock("../api/planningV2.api", () => ({
  ...api,
  getSiteGroups: vi.fn().mockResolvedValue({ items: [{ id: 7, name: "Groupe Sud", createdAt: "", sites: [{ id: 1, name: "Delta" }, { id: 2, name: "Oméga" }] }] }),
  getSurgeonPosts: vi.fn().mockResolvedValue({ items: [] }),
  getShiftPeriods: vi.fn(async (siteId: number) => ({
    items: siteId === 2
      ? [{ id: 21, site: { id: 2, name: "Oméga" }, period: "MATIN", startTime: "07:30", endTime: "12:30", active: true }]
      : [
          { id: 11, site: { id: 1, name: "Delta" }, period: "MATIN", startTime: "08:00", endTime: "13:00", active: true },
          { id: 12, site: { id: 1, name: "Delta" }, period: "APRES_MIDI", startTime: "13:00", endTime: "18:00", active: true },
        ],
  })),
  applyModifications: vi.fn(), cancelAllMissions: vi.fn(), verifyConflicts: vi.fn(), resendPlanning: vi.fn(),
  deletePlanningVersionDraft: vi.fn(), confirmDraftScope: vi.fn(),
  fetchRosterEligibility: vi.fn().mockResolvedValue({
    policy: "STRICT_ASSIGNMENT",
    candidates: [
      { id: 9, name: "Diane Lefebvre", email: "d@test.com", eligible: true, selectable: true, affiliated: true, pickerGroup: "AVAILABLE", allowedActions: ["ASSIGN"], reasons: [], unavailability: null, conflict: null },
      { id: 10, name: "Marc Petit", email: "m@test.com", eligible: true, selectable: true, affiliated: true, pickerGroup: "AVAILABLE", allowedActions: ["ASSIGN"], reasons: [], unavailability: null, conflict: null },
    ],
  }),
  extractErrorV2: (e: any) => e?.response?.data?.error?.message ?? e?.message ?? String(e),
}));
vi.mock("../../../api/apiClient", () => ({
  apiClient: {
    get: vi.fn((url: string) => Promise.resolve({
      data: url === "/api/instrumentists" ? { items: [{ id: 9, displayName: "Diane Lefebvre" }, { id: 10, displayName: "Marc Petit" }] }
        : url === "/api/surgeons" ? { items: [{ id: 1, displayName: "Dr Martin" }, { id: 2, displayName: "Dr Dupont" }], total: 2 } : { items: [] },
    })),
  },
}));

const now = new Date();
const MONTH = `${now.getFullYear()}-${String(now.getMonth() + 1).padStart(2, "0")}`;
const DAY = `${MONTH}-04`;
const KEY = `5_${DAY}`;

function line(overrides: Partial<PreviewLineV2> = {}): PreviewLineV2 {
  return {
    lineKey: KEY, date: DAY, postId: 5, occurrenceDate: DAY, surgeonId: 1, surgeonName: "Dr Martin", missionType: "BLOCK", startTime: "08:00", endTime: "13:00",
    siteId: 1, siteName: "Delta", instrumentistId: 9, instrumentistName: "Diane Lefebvre", status: "COVERED",
    existingMissionId: null, existingInstrumentistId: null, existingInstrumentistName: null, freedFrom: false, ...overrides,
  };
}

/** What the server knows; a test changes it to simulate a recalculation. */
let server: { lines: PreviewLineV2[]; previewVersion: string; issues: (l: PreviewLineV2) => PlanningLineIssue[]; unresolved: (input: PlanningAdjustmentsInput) => UnresolvedAdjustment[] };

function response(input: Partial<PlanningAdjustmentsInput> = {}) {
  return {
    lines: composeLines(server.lines, input, server.issues), summary: { total: 0, covered: 0, uncovered: 0, skipped: 0, conflict: 0, modified: 0 },
    previewVersion: server.previewVersion, generatedAt: "2027-01-01T00:00:00Z", unresolvedAdjustments: server.unresolved({ adjustments: [], multiRoomConfirmedKeys: [], ...input }),
  };
}
function draft(input: Partial<PlanningAdjustmentsInput> = {}) {
  return {
    ...response(input), divergent: false,
    version: { id: 88, status: "DRAFT", periodStart: `${MONTH}-01`, periodEnd: `${MONTH}-28`, siteId: null, siteName: null, siteGroupId: 7, siteGroupName: "Groupe Sud", generatedAt: "", scopeSource: "SNAPSHOT", scopeSiteIds: [1, 2] },
  };
}

beforeEach(() => {
  vi.clearAllMocks();
  server = { lines: [line()], previewVersion: "v-1", issues: () => [], unresolved: () => [] };
  api.previewPlanningV2.mockImplementation(async (input) => response(input));
  api.reopenDraft.mockImplementation(async () => draft());
  api.evaluateDraft.mockImplementation(async (_id, input) => draft(input));
  api.generatePlanningV2.mockResolvedValue({ versionId: 88, created: 1, updated: 0, skipped: 0, rejectedAssignments: [] });
  api.updateDraft.mockResolvedValue({ created: 0, updated: 1, removed: 0, skipped: 0, rejectedAssignments: [] });
});

type User = ReturnType<typeof userEvent.setup>;

async function openPreview(): Promise<User> {
  const user = userEvent.setup();
  render(
    <MemoryRouter>
      <QueryClientProvider client={new QueryClient({ defaultOptions: { queries: { retry: false } } })}><GeneratePlanningTab /></QueryClientProvider>
    </MemoryRouter>,
  );
  await pick(user, "Site ou groupe de sites", /Groupe Sud/);
  await user.click(screen.getByRole("button", { name: "Prévisualiser" }));
  await screen.findByTestId(`line-${KEY}`);
  return user;
}
const input = (label: string, root: HTMLElement = document.body) => within(root).getByText(label).closest("div")!.querySelector("input")!;
const panel = () => screen.getByTestId("construction-inspector");
async function pick(user: User, label: string, option: RegExp, root?: HTMLElement) {
  await user.click(input(label, root));
  await waitFor(() => expect(screen.getByRole("option", { name: option })).not.toHaveAttribute("aria-disabled", "true"));
  await user.click(screen.getByRole("option", { name: option }));
}
const row = (key = KEY) => screen.getByTestId(`line-${key}`);
const settled = () => waitFor(() => expect(screen.queryByText("Vérification…")).not.toBeInTheDocument());
const generateButton = () => screen.getByRole("button", { name: /^Générer (avec|les)/ });
const lastAdjustments = () => api.previewPlanningV2.mock.lastCall![0].adjustments;

describe("Éditeur de construction — modification d'une occurrence", () => {
  it("change chirurgien, site, horaires et instrumentiste ensemble, puis rétablit les valeurs initiales", async () => {
    const user = await openPreview();
    await user.click(row());
    await pick(user, "Chirurgien", /Dr Dupont/, panel());
    // Seuls les sites du planning en construction sont proposés.
    await user.click(input("Site", panel()));
    expect(screen.queryByRole("option", { name: "Hors groupe" })).not.toBeInTheDocument();
    await user.click(screen.getByRole("option", { name: "Oméga" }));
    // Les périodes proposées sont celles du nouveau site ; elles remplissent les horaires.
    await user.click(await within(panel()).findByRole("button", { name: "Matin" }));
    await waitFor(() => expect(within(panel()).getByLabelText("Début")).toHaveValue("07:30"));
    await pick(user, "Instrumentiste", /Marc Petit/, panel());
    await settled();

    expect(lastAdjustments()).toEqual([{
      lineKey: KEY, action: "MODIFY",
      base: { surgeonId: 1, siteId: 1, instrumentistId: 9, startTime: "08:00", endTime: "13:00" },
      changes: { surgeonId: 2, siteId: 2, instrumentistId: 10, startTime: "07:30", endTime: "12:30" },
    }]);
    expect(within(row()).getByTestId("line-modified")).toHaveTextContent("Modifié");
    expect(within(row()).getByText("Oméga")).toBeInTheDocument();
    expect(screen.getByTestId("inspector-initial")).toHaveTextContent("Dr Martin · Delta · 08:00–13:00 · Diane Lefebvre");

    await user.click(screen.getByRole("button", { name: "Rétablir les valeurs initiales" }));
    await settled();
    expect(lastAdjustments()).toEqual([]);
    expect(screen.queryByTestId("line-modified")).not.toBeInTheDocument();
  });

  it("changement de site incompatible : personne n'est retiré, le problème est expliqué", async () => {
    server.issues = (l) => (l.siteId === 2 && l.instrumentistId === 9
      ? [
          { code: "INSTRUMENTIST_NOT_AFFILIATED", severity: "BLOCKING", field: "instrumentistId", message: "Diane n'est pas affiliée à Oméga." },
          { code: "SURGEON_NOT_AFFILIATED", severity: "WARNING", field: "surgeonId", message: "Dr Martin n'est pas affilié à Oméga." },
        ]
      : []);
    const user = await openPreview();
    await user.click(row());
    await pick(user, "Site", /Oméga/, panel());
    await settled();
    expect(within(row()).getByText("Diane Lefebvre")).toBeInTheDocument();
    expect(within(row()).getByText("Conflit")).toBeInTheDocument();
    expect(screen.getByTestId("line-blocking")).toHaveTextContent("Diane n'est pas affiliée à Oméga.");
    expect(screen.getByTestId("issue-INSTRUMENTIST_NOT_AFFILIATED")).toBeInTheDocument();
    expect(screen.getByTestId("issue-SURGEON_NOT_AFFILIATED")).toHaveClass("MuiAlert-standardWarning");
  });
});

describe("Éditeur de construction — ajouts et retraits", () => {
  it("ajoute un poste depuis une journée, le modifie, puis le supprime avant publication", async () => {
    const user = await openPreview();
    await user.click(screen.getByRole("button", { name: /^Ajouter un poste le/ }));
    expect(within(panel()).getByLabelText("Date")).toHaveValue(DAY);
    await pick(user, "Site", /Delta/, panel());
    await waitFor(() => expect(within(panel()).getByLabelText("Fin")).toHaveValue("13:00"));
    await pick(user, "Chirurgien", /Dr Dupont/, panel());
    await user.click(within(panel()).getByRole("button", { name: "Consultation" }));
    await user.click(within(panel()).getByRole("button", { name: "Ajouter au planning" }));

    // Visible immédiatement, à pourvoir.
    expect(screen.getByTestId("line-manual")).toHaveTextContent("Ajout manuel");
    await settled();
    expect(lastAdjustments()).toEqual([{
      lineKey: expect.stringMatching(/^add:/), action: "ADD",
      values: { date: DAY, siteId: 1, surgeonId: 2, missionType: "CONSULTATION", startTime: "08:00", endTime: "13:00", instrumentistId: null },
    }]);

    await pick(user, "Instrumentiste", /Marc Petit/, panel());
    await settled();
    expect(lastAdjustments()[0].values.instrumentistId).toBe(10);

    await user.click(within(panel()).getByRole("button", { name: "Supprimer cet ajout" }));
    await waitFor(() => expect(screen.queryByTestId("line-manual")).not.toBeInTheDocument());
    await waitFor(() => expect(lastAdjustments()).toEqual([]));
  });

  it("retire une occurrence, la garde visible et permet de la remettre", async () => {
    const user = await openPreview();
    await user.click(row());
    await user.click(within(panel()).getByRole("button", { name: "Retirer du planning" }));
    await settled();
    expect(lastAdjustments()).toEqual([{ lineKey: KEY, action: "REMOVE" }]);
    expect(within(row()).getByText("Retiré")).toBeInTheDocument();
    await user.click(within(panel()).getByRole("button", { name: "Remettre dans le planning" }));
    await settled();
    expect(within(row()).getByText("OK")).toBeInTheDocument();
  });
});

describe("Éditeur de construction — recalcul et enregistrement", () => {
  async function changeInstrumentist(user: User) {
    await user.click(row());
    await pick(user, "Instrumentiste", /Marc Petit/, panel());
    await settled();
  }

  it("conserve les modifications lors d'un recalcul et montre le conflit de données au lieu de l'écraser", async () => {
    const user = await openPreview();
    await changeInstrumentist(user);
    server.lines = [line({ instrumentistId: null, instrumentistName: null, status: "UNCOVERED" }), line({ lineKey: `6_${DAY}`, postId: 6 })];
    server.issues = (l) => (l.lineKey === KEY && api.previewPlanningV2.mock.lastCall![0].adjustments[0]?.base.instrumentistId === 9
      ? [{ code: "BASE_CHANGED", severity: "BLOCKING", field: "instrumentistId", message: "La valeur d'origine a changé.", current: null }] : []);
    await user.click(screen.getByRole("button", { name: "Prévisualiser" }));
    await screen.findByTestId(`line-6_${DAY}`);
    expect(within(row()).getByText("Marc Petit")).toBeInTheDocument();
    expect(screen.getByRole("button", { name: "Reprendre « à pourvoir »" })).toBeInTheDocument();

    await user.click(screen.getByRole("button", { name: "Garder mon choix" }));
    await settled();
    await waitFor(() => expect(screen.queryByTestId("issue-BASE_CHANGED")).not.toBeInTheDocument());
    expect(lastAdjustments()).toEqual([{ lineKey: KEY, action: "MODIFY", base: { instrumentistId: null }, changes: { instrumentistId: 10 } }]);
  });

  it("aperçu expiré à la génération : recalculé, rien n'est perdu, la seconde tentative aboutit", async () => {
    const user = await openPreview();
    await changeInstrumentist(user);
    server.previewVersion = "v-2";
    api.generatePlanningV2.mockRejectedValueOnce({ response: { status: 409, data: { code: "PREVIEW_EXPIRED" } } });
    await user.click(generateButton());
    await waitFor(() => expect(toast.warning).toHaveBeenCalledWith(expect.stringContaining("vos modifications sont conservées")));
    await waitFor(() => expect(api.previewPlanningV2.mock.calls.length).toBeGreaterThanOrEqual(3));
    expect(within(row()).getByText("Marc Petit")).toBeInTheDocument();

    await waitFor(() => expect(generateButton()).toBeEnabled());
    await user.click(generateButton());
    await waitFor(() => expect(api.reopenDraft).toHaveBeenCalledWith(88));
    expect(api.generatePlanningV2.mock.lastCall![0]).toMatchObject({ previewVersion: "v-2", siteGroupId: 7, adjustments: [{ lineKey: KEY, changes: { instrumentistId: 10 } }] });
    expect(screen.queryByTestId("pending-draft-edits")).not.toBeInTheDocument();
  });

  it("enregistrement refusé : le motif s'affiche et la modification reste", async () => {
    const user = await openPreview();
    await changeInstrumentist(user);
    api.generatePlanningV2.mockRejectedValueOnce({ response: { status: 409, data: { error: { code: "PLANNING_ADJUSTMENTS_INVALID", message: "1 ligne à corriger", lines: [{ lineKey: KEY }], unresolvedAdjustments: [] } } } });
    server.issues = () => [{ code: "INSTRUMENTIST_ABSENT", severity: "BLOCKING", field: "instrumentistId", message: "Marc est en absence ce jour-là." }];
    await user.click(generateButton());
    await waitFor(() => expect(toast.error).toHaveBeenCalledWith("1 ligne à corriger"));
    expect(await screen.findByTestId("issue-INSTRUMENTIST_ABSENT")).toBeInTheDocument();
    expect(within(row()).getByText("Marc Petit")).toBeInTheDocument();
    expect(api.reopenDraft).not.toHaveBeenCalled();
  });

  it("modification devenue sans objet : signalée, bloque la génération jusqu'à son abandon explicite", async () => {
    const user = await openPreview();
    await changeInstrumentist(user);
    server.lines = [line({ lineKey: `6_${DAY}`, postId: 6 })];
    server.unresolved = ({ adjustments }) => adjustments.map((a) => ({ lineKey: a.lineKey, action: a.action, code: "LINE_NOT_FOUND", message: "Ce poste n'existe plus.", date: null, surgeonName: null }));
    await user.click(screen.getByRole("button", { name: "Prévisualiser" }));
    expect(await screen.findByTestId("unresolved-adjustments")).toHaveTextContent("Ce poste n'existe plus.");
    expect(generateButton()).toBeDisabled();
    await user.click(screen.getByRole("button", { name: "Abandonner cette modification" }));
    await waitFor(() => expect(generateButton()).toBeEnabled());
  });

  it("changer de périmètre avec des modifications en cours demande confirmation", async () => {
    const user = await openPreview();
    await changeInstrumentist(user);
    await pick(user, "Site ou groupe de sites", /Hors groupe/);
    expect(screen.getByTestId("selection-moved")).toBeInTheDocument();
    expect(generateButton()).toBeDisabled();
    const calls = api.previewPlanningV2.mock.calls.length;
    await user.click(screen.getByRole("button", { name: "Prévisualiser" }));
    await user.click(await screen.findByRole("button", { name: "Continuer l'édition" }));
    expect(api.previewPlanningV2.mock.calls.length).toBe(calls);
    expect(within(row()).getByText("Marc Petit")).toBeInTheDocument();
  });

  it("vérification impossible (réseau) : la saisie reste et peut être revérifiée", async () => {
    const user = await openPreview();
    await user.click(row());
    api.previewPlanningV2.mockRejectedValueOnce(new Error("réseau"));
    await pick(user, "Instrumentiste", /Marc Petit/, panel());
    await user.click(await screen.findByRole("button", { name: "Réessayer" }, { timeout: 8000 }));
    await settled();
    expect(within(row()).getByText("Marc Petit")).toBeInTheDocument();
    expect(within(row()).getByTestId("line-modified")).toBeInTheDocument();
  });

  it("saisie pendant la génération : la modification et le formulaire d'ajout restent, rien ne peut l'interrompre", async () => {
    const user = await openPreview();
    let release!: () => void;
    const gate = new Promise<void>((resolve) => { release = resolve; });
    api.generatePlanningV2.mockImplementationOnce(async () => { await gate; return { versionId: 88, created: 1, updated: 0, skipped: 0, rejectedAssignments: [] }; });
    await user.click(generateButton());
    for (const name of [/^Prévisualiser$/, /^Recommencer$/, /^Générer (avec|les)/]) expect(screen.getByRole("button", { name })).toBeDisabled();
    await changeInstrumentist(user);
    await user.click(screen.getByRole("button", { name: "Ajouter un poste" }));
    await pick(user, "Chirurgien", /Dr Dupont/, panel());

    release();
    await waitFor(() => expect(toast.success).toHaveBeenCalled());
    await settled();
    expect(within(row()).getByText("Marc Petit")).toBeInTheDocument();
    expect(input("Chirurgien", panel())).toHaveValue("Dr Dupont");
    await waitFor(() => expect(screen.getByTestId("save-draft-before-deploy")).toBeEnabled(), { timeout: 8000 });
    await user.click(screen.getByTestId("save-draft-before-deploy"));
    await waitFor(() => expect(api.updateDraft).toHaveBeenCalledWith(88, expect.objectContaining({ adjustments: [expect.objectContaining({ lineKey: KEY, changes: { instrumentistId: 10 } })] })));
  });

  it("déploiement en cours : aucune écriture possible, l'éditeur revient tel quel si le déploiement est refusé", async () => {
    const user = await openPreview();
    await user.click(generateButton());
    const deployButton = await screen.findByRole("button", { name: "Déployer le planning" }, { timeout: 8000 });
    await user.click(row());
    await user.click(within(row()).getByRole("checkbox"));
    let refuse!: (e: Error) => void;
    api.deployPlanningV2.mockImplementationOnce(() => new Promise((_, reject) => { refuse = reject; }));
    await user.click(deployButton);

    expect(await screen.findByTestId("deploying")).toHaveTextContent("Déploiement en cours");
    for (const name of [/^Prévisualiser$/, /^Recommencer$/, /^Déploiement…$/]) expect(screen.getByRole("button", { name })).toBeDisabled();
    expect(within(row()).getByRole("checkbox")).toBeDisabled();
    for (const name of [/^Ajouter un poste/, /^Retirer du planning$/, /^Ignorer la sélection$/, /^Laisser à pourvoir$/]) expect(screen.queryByRole("button", { name })).not.toBeInTheDocument();
    for (const label of ["Chirurgien", "Site", "Instrumentiste"]) expect(input(label, panel())).toBeDisabled();

    refuse(new Error("refusé"));
    await waitFor(() => expect(toast.error).toHaveBeenCalledWith("refusé"));
    expect(screen.queryByTestId("deploying")).not.toBeInTheDocument();
    expect(input("Instrumentiste", panel())).toBeEnabled();
    expect(api.deployPlanningV2).toHaveBeenCalledTimes(1);
  });

  // Recette D-10 — le second envoi transformait l'ajout enregistré en suppression en attente.
  it("double clic : une seule génération, un seul enregistrement, un seul déploiement", async () => {
    const user = await openPreview();
    const twice = (el: HTMLElement) => { fireEvent.click(el); fireEvent.click(el); };
    twice(generateButton());
    await screen.findByRole("button", { name: "Déployer le planning" }, { timeout: 8000 });
    expect(api.generatePlanningV2).toHaveBeenCalledTimes(1);

    await user.click(row());
    await changeInstrumentist(user);
    await waitFor(() => expect(screen.getByTestId("save-draft-before-deploy")).toBeEnabled(), { timeout: 8000 });
    twice(screen.getByTestId("save-draft-before-deploy"));
    const deployButton = await screen.findByRole("button", { name: "Déployer le planning" }, { timeout: 8000 });
    expect(api.updateDraft).toHaveBeenCalledTimes(1);

    await waitFor(() => expect(deployButton).toBeEnabled());
    twice(deployButton);
    await waitFor(() => expect(api.deployPlanningV2).toHaveBeenCalledTimes(1));
  });
});

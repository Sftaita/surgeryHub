import { describe, it, expect, vi, beforeEach } from "vitest";
import { render, screen, waitFor } from "@testing-library/react";
import userEvent from "@testing-library/user-event";
import { QueryClient, QueryClientProvider } from "@tanstack/react-query";
import { MemoryRouter, Routes, Route } from "react-router-dom";
import SurgeonEncodingPage from "./SurgeonEncodingPage";

const apiGetMock = vi.fn();

vi.mock("../../api/apiClient", () => ({
  apiClient: {
    get: (...args: unknown[]) => apiGetMock(...args),
    post: vi.fn().mockResolvedValue({ data: {} }),
  },
}));

vi.mock("../../ui/toast/useToast", () => ({
  useToast: () => ({ success: vi.fn(), error: vi.fn(), warning: vi.fn() }),
}));

// D-154 — la section d'encodage réutilisée est couverte par ses propres tests : seul son
// branchement (droit servi par le backend, jamais de soumission) est vérifié ici.
const interventionsSectionProps = vi.fn();
vi.mock("../encoding/components/InterventionsSection", () => ({
  default: (props: { canEdit: boolean; canSubmit: boolean; missionId: number }) => {
    interventionsSectionProps(props);
    return <div data-testid="interventions-section-stub">{props.canEdit ? "editable" : "read-only"}</div>;
  },
}));

const MISSION_ID = 741;

function baseMission(overrides: Record<string, any> = {}) {
  return {
    id: MISSION_ID,
    type: "BLOCK",
    status: "VALIDATED",
    allowedActions: ["view_encoding"],
    ...overrides,
  };
}

function baseExecution(overrides: Record<string, any> = {}) {
  return {
    missionId: MISSION_ID,
    hasExecutionRecord: false,
    actualStartAt: null,
    actualEndAt: null,
    actualDurationMinutes: null,
    hoursSource: null,
    effectiveDurationMinutes: 180,
    effectiveDurationSource: "PLANNED",
    disputes: [],
    ...overrides,
  };
}

function baseEncoding(overrides: Record<string, any> = {}) {
  return {
    mission: { id: MISSION_ID, type: "BLOCK", status: "VALIDATED", allowedActions: ["view_encoding"] },
    interventions: [],
    entries: [],
    interventionTypeRequests: [],
    coherenceSummary: { hasNoInterventions: true, hasInterventionsWithNoMaterial: false, hasUnusedSuggestions: false, hasMaterialFromOtherFirm: false, hasMissingPrimaryFirm: false },
    encodingComments: [],
    ...overrides,
  };
}

function interventionEntry(overrides: Record<string, any> = {}) {
  return {
    kind: "INTERVENTION",
    id: 1,
    requestId: null,
    orderIndex: 0,
    label: "PTG genou droit",
    interventionType: { id: 10, code: "PTG", label: "PTG genou droit" },
    firm: { id: 20, name: "Zimmer" },
    requestedFirmNameSnapshot: null,
    status: "CATALOGUED",
    readOnly: false,
    materialLines: [
      {
        id: 100,
        missionInterventionId: 1,
        interventionDraftId: null,
        item: { id: 200, label: "Plateau tibial", referenceCode: "REF-001", unit: "pièce", isImplant: true, firm: { id: 20, name: "Zimmer" } },
        quantity: "2.00",
        comment: "Taille M",
      },
    ],
    materialItemRequests: [],
    representativePresent: true,
    representativePresenceRecorded: "PRESENT",
    representativePresenceRelevant: true,
    ...overrides,
  };
}

function mockRoutes(mission: any, encoding: any, execution: any = baseExecution()) {
  apiGetMock.mockImplementation((url: string) => {
    if (url === `/api/missions/${mission.id}/encoding`) return Promise.resolve({ data: encoding });
    if (url === `/api/missions/${mission.id}/execution`) return Promise.resolve({ data: execution });
    if (url === `/api/missions/${mission.id}`) return Promise.resolve({ data: mission });
    if (url === `/api/missions/${mission.id}/encoding-anomaly-reports`) return Promise.resolve({ data: [] });
    return Promise.reject(new Error(`unexpected GET ${url}`));
  });
}

function renderPage(missionId = MISSION_ID) {
  const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });
  return render(
    <MemoryRouter initialEntries={[`/app/s/missions/${missionId}/encoding`]}>
      <QueryClientProvider client={client}>
        <Routes>
          <Route path="/app/s/missions/:id/encoding" element={<SurgeonEncodingPage />} />
          <Route path="/app/s/missions/:id" element={<div>Mission detail screen</div>} />
        </Routes>
      </QueryClientProvider>
    </MemoryRouter>,
  );
}

beforeEach(() => {
  apiGetMock.mockReset();
});

describe("SurgeonEncodingPage — chargement", () => {
  it("affiche un indicateur de chargement pendant la requête", async () => {
    let resolveMission: (v: any) => void = () => {};
    apiGetMock.mockImplementation((url: string) => {
      if (url === `/api/missions/${MISSION_ID}`) return new Promise((r) => { resolveMission = r; });
      if (url === `/api/missions/${MISSION_ID}/encoding-anomaly-reports`) return Promise.resolve({ data: [] });
      return Promise.reject(new Error(`unexpected GET ${url}`));
    });
    renderPage();

    expect(screen.getByRole("progressbar")).toBeInTheDocument();
    resolveMission({ data: baseMission() });
    await waitFor(() => expect(screen.queryByRole("progressbar")).not.toBeInTheDocument());
  });
});

describe("SurgeonEncodingPage — interventions et matériel (lecture seule)", () => {
  it("affiche l'intervention, la firme, le matériel (libellé, référence, quantité+unité, commentaire)", async () => {
    mockRoutes(baseMission(), baseEncoding({ entries: [interventionEntry()] }));
    renderPage();

    expect(await screen.findByText("PTG genou droit")).toBeInTheDocument();
    expect(screen.getByText("Zimmer")).toBeInTheDocument();
    expect(screen.getByText("Plateau tibial")).toBeInTheDocument();
    expect(screen.getByText(/Réf\. REF-001/)).toBeInTheDocument();
    expect(screen.getByText("Qté 2 · pièce")).toBeInTheDocument();
    expect(screen.getByText("Taille M")).toBeInTheDocument();
    expect(screen.getByText("Délégué présent")).toBeInTheDocument();
  });

  it("affiche une entrée DRAFT avec le badge 'Demande en cours', jamais confondue avec une intervention réelle", async () => {
    mockRoutes(
      baseMission(),
      baseEncoding({
        entries: [
          {
            kind: "DRAFT",
            id: 5,
            requestId: 9,
            orderIndex: 0,
            label: "Nouveau type demandé",
            interventionType: null,
            firm: null,
            requestedFirmNameSnapshot: "Stryker",
            status: "OPEN",
            readOnly: false,
            materialLines: [],
            materialItemRequests: [],
          },
        ],
      }),
    );
    renderPage();

    expect(await screen.findByText("Nouveau type demandé")).toBeInTheDocument();
    expect(screen.getByText("Demande en cours")).toBeInTheDocument();
    expect(screen.getByText("Stryker")).toBeInTheDocument();
    expect(screen.getByText("Aucun matériel encodé pour cette intervention.")).toBeInTheDocument();
  });

  it("aucun bouton d'édition/suppression n'est jamais rendu (présentation strictement lecture)", async () => {
    mockRoutes(baseMission(), baseEncoding({ entries: [interventionEntry()] }));
    renderPage();

    await screen.findByText("PTG genou droit");
    for (const forbidden of ["Ajouter", "Modifier", "Supprimer", "Gérer", "Encoder"]) {
      expect(screen.queryByText(forbidden)).not.toBeInTheDocument();
    }
  });

  it("aucune donnée financière, tarifaire ou de billing n'apparaît jamais, même si le backend en renvoyait par erreur", async () => {
    mockRoutes(
      baseMission(),
      baseEncoding({
        entries: [interventionEntry({
          materialLines: [{
            id: 100, missionInterventionId: 1, interventionDraftId: null,
            item: { id: 200, label: "Plateau tibial", referenceCode: "REF-001", unit: "pièce", isImplant: true, firm: { id: 20, name: "Zimmer" }, billingStatus: "BILLABLE" } as any,
            quantity: "2.00", comment: "",
          }],
        })],
      }),
    );
    const { container } = renderPage();

    await screen.findByText("PTG genou droit");
    const text = container.textContent ?? "";
    expect(text).not.toMatch(/€|tarif|montant|prix|patient|billing/i);
  });
});

describe("SurgeonEncodingPage — état vide", () => {
  it("aucune entrée → message clair, jamais une erreur", async () => {
    mockRoutes(baseMission(), baseEncoding({ entries: [] }));
    renderPage();

    expect(await screen.findByText("Aucun encodage disponible pour l'instant")).toBeInTheDocument();
    expect(screen.queryByText(/Impossible de charger/)).not.toBeInTheDocument();
  });
});

describe("SurgeonEncodingPage — horaires (D-143)", () => {
  it("indique que les heures réelles ne sont pas déclarées, sans inventer de plage", async () => {
    mockRoutes(baseMission(), baseEncoding({ entries: [] }), baseExecution({ hasExecutionRecord: false }));
    renderPage();

    const summary = await screen.findByTestId("surgeon-hours-summary");
    expect(summary).toHaveTextContent("Non déclarées");
    expect(summary).not.toHaveTextContent("Écart");
  });

  it("affiche planifié, presté (début → fin), durée prestée = fin − début et écart — aucune pause (D-146 bis)", async () => {
    mockRoutes(
      baseMission({ startAt: "2026-07-05T08:00:00+02:00", endAt: "2026-07-05T16:00:00+02:00" }),
      baseEncoding({ entries: [] }),
      baseExecution({
        hasExecutionRecord: true,
        actualStartAt: "2026-07-05T07:45:00+02:00",
        actualEndAt: "2026-07-05T17:15:00+02:00",
        // Ancienne durée stockée diminuée d'une pause (D-143) : n'est plus prise en compte.
        actualDurationMinutes: 540,
      }),
    );
    renderPage();

    const summary = await screen.findByTestId("surgeon-hours-summary");
    expect(summary).toHaveTextContent("08h00 → 16h00");
    expect(summary).toHaveTextContent("07h45 → 17h15");
    expect(summary).not.toHaveTextContent("pause");
    expect(summary).toHaveTextContent("9h30");
    expect(summary).toHaveTextContent("+1h30 par rapport au planning");
  });
});

describe("SurgeonEncodingPage — état de la synthèse (D-143)", () => {
  it("encodage soumis : date de soumission affichée", async () => {
    mockRoutes(baseMission({ status: "SUBMITTED", submittedAt: "2026-07-05T18:30:00+02:00" }), baseEncoding({ entries: [] }));
    renderPage();
    expect(await screen.findByTestId("surgeon-encoding-state")).toHaveTextContent("Encodage soumis le 05/07/2026");
  });

  it("brouillon jamais soumis : informations provisoires", async () => {
    mockRoutes(baseMission({ status: "ENCODING_IN_PROGRESS", submittedAt: null }), baseEncoding({ entries: [] }));
    renderPage();
    expect(await screen.findByTestId("surgeon-encoding-state")).toHaveTextContent("informations provisoires");
  });

  it("correction après soumission : la synthèse n'est jamais présentée comme définitive", async () => {
    mockRoutes(baseMission({ status: "ENCODING_IN_PROGRESS", submittedAt: "2026-07-05T18:30:00+02:00" }), baseEncoding({ entries: [] }));
    renderPage();
    expect(await screen.findByTestId("surgeon-encoding-state")).toHaveTextContent("en cours de correction");
  });
});

describe("SurgeonEncodingPage — accès refusé", () => {
  it("view_encoding absent → message d'indisponibilité, jamais une erreur générique", async () => {
    mockRoutes(baseMission({ allowedActions: [] }), baseEncoding());
    renderPage();

    expect(await screen.findByText("La consultation de l'encodage n'est pas disponible pour cette mission.")).toBeInTheDocument();
  });
});

describe("SurgeonEncodingPage — erreur réseau", () => {
  it("erreur au chargement de l'encodage → message explicite avec Réessayer", async () => {
    apiGetMock.mockImplementation((url: string) => {
      if (url === `/api/missions/${MISSION_ID}`) return Promise.resolve({ data: baseMission() });
      if (url === `/api/missions/${MISSION_ID}/execution`) return Promise.resolve({ data: baseExecution() });
      if (url === `/api/missions/${MISSION_ID}/encoding`) return Promise.reject(new Error("network error"));
      if (url === `/api/missions/${MISSION_ID}/encoding-anomaly-reports`) return Promise.resolve({ data: [] });
      return Promise.reject(new Error(`unexpected GET ${url}`));
    });
    renderPage();

    expect(await screen.findByText("Impossible de charger l'encodage de cette mission.")).toBeInTheDocument();
    expect(screen.getByText("Réessayer")).toBeInTheDocument();
  });
});

describe("SurgeonEncodingPage — navigation retour", () => {
  it("le bouton retour navigue vers /app/s/missions/:id (jamais navigate(-1))", async () => {
    mockRoutes(baseMission(), baseEncoding({ entries: [] }));
    const user = userEvent.setup();
    renderPage();

    await screen.findByText("Aucun encodage disponible pour l'instant");
    await user.click(screen.getByLabelText("Retour"));

    expect(await screen.findByText("Mission detail screen")).toBeInTheDocument();
  });
});

describe("SurgeonEncodingPage — encodage par le chirurgien (D-154)", () => {
  it("edit_encoding servi par le backend : section d'encodage existante, modifiable, sans soumission ni heures", async () => {
    const mission = baseMission({ status: "ENCODING_IN_PROGRESS", allowedActions: ["view_encoding", "edit_encoding"] });
    mockRoutes(mission, baseEncoding({ entries: [interventionEntry()], catalog: { items: [], firms: [], interventionTypes: [] }, progress: { interventionCount: 1, encodedInterventionCount: 1, materialLineCount: 1 } }));
    renderPage();

    expect(await screen.findByTestId("interventions-section-stub")).toHaveTextContent("editable");
    expect(interventionsSectionProps).toHaveBeenLastCalledWith(expect.objectContaining({ missionId: MISSION_ID, canEdit: true, canSubmit: false }));
    expect(screen.getByTestId("surgeon-encoding-editable")).toHaveTextContent("Les heures prestées restent celles déclarées par l'instrumentiste");
    // Les heures restent une synthèse en lecture : aucune action d'édition.
    expect(screen.queryByRole("button", { name: /heures/i })).toBeNull();
    expect(screen.queryByRole("button", { name: /soumettre|valider/i })).toBeNull();
  });

  it("sans edit_encoding (confrère, mission verrouillée…) : lecture seule inchangée", async () => {
    mockRoutes(baseMission({ allowedActions: ["view_encoding"] }), baseEncoding({ entries: [interventionEntry()] }));
    renderPage();

    expect(await screen.findByText("PTG genou droit")).toBeInTheDocument();
    expect(screen.queryByTestId("interventions-section-stub")).toBeNull();
    expect(screen.queryByTestId("surgeon-encoding-editable")).toBeNull();
  });
});

describe("SurgeonEncodingPage — activité réalisée sans instrumentiste (D-155)", () => {
  it("le chirurgien encode et soumet lui-même ; aucune synthèse d'heures", async () => {
    const mission = baseMission({
      status: "ENCODING_IN_PROGRESS", allowedActions: ["view_encoding", "edit_encoding", "submit"],
      executedWithoutInstrumentist: { declaredAt: "2026-07-20T12:00:00Z", declaredByName: "Jean Dupont" },
    });
    mockRoutes(mission, baseEncoding({ entries: [], catalog: { items: [], firms: [], interventionTypes: [] }, progress: { interventionCount: 0, encodedInterventionCount: 0, materialLineCount: 0 } }));
    renderPage();

    expect(await screen.findByTestId("interventions-section-stub")).toHaveTextContent("editable");
    expect(interventionsSectionProps).toHaveBeenLastCalledWith(expect.objectContaining({ canEdit: true, canSubmit: true, submitLabel: "Soumettre l'encodage" }));
    expect(screen.getByTestId("surgeon-encoding-draft")).toHaveTextContent("rien n'est transmis au manager avant « Soumettre l'encodage »");
    expect(screen.getByTestId("surgeon-encoding-state")).toHaveTextContent("Activité réalisée sans instrumentiste");
    expect(screen.getByTestId("surgeon-encoding-without-instrumentist")).toBeInTheDocument();
    expect(screen.queryByTestId("surgeon-encoding-editable")).toBeNull();
    expect(screen.queryByText(/Heures prestées/i)).toBeNull();
  });
});

describe("SurgeonEncodingPage — présence du délégué (D-193)", () => {
  it("affiche l'état servi par le backend : non renseigné n'est jamais une absence", async () => {
    mockRoutes(baseMission(), baseEncoding({ entries: [
      interventionEntry({ id: 1, label: "PTG Medacta", representativePresent: null, representativePresenceRecorded: "NOT_RECORDED", representativePresenceRelevant: true }),
      interventionEntry({ id: 2, label: "PTG Smith & Nephew", representativePresent: null, representativePresenceRecorded: "NOT_RECORDED", representativePresenceRelevant: false }),
    ] }));
    renderPage();

    expect(await screen.findByText("PTG Medacta")).toBeInTheDocument();
    expect(screen.getByText("Délégué non renseigné")).toBeInTheDocument();
    expect(screen.getByText("Délégué non applicable")).toBeInTheDocument();
    expect(screen.queryByText("Délégué absent")).not.toBeInTheDocument();
  });

  it("une réponse historique sur une prestation devenue non pertinente reste affichée, avec sa mention", async () => {
    mockRoutes(baseMission(), baseEncoding({ entries: [
      interventionEntry({ id: 3, label: "PTH Zimmer", representativePresent: true, representativePresenceRecorded: "PRESENT", representativePresenceRelevant: false }),
    ] }));
    renderPage();

    expect(await screen.findByText("PTH Zimmer")).toBeInTheDocument();
    expect(screen.getByText("Délégué présent · Sans incidence selon le paramétrage actuel")).toBeInTheDocument();
    expect(screen.queryByText(/non applicable/)).not.toBeInTheDocument();
  });
});

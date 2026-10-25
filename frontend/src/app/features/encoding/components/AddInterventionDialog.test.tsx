import { describe, it, expect, vi, beforeEach } from "vitest";
import { render, screen, waitFor } from "@testing-library/react";
import userEvent from "@testing-library/user-event";
import { QueryClient, QueryClientProvider } from "@tanstack/react-query";
import AddInterventionDialog from "./AddInterventionDialog";

const apiGetMock = vi.fn();

vi.mock("../../../api/apiClient", () => ({
  apiClient: {
    get: (...args: unknown[]) => apiGetMock(...args),
  },
}));

const TYPES = [
  { id: 1, code: "LCA", label: "Ligamentoplastie croisé antérieur" },
  { id: 2, code: "PTG", label: "Prothèse totale de genou" },
];
const FIRMS = [
  { id: 10, name: "Arthrex", active: true },
  { id: 11, name: "Medacta", active: true },
];

function renderDialog(props: Partial<React.ComponentProps<typeof AddInterventionDialog>> = {}) {
  const client = new QueryClient({ defaultOptions: { queries: { retry: false }, mutations: { retry: false } } });
  const onSubmit = props.onSubmit ?? vi.fn();
  const onSubmitDraft = props.onSubmitDraft ?? vi.fn();
  const onClose = props.onClose ?? vi.fn();
  render(
    <QueryClientProvider client={client}>
      <AddInterventionDialog
        open
        loadingIntervention={false}
        loadingDraft={false}
        interventionTypes={TYPES}
        firms={FIRMS}
        existingCount={2}
        onClose={onClose}
        onSubmit={onSubmit}
        onSubmitDraft={onSubmitDraft}
        {...props}
      />
    </QueryClientProvider>,
  );
  return { onSubmit, onSubmitDraft, onClose };
}

beforeEach(() => {
  apiGetMock.mockReset();
  // GET /api/firms/{id}/service-offerings — vide par défaut (repli sur le catalogue complet).
  apiGetMock.mockImplementation((url: string) => {
    if (url.includes("/service-offerings")) return Promise.resolve({ data: [] });
    if (url.includes("/encoding-context")) return Promise.resolve({ data: { interventionType: TYPES[0], suggestedPrimaryFirm: null, offerings: [] } });
    return Promise.resolve({ data: {} });
  });
});

describe("AddInterventionDialog — parcours firme puis intervention", () => {
  it("étape 1 affiche la recherche de firme, jamais le type d'abord", async () => {
    renderDialog();
    expect(screen.getByText("Étape 1/2 – Avec quelle firme cette intervention a-t-elle été réalisée ?")).toBeInTheDocument();
    expect(screen.getByLabelText("Rechercher une firme")).toBeInTheDocument();
    expect(screen.queryByText("Type d'intervention *")).not.toBeInTheDocument();
  });

  it("la recherche filtre les firmes à la saisie", async () => {
    const user = userEvent.setup();
    renderDialog();

    expect(screen.getByRole("button", { name: "Arthrex" })).toBeInTheDocument();
    expect(screen.getByRole("button", { name: "Medacta" })).toBeInTheDocument();

    await user.type(screen.getByLabelText("Rechercher une firme"), "arth");

    expect(screen.getByRole("button", { name: "Arthrex" })).toBeInTheDocument();
    expect(screen.queryByRole("button", { name: "Medacta" })).not.toBeInTheDocument();
  });

  it("choisir une firme passe à l'étape 2 avec un select de type d'intervention", async () => {
    const user = userEvent.setup();
    renderDialog();

    await user.click(screen.getByRole("button", { name: "Arthrex" }));

    expect(await screen.findByText("Étape 2/2 – Choisir le type d'intervention")).toBeInTheDocument();
    expect(screen.getByText("Arthrex")).toBeInTheDocument();
    const typeSelect = screen.getByRole("combobox", { name: /type d'intervention/i });
    expect(typeSelect).toBeInTheDocument();
  });

  it("envoie interventionTypeId et primaryFirmId après avoir choisi une firme puis un type", async () => {
    const user = userEvent.setup();
    const { onSubmit } = renderDialog();

    await user.click(screen.getByRole("button", { name: "Arthrex" }));
    await screen.findByText("Étape 2/2 – Choisir le type d'intervention");

    await user.click(screen.getByLabelText(/type d'intervention/i));
    await user.click(await screen.findByText("PTG — Prothèse totale de genou"));

    await user.click(screen.getByRole("button", { name: "Ajouter" }));

    expect(onSubmit).toHaveBeenCalledWith({ interventionTypeId: 2, primaryFirmId: 10, orderIndex: 2 });
  });

  it("D-146 bis — aucune option « Aucune firme » : chaque intervention a une firme", async () => {
    renderDialog();

    expect(screen.queryByText(/Aucune firme/)).not.toBeInTheDocument();
    expect(screen.getByRole("button", { name: "Ma firme n'est pas dans la liste" })).toBeInTheDocument();
  });

  it("D-146 bis — firme absente de la liste : nom libre obligatoire, transforme la saisie en demande au manager", async () => {
    const user = userEvent.setup();
    const { onSubmit, onSubmitDraft } = renderDialog();

    await user.click(screen.getByRole("button", { name: "Ma firme n'est pas dans la liste" }));
    const continueButton = screen.getByRole("button", { name: "Continuer avec cette firme" });
    expect(continueButton).toBeDisabled();
    await user.type(screen.getByLabelText("Nom de la firme *"), "  Lima  ");
    await user.click(continueButton);

    await screen.findByText("Étape 2/2 – Choisir le type d'intervention");
    expect(screen.getByText("Lima")).toBeInTheDocument();
    expect(screen.getByText("(à valider par le manager)")).toBeInTheDocument();
    // Pas de type catalogué possible pour une firme inconnue : seule la demande est proposée.
    expect(screen.queryByLabelText(/^Type d'intervention \*$/)).not.toBeInTheDocument();

    const send = screen.getByRole("button", { name: "Envoyer la demande" });
    expect(send).toBeDisabled();
    await user.type(screen.getByLabelText("Type d'intervention souhaité *"), "Prothèse de hanche");
    await user.click(send);

    expect(onSubmit).not.toHaveBeenCalled();
    expect(onSubmitDraft).toHaveBeenCalledWith({
      label: "Prothèse de hanche",
      suggestedCode: undefined,
      comment: undefined,
      proposedFirmName: "Lima",
    });
  });

  it("possibilité de revenir en arrière et changer la firme avant validation", async () => {
    const user = userEvent.setup();
    renderDialog();

    await user.click(screen.getByRole("button", { name: "Arthrex" }));
    await screen.findByText("Étape 2/2 – Choisir le type d'intervention");

    await user.click(screen.getByRole("button", { name: "Changer" }));
    await screen.findByText("Étape 1/2 – Avec quelle firme cette intervention a-t-elle été réalisée ?");

    await user.click(screen.getByRole("button", { name: "Medacta" }));
    await screen.findByText("Étape 2/2 – Choisir le type d'intervention");
    expect(screen.getByText("Medacta")).toBeInTheDocument();
  });

  it("le bouton Ajouter reste désactivé tant qu'aucun type n'est choisi", async () => {
    const user = userEvent.setup();
    renderDialog();

    await user.click(screen.getByRole("button", { name: "Arthrex" }));
    await screen.findByText("Étape 2/2 – Choisir le type d'intervention");

    expect(screen.getByRole("button", { name: "Ajouter" })).toBeDisabled();
  });

  it("quand la firme a des prestations, le select ne propose que ces types", async () => {
    const user = userEvent.setup();
    apiGetMock.mockImplementation((url: string) => {
      if (url.includes("/service-offerings")) {
        return Promise.resolve({ data: [{ id: 501, interventionType: TYPES[0], active: true }] });
      }
      return Promise.resolve({ data: {} });
    });
    renderDialog();

    await user.click(screen.getByRole("button", { name: "Arthrex" }));
    await screen.findByText("Étape 2/2 – Choisir le type d'intervention");
    await waitFor(() => expect(apiGetMock).toHaveBeenCalledWith("/api/firms/10/service-offerings"));

    await user.click(screen.getByLabelText(/type d'intervention/i));
    expect(await screen.findByText("LCA — Ligamentoplastie croisé antérieur")).toBeInTheDocument();
    expect(screen.queryByText("PTG — Prothèse totale de genou")).not.toBeInTheDocument();
    expect(screen.getByText("Intervention absente du catalogue")).toBeInTheDocument();
  });

  it("D-170 — n'affiche jamais une prestation dont l'intervention est désactivée dans le référentiel", async () => {
    const user = userEvent.setup();
    apiGetMock.mockImplementation((url: string) => {
      if (url.includes("/service-offerings")) {
        return Promise.resolve({ data: [
          { id: 501, interventionType: { ...TYPES[0], active: false }, active: true },
          { id: 502, interventionType: { ...TYPES[1], active: true }, active: true },
        ] });
      }
      return Promise.resolve({ data: {} });
    });
    renderDialog();

    await user.click(screen.getByRole("button", { name: "Arthrex" }));
    await waitFor(() => expect(apiGetMock).toHaveBeenCalledWith("/api/firms/10/service-offerings"));
    await user.click(screen.getByLabelText(/type d'intervention/i));
    expect(await screen.findByText("PTG — Prothèse totale de genou")).toBeInTheDocument();
    expect(screen.queryByText("LCA — Ligamentoplastie croisé antérieur")).not.toBeInTheDocument();
  });

  it("D-170 — le repli catalogue complet exclut un type dont la prestation est désactivée chez cette firme", async () => {
    const user = userEvent.setup();
    apiGetMock.mockImplementation((url: string) => {
      if (url.includes("/service-offerings")) {
        return Promise.resolve({ data: [{ id: 501, interventionType: { ...TYPES[0], active: true }, active: false }] });
      }
      return Promise.resolve({ data: {} });
    });
    renderDialog();

    await user.click(screen.getByRole("button", { name: "Arthrex" }));
    await waitFor(() => expect(apiGetMock).toHaveBeenCalledWith("/api/firms/10/service-offerings"));
    await user.click(screen.getByLabelText(/type d'intervention/i));
    expect(await screen.findByText("PTG — Prothèse totale de genou")).toBeInTheDocument();
    expect(screen.queryByText("LCA — Ligamentoplastie croisé antérieur")).not.toBeInTheDocument();
  });
});

describe("AddInterventionDialog — intervention absente du catalogue (draft)", () => {
  it("choisir l'option dédiée révèle le libellé libre et appelle onSubmitDraft avec la firme", async () => {
    const user = userEvent.setup();
    const { onSubmitDraft, onSubmit } = renderDialog();

    await user.click(screen.getByRole("button", { name: "Arthrex" }));
    await screen.findByText("Étape 2/2 – Choisir le type d'intervention");

    await user.click(screen.getByLabelText(/type d'intervention/i));
    await user.click(await screen.findByText("Intervention absente du catalogue"));

    expect(await screen.findByLabelText("Type d'intervention souhaité *")).toBeInTheDocument();
    await user.type(screen.getByLabelText("Type d'intervention souhaité *"), "Prothèse épaule inversée");

    await user.click(screen.getByRole("button", { name: "Envoyer la demande" }));

    expect(onSubmitDraft).toHaveBeenCalledWith({
      label: "Prothèse épaule inversée",
      suggestedCode: undefined,
      comment: undefined,
      requestedFirmId: 10,
    });
    expect(onSubmit).not.toHaveBeenCalled();
  });

  it("le bouton Envoyer la demande reste désactivé tant qu'aucun libellé n'est saisi", async () => {
    const user = userEvent.setup();
    renderDialog();

    await user.click(screen.getByRole("button", { name: "Arthrex" }));
    await screen.findByText("Étape 2/2 – Choisir le type d'intervention");
    await user.click(screen.getByLabelText(/type d'intervention/i));
    await user.click(await screen.findByText("Intervention absente du catalogue"));

    expect(await screen.findByRole("button", { name: "Envoyer la demande" })).toBeDisabled();
  });

  it("catalogue vide : affiche un message clair plutôt qu'un fallback texte", async () => {
    const user = userEvent.setup();
    renderDialog({ interventionTypes: [] });

    await user.click(screen.getByRole("button", { name: "Arthrex" }));
    await screen.findByText("Étape 2/2 – Choisir le type d'intervention");

    expect(screen.getByText("Le catalogue est vide pour le moment.")).toBeInTheDocument();
    // L'option "absente du catalogue" reste disponible même sans catalogue.
    await user.click(screen.getByLabelText(/type d'intervention/i));
    expect(screen.getByText("Intervention absente du catalogue")).toBeInTheDocument();
  });
});

describe("AddInterventionDialog — présence d'un délégué (D-092)", () => {
  it("ne pose jamais la question quand la prestation n'en a pas besoin", async () => {
    const user = userEvent.setup();
    apiGetMock.mockImplementation((url: string) => {
      if (url.includes("/service-offerings")) {
        return Promise.resolve({ data: [{ id: 501, interventionType: TYPES[0], active: true, representativePresenceRelevant: false }] });
      }
      return Promise.resolve({ data: {} });
    });
    const { onSubmit } = renderDialog();

    await user.click(screen.getByRole("button", { name: "Arthrex" }));
    await screen.findByText("Étape 2/2 – Choisir le type d'intervention");
    await user.click(screen.getByLabelText(/type d'intervention/i));
    await user.click(await screen.findByText("LCA — Ligamentoplastie croisé antérieur"));

    expect(screen.queryByText(/délégué/i)).not.toBeInTheDocument();
    await user.click(screen.getByRole("button", { name: "Ajouter" }));
    expect(onSubmit).toHaveBeenCalledWith({ interventionTypeId: 1, primaryFirmId: 10, orderIndex: 2 });
  });

  it("pose la question et bloque la soumission tant qu'elle n'est pas répondue quand la prestation le requiert", async () => {
    const user = userEvent.setup();
    apiGetMock.mockImplementation((url: string) => {
      if (url.includes("/service-offerings")) {
        return Promise.resolve({ data: [{ id: 501, interventionType: TYPES[0], active: true, representativePresenceRelevant: true }] });
      }
      return Promise.resolve({ data: {} });
    });
    const { onSubmit } = renderDialog();

    await user.click(screen.getByRole("button", { name: "Arthrex" }));
    await screen.findByText("Étape 2/2 – Choisir le type d'intervention");
    await user.click(screen.getByLabelText(/type d'intervention/i));
    await user.click(await screen.findByText("LCA — Ligamentoplastie croisé antérieur"));

    expect(await screen.findByText("Un délégué de Arthrex était-il présent ?")).toBeInTheDocument();
    expect(screen.getByRole("button", { name: "Ajouter" })).toBeDisabled();
    expect(screen.getByText("Indiquez si un délégué de Arthrex était présent.")).toBeInTheDocument();

    await user.click(screen.getByText("Oui"));
    await user.click(screen.getByRole("button", { name: "Ajouter" }));

    expect(onSubmit).toHaveBeenCalledWith({ interventionTypeId: 1, primaryFirmId: 10, orderIndex: 2, representativePresent: true });
  });

  it("répondre Non envoie representativePresent=false", async () => {
    const user = userEvent.setup();
    apiGetMock.mockImplementation((url: string) => {
      if (url.includes("/service-offerings")) {
        return Promise.resolve({ data: [{ id: 501, interventionType: TYPES[0], active: true, representativePresenceRelevant: true }] });
      }
      return Promise.resolve({ data: {} });
    });
    const { onSubmit } = renderDialog();

    await user.click(screen.getByRole("button", { name: "Arthrex" }));
    await screen.findByText("Étape 2/2 – Choisir le type d'intervention");
    await user.click(screen.getByLabelText(/type d'intervention/i));
    await user.click(await screen.findByText("LCA — Ligamentoplastie croisé antérieur"));

    await user.click(await screen.findByText("Non"));
    await user.click(screen.getByRole("button", { name: "Ajouter" }));

    expect(onSubmit).toHaveBeenCalledWith({ interventionTypeId: 1, primaryFirmId: 10, orderIndex: 2, representativePresent: false });
  });

  it("changer de type d'une prestation non pertinente vers une prestation pertinente fait apparaître la question, sans valeur préremplie", async () => {
    const user = userEvent.setup();
    apiGetMock.mockImplementation((url: string) => {
      if (url.includes("/service-offerings")) {
        return Promise.resolve({
          data: [
            { id: 501, interventionType: TYPES[0], active: true, representativePresenceRelevant: false },
            { id: 502, interventionType: TYPES[1], active: true, representativePresenceRelevant: true },
          ],
        });
      }
      return Promise.resolve({ data: {} });
    });
    const { onSubmit } = renderDialog();

    await user.click(screen.getByRole("button", { name: "Arthrex" }));
    await screen.findByText("Étape 2/2 – Choisir le type d'intervention");
    await user.click(screen.getByLabelText(/type d'intervention/i));
    await user.click(await screen.findByText("LCA — Ligamentoplastie croisé antérieur"));
    expect(screen.queryByText(/délégué/i)).not.toBeInTheDocument();

    await user.click(screen.getByLabelText(/type d'intervention/i));
    await user.click(await screen.findByText("PTG — Prothèse totale de genou"));

    expect(await screen.findByText("Un délégué de Arthrex était-il présent ?")).toBeInTheDocument();
    expect(screen.getByRole("button", { name: "Ajouter" })).toBeDisabled();

    await user.click(screen.getByText("Oui"));
    await user.click(screen.getByRole("button", { name: "Ajouter" }));
    expect(onSubmit).toHaveBeenCalledWith({ interventionTypeId: 2, primaryFirmId: 10, orderIndex: 2, representativePresent: true });
  });

  it("changer de type d'une prestation pertinente vers une prestation non pertinente fait disparaître la question et n'envoie plus representativePresent", async () => {
    const user = userEvent.setup();
    apiGetMock.mockImplementation((url: string) => {
      if (url.includes("/service-offerings")) {
        return Promise.resolve({
          data: [
            { id: 501, interventionType: TYPES[0], active: true, representativePresenceRelevant: true },
            { id: 502, interventionType: TYPES[1], active: true, representativePresenceRelevant: false },
          ],
        });
      }
      return Promise.resolve({ data: {} });
    });
    const { onSubmit } = renderDialog();

    await user.click(screen.getByRole("button", { name: "Arthrex" }));
    await screen.findByText("Étape 2/2 – Choisir le type d'intervention");
    await user.click(screen.getByLabelText(/type d'intervention/i));
    await user.click(await screen.findByText("LCA — Ligamentoplastie croisé antérieur"));
    await user.click(await screen.findByText("Oui"));

    await user.click(screen.getByLabelText(/type d'intervention/i));
    await user.click(await screen.findByText("PTG — Prothèse totale de genou"));

    expect(screen.queryByText(/délégué/i)).not.toBeInTheDocument();
    await user.click(screen.getByRole("button", { name: "Ajouter" }));
    expect(onSubmit).toHaveBeenCalledWith({ interventionTypeId: 2, primaryFirmId: 10, orderIndex: 2 });
  });

  it("changer de firme (ConMed → Smith & Nephew) ne réutilise jamais l'ancienne réponse sur une prestation pourtant toujours pertinente", async () => {
    const user = userEvent.setup();
    apiGetMock.mockImplementation((url: string) => {
      if (url.includes("/firms/10/service-offerings")) {
        return Promise.resolve({ data: [{ id: 501, interventionType: TYPES[0], active: true, representativePresenceRelevant: true }] });
      }
      if (url.includes("/firms/11/service-offerings")) {
        return Promise.resolve({ data: [{ id: 502, interventionType: TYPES[0], active: true, representativePresenceRelevant: true }] });
      }
      return Promise.resolve({ data: {} });
    });
    const { onSubmit } = renderDialog();

    await user.click(screen.getByRole("button", { name: "Arthrex" }));
    await screen.findByText("Étape 2/2 – Choisir le type d'intervention");
    await user.click(screen.getByLabelText(/type d'intervention/i));
    await user.click(await screen.findByText("LCA — Ligamentoplastie croisé antérieur"));
    await user.click(await screen.findByText("Oui"));
    expect(await screen.findByText("Un délégué de Arthrex était-il présent ?")).toBeInTheDocument();

    await user.click(screen.getByRole("button", { name: "Changer" }));
    await screen.findByText("Étape 1/2 – Avec quelle firme cette intervention a-t-elle été réalisée ?");
    await user.click(screen.getByRole("button", { name: "Medacta" }));
    await screen.findByText("Étape 2/2 – Choisir le type d'intervention");
    await user.click(screen.getByLabelText(/type d'intervention/i));
    await user.click(await screen.findByText("LCA — Ligamentoplastie croisé antérieur"));

    expect(await screen.findByText("Un délégué de Medacta était-il présent ?")).toBeInTheDocument();
    expect(screen.getByRole("button", { name: "Ajouter" })).toBeDisabled();

    await user.click(screen.getByText("Non"));
    await user.click(screen.getByRole("button", { name: "Ajouter" }));
    expect(onSubmit).toHaveBeenCalledWith({ interventionTypeId: 1, primaryFirmId: 11, orderIndex: 2, representativePresent: false });
  });
});

describe("AddInterventionDialog — tarification firme conditionnée à un choix obligatoire", () => {
  const CHOICE_GROUP = {
    id: 900,
    question: "Quel implant intersomatique a été utilisé ?",
    options: [
      { id: 1, label: "Signature", active: true },
      { id: 2, label: "Altera", active: true },
    ],
  };

  it("ne pose jamais la question quand la prestation n'a aucun groupe de choix", async () => {
    const user = userEvent.setup();
    apiGetMock.mockImplementation((url: string) => {
      if (url.includes("/service-offerings")) {
        return Promise.resolve({ data: [{ id: 501, interventionType: TYPES[0], active: true, representativePresenceRelevant: false, choiceGroup: null }] });
      }
      return Promise.resolve({ data: {} });
    });
    const { onSubmit } = renderDialog();

    await user.click(screen.getByRole("button", { name: "Arthrex" }));
    await screen.findByText("Étape 2/2 – Choisir le type d'intervention");
    await user.click(screen.getByLabelText(/type d'intervention/i));
    await user.click(await screen.findByText("LCA — Ligamentoplastie croisé antérieur"));

    expect(screen.queryByText(CHOICE_GROUP.question)).not.toBeInTheDocument();
    await user.click(screen.getByRole("button", { name: "Ajouter" }));
    expect(onSubmit).toHaveBeenCalledWith({ interventionTypeId: 1, primaryFirmId: 10, orderIndex: 2 });
  });

  it("pose la question configurée par le manager et bloque la soumission tant qu'aucune option n'est choisie", async () => {
    const user = userEvent.setup();
    apiGetMock.mockImplementation((url: string) => {
      if (url.includes("/service-offerings")) {
        return Promise.resolve({ data: [{ id: 501, interventionType: TYPES[0], active: true, representativePresenceRelevant: false, choiceGroup: CHOICE_GROUP }] });
      }
      return Promise.resolve({ data: {} });
    });
    const { onSubmit } = renderDialog();

    await user.click(screen.getByRole("button", { name: "Arthrex" }));
    await screen.findByText("Étape 2/2 – Choisir le type d'intervention");
    await user.click(screen.getByLabelText(/type d'intervention/i));
    await user.click(await screen.findByText("LCA — Ligamentoplastie croisé antérieur"));

    expect(await screen.findByText(`${CHOICE_GROUP.question} *`)).toBeInTheDocument();
    expect(screen.getByRole("button", { name: "Signature" })).toBeInTheDocument();
    expect(screen.getByRole("button", { name: "Altera" })).toBeInTheDocument();
    // Jamais un montant affiché à l'instrumentiste.
    expect(screen.queryByText(/€/)).not.toBeInTheDocument();
    expect(screen.getByRole("button", { name: "Ajouter" })).toBeDisabled();

    await user.click(screen.getByRole("button", { name: "Signature" }));
    await user.click(screen.getByRole("button", { name: "Ajouter" }));

    expect(onSubmit).toHaveBeenCalledWith({ interventionTypeId: 1, primaryFirmId: 10, orderIndex: 2, selectedChoiceOptionId: 1 });
  });

  it("changer de type vers une prestation sans groupe fait disparaître la question et n'envoie plus selectedChoiceOptionId", async () => {
    const user = userEvent.setup();
    apiGetMock.mockImplementation((url: string) => {
      if (url.includes("/service-offerings")) {
        return Promise.resolve({
          data: [
            { id: 501, interventionType: TYPES[0], active: true, representativePresenceRelevant: false, choiceGroup: CHOICE_GROUP },
            { id: 502, interventionType: TYPES[1], active: true, representativePresenceRelevant: false, choiceGroup: null },
          ],
        });
      }
      return Promise.resolve({ data: {} });
    });
    const { onSubmit } = renderDialog();

    await user.click(screen.getByRole("button", { name: "Arthrex" }));
    await screen.findByText("Étape 2/2 – Choisir le type d'intervention");
    await user.click(screen.getByLabelText(/type d'intervention/i));
    await user.click(await screen.findByText("LCA — Ligamentoplastie croisé antérieur"));
    await user.click(await screen.findByRole("button", { name: "Altera" }));

    await user.click(screen.getByLabelText(/type d'intervention/i));
    await user.click(await screen.findByText("PTG — Prothèse totale de genou"));

    expect(screen.queryByText(CHOICE_GROUP.question)).not.toBeInTheDocument();
    await user.click(screen.getByRole("button", { name: "Ajouter" }));
    expect(onSubmit).toHaveBeenCalledWith({ interventionTypeId: 2, primaryFirmId: 10, orderIndex: 2 });
  });
});

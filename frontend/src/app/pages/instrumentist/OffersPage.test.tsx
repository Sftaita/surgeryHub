import { describe, it, expect, vi, beforeEach } from "vitest";
import { render, screen, waitFor, within } from "@testing-library/react";
import userEvent from "@testing-library/user-event";
import { QueryClient, QueryClientProvider } from "@tanstack/react-query";
import { MemoryRouter } from "react-router-dom";
import OffersPage from "./OffersPage";

const fetchOffersMock = vi.fn();
const claimMissionMock = vi.fn();
const markOffersSeenMock = vi.fn();
const removeMyAbsenceDayMock = vi.fn();
const toastSuccessMock = vi.fn();
const toastWarningMock = vi.fn();
const toastErrorMock = vi.fn();

vi.mock("../../features/missions/api/missions.api", () => ({
  fetchInstrumentistOffersWithFallback: (...args: unknown[]) => fetchOffersMock(...args),
  claimMission: (...args: unknown[]) => claimMissionMock(...args),
  markOffersSeen: (...args: unknown[]) => markOffersSeenMock(...args),
}));

vi.mock("../../features/self-absences/api/selfAbsences.api", () => ({
  removeMyAbsenceDay: (...args: unknown[]) => removeMyAbsenceDayMock(...args),
}));

vi.mock("../../ui/toast/useToast", () => ({
  useToast: () => ({ success: toastSuccessMock, warning: toastWarningMock, error: toastErrorMock }),
}));

vi.mock("../../auth/AuthContext", () => ({
  useAuth: () => ({ state: { status: "authenticated", user: { id: 1, role: "INSTRUMENTIST" } } }),
}));

vi.mock("../../features/missions/sync/missionSyncBus", () => ({
  requestMissionSync: vi.fn(),
}));

const declineMissionOfferMock = vi.fn();
vi.mock("../../features/missions/dispatch/missionDispatch.api", () => ({
  declineMissionOffer: (...args: unknown[]) => declineMissionOfferMock(...args),
}));

function makeMission(overrides: Partial<any> = {}) {
  return {
    id: 1,
    type: "BLOCK",
    startAt: "2026-07-05T07:30:00Z",
    endAt: "2026-07-05T15:30:00Z",
    site: { id: 1, name: "CHU Brugmann", address: "Site Victor Horta" },
    surgeon: { id: 2, firstname: "Anouk", lastname: "Peeters" },
    allowedActions: ["claim"],
    ...overrides,
  };
}

function renderPage(client?: QueryClient) {
  const queryClient = client ?? new QueryClient({ defaultOptions: { queries: { retry: false }, mutations: { retry: false } } });
  return render(
    <MemoryRouter>
      <QueryClientProvider client={queryClient}>
        <OffersPage />
      </QueryClientProvider>
    </MemoryRouter>,
  );
}

beforeEach(() => {
  fetchOffersMock.mockReset();
  claimMissionMock.mockReset();
  markOffersSeenMock.mockReset().mockResolvedValue(undefined);
  removeMyAbsenceDayMock.mockReset();
  toastSuccessMock.mockClear();
  toastWarningMock.mockClear();
  toastErrorMock.mockClear();
});

/** BUG A (2026-09-09) — the exact structured 409 shape MissionClaimIneligibleException produces. */
function makeAbsenceConflictError(overrides: Partial<any> = {}) {
  return {
    response: {
      status: 409,
      data: {
        error: {
          status: 409,
          code: "MISSION_CLAIM_INELIGIBLE",
          message: "Absent ce jour",
          reason: "ABSENT",
          date: "2026-09-11",
          absenceId: 123,
          absenceDateStart: "2026-09-11",
          absenceDateEnd: "2026-09-11",
          ...overrides,
        },
      },
    },
  };
}

describe("OffersPage", () => {
  it("affiche les 3 chips de filtre avec des libellés correspondant au modèle réel (pas 'Stérilisation')", async () => {
    fetchOffersMock.mockResolvedValue({ items: [] });
    renderPage();

    expect(await screen.findByRole("button", { name: "Toutes" })).toBeInTheDocument();
    expect(screen.getByRole("button", { name: "Bloc opératoire" })).toBeInTheDocument();
    expect(screen.getByRole("button", { name: "Consultation" })).toBeInTheDocument();
    expect(screen.queryByText("Stérilisation")).not.toBeInTheDocument();
  });

  it("filtre les offres par type au clic sur un chip", async () => {
    fetchOffersMock.mockResolvedValue({
      items: [
        makeMission({ id: 1, type: "BLOCK", site: { id: 1, name: "Site Bloc" } }),
        makeMission({ id: 2, type: "CONSULTATION", site: { id: 2, name: "Site Consult" } }),
      ],
    });
    const user = userEvent.setup();
    renderPage();

    expect(await screen.findByText("Site Bloc")).toBeInTheDocument();
    expect(screen.getByText("Site Consult")).toBeInTheDocument();

    await user.click(screen.getByRole("button", { name: "Consultation" }));

    expect(screen.queryByText("Site Bloc")).not.toBeInTheDocument();
    expect(screen.getByText("Site Consult")).toBeInTheDocument();
  });

  it("ne propose pas de bouton Refuser pour une offre du pool (seule une demande nominative se refuse, D-125)", async () => {
    fetchOffersMock.mockResolvedValue({ items: [makeMission()] });
    renderPage();

    await screen.findByText("CHU Brugmann");
    expect(screen.queryByRole("button", { name: /refuser/i })).not.toBeInTheDocument();
  });

  it("après prise, affiche la confirmation au lieu de faire disparaître la carte", async () => {
    const mission = makeMission();
    fetchOffersMock.mockResolvedValue({ items: [mission] });
    claimMissionMock.mockResolvedValue(mission);
    const user = userEvent.setup();
    renderPage();

    await screen.findByText("CHU Brugmann");
    await user.click(screen.getByRole("button", { name: "Prendre la mission" }));

    await waitFor(() => expect(claimMissionMock).toHaveBeenCalledWith(1));
    expect(await screen.findByText("Ajoutée à votre planning")).toBeInTheDocument();
    expect(screen.getByText("CHU Brugmann")).toBeInTheDocument();
    expect(screen.getByText("Attribuée")).toBeInTheDocument();
  });

  it("affiche l'état vide quand aucune offre n'est disponible", async () => {
    fetchOffersMock.mockResolvedValue({ items: [] });
    renderPage();

    expect(await screen.findByText("Aucune offre disponible")).toBeInTheDocument();
  });

  it("affiche la photo du chirurgien quand profilePicturePath est renseigné", async () => {
    fetchOffersMock.mockResolvedValue({
      items: [makeMission({ surgeon: { id: 2, firstname: "Anouk", lastname: "Peeters", profilePicturePath: "/uploads/profile-pictures/surgeon-2.jpg" } })],
    });
    renderPage();

    const img = await screen.findByAltText("Dr. Anouk Peeters");
    expect(img.tagName).toBe("IMG");
    expect((img as HTMLImageElement).src).toContain("/uploads/profile-pictures/surgeon-2.jpg");
  });

  it("affiche les initiales quand le chirurgien n'a pas de photo", async () => {
    fetchOffersMock.mockResolvedValue({
      items: [makeMission({ surgeon: { id: 2, firstname: "Anouk", lastname: "Peeters", profilePicturePath: null } })],
    });
    renderPage();

    await screen.findByText("CHU Brugmann");
    expect(screen.queryByAltText("Dr. Anouk Peeters")).not.toBeInTheDocument();
    expect(screen.getByText("DP")).toBeInTheDocument();
  });
});

describe("OffersPage — demande nominative du manager (D-125)", () => {
  const personal = () => makeMission({ id: 77, allowedActions: ["view", "claim", "decline_offer"] });

  it("identifie la demande personnelle : « Pour vous », « Accepter la mission » et « Refuser »", async () => {
    fetchOffersMock.mockResolvedValue({ items: [personal()] });
    renderPage();

    await screen.findByText("CHU Brugmann");
    expect(screen.getByText("Pour vous")).toBeInTheDocument();
    expect(screen.getByRole("button", { name: "Accepter la mission" })).toBeInTheDocument();
    expect(screen.getByRole("button", { name: "Refuser" })).toBeInTheDocument();
  });

  it("accepter = le claim existant", async () => {
    const mission = personal();
    fetchOffersMock.mockResolvedValue({ items: [mission] });
    claimMissionMock.mockResolvedValue(mission);
    const user = userEvent.setup();
    renderPage();

    await user.click(await screen.findByRole("button", { name: "Accepter la mission" }));
    await waitFor(() => expect(claimMissionMock).toHaveBeenCalledWith(77));
    expect(declineMissionOfferMock).not.toHaveBeenCalled();
  });

  it("refuser — confirmation explicite, puis appel decline-offer, jamais un claim", async () => {
    fetchOffersMock.mockResolvedValue({ items: [personal()] });
    declineMissionOfferMock.mockResolvedValue(undefined);
    const user = userEvent.setup();
    renderPage();

    await user.click(await screen.findByRole("button", { name: "Refuser" }));
    expect(declineMissionOfferMock).not.toHaveBeenCalled();
    const dialog = await screen.findByRole("dialog");
    expect(dialog).toHaveTextContent("Refuser cette mission ?");
    await user.click(within(dialog).getByRole("button", { name: "Refuser" }));

    await waitFor(() => expect(declineMissionOfferMock).toHaveBeenCalledWith(77));
    expect(claimMissionMock).not.toHaveBeenCalled();
    await waitFor(() => expect(toastSuccessMock).toHaveBeenCalledWith("Demande refusée. Le manager est prévenu."));
  });
});

describe("OffersPage — libellés : demande du manager vs priorité de reprise de salle (D-177)", () => {
  const ordinary = () => makeMission({ id: 77, allowedActions: ["view", "claim", "decline_offer"], targetedOffer: { status: "PENDING", instrumentist: null, offeredAt: null, declinedAt: null, priority: false } });
  const priority = () => makeMission({ id: 78, allowedActions: ["view", "claim", "decline_offer"], targetedOffer: { status: "PENDING", instrumentist: null, offeredAt: null, declinedAt: null, priority: true, expiresAt: "2026-07-04T10:00:00Z" } });

  it("demande ordinaire : proposée par le manager, qui est prévenu du refus", async () => {
    fetchOffersMock.mockResolvedValue({ items: [ordinary()] });
    declineMissionOfferMock.mockResolvedValue(undefined);
    const user = userEvent.setup();
    renderPage();

    expect(await screen.findByText("Le manager vous propose cette mission personnellement.")).toBeInTheDocument();
    expect(screen.queryByText(/Reprise de salle/)).not.toBeInTheDocument();
    await user.click(screen.getByRole("button", { name: "Refuser" }));
    const dialog = await screen.findByRole("dialog");
    expect(dialog).toHaveTextContent("Le manager sera prévenu et pourra la proposer à quelqu'un d'autre.");
    await user.click(within(dialog).getByRole("button", { name: "Refuser" }));
    await waitFor(() => expect(toastSuccessMock).toHaveBeenCalledWith("Demande refusée. Le manager est prévenu."));
  });

  it("priorité de reprise : jamais présentée comme une demande du manager ; le refus ouvre la mission aux autres", async () => {
    fetchOffersMock.mockResolvedValue({ items: [priority()] });
    declineMissionOfferMock.mockResolvedValue(undefined);
    const user = userEvent.setup();
    renderPage();

    expect(await screen.findByText("Reprise de salle : cette mission vous est proposée en priorité, comme instrumentiste habituel(le) de ce créneau.")).toBeInTheDocument();
    expect(screen.queryByText("Le manager vous propose cette mission personnellement.")).not.toBeInTheDocument();
    await user.click(screen.getByRole("button", { name: "Refuser" }));
    const dialog = await screen.findByRole("dialog");
    expect(dialog).toHaveTextContent("Votre priorité prend fin : la mission sera proposée immédiatement aux autres instrumentistes éligibles.");
    expect(dialog).not.toHaveTextContent("Le manager sera prévenu");
    await user.click(within(dialog).getByRole("button", { name: "Refuser" }));
    await waitFor(() => expect(declineMissionOfferMock).toHaveBeenCalledWith(78));
    await waitFor(() => expect(toastSuccessMock).toHaveBeenCalledWith("Priorité refusée. La mission est proposée aux autres instrumentistes."));
  });
});

describe("OffersPage — remise à zéro du badge non-lu (Lot 6, audit PWA/mobile/admin 2026-07-29)", () => {
  it("appelle markOffersSeen après un chargement réussi", async () => {
    fetchOffersMock.mockResolvedValue({ items: [makeMission()] });
    renderPage();

    await screen.findByText("CHU Brugmann");
    await waitFor(() => expect(markOffersSeenMock).toHaveBeenCalledTimes(1));
  });

  it("appelle markOffersSeen même quand la liste est vide (un chargement réussi reste un chargement réussi)", async () => {
    fetchOffersMock.mockResolvedValue({ items: [] });
    renderPage();

    await waitFor(() => expect(markOffersSeenMock).toHaveBeenCalledTimes(1));
  });

  it("n'appelle markOffersSeen qu'une seule fois par montage, pas à chaque re-render", async () => {
    fetchOffersMock.mockResolvedValue({ items: [makeMission()] });
    renderPage();

    await screen.findByText("CHU Brugmann");
    await waitFor(() => expect(markOffersSeenMock).toHaveBeenCalledTimes(1));

    // Laisse le temps à un éventuel second appel non désiré de se produire.
    await new Promise((r) => setTimeout(r, 50));
    expect(markOffersSeenMock).toHaveBeenCalledTimes(1);
  });

  it("un échec de markOffersSeen ne casse pas l'écran (best-effort)", async () => {
    fetchOffersMock.mockResolvedValue({ items: [makeMission()] });
    markOffersSeenMock.mockRejectedValue(new Error("network"));
    renderPage();

    expect(await screen.findByText("CHU Brugmann")).toBeInTheDocument();
  });

  /**
   * Revue post-rapport (2026-07-29) : preuve explicite que markOffersSeen n'est
   * jamais appelé quand le CHARGEMENT lui-même échoue — une erreur réseau ne doit
   * jamais remettre le badge à zéro côté client (et ne doit surtout pas déclencher
   * le checkpoint serveur alors que l'utilisateur n'a rien vu).
   */
  it("n'appelle jamais markOffersSeen si le chargement de la liste échoue", async () => {
    fetchOffersMock.mockRejectedValue(new Error("network down"));
    renderPage();

    await waitFor(() => expect(fetchOffersMock).toHaveBeenCalled());
    await new Promise((r) => setTimeout(r, 50));
    expect(markOffersSeenMock).not.toHaveBeenCalled();
  });

  /**
   * Un simple préchargement React Query (ex: un autre écran qui pré-remplit le cache
   * de la clé ["missions","offers"]) ne doit jamais marquer les offres comme vues —
   * seul un montage RÉEL de OffersPage (l'utilisateur consulte effectivement l'écran)
   * doit déclencher le checkpoint. Ce test précharge le cache sans jamais monter
   * OffersPage, et prouve qu'aucun appel n'a lieu.
   */
  it("un simple préchargement React Query de la clé offres ne marque rien comme vu (aucun montage de la page)", async () => {
    const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });
    await client.prefetchQuery({
      queryKey: ["missions", "offers"],
      queryFn: () => fetchOffersMock.mockResolvedValue({ items: [makeMission()] })(),
    });

    expect(markOffersSeenMock).not.toHaveBeenCalled();
  });

  it("le timestamp n'est mis à jour que par un montage réel de l'écran Offres, pas par la simple présence de données en cache", async () => {
    const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });
    // Simule des données déjà en cache (ex: préchargées ailleurs) avant que
    // l'utilisateur n'ouvre réellement l'écran.
    client.setQueryData(["missions", "offers"], { items: [makeMission()] });
    fetchOffersMock.mockResolvedValue({ items: [makeMission()] });
    expect(markOffersSeenMock).not.toHaveBeenCalled();

    // Seul le montage réel de la page (navigation effective de l'utilisateur)
    // déclenche le checkpoint — même si les données étaient déjà disponibles.
    renderPage(client);
    await screen.findByText("CHU Brugmann");
    await waitFor(() => expect(markOffersSeenMock).toHaveBeenCalledTimes(1));
  });
});

describe("OffersPage — claim bloqué par une absence (BUG A, 2026-09-09)", () => {
  it("affiche une modal explicative (jamais le toast générique) sur un 409 MISSION_CLAIM_INELIGIBLE/ABSENT", async () => {
    fetchOffersMock.mockResolvedValue({ items: [makeMission()] });
    claimMissionMock.mockRejectedValue(makeAbsenceConflictError());
    const user = userEvent.setup();
    renderPage();

    await screen.findByText("CHU Brugmann");
    await user.click(screen.getByRole("button", { name: "Prendre la mission" }));

    expect(await screen.findByText("Impossible de prendre cette mission")).toBeInTheDocument();
    expect(screen.getByText(/absent\(e\) le 11 septembre 2026/i)).toBeInTheDocument();
    expect(toastWarningMock).not.toHaveBeenCalled();
    expect(toastErrorMock).not.toHaveBeenCalled();
  });

  it("propose \"Retirer l'absence\" pour une absence d'un seul jour", async () => {
    fetchOffersMock.mockResolvedValue({ items: [makeMission()] });
    claimMissionMock.mockRejectedValue(makeAbsenceConflictError());
    const user = userEvent.setup();
    renderPage();

    await screen.findByText("CHU Brugmann");
    await user.click(screen.getByRole("button", { name: "Prendre la mission" }));

    expect(await screen.findByText("Retirer cette absence afin de pouvoir prendre cette mission ?")).toBeInTheDocument();
    expect(screen.getByRole("button", { name: "Retirer l'absence" })).toBeInTheDocument();
  });

  it("propose de ne retirer qu'un seul jour quand l'absence couvre une période plus large", async () => {
    fetchOffersMock.mockResolvedValue({ items: [makeMission()] });
    claimMissionMock.mockRejectedValue(makeAbsenceConflictError({ absenceDateStart: "2026-09-10", absenceDateEnd: "2026-09-15" }));
    const user = userEvent.setup();
    renderPage();

    await screen.findByText("CHU Brugmann");
    await user.click(screen.getByRole("button", { name: "Prendre la mission" }));

    expect(await screen.findByText(/absent\(e\) du 10 septembre au 15 septembre 2026/i)).toBeInTheDocument();
    expect(screen.getByRole("button", { name: "Retirer uniquement le 11 septembre" })).toBeInTheDocument();
  });

  it("Annuler ferme la modal sans jamais appeler removeMyAbsenceDay", async () => {
    fetchOffersMock.mockResolvedValue({ items: [makeMission()] });
    claimMissionMock.mockRejectedValue(makeAbsenceConflictError());
    const user = userEvent.setup();
    renderPage();

    await screen.findByText("CHU Brugmann");
    await user.click(screen.getByRole("button", { name: "Prendre la mission" }));
    await screen.findByText("Impossible de prendre cette mission");

    await user.click(screen.getByRole("button", { name: "Annuler" }));

    await waitFor(() => expect(screen.queryByText("Impossible de prendre cette mission")).not.toBeInTheDocument());
    expect(removeMyAbsenceDayMock).not.toHaveBeenCalled();
  });

  it("confirmer appelle removeMyAbsenceDay avec l'absence et la date exactes, affiche le succès, et ne re-claim jamais automatiquement", async () => {
    fetchOffersMock.mockResolvedValue({ items: [makeMission()] });
    claimMissionMock.mockRejectedValue(makeAbsenceConflictError({ absenceId: 456, date: "2026-09-11" }));
    removeMyAbsenceDayMock.mockResolvedValue({ removedDate: "2026-09-11", remainingAbsences: [] });
    const user = userEvent.setup();
    renderPage();

    await screen.findByText("CHU Brugmann");
    await user.click(screen.getByRole("button", { name: "Prendre la mission" }));
    await screen.findByText("Impossible de prendre cette mission");

    await user.click(screen.getByRole("button", { name: "Retirer l'absence" }));

    await waitFor(() => expect(removeMyAbsenceDayMock).toHaveBeenCalledWith(456, "2026-09-11"));
    await waitFor(() => expect(screen.queryByText("Impossible de prendre cette mission")).not.toBeInTheDocument());
    expect(toastSuccessMock).toHaveBeenCalled();
    // §16 — jamais de claim automatique après le retrait : un seul appel, celui du clic initial.
    expect(claimMissionMock).toHaveBeenCalledTimes(1);
  });

  it("un échec de removeMyAbsenceDay affiche une erreur et garde la modal exploitable (pas de fermeture silencieuse)", async () => {
    fetchOffersMock.mockResolvedValue({ items: [makeMission()] });
    claimMissionMock.mockRejectedValue(makeAbsenceConflictError());
    removeMyAbsenceDayMock.mockRejectedValue(new Error("network"));
    const user = userEvent.setup();
    renderPage();

    await screen.findByText("CHU Brugmann");
    await user.click(screen.getByRole("button", { name: "Prendre la mission" }));
    await screen.findByText("Impossible de prendre cette mission");

    await user.click(screen.getByRole("button", { name: "Retirer l'absence" }));

    await waitFor(() => expect(toastErrorMock).toHaveBeenCalled());
    expect(screen.getByText("Impossible de prendre cette mission")).toBeInTheDocument();
  });

  it("offre perdue ou retirée (403) : message clair, et on reste sur ses offres (BL-134)", async () => {
    fetchOffersMock.mockResolvedValue({ items: [makeMission()], total: 1 });
    claimMissionMock.mockRejectedValue({ response: { status: 403 } });
    renderPage();
    await userEvent.click(await screen.findByRole("button", { name: "Prendre la mission" }));
    await waitFor(() => expect(toastWarningMock).toHaveBeenCalledWith("Cette offre n'est plus disponible pour vous."));
    expect(toastErrorMock).not.toHaveBeenCalled();
    expect(screen.getByText("CHU Brugmann", { exact: false })).toBeInTheDocument();
  });

  it("BL-136 — offre impossible à prendre : la raison, sans bouton ; un congé garde le bouton", async () => {
    fetchOffersMock.mockResolvedValue({ items: [
      makeMission({ id: 1, claimBlock: { code: "SCHEDULE_CONFLICT", message: "Vous êtes déjà occupé(e) à cet horaire.", resolvable: false } }),
      makeMission({ id: 2, claimBlock: { code: "ABSENT", message: "Vous êtes en congé ce jour-là.", resolvable: true } }),
    ], total: 2 });
    renderPage();
    expect(await screen.findByText("Vous êtes déjà occupé(e) à cet horaire. Vous ne pouvez pas prendre cette mission.")).toBeInTheDocument();
    expect(screen.getByText("Vous êtes en congé ce jour-là.")).toBeInTheDocument();
    expect(screen.getAllByRole("button", { name: "Prendre la mission" })).toHaveLength(1);
  });

  it("un 409 générique (autre raison qu'ABSENT) garde le comportement existant (toast, pas de modal)", async () => {
    fetchOffersMock.mockResolvedValue({ items: [makeMission()] });
    claimMissionMock.mockRejectedValue({
      response: { status: 409, data: { error: { status: 409, code: "MISSION_CLAIM_INELIGIBLE", message: "Conflit d'horaire", reason: "SCHEDULE_CONFLICT" } } },
    });
    const user = userEvent.setup();
    renderPage();

    await screen.findByText("CHU Brugmann");
    await user.click(screen.getByRole("button", { name: "Prendre la mission" }));

    await waitFor(() => expect(toastWarningMock).toHaveBeenCalled());
    expect(screen.queryByText("Impossible de prendre cette mission")).not.toBeInTheDocument();
  });
});

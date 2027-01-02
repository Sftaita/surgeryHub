import * as React from "react";
import { NETWORK_FAILURE_MESSAGE, encodingWriteKey, isNetworkFailure } from "../pendingWrites";
import { useMutation, useQueryClient } from "@tanstack/react-query";
import { Box } from "@mui/material";

import type {
  EncodingIntervention,
  CatalogFirm,
  CatalogItem,
  CatalogInterventionType,
  CreateMaterialLineBody,
  PatchMaterialLineBody,
  EncodingMaterialLine,
  MissionEncodingResponse,
  MissionEncodingEntry,
  MissionEncodingInterventionEntry,
  MissionEncodingProgress,
  CreateMaterialItemRequestBody,
  CreateInterventionBody,
  PatchInterventionBody,
  CreateInterventionTypeRequestBody,
} from "../api/encoding.types";
import { useToast } from "../../../ui/toast/useToast";
import {
  createMissionIntervention,
  patchMissionIntervention,
  deleteMissionIntervention,
  createMissionMaterialLine,
  patchMissionMaterialLine,
  deleteMissionMaterialLine,
  createMissionMaterialItemRequest,
  createMissionInterventionTypeRequest,
  isEncodingConcurrentModification,
} from "../api/encoding.api";

import AddInterventionDialog, { type DraftSubmitValues } from "./AddInterventionDialog";
import EditInterventionDialog from "./EditInterventionDialog";
import ConfirmDeleteDialog from "./ConfirmDeleteDialog";
import ConfirmChoiceChangeDialog from "./ConfirmChoiceChangeDialog";
import MaterialWizard, { type MaterialTarget } from "./MaterialWizard";
import EditMaterialLineDialog from "./EditMaterialLineDialog";
import MaterialItemRequestDialog from "./MaterialItemRequestDialog";
import { EncodingProgress } from "./EncodingProgress";
import { changedIntervention, interventionFields, lineFields, marks, newDraft, newIntervention, newLine, newRequest, type Mark } from "../offline/entries";
import { newTempId, type NewOp } from "../offline/outbox";
import { useKeep, useOffline } from "../offline/runtime";
import { scrollElementToTop } from "../utils/cardScroll";
import { representativePresence, type RepresentativePresenceDisplay, type RepresentativePresenceTone } from "../representativePresence";

type Props = {
  missionId: number;
  canEdit: boolean;
  entries: MissionEncodingEntry[];
  /**
   * TRANSITOIRE — uniquement pour l'enrichissement Lot 6 (suggestedMaterials/coherence)
   * d'une entrée INTERVENTION, tant que ces champs n'existent pas encore sur `entries`
   * côté backend (hors périmètre du commit 7 backend). Jamais utilisé pour construire la
   * liste ni son ordre — voir `entries`, seule source de vérité pour le rendu.
   */
  legacyInterventions?: EncodingIntervention[];
  catalog?: { items: CatalogItem[]; firms: CatalogFirm[]; interventionTypes: CatalogInterventionType[] };
  /** Called after any intervention/material mutation succeeds — drives the "Enregistré à" timestamp. */
  onSaved?: () => void;
  /** Autorisation backend (allowedActions "submit") — pilote la présence du pied de
   *  validation, jamais un calcul de complétude côté client (voir onValidate). */
  canSubmit: boolean;
  /** Ouvre le récapitulatif final (SubmitDialog) — jamais de validation directe ici. */
  onValidate: () => void;
  /** D-171 — libellé du bouton du pied (le chirurgien « soumet » au manager). */
  submitLabel?: string;
  /** Compteurs calculés par le backend (même requête que le suivi manager, D-118) :
   *  interventions RÉELLES uniquement — jamais recomptés ici depuis `entries`, qui
   *  contient aussi les drafts (en attente / historique), affichés "hors décompte". */
  progress: MissionEncodingProgress;
  /** D-172 — écran de correction manager (présence du délégué « non renseignée » possible). */
  managerCorrection?: boolean;
  /** D-178 — chirurgien de la mission (`mission.surgeonId` de GET …/encoding) : clé des interventions récentes. */
  surgeonId?: number | null;
  /** D-156 — prestation multi-salles : le pied de validation ouvre la soumission COMMUNE
   *  (toutes les missions de la prestation) ; le libellé le dit. Absent = mission seule. */
  prestationSize?: number;
  /** Complément D-156 — false : aucun ajout ici (intervention, matériel, demande au catalogue),
   *  décidé par le serveur (`prestation.acceptsNewContent`, `otherEncodedMissionIds`). Modifier
   *  ou supprimer l'existant reste possible. */
  allowAdd?: boolean;
  /** Explication affichée quand l'ajout n'est pas proposé ici (null = rien). */
  addNotice?: string | null;
  /** Titre du bac (par défaut « Matériel par intervention »). */
  heading?: string;
  /**
   * Complément D-156 — clé du cache qui porte `entries` (par défaut ["missionEncoding", missionId]).
   * Liste unifiée d'une prestation multi-salles : ["prestationEncoding", …] ; chaque entrée y porte
   * son `missionId`, et toute modification d'un élément existant (matériel compris) est adressée à
   * la mission de cet élément. Les nouvelles interventions vont toujours à `missionId`.
   */
  encodingQueryKey?: readonly unknown[];
};

const GREEN_900 = "#144D38";
const GREEN_800 = "#1F6B4F";
const GREEN_700 = "#2C7D5F";
const GREEN_600 = "#338F6E";
const GREEN_500 = "#42A882";
const GREEN_300 = "#8FDABF";
const GREEN_200 = "#BCE9D6";
const GREEN_100 = "#DDF4EA";
const GREEN_50 = "#EFFAF5";
const GRAY_950 = "#0B1320";
const GRAY_700 = "#3A4754";
const GRAY_500 = "#727E8C";
const GRAY_400 = "#98A2AE";
const GRAY_200 = "#DDE2E8";
const GRAY_150 = "#E7EBEF";
const GRAY_75 = "#F1F4F7";
const AMBER_500 = "#F0A91B";
const AMBER_100 = "#FBEACB";
const AMBER_50 = "#FEF6E7";
const AMBER_700 = "#B7791F";
const BLUE_700 = "#1B5FD0";
const BLUE_100 = "#D6E6FE";
const BLUE_50 = "#EDF4FF";
const RED_700 = "#C62F36";
const RED_100 = "#FAD7D8";
const RED_50 = "#FDEEEE";
const SHADOW_SM = "0 1px 2px rgba(22,32,43,.05), 0 2px 6px rgba(22,32,43,.06)";
const SHADOW_MD = "0 2px 6px rgba(22,32,43,.06), 0 8px 20px rgba(22,32,43,.08)";

function extractErrorMessage(err: any): string {
  if (isNetworkFailure(err)) return NETWORK_FAILURE_MESSAGE;
  return (
    err?.response?.data?.error?.message ??
    err?.response?.data?.message ??
    err?.response?.data?.detail ??
    err?.message ??
    String(err)
  );
}

function displayQty(qty: string): string {
  const n = parseFloat(qty);
  if (!Number.isFinite(n)) return qty;
  return n % 1 === 0 ? String(Math.round(n)) : String(n);
}

function plural(n: number, singular: string, pluralWord: string): string {
  return `${n} ${n > 1 ? pluralWord : singular}`;
}

function sumUnits(lines: EncodingMaterialLine[]): number {
  return lines.reduce((a, l) => a + (parseFloat(l.quantity) || 0), 0);
}

function initials(name: string): string {
  return name.split(/[\s&·-]+/).filter(Boolean).slice(0, 2).map((w) => w[0]).join("").toUpperCase();
}

/** Convention déjà utilisée pour les lignes matériel optimistes (createLineMutation) :
 *  un id négatif = placeholder local, pas encore confirmé par le serveur. */
function isPending(id: number): boolean {
  return id < 0;
}

/** BL-142 — ce qui n'est encore que sur l'appareil ne ressemble jamais à ce qui est enregistré. */
function DeviceMark({ mark, dark }: { mark?: Mark; dark?: boolean }) {
  if (!mark) return null;
  return (
    <Box component="span" data-testid="device-mark" data-state={mark} sx={{
      display: "inline-flex", alignItems: "center", height: 19, px: "8px", ml: dark ? "8px" : 0, borderRadius: "999px", verticalAlign: "middle",
      background: mark === "attention" ? "#FDE8E8" : AMBER_100, color: mark === "attention" ? "#9B1C1C" : GRAY_950, fontSize: 10.5, fontWeight: 800, whiteSpace: "nowrap",
    }}>
      {mark === "attention" ? "À vérifier" : "Sur cet appareil"}
    </Box>
  );
}

/** `intervention-{id}` / `draft-{id}`, `-temp-` pour les entrées optimistes — jamais
 *  seulement `id` : une intervention et un draft peuvent partager le même id numérique
 *  (deux tables, deux séquences indépendantes). */
function entryKey(entry: MissionEncodingEntry): string {
  const prefix = entry.kind === "INTERVENTION" ? "intervention" : "draft";
  return isPending(entry.id) ? `${prefix}-temp-${Math.abs(entry.id)}` : `${prefix}-${entry.id}`;
}

function entryTarget(entry: MissionEncodingEntry): MaterialTarget {
  return { kind: entry.kind, id: entry.id };
}

/** Adapté au bandeau vert foncé (DOCUMENTATION §5) — mêmes règles métier que l'ancien
 *  statusBadge(), teintes ajustées pour rester lisibles sur fond sombre. */
function draftBadge(entry: MissionEncodingEntry): { label: string; bg: string; fg: string } | null {
  if (entry.kind === "INTERVENTION") return null;
  if (entry.status === "KEPT_AS_HISTORY") {
    return { label: "Conservé comme historique", bg: "rgba(255,255,255,.14)", fg: "rgba(255,255,255,.75)" };
  }
  return { label: "En attente de validation manager", bg: "rgba(255,255,255,.16)", fg: AMBER_100 };
}

/** Trouve, en ordre chronologique, la dernière entrée sans matériel — celle que
 *  DOCUMENTATION §11 demande d'ouvrir au chargement. Repli sur la plus récente
 *  (dernière chronologique, affichée en premier une fois la liste inversée) si tout
 *  est déjà encodé ou si la liste est vide. */
function defaultOpenKey(sorted: MissionEncodingEntry[]): string | null {
  if (sorted.length === 0) return null;
  for (let i = sorted.length - 1; i >= 0; i--) {
    if ((sorted[i].materialLines?.length ?? 0) === 0) return entryKey(sorted[i]);
  }
  return entryKey(sorted[sorted.length - 1]);
}

function PlusIcon({ size = 17, stroke = 2.6 }: { size?: number; stroke?: number }) {
  return (
    <svg width={size} height={size} viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth={stroke} strokeLinecap="round">
      <path d="M12 5v14M5 12h14" />
    </svg>
  );
}
function CheckIcon({ size = 19, stroke = 3 }: { size?: number; stroke?: number }) {
  return (
    <svg width={size} height={size} viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth={stroke} strokeLinecap="round" strokeLinejoin="round">
      <path d="m5 13 4 4L19 7" />
    </svg>
  );
}
function ChevronDownIcon({ open }: { open: boolean }) {
  return (
    <svg
      width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth={2.6} strokeLinecap="round" strokeLinejoin="round"
      style={{ transition: "transform 260ms cubic-bezier(.22,1,.36,1)", transform: open ? "rotate(180deg)" : "none" }}
    >
      <path d="m6 9 6 6 6-6" />
    </svg>
  );
}
function TrashIcon() {
  return (
    <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth={2.2} strokeLinecap="round" strokeLinejoin="round">
      <path d="M3 6h18M8 6V4h8v2M6 6l1 14h10l1-14" />
    </svg>
  );
}
function WarnIcon() {
  return (
    <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke={AMBER_700} strokeWidth={2.2} strokeLinecap="round" strokeLinejoin="round">
      <path d="M12 9v4M12 17h.01" /><path d="M10.3 3.9 2.4 18a1.8 1.8 0 0 0 1.6 2.7h16a1.8 1.8 0 0 0 1.6-2.7L13.7 3.9a1.8 1.8 0 0 0-3.4 0Z" />
    </svg>
  );
}

/**
 * D-192 — la suppression d'une intervention supprime aussi son matériel (côté serveur, dans la
 * même transaction) : la confirmation l'annonce, avec le nombre de lignes encodées.
 */
export function interventionDeletionMessage(entry: Pick<MissionEncodingInterventionEntry, "label" | "materialLines">): string {
  const count = entry.materialLines?.length ?? 0;
  if (count === 0) return entry.label;
  return count === 1
    ? `${entry.label} — le matériel encodé sur cette intervention (1 ligne) sera également supprimé.`
    : `${entry.label} — le matériel encodé sur cette intervention (${count} lignes) sera également supprimé.`;
}

export default function InterventionsSection({ missionId, canEdit, entries, legacyInterventions, catalog, onSaved, canSubmit, onValidate, submitLabel = "Valider", progress, managerCorrection = false, surgeonId = null, prestationSize, allowAdd = true, addNotice = null, heading = "Matériel par intervention", encodingQueryKey }: Props) {
  const encodingKey = React.useMemo(() => encodingQueryKey ?? ["missionEncoding", missionId], [encodingQueryKey, missionId]);
  const toast = useToast();
  const queryClient = useQueryClient();

  const [openAddIntervention, setOpenAddIntervention] = React.useState(false);
  const [editIntervention, setEditIntervention] = React.useState<MissionEncodingInterventionEntry | null>(null);
  const [deleteInterventionTarget, setDeleteInterventionTarget] = React.useState<MissionEncodingInterventionEntry | null>(null);
  // Tarification firme conditionnée à un choix obligatoire, §8 du prompt — 409
  // CHOICE_OPTION_CHANGE_REQUIRES_CONFIRMATION intercepté ici pour reproposer le même
  // PATCH avec confirmRemoveIncompatibleMaterial=true après confirmation explicite.
  const [choiceChangeConfirm, setChoiceChangeConfirm] = React.useState<{
    interventionId: number;
    body: PatchInterventionBody;
    message: string;
  } | null>(null);

  const [openAddMaterial, setOpenAddMaterial] = React.useState(false);
  const [preferredTarget, setPreferredTarget] = React.useState<MaterialTarget | null>(null);

  const [openRequestDialog, setOpenRequestDialog] = React.useState(false);
  const [preferredRequestTarget, setPreferredRequestTarget] = React.useState<MaterialTarget | null>(null);
  const [preferredRequestFirm, setPreferredRequestFirm] = React.useState<CatalogFirm | null>(null);

  // Accordéon exclusif (DOCUMENTATION §1/§11) — `undefined` = jamais touché (on retombe
  // sur defaultOpenKey), `null` = explicitement tout fermé, sinon la clé ouverte.
  const [openKey, setOpenKey] = React.useState<string | null | undefined>(undefined);
  const cardRefs = React.useRef<Record<string, HTMLElement | null>>({});
  const listHeadRef = React.useRef<HTMLDivElement | null>(null);

  const [editLineTarget, setEditLineTarget] = React.useState<{ line: EncodingMaterialLine } | null>(null);
  const [deleteLineTarget, setDeleteLineTarget] = React.useState<{ line: EncodingMaterialLine } | null>(null);

  // Badge "Nouveau" (screens/encodage) : aucun champ backend ne marque une ligne comme
  // "ajoutée récemment" — c'est un état 100% local à cette session de brouillon (jamais
  // persisté, jamais dérivé de l'ordre de la liste). Rempli uniquement par un ajout réussi
  // pendant ce montage du composant ; se réinitialise donc naturellement à la reprise d'un
  // brouillon existant (rechargement de page) — les lignes déjà enregistrées ne portent
  // jamais le badge.
  const [newLineIds, setNewLineIds] = React.useState<Set<number>>(new Set());
  const { state: device } = useOffline();
  const waitsOnDevice = device.ops.length > 0;
  // D-172 — le pied dit l'action réellement offerte : « Soumettre l'encodage » (chirurgien) n'est
  // jamais une validation.
  const readyText = waitsOnDevice ? "Des saisies attendent encore sur cet appareil : la validation sera possible ensuite." : submitLabel === "Valider"
    ? "Tout est encodé. Vous pouvez valider la mission."
    : `Tout est encodé. Vous pouvez ${submitLabel.charAt(0).toLowerCase()}${submitLabel.slice(1)} au manager.`;

  const invalidate = React.useCallback(() => {
    queryClient.invalidateQueries({ queryKey: encodingKey });
    // Complément D-156 — la liste unifiée et chaque mission qu'elle couvre.
    queryClient.invalidateQueries({ queryKey: ["missionEncoding"], exact: false });
    queryClient.invalidateQueries({ queryKey: ["mission", missionId] });
    // D-172 — une écriture peut faire avancer l'état d'encodage (ex. « Aucun encodage » →
    // « En cours ») : la liste Missions et le suivi des encodages ne gardent jamais l'ancien.
    queryClient.invalidateQueries({ queryKey: ["missions"], exact: false });
    queryClient.invalidateQueries({ queryKey: ["encoding-tracking"], exact: false });
  }, [queryClient, missionId, encodingKey]);

  const setEncodingCache = React.useCallback(
    (updater: (current: MissionEncodingResponse) => MissionEncodingResponse) => {
      queryClient.setQueryData(encodingKey, (old: any) => {
        if (!old) return old;
        return updater(old as MissionEncodingResponse);
      });
    },
    [queryClient, encodingKey],
  );

  // D-154 — écrasements concurrents (instrumentiste / chirurgien / manager) : chaque
  // modification ou suppression renvoie la version servie par le backend, lue dans le
  // cache AU MOMENT de l'envoi ; les écritures de ce composant sont sérialisées (même
  // scope) pour qu'un ±1 rapide parte toujours avec la version renvoyée par le précédent.
  const writeScope = { id: `mission-encoding-writes-${missionId}` };
  const entriesRef = React.useRef(entries);
  entriesRef.current = entries;
  // BL-142 (phase B) — null : rien n'est gardé sur l'appareil, l'écran écrit directement.
  const keep = useKeep(missionId);
  const keeps = keep !== null;
  // Ce que la personne voit : avec les saisies de l'appareil, que le cache du serveur ne connaît pas.
  const currentEntries = React.useCallback(
    () => (keeps ? entriesRef.current : queryClient.getQueryData<MissionEncodingResponse>(encodingKey)?.entries ?? entriesRef.current),
    [queryClient, encodingKey, keeps],
  );
  // Complément D-156 — mission qui porte un élément existant (liste unifiée) : jamais une autre.
  const missionOfEntry = React.useCallback(
    (kind: "INTERVENTION" | "DRAFT", id: number | null | undefined): number =>
      (id != null ? currentEntries().find((e) => e.kind === kind && e.id === id)?.missionId : null) ?? missionId,
    [currentEntries, missionId],
  );
  const missionOfLine = React.useCallback((lineId: number): number => {
    for (const e of currentEntries()) {
      if ((e.materialLines ?? []).some((l) => l.id === lineId)) return e.missionId ?? missionId;
    }
    return missionId;
  }, [currentEntries, missionId]);
  const missionOfAttachment = React.useCallback(
    (body: { missionInterventionId?: number; interventionDraftId?: number }): number =>
      body.missionInterventionId != null ? missionOfEntry("INTERVENTION", body.missionInterventionId)
        : body.interventionDraftId != null ? missionOfEntry("DRAFT", body.interventionDraftId)
        : missionId,
    [missionOfEntry, missionId],
  );
  const interventionVersion = React.useCallback(
    (interventionId: number) => currentEntries().find((e): e is MissionEncodingInterventionEntry => e.kind === "INTERVENTION" && e.id === interventionId)?.version ?? null,
    [currentEntries],
  );
  const lineVersion = React.useCallback((lineId: number) => {
    for (const e of currentEntries()) {
      const line = (e.materialLines ?? []).find((l) => l.id === lineId);
      if (line) return line.version ?? null;
    }
    return null;
  }, [currentEntries]);
  /** Conflit de version : l'encodage est relu (jamais d'écrasement), message du backend. */
  const handledConcurrentModification = React.useCallback((err: any): boolean => {
    if (!isEncodingConcurrentModification(err)) return false;
    toast.error(err?.response?.data?.error?.message ?? "Cet élément a été modifié entre-temps : l'encodage a été rechargé.");
    invalidate();
    return true;
  }, [toast, invalidate]);

  // Complément D-156 — la mission de référence d'une prestation a changé depuis la lecture
  // (autre onglet) : rien n'est enregistré ailleurs (409 explicite), la liste et la prestation
  // sont relues pour que l'ajout suivant parte vers la bonne mission — jamais un blocage.
  const refreshIfReferenceMoved = React.useCallback((err: any) => {
    if (err?.response?.data?.error?.code !== "PRESTATION_REFERENCE_REQUIRED") return;
    invalidate();
    onSaved?.();
  }, [invalidate, onSaved]);

  // ── Mutations: Interventions (réelles) ────────────────────────────

  const createInterventionMutation = useMutation({
    mutationKey: encodingWriteKey(missionId),
    mutationFn: (body: CreateInterventionBody) => createMissionIntervention(missionId, body),
    onMutate: async (body) => {
      await queryClient.cancelQueries({ queryKey: encodingKey });
      const previous = queryClient.getQueryData(encodingKey);
      setOpenAddIntervention(false);
      const tempId = -Date.now();
      const optimistic = newIntervention(tempId, body, catalog);
      setEncodingCache((current) => ({ ...current, entries: [...(current.entries ?? []), optimistic] }));
      return { previous, tempId };
    },
    onSuccess: (created, _body, ctx) => {
      if (!ctx) return;
      setEncodingCache((current) => ({
        ...current,
        entries: (current.entries ?? []).map((e) =>
          e.kind === "INTERVENTION" && e.id === ctx.tempId ? { ...e, id: created.id } : e,
        ),
      }));
      toast.success("Intervention ajoutée");
      invalidate();
      onSaved?.();
    },
    onError: (err: any, _body, ctx) => {
      if (ctx?.previous) queryClient.setQueryData(encodingKey, ctx.previous);
      toast.error(extractErrorMessage(err));
      refreshIfReferenceMoved(err);
    },
  });

  const patchInterventionMutation = useMutation({
    mutationKey: encodingWriteKey(missionId),
    scope: writeScope,
    mutationFn: (args: { interventionId: number; body: PatchInterventionBody }) =>
      patchMissionIntervention(missionOfEntry("INTERVENTION", args.interventionId), args.interventionId, args.body, interventionVersion(args.interventionId)),
    onSuccess: () => { toast.success("Intervention mise à jour"); setEditIntervention(null); setChoiceChangeConfirm(null); invalidate(); onSaved?.(); },
    onError: (err: any, args) => {
      if (handledConcurrentModification(err)) { setEditIntervention(null); setChoiceChangeConfirm(null); return; }
      const apiError = err?.response?.data?.error;
      if (apiError?.code === "CHOICE_OPTION_CHANGE_REQUIRES_CONFIRMATION") {
        setChoiceChangeConfirm({ interventionId: args.interventionId, body: args.body, message: apiError.message ?? "" });
        return;
      }
      toast.error(extractErrorMessage(err));
    },
  });

  const deleteInterventionMutation = useMutation({
    mutationKey: encodingWriteKey(missionId),
    scope: writeScope,
    mutationFn: (interventionId: number) => deleteMissionIntervention(missionOfEntry("INTERVENTION", interventionId), interventionId, interventionVersion(interventionId)),
    onSuccess: () => { toast.success("Intervention supprimée"); setDeleteInterventionTarget(null); invalidate(); onSaved?.(); },
    onError: (err: any) => {
      if (handledConcurrentModification(err)) { setDeleteInterventionTarget(null); return; }
      toast.error(extractErrorMessage(err));
    },
  });

  // ── Mutations: demandes provisoires (drafts) ──────────────────────

  const createDraftMutation = useMutation({
    mutationKey: encodingWriteKey(missionId),
    mutationFn: (body: CreateInterventionTypeRequestBody) => createMissionInterventionTypeRequest(missionId, body),
    onMutate: async (body) => {
      await queryClient.cancelQueries({ queryKey: encodingKey });
      const previous = queryClient.getQueryData(encodingKey);
      setOpenAddIntervention(false);
      const tempId = -Date.now();
      setEncodingCache((current) => ({ ...current, entries: [...(current.entries ?? []), newDraft(tempId, body, (current.entries ?? []).length, catalog)] }));
      return { previous, tempId };
    },
    onSuccess: (created, _body, ctx) => {
      if (!ctx) return;
      setEncodingCache((current) => ({
        ...current,
        entries: (current.entries ?? []).map((e) =>
          e.kind === "DRAFT" && e.id === ctx.tempId
            ? {
                ...e,
                id: created.draftId,
                requestId: created.id,
                orderIndex: created.orderIndex,
                label: created.label,
                firm: created.requestedFirm,
                requestedFirmNameSnapshot: created.requestedFirm?.name ?? null,
              }
            : e,
        ),
      }));
      toast.success("Demande envoyée au manager.");
      invalidate();
      onSaved?.();
    },
    onError: (err: any, _body, ctx) => {
      if (ctx?.previous) queryClient.setQueryData(encodingKey, ctx.previous);
      toast.error(extractErrorMessage(err));
      refreshIfReferenceMoved(err);
    },
  });

  // ── Mutations: Material lines (optimistic, cible intervention OU draft) ─────

  const createLineMutation = useMutation({
    mutationKey: encodingWriteKey(missionId),
    mutationFn: (body: CreateMaterialLineBody) => createMissionMaterialLine(missionOfAttachment(body), body),
    onMutate: async (body) => {
      await queryClient.cancelQueries({ queryKey: encodingKey });
      const previous = queryClient.getQueryData(encodingKey);
      setOpenAddMaterial(false);
      setPreferredTarget(null);
      const targetKind: MaterialTarget["kind"] = body.missionInterventionId != null ? "INTERVENTION" : "DRAFT";
      const targetId = (body.missionInterventionId ?? body.interventionDraftId)!;
      const tempId = -Date.now();
      const line = newLine(tempId, body, catalog);
      if (line) {
        setEncodingCache((current) => ({
          ...current,
          entries: (current.entries ?? []).map((e) => (e.kind === targetKind && e.id === targetId ? { ...e, materialLines: [...(e.materialLines ?? []), line] } : e)),
        }));
      }
      return { previous, tempId, targetKind, targetId };
    },
    onSuccess: (created, _body, ctx) => {
      if (!ctx) return;
      setEncodingCache((current) => ({
        ...current,
        entries: (current.entries ?? []).map((e) => {
          if (e.kind !== ctx.targetKind || e.id !== ctx.targetId) return e;
          return { ...e, materialLines: (e.materialLines ?? []).map((l) => l.id === ctx.tempId ? created : l) };
        }),
      }));
      setNewLineIds((prev) => new Set(prev).add(created.id));
      toast.success("Matériel ajouté");
      invalidate();
      onSaved?.();
    },
    onError: (err: any, _body, ctx) => {
      if (ctx?.previous) queryClient.setQueryData(encodingKey, ctx.previous);
      toast.error(extractErrorMessage(err));
      refreshIfReferenceMoved(err);
    },
  });

  const patchLineMutation = useMutation({
    mutationKey: encodingWriteKey(missionId),
    scope: writeScope,
    mutationFn: (args: { lineId: number; body: PatchMaterialLineBody }) =>
      patchMissionMaterialLine(missionOfLine(args.lineId), args.lineId, args.body, lineVersion(args.lineId)),
    onMutate: async (args) => {
      await queryClient.cancelQueries({ queryKey: encodingKey });
      const previous = queryClient.getQueryData(encodingKey);
      setEditLineTarget(null);
      setEncodingCache((current) => ({
        ...current,
        entries: (current.entries ?? []).map((e) => ({
          ...e,
          materialLines: (e.materialLines ?? []).map((l) => {
            if (l.id !== args.lineId) return l;
            return { ...l, quantity: args.body.quantity ?? l.quantity, comment: args.body.comment ?? l.comment };
          }),
        })),
      }));
      return { previous };
    },
    onSuccess: (updated) => {
      setEncodingCache((current) => ({
        ...current,
        entries: (current.entries ?? []).map((e) => ({
          ...e,
          materialLines: (e.materialLines ?? []).map((l) => l.id === updated.id ? updated : l),
        })),
      }));
      invalidate();
      onSaved?.();
    },
    onError: (err: any, _args, ctx) => {
      if (ctx?.previous) queryClient.setQueryData(encodingKey, ctx.previous);
      if (handledConcurrentModification(err)) return;
      toast.error(extractErrorMessage(err));
    },
  });

  // La ligne quitte le cache dès onMutate (optimiste) : sa version voyage avec la demande.
  const deleteLineMutation = useMutation({
    mutationKey: encodingWriteKey(missionId),
    scope: writeScope,
    mutationFn: ({ lineId, expectedVersion }: { lineId: number; expectedVersion: number | null }) =>
      deleteMissionMaterialLine(missionOfLine(lineId), lineId, expectedVersion),
    onMutate: async ({ lineId }) => {
      await queryClient.cancelQueries({ queryKey: encodingKey });
      const previous = queryClient.getQueryData(encodingKey);
      setDeleteLineTarget(null);
      setEncodingCache((current) => ({
        ...current,
        entries: (current.entries ?? []).map((e) => ({
          ...e,
          materialLines: (e.materialLines ?? []).filter((l) => l.id !== lineId),
        })),
      }));
      return { previous };
    },
    onSuccess: (_data, { lineId }) => {
      setNewLineIds((prev) => {
        if (!prev.has(lineId)) return prev;
        const next = new Set(prev);
        next.delete(lineId);
        return next;
      });
      toast.success("Matériel supprimé");
      invalidate();
      onSaved?.();
    },
    onError: (err: any, _args, ctx) => {
      if (ctx?.previous) queryClient.setQueryData(encodingKey, ctx.previous);
      if (handledConcurrentModification(err)) return;
      toast.error(extractErrorMessage(err));
    },
  });

  const createRequestMutation = useMutation({
    mutationKey: encodingWriteKey(missionId),
    mutationFn: (body: CreateMaterialItemRequestBody) => createMissionMaterialItemRequest(missionOfAttachment(body), body),
    onMutate: async (body) => {
      await queryClient.cancelQueries({ queryKey: encodingKey });
      const previous = queryClient.getQueryData(encodingKey);
      setOpenRequestDialog(false);
      const targetKind: MaterialTarget["kind"] = body.missionInterventionId != null ? "INTERVENTION" : "DRAFT";
      const targetId = (body.missionInterventionId ?? body.interventionDraftId)!;
      const tempId = -Date.now();
      setEncodingCache((current) => ({
        ...current,
        entries: (current.entries ?? []).map((e) => {
          if (e.kind !== targetKind || e.id !== targetId) return e;
          return { ...e, materialItemRequests: [...(e.materialItemRequests ?? []), newRequest(tempId, body, catalog)] };
        }),
      }));
      return { previous, tempId, targetKind, targetId };
    },
    onSuccess: (created, _body, ctx) => {
      if (!ctx) return;
      setEncodingCache((current) => ({
        ...current,
        entries: (current.entries ?? []).map((e) => {
          if (e.kind !== ctx.targetKind || e.id !== ctx.targetId) return e;
          return {
            ...e,
            materialItemRequests: (e.materialItemRequests ?? []).map((r) =>
              r.id === ctx.tempId ? { ...r, id: created.id } : r,
            ),
          };
        }),
      }));
      toast.success("Demande envoyée au manager.");
      invalidate();
    },
    onError: (err: any, _body, ctx) => {
      if (ctx?.previous) queryClient.setQueryData(encodingKey, ctx.previous);
      toast.error(extractErrorMessage(err));
      refreshIfReferenceMoved(err);
    },
  });

  // BL-142 (phase B) — l'écriture est gardée sur l'appareil, puis envoyée : l'écran n'attend pas le réseau.
  const marked = React.useMemo(() => marks(device), [device]);
  const [keeping, setKeeping] = React.useState(false);
  const store = (op: NewOp, close: () => void) => {
    setKeeping(true);
    keep!(op).then(close, () => toast.error("Cette saisie n'a pas pu être gardée sur l'appareil. Recommencez.")).finally(() => setKeeping(false));
  };
  const entry = (id: number) => currentEntries().find((e): e is MissionEncodingInterventionEntry => e.kind === "INTERVENTION" && e.id === id);
  const lineOf = (id: number) => currentEntries().flatMap((e) => e.materialLines ?? []).find((l) => l.id === id);

  function createIntervention(body: CreateInterventionBody) {
    if (!keep) { createInterventionMutation.mutate(body); return; }
    const tempId = newTempId();
    const view = newIntervention(tempId, body, catalog);
    store({ missionId, kind: "intervention.create", tempId, body, view, title: `Nouvelle intervention : ${view.label}`, fields: interventionFields(view) }, () => setOpenAddIntervention(false));
  }
  function patchIntervention(args: { interventionId: number; body: PatchInterventionBody }) {
    const current = entry(args.interventionId);
    if (!keep || !current) { patchInterventionMutation.mutate(args); return; }
    const view = changedIntervention(args.body, catalog);
    store({
      missionId: current.missionId ?? missionId, kind: "intervention.patch", targetId: current.id, body: args.body, version: current.version ?? null,
      view, title: `Intervention modifiée : ${current.label}`, fields: interventionFields({ ...current, ...view }),
    }, () => setEditIntervention(null));
  }
  function deleteIntervention(id: number) {
    const current = entry(id);
    if (!keep || !current) { deleteInterventionMutation.mutate(id); return; }
    store({
      missionId: current.missionId ?? missionId, kind: "intervention.delete", targetId: id, version: current.version ?? null,
      title: `Intervention supprimée : ${current.label}`, fields: interventionFields(current),
    }, () => setDeleteInterventionTarget(null));
  }
  function createDraft(body: CreateInterventionTypeRequestBody) {
    if (!keep) { createDraftMutation.mutate(body); return; }
    const tempId = newTempId();
    const view = newDraft(tempId, body, currentEntries().length, catalog);
    store({
      missionId, kind: "draft.create", tempId, body, view, title: `Demande d'intervention : ${body.label}`,
      fields: [["Intervention", body.label], ["Firme", view.firm?.name ?? view.proposedFirmName ?? "Aucune firme"], ["Commentaire", body.comment ?? "—"]],
    }, () => setOpenAddIntervention(false));
  }
  function createLine(body: CreateMaterialLineBody) {
    const tempId = newTempId();
    const view = newLine(tempId, body, catalog);
    if (!keep || !view) { createLineMutation.mutate(body); return; }
    store({ missionId: missionOfAttachment(body), kind: "line.create", tempId, body, view, title: `Matériel ajouté : ${view.item.label}`, fields: lineFields(view) }, () => { setOpenAddMaterial(false); setPreferredTarget(null); });
  }
  function patchLine(args: { lineId: number; body: PatchMaterialLineBody }) {
    const current = lineOf(args.lineId);
    if (!keep || !current) { patchLineMutation.mutate(args); return; }
    const next = { ...current, quantity: args.body.quantity ?? current.quantity, comment: args.body.comment ?? current.comment };
    store({
      missionId: missionOfLine(args.lineId), kind: "line.patch", targetId: args.lineId, body: { ...args.body }, version: current.version ?? null,
      view: { quantity: next.quantity, comment: next.comment }, title: `Matériel modifié : ${current.item.label}`, fields: lineFields(next),
    }, () => setEditLineTarget(null));
  }
  function deleteLine(line: EncodingMaterialLine) {
    const current = lineOf(line.id) ?? line;
    if (!keep) { deleteLineMutation.mutate({ lineId: line.id, expectedVersion: current.version ?? null }); return; }
    store({
      missionId: missionOfLine(line.id), kind: "line.delete", targetId: line.id, version: current.version ?? null,
      title: `Matériel supprimé : ${current.item.label}`, fields: lineFields(current),
    }, () => setDeleteLineTarget(null));
  }
  function createRequest(body: CreateMaterialItemRequestBody) {
    if (!keep) { createRequestMutation.mutate(body); return; }
    const tempId = newTempId();
    const view = newRequest(tempId, body, catalog);
    store({
      missionId: missionOfAttachment(body), kind: "request.create", tempId, body, view, title: `Matériel absent du catalogue : ${body.label}`,
      fields: [["Matériel", body.label], ["Quantité", body.quantity], ["Firme", view.proposedFirm?.name ?? view.proposedFirmName ?? "—"], ["Commentaire", body.comment ?? "—"]],
    }, () => setOpenRequestDialog(false));
  }

  const isBusy =
    keeping ||
    createInterventionMutation.isPending || patchInterventionMutation.isPending ||
    deleteInterventionMutation.isPending || createLineMutation.isPending ||
    patchLineMutation.isPending || deleteLineMutation.isPending || createRequestMutation.isPending ||
    createDraftMutation.isPending;

  const sorted = sortEntries(entries ?? []);
  const effectiveOpenKey = openKey === undefined ? defaultOpenKey(sorted) : openKey;

  function toggle(entry: MissionEncodingEntry) {
    const key = entryKey(entry);
    const willOpen = effectiveOpenKey !== key;
    setOpenKey(willOpen ? key : null);
    scrollElementToTop(willOpen ? cardRefs.current[key] : listHeadRef.current);
  }

  // Lot 6 : suggestedMaterials/coherence n'existent que sur le champ transitoire
  // `legacyInterventions` (voir docblock de la prop) — jamais utilisé pour la liste ou
  // l'ordre, uniquement pour enrichir une entrée INTERVENTION déjà présente dans `entries`.
  const legacyById = React.useMemo(() => {
    const map = new Map<number, EncodingIntervention>();
    for (const itv of legacyInterventions ?? []) map.set(itv.id, itv);
    return map;
  }, [legacyInterventions]);

  // Même définition que le suivi manager (D-118) : les drafts restent listés mais ne
  // gonflent jamais "interventions" ni la progression.
  const totalCount = progress.interventionCount;
  const doneCount = progress.encodedInterventionCount;
  const draftCount = sorted.filter((e) => e.kind === "DRAFT").length;
  const countsLabel = `${plural(totalCount, "intervention", "interventions")} · ${plural(progress.materialLineCount, "matériel", "matériels")}`
    + (draftCount > 0 ? ` · ${draftCount} hors décompte` : "");

  // Stepper inline ±1 sur chaque ligne (prototypes/encodage-react) — ajustement rapide de
  // la quantité, jamais de suppression implicite (borne min 1, la suppression reste un
  // choix explicite via ConfirmDeleteDialog).
  function bumpQty(line: EncodingMaterialLine, delta: number) {
    const current = parseFloat(line.quantity) || 0;
    const next = Math.max(1, current + delta);
    if (next === current) return;
    patchLine({ lineId: line.id, body: { quantity: String(next) } });
  }

  // Numérotation chronologique AVANT inversion (DOCUMENTATION §1) : la carte du haut
  // peut porter un numéro qui n'est pas 1, les numéros ne bougent jamais.
  // Seules les interventions réelles sont numérotées (1..N = le "N interventions" du
  // compteur) ; un draft n'a pas de numéro, il est "hors décompte".
  let realRank = 0;
  const numbered = sorted.map((entry) => ({ entry, index: entry.kind === "INTERVENTION" ? ++realRank : null }));
  const reversedForDisplay = [...numbered].reverse();

  const allDone = totalCount > 0 && doneCount >= totalCount;

  return (
    <>
      <Box
        sx={{
          display: "flex", flexDirection: "column", gap: "14px",
          background: GREEN_50, border: "1px solid", borderColor: GREEN_200, borderRadius: "16px",
          padding: "12px 11px 13px",
          "@media (min-width:600px)": { borderRadius: "18px", padding: "13px 13px 14px" },
        }}
      >
        {/* En-tête de bac (zone 2) */}
        <Box sx={{ display: "flex", alignItems: "center", gap: "9px", padding: "0 3px" }}>
          <Box sx={{ width: 20, height: 20, flexShrink: 0, borderRadius: "6px", background: GREEN_700, color: "#fff", display: "grid", placeItems: "center", fontSize: 11.5, fontWeight: 800 }}>
            2
          </Box>
          <Box sx={{ flex: 1, fontSize: 11.5, fontWeight: 800, letterSpacing: ".1em", textTransform: "uppercase", color: GREEN_800 }}>
            {heading}
          </Box>
          <Box sx={{ flexShrink: 0, fontSize: 11.5, fontWeight: 700, color: GREEN_700, fontVariantNumeric: "tabular-nums" }}>
            {doneCount} / {totalCount}
          </Box>
        </Box>

        {/* Sans intervention, "0 / 0 — Mission complète" serait faux : l'état vide
            ci-dessous suffit. */}
        {totalCount > 0 && <EncodingProgress done={doneCount} total={totalCount} readyText={readyText} />}

        {/* En-tête de liste */}
        <Box ref={listHeadRef} sx={{ display: "flex", alignItems: "center", gap: "12px" }}>
          <Box sx={{ flexShrink: 0, fontSize: 12, fontWeight: 800, letterSpacing: ".08em", textTransform: "uppercase", color: GREEN_700 }}>
            Interventions
          </Box>
          <Box sx={{ flex: 1, fontSize: 12, color: GRAY_500, fontVariantNumeric: "tabular-nums" }}>
            {countsLabel}
          </Box>
          {canEdit && allowAdd && (
            <Box
              component="button"
              type="button"
              onClick={() => setOpenAddIntervention(true)}
              disabled={isBusy}
              aria-label="Nouvelle intervention"
              title="Ajouter une intervention"
              sx={{
                flexShrink: 0, display: "flex", alignItems: "center", gap: "8px", height: 40, padding: "0 15px 0 12px",
                border: 0, borderRadius: "12px", background: GREEN_600, color: "#fff", boxShadow: SHADOW_SM,
                fontFamily: "inherit", fontSize: 13.5, fontWeight: 700, cursor: "pointer", transition: "background 120ms",
                "&:hover": { background: GREEN_700 },
              }}
            >
              <PlusIcon size={19} stroke={2.8} />
              Intervention
            </Box>
          )}
        </Box>

        {!allowAdd && addNotice && (
          <Box data-testid="encoding-add-notice" sx={{ fontSize: 13, color: GRAY_500, padding: "0 3px" }}>
            {addNotice}
          </Box>
        )}

        {/* Empty state — un seul point d'entrée pour ajouter (le bouton d'en-tête
            ci-dessus), jamais un second bouton concurrent en pied de liste. */}
        {sorted.length === 0 ? (
          <Box sx={{ borderRadius: "12px", border: "1px dashed", borderColor: GRAY_200, padding: "32px 16px", textAlign: "center", color: GRAY_500, fontSize: 14 }}>
            Aucune intervention encodée
          </Box>
        ) : (
          <Box sx={{ display: "flex", flexDirection: "column", gap: "16px" }}>
            {reversedForDisplay.map(({ entry, index }) => {
              const key = entryKey(entry);
              const readOnly = entry.readOnly;
              const editableHere = canEdit && !readOnly;
              const legacy = entry.kind === "INTERVENTION" ? legacyById.get(entry.id) : undefined;

              return (
                <div key={key} ref={(el) => { cardRefs.current[key] = el; }}>
                  <EntryCard
                    entry={entry}
                    index={index}
                    open={effectiveOpenKey === key}
                    onToggle={() => toggle(entry)}
                    editableHere={editableHere}
                    canAdd={allowAdd}
                    readOnly={!!readOnly}
                    isBusy={isBusy}
                    newLineIds={newLineIds}
                    marked={marked}
                    legacy={legacy}
                    onBumpQty={bumpQty}
                    onOpenEditLine={(line) => setEditLineTarget({ line })}
                    onDeleteLine={(line) => setDeleteLineTarget({ line })}
                    onAddMaterial={() => { setPreferredTarget(entryTarget(entry)); setOpenAddMaterial(true); }}
                    onAddSuggested={(itemId) => createLine({ missionInterventionId: entry.id, itemId, quantity: "1" })}
                    onEditIntervention={() => setEditIntervention(entry as MissionEncodingInterventionEntry)}
                    onDeleteIntervention={() => setDeleteInterventionTarget(entry as MissionEncodingInterventionEntry)}
                  />
                </div>
              );
            })}
          </Box>
        )}

        {/* Pied de validation — n'apparaît que si le backend autorise "submit" (RBAC via
            Voters, jamais un calcul de complétude côté client). Clique toujours vers
            SubmitDialog, jamais de validation directe (docs/decisions.md). */}
        {canSubmit && (
          <Box
            sx={{
              display: "flex", alignItems: "center", gap: "14px", padding: "14px 16px", flexWrap: "wrap",
              borderRadius: "16px", background: GREEN_900, boxShadow: SHADOW_MD,
              "@media (min-width:600px)": { flexWrap: "nowrap" },
            }}
          >
            <Box sx={{ flex: 1, minWidth: 0 }}>
              <Box sx={{ fontSize: 15, fontWeight: 800, color: "#fff", fontVariantNumeric: "tabular-nums" }}>
                {prestationSize && prestationSize > 1 ? "Terminer la prestation" : `Terminer l'encodage · ${doneCount}/${totalCount}`}
              </Box>
              <Box sx={{ mt: "3px", fontSize: 12.5, fontWeight: 600, color: GREEN_300 }}>
                {prestationSize && prestationSize > 1
                  ? `${totalCount === 0 ? "Aucune intervention" : `${doneCount}/${totalCount} intervention(s) complète(s)`} · une seule soumission pour la journée.`
                  : totalCount === 0
                  ? "Aucune intervention encodée."
                  : allDone
                  ? readyText
                  : `Encore ${totalCount - doneCount > 1 ? `${totalCount - doneCount} interventions` : "1 intervention"} et la mission est complète.`}
              </Box>
            </Box>
            <Box
              component="button"
              type="button"
              onClick={onValidate}
              sx={{
                flex: "1 1 100%", display: "flex", alignItems: "center", justifyContent: "center", gap: "8px",
                height: 46, padding: "0 20px", border: 0, borderRadius: "12px", background: "#fff", color: GREEN_900,
                fontFamily: "inherit", fontSize: 14.5, fontWeight: 800, cursor: "pointer",
                "&:hover": { background: GREEN_50 },
                "@media (min-width:600px)": { flex: "none" },
              }}
            >
              {allDone && <CheckIcon size={17} stroke={2.8} />}
              {submitLabel}
            </Box>
          </Box>
        )}
      </Box>

      {/* Dialogs */}
      <AddInterventionDialog
        open={openAddIntervention}
        loadingIntervention={createInterventionMutation.isPending || keeping}
        loadingDraft={createDraftMutation.isPending || keeping}
        interventionTypes={catalog?.interventionTypes ?? []}
        firms={catalog?.firms ?? []}
        existingCount={sorted.length}
        onClose={() => (isBusy ? null : setOpenAddIntervention(false))}
        onSubmit={(values) => createIntervention(values)}
        onSubmitDraft={(values: DraftSubmitValues) => createDraft(values)}
        managerCorrection={managerCorrection}
        missionId={missionId}
        surgeonId={surgeonId}
      />

      <EditInterventionDialog
        open={!!editIntervention}
        loading={patchInterventionMutation.isPending || keeping}
        intervention={editIntervention}
        interventionTypes={catalog?.interventionTypes ?? []}
        firms={catalog?.firms ?? []}
        onClose={() => (isBusy ? null : setEditIntervention(null))}
        onSubmit={(values) => {
          if (!editIntervention) return;
          patchIntervention({ interventionId: editIntervention.id, body: values });
        }}
        managerCorrection={managerCorrection}
        missionId={missionId}
        surgeonId={surgeonId}
      />

      <ConfirmDeleteDialog
        open={!!deleteInterventionTarget}
        loading={deleteInterventionMutation.isPending || keeping}
        title="Supprimer l'intervention ?"
        message={deleteInterventionTarget ? interventionDeletionMessage(deleteInterventionTarget) : ""}
        onClose={() => (isBusy ? null : setDeleteInterventionTarget(null))}
        onConfirm={() => { if (!deleteInterventionTarget) return; deleteIntervention(deleteInterventionTarget.id); }}
        helpTopicId="mission-encoding"
      />

      <ConfirmChoiceChangeDialog
        open={!!choiceChangeConfirm}
        loading={patchInterventionMutation.isPending || keeping}
        message={choiceChangeConfirm?.message ?? ""}
        onClose={() => (isBusy ? null : setChoiceChangeConfirm(null))}
        onConfirm={() => {
          if (!choiceChangeConfirm) return;
          patchInterventionMutation.mutate({
            interventionId: choiceChangeConfirm.interventionId,
            body: { ...choiceChangeConfirm.body, confirmRemoveIncompatibleMaterial: true },
          });
        }}
      />

      <MaterialWizard
        open={openAddMaterial}
        loading={createLineMutation.isPending || keeping}
        target={preferredTarget}
        catalog={catalog}
        recentFirmIds={recentFirmIds(sorted)}
        onClose={() => (isBusy ? null : setOpenAddMaterial(false))}
        onSubmit={(values) => createLine(values)}
        onNotFound={(target, firm) => {
          setPreferredRequestTarget(target ?? preferredTarget);
          setPreferredRequestFirm(firm);
          setOpenRequestDialog(true);
        }}
      />

      <EditMaterialLineDialog
        open={!!editLineTarget}
        loading={patchLineMutation.isPending || keeping}
        line={editLineTarget?.line ?? null}
        onClose={() => (isBusy ? null : setEditLineTarget(null))}
        onSubmit={(values: PatchMaterialLineBody) => {
          if (!editLineTarget) return;
          patchLine({
            lineId: editLineTarget.line.id,
            body: {
              quantity: values.quantity != null ? String(values.quantity) : undefined,
              comment: values.comment,
            },
          });
        }}
        onDelete={() => {
          if (!editLineTarget) return;
          setDeleteLineTarget({ line: editLineTarget.line });
          setEditLineTarget(null);
        }}
      />

      <ConfirmDeleteDialog
        open={!!deleteLineTarget}
        loading={deleteLineMutation.isPending || keeping}
        title="Supprimer le matériel ?"
        message={deleteLineTarget ? `${deleteLineTarget.line.item.label} (${deleteLineTarget.line.item.firm.name})` : ""}
        onClose={() => (isBusy ? null : setDeleteLineTarget(null))}
        onConfirm={() => { if (!deleteLineTarget) return; deleteLine(deleteLineTarget.line); }}
        helpTopicId="mission-encoding"
      />

      <MaterialItemRequestDialog
        open={openRequestDialog}
        loading={createRequestMutation.isPending || keeping}
        entries={sorted}
        preferredTarget={preferredRequestTarget}
        firms={catalog?.firms ?? []}
        preferredFirm={preferredRequestFirm}
        onClose={() => (isBusy ? null : setOpenRequestDialog(false))}
        onSubmit={(values) => createRequest(values)}
      />
    </>
  );
}

/** "Marques récentes" du wizard — dérivé des marques déjà utilisées ailleurs dans cette
 *  mission (données réelles, interventions ET drafts), jamais une liste inventée. */
function recentFirmIds(sorted: MissionEncodingEntry[]): number[] {
  const ids = new Set<number>();
  for (const entry of sorted) {
    for (const line of entry.materialLines ?? []) {
      if (line.item?.firm?.id != null) ids.add(line.item.firm.id);
    }
  }
  return Array.from(ids);
}

/** Tri exclusivement par orderIndex, puis secondaire déterministe (kind puis id) — même
 *  convention que le backend (MissionEncodingService::buildEncodingDto()) : en cas
 *  d'égalité d'orderIndex anormale, l'ordre reste stable plutôt que dépendant de
 *  l'itération JS, sans jamais masquer l'incohérence. */
function sortEntries(entries: MissionEncodingEntry[]): MissionEncodingEntry[] {
  // Complément D-156 — liste unifiée d'une prestation : les missions gardent l'ordre servi par
  // le serveur (historique d'abord), chacune dans son propre orderIndex — jamais entremêlées.
  // Une entrée sans missionId (ajout optimiste en cours) se place après toutes les autres.
  const rank = new Map<number | null | undefined, number>();
  for (const e of entries) if (!rank.has(e.missionId)) rank.set(e.missionId, rank.size);
  const rankOf = (e: MissionEncodingEntry) => (e.missionId == null ? rank.size : rank.get(e.missionId)!);
  return entries.slice().sort((a, b) => {
    if (rankOf(a) !== rankOf(b)) return rankOf(a) - rankOf(b);
    if (a.orderIndex !== b.orderIndex) return (a.orderIndex ?? 0) - (b.orderIndex ?? 0);
    if (a.kind !== b.kind) return a.kind < b.kind ? -1 : 1;
    return a.id - b.id;
  });
}

// ─────────────────────────────────────────────────────────────────────────
// Carte intervention — bandeau vert foncé, accordéon animé (DOCUMENTATION §5/§5bis).
// ─────────────────────────────────────────────────────────────────────────

type EntryCardProps = {
  entry: MissionEncodingEntry;
  /** Rang 1-based parmi les interventions réelles — null pour un draft (hors décompte). */
  index: number | null;
  open: boolean;
  onToggle: () => void;
  editableHere: boolean;
  /** Complément D-156 — ajout de matériel proposé ici (sinon seulement modifier / supprimer). */
  canAdd: boolean;
  readOnly: boolean;
  isBusy: boolean;
  newLineIds: Set<number>;
  marked: Map<string, Mark>;
  legacy?: EncodingIntervention;
  onBumpQty: (line: EncodingMaterialLine, delta: number) => void;
  onOpenEditLine: (line: EncodingMaterialLine) => void;
  onDeleteLine: (line: EncodingMaterialLine) => void;
  onAddMaterial: () => void;
  onAddSuggested: (itemId: number) => void;
  onEditIntervention: () => void;
  onDeleteIntervention: () => void;
};

function EntryCard({
  entry, index, open, onToggle, editableHere, canAdd, readOnly, isBusy, newLineIds, marked, legacy,
  onBumpQty, onOpenEditLine, onDeleteLine, onAddMaterial, onAddSuggested, onEditIntervention, onDeleteIntervention,
}: EntryCardProps) {
  const lines = entry.materialLines ?? [];
  const requests = entry.materialItemRequests ?? [];
  const isDraft = entry.kind === "DRAFT";
  // Même critère d'"active" que le backend (quantity > 0) — la carte ne peut pas afficher
  // "Complété" pour une intervention que le compteur ne compte pas comme encodée.
  const done = lines.some((l) => (parseFloat(l.quantity) || 0) > 0);
  const units = sumUnits(lines);
  const countLabel = done
    ? `${plural(lines.length, "matériel", "matériels")} · ${plural(Math.round(units), "unité", "unités")}`
    : "Aucun matériel encodé";
  const badge = draftBadge(entry);
  const presence = representativePresence(entry);
  const firmName = entry.kind === "DRAFT" ? (entry.withoutFirm ? "Aucune firme" : entry.firm?.name ?? entry.requestedFirmNameSnapshot ?? entry.proposedFirmName ?? null) : null;

  const bodyRef = React.useRef<HTMLDivElement | null>(null);
  const [height, setHeight] = React.useState(0);

  // Mesure du corps : à l'ouverture, quand le matériel change, et sur redimensionnement
  // (le titre peut passer sur deux lignes en rotation d'écran) — DOCUMENTATION §5bis.
  React.useLayoutEffect(() => {
    const el = bodyRef.current;
    if (!el) return;
    const measure = () => setHeight(el.scrollHeight);
    measure();
    if (typeof ResizeObserver === "undefined") {
      window.addEventListener("resize", measure);
      return () => window.removeEventListener("resize", measure);
    }
    const ro = new ResizeObserver(measure);
    ro.observe(el);
    return () => ro.disconnect();
  }, [lines.length, requests.length, open]);

  const unusedSuggested = editableHere && canAdd && legacy
    ? (legacy.suggestedMaterials ?? []).filter((sm) => (legacy.coherence?.unusedSuggestedMaterialItemIds ?? []).includes(sm.id))
    : [];

  return (
    <Box sx={{ background: "#fff", borderRadius: "16px", overflow: "hidden", boxShadow: SHADOW_MD, opacity: readOnly ? 0.85 : 1 }}>
      <Box
        component="button"
        type="button"
        onClick={onToggle}
        aria-expanded={open}
        sx={{
          width: "100%", display: "flex", alignItems: "center", gap: "10px", padding: "13px", flexWrap: "wrap",
          border: 0, background: GREEN_800, fontFamily: "inherit", cursor: "pointer", textAlign: "left", transition: "background 120ms",
          "&:hover": { background: GREEN_900 },
          "@media (min-width:600px)": { gap: "14px", padding: "14px 16px", flexWrap: "nowrap" },
          "@media (min-width:900px)": { padding: "15px 18px" },
          "@media (min-width:1280px)": { padding: "16px 20px" },
          "@media (max-height:480px) and (orientation:landscape)": { padding: "11px 14px" },
        }}
      >
        {done ? (
          <Box aria-hidden sx={{ width: 34, height: 34, flexShrink: 0, borderRadius: "999px", background: "#fff", color: GREEN_700, display: "grid", placeItems: "center" }}>
            <CheckIcon size={19} stroke={3} />
          </Box>
        ) : (
          <Box aria-hidden sx={{
            width: 34, height: 34, flexShrink: 0, borderRadius: "10px", background: "rgba(255,255,255,.16)",
            border: "1.5px dashed rgba(255,255,255,.55)", color: "#fff", display: "grid", placeItems: "center",
            fontSize: 15, fontWeight: 800, fontVariantNumeric: "tabular-nums",
          }}>
            {index ?? "–"}
          </Box>
        )}

        <Box sx={{ flex: 1, minWidth: 0 }}>
          <Box sx={{ fontSize: 15.5, fontWeight: 700, lineHeight: 1.3, color: "#fff", textWrap: "pretty", "@media (min-width:600px)": { fontSize: 16 }, "@media (min-width:900px)": { fontSize: 16.5 }, "@media (min-width:1280px)": { fontSize: 17 } }}>
            {entry.label}
            <DeviceMark mark={marked.get(`${entry.kind === "INTERVENTION" ? "intervention" : "draft"}:${entry.id}`)} dark />
            {isPending(entry.id) && !marked.has(`${entry.kind === "INTERVENTION" ? "intervention" : "draft"}:${entry.id}`) && (
              <Box component="span" sx={{ ml: "8px", fontSize: 11.5, fontWeight: 600, fontStyle: "italic", color: "rgba(255,255,255,.6)" }}>
                Enregistrement…
              </Box>
            )}
          </Box>
          <Box sx={{ mt: "4px", display: "flex", alignItems: "center", columnGap: "8px", rowGap: "4px", flexWrap: "wrap" }}>
            <Box sx={{ fontSize: 12.5, fontWeight: 600, color: GREEN_300, fontVariantNumeric: "tabular-nums" }}>
              {countLabel}
            </Box>
            {presence && <PresencePill presence={presence} />}
          </Box>
          {entry.kind === "DRAFT" && (
            <Box sx={{ mt: "4px", display: "flex", alignItems: "center", gap: "8px", flexWrap: "wrap" }}>
              <Box sx={{ fontSize: 11.5, color: "rgba(255,255,255,.7)" }}>{firmName ?? "Sans firme"}</Box>
              {badge && (
                <Box sx={{ display: "inline-flex", alignItems: "center", height: 18, px: "8px", borderRadius: "999px", background: badge.bg, color: badge.fg, fontSize: 10.5, fontWeight: 800 }}>
                  {badge.label}
                </Box>
              )}
            </Box>
          )}
        </Box>

        <Box sx={{
          flexShrink: 0, display: "inline-flex", alignItems: "center", height: 26, padding: "0 11px", borderRadius: "999px",
          fontSize: 11.5, fontWeight: 800, letterSpacing: ".03em", textTransform: "uppercase",
          background: isDraft || done ? "rgba(255,255,255,.16)" : AMBER_500, color: isDraft || done ? GREEN_100 : GRAY_950,
          order: 3, ml: "44px",
          "@media (min-width:600px)": { order: 0, ml: 0 },
        }}
          title={isDraft ? "Demande hors catalogue : n'entre pas dans le décompte des interventions tant qu'elle n'est pas validée par un manager." : undefined}
        >
          {isDraft ? "Hors décompte" : done ? "Complété" : "À compléter"}
        </Box>

        <Box aria-hidden sx={{ width: 34, height: 34, flexShrink: 0, borderRadius: "999px", background: "rgba(255,255,255,.14)", color: "#fff", display: "grid", placeItems: "center" }}>
          <ChevronDownIcon open={open} />
        </Box>
      </Box>

      <Box sx={{ overflow: "hidden", transition: "max-height 300ms cubic-bezier(.22,1,.36,1)", maxHeight: open ? height : 0 }} aria-hidden={!open}>
        <Box
          ref={bodyRef}
          sx={{
            opacity: open ? 1 : 0, transform: open ? "none" : "translateY(-6px)",
            transition: "opacity 200ms ease 40ms, transform 260ms cubic-bezier(.22,1,.36,1) 40ms",
          }}
        >
          <Box sx={{ padding: "6px 13px 0", "@media (min-width:600px)": { padding: "6px 16px 0" }, "@media (min-width:900px)": { padding: "6px 18px 0" }, "@media (min-width:1280px)": { padding: "8px 20px 0" } }}>
            {lines.map((l) => (
              <MaterialLineRow
                key={l.id}
                line={l}
                editable={editableHere}
                busy={isBusy}
                isNew={newLineIds.has(l.id)}
                mark={marked.get(`line:${l.id}`)}
                tabIndex={open ? 0 : -1}
                onInc={() => onBumpQty(l, 1)}
                onDec={() => onBumpQty(l, -1)}
                onEdit={() => onOpenEditLine(l)}
                onRemove={() => onDeleteLine(l)}
              />
            ))}

            {requests.map((req) => (
              <MaterialRequestRow key={req.id} label={req.label} referenceCode={req.referenceCode} comment={req.comment} firmName={req.proposedFirm?.name ?? req.proposedFirmName ?? null} quantity={req.quantity ?? null} pending={isPending(req.id) && !marked.has(`request:${req.id}`)} mark={marked.get(`request:${req.id}`)} />
            ))}

            {unusedSuggested.map((sm) => (
              <SuggestedMaterialRow key={`suggested-${sm.id}`} label={sm.label} firmName={sm.firm.name} disabled={isBusy} tabIndex={open ? 0 : -1} onAdd={() => onAddSuggested(sm.id)} />
            ))}

            {!done && (
              <Box sx={{ display: "flex", alignItems: "center", gap: "10px", margin: "12px 0 2px", padding: "12px 14px", borderRadius: "12px", background: AMBER_50, border: "1px solid", borderColor: AMBER_100 }}>
                <Box sx={{ flexShrink: 0, display: "flex" }}><WarnIcon /></Box>
                <Box sx={{ fontSize: 13, fontWeight: 600, color: AMBER_700, textWrap: "pretty" }}>
                  Ajoutez le matériel utilisé pour valider cette intervention.
                </Box>
              </Box>
            )}
          </Box>

          {editableHere && (
            <Box sx={{
              display: "flex", alignItems: "center", gap: "10px", padding: "12px 13px 13px", flexWrap: "wrap",
              "@media (min-width:600px)": { padding: "12px 16px 14px", flexWrap: "nowrap" },
              "@media (min-width:900px)": { padding: "12px 18px 15px" },
              "@media (min-width:1280px)": { padding: "14px 20px 16px" },
            }}>
              {canAdd && (
              <Box
                component="button"
                type="button"
                onClick={onAddMaterial}
                disabled={isBusy}
                tabIndex={open ? 0 : -1}
                sx={{
                  display: "flex", alignItems: "center", justifyContent: "center", gap: "8px",
                  flex: "1 1 100%", order: -1, height: 46, border: 0, borderRadius: "12px", background: GREEN_600, color: "#fff",
                  fontFamily: "inherit", fontSize: 14, fontWeight: 700, cursor: "pointer", transition: "background 120ms",
                  "&:hover": { background: GREEN_700 },
                  "@media (min-width:600px)": { flex: 1, order: 0 },
                }}
              >
                <PlusIcon size={17} stroke={2.6} />
                Ajouter du matériel
              </Box>
              )}
              {entry.kind === "INTERVENTION" && (
                <Box
                  component="button"
                  type="button"
                  onClick={onEditIntervention}
                  disabled={isBusy}
                  tabIndex={open ? 0 : -1}
                  sx={{
                    flexShrink: 0, height: 46, padding: "0 14px", border: "1px solid", borderColor: GRAY_200, borderRadius: "12px",
                    background: "#fff", color: GRAY_700, fontFamily: "inherit", fontSize: 13.5, fontWeight: 600, cursor: "pointer",
                    "&:hover": { background: GRAY_75 },
                  }}
                >
                  Modifier l'intervention
                </Box>
              )}
              {entry.kind === "INTERVENTION" && (
                <Box
                  component="button"
                  type="button"
                  onClick={onDeleteIntervention}
                  disabled={isBusy}
                  tabIndex={open ? 0 : -1}
                  aria-label="Supprimer l'intervention"
                  title="Supprimer l'intervention"
                  sx={{
                    flexShrink: 0, width: 46, height: 46, border: "1px solid", borderColor: GRAY_200, borderRadius: "12px",
                    background: "#fff", color: GRAY_500, display: "grid", placeItems: "center", cursor: "pointer",
                    "&:hover": { background: RED_50, color: RED_700, borderColor: RED_100 },
                  }}
                >
                  <TrashIcon />
                </Box>
              )}
            </Box>
          )}
        </Box>
      </Box>
    </Box>
  );
}

// ─────────────────────────────────────────────────────────────────────────
// Ligne matériel (DOCUMENTATION §7)
// ─────────────────────────────────────────────────────────────────────────

type MaterialLineRowProps = {
  line: EncodingMaterialLine;
  editable: boolean;
  busy: boolean;
  isNew: boolean;
  mark?: Mark;
  tabIndex: number;
  onInc: () => void;
  onDec: () => void;
  onEdit: () => void;
  onRemove: () => void;
};

/**
 * D-193 — présence du délégué dans l'en-tête de la carte (visible repliée). Réponse enregistrée
 * et pertinence actuelle viennent du backend ; seul « non renseigné » est mis en avant, puisqu'il
 * bloque la validation. Une réponse enregistrée sans incidence selon le paramétrage actuel garde
 * son libellé (pastille neutre) et sa mention reste visible à côté, jamais seulement en infobulle.
 */
const PRESENCE_PILL_STYLE: Record<RepresentativePresenceTone, { bg: string; fg: string; border: string }> = {
  PRESENT: { bg: "rgba(255,255,255,.16)", fg: "#fff", border: "transparent" },
  ABSENT: { bg: "rgba(255,255,255,.16)", fg: "#fff", border: "transparent" },
  UNKNOWN: { bg: AMBER_100, fg: GRAY_950, border: "transparent" },
  NOT_APPLICABLE: { bg: "transparent", fg: "rgba(255,255,255,.72)", border: "rgba(255,255,255,.32)" },
};

const PRESENCE_WITHOUT_EFFECT_STYLE = { bg: "transparent", fg: "#fff", border: "rgba(255,255,255,.32)" };

function PresencePill({ presence }: { presence: RepresentativePresenceDisplay }) {
  const style = presence.note ? PRESENCE_WITHOUT_EFFECT_STYLE : PRESENCE_PILL_STYLE[presence.tone];
  return (
    <>
      <Box
        component="span"
        data-testid="representative-presence"
        data-state={presence.tone}
        data-without-effect={presence.note ? "true" : undefined}
        title={presence.description}
        sx={{
          display: "inline-flex", alignItems: "center", gap: "5px", height: 20, px: "8px", borderRadius: "999px",
          border: "1px solid", borderColor: style.border, background: style.bg, color: style.fg,
          fontSize: 11, fontWeight: 700, whiteSpace: "nowrap",
        }}
      >
        {presence.tone === "UNKNOWN" && <Box component="span" aria-hidden sx={{ width: 6, height: 6, borderRadius: "999px", background: AMBER_700 }} />}
        {presence.label}
      </Box>
      {presence.note && (
        <Box component="span" data-testid="representative-presence-note" sx={{ fontSize: 11, fontWeight: 500, color: "rgba(255,255,255,.72)" }}>
          {presence.note}
        </Box>
      )}
    </>
  );
}

function MaterialLineRow({ line, editable, busy, isNew, mark, tabIndex, onInc, onDec, onEdit, onRemove }: MaterialLineRowProps) {
  const qtyNum = parseFloat(line.quantity) || 0;
  const name = line.item?.label ?? "—";
  const firmName = line.item?.firm?.name ?? "—";

  return (
    <Box
      role={editable ? "button" : undefined}
      tabIndex={editable ? tabIndex : undefined}
      onClick={editable ? onEdit : undefined}
      onKeyDown={editable ? (e: React.KeyboardEvent) => { if (e.key === "Enter" || e.key === " ") { e.preventDefault(); onEdit(); } } : undefined}
      aria-label={editable ? `Modifier ${name}` : undefined}
      sx={{
        display: "flex", alignItems: "center", gap: "12px", padding: "13px 0", borderBottom: "1px solid", borderColor: GRAY_150,
        flexWrap: "wrap", rowGap: "8px", cursor: editable ? "pointer" : "default",
        "&:hover": editable ? { background: GREEN_50 } : undefined,
        "@media (min-width:600px)": { flexWrap: "nowrap" },
      }}
    >
      <Box aria-hidden sx={{ width: 38, height: 38, flexShrink: 0, borderRadius: "10px", background: GREEN_50, border: "1px solid", borderColor: GREEN_200, color: GREEN_800, display: "grid", placeItems: "center", fontSize: 10.5, fontWeight: 800 }}>
        {initials(firmName)}
      </Box>
      <Box sx={{ flex: "1 1 60%", minWidth: 0, "@media (min-width:600px)": { flex: 1 } }}>
        <Box sx={{ display: "flex", alignItems: "center", gap: "8px", flexWrap: "wrap" }}>
          <Box sx={{ fontSize: 15, fontWeight: 700, color: GRAY_950 }}>{name}</Box>
          {line.item?.isImplant && (
            <Box sx={{ display: "inline-flex", alignItems: "center", height: 19, px: "8px", borderRadius: "999px", background: BLUE_50, border: "1px solid", borderColor: BLUE_100, color: BLUE_700, fontSize: 10.5, fontWeight: 800, letterSpacing: ".03em", textTransform: "uppercase" }}>
              Implant
            </Box>
          )}
          <DeviceMark mark={mark} />
          {isNew && (
            <Box sx={{ display: "inline-flex", alignItems: "center", height: 19, px: "8px", borderRadius: "999px", background: GREEN_100, color: GREEN_800, fontSize: 10.5, fontWeight: 800, letterSpacing: ".03em", textTransform: "uppercase" }}>
              Nouveau
            </Box>
          )}
        </Box>
        <Box sx={{ mt: "3px", fontSize: 12, color: GRAY_500 }}>
          {firmName}{line.item?.referenceCode ? ` · ${line.item.referenceCode}` : ""}
        </Box>
        {line.comment ? (
          <Box sx={{ mt: "2px", fontSize: 11.5, color: GRAY_400 }}>{line.comment}</Box>
        ) : null}
      </Box>

      {editable ? (
        <Box sx={{ flexShrink: 0, display: "flex", alignItems: "center", gap: "2px", background: GRAY_75, border: "1px solid", borderColor: GRAY_200, borderRadius: "11px", padding: "3px" }}>
          <Box
            component="button"
            type="button"
            aria-label={`Diminuer la quantité de ${name}`}
            onClick={(e) => { e.stopPropagation(); onDec(); }}
            disabled={busy || qtyNum <= 1}
            sx={{
              width: 32, height: 32, border: "1px solid", borderColor: GRAY_200, borderRadius: "8px", background: "#fff",
              color: GRAY_700, fontFamily: "inherit", fontSize: 16, fontWeight: 700, cursor: "pointer",
              display: "grid", placeItems: "center", transition: "border-color 120ms, color 120ms",
              "&:hover:not(:disabled)": { borderColor: GREEN_600, color: GREEN_700 },
              "&:disabled": { opacity: 0.45, cursor: "default" },
            }}
          >
            −
          </Box>
          <Box sx={{ minWidth: 38, textAlign: "center", fontSize: 15, fontWeight: 800, color: GRAY_950, fontVariantNumeric: "tabular-nums" }} aria-live="polite">
            x{displayQty(line.quantity)}
          </Box>
          <Box
            component="button"
            type="button"
            aria-label={`Augmenter la quantité de ${name}`}
            onClick={(e) => { e.stopPropagation(); onInc(); }}
            disabled={busy}
            sx={{
              width: 32, height: 32, border: "1px solid", borderColor: GRAY_200, borderRadius: "8px", background: "#fff",
              color: GRAY_700, fontFamily: "inherit", fontSize: 16, fontWeight: 700, cursor: "pointer",
              display: "grid", placeItems: "center", transition: "border-color 120ms, color 120ms",
              "&:hover:not(:disabled)": { borderColor: GREEN_600, color: GREEN_700 },
              "&:disabled": { opacity: 0.45, cursor: "default" },
            }}
          >
            +
          </Box>
        </Box>
      ) : (
        <Box sx={{ flexShrink: 0, fontSize: 15, fontWeight: 700, color: GRAY_500, fontVariantNumeric: "tabular-nums" }}>
          {displayQty(line.quantity)} {line.item?.unit ?? ""}
        </Box>
      )}

      {editable && (
        <Box
          component="button"
          type="button"
          onClick={(e) => { e.stopPropagation(); onRemove(); }}
          disabled={busy}
          aria-label={`Retirer ${name}`}
          title="Retirer ce matériel"
          sx={{
            flexShrink: 0, width: 34, height: 34, border: "1px solid", borderColor: GRAY_200, borderRadius: "9px",
            background: "#fff", color: GRAY_400, display: "grid", placeItems: "center", cursor: "pointer",
            transition: "background 120ms, color 120ms, border-color 120ms",
            "&:hover": { background: RED_50, color: RED_700, borderColor: RED_100 },
          }}
        >
          <TrashIcon />
        </Box>
      )}
    </Box>
  );
}

// ─────────────────────────────────────────────────────────────────────────
// Demande hors catalogue ("À préciser") et matériel suggéré (Lot 6)
// ─────────────────────────────────────────────────────────────────────────

function MaterialRequestRow({ label, referenceCode, comment, firmName, quantity, pending, mark }: { mark?: Mark; label: string; referenceCode: string; comment?: string | null; firmName?: string | null; quantity?: string | null; pending: boolean }) {
  const details = [firmName, quantity ? `Qté ${formatRequestQuantity(quantity)}` : null, referenceCode ? `Réf : ${referenceCode}` : null].filter(Boolean).join(" · ");
  return (
    <Box sx={{ display: "flex", alignItems: "center", gap: "12px", padding: "13px 0", borderBottom: "1px solid", borderColor: GRAY_150 }}>
      <Box sx={{ flex: 1, minWidth: 0 }}>
        <Box sx={{ fontSize: 15, fontWeight: 700, color: GRAY_950, overflowWrap: "anywhere" }}>{label}</Box>
        {details && <Box sx={{ mt: "3px", fontSize: 12, color: GRAY_500 }}>{details}</Box>}
        {comment && <Box sx={{ mt: "3px", fontSize: 12.5, color: GRAY_500, whiteSpace: "pre-wrap", overflowWrap: "anywhere" }}>{comment}</Box>}
      </Box>
      <DeviceMark mark={mark} />
      {pending ? (
        <Box sx={{ flexShrink: 0, fontSize: 11, fontWeight: 600, fontStyle: "italic", color: GRAY_500 }}>Enregistrement…</Box>
      ) : (
        <Box sx={{ flexShrink: 0, display: "inline-flex", alignItems: "center", height: 20, px: "8px", borderRadius: "999px", background: AMBER_50, color: AMBER_700, fontSize: 11, fontWeight: 700 }}>
          À préciser
        </Box>
      )}
    </Box>
  );
}

/** "2.00" → "2", "1.50" → "1,5" — affichage seul, la valeur reste celle du serveur. */
function formatRequestQuantity(quantity: string): string {
  return String(Number(quantity)).replace(".", ",");
}

function SuggestedMaterialRow({ label, firmName, disabled, tabIndex, onAdd }: { label: string; firmName: string; disabled: boolean; tabIndex: number; onAdd: () => void }) {
  return (
    <Box sx={{ display: "flex", alignItems: "center", gap: "12px", padding: "13px 0", borderBottom: "1px solid", borderColor: GRAY_150 }}>
      <Box sx={{ flex: 1, minWidth: 0 }}>
        <Box sx={{ fontSize: 15, fontWeight: 700, color: GRAY_950, whiteSpace: "nowrap", overflow: "hidden", textOverflow: "ellipsis" }}>{label}</Box>
        <Box sx={{ mt: "3px", fontSize: 12, color: GRAY_500 }}>Suggéré — {firmName}</Box>
      </Box>
      <Box
        component="button"
        type="button"
        disabled={disabled}
        tabIndex={tabIndex}
        onClick={onAdd}
        sx={{
          flexShrink: 0, border: "1px solid", borderColor: GREEN_500, borderRadius: "999px", background: "#fff",
          color: GREEN_700, fontSize: 12, fontWeight: 700, padding: "4px 10px", cursor: "pointer", fontFamily: "inherit",
          "&:hover": { background: GREEN_50 },
        }}
      >
        Ajouter
      </Box>
    </Box>
  );
}

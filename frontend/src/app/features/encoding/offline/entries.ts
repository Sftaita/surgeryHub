import type {
  CatalogFirm, CatalogInterventionType, CatalogItem, CreateInterventionBody, CreateInterventionTypeRequestBody, CreateMaterialItemRequestBody,
  CreateMaterialLineBody, EncodingMaterialItemRequest, EncodingMaterialLine, MissionEncodingDraftEntry, MissionEncodingEntry,
  MissionEncodingInterventionEntry, MissionEncodingResponse, PatchInterventionBody,
} from "../api/encoding.types";
import type { MissionExecutionInfo } from "../../missions/api/missions.api";
import type { PrestationPresence, PrestationView } from "../../prestations/api/prestations.api";
import { elementKey, type OutboxState, type ServerValue } from "./outbox";
import type { Field, PendingOp } from "./outboxStore";

type Catalog = { interventionTypes?: CatalogInterventionType[]; firms?: CatalogFirm[]; items?: CatalogItem[] } | null | undefined;
const firmOf = (catalog: Catalog, id: number | null | undefined) => {
  const firm = id == null ? null : (catalog?.firms ?? []).find((f) => f.id === id);
  return firm ? { id: firm.id, name: firm.name } : null;
};

// ── What an entry looks like before the server has answered ──

export function newIntervention(tempId: number, body: CreateInterventionBody, catalog: Catalog): MissionEncodingInterventionEntry {
  const type = (catalog?.interventionTypes ?? []).find((t) => t.id === body.interventionTypeId) ?? null;
  return {
    kind: "INTERVENTION", id: tempId, requestId: null, orderIndex: body.orderIndex, label: type?.label ?? "", interventionType: type,
    firm: firmOf(catalog, body.primaryFirmId), requestedFirmNameSnapshot: null, status: "CATALOGUED", readOnly: false,
    materialLines: [], materialItemRequests: [], representativePresent: body.representativePresent ?? null, withoutFirm: body.withoutFirm === true,
  };
}

export function changedIntervention(body: PatchInterventionBody, catalog: Catalog): Partial<MissionEncodingInterventionEntry> {
  const type = (catalog?.interventionTypes ?? []).find((t) => t.id === body.interventionTypeId);
  return {
    ...(type ? { interventionType: type, label: type.label } : {}),
    ...("primaryFirmId" in body ? { firm: firmOf(catalog, body.primaryFirmId), withoutFirm: body.withoutFirm === true } : {}),
    ...("representativePresent" in body ? {
      representativePresent: body.representativePresent ?? null,
      representativePresenceRecorded: body.representativePresent == null ? "NOT_RECORDED" as const : body.representativePresent ? "PRESENT" as const : "ABSENT" as const,
    } : {}),
    ...("selectedChoiceOptionId" in body ? { selectedChoiceOptionId: body.selectedChoiceOptionId } : {}),
  };
}

export function newDraft(tempId: number, body: CreateInterventionTypeRequestBody, orderIndex: number, catalog: Catalog): MissionEncodingDraftEntry {
  const firm = firmOf(catalog, body.requestedFirmId);
  return {
    kind: "DRAFT", id: tempId, requestId: tempId, orderIndex, label: body.label, interventionType: null, firm,
    requestedFirmNameSnapshot: firm?.name ?? null, proposedFirmName: body.proposedFirmName ?? null, withoutFirm: body.withoutFirm === true,
    status: "OPEN", readOnly: false, materialLines: [], materialItemRequests: [],
  };
}

export function newLine(tempId: number, body: CreateMaterialLineBody, catalog: Catalog): EncodingMaterialLine | null {
  const item = (catalog?.items ?? []).find((i) => i.id === body.itemId);
  return item ? {
    id: tempId, missionInterventionId: body.missionInterventionId ?? null, interventionDraftId: body.interventionDraftId ?? null,
    item: { id: item.id, label: item.label, referenceCode: item.referenceCode, unit: item.unit, isImplant: item.isImplant, firm: { id: item.firm.id, name: item.firm.name } },
    quantity: body.quantity, comment: body.comment ?? "",
  } : null;
}

export function newRequest(tempId: number, body: CreateMaterialItemRequestBody, catalog: Catalog): EncodingMaterialItemRequest {
  return {
    id: tempId, label: body.label, referenceCode: body.referenceCode ?? "", comment: body.comment ?? "",
    proposedFirm: firmOf(catalog, body.firmId), proposedFirmName: body.proposedFirmName ?? null, quantity: body.quantity,
  };
}

// ── The same words for what the person entered and for what the server holds ──

const PRESENCE = { PRESENT: "présent", ABSENT: "absent", NOT_RECORDED: "non renseignée" } as const;
export function interventionFields(e: MissionEncodingInterventionEntry): Field[] {
  return [
    ["Intervention", e.label || "—"],
    ["Firme", e.firm?.name ?? (e.withoutFirm ? "Aucune firme" : "—")],
    ...(e.representativePresenceRelevant ? [["Délégué", PRESENCE[e.representativePresenceRecorded ?? "NOT_RECORDED"]] as Field] : []),
  ];
}
export function lineFields(l: EncodingMaterialLine): Field[] {
  return [["Matériel", l.item?.label ?? "—"], ["Quantité", String(parseFloat(l.quantity) || 0)], ["Commentaire", l.comment || "—"]];
}
const hour = (iso: string | null | undefined) => iso
  ? new Intl.DateTimeFormat("fr-BE", { timeZone: "Europe/Brussels", day: "2-digit", month: "2-digit", hour: "2-digit", minute: "2-digit" }).format(new Date(iso))
  : "non renseigné";
export const hoursFields = (x: Pick<MissionExecutionInfo, "actualStartAt" | "actualEndAt">): Field[] => [["Début", hour(x.actualStartAt)], ["Fin", hour(x.actualEndAt)]];

/** Current value of the element an operation touches, read in the server's answer. */
export function serverValue(op: PendingOp, entries: MissionEncodingEntry[]): ServerValue {
  if (op.kind.startsWith("intervention.")) {
    const e = entries.find((x): x is MissionEncodingInterventionEntry => x.kind === "INTERVENTION" && x.id === op.targetId);
    return e ? { version: e.version ?? null, fields: interventionFields(e), body: {} } : null;
  }
  const line = entries.flatMap((e) => e.materialLines ?? []).find((l) => l.id === op.targetId);
  return line ? { version: line.version ?? null, fields: lineFields(line), body: {} } : null;
}

// ── The screen: the server's data, plus what is still on the device ──

export type Shown = PendingOp & { realId?: number | null };
export const shown = (state: OutboxState): Shown[] => [...state.settling, ...state.ops];

export function withPending(encoding: MissionEncodingResponse, state: OutboxState): MissionEncodingResponse {
  const ops = shown(state);
  if (ops.length === 0) return encoding;
  const real = (id: number | null | undefined) => (id == null ? null : state.temps.get(id) ?? id);
  const missions = new Set([encoding.mission.id, ...(encoding.entries ?? []).map((e) => e.missionId)]);
  let entries = encoding.entries ?? [];
  const onLines = (change: (lines: EncodingMaterialLine[]) => EncodingMaterialLine[]) => { entries = entries.map((e) => ({ ...e, materialLines: change(e.materialLines ?? []) })); };
  for (const op of ops) {
    if (!missions.has(op.missionId)) continue;
    const id = real(op.realId ?? op.targetId ?? op.tempId);
    const body = (op.body ?? {}) as { missionInterventionId?: number; interventionDraftId?: number };
    const inParent = <T extends { id: number }>(list: (e: MissionEncodingEntry) => T[], put: (e: MissionEncodingEntry, items: T[]) => MissionEncodingEntry) => {
      const kind = body.missionInterventionId != null ? "INTERVENTION" : "DRAFT";
      const parent = real(body.missionInterventionId ?? body.interventionDraftId);
      entries = entries.map((e) => (e.kind === kind && e.id === parent && op.view && !list(e).some((x) => x.id === id) ? put(e, [...list(e), { ...(op.view as T), id: id as number }]) : e));
    };
    switch (op.kind) {
      case "intervention.create": case "draft.create": {
        const view = op.view as MissionEncodingEntry;
        if (!entries.some((e) => e.kind === view.kind && e.id === id)) entries = [...entries, { ...view, id: id as number, missionId: op.missionId }];
        break;
      }
      case "intervention.patch": entries = entries.map((e) => (e.kind === "INTERVENTION" && e.id === id ? { ...e, ...(op.view as object) } : e)); break;
      case "intervention.delete": entries = entries.filter((e) => !(e.kind === "INTERVENTION" && e.id === id)); break;
      case "line.create": inParent((e) => e.materialLines ?? [], (e, materialLines) => ({ ...e, materialLines }) as MissionEncodingEntry); break;
      case "request.create": inParent((e) => e.materialItemRequests ?? [], (e, materialItemRequests) => ({ ...e, materialItemRequests }) as MissionEncodingEntry); break;
      case "line.patch": onLines((ls) => ls.map((l) => (l.id === id ? { ...l, ...(op.view as object) } : l))); break;
      case "line.delete": onLines((ls) => ls.filter((l) => l.id !== id)); break;
      case "hours": case "presence": break;
    }
  }
  return { ...encoding, entries };
}

export function withPendingHours<T extends MissionExecutionInfo | undefined>(execution: T, missionId: number, state: OutboxState): T | MissionExecutionInfo {
  const last = shown(state).filter((o) => o.kind === "hours" && o.missionId === missionId).at(-1);
  return last ? { ...(last.view as MissionExecutionInfo), version: execution?.version } : execution;
}

/** Heures communes of a multi-room day, with those still on the device. */
export function withPendingPresence(prestation: PrestationView, state: OutboxState): PrestationView {
  const last = shown(state).filter((o) => o.kind === "presence" && prestation.missionIds.includes(o.missionId)).at(-1);
  return last ? { ...prestation, presence: { ...(prestation.presence ?? { id: 0, revision: 0, missionIds: prestation.missionIds, allocationRule: "" }), ...(last.view as Pick<PrestationPresence, "actualStartAt" | "actualEndAt" | "totalMinutes">) } } : prestation;
}

export type Mark = "waiting" | "attention";
/** What to write next to each element: still on the device, or waiting for a decision. */
export function marks(state: OutboxState): Map<string, Mark> {
  const result = new Map<string, Mark>();
  for (const op of state.ops) {
    const mark = op.state === "waiting" ? "waiting" : "attention";
    const key = elementKey({ ...op, targetId: op.targetId === null ? null : state.temps.get(op.targetId) ?? op.targetId });
    if (result.get(key) !== "attention") result.set(key, mark);
  }
  return result;
}

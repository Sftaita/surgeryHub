import { useSyncExternalStore } from "react";
import { apiClient } from "../../../api/apiClient";
import { readAuth } from "../../../auth/authStorage";
import { queryClient } from "../../../providers/queryClient";
import { fetchMissionEncoding } from "../api/encoding.api";
import { getMissionExecution, type MissionExecutionInfo } from "../../missions/api/missions.api";
import { fetchPrestation, type PrestationView } from "../../prestations/api/prestations.api";
import { hoursFields, serverValue } from "./entries";
import { Outbox, type NewOp, type OutboxState, type Reply, type Transport } from "./outbox";
import { openOutboxStore, type PendingOp } from "./outboxStore";

const SEND_TIMEOUT_MS = 20_000;
const NOTHING: OutboxState = { ops: [], settling: [], temps: new Map(), confirmedAt: null };

type Session = { userId: number; enabled: boolean; outbox: Outbox; close: () => void };
let session: Session | null = null;
let asked: { userId: number; enabled: boolean } | null = null;
const listeners = new Set<() => void>();
const notify = () => listeners.forEach((l) => l());

/** Who the stored session belongs to: a token renewed for the same person changes nothing. */
export function identityOf(token: string | undefined): string | null {
  try {
    const claims = JSON.parse(atob(token!.split(".")[1].replace(/-/g, "+").replace(/_/g, "/"))) as { username?: string; sub?: string };
    return claims.username ?? claims.sub ?? null;
  } catch { return null; }
}

const url = (op: PendingOp): [method: string, path: string] => {
  const m = `/api/missions/${op.missionId}`;
  switch (op.kind) {
    case "intervention.create": return ["POST", `${m}/interventions`];
    case "intervention.patch": return ["PATCH", `${m}/interventions/${op.targetId}`];
    case "intervention.delete": return ["DELETE", `${m}/interventions/${op.targetId}`];
    case "draft.create": return ["POST", `${m}/intervention-type-requests`];
    case "line.create": return ["POST", `${m}/material-lines`];
    case "line.patch": return ["PATCH", `${m}/material-lines/${op.targetId}`];
    case "line.delete": return ["DELETE", `${m}/material-lines/${op.targetId}`];
    case "request.create": return ["POST", `${m}/material-item-requests`];
    case "hours": return ["PATCH", `${m}/execution`];
    case "presence": return ["PUT", `${m}/prestation/presence`];
  }
};

export function httpTransport(identity: string | null): Transport {
  return {
    async send(op) {
      const [method, path] = url(op);
      const { data } = await apiClient.request<Reply | null>({
        method, url: path, data: op.kind === "presence" ? { ...op.body, expectedRevision: op.version ?? 0 /* none seen: one entered elsewhere is a conflict */ } : op.body ?? undefined, timeout: SEND_TIMEOUT_MS,
        headers: { "X-Operation-Id": op.id, ...(op.version !== null ? { "If-Match": `"${op.version}"` } : {}) },
      });
      if (op.kind === "presence") return { ...(data || {}), version: (data as unknown as Partial<PrestationView> | null)?.presence?.revision ?? null };
      // A request for a new intervention carries its material on the draft, not on the request.
      const draftId = (data as { draftId?: number } | null)?.draftId;
      return { ...(data || {}), ...(draftId != null ? { id: draftId } : {}) };
    },
    async current(op) {
      if (op.kind === "presence") {
        const { presence } = await fetchPrestation(op.missionId);
        return presence ? { version: presence.revision, fields: hoursFields(presence), body: {} } : null;
      }
      if (op.kind === "hours") {
        const x = await getMissionExecution(op.missionId);
        const same = (k: "actualStartAt" | "actualEndAt") => {
          const sent = (op.body as Record<string, string | null> | null)?.[k];
          return sent && x[k] && Date.parse(sent) === Date.parse(x[k] as string) ? sent : x[k]; // same instant, written otherwise
        };
        return { version: x.version ?? null, fields: hoursFields(x), body: { actualStartAt: same("actualStartAt"), actualEndAt: same("actualEndAt") } };
      }
      return serverValue(op, (await fetchMissionEncoding(op.missionId)).entries ?? []);
    },
    async ready() { return navigator.onLine && identity !== null && identityOf(readAuth()?.accessToken) === identity; },
  };
}

/** Resolves once every screen's data is more recent than the confirmation: nothing disappears in between. */
async function readAgain(op: PendingOp, reply: Reply) {
  if (op.kind === "hours" && !reply.replayed) queryClient.setQueryData(["mission-execution", op.missionId], reply as unknown as MissionExecutionInfo);
  if (op.kind === "presence") void queryClient.invalidateQueries({ queryKey: ["mission-execution"] });
  const started = Date.now();
  const roots = op.kind === "hours" ? [["mission-execution", op.missionId]] : op.kind === "presence" ? [["prestation"]] : [["missionEncoding"], ["prestationEncoding"]];
  for (const queryKey of [["mission", op.missionId], ["missions"], ["encoding-tracking"], ["prestation"]]) void queryClient.invalidateQueries({ queryKey });
  for (;;) {
    await Promise.all(roots.map((queryKey) => queryClient.invalidateQueries({ queryKey })));
    const late = roots.flatMap((queryKey) => queryClient.getQueryCache().findAll({ queryKey, type: "active" }))
      .some((q) => q.state.dataUpdatedAt < started && !((q.state.error as { response?: { status?: number } } | null)?.response?.status));
    if (!late) return;
    await new Promise((r) => setTimeout(r, 3_000));
  }
}

/** The queue of the signed-in instrumentist. Off: nothing new enters it, what it holds still leaves. */
export async function startOffline(userId: number, enabled: boolean): Promise<void> {
  asked = { userId, enabled };
  if (session?.userId === userId) { if (session.enabled !== enabled) { session = { ...session, enabled }; notify(); } return; }
  close();
  const identity = identityOf(readAuth()?.accessToken);
  const store = await openOutboxStore(userId).catch(() => null); // private browsing: phase A still applies
  if (!store || asked?.userId !== userId) { store?.close(); return; }
  const name = `surgicalhub-saisies-${userId}`;
  const channel = typeof BroadcastChannel === "undefined" ? null : new BroadcastChannel(name);
  const outbox = new Outbox(store, httpTransport(identity), {
    confirmed: readAgain,
    changed: () => channel?.postMessage("changed"),
    exclusive: async (run) => { await (navigator.locks ? navigator.locks.request(name, run) : run()); },
  });
  const wake = () => { if (document.visibilityState === "visible") void outbox.wake(); };
  if (channel) channel.onmessage = () => void outbox.reload();
  window.addEventListener("online", wake);
  document.addEventListener("visibilitychange", wake);
  session = { userId, enabled: asked.enabled, outbox, close: () => {
    window.removeEventListener("online", wake); document.removeEventListener("visibilitychange", wake);
    channel?.close(); outbox.stop();
  } };
  await outbox.reload();
  notify();
  void outbox.wake();
}

function close() { if (!session) return; session.close(); session = null; notify(); }

/** The session has ended, whatever the reason: the entries stay on the device for the same person. */
export function stopOffline() { asked = null; close(); }

export const pendingOnDevice = () => session?.outbox.get().ops.length ?? 0;
export const erasePending = () => session?.outbox.clear() ?? Promise.resolve();

const subscribe = (l: () => void) => { listeners.add(l); return () => { listeners.delete(l); }; };
const idle = () => () => {};
const nothing = () => NOTHING;

export function useOffline() {
  const s = useSyncExternalStore(subscribe, () => session);
  const state = useSyncExternalStore(s?.outbox.subscribe ?? idle, s?.outbox.get ?? nothing);
  return { outbox: s?.outbox ?? null, state, enabled: s?.enabled === true };
}

/** null: this device does not keep entries, the screen writes directly. */
export function useKeep(missionId: number): ((op: NewOp) => Promise<void>) | null {
  const { outbox, state, enabled } = useOffline();
  return outbox && (enabled || state.ops.some((o) => o.missionId === missionId)) ? (op) => outbox.add(op) : null;
}

export async function requiredOperations(missionIds: number[]): Promise<{ "X-Required-Operations"?: string }> {
  const ids = session ? (await Promise.all(missionIds.map((id) => session!.outbox.required(id)))).flat().slice(-200) : [];
  return ids.length ? { "X-Required-Operations": ids.join(",") } : {};
}
export const submittedOperations = (missionIds: number[]) => Promise.all(missionIds.map((id) => session?.outbox.submitted(id)));

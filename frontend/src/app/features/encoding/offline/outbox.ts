import type { Change, Field, OutboxStore, PendingOp, Snapshot } from "./outboxStore";

const CHANGED_ELSEWHERE = "Modifié ailleurs entre-temps. Rien n'a été remplacé : choisissez la version à garder.";
export const KEEP_DAYS = 7;
export const WARN_DAYS = 5;
const DAY = 86_400_000;
const RETRIES_MS = [2_000, 5_000, 15_000, 30_000, 60_000];
/** The server keeps the identifiers it applied for 30 days. */
const DONE_DAYS = 25;
const MAX_REQUIRED = 200;

export type NewOp = Pick<PendingOp, "missionId" | "kind" | "title" | "fields"> & Partial<Pick<PendingOp, "targetId" | "tempId" | "body" | "version" | "view">>;
export type Reply = { id?: number | null; version?: number | string | null; replayed?: boolean } & Record<string, unknown>;
export type ServerValue = { version: number | string | null; fields: Field[]; body: Record<string, unknown> } | null;

const statusOf = (e: unknown) => (e as { response?: { status?: number } } | null)?.response?.status;

export interface Transport {
  /** Sends one operation whose identifiers are all real. */
  send(op: PendingOp): Promise<Reply>;
  /** Current value of the element on the server; null if it no longer exists. */
  current(op: PendingOp): Promise<ServerValue>;
  /** Is there a network, and is the session still the one of the person who made these entries? */
  ready(): Promise<boolean>;
}

export type OutboxState = {
  ops: PendingOp[];
  /** Confirmed, displayed until the server's data has been read again. */
  settling: (PendingOp & { realId: number | null })[];
  /** Provisional identifiers already replaced by the server's. */
  temps: ReadonlyMap<number, number>;
  /** Last confirmation by the server. */
  confirmedAt: number | null;
};

const root = (kind: PendingOp["kind"]) => kind.split(".")[0];
/** Two operations on the same element have the same key. */
export const elementKey = (op: Pick<PendingOp, "kind" | "targetId" | "tempId" | "missionId">) =>
  op.kind === "hours" || op.kind === "presence" ? `${op.kind}:${op.missionId}` : `${root(op.kind)}:${op.tempId ?? op.targetId}`;
const parentKey = (op: PendingOp): string | null => {
  const b = op.body as { missionInterventionId?: number; interventionDraftId?: number } | null;
  if (op.kind !== "line.create" && op.kind !== "request.create") return null;
  return b?.missionInterventionId != null ? `intervention:${b.missionInterventionId}` : b?.interventionDraftId != null ? `draft:${b.interventionDraftId}` : null;
};

/** An operation and everything that only exists through it. */
export function withDependents(ops: PendingOp[], op: PendingOp): PendingOp[] {
  if (op.tempId === null) return [op];
  const keys = new Set([elementKey(op)]); const found = [op];
  for (const o of ops) {
    if (o.seq === op.seq) continue;
    if (keys.has(elementKey(o)) || keys.has(parentKey(o) ?? "")) { found.push(o); if (o.tempId !== null) keys.add(elementKey(o)); }
  }
  return found;
}

/** A creation has nothing to erase: an emptied field is simply not sent. */
const present = (body: Record<string, unknown>) => Object.fromEntries(Object.entries(body).filter(([, v]) => v !== null && v !== undefined));

const newId = () => crypto.randomUUID();
let lastTemp = 0;
export const newTempId = () => { lastTemp = Math.min(lastTemp - 1, -(Date.now() * 1000 + Math.floor(Math.random() * 1000))); return lastTemp; };

export class Outbox {
  private state: OutboxState = { ops: [], settling: [], temps: new Map(), confirmedAt: null };
  private readonly listeners = new Set<() => void>();
  /** What this device has itself saved: the screen may still show the version before. */
  private readonly versions = new Map<string, { from: number | string | null; to: number | string }>();
  private running: Promise<void> | null = null;
  private again = false;
  private failures = 0;
  private timer: ReturnType<typeof setTimeout> | null = null;
  private stopped = false;

  constructor(
    private readonly store: OutboxStore,
    private readonly transport: Transport,
    private readonly hooks: {
      /** The server confirmed: resolves once its data has been read again. */
      confirmed: (op: PendingOp, reply: Reply) => Promise<unknown>;
      /** One sender at a time, all tabs included. */
      exclusive?: (run: () => Promise<void>) => Promise<void>;
      changed?: () => void;
    },
    private readonly now: () => number = Date.now,
  ) {}

  readonly subscribe = (l: () => void) => { this.listeners.add(l); return () => { this.listeners.delete(l); }; };
  readonly get = () => this.state;
  private set(next: Partial<OutboxState>) { this.state = { ...this.state, ...next }; this.listeners.forEach((l) => l()); }

  async reload(also: Partial<OutboxState> = {}) { const s = await this.store.change((x) => ({ result: x })); if (!this.stopped) this.set({ ops: s.ops, temps: s.temps, ...also }); }
  private async change<T>(decide: (s: Snapshot) => Change<T>): Promise<T> { const r = await this.store.change(decide); await this.reload(); this.hooks.changed?.(); return r; }

  /** Resolves once the entry is on the device, not once it is on the server. */
  async add(input: NewOp): Promise<void> {
    const op: Omit<PendingOp, "seq"> = {
      id: newId(), targetId: null, tempId: null, body: null, version: null, view: null, ...input,
      createdAt: this.now(), attempted: false, state: "waiting", message: null, code: null, server: null,
    };
    for (const part of [op.body, op.view] as Record<string, unknown>[]) for (const k of Object.keys(part ?? {})) if (part[k] === undefined) delete part[k];
    await this.change(({ ops, temps }) => {
      if (op.targetId !== null) op.targetId = temps.get(op.targetId) ?? op.targetId;
      const key = elementKey(op);
      const known = this.versions.get(key);
      if (known && (op.version === null || op.version === known.from || (typeof op.version === "number" && typeof known.to === "number" && op.version < known.to))) op.version = known.to;
      const same = ops.filter((o) => elementKey(o) === key);
      const last = same.at(-1);
      if (op.kind.endsWith(".delete")) {
        const created = same.find((o) => o.tempId !== null);
        // Created here and never sent: nothing to tell the server.
        if (created && !created.attempted) return { result: undefined, remove: withDependents(ops, created).map((o) => o.seq) };
        return { result: undefined, remove: same.filter((o) => o.tempId === null && !o.attempted).map((o) => o.seq), add: [op] };
      }
      const mergeable = last && (op.kind.endsWith(".patch") || op.kind === "hours" || op.kind === "presence") && (!last.attempted || last.state !== "waiting") && last.state !== "expired"
        && (last.kind === op.kind || (last.kind === "line.create" && op.kind === "line.patch") || (last.kind === "intervention.create" && op.kind === "intervention.patch"));
      if (!mergeable) return { result: undefined, add: [op] };
      const corrected = last.state === "refused";
      return { result: undefined, put: [{
        ...last, body: last.tempId === null ? { ...last.body, ...op.body } : present({ ...last.body, ...op.body }), fields: op.fields,
        view: { ...(last.view as object | null), ...(op.view as object | null) },
        // Same identifier, other content: refused by the server. Nothing was applied, so a new one is safe.
        id: last.attempted ? newId() : last.id, attempted: false,
        ...(corrected ? { state: "waiting" as const, message: null, code: null } : {}),
      }] };
    });
    void this.flush();
  }

  /** Conflict: my entry replaces what the person has just been shown, nothing newer. */
  async keepMine(seq: number) {
    await this.change(({ ops }) => {
      const op = ops.find((o) => o.seq === seq);
      if (!op || op.state !== "conflict" || !op.server) return { result: undefined };
      const confirm = op.code === "CHOICE_OPTION_CHANGE_REQUIRES_CONFIRMATION" ? { confirmRemoveIncompatibleMaterial: true } : {};
      return { result: undefined, put: [{ ...op, id: newId(), body: op.body ? { ...op.body, ...confirm } : null, version: op.server.version, state: "waiting" as const, attempted: false, message: null, code: null, server: null }] };
    });
    void this.flush();
  }

  /** The only way an entry leaves the device without being saved: the person asked for it. */
  async discard(seq: number) {
    await this.change(({ ops }) => { const op = ops.find((o) => o.seq === seq); return { result: undefined, remove: op ? withDependents(ops, op).map((o) => o.seq) : [] }; });
    void this.flush();
  }

  async clear() { await this.store.clear(); this.set({ ops: [], settling: [], temps: new Map(), confirmedAt: null }); this.hooks.changed?.(); }

  /** Identifiers the server must know before it accepts a final submission. */
  required(missionId: number): Promise<string[]> {
    return this.store.change(({ done }) => ({ result: done.filter((d) => d.missionId === missionId && d.at > this.now() - DONE_DAYS * DAY).map((d) => d.id).slice(-MAX_REQUIRED) }));
  }
  submitted(missionId: number): Promise<void> {
    return this.store.change(({ done }) => ({ result: undefined, forgetDone: done.filter((d) => d.missionId === missionId || d.at <= this.now() - DONE_DAYS * DAY).map((d) => d.id) }));
  }

  stop() { this.stopped = true; if (this.timer) clearTimeout(this.timer); this.listeners.clear(); }

  /** Network back, application reopened: try now, whatever the delay reached. */
  wake() { this.failures = 0; return this.flush(); }

  flush(): Promise<void> {
    if (this.running) { this.again = true; return this.running; }
    if (this.timer) { clearTimeout(this.timer); this.timer = null; }
    const exclusive = this.hooks.exclusive ?? ((run) => run());
    this.running = (async () => {
      do {
        this.again = false;
        await exclusive(() => this.drain()).catch(() => this.later());
      } while (this.again && !this.stopped);
    })().finally(() => { this.running = null; });
    return this.running;
  }

  private later() {
    if (this.stopped || this.timer) return;
    this.timer = setTimeout(() => { this.timer = null; void this.flush(); }, RETRIES_MS[Math.min(this.failures++, RETRIES_MS.length - 1)]);
  }

  private async drain() {
    const busyMissions = new Set<number>();
    for (;;) {
      if (this.stopped) return;
      // Nothing is marked as sent while it cannot leave: entries made offline can still be merged or cancelled.
      const ready = await this.transport.ready();
      if (this.stopped) return;
      const expired = this.now() - KEEP_DAYS * DAY;
      const op = await this.store.change((s) => {
        const late = s.ops.filter((o) => o.state !== "expired" && o.createdAt <= expired).map((o) => ({ ...o, state: "expired" as const }));
        const next = ready ? this.next(s, busyMissions, expired) : null;
        return { result: next ? { ...next, attempted: true } : null, put: [...late, ...(next && !next.attempted ? [{ ...next, attempted: true }] : [])] };
      });
      await this.reload();
      if (!op) { if (busyMissions.size > 0 || (!ready && this.state.ops.length > 0)) this.later(); return; }
      let reply: Reply;
      try {
        reply = await this.transport.send(await this.resolved(op));
      } catch (e) {
        const status = statusOf(e);
        if (status === 401) return; // the entries wait for the same person to sign in again
        if (status === undefined) { this.later(); return; }
        if (status >= 500 || status === 429 || status === 408) { busyMissions.add(op.missionId); continue; }
        this.failures = 0;
        await this.refused(op, e);
        continue;
      }
      this.failures = 0;
      await this.confirm(op, reply);
    }
  }

  /** First entry that can leave; one that waits for a decision only holds back what depends on it. */
  private next({ ops, temps }: Snapshot, busy: Set<number>, expired: number): PendingOp | null {
    const held = new Set<string>();
    for (const op of ops) {
      const key = elementKey(op), parent = parentKey(op);
      const provisional = (k: string | null) => k !== null && Number(k.split(":")[1]) < 0 && op.tempId !== Number(k.split(":")[1]) && !temps.has(Number(k.split(":")[1]));
      if (op.state !== "waiting" || op.createdAt <= expired || busy.has(op.missionId) || held.has(key) || (parent && held.has(parent)) || provisional(key) || provisional(parent)) { held.add(key); continue; }
      return op;
    }
    return null;
  }

  private async resolved(op: PendingOp): Promise<PendingOp> {
    const temps = await this.store.change((s) => ({ result: s.temps }));
    const real = (id: unknown) => (typeof id === "number" && id < 0 ? temps.get(id) ?? id : id);
    const body = op.body ? { ...op.body } : null;
    for (const k of ["missionInterventionId", "interventionDraftId"]) if (body && k in body) body[k] = real(body[k]);
    return { ...op, targetId: real(op.targetId) as number | null, body };
  }

  private async confirm(op: PendingOp, reply: Reply) {
    const key = elementKey(op);
    const realId = op.tempId !== null ? Number(reply.id) : op.targetId;
    let version = reply.version ?? null;
    let clash: ServerValue | undefined;
    if (version === null && !op.kind.endsWith(".delete") && op.kind !== "draft.create" && op.kind !== "request.create") {
      const sent = await this.resolved(op);
      // No answer: stop here, the operation stays and is replayed later without effect.
      const server = await this.current({ ...sent, targetId: realId });
      version = server?.version ?? null;
      // One save moves the number by one. Further: someone else has changed it, the next entry must ask.
      const moved = typeof version === "number"
        ? (op.tempId !== null || op.version !== null) && version > Number(op.version ?? 0) + 1
        : Object.entries(sent.body ?? {}).some(([k, v]) => server !== null && k in server.body && String(server.body[k] ?? "") !== String(v ?? ""));
      if (server && moved) clash = server;
    }
    if (version !== null && !clash) {
      const known = { from: op.version, to: version };
      this.versions.set(key, known);
      if (op.tempId !== null) this.versions.set(`${root(op.kind)}:${realId}`, known);
    }
    await this.settle(op, realId, version, clash);
    if (this.stopped) return;
    void this.hooks.confirmed(op, reply).catch(() => undefined).finally(() => { if (!this.stopped) this.set({ settling: this.state.settling.filter((s) => s.seq !== op.seq) }); });
  }

  private async settle(op: PendingOp, realId: number | null, version: number | string | null, clash: ServerValue | undefined) {
    const key = elementKey(op);
    await this.store.change(({ ops }) => ({
      result: undefined,
      remove: [op.seq],
      done: [{ id: op.id, missionId: op.missionId, at: this.now() }],
      temps: op.tempId !== null ? [{ tempId: op.tempId, id: realId as number }] : [],
      put: ops.filter((o) => o.seq !== op.seq && elementKey(o) === key).map((o) => ({
        ...o, version: version ?? o.version,
        ...(clash ? { state: "conflict" as const, server: { version: clash.version, fields: clash.fields }, message: CHANGED_ELSEWHERE } : {}),
      })),
    }));
    // In one step: the element never appears twice, nor disappears.
    await this.reload({ settling: [...this.state.settling, { ...op, realId }], confirmedAt: this.now() });
    this.hooks.changed?.();
  }

  /** The element as the server holds it; null if it is gone or can no longer be read. */
  private async current(op: PendingOp): Promise<ServerValue> {
    try { return await this.transport.current(op); } catch (e) {
      const status = statusOf(e);
      if (status === undefined || status === 401 || status >= 500 || status === 429 || status === 408) throw e;
      return null;
    }
  }

  private async refused(op: PendingOp, e: unknown) {
    const error = (e as { response?: { data?: { error?: { code?: string; message?: string }; message?: string } } }).response?.data;
    const code = error?.error?.code ?? null;
    const message = error?.error?.message ?? error?.message ?? "Le serveur a refusé cette saisie.";
    const ask = code === "ENCODING_CONCURRENT_MODIFICATION" || code === "PRESENCE_REVISION_CHANGED" || code === "CHOICE_OPTION_CHANGE_REQUIRES_CONFIRMATION";
    const gone = op.kind.endsWith(".delete") && statusOf(e) === 404;
    const server = ask || gone ? await this.current(await this.resolved(op)) : null;
    await this.change(({ ops }) => {
      const o = ops.find((x) => x.seq === op.seq);
      if (!o) return { result: undefined };
      // Already deleted elsewhere: what the person wanted is done.
      if (gone && !server) return { result: undefined, remove: [o.seq] };
      return { result: undefined, put: [server
        ? { ...o, state: "conflict" as const, code, message: CHANGED_ELSEWHERE, server: { version: server.version, fields: server.fields } }
        : { ...o, state: "refused" as const, code, message: ask && !server ? "Cet élément n'existe plus sur le serveur." : message }] };
    });
  }
}

/** BL-142 (phase B) — what is kept on the device: entries of an encoding, never a password or a token. */
export type OpKind =
  | "intervention.create" | "intervention.patch" | "intervention.delete"
  | "draft.create" | "line.create" | "line.patch" | "line.delete" | "request.create" | "hours"
  /** Heures communes of a multi-room day: one entry for all its missions. */
  | "presence";

export type Field = [label: string, value: string];

export type PendingOp = {
  /** Order of entry, given by the store. */
  seq: number;
  /** Sent as X-Operation-Id: the server applies it once. */
  id: string;
  missionId: number;
  kind: OpKind;
  /** Element modified or deleted; negative: created here and not confirmed yet. */
  targetId: number | null;
  /** Provisional identifier of the element this operation creates. */
  tempId: number | null;
  body: Record<string, unknown> | null;
  /** Version the person was looking at (If-Match). */
  version: number | string | null;
  createdAt: number;
  /** The server may have received it: its content can no longer change. */
  attempted: boolean;
  state: "waiting" | "conflict" | "refused" | "expired";
  message: string | null;
  code: string | null;
  title: string;
  fields: Field[];
  /** Conflict: what the server holds now. */
  server: { version: number | string | null; fields: Field[] } | null;
  /** Element to display until the server returns the real one. */
  view: unknown;
};

export type Done = { id: string; missionId: number; at: number };
export type Change<T> = {
  result: T;
  add?: Omit<PendingOp, "seq">[];
  put?: PendingOp[];
  remove?: number[];
  done?: Done[];
  forgetDone?: string[];
  temps?: { tempId: number; id: number }[];
};
export type Snapshot = { ops: PendingOp[]; done: Done[]; temps: Map<number, number> };

/** One primitive: read everything, decide, write — atomically, including against another tab. */
export interface OutboxStore {
  change<T>(decide: (snapshot: Snapshot) => Change<T>): Promise<T>;
  clear(): Promise<void>;
  close(): void;
}

const STORES = ["ops", "done", "temps"] as const;

export function openOutboxStore(userId: number): Promise<OutboxStore> {
  return new Promise((resolve, reject) => {
    if (typeof indexedDB === "undefined") { reject(new Error("IndexedDB indisponible")); return; }
    const open = indexedDB.open(`surgicalhub-saisies-${userId}`, 1);
    open.onupgradeneeded = () => {
      open.result.createObjectStore("ops", { keyPath: "seq", autoIncrement: true });
      open.result.createObjectStore("done", { keyPath: "id" });
      open.result.createObjectStore("temps", { keyPath: "tempId" });
    };
    open.onerror = () => reject(open.error);
    open.onsuccess = () => {
      const db = open.result;
      const write = <T,>(run: (tx: IDBTransaction, done: (value: T) => void, fail: (e: unknown) => void) => void) => new Promise<T>((ok, ko) => {
        // « strict »: a confirmed entry survives a crash of the browser.
        const tx = db.transaction(STORES, "readwrite", { durability: "strict" } as IDBTransactionOptions);
        let value: T; let failure: unknown;
        tx.oncomplete = () => ok(value);
        tx.onabort = tx.onerror = () => ko(failure ?? tx.error);
        run(tx, (v) => { value = v; }, (e) => { failure = e; tx.abort(); });
      });
      resolve({
        change: (decide) => write((tx, done, fail) => {
          const [ops, sent, temps] = STORES.map((s) => tx.objectStore(s).getAll());
          temps.onsuccess = () => {
            try {
              const c = decide({
                ops: ops.result as PendingOp[], done: sent.result as Done[],
                temps: new Map((temps.result as { tempId: number; id: number }[]).map((t) => [t.tempId, t.id])),
              });
              c.remove?.forEach((seq) => tx.objectStore("ops").delete(seq));
              c.put?.forEach((op) => tx.objectStore("ops").put(op));
              c.add?.forEach((op) => tx.objectStore("ops").add(op));
              c.done?.forEach((d) => tx.objectStore("done").put(d));
              c.forgetDone?.forEach((id) => tx.objectStore("done").delete(id));
              c.temps?.forEach((t) => tx.objectStore("temps").put(t));
              done(c.result);
            } catch (e) { fail(e); }
          };
        }),
        clear: () => write<void>((tx, done) => { STORES.forEach((s) => tx.objectStore(s).clear()); done(undefined); }),
        close: () => db.close(),
      });
    };
  });
}

/** Same behaviour in memory (tests). */
export function memoryStore(): OutboxStore & { snapshot: () => Snapshot } {
  let ops: PendingOp[] = []; let done: Done[] = []; const temps = new Map<number, number>(); let seq = 0;
  const copy = <T,>(v: T): T => JSON.parse(JSON.stringify(v));
  const snapshot = () => ({ ops: copy(ops), done: copy(done), temps: new Map(temps) });
  return {
    snapshot,
    async change(decide) {
      const c = decide(snapshot());
      ops = ops.filter((o) => !c.remove?.includes(o.seq)).map((o) => copy(c.put?.find((p) => p.seq === o.seq) ?? o));
      c.add?.forEach((o) => ops.push(copy({ ...o, seq: ++seq })));
      done = [...done.filter((d) => !c.forgetDone?.includes(d.id) && !c.done?.some((x) => x.id === d.id)), ...(c.done ?? [])];
      c.temps?.forEach((t) => temps.set(t.tempId, t.id));
      return c.result;
    },
    async clear() { ops = []; done = []; temps.clear(); },
    close() {},
  };
}

import { beforeEach, describe, expect, it, vi } from "vitest";
import { Outbox, KEEP_DAYS, newTempId, type NewOp, type Reply, type Transport } from "./outbox";
import { memoryStore, type PendingOp } from "./outboxStore";

const DAY = 86_400_000;
const http = (status: number, code?: string) => Object.assign(new Error(String(status)), { response: { status, data: { error: { code, message: `refus ${code ?? status}` } } } });
const cut = () => new Error("Network Error");

/** A server that applies each identifier once and numbers its versions, like ours. */
function server() {
  const elements = new Map<string, { version: number; body: Record<string, unknown> }>();
  const applied = new Map<string, { id: number; print: string }>();
  let next = 100;
  const received: PendingOp[] = [];
  return {
    elements, applied, received,
    apply(op: PendingOp): Reply {
      received.push(op);
      const print = JSON.stringify([op.kind, op.targetId, op.body]);
      const before = applied.get(op.id);
      if (before) { if (before.print !== print) throw http(409, "OPERATION_ID_REUSED"); return { replayed: true, id: before.id }; }
      const kind = op.kind.split(".")[0];
      const key = `${kind}:${op.targetId ?? op.missionId}`;
      if (op.kind.endsWith(".create")) { const id = next++; elements.set(`${kind}:${id}`, { version: 1, body: { ...op.body } }); applied.set(op.id, { id, print }); return { id, version: 1 }; }
      const e = elements.get(key);
      if (!e) throw http(404);
      if (op.version !== null && op.version !== e.version) throw http(409, "ENCODING_CONCURRENT_MODIFICATION");
      applied.set(op.id, { id: op.targetId ?? 0, print });
      if (op.kind.endsWith(".delete")) { elements.delete(key); return {}; }
      e.version++; Object.assign(e.body, op.body);
      return { version: e.version };
    },
  };
}

function setup() {
  const store = memoryStore(); const srv = server();
  let now = 1_800_000_000_000; let user = true;
  const line = { send: null as null | ((op: PendingOp) => "before" | "after" | null) };
  const transport: Transport = {
    async send(op) {
      const where = line.send?.(op) ?? null;
      if (where === "before") throw cut();
      const reply = srv.apply(op);
      if (where === "after") throw cut();
      return reply;
    },
    async current(op) { const e = srv.elements.get(`${op.kind.split(".")[0]}:${op.targetId}`); return e ? { version: e.version, fields: [["Quantité", String(e.body.quantity)]], body: e.body } : null; },
    async ready() { return user; },
  };
  const open = () => new Outbox(store, transport, { confirmed: async () => undefined }, () => now);
  return { store, srv, line, open, later: (ms: number) => { now += ms; }, signOut: () => { user = false; }, signIn: () => { user = true; } };
}
const edit = (quantity: string, version = 1, extra: Partial<NewOp> = {}): NewOp => ({ missionId: 7, kind: "line.patch", targetId: 5, body: { quantity }, version, title: "Vis", fields: [["Quantité", quantity]], view: { quantity }, ...extra });
const settle = async (o: Outbox) => { for (let i = 0; i < 5; i++) await o.wake(); };

describe("saisies gardées sur l'appareil (BL-142, phase B)", () => {
  let t: ReturnType<typeof setup>; let o: Outbox;
  beforeEach(() => { vi.useFakeTimers({ toFake: ["setTimeout", "clearTimeout"] }); t = setup(); o = t.open(); t.srv.elements.set("line:5", { version: 1, body: { quantity: "1" } }); });

  it("garde la saisie sans réseau, même après fermeture, puis l'envoie une seule fois", async () => {
    t.line.send = () => "before";
    await o.add(edit("4")); await settle(o);
    expect(o.get().ops).toMatchObject([{ state: "waiting", body: { quantity: "4" } }]);
    o.stop();
    t.line.send = null;
    const reopened = t.open(); await settle(reopened);
    expect(t.srv.elements.get("line:5")).toEqual({ version: 2, body: { quantity: "4" } });
    expect(reopened.get().ops).toEqual([]);
    expect(await reopened.required(7)).toHaveLength(1);
  });

  it("réponse perdue : la même saisie repart avec le même identifiant, sans doublon", async () => {
    t.line.send = () => "after";
    await o.add({ missionId: 7, kind: "line.create", tempId: newTempId(), body: { quantity: "1" }, title: "Vis", fields: [], view: {} }); await settle(o);
    const sent = t.srv.received.length;
    t.line.send = null; await settle(o);
    expect(t.srv.received.length).toBe(sent + 1);
    expect(new Set(t.srv.received.map((r) => r.id)).size).toBe(1);
    expect([...t.srv.elements.keys()]).toEqual(["line:5", "line:100"]);
    expect(o.get().ops).toEqual([]);
  });

  it("plusieurs modifications sans réseau : une seule part, avec la dernière valeur", async () => {
    t.signOut();
    for (const q of ["2", "3", "4"]) await o.add(edit(q));
    expect(o.get().ops).toHaveLength(1);
    t.signIn(); await settle(o);
    expect(t.srv.received).toHaveLength(1);
    expect(t.srv.elements.get("line:5")?.body.quantity).toBe("4");
  });

  it("modifier pendant l'envoi : les deux partent dans l'ordre, sans conflit avec soi-même", async () => {
    t.line.send = () => "after"; await o.add(edit("2")); await settle(o);
    await o.add(edit("3")); // the screen still shows version 1
    t.line.send = null; await settle(o);
    expect(o.get().ops).toEqual([]);
    expect(t.srv.elements.get("line:5")).toEqual({ version: 3, body: { quantity: "3" } });
    await o.add(edit("9", 1)); await settle(o); // still the version seen before
    expect(t.srv.elements.get("line:5")?.body.quantity).toBe("9");
  });

  it("élément créé sans réseau : le matériel et les modifications suivent le vrai identifiant", async () => {
    t.line.send = () => "before";
    const itv = newTempId(), line = newTempId();
    await o.add({ missionId: 7, kind: "intervention.create", tempId: itv, body: { interventionTypeId: 1 }, title: "PTG", fields: [], view: {} }); await settle(o);
    await o.add({ missionId: 7, kind: "line.create", tempId: line, body: { missionInterventionId: itv, quantity: "1" }, title: "Vis", fields: [], view: {} });
    await o.add({ missionId: 7, kind: "line.patch", targetId: line, body: { quantity: "6" }, version: null, title: "Vis", fields: [], view: {} });
    expect(o.get().ops.map((x) => x.kind)).toEqual(["intervention.create", "line.create"]);
    t.line.send = null; await settle(o);
    expect(t.srv.elements.get("line:101")?.body).toEqual({ missionInterventionId: 100, quantity: "6" });
    expect(o.get().ops).toEqual([]);
  });

  it("créer puis supprimer sans envoi : rien ne part, rien ne reste", async () => {
    t.signOut();
    const itv = newTempId();
    const o2 = new Outbox(t.store, { send: vi.fn(), current: vi.fn(), ready: async () => false }, { confirmed: async () => undefined });
    await o2.add({ missionId: 7, kind: "intervention.create", tempId: itv, body: {}, title: "PTG", fields: [] });
    await o2.add({ missionId: 7, kind: "line.create", tempId: newTempId(), body: { missionInterventionId: itv }, title: "Vis", fields: [] });
    await o2.add({ missionId: 7, kind: "intervention.delete", targetId: itv, title: "PTG", fields: [] });
    expect(o2.get().ops).toEqual([]);
  });

  it("créer, perdre la réponse, puis supprimer : l'élément est bien supprimé du serveur", async () => {
    t.line.send = () => "after";
    const line = newTempId();
    await o.add({ missionId: 7, kind: "line.create", tempId: line, body: { quantity: "1" }, title: "Vis", fields: [], view: {} }); await settle(o);
    await o.add({ missionId: 7, kind: "line.delete", targetId: line, title: "Vis", fields: [] });
    t.line.send = null; await settle(o);
    expect([...t.srv.elements.keys()]).toEqual(["line:5"]);
    expect(o.get().ops).toEqual([]);
  });

  it("modifié ailleurs : montre les deux valeurs, n'écrase rien, et la personne choisit", async () => {
    t.line.send = () => "before"; await o.add(edit("4")); await settle(o);
    t.srv.elements.set("line:5", { version: 2, body: { quantity: "8" } });
    t.line.send = null; await settle(o);
    expect(o.get().ops).toMatchObject([{ state: "conflict", fields: [["Quantité", "4"]], server: { version: 2, fields: [["Quantité", "8"]] } }]);
    expect(t.srv.elements.get("line:5")?.body.quantity).toBe("8");
    // Changed once more while the person was reading: asks again, never overwrites what was not shown.
    t.srv.elements.set("line:5", { version: 3, body: { quantity: "9" } });
    await o.keepMine(o.get().ops[0].seq); await settle(o);
    expect(o.get().ops).toMatchObject([{ state: "conflict", server: { version: 3 } }]);
    await o.keepMine(o.get().ops[0].seq); await settle(o);
    expect(t.srv.elements.get("line:5")?.body.quantity).toBe("4");
    expect(o.get().ops).toEqual([]);
  });

  it("réponse perdue puis modification d'un tiers : la saisie suivante demande avant d'écraser", async () => {
    t.line.send = () => "after"; await o.add(edit("2")); await settle(o);
    await o.add(edit("3"));
    t.srv.elements.set("line:5", { version: 3, body: { quantity: "8" } });
    t.line.send = null; await settle(o);
    expect(o.get().ops).toMatchObject([{ state: "conflict", body: { quantity: "3" }, server: { version: 3 } }]);
    expect(t.srv.elements.get("line:5")?.body.quantity).toBe("8");
  });

  it("un refus ne bloque que ce qui en dépend, et se corrige", async () => {
    t.srv.elements.set("line:6", { version: 1, body: { quantity: "1" } });
    const apply = t.srv.apply; t.srv.apply = (op) => { if (op.targetId === 5 && op.body?.quantity === "0") throw http(422); return apply(op); };
    await o.add(edit("0")); await o.add(edit("2", 1, { targetId: 6 })); await settle(o);
    expect(o.get().ops).toMatchObject([{ targetId: 5, state: "refused", message: "refus 422" }]);
    expect(t.srv.elements.get("line:6")?.body.quantity).toBe("2");
    await o.add(edit("7")); await settle(o);
    expect(o.get().ops).toEqual([]);
    expect(t.srv.elements.get("line:5")?.body.quantity).toBe("7");
  });

  it("erreur du serveur sur une mission : les autres avancent, celle-ci repart plus tard", async () => {
    t.srv.elements.set("line:6", { version: 1, body: {} });
    let down = true; const apply = t.srv.apply; t.srv.apply = (op) => { if (down && op.missionId === 7) throw http(503); return apply(op); };
    await o.add(edit("2")); await o.add(edit("2", 1, { targetId: 6, missionId: 8 })); await settle(o);
    expect(o.get().ops).toMatchObject([{ missionId: 7, state: "waiting" }]);
    down = false; await vi.advanceTimersByTimeAsync(120_000); await o.flush();
    expect(o.get().ops).toEqual([]);
  });

  it("session d'une autre personne : rien ne part", async () => {
    t.signOut(); await o.add(edit("2")); await settle(o);
    expect(t.srv.received).toEqual([]);
    t.signIn(); await settle(o);
    expect(t.srv.received).toHaveLength(1);
  });

  it(`après ${KEEP_DAYS} jours : plus d'envoi, mais la saisie reste lisible jusqu'à la décision de la personne`, async () => {
    t.line.send = () => "before"; await o.add(edit("4")); await settle(o);
    const attempts = t.srv.received.length;
    t.later(KEEP_DAYS * DAY - 1000); await settle(o);
    expect(o.get().ops[0].state).toBe("waiting");
    t.later(2000); t.line.send = null; await settle(o);
    expect(t.srv.received).toHaveLength(attempts);
    expect(o.get().ops).toMatchObject([{ state: "expired", fields: [["Quantité", "4"]] }]);
    await o.discard(o.get().ops[0].seq);
    expect(o.get().ops).toEqual([]);
  });

  it("supprimé ailleurs : une suppression est déjà faite, une modification est signalée", async () => {
    t.srv.elements.delete("line:5");
    await o.add({ missionId: 7, kind: "line.delete", targetId: 5, version: 1, title: "Vis", fields: [] }); await settle(o);
    expect(o.get().ops).toEqual([]);
    await o.add(edit("2")); await settle(o);
    expect(o.get().ops).toMatchObject([{ state: "refused" }]);
    await o.discard(o.get().ops[0].seq);
  });

  it("supprimer de l'appareil un élément refusé emporte ce qui en dépend", async () => {
    const apply = t.srv.apply; t.srv.apply = (op) => { if (op.kind === "intervention.create") throw http(403); return apply(op); };
    const itv = newTempId();
    await o.add({ missionId: 7, kind: "intervention.create", tempId: itv, body: {}, title: "PTG", fields: [] }); await settle(o);
    await o.add({ missionId: 7, kind: "line.create", tempId: newTempId(), body: { missionInterventionId: itv }, title: "Vis", fields: [] }); await settle(o);
    expect(o.get().ops.map((x) => x.state)).toEqual(["refused", "waiting"]);
    await o.discard(o.get().ops[0].seq);
    expect(o.get().ops).toEqual([]);
  });
});

import { beforeEach, describe, expect, it, vi } from "vitest";
import { act, renderHook, waitFor } from "@testing-library/react";
import type { PlanningAdjustmentsInput, PreviewLineV2 } from "./planningV2.types";
import { composeLines } from "../tabs/constructionServer.testutil";
import { editLine, putBackLine, removeLine } from "./constructionAdjustments";

/**
 * D-198, revue de la PR #138 — le manager continue de saisir pendant que le serveur travaille :
 * rien n'est perdu, et ce qui vient d'être enregistré n'est pas renvoyé.
 */
const api = vi.hoisted(() => ({ previewPlanningV2: vi.fn(), generatePlanningV2: vi.fn(), reopenDraft: vi.fn(), evaluateDraft: vi.fn(), updateDraft: vi.fn() }));
vi.mock("./planningV2.api", () => api);
const { usePlanningConstruction } = await import("./usePlanningConstruction");

const JAN = 2027 * 12, FEB = JAN + 1;
const TARGET = { targetId: 1, siteId: 1, siteGroupId: null };
const NAMES = { surgeon: () => undefined, site: () => undefined, instrumentist: (id: number) => `I${id}` };
const ids = { [JAN]: 100, [FEB]: 200 } as Record<number, number>;

function line(postId: number, date: string): PreviewLineV2 {
  return {
    lineKey: `${postId}_${date}`, date, postId, surgeonId: 1, surgeonName: "S1", missionType: "BLOCK", startTime: "08:00", endTime: "13:00",
    siteId: 1, siteName: "Delta", instrumentistId: 9, instrumentistName: "I9", status: "COVERED",
    existingMissionId: null, existingInstrumentistId: null, existingInstrumentistName: null, freedFrom: false,
  };
}
const A = `5_2027-01-04`, B = `6_2027-01-05`, C = `7_2027-02-01`;
/** Contenu du serveur, par mois : modifié seulement par une génération ou un enregistrement. */
let stored: Record<string, PreviewLineV2[]>;
const body = (lines: PreviewLineV2[]) => ({ lines, previewVersion: "v", unresolvedAdjustments: [], summary: {}, generatedAt: "" });
const monthOf = (versionId: number) => (versionId === 100 ? "1" : "2");
const draft = (versionId: number, input: Partial<PlanningAdjustmentsInput> = {}) => ({ ...body(composeLines(stored[monthOf(versionId)], input)), divergent: false, version: { id: versionId } });
const write = (month: string, input: PlanningAdjustmentsInput) => {
  stored[month] = composeLines(stored[month], input).map((l, i) => ({ ...l, existingMissionId: 1000 + i }));
  return { created: 1, updated: 0, removed: 0, skipped: 0, rejectedAssignments: [] };
};
/** Le prochain appel fait son travail tout de suite, sa réponse attend `release()`. */
function hold(fn: ReturnType<typeof vi.fn>) {
  const normal = fn.getMockImplementation() as (...args: unknown[]) => Promise<unknown>;
  let release!: () => void;
  const gate = new Promise<void>((resolve) => { release = resolve; });
  fn.mockImplementationOnce(async (...args: unknown[]) => { const result = await normal(...args); await gate; return result; });
  return () => release();
}

beforeEach(() => {
  vi.clearAllMocks();
  stored = { "1": [line(5, "2027-01-04"), line(6, "2027-01-05")], "2": [line(7, "2027-02-01")] };
  api.previewPlanningV2.mockImplementation(async (input) => body(composeLines(stored[String(input.month)], input)));
  api.generatePlanningV2.mockImplementation(async (input) => ({ versionId: input.month === 1 ? 100 : 200, ...write(String(input.month), input) }));
  api.updateDraft.mockImplementation(async (id, input) => write(monthOf(id), input));
  api.reopenDraft.mockImplementation(async (id) => draft(id));
  api.evaluateDraft.mockImplementation(async (id, input) => draft(id, input));
});

async function open(months = [JAN]) {
  const { result } = renderHook(() => usePlanningConstruction(NAMES, () => {}));
  await act(() => result.current.preview(TARGET, months));
  const at = (key: string) => result.current.lines.find((l) => l.lineKey === key)!;
  const edit = (key: string, patch: Parameters<typeof editLine>[2]) => act(() => result.current.change([at(key)], (map, l) => editLine(map, l, patch)));
  const settled = () => waitFor(() => expect(result.current.isChecking).toBe(false));
  return { result, at, edit, settled };
}
const lastSaved = () => (api.updateDraft.mock.lastCall![1] as PlanningAdjustmentsInput).adjustments;

describe("saisie pendant une opération du serveur", () => {
  it("génération : une ligne modifiée et un ajout saisis pendant l'attente restent à enregistrer, puis le sont", async () => {
    const { result, at, edit, settled } = await open();
    edit(A, { instrumentistId: 10 });
    await settled();
    const release = hold(api.generatePlanningV2);
    let done!: Promise<unknown>;
    act(() => { done = result.current.generate(); });
    edit(B, { startTime: "09:00" });
    let key!: string;
    act(() => { key = result.current.add({ date: "2027-01-06", surgeonId: 2, siteId: 1, instrumentistId: null, startTime: "08:00", endTime: "12:00", missionType: "BLOCK" })!; });
    release();
    await act(async () => { await done; });
    await settled();
    expect(result.current.versionIds).toEqual([ids[JAN]]);
    expect(result.current.pendingCount).toBe(2);
    expect([at(A).instrumentistId, at(B).startTime, at(key).surgeonId]).toEqual([10, "09:00", 2]);

    await act(async () => { await result.current.save(); });
    expect(lastSaved().map((a) => a.lineKey)).toEqual([B, key]);
    expect(result.current.pendingCount).toBe(0);
    expect(at(B).startTime).toBe("09:00");
  });

  it("génération : une ligne corrigée une seconde fois pendant l'attente repart de la valeur enregistrée", async () => {
    const { result, at, edit, settled } = await open();
    edit(A, { instrumentistId: 10, startTime: "09:00" });
    await settled();
    const release = hold(api.generatePlanningV2);
    let done!: Promise<unknown>;
    act(() => { done = result.current.generate(); });
    edit(A, { instrumentistId: 11, startTime: "08:00" });
    release();
    await act(async () => { await done; });
    await settled();
    expect([at(A).instrumentistId, at(A).startTime]).toEqual([11, "08:00"]);
    await act(async () => { await result.current.save(); });
    expect(lastSaved()).toEqual([{ lineKey: A, action: "MODIFY", base: { instrumentistId: 10, startTime: "09:00" }, changes: { instrumentistId: 11, startTime: "08:00" } }]);
  });

  it.each(["enregistrement", "rechargement qui suit"])("%s : la saisie faite pendant l'attente reste", async (step) => {
    const { result, at, edit, settled } = await open();
    await act(async () => { await result.current.generate(); });
    edit(A, { instrumentistId: 10 });
    await settled();
    const release = hold(step === "enregistrement" ? api.updateDraft : api.reopenDraft);
    const reopened = api.reopenDraft.mock.calls.length;
    let done!: Promise<unknown>;
    act(() => { done = result.current.save(); });
    if (step !== "enregistrement") await waitFor(() => expect(api.reopenDraft.mock.calls.length).toBe(reopened + 1));
    edit(B, { instrumentistId: null });
    release();
    await act(async () => { await done; });
    await settled();
    expect(result.current.pendingCount).toBe(1);
    expect([at(A).instrumentistId, at(B).instrumentistId]).toEqual([10, null]);
  });

  it("enregistrement : retirer, remettre ou changer pendant l'attente s'applique à ce qui vient d'être enregistré", async () => {
    const { result, at, settled } = await open();
    let key!: string;
    act(() => { key = result.current.add({ date: "2027-01-06", surgeonId: 2, siteId: 1, instrumentistId: null, startTime: "08:00", endTime: "12:00", missionType: "BLOCK" })!; });
    act(() => result.current.change([at(A)], removeLine));
    await settled();
    const release = hold(api.generatePlanningV2);
    let done!: Promise<unknown>;
    act(() => { done = result.current.generate(); });
    act(() => result.current.change([at(A)], putBackLine));
    act(() => result.current.change([at(key)], removeLine));
    release();
    await act(async () => { await done; });
    await settled();
    await act(async () => { await result.current.save(); });
    expect(lastSaved()).toEqual(expect.arrayContaining([
      { lineKey: A, action: "INCLUDE", base: {}, changes: {} }, { lineKey: key, action: "REMOVE" },
    ]));
    expect(lastSaved()).toHaveLength(2);
  });

  it("recalcul : la saisie faite pendant l'attente reste et est revérifiée", async () => {
    const { result, at, edit, settled } = await open();
    const release = hold(api.previewPlanningV2);
    let done!: Promise<unknown>;
    act(() => { done = result.current.preview(TARGET, [JAN]); });
    edit(A, { instrumentistId: 10 });
    release();
    await act(async () => { await done; });
    await settled();
    expect(at(A).instrumentistId).toBe(10);
    expect(result.current.pendingCount).toBe(1);
    expect(api.previewPlanningV2.mock.lastCall![0].adjustments).toHaveLength(1);
  });

  it("autre périmètre : une saisie faite pendant le chargement n'est pas écrasée, le planning reste ouvert", async () => {
    const { result, at, edit } = await open();
    const release = hold(api.previewPlanningV2);
    let done!: Promise<unknown>;
    act(() => { done = result.current.preview(TARGET, [FEB]).catch((e: Error) => e.message); });
    edit(A, { instrumentistId: 10 });
    release();
    let message: unknown;
    await act(async () => { message = await done; });
    expect(message).toEqual(expect.stringContaining("modifications"));
    expect(result.current.monthIds).toEqual([JAN]);
    expect(at(A).instrumentistId).toBe(10);
  });

  it("plusieurs mois : ce qui est saisi sur le second pendant l'enregistrement du premier est enregistré aussi", async () => {
    const { result, at, edit, settled } = await open([JAN, FEB]);
    await act(async () => { await result.current.generate(); });
    edit(A, { instrumentistId: 10 });
    edit(C, { instrumentistId: 10 });
    await settled();
    const release = hold(api.updateDraft);
    let done!: Promise<unknown>;
    act(() => { done = result.current.save(); });
    edit(C, { instrumentistId: 11 });
    release();
    await act(async () => { await done; });
    await settled();
    expect(at(C).instrumentistId).toBe(11);
    expect(stored["2"][0].instrumentistId).toBe(11);
    expect(result.current.pendingCount).toBe(0);
  });

  it("enregistrement en échec : tout reste à enregistrer", async () => {
    const { result, at, edit, settled } = await open();
    await act(async () => { await result.current.generate(); });
    edit(A, { instrumentistId: 10 });
    await settled();
    api.updateDraft.mockRejectedValueOnce(new Error("réseau"));
    await act(async () => { await result.current.save().catch(() => {}); });
    edit(B, { instrumentistId: 10 });
    await settled();
    expect(result.current.pendingCount).toBe(2);
    expect([at(A).instrumentistId, at(B).instrumentistId]).toEqual([10, 10]);
  });
});

import * as React from "react";
import type { DraftReopenResponseV2, DraftUpdateResultV2, GeneratedPlanningV2, PlanningAdjustmentsInput, PreviewLineV2, PreviewResponseV2, UnresolvedAdjustment } from "./planningV2.types";
import { evaluateDraft, generatePlanningV2, previewPlanningV2, reopenDraft, updateDraft } from "./planningV2.api";
import { lineKeyV2, monthIdToYearMonth } from "./generatePreviewGrouping";
import { addLine, overlayPending, rebaseAdjustments, type AdditionValues, type AdjustmentMap, type LineNames } from "./constructionAdjustments";

const NO_ADJUSTMENTS: AdjustmentMap = new Map();
const NO_KEYS: ReadonlySet<string> = new Set();
const EVALUATION_DELAY_MS = 250;

/** What a planning under construction covers, as it was when previewed or reopened. */
export interface ConstructionScope {
  targetId: number;
  siteId: number | null;
  siteGroupId: number | null;
}

/** One month being built: before its first generation (`versionId` null), then its saved draft. */
interface MonthSlot {
  monthId: number;
  versionId: number | null;
  lines: PreviewLineV2[];
  previewVersion: string;
  unresolved: UnresolvedAdjustment[];
  /** What the manager changed and did not save yet. */
  adjustments: AdjustmentMap;
  confirmed: ReadonlySet<string>;
  /** What `lines` already takes into account. */
  evaluated: { adjustments: AdjustmentMap; confirmed: ReadonlySet<string> };
  /** The changes whose evaluation failed (network…): not retried on their own. */
  failed: AdjustmentMap | null;
}

const isStale = (s: MonthSlot) => s.adjustments !== s.evaluated.adjustments || s.confirmed !== s.evaluated.confirmed;

function inputOf(slot: Pick<MonthSlot, "adjustments" | "confirmed">): PlanningAdjustmentsInput {
  return { adjustments: [...slot.adjustments.values()], multiRoomConfirmedKeys: [...slot.confirmed] };
}

function evaluatedSlot(slot: MonthSlot, response: PreviewResponseV2 | DraftReopenResponseV2): MonthSlot {
  return {
    ...slot,
    lines: response.lines,
    previewVersion: response.previewVersion,
    unresolved: response.unresolvedAdjustments ?? [],
    evaluated: { adjustments: slot.adjustments, confirmed: slot.confirmed },
    failed: null,
  };
}

const NOTHING_EVALUATED = { adjustments: NO_ADJUSTMENTS, confirmed: NO_KEYS };

/** `sent` is now in the draft: only what the manager changed since is still to be saved. */
function pendingSince(slot: MonthSlot, sent: MonthSlot): Pick<MonthSlot, "adjustments" | "confirmed"> {
  const adjustments = rebaseAdjustments(slot.adjustments, sent.adjustments);
  const confirmed = [...slot.confirmed].filter((k) => !sent.confirmed.has(k));
  return { adjustments: adjustments.size ? adjustments : NO_ADJUSTMENTS, confirmed: confirmed.length ? new Set(confirmed) : NO_KEYS };
}

/**
 * D-198 — the planning being built, month by month. The manager's changes are kept here until
 * saved, sent to the server after each edit, and always replayed on fresh data: a recalculation
 * never loses one, and only the server says whether it is possible.
 */
export function usePlanningConstruction(names: LineNames, onEvaluationError: (err: unknown) => void) {
  const [scope, setScope] = React.useState<ConstructionScope | null>(null);
  const [slots, setSlotsState] = React.useState<MonthSlot[]>([]);
  // Latest state for the asynchronous steps below (generation, save): never a stale closure.
  const slotsRef = React.useRef<MonthSlot[]>([]);
  const setSlots = React.useCallback((update: (prev: MonthSlot[]) => MonthSlot[]) => {
    slotsRef.current = update(slotsRef.current);
    setSlotsState(slotsRef.current);
  }, []);
  // A new planning opened meanwhile: answers to the previous one are ignored.
  const session = React.useRef(0);
  const inFlight = React.useRef(new Map<number, MonthSlot>());
  const onErrorRef = React.useRef(onEvaluationError);
  React.useEffect(() => { onErrorRef.current = onEvaluationError; });

  const fetchSlot = React.useCallback((s: MonthSlot, target: ConstructionScope) => (
    s.versionId !== null
      ? evaluateDraft(s.versionId, inputOf(s))
      : previewPlanningV2({ siteId: target.siteId, siteGroupId: target.siteGroupId, ...monthIdToYearMonth(s.monthId), ...inputOf(s) })
  ), []);

  const replaceSlot = React.useCallback((monthId: number, update: (s: MonthSlot) => MonthSlot) => {
    setSlots((prev) => prev.map((s) => (s.monthId === monthId ? update(s) : s)));
  }, [setSlots]);

  /** Evaluates one month; the answer is dropped when its changes moved on meanwhile. */
  const evaluate = React.useCallback(async (slot: MonthSlot, target: ConstructionScope) => {
    const current = session.current;
    const same = (s: MonthSlot) => s.adjustments === slot.adjustments && s.confirmed === slot.confirmed && s.versionId === slot.versionId;
    const pending = inFlight.current.get(slot.monthId);
    if (pending && same(pending)) return;
    inFlight.current.set(slot.monthId, slot);
    try {
      const response = await fetchSlot(slot, target);
      if (session.current === current) replaceSlot(slot.monthId, (s) => (same(s) ? evaluatedSlot(s, response) : s));
    } catch (err) {
      if (session.current !== current) return;
      replaceSlot(slot.monthId, (s) => (same(s) ? { ...s, failed: s.adjustments } : s));
      onErrorRef.current(err);
    } finally {
      if (inFlight.current.get(slot.monthId) === slot) inFlight.current.delete(slot.monthId);
    }
  }, [fetchSlot, replaceSlot]);

  React.useEffect(() => {
    const stale = slots.filter((s) => isStale(s) && s.failed !== s.adjustments);
    if (scope === null || stale.length === 0) return;
    const timer = setTimeout(() => { for (const s of stale) void evaluate(s, scope); }, EVALUATION_DELAY_MS);
    return () => clearTimeout(timer);
  }, [slots, scope, evaluate]);

  // ── Opening ───────────────────────────────────────────────────────────────

  const clear = React.useCallback(() => {
    session.current++;
    setScope(null);
    setSlots(() => []);
  }, [setSlots]);

  /** Is this exactly the planning on screen? Then a new preview is a recalculation. */
  const covers = (targetId: number | null, monthIds: number[]) =>
    scope !== null && scope.targetId === targetId
    && slots.length === monthIds.length && slots.every((s) => monthIds.includes(s.monthId));

  /**
   * « Prévisualiser »: the same months keep their changes (and their draft), replayed on fresh
   * data. What is edited while the server answers is kept too, and evaluated right after.
   */
  async function preview(target: ConstructionScope, monthIds: number[]): Promise<void> {
    const current = ++session.current;
    const before = slotsRef.current;
    const kept = scope?.targetId === target.targetId ? before : [];
    const opened = await Promise.all([...monthIds].sort((a, b) => a - b).map(async (monthId) => {
      const slot: MonthSlot = kept.find((s) => s.monthId === monthId) ?? {
        monthId, versionId: null, lines: [], previewVersion: "", unresolved: [],
        adjustments: NO_ADJUSTMENTS, confirmed: NO_KEYS, evaluated: NOTHING_EVALUATED, failed: null,
      };
      return evaluatedSlot(slot, await fetchSlot(slot, target));
    }));
    if (session.current !== current) return;
    const reopened = new Set(opened.map((s) => s.monthId));
    const editedOutside = slotsRef.current.some((s) => {
      const start = before.find((b) => b.monthId === s.monthId);
      return !(kept.length > 0 && reopened.has(s.monthId)) && (s.adjustments !== start?.adjustments || s.confirmed !== start?.confirmed);
    });
    if (editedOutside) {
      throw new Error("Des modifications ont été saisies pendant le chargement : le planning en cours reste ouvert. Relancez la prévisualisation pour l'abandonner.");
    }
    setScope(target);
    setSlots((live) => opened.map((s) => {
      const now = kept.length > 0 ? live.find((l) => l.monthId === s.monthId) : undefined;
      return now ? { ...s, adjustments: now.adjustments, confirmed: now.confirmed } : s;
    }));
  }

  function openDraft(data: DraftReopenResponseV2, target: ConstructionScope, monthId: number) {
    session.current++;
    setScope(target);
    setSlots(() => [draftSlot(data, monthId)]);
  }

  // ── Generation and save ───────────────────────────────────────────────────

  /**
   * Shows the saved draft itself: what was sent is in it. What the manager edited since — during
   * the save or this very reload — stays pending.
   */
  async function reload(sent: MonthSlot, versionId: number): Promise<DraftReopenResponseV2 | null> {
    const { monthId } = sent;
    replaceSlot(monthId, (s) => ({ ...s, ...pendingSince(s, sent), versionId, evaluated: NOTHING_EVALUATED, unresolved: [], failed: null }));
    try {
      const data = await reopenDraft(versionId);
      replaceSlot(monthId, (s) => ({ ...draftSlot(data, monthId), adjustments: s.adjustments, confirmed: s.confirmed }));
      return data;
    } catch {
      return null;
    }
  }

  /** Recomputes the months (all, or only those not generated yet) with their changes kept. */
  async function refresh(onlyNotGenerated = false): Promise<void> {
    if (scope === null) return;
    await Promise.all(slotsRef.current.filter((s) => !onlyNotGenerated || s.versionId === null).map((s) => evaluate(s, scope)));
  }

  /**
   * First generation. A month already generated by an interrupted attempt is a draft by now: it is
   * not generated again.
   */
  async function generate(): Promise<{ versions: GeneratedPlanningV2[]; reloaded: boolean; drafts: DraftReopenResponseV2[] }> {
    const versions: GeneratedPlanningV2[] = [];
    const drafts: DraftReopenResponseV2[] = [];
    let reloaded = true;
    for (const { monthId } of slotsRef.current) {
      const slot = slotsRef.current.find((s) => s.monthId === monthId)!;
      if (slot.versionId !== null) {
        versions.push(unchangedVersion(slot.versionId));
        continue;
      }
      const result = await generatePlanningV2({
        siteId: scope!.siteId, siteGroupId: scope!.siteGroupId, ...monthIdToYearMonth(monthId),
        previewVersion: slot.previewVersion, ...inputOf(slot),
      });
      versions.push(result);
      const data = await reload(slot, result.versionId);
      if (data) drafts.push(data);
      else reloaded = false;
    }
    return { versions, reloaded, drafts };
  }

  /** Saves the pending changes of every month onto its draft (a single draft is always saved). */
  async function save(): Promise<{ versions: GeneratedPlanningV2[]; result: DraftUpdateResultV2; reloaded: boolean; drafts: DraftReopenResponseV2[] }> {
    const versions: GeneratedPlanningV2[] = [];
    const drafts: DraftReopenResponseV2[] = [];
    const total: DraftUpdateResultV2 = { created: 0, updated: 0, removed: 0, skipped: 0, rejectedAssignments: [] };
    let reloaded = true;
    const months = slotsRef.current.map((s) => s.monthId);
    for (const monthId of months) {
      const slot = slotsRef.current.find((s) => s.monthId === monthId);
      if (!slot || slot.versionId === null) continue;
      if (months.length > 1 && slot.adjustments.size === 0 && slot.confirmed.size === 0) {
        versions.push(unchangedVersion(slot.versionId));
        continue;
      }
      const result = await updateDraft(slot.versionId, inputOf(slot));
      versions.push({ versionId: slot.versionId, created: result.created, updated: result.updated, skipped: result.skipped, rejectedAssignments: result.rejectedAssignments ?? [] });
      total.created += result.created;
      total.updated += result.updated;
      total.removed += result.removed;
      total.skipped += result.skipped;
      total.rejectedAssignments.push(...(result.rejectedAssignments ?? []));
      const data = await reload(slot, slot.versionId);
      if (data) drafts.push(data);
      else reloaded = false;
    }
    return { versions, result: total, reloaded, drafts };
  }

  // ── Changes ───────────────────────────────────────────────────────────────

  const lines = React.useMemo<PreviewLineV2[]>(
    () => slots
      .flatMap((s) => (s.adjustments === s.evaluated.adjustments ? s.lines : overlayPending(s.lines, s.adjustments, s.evaluated.adjustments, names)))
      .sort((a, b) => a.date.localeCompare(b.date)),
    [slots, names],
  );

  /** Applies `change` once per line, to the month the line belongs to. */
  function change(targets: PreviewLineV2[], update: (map: AdjustmentMap, line: PreviewLineV2) => AdjustmentMap) {
    setSlots((prev) => prev.map((slot) => {
      const own = new Set([...slot.lines.map(lineKeyV2), ...slot.adjustments.keys()]);
      const adjustments = targets.filter((l) => own.has(lineKeyV2(l))).reduce(update, slot.adjustments);
      return adjustments === slot.adjustments ? slot : { ...slot, adjustments };
    }));
  }

  /** Same, for an adjustment whose line is gone (unresolved) or by key only. */
  function changeByKey(key: string, update: (map: AdjustmentMap) => AdjustmentMap) {
    setSlots((prev) => prev.map((slot) => (slot.adjustments.has(key) ? { ...slot, adjustments: update(slot.adjustments) } : slot)));
  }

  function add(values: AdditionValues): string | null {
    const target = slotsRef.current.find((s) => monthPrefix(s.monthId) === values.date.slice(0, 7)) ?? slotsRef.current[0];
    if (!target) return null;
    const added = addLine(target.adjustments, values);
    replaceSlot(target.monthId, (s) => ({ ...s, adjustments: added.map }));
    return added.key;
  }

  function confirmMultiRoom(groupKeys: string[]) {
    setSlots((prev) => prev.map((slot) => {
      const own = groupKeys.filter((k) => slot.lines.some((l) => l.multiRoomGroupKey === k) && !slot.confirmed.has(k));
      return own.length === 0 ? slot : { ...slot, confirmed: new Set([...slot.confirmed, ...own]) };
    }));
  }

  function discardAll() {
    setSlots((prev) => prev.map((s) => ({ ...s, adjustments: s.adjustments.size ? NO_ADJUSTMENTS : s.adjustments, confirmed: s.confirmed.size ? NO_KEYS : s.confirmed })));
  }

  const isAdjusted = (key: string) => slots.some((s) => s.adjustments.has(key));

  return {
    scope, lines,
    isOpen: slots.length > 0,
    monthIds: slots.map((s) => s.monthId),
    /** Drafts behind the months on screen; null while one of them is not generated yet. */
    versionIds: slots.length > 0 && slots.every((s) => s.versionId !== null) ? slots.map((s) => s.versionId!) : null,
    unresolved: slots.flatMap((s) => s.unresolved.filter((u) => s.adjustments.has(u.lineKey))),
    pendingCount: slots.reduce((n, s) => n + s.adjustments.size + s.confirmed.size, 0),
    /** Changes that a preview of other months or of another site would lose. */
    pendingOutside: (targetId: number | null, monthIds: number[]) =>
      slots.filter((s) => scope?.targetId !== targetId || !monthIds.includes(s.monthId)).reduce((n, s) => n + s.adjustments.size + s.confirmed.size, 0),
    isChecking: slots.some((s) => isStale(s) && s.failed !== s.adjustments),
    evaluationFailed: slots.some((s) => isStale(s) && s.failed === s.adjustments),
    isAdjusted, isConfirmed: (groupKey: string) => slots.some((s) => s.confirmed.has(groupKey)),
    adjustedKeys: React.useMemo(() => new Set(slots.flatMap((s) => [...s.adjustments.keys()])), [slots]),
    covers, preview, openDraft, refresh, generate, save, clear, change, changeByKey, add, confirmMultiRoom, discardAll,
  };
}

function draftSlot(data: DraftReopenResponseV2, monthId: number): MonthSlot {
  return {
    monthId, versionId: data.version.id, lines: data.lines, previewVersion: data.previewVersion, unresolved: data.unresolvedAdjustments ?? [],
    adjustments: NO_ADJUSTMENTS, confirmed: NO_KEYS, evaluated: NOTHING_EVALUATED, failed: null,
  };
}

function unchangedVersion(versionId: number): GeneratedPlanningV2 {
  return { versionId, created: 0, updated: 0, skipped: 0, rejectedAssignments: [] };
}

function monthPrefix(monthId: number): string {
  const { year, month } = monthIdToYearMonth(monthId);
  return `${year}-${String(month).padStart(2, "0")}`;
}

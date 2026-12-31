import type { MissionType, PlanningAdjustment, PlanningLineValues, PreviewLineV2 } from "./planningV2.types";
import { lineKeyV2 } from "./generatePreviewGrouping";

/**
 * D-198 — what the manager changed while building a planning, one entry per line key. Pure
 * bookkeeping: these are sent to the server, which replays them on the current data and says what
 * is impossible — nothing is validated here.
 */
export type AdjustmentMap = ReadonlyMap<string, PlanningAdjustment>;

export type AdditionValues = PlanningLineValues & { date: string; missionType: MissionType };

export const ADDITION_PREFIX = "add:";

const FIELDS = ["surgeonId", "siteId", "instrumentistId", "startTime", "endTime"] as const;

function withEntry(map: AdjustmentMap, key: string, entry: PlanningAdjustment | null): AdjustmentMap {
  const next = new Map(map);
  if (entry === null) next.delete(key);
  else next.set(key, entry);
  return next;
}

/** The line's values without its unsaved adjustment. */
function baseValues(line: PreviewLineV2, entry: PlanningAdjustment | undefined): Partial<PlanningLineValues> {
  const base = entry && "base" in entry ? entry.base : {};
  const values: Partial<PlanningLineValues> = {};
  for (const field of FIELDS) {
    const value = field in base ? base[field] : line[field];
    if (value !== null || field === "instrumentistId") Object.assign(values, { [field]: value });
  }
  return values;
}

function setChanges(map: AdjustmentMap, line: PreviewLineV2, wanted: Partial<PlanningLineValues>): AdjustmentMap {
  const key = lineKeyV2(line);
  const entry = map.get(key);
  const known = baseValues(line, entry);
  const base: Partial<PlanningLineValues> = {};
  const changes: Partial<PlanningLineValues> = {};
  for (const field of FIELDS) {
    if (!(field in wanted) || wanted[field] === known[field]) continue;
    Object.assign(changes, { [field]: wanted[field] });
    if (field in known) Object.assign(base, { [field]: known[field] });
  }
  const action = entry?.action === "INCLUDE" ? "INCLUDE" : "MODIFY";
  return withEntry(map, key, action === "MODIFY" && Object.keys(changes).length === 0 ? null : { lineKey: key, action, base, changes });
}

export function editLine(map: AdjustmentMap, line: PreviewLineV2, patch: Partial<AdditionValues>): AdjustmentMap {
  const key = lineKeyV2(line);
  const entry = map.get(key);
  if (entry?.action === "ADD") {
    return withEntry(map, key, { ...entry, values: { ...entry.values, ...patch } });
  }
  return setChanges(map, line, { ...(entry && "changes" in entry ? entry.changes : {}), ...patch });
}

/** Back to what the recurring post proposed, even when the change is already saved in the draft. */
export function restoreLine(map: AdjustmentMap, line: PreviewLineV2): AdjustmentMap {
  return line.initial ? setChanges(map, line, line.initial) : discardAdjustment(map, lineKeyV2(line));
}

/** Forgets what is not saved yet on this line. */
export function discardAdjustment(map: AdjustmentMap, key: string): AdjustmentMap {
  return map.has(key) ? withEntry(map, key, null) : map;
}

export function removeLine(map: AdjustmentMap, line: PreviewLineV2): AdjustmentMap {
  const key = lineKeyV2(line);
  // Never saved: nothing to remove on the server. An occurrence put back and removed again: same.
  const entry = map.get(key);
  if (entry?.action === "ADD" || entry?.action === "INCLUDE") return withEntry(map, key, null);
  return withEntry(map, key, { lineKey: key, action: "REMOVE" });
}

export function putBackLine(map: AdjustmentMap, line: PreviewLineV2): AdjustmentMap {
  const key = lineKeyV2(line);
  return withEntry(map, key, map.get(key)?.action === "REMOVE" ? null : { lineKey: key, action: "INCLUDE", base: {}, changes: {} });
}

/** BASE_CHANGED — keeps the manager's value, now knowing the current one. */
export function confirmChange(map: AdjustmentMap, key: string, field: keyof PlanningLineValues, current: unknown): AdjustmentMap {
  const entry = map.get(key);
  if (!entry || !("base" in entry)) return map;
  return withEntry(map, key, { ...entry, base: { ...entry.base, [field]: current } });
}

/** BASE_CHANGED — gives up the manager's value for this field. */
export function dropChange(map: AdjustmentMap, key: string, field: keyof PlanningLineValues): AdjustmentMap {
  const entry = map.get(key);
  if (!entry || !("base" in entry)) return map;
  const { [field]: _base, ...base } = entry.base;
  const { [field]: _change, ...changes } = entry.changes;
  const empty = entry.action === "MODIFY" && Object.keys(changes).length === 0;
  return withEntry(map, key, empty ? null : { ...entry, base, changes });
}

export function addLine(map: AdjustmentMap, values: AdditionValues): { map: AdjustmentMap; key: string } {
  const id = `${Date.now().toString(36)}${Math.random().toString(36).slice(2, 10)}`;
  const key = `${ADDITION_PREFIX}${id}`;
  return { map: withEntry(map, key, { lineKey: key, action: "ADD", values }), key };
}

/**
 * `sent` has just been saved while the manager kept editing: what is left to save, expressed
 * against the values now in the draft. What did not move since is saved, hence dropped.
 */
export function rebaseAdjustments(current: AdjustmentMap, sent: AdjustmentMap): AdjustmentMap {
  let next: AdjustmentMap = new Map();
  for (const key of new Set([...sent.keys(), ...current.keys()])) {
    const now = current.get(key);
    const saved = sent.get(key);
    if (now === saved) continue;
    if (!saved) next = withEntry(next, key, now!);
    else if (now?.action === "ADD" && saved.action === "ADD" && (now.values.date !== saved.values.date || now.values.missionType !== saved.values.missionType)) {
      // The date and the type of a saved mission do not change: another one takes its place.
      next = addLine(withEntry(next, key, { lineKey: key, action: "REMOVE" }), now.values).map;
    } else next = withEntry(next, key, rebaseEntry(key, now, saved));
  }
  return next;
}

function rebaseEntry(key: string, now: PlanningAdjustment | undefined, saved: PlanningAdjustment): PlanningAdjustment | null {
  if (now?.action === "REMOVE") return saved.action === "REMOVE" ? null : now;
  if (saved.action === "REMOVE") {
    return { lineKey: key, action: "INCLUDE", base: now && "base" in now ? now.base : {}, changes: now && "changes" in now ? now.changes : {} };
  }
  // An addition, or an occurrence put back, given up meanwhile.
  if (!now && saved.action !== "MODIFY") return { lineKey: key, action: "REMOVE" };

  const written: Partial<PlanningLineValues> = saved.action === "ADD" ? saved.values : saved.changes;
  const before: Partial<PlanningLineValues> = saved.action === "ADD" ? {} : saved.base;
  const wanted: Partial<PlanningLineValues> = !now ? {} : now.action === "ADD" ? now.values : now.changes;
  const seen: Partial<PlanningLineValues> = now && "base" in now ? now.base : {};
  const base: Partial<PlanningLineValues> = {};
  const changes: Partial<PlanningLineValues> = {};
  for (const field of FIELDS) {
    // Changed again since; or, no longer changed, back to what it was before the save.
    const target = field in wanted ? wanted : field in written && field in before ? before : null;
    if (!target) continue;
    const reference = field in written ? written : seen;
    if (field in reference && reference[field] === target[field]) continue;
    Object.assign(changes, { [field]: target[field] });
    if (field in reference) Object.assign(base, { [field]: reference[field] });
  }
  return Object.keys(changes).length === 0 ? null : { lineKey: key, action: "MODIFY", base, changes };
}

export interface LineNames {
  surgeon: (id: number) => string | undefined;
  site: (id: number) => string | undefined;
  instrumentist: (id: number) => string | undefined;
}

/**
 * Echo of what was just entered, until the server's answer replaces it. No status is guessed:
 * these lines are marked `checking`. `evaluated` = the adjustments the lines already include.
 */
export function overlayPending(lines: PreviewLineV2[], adjustments: AdjustmentMap, evaluated: AdjustmentMap, names: LineNames): PreviewLineV2[] {
  const pending = (key: string) => adjustments.get(key) !== evaluated.get(key);
  const seen = new Set<string>();
  const out: PreviewLineV2[] = [];

  for (const line of lines) {
    const key = lineKeyV2(line);
    seen.add(key);
    if (!pending(key)) {
      out.push(line);
      continue;
    }
    const entry = adjustments.get(key);
    // An addition given up before ever being saved.
    if (!entry && key.startsWith(ADDITION_PREFIX) && line.existingMissionId === null) continue;
    const before = evaluated.get(key);
    const restored = before && "base" in before ? before.base : {};
    const values = entry?.action === "ADD" ? entry.values : { ...restored, ...(entry && "changes" in entry ? entry.changes : {}) };
    out.push({ ...line, ...named(values, names), checking: true });
  }
  for (const [key, entry] of adjustments) {
    if (entry.action !== "ADD" || seen.has(key)) continue;
    const { values } = entry;
    out.push({
      ...values, lineKey: key, postId: 0, surgeonName: "", siteName: null, instrumentistName: null,
      status: values.instrumentistId === null ? "UNCOVERED" : "COVERED",
      existingMissionId: null, existingInstrumentistId: null, existingInstrumentistName: null, freedFrom: false,
      manual: true, ...named(values, names), checking: true,
    });
  }
  return out;
}

function named(values: Partial<PlanningLineValues>, names: LineNames): Partial<PreviewLineV2> {
  return {
    ...values,
    ...(values.surgeonId !== undefined ? { surgeonName: names.surgeon(values.surgeonId) ?? "—", surgeonPhotoPath: null } : {}),
    ...(values.siteId !== undefined ? { siteName: names.site(values.siteId) ?? null } : {}),
    ...(values.instrumentistId !== undefined
      ? { instrumentistName: values.instrumentistId === null ? null : names.instrumentist(values.instrumentistId) ?? "—", instrumentistPhotoPath: null }
      : {}),
  };
}

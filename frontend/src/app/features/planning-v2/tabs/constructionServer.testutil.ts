import type { PlanningAdjustment, PlanningAdjustmentsInput, PlanningLineIssue, PlanningLineValues, PreviewLineV2 } from "../api/planningV2.types";
import { lineKeyV2 } from "../api/generatePreviewGrouping";

const NAMES: Record<string, Record<number, string>> = {
  surgeonId: { 1: "Dr Martin", 2: "Dr Dupont" },
  siteId: { 1: "Delta", 2: "Oméga" },
  instrumentistId: { 9: "Diane Lefebvre", 10: "Marc Petit" },
};

/**
 * D-198 — stand-in for the server's composition of a planning (PlanningConstructionService):
 * replays the adjustments on `lines` and lets a test decide the issues of a line.
 */
export function composeLines(
  lines: PreviewLineV2[],
  { adjustments }: Partial<PlanningAdjustmentsInput>,
  issuesOf: (line: PreviewLineV2) => PlanningLineIssue[] = () => [],
): PreviewLineV2[] {
  const byKey = new Map<string, PlanningAdjustment>((adjustments ?? []).map((a) => [a.lineKey, a]));
  const composed = lines.map((l): PreviewLineV2 => {
    const a = byKey.get(lineKeyV2(l));
    if (!a) return l;
    if (a.action === "REMOVE") return { ...l, removed: true, status: "SKIPPED" };
    if (a.action === "ADD") return l;
    const initial = l.initial ?? pick(l);
    const next = named({ ...l, ...a.changes, removed: false, blockedReason: null });
    const modified = !l.manual && JSON.stringify(pick(next)) !== JSON.stringify(pick({ ...l, ...initial }));
    return { ...next, initial: l.manual ? null : initial, modified, status: next.instrumentistId === null ? "UNCOVERED" : "COVERED" };
  });
  for (const a of byKey.values()) {
    if (a.action !== "ADD") continue;
    composed.push(named({
      ...a.values, lineKey: a.lineKey, postId: 0, manual: true, surgeonName: "", siteName: null, instrumentistName: null,
      status: a.values.instrumentistId === null ? "UNCOVERED" : "COVERED",
      existingMissionId: null, existingInstrumentistId: null, existingInstrumentistName: null, freedFrom: false,
    }));
  }
  return composed.map((l) => {
    const issues = issuesOf(l);
    return { ...l, issues, status: issues.some((i) => i.severity === "BLOCKING") ? "CONFLICT" : l.status };
  });
}

function pick(l: PreviewLineV2): PlanningLineValues {
  return { surgeonId: l.surgeonId, siteId: l.siteId!, instrumentistId: l.instrumentistId, startTime: l.startTime, endTime: l.endTime };
}

function named(l: PreviewLineV2): PreviewLineV2 {
  return {
    ...l,
    surgeonName: NAMES.surgeonId[l.surgeonId] ?? l.surgeonName,
    siteName: l.siteId === null ? null : NAMES.siteId[l.siteId] ?? l.siteName,
    instrumentistName: l.instrumentistId === null ? null : NAMES.instrumentistId[l.instrumentistId] ?? l.instrumentistName,
  };
}

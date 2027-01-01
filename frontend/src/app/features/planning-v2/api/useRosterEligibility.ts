import * as React from "react";
import { useQueries, useQuery } from "@tanstack/react-query";
import { fetchRosterEligibility, type RosterProposal } from "./planningV2.api";
import type { CandidateEligibility, CandidatePickerGroup, EligibilityEnforcementPolicy } from "./planningV2.types";

export interface RosterSlot {
  siteId: number | null;
  date: string;
  startTime: string;
  endTime: string;
  excludeMissionId?: number | null;
  /** D-152 — the line's surgeon: his incompatible instrumentists come back flagged. */
  surgeonId?: number | null;
  /** D-156 — the line's mission type: a simultaneous BLOC room of the same surgeon is one prestation. */
  missionType?: string | null;
  /** D-165 — the editor's other unsaved lines that day (see buildRosterProposals). */
  proposals?: RosterProposal[];
}

function slotKey(slot: RosterSlot): string {
  const proposals = (slot.proposals ?? [])
    .map((p) => `${p.missionId ?? "new"}:${p.instrumentistId ?? "-"}:${p.startTime}-${p.endTime}:${p.surgeonId ?? "-"}:${p.siteId ?? "-"}:${p.missionType ?? "-"}:${p.cancelled ? "x" : ""}`)
    .join(",");
  return `${slot.siteId ?? "null"}|${slot.date}|${slot.startTime}|${slot.endTime}|${slot.excludeMissionId ?? "null"}|${slot.surgeonId ?? "null"}|${slot.missionType ?? "null"}|${proposals}`;
}

function isCompleteSlot(slot: RosterSlot): boolean {
  // while hours are being typed they can be reversed for a moment: the server would answer 400
  return slot.date !== "" && slot.startTime !== "" && slot.endTime !== "" && slot.startTime < slot.endTime;
}

/**
 * D-102 — eligibility-aware roster for a single mission-editor slot (Preview Editor's
 * single-line picker, create-mission draft). Backend (`evaluateRoster()`) stays the sole
 * source of truth for ABSENT/SCHEDULE_CONFLICT/INACTIVE/NO_SITE_MEMBERSHIP — never
 * recomputed client-side.
 */
export function useRosterEligibility(slot: RosterSlot | null, policy: EligibilityEnforcementPolicy) {
  return useQuery({
    queryKey: ["planning-v2", "roster-eligibility", slot ? slotKey(slot) : null, policy],
    queryFn: () => fetchRosterEligibility({ ...slot!, policy }),
    enabled: slot !== null && isCompleteSlot(slot),
    staleTime: 30_000,
  });
}

/**
 * D-102 — bulk-assign context: several lines, potentially different site/date/time each.
 * A candidate is offered only when selectable across every distinct slot in the selection
 * (conservative — never lets a manager bulk-assign someone unavailable for at least one of
 * the targeted missions without seeing that explicitly).
 */
export function useMergedRosterEligibility(slots: RosterSlot[], policy: EligibilityEnforcementPolicy) {
  const uniqueSlots = React.useMemo(() => {
    const seen = new Map<string, RosterSlot>();
    for (const s of slots) {
      if (isCompleteSlot(s)) seen.set(slotKey(s), s);
    }
    return [...seen.values()];
  }, [slots]);

  const results = useQueries({
    queries: uniqueSlots.map((slot) => ({
      queryKey: ["planning-v2", "roster-eligibility", slotKey(slot), policy],
      queryFn: () => fetchRosterEligibility({ ...slot, policy }),
      staleTime: 30_000,
    })),
  });

  const isLoading = uniqueSlots.length > 0 && results.some((r) => r.isLoading);

  const candidates = React.useMemo<CandidateEligibility[]>(() => {
    if (uniqueSlots.length === 0) return [];
    const byId = new Map<number, CandidateEligibility>();
    for (const r of results) {
      if (!r.data) continue;
      for (const c of r.data.candidates) {
        const existing = byId.get(c.id);
        if (!existing) {
          byId.set(c.id, c);
        } else {
          byId.set(c.id, {
            ...existing,
            selectable: existing.selectable && c.selectable,
            eligible: existing.eligible && c.eligible,
            reasons: Array.from(new Set([...existing.reasons, ...c.reasons])),
            // D-196 — the most restrictive of the server's groups across the selected slots.
            affiliated: existing.affiliated === false || c.affiliated === false ? false : (existing.affiliated ?? c.affiliated),
            pickerGroup: mergePickerGroup(existing.pickerGroup, c.pickerGroup),
          });
        }
      }
    }
    return [...byId.values()];
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [results, uniqueSlots.length]);

  return { candidates, isLoading };
}

const PICKER_GROUP_RANK: Record<CandidatePickerGroup, number> = { AVAILABLE: 0, AFFILIATED_UNAVAILABLE: 1, NOT_AFFILIATED: 2 };

function mergePickerGroup(a: CandidatePickerGroup, b: CandidatePickerGroup): CandidatePickerGroup {
  return PICKER_GROUP_RANK[a] >= PICKER_GROUP_RANK[b] ? a : b;
}

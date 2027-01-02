import type { RoomOperationalState } from "../../room-takeover/roomTakeover.types";
// Planning V2 — types frozen per docs/planning-v2-architecture-freeze.md §B.
// Parallel to V1's planning.api.ts types — V1 is untouched, these are net-new.

export type MissionType = "BLOCK" | "CONSULTATION";
export type ShiftPeriod = "MATIN" | "APRES_MIDI" | "JOURNEE";
export type RecurrenceFrequency = "WEEKLY" | "MONTHLY";
export type OccurrenceExceptionType = "CANCELLED" | "MOVED" | "TIME_OVERRIDE" | "INSTRUMENTIST_OVERRIDE";
export type PlanningAlertType =
  | "SURGEON_ABSENCE"
  | "INSTRUMENTIST_ABSENCE"
  | "SURGEON_CONFLICT"
  | "INSTRUMENTIST_CONFLICT"
  | "REASSIGNMENT_REQUIRED"
  | "OCCURRENCE_CANCELLED"
  | "INSTRUMENTIST_INACTIVE"
  // D-152 — a future mission still affected to an instrumentist incompatible with its surgeon.
  | "SURGEON_INCOMPATIBILITY"
  // D-196 — a future mission of an instrumentist whose affiliation to its site was removed.
  | "SITE_AFFILIATION_REMOVED"
  // BL-138 — a future mission (reserved room included) of a surgeon whose affiliation to its site was removed.
  | "SURGEON_UNAFFILIATED";
export type PlanningAlertStatus = "OPEN" | "ACKNOWLEDGED" | "RESOLVED" | "IGNORED";
export type PreviewLineStatus = "SKIPPED" | "UNCOVERED" | "COVERED" | "MODIFIED" | "CONFLICT";
export type MissionStatus =
  | "DRAFT" | "OPEN" | "DECLARED" | "ASSIGNED" | "REJECTED"
  | "SUBMITTED" | "VALIDATED" | "CLOSED" | "IN_PROGRESS" | "CANCELLED";

export interface UserRefV2 {
  id: number;
  email: string;
  name?: string;
}

export interface SiteRefV2 {
  id: number;
  name: string;
}

// ── Recurrence ───────────────────────────────────────────────────────────────

/**
 * Which weeks a WEEKLY rule is active in: every week, or a continuous alternation from a
 * reference date (D-197). ISO_EVEN / ISO_ODD only appear on legacy rows stored by D-195: the
 * server applies them as the alternation of effectiveAnchorDate and refuses to write them.
 * Decided by the backend (never inferred from the anchor on the client).
 */
export type RecurrenceWeekPattern = "EVERY_WEEK" | "ISO_EVEN" | "ISO_ODD" | "ALTERNATING";

export interface RecurrenceRuleV2 {
  frequency: RecurrenceFrequency;
  interval: number;
  weekdays: number[]; // ISO 1=Monday..7=Sunday — required for both WEEKLY and MONTHLY
  anchorDate: string; // YYYY-MM-DD
  monthWeeks: number[]; // MONTHLY only: occurrence numbers in the month (1-5), empty for WEEKLY
  /** D-195 — stored pattern; null = rule created before D-195 and not classified yet. */
  weekPattern?: RecurrenceWeekPattern | null;
  /** D-195 — behaviour actually applied by the engine (null for MONTHLY; never ISO since D-197). */
  effectiveWeekPattern?: RecurrenceWeekPattern | null;
  /** D-197 — reference date / interval the engine actually applies (legacy ISO row: the historical preset's). */
  effectiveAnchorDate?: string;
  effectiveInterval?: number;
  /**
   * D-197 — reference date of the rotation as the manager reads it (a day of the post, same
   * phase as the technical anchor, which the server keeps on save). null if not an alternation.
   */
  referenceDate?: string | null;
}

/** D-197 — POST /api/planning/surgeon-posts/recurrence-preview (computed by the server engine). */
export interface RecurrencePreviewV2 {
  occurrences: Array<{ date: string; exception: "CANCELLED" | "MOVED" | null; movedTo: string | null }>;
  referenceDate: string | null;
  /** Existing post only: true when the reference date given changes the rotation's phase. */
  phaseChanged: boolean | null;
}

export interface RecurrencePreviewInput {
  recurrence: SurgeonPostInput["recurrence"];
  startDate: string;
  endDate?: string | null;
  postId?: number;
}

const WEEKDAY_FULL_LABELS = ["", "lundi", "mardi", "mercredi", "jeudi", "vendredi", "samedi", "dimanche"];
const WEEKDAY_PLURAL_LABELS = ["", "lundis", "mardis", "mercredis", "jeudis", "vendredis", "samedis", "dimanches"];
const WEEKDAY_NTH_PLURAL_LABELS: Record<number, string> = { 1: "1ers", 2: "2es", 3: "3es", 4: "4es", 5: "5es" };

/** Joins items the French way: "a", "a et b", "a, b et c". */
function joinFr(items: string[]): string {
  if (items.length <= 1) return items[0] ?? "";
  return `${items.slice(0, -1).join(", ")} et ${items[items.length - 1]}`;
}

/**
 * Short human summary, e.g. "Vendredi — Une semaine sur deux", "Lundi et jeudi — Toutes les
 * semaines" or "Tous les 2es et 3es jeudis du mois". D-197: never an ISO week parity, never the
 * technical anchor (the next occurrence is shown next to it, computed by the server).
 * MONTHLY's weekday/occurrence are both explicit on the rule itself (weekdays + monthWeeks) —
 * no longer derived from the post's startDate (see PlanningGeneratorServiceV2::isOccurrenceActive).
 */
export function summarizeRecurrence(rule: RecurrenceRuleV2): string {
  const days = capitalize(joinFr([...rule.weekdays].sort((a, b) => a - b).map((d) => WEEKDAY_FULL_LABELS[d]).filter(Boolean)));
  if (rule.frequency === "MONTHLY") {
    if (rule.weekdays.length > 0 && rule.monthWeeks.length > 0) {
      const weeksLabel = joinFr(
        [...rule.monthWeeks].sort((a, b) => a - b).map((w) => WEEKDAY_NTH_PLURAL_LABELS[w] ?? `${w}es`)
      );
      const daysLabel = joinFr(
        [...rule.weekdays].sort((a, b) => a - b).map((d) => WEEKDAY_PLURAL_LABELS[d]).filter(Boolean)
      );
      return `Tous les ${weeksLabel} ${daysLabel} du mois`;
    }
    return rule.interval === 1 ? "Tous les mois" : `Tous les ${rule.interval} mois`;
  }
  const cadence = weeklyCadence(rule);
  return days ? `${days} — ${cadence}` : cadence;
}

function capitalize(text: string): string {
  return text ? text.charAt(0).toUpperCase() + text.slice(1) : text;
}

/** D-195 / D-197 — wording of a WEEKLY rule; an unclassified every-other-week rule is flagged. */
function weeklyCadence(rule: RecurrenceRuleV2): string {
  switch (rule.weekPattern) {
    case "ISO_EVEN":
    case "ISO_ODD":
    case "ALTERNATING":
      return everyNWeeks(rule.effectiveInterval ?? rule.interval);
    case "EVERY_WEEK":
      return "Toutes les semaines";
    default:
      return rule.interval === 1 ? "Toutes les semaines" : `${everyNWeeks(rule.interval)} (à confirmer)`;
  }
}

function everyNWeeks(interval: number): string {
  return interval === 2 ? "Une semaine sur deux" : `Une semaine sur ${interval}`;
}

const LONG_DATE = new Intl.DateTimeFormat("fr-BE", { day: "numeric", month: "long", year: "numeric", timeZone: "UTC" });
const LONG_DATE_WITH_DAY = new Intl.DateTimeFormat("fr-BE", { weekday: "long", day: "numeric", month: "long", year: "numeric", timeZone: "UTC" });

function utcDate(iso: string): Date {
  return new Date(Date.UTC(+iso.slice(0, 4), +iso.slice(5, 7) - 1, +iso.slice(8, 10)));
}

/** "15 janvier 2027" — a calendar date (YYYY-MM-DD) as written to the manager. */
export function formatLongDate(iso: string): string {
  return LONG_DATE.format(utcDate(iso));
}

/** "Vendredi 15 janvier 2027". */
export function formatLongDateWithDay(iso: string): string {
  return capitalize(LONG_DATE_WITH_DAY.format(utcDate(iso)));
}

// ── Surgeon posts ────────────────────────────────────────────────────────────

export interface SurgeonSchedulePostV2 {
  id: number;
  surgeon: UserRefV2;
  site: SiteRefV2;
  type: MissionType;
  period: ShiftPeriod;
  instrumentist: UserRefV2 | null;
  /** D-152 — the default instrumentist has since become incompatible with the surgeon: correct the post. */
  instrumentistBlocked?: boolean;
  startDate: string;
  endDate: string | null;
  active: boolean;
  /** D-197 — next occurrence from today, computed by the server (null: none left in the validity). */
  nextOccurrence?: string | null;
  recurrence: RecurrenceRuleV2;
}

export interface SurgeonPostInput {
  surgeonId: number;
  siteId: number;
  type: MissionType;
  period: ShiftPeriod;
  instrumentistId?: number | null;
  startDate: string;
  endDate?: string | null;
  recurrence: {
    frequency: RecurrenceFrequency;
    interval: number;
    weekdays?: number[];
    anchorDate: string;
    monthWeeks?: number[];
    /** D-195 — explicit for WEEKLY presets; null lets the server read an unclassified legacy rule. */
    weekPattern?: RecurrenceWeekPattern | null;
  };
}

// ── Occurrence exceptions ────────────────────────────────────────────────────

export interface PlanningOccurrenceExceptionV2 {
  id: number;
  postId: number;
  occurrenceDate: string;
  type: OccurrenceExceptionType;
  overrideDate: string | null;
  overrideInstrumentist: UserRefV2 | null;
  overrideStartTime: string | null;
  overrideEndTime: string | null;
  createdAt: string;
}

export interface ExceptionInput {
  type: OccurrenceExceptionType;
  occurrenceDate: string;
  overrideDate?: string | null;
  overrideInstrumentistId?: number | null;
  overrideStartTime?: string | null;
  overrideEndTime?: string | null;
}

// ── Shift periods ────────────────────────────────────────────────────────────

export interface ShiftPeriodConfigV2 {
  id: number;
  site: SiteRefV2;
  period: ShiftPeriod;
  startTime: string;
  endTime: string;
  active: boolean;
}

// ── Communication des absences chirurgiens (Lot A/B, D-114) ─────────────────

export interface AbsenceCommunicationSiteSettingV2 {
  site: SiteRefV2;
  notifyColleaguesEnabled: boolean;
  /** D-194 (lot 05) — announce the new free posts of this site to its surgeons. */
  announceFreePosts: boolean;
  /** Lot B */
  notifyBlockManagementEnabled: boolean;
  /**
   * Revue post-déploiement (D-114) — lecture seule ici, sourcée depuis la fiche
   * établissement (`Hospital`). Se modifie via `PATCH /api/sites/{id}`
   * (voir `updateHospitalBlockManagementContact` dans `sites.api.ts`), jamais depuis cet
   * endpoint.
   */
  blockManagementContactEmail: string | null;
  blockManagementContactCc: string[];
  blockManagementDelayDays: number | null;
}

export interface AbsenceCommunicationSiteSettingUpdateV2 {
  notifyColleaguesEnabled?: boolean;
  announceFreePosts?: boolean;
  notifyBlockManagementEnabled?: boolean;
  blockManagementDelayDays?: number | null;
}

// ── Communication des absences chirurgiens — Lot C (D-114) : rattrapage ──────

export type BackfillRoomReleaseStatus = "WILL_SEND" | "NO_NEW_OCCURRENCE" | "NO_RECIPIENT" | "NO_FUTURE_BLOCK" | "DISABLED" | "RETIRED";
export type BackfillBlockManagementStatus = "WILL_SEND_NOW" | "WILL_SCHEDULE" | "ALREADY_PROCESSED" | "DISABLED" | "MISSING_CONFIG" | "ABSENCE_ALREADY_ENDED";

export interface BackfillSiteActionV2 {
  siteId: number;
  siteName: string;
  futureBlockOccurrenceCount: number;
  roomRelease: { status: BackfillRoomReleaseStatus; recipientCount: number; newOccurrenceCount: number };
  blockManagement: { status: BackfillBlockManagementStatus; scheduledAt: string | null };
}

export interface BackfillAbsenceItemV2 {
  absenceId: number;
  surgeonId: number | null;
  surgeonName: string | null;
  createdAt: string | null;
  dateStart: string;
  dateEnd: string;
  selectable: boolean;
  sites: BackfillSiteActionV2[];
}

export interface BackfillPreviewV2 {
  createdFrom: string;
  summary: {
    totalAbsencesAnalyzed: number;
    ignoredOlderAbsences: number;
    eligibleAbsences: number;
    noActionAbsences: number;
    roomReleaseEmailsPotential: number;
    blockManagementImmediate: number;
    blockManagementScheduled: number;
    alreadyProcessedSites: number;
  };
  items: BackfillAbsenceItemV2[];
}

export type BackfillExecuteItemStatus = "PROCESSED" | "SKIPPED_NOT_FOUND" | "SKIPPED_BEFORE_CUTOFF" | "SKIPPED_NOT_A_SURGEON" | "ERROR";

export interface BackfillExecuteResultItemV2 {
  absenceId: number;
  status: BackfillExecuteItemStatus;
  blockManagementSkippedReason?: string | null;
  newCommunicationCount?: number;
  error?: string;
}

export interface BackfillExecuteResponseV2 {
  createdFrom: string;
  results: BackfillExecuteResultItemV2[];
}

// ── Communication des absences chirurgiens — Lot C (D-114) : journal manager ──

export type AbsenceCommunicationTypeV2 = "ROOM_RELEASE" | "BLOCK_MANAGEMENT_ABSENCE" | "BLOCK_MANAGEMENT_MODIFICATION" | "BLOCK_MANAGEMENT_CANCELLATION";
export type AbsenceCommunicationGlobalStatusV2 = "SCHEDULED" | "SENT" | "FAILED" | "CANCELLED";

export interface AbsenceCommunicationListItemV2 {
  id: number;
  type: AbsenceCommunicationTypeV2;
  revisionNumber: number;
  surgeon: { id: number; name: string } | null;
  site: { id: number; name: string } | null;
  absenceId: number | null;
  absenceDateStart: string;
  absenceDateEnd: string;
  createdAt: string | null;
  globalStatus: AbsenceCommunicationGlobalStatusV2;
  deliveryCount: number;
  sentCount: number;
  failedCount: number;
  cancelledCount: number;
  scheduledCount: number;
}

export interface AbsenceCommunicationDeliveryV2 {
  id: number;
  to: string;
  cc: string[];
  status: AbsenceCommunicationGlobalStatusV2;
  attemptCount: number;
  scheduledAt: string | null;
  sentAt: string | null;
  cancelledAt: string | null;
  lastError: string | null;
}

export interface AbsenceCommunicationDetailV2 extends AbsenceCommunicationListItemV2 {
  subject: string;
  body: string;
  occurrences: Array<{ postId: number; date: string; period: string }>;
  replyTo: string | null;
  deliveries: AbsenceCommunicationDeliveryV2[];
}

export interface AbsenceCommunicationListResponseV2 {
  items: AbsenceCommunicationListItemV2[];
  page: number;
  limit: number;
  total: number;
}

// ── Site groups ──────────────────────────────────────────────────────────────

export interface SiteGroupV2 {
  id: number;
  name: string;
  createdAt: string;
  sites: SiteRefV2[];
}

// ── Alerts ───────────────────────────────────────────────────────────────────

export interface PlanningAlertMissionV2 {
  id: number;
  status: MissionStatus;
  startAt: string;
  endAt: string;
  site: SiteRefV2 | null;
  surgeon: UserRefV2 | null;
  instrumentist: UserRefV2 | null;
}

export interface PlanningAlertActionsV2 {
  canAcknowledge: boolean;
  canResolve: boolean;
  canIgnore: boolean;
  canReassign: boolean;
  canOpenAsAvailable: boolean;
  recommendedAction: "REASSIGN" | "REVIEW" | "NONE";
}

/** D-091 — only populated for SURGEON_CONFLICT/INSTRUMENTIST_CONFLICT alerts. */
export interface PlanningAlertConflictV2 {
  personName: string | null;
  missionSiteName: string | null;
  missionStartAt: string | null;
  missionEndAt: string | null;
  conflictingMissionId: number;
  conflictingSiteName: string | null;
  conflictingStartAt: string | null;
  conflictingEndAt: string | null;
  crossSite: boolean | null;
}

export interface PlanningAlertV2 {
  id: number;
  type: PlanningAlertType;
  status: PlanningAlertStatus;
  detectedAt: string;
  resolvedAt: string | null;
  resolvedBy: UserRefV2 | null;
  resolutionNote: string | null;
  mission: PlanningAlertMissionV2;
  absence: { id: number; dateStart: string; dateEnd: string; reason: string | null } | null;
  conflict: PlanningAlertConflictV2 | null;
  /** D-158 — absence alerts: why the mission was not cancelled / put back in the pool automatically. */
  autoActionBlockedReason?: "MISSION_STARTED" | "ACTIVITY_ENCODED" | null;
  /** D-158 — other absences covering the same problem (one alert, every reference kept). */
  relatedAbsenceIds?: number[];
  actions: PlanningAlertActionsV2;
}

export interface PlanningAlertListResponse {
  items: PlanningAlertV2[];
  total: number;
  page: number;
  limit: number;
}

/** @deprecated D-102 (Lot 2) — superseded by CandidateEligibility, kept only if referenced elsewhere. */
export interface EligibleInstrumentistV2 {
  id: number;
  email: string;
  name: string;
  sites: string[];
}

// ── Generation (Batch 9) ─────────────────────────────────────────────────────

export interface PreviewLineV2 {
  date: string;
  postId: number;
  surgeonId: number;
  surgeonName: string;
  missionType: MissionType;
  startTime: string;
  endTime: string;
  siteId: number | null;
  siteName: string | null;
  instrumentistId: number | null;
  instrumentistName: string | null;
  status: PreviewLineStatus;
  existingMissionId: number | null;
  existingInstrumentistId: number | null;
  existingInstrumentistName: string | null;
  freedFrom: boolean;
  surgeonPhotoPath?: string | null;
  instrumentistPhotoPath?: string | null;
  /**
   * D-125 — Génération: status of the pre-existing Mission this line mirrors (backend
   * preview). Anything but DRAFT is never modified by generate() — shown as reality, locked.
   */
  existingMissionStatus?: string | null;
  /**
   * D-165 — Modification: the mission's backend `allowedActions` — `reschedule` (times
   * editable, also while IN_PROGRESS) and `cancel` (instrumentist and cancellation
   * editable: OPEN/ASSIGNED only). Absent for a preview/new line (everything editable).
   */
  existingMissionActions?: string[] | null;
  /**
   * D-156 — informative only (backend preview): size of the multi-room prestation this line
   * forms with simultaneous lines of the same instrumentist; null when alone.
   */
  multiRoomCount?: number | null;
  /** D-156 — key of that group (composition + times), computed by the backend. */
  multiRoomGroupKey?: string | null;
  /** D-156 — "REQUIRED": proposed by the posts, to confirm before deploy; "CONFIRMED" in this draft. */
  multiRoomConfirmation?: "REQUIRED" | "CONFIRMED" | null;
  /** D-156 — sent back by the editor: the manager confirmed the group with this key. */
  multiRoomConfirmedKey?: string | null;
  /** D-156 — date of the post occurrence (original date of a MOVED one): with postId, its stable identity, sent back as-is. */
  occurrenceDate?: string | null;
  /** D-125 — Modification: nominative request state of the mission (backend `targetedOffer`). */
  pendingOfferName?: string | null;
  offerDeclinedByName?: string | null;
  /**
   * D-152 — SURGEON_INCOMPATIBILITY: the line's instrumentist (the post's default) is
   * incompatible with the surgeon. Status CONFLICT, shown « Bloqué — instrumentiste
   * incompatible »; generate() never persists the pair. Cleared as soon as the manager
   * picks someone else.
   */
  blockedReason?: "SURGEON_INCOMPATIBILITY" | null;
  // ── D-198 — construction editor (absent in Mode Modification) ──
  /** Stable identity of the line, sent back in the adjustments. */
  lineKey?: string | null;
  /** Added by hand: no recurring post behind it. */
  manual?: boolean;
  /** Differs from what its recurring post proposed (`initial`). */
  modified?: boolean;
  /** Taken out of this planning by hand (status SKIPPED) — can be put back. */
  removed?: boolean;
  /** What the recurring post proposed, to restore. */
  initial?: PlanningLineValues | null;
  /** What the server finds impossible (BLOCKING) or worth knowing about this line. */
  issues?: PlanningLineIssue[];
  /** Editor only: just changed, the server has not evaluated it yet (no status to show). */
  checking?: boolean;
}

/** D-198 — the values of a line the manager may change while building a planning. */
export interface PlanningLineValues {
  surgeonId: number;
  siteId: number;
  instrumentistId: number | null;
  startTime: string;
  endTime: string;
}

export interface PlanningLineIssue {
  code: string;
  severity: "BLOCKING" | "WARNING" | "INFO";
  field: keyof PlanningLineValues | "date" | null;
  message: string;
  /** BASE_CHANGED — the value the line would have today without the adjustment. */
  current?: number | string | null;
  relatedLineKey?: string | null;
  relatedMissionId?: number | null;
}

/** D-198 — one adjustment per line, replayed by the server on the current data. */
export type PlanningAdjustment =
  | { lineKey: string; action: "MODIFY" | "INCLUDE"; base: Partial<PlanningLineValues>; changes: Partial<PlanningLineValues> }
  | { lineKey: string; action: "REMOVE" }
  | { lineKey: string; action: "ADD"; values: PlanningLineValues & { date: string; missionType: MissionType } };

/** D-198 — an adjustment kept, but whose line no longer exists or is locked. */
export interface UnresolvedAdjustment {
  lineKey: string;
  action: PlanningAdjustment["action"];
  code: string;
  message: string;
  date: string | null;
  surgeonName: string | null;
}

export interface PlanningAdjustmentsInput {
  adjustments: PlanningAdjustment[];
  /** D-156 — multi-room groups confirmed in the editor. */
  multiRoomConfirmedKeys: string[];
}

export interface PreviewSummaryV2 {
  total: number;
  covered: number;
  uncovered: number;
  skipped: number;
  conflict: number;
  modified: number;
}

export interface PreviewResponseV2 {
  lines: PreviewLineV2[];
  summary: PreviewSummaryV2;
  previewVersion: string;
  generatedAt: string;
  unresolvedAdjustments?: UnresolvedAdjustment[];
}

/** D-101 — an instrumentist the backend refused to keep (ABSENT/SCHEDULE_CONFLICT/INACTIVE/NO_SITE_MEMBERSHIP). */
export interface RejectedAssignmentV2 {
  missionId: number | null;
  date: string | null;
  requestedInstrumentistId: number;
  requestedInstrumentistName: string;
  reasons: string[];
}

export interface GeneratedPlanningV2 {
  versionId: number;
  created: number;
  updated: number;
  skipped: number;
  rejectedAssignments: RejectedAssignmentV2[];
}

export interface DeployResponseV2 {
  deploymentId: number | null;
  missionCount: number;
  openPoolCount: number;
}

// ── Drafts — CAS D (D-115) ───────────────────────────────────────────────────

export interface DraftVersionSummaryV2 {
  id: number;
  status: "DRAFT" | "ACTIVE" | "ARCHIVED";
  periodStart: string;
  periodEnd: string;
  siteId: number | null;
  siteName: string | null;
  /** D-115bis — null for a draft generated before this fix, or a single-site one. */
  siteGroupId: number | null;
  siteGroupName: string | null;
  /**
   * D-115bis follow-up — null for a single-site draft. For a group-scoped one: "SNAPSHOT"
   * (captured live at generate() time — certain) vs. "RECONSTRUCTED" (inferred after the
   * fact from persisted Missions — never certified complete, blocks save/deploy until a
   * manager confirms it via confirmDraftScope()) vs. "CONFIRMED".
   */
  scopeSource: "SNAPSHOT" | "RECONSTRUCTED" | "CONFIRMED" | null;
  /** The group's site ids — used to pre-fill the confirm-scope dialog for a RECONSTRUCTED draft. */
  scopeSiteIds: number[] | null;
  generatedAt: string;
}

export interface DraftReopenResponseV2 {
  version: DraftVersionSummaryV2;
  lines: PreviewLineV2[];
  summary: PreviewSummaryV2;
  previewVersion: string;
  /** Informational only — a Post/ShiftPeriodConfig/absence changed since this draft was
   *  generated. Never blocks the reopen, never replaces anything already saved. */
  divergent: boolean;
  generatedAt: string;
  unresolvedAdjustments?: UnresolvedAdjustment[];
}

export interface DraftUpdateResultV2 {
  created: number;
  updated: number;
  removed: number;
  skipped: number;
  rejectedAssignments: RejectedAssignmentV2[];
}

// ── Manual conflict audit — Lot 6, D-106 ─────────────────────────────────────

export type VerifyConflictsIssueType =
  | "SURGEON_ABSENCE"
  | "INSTRUMENTIST_ABSENCE"
  | "FORGOTTEN_RESTORATION"
  | "FORGOTTEN_OCCURRENCE_RESTORATION"
  | "INSTRUMENTIST_INACTIVE"
  | "SURGEON_CONFLICT"
  | "INSTRUMENTIST_CONFLICT";

export interface VerifyConflictsIssue {
  type: VerifyConflictsIssueType;
  action: "CANCELLED" | "RELEASED_TO_POOL" | "RESTORED_ASSIGNED" | "RESTORED_OPEN" | "RESTORED" | "ALERT_CREATED";
  missionId?: number;
  postId?: number;
  conflictingMissionId?: number | null;
}

export interface VerifyConflictsResponse {
  checkedMissions: number;
  issuesFound: number;
  automaticCorrections: number;
  alertsCreated: number;
  alertsResolved: number;
  issues: VerifyConflictsIssue[];
}

export type GenerationTarget =
  | { siteId: number; siteGroupId?: null }
  | { siteId?: null; siteGroupId: number };

// ── Living planning — Batch 15F/15G ──────────────────────────────────────────

export interface CoverageSummary {
  versionId: number;
  total: number;
  covered: number;
  open: number;
  cancelled: number;
  coveragePercent: number | null;
}

export interface MissionAuditEvent {
  eventType: string;
  occurredAt: string;
  actorId: number | null;
  actorName: string | null;
  payload: Record<string, unknown> | null;
}

// ── Eligibility — D-101/D-102 (Lot 1/Lot 2) ──────────────────────────────────

export type EligibilityReason =
  | "INACTIVE"
  | "NO_SITE_MEMBERSHIP"
  | "ABSENT"
  | "SCHEDULE_CONFLICT"
  | "ALREADY_ASSIGNED"
  | "INCOMPATIBLE_STATUS"
  // D-151
  | "REFUSED_FOR_MISSION"
  | "MISSION_ALREADY_STARTED"
  | "SURGEON_INCOMPATIBILITY";

/** Mirrors backend App\Enum\EligibilityEnforcementPolicy (D-101) — never reimplemented client-side. */
export type EligibilityEnforcementPolicy = "STRICT_ASSIGNMENT" | "PLANNING_MODIFICATION";

export interface UnavailabilityDetail {
  type: "ABSENCE";
  dateStart: string;
  dateEnd: string;
}

export interface ConflictDetail {
  /** null when the conflict is a new line proposed in the editor (never saved). */
  missionId: number | null;
  siteName: string | null;
  startAt: string | null;
  endAt: string | null;
  /** D-165 — who/what the conflict is with, as decided by the backend. */
  surgeonName?: string | null;
  missionStatus?: string | null;
  /** PERSISTED = a saved mission; PROPOSED = an unsaved line of the editor (POST roster). */
  source?: "PERSISTED" | "PROPOSED";
}

/**
 * D-102 — single canonical candidate shape for every manager-facing instrumentist
 * picker. `eligible` is the raw, policy-agnostic fact (empty reasons); `selectable` is
 * contextualized under the response's `policy` (never recomputed client-side — see
 * `MissionEligibilityService::serializeCandidate()`/`selectableUnder()`). `reasons`
 * always lists everything found, even when non-blocking under this policy (e.g. a
 * SCHEDULE_CONFLICT warning that stays selectable under PLANNING_MODIFICATION).
 */
/**
 * D-196 — the group a manager picker shows a candidate in, decided by the server
 * (MissionEligibilityService::serializeCandidate()), never recomputed here.
 */
export type CandidatePickerGroup = "AVAILABLE" | "AFFILIATED_UNAVAILABLE" | "NOT_AFFILIATED";

export type CandidateAction = "ASSIGN" | "ASSIGN_ADMINISTRATIVE_CORRECTION";

export interface CandidateEligibility {
  id: number;
  name: string;
  email: string;
  eligible: boolean;
  selectable: boolean;
  /** D-196 — affiliated to the slot's site (null: unknown / slot without site). */
  affiliated: boolean | null;
  pickerGroup: CandidatePickerGroup;
  /**
   * D-196 — what the manager may do with this candidate in this context, decided by the
   * server: ["ASSIGN"], ["ASSIGN_ADMINISTRATIVE_CORRECTION"] (mission already over, person not
   * affiliated — exceptional, traced) or [] (not selectable).
   */
  allowedActions: CandidateAction[];
  reasons: EligibilityReason[];
  unavailability: UnavailabilityDetail | null;
  conflict: ConflictDetail | null;
  /** Only present on the PlanningAlert-scoped endpoint. */
  sites?: string[];
}

export interface MissionEligibilityResponse {
  missionId: number;
  missionStatus: string;
  policy: EligibilityEnforcementPolicy;
  candidates: CandidateEligibility[];
}

export interface AlertEligibilityResponse {
  missionId: number;
  policy: EligibilityEnforcementPolicy;
  candidates: CandidateEligibility[];
}

/** D-102 — Preview Editor missionless/hypothetical-slot roster (no persisted Mission yet). */
export interface RosterEligibilityResponse {
  policy: EligibilityEnforcementPolicy;
  candidates: CandidateEligibility[];
}

/**
 * « Salles libérées » (Lot D, post D-114) — indépendant des emails Room Release et du toggle
 * `notifyColleaguesEnabled` : un créneau BLOCK réellement libéré est visible ici même si les
 * emails collègues sont désactivés pour ce site.
 */
export interface ReleasedRoomSlotV2 {
  id: number;
  site: { id: number; name: string } | null;
  occurrenceDate: string;
  period: ShiftPeriod;
  startTime: string | null;
  endTime: string | null;
  surgeon: { id: number; name: string } | null;
  status: ReleasedRoomSlotStatus;
  createdAt: string;
  /** D-124 — reprise en cours (null tant que AVAILABLE). */
  claimedBy: { id: number; name: string } | null;
  claimedAt: string | null;
  claimedByMe: boolean;
  takeoverMission: ReleasedRoomTakeoverMission | null;
  /**
   * D-124 — seule source des CTA : jamais déduit côté client. D-194 (Batch 03, D-2) — date de poste
   * libre : `requestCancellation` (le chirurgien qui a réservé), `cancelReservation` (manager) ;
   * `release` n'y est jamais vrai (réservation ferme).
   */
  allowedActions: { takeOver: boolean; release: boolean; requestCancellation?: boolean; cancelReservation?: boolean };
  /** D-194 (D-2) — dernière demande d'annulation de la réservation en cours (null sinon). */
  cancellationRequest?: RoomCancellationRequestV2 | null;
  /** D-177 — état opérationnel décidé par le backend (vue manager). */
  operational?: RoomOperationalState;
  /** D-194 — origine de la salle : libérée par un chirurgien, ou date d'un poste libre. */
  source?: ReleasedRoomSlotSource;
  /** D-194 — le poste libre d'origine (null pour une salle libérée par absence). */
  freePost?: { id: number; title: string } | null;
}

/** D-124 — AVAILABLE ⇄ CLAIMED ; D-194 — WITHDRAWN : date d'un poste libre retirée par le manager. */
export type ReleasedRoomSlotStatus = "AVAILABLE" | "CLAIMED" | "WITHDRAWN";

/** D-194 (Batch 03, D-2) — demande d'annulation d'une réservation ferme de poste libre. */
export type RoomCancellationRequestStatus = "PENDING" | "ACCEPTED" | "REFUSED";

export interface RoomCancellationRequestV2 {
  id: number;
  status: RoomCancellationRequestStatus;
  reason: string;
  requestedBy: { id: number; name: string };
  createdAt: string;
  decidedBy: { id: number; name: string } | null;
  decidedAt: string | null;
  decisionComment: string | null;
  /** Acceptée : salle remise à disposition (true) ou retirée (false). */
  reopenRoom: boolean | null;
}

/** Vue manager d'une demande : la salle, la mission et l'action permise par le serveur. */
export interface RoomCancellationRequestItemV2 extends RoomCancellationRequestV2 {
  room: {
    id: number;
    status: ReleasedRoomSlotStatus;
    occurrenceDate: string;
    startTime: string | null;
    endTime: string | null;
    site: { id: number; name: string } | null;
    freePost: { id: number; title: string } | null;
  };
  mission: { id: number; status: string; instrumentist: { id: number; name: string } | null } | null;
  allowedActions: { decide: boolean };
}

/** D-194 — d'où vient une salle disponible. */
export type ReleasedRoomSlotSource = "ABSENCE_RELEASE" | "FREE_POST";

/** D-124 — Mission OPEN créée pour le chirurgien qui a repris la salle. */
export interface ReleasedRoomTakeoverMission {
  id: number;
  status: string;
  instrumentist: { id: number; name: string } | null;
}

export interface ReleasedRoomSlotListResponse {
  items: ReleasedRoomSlotV2[];
  page: number;
  limit: number;
  total: number;
}

/** Intégration planning chirurgien (revue 2026-09-07) — badge CTA, `GET /api/me/available-rooms/count`. */
export interface ReleasedRoomSlotCountResponse {
  count: number;
}

// ── Postes libres (D-194) ────────────────────────────────────────────────────

/**
 * D-194 — un créneau récurrent sans chirurgien : ses dates deviennent des salles disponibles
 * (jamais des missions avant une réservation). Tout ce qui est affiché vient du serveur
 * (compteurs, prochaine date, actions permises).
 */
export type FreePostStatus = "ACTIVE" | "INACTIVE";

export interface FreeSchedulePostV2 {
  id: number;
  title: string;
  site: SiteRefV2;
  type: MissionType;
  period: ShiftPeriod;
  startTime: string; // HH:MM
  endTime: string; // HH:MM
  startDate: string;
  endDate: string | null;
  status: FreePostStatus;
  recurrence: RecurrenceRuleV2;
  counters: { available: number; reserved: number; withdrawn: number; nextAvailable: string | null };
  /** Lot 04 — days before the date when a preassigned instrumentist is released if nobody reserved (default 14). */
  releaseLeadDays?: number;
  /** Fin de l'horizon glissant (13 semaines) des dates matérialisées. */
  horizonEnd: string;
  createdAt: string;
  createdBy: { id: number; name: string } | null;
  /** Lot 02b — the nominative post this free post took over from. */
  convertedFrom?: { postId: number; surgeonName: string | null } | null;
  allowedActions: { edit: boolean; deactivate: boolean; reactivate: boolean };
}

export interface FreePostInput {
  title: string;
  siteId: number;
  period: ShiftPeriod;
  startTime?: string | null;
  endTime?: string | null;
  startDate: string;
  endDate?: string | null;
  recurrence: SurgeonPostInput["recurrence"];
  releaseLeadDays?: number;
}

/** Lot 04 — the live preassignment of a date. */
export interface PreassignmentV2 {
  id: number;
  occurrenceId: number;
  status: "PENDING" | "ACCEPTED" | "REFUSED" | "ENDED" | "CONVERTED";
  instrumentist: { id: number; name: string };
  respondBy: string;
  releaseOn: string;
  missionId: number | null;
}

export interface PreassignmentDateV2 { occurrenceId: number; date: string; selectable: boolean; reason: string | null }

export interface PreassignmentCandidateV2 { id: number; name: string; eligibleCount: number; total: number; dates: PreassignmentDateV2[] }

export interface PreassignmentOfferResultV2 {
  offered: PreassignmentV2[];
  skipped: Array<{ occurrenceId: number; date: string | null; message: string }>;
}

/** D-194 — conséquences d'une modification sur les dates déjà matérialisées (calculées par le serveur). */
export interface FreePostImpactV2 {
  created: number;
  withdrawn: number;
  restored: number;
  retimed: number;
  /** Dates réservées que la nouvelle configuration ne produit plus : conservées telles quelles. */
  reservedKept: Array<{ date: string; reservedBy: string | null }>;
  horizonEnd: string;
}

export interface FreePostPreviewInput {
  postId?: number;
  siteId?: number | null;
  period?: ShiftPeriod;
  startTime?: string | null;
  endTime?: string | null;
  startDate: string;
  endDate?: string | null;
  recurrence: SurgeonPostInput["recurrence"];
}

export interface FreePostPreviewV2 {
  occurrences: string[];
  horizonEnd: string;
  occurrencesInHorizon: number;
  referenceDate: string | null;
  suggestedTitle: string | null;
  defaultHours: { startTime: string; endTime: string } | null;
  impact: FreePostImpactV2 | null;
}

/** Lot 02b — what the conversion of a nominative post would do, computed by the server. */
export interface FreePostConversionPreviewV2 {
  effectiveDate: string;
  nominativeEnd: string;
  endDate: string | null;
  suggestedTitle: string;
  hours: { startTime: string; endTime: string } | null;
  horizonEnd: string;
  offeredDates: string[];
  withheld: Array<{ date: string; reason: "MISSION" | "RELEASED_ROOM" | "EXCEPTION"; mission: KeptMissionV2 | null }>;
  manualExceptions: Array<{ date: string; type: string; movedTo: string | null; startTime: string | null; endTime: string | null }>;
  blockingDrafts: Array<{ versionId: number | null; periodStart: string; periodEnd: string }>;
  /** To send back with the conversion: refused if the situation changed since. */
  fingerprint: string;
}

export interface KeptMissionV2 { id: number; status: string; surgeon: string | null; instrumentist: string | null }

export type FreePostWithdrawnReason = "MANAGER_EXCEPTION" | "POST_DEACTIVATED" | "POST_CHANGED" | "RESERVATION_CANCELLED";

export interface FreePostOccurrenceV2 {
  id: number;
  occurrenceDate: string;
  period: ShiftPeriod;
  startTime: string | null;
  endTime: string | null;
  status: ReleasedRoomSlotStatus;
  withdrawnReason: FreePostWithdrawnReason | null;
  reservedBy: { id: number; name: string } | null;
  reservedAt: string | null;
  mission: { id: number; status: string } | null;
  /** Lot 02b — room still used by what was published before the conversion (mission null: released by an absence). */
  occupiedBy?: { mission: KeptMissionV2 | null } | null;
  /** Lot 04 */
  preassignment?: PreassignmentV2 | null;
  allowedActions: { withdraw: boolean; restore: boolean; reschedule: boolean; releaseInstrumentist?: boolean };
}

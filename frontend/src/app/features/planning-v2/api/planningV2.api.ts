import { apiClient } from "../../../api/apiClient";
import type {
  SurgeonSchedulePostV2,
  SurgeonPostInput,
  RecurrencePreviewInput,
  RecurrencePreviewV2,
  PlanningOccurrenceExceptionV2,
  ExceptionInput,
  ShiftPeriodConfigV2,
  ShiftPeriod,
  SiteGroupV2,
  PlanningAlertV2,
  PlanningAlertListResponse,
  PreviewLineV2,
  PlanningAdjustmentsInput,
  PreviewResponseV2,
  GeneratedPlanningV2,
  DeployResponseV2,
  CoverageSummary,
  DraftReopenResponseV2,
  DraftUpdateResultV2,
  DraftVersionSummaryV2,
  MissionAuditEvent,
  MissionEligibilityResponse,
  AlertEligibilityResponse,
  RosterEligibilityResponse,
  EligibilityEnforcementPolicy,
  VerifyConflictsResponse,
  AbsenceCommunicationSiteSettingV2,
  AbsenceCommunicationSiteSettingUpdateV2,
  BackfillPreviewV2,
  BackfillExecuteResponseV2,
  AbsenceCommunicationTypeV2,
  AbsenceCommunicationGlobalStatusV2,
  AbsenceCommunicationListResponseV2,
  AbsenceCommunicationDetailV2,
  ReleasedRoomSlotListResponse,
  ReleasedRoomSlotCountResponse,
  ReleasedRoomSlotV2,
  RoomCancellationRequestItemV2,
  FreeSchedulePostV2,
  FreePostInput,
  FreePostImpactV2,
  FreePostPreviewInput,
  FreePostPreviewV2,
  FreePostOccurrenceV2,
  FreePostConversionPreviewV2,
  FreePostStatus,
  PreassignmentCandidateV2,
  PreassignmentDateV2,
  PreassignmentOfferResultV2,
} from "./planningV2.types";

/** Same pattern as every other page-local helper in this codebase (no shared util exists). */
/** The server splits "x : y" into field and message: a field that is a sentence belongs to the explanation. */
function violationMessages(violations: unknown): string | null {
  if (!Array.isArray(violations)) return null;
  const lines = violations
    .filter((v): v is { field: string | null; message: string } => typeof v?.message === "string" && v.message !== "")
    .map((v) => (v.field && /\s/.test(v.field) ? `${v.field} : ${v.message}` : v.message));
  return lines.length > 0 ? lines.join(" ") : null;
}

export function extractErrorV2(err: unknown): string {
  const e = err as any;
  // apiClient's response interceptor already retries once via refresh-token before a 401 ever
  // reaches here — a 401 surfacing at this point means the session is genuinely, definitively
  // expired (refresh itself failed, or there was no refresh token to try). Every planning
  // mutation (preview/generate/deploy/apply-modifications/cancel-all) routes its errors
  // through this function, so this is the single place that guarantees none of them can ever
  // show a generic/misleading message for this specific case.
  if (e?.response?.status === 401) {
    return "Votre session a expiré. Reconnectez-vous pour enregistrer vos modifications.";
  }
  // A 422 refusal keeps its explanation in `violations`; its root message is only "Validation failed".
  const reasons = violationMessages(e?.response?.data?.error?.violations);
  if (reasons) return reasons;
  // Some refusals (409 PLANNING_DRAFT_ALREADY_EXISTS, DRAFT_CONFLICTS…) carry their message at the root.
  const fromServer = e?.response?.data?.error?.message ?? e?.response?.data?.message;
  if (fromServer) return fromServer;
  // Never the technical English text of axios ("Request failed with status code 500").
  if (e?.response) return `Le serveur n'a pas pu traiter la demande (erreur ${e.response.status}). Réessayez.`;
  if (e?.isAxiosError) return "Le serveur ne répond pas. Vérifiez votre connexion, puis réessayez.";
  return e?.message ?? String(err);
}

// ── Surgeon posts (Batch 6) ──────────────────────────────────────────────────

export async function getSurgeonPosts(params?: {
  siteId?: number;
  siteGroupId?: number;
  surgeonId?: number;
  active?: boolean;
  type?: string;
}): Promise<{ items: SurgeonSchedulePostV2[] }> {
  const res = await apiClient.get("/api/planning/surgeon-posts", { params });
  return res.data;
}

export async function createSurgeonPost(data: SurgeonPostInput): Promise<SurgeonSchedulePostV2> {
  const res = await apiClient.post("/api/planning/surgeon-posts", data);
  return res.data;
}

export async function updateSurgeonPost(id: number, data: Partial<SurgeonPostInput>): Promise<SurgeonSchedulePostV2> {
  const res = await apiClient.patch(`/api/planning/surgeon-posts/${id}`, data);
  return res.data;
}

/** D-197 — next six occurrences of a post configuration, computed by the server (writes nothing). */
export async function previewSurgeonPostRecurrence(data: RecurrencePreviewInput): Promise<RecurrencePreviewV2> {
  const res = await apiClient.post("/api/planning/surgeon-posts/recurrence-preview", data);
  return res.data;
}

export async function deactivateSurgeonPost(id: number): Promise<void> {
  await apiClient.delete(`/api/planning/surgeon-posts/${id}`);
}

export async function reactivateSurgeonPost(id: number): Promise<SurgeonSchedulePostV2> {
  const res = await apiClient.patch(`/api/planning/surgeon-posts/${id}`, { active: true });
  return res.data;
}

// ── Occurrence exceptions (Batch 6) ──────────────────────────────────────────

export async function getPostExceptions(postId: number): Promise<{ items: PlanningOccurrenceExceptionV2[] }> {
  const res = await apiClient.get(`/api/planning/surgeon-posts/${postId}/exceptions`);
  return res.data;
}

export async function createPostException(postId: number, data: ExceptionInput): Promise<PlanningOccurrenceExceptionV2> {
  const res = await apiClient.post(`/api/planning/surgeon-posts/${postId}/exceptions`, data);
  return res.data;
}

export async function updateException(id: number, data: Partial<ExceptionInput>): Promise<PlanningOccurrenceExceptionV2> {
  const res = await apiClient.patch(`/api/planning/exceptions/${id}`, data);
  return res.data;
}

export async function deleteException(id: number): Promise<void> {
  await apiClient.delete(`/api/planning/exceptions/${id}`);
}

// ── Shift periods (Batch 6) ──────────────────────────────────────────────────

export async function getShiftPeriods(siteId?: number): Promise<{ items: ShiftPeriodConfigV2[] }> {
  const res = await apiClient.get("/api/planning/shift-periods", { params: siteId ? { siteId } : undefined });
  return res.data;
}

export async function createShiftPeriod(data: {
  siteId: number;
  period: ShiftPeriod;
  startTime: string;
  endTime: string;
}): Promise<ShiftPeriodConfigV2> {
  const res = await apiClient.post("/api/planning/shift-periods", data);
  return res.data;
}

export async function updateShiftPeriod(
  id: number,
  data: Partial<{ period: ShiftPeriod; startTime: string; endTime: string; active: boolean }>,
): Promise<ShiftPeriodConfigV2> {
  const res = await apiClient.patch(`/api/planning/shift-periods/${id}`, data);
  return res.data;
}

export async function deactivateShiftPeriod(id: number): Promise<void> {
  await apiClient.delete(`/api/planning/shift-periods/${id}`);
}

// ── Communication des absences chirurgiens — Lot A/B (D-114) ────────────────

export async function getAbsenceCommunicationSettings(): Promise<{ items: AbsenceCommunicationSiteSettingV2[] }> {
  const res = await apiClient.get("/api/planning/absence-communication-settings");
  return res.data;
}

export async function updateAbsenceCommunicationSettings(
  siteId: number,
  data: AbsenceCommunicationSiteSettingUpdateV2,
): Promise<AbsenceCommunicationSiteSettingV2> {
  const res = await apiClient.patch(`/api/planning/absence-communication-settings/${siteId}`, data);
  return res.data;
}

// ── Communication des absences chirurgiens — Lot C (D-114) : rattrapage ──────

export async function previewAbsenceCommunicationBackfill(createdFrom: string): Promise<BackfillPreviewV2> {
  const res = await apiClient.post("/api/planning/absence-communications/backfill/preview", { createdFrom });
  return res.data;
}

export async function executeAbsenceCommunicationBackfill(createdFrom: string, absenceIds: number[]): Promise<BackfillExecuteResponseV2> {
  const res = await apiClient.post("/api/planning/absence-communications/backfill/execute", { createdFrom, absenceIds });
  return res.data;
}

// ── Communication des absences chirurgiens — Lot C (D-114) : journal manager ──

export interface AbsenceCommunicationJournalFilters {
  siteId?: number;
  surgeonId?: number;
  type?: AbsenceCommunicationTypeV2;
  status?: AbsenceCommunicationGlobalStatusV2;
  periodFrom?: string;
  periodTo?: string;
  page?: number;
  limit?: number;
}

export async function getAbsenceCommunicationJournal(filters: AbsenceCommunicationJournalFilters = {}): Promise<AbsenceCommunicationListResponseV2> {
  const res = await apiClient.get("/api/planning/absence-communications", { params: filters });
  return res.data;
}

export async function getAbsenceCommunicationDetail(id: number): Promise<AbsenceCommunicationDetailV2> {
  const res = await apiClient.get(`/api/planning/absence-communications/${id}`);
  return res.data;
}

// ── Site groups (Batch 6) ────────────────────────────────────────────────────

export async function getSiteGroups(): Promise<{ items: SiteGroupV2[] }> {
  const res = await apiClient.get("/api/planning/site-groups");
  return res.data;
}

export async function createSiteGroup(name: string): Promise<SiteGroupV2> {
  const res = await apiClient.post("/api/planning/site-groups", { name });
  return res.data;
}

export async function renameSiteGroup(id: number, name: string): Promise<SiteGroupV2> {
  const res = await apiClient.patch(`/api/planning/site-groups/${id}`, { name });
  return res.data;
}

export async function deleteSiteGroup(id: number): Promise<void> {
  await apiClient.delete(`/api/planning/site-groups/${id}`);
}

export async function addSiteToGroup(groupId: number, siteId: number): Promise<SiteGroupV2> {
  const res = await apiClient.post(`/api/planning/site-groups/${groupId}/sites`, { siteId });
  return res.data;
}

export async function removeSiteFromGroup(groupId: number, siteId: number): Promise<SiteGroupV2> {
  const res = await apiClient.delete(`/api/planning/site-groups/${groupId}/sites/${siteId}`);
  return res.data;
}

// ── Alerts (Batch 4/5) ───────────────────────────────────────────────────────

export async function getAlerts(params?: {
  status?: string;
  type?: string;
  siteId?: number;
  surgeonId?: number;
  instrumentistId?: number;
  missionStatus?: string;
  from?: string;
  to?: string;
  page?: number;
  limit?: number;
}): Promise<PlanningAlertListResponse> {
  const res = await apiClient.get("/api/planning/alerts", { params });
  return res.data;
}

export async function getAlert(id: number): Promise<PlanningAlertV2> {
  const res = await apiClient.get(`/api/planning/alerts/${id}`);
  return res.data;
}

export async function acknowledgeAlert(id: number): Promise<PlanningAlertV2> {
  const res = await apiClient.post(`/api/planning/alerts/${id}/acknowledge`);
  return res.data;
}

export async function resolveAlert(id: number, note?: string): Promise<PlanningAlertV2> {
  const res = await apiClient.post(`/api/planning/alerts/${id}/resolve`, note ? { note } : {});
  return res.data;
}

export async function ignoreAlert(id: number, note?: string): Promise<PlanningAlertV2> {
  const res = await apiClient.post(`/api/planning/alerts/${id}/ignore`, note ? { note } : {});
  return res.data;
}

export async function reassignAlert(id: number, instrumentistId: number, note?: string): Promise<PlanningAlertV2> {
  const res = await apiClient.post(`/api/planning/alerts/${id}/reassign`, { instrumentistId, ...(note ? { note } : {}) });
  return res.data;
}

export async function openAlertAsAvailable(id: number, note?: string): Promise<PlanningAlertV2> {
  const res = await apiClient.post(`/api/planning/alerts/${id}/open-as-available`, note ? { note } : {});
  return res.data;
}

export async function getEligibleInstrumentists(alertId: number): Promise<AlertEligibilityResponse> {
  const res = await apiClient.get(`/api/planning/alerts/${alertId}/eligible-instrumentists`);
  return res.data as AlertEligibilityResponse;
}

// ── Generation (Batch 9) ─────────────────────────────────────────────────────

export interface GenerationTargetInput {
  siteId?: number | null;
  siteGroupId?: number | null;
  year: number;
  month: number;
}

/** D-198 — with adjustments: the planning as the manager is composing it (nothing is written). */
export async function previewPlanningV2(data: GenerationTargetInput & PlanningAdjustmentsInput): Promise<PreviewResponseV2> {
  const res = await apiClient.post("/api/planning/v2/preview", data, { timeout: 30_000 });
  return res.data;
}

/** D-198 — the server recomposes the lines from the adjustments, it never trusts lines sent back. */
export interface GeneratePlanningV2Input extends GenerationTargetInput, PlanningAdjustmentsInput {
  previewVersion?: string;
}

export async function generatePlanningV2(data: GeneratePlanningV2Input): Promise<GeneratedPlanningV2> {
  const res = await apiClient.post("/api/planning/v2/generate", data);
  return res.data;
}

export async function deployPlanningV2(planningVersionId: number): Promise<DeployResponseV2> {
  const res = await apiClient.post(
    "/api/planning/v2/deploy",
    { planningVersionId },
    { timeout: 30_000 },
  );
  return res.data;
}

// ── Conflict waivers — D-091 follow-up ────────────────────────────────────────

// D-196 Révision 1 — the D-091 follow-up conflict waiver is closed: no authorization call
// remains (the endpoint answers every pair in `failed`).

// ── Drafts — CAS D (D-115) ───────────────────────────────────────────────────

/**
 * "Ouvrir le brouillon" — reconstructs the editor from this draft's real, persisted
 * Missions (via the same claimMission() matching preview() already does for any
 * COVERED/MODIFIED line), never a blank re-preview. `divergent` is informational only.
 */
export async function reopenDraft(versionId: number): Promise<DraftReopenResponseV2> {
  const res = await apiClient.get(`/api/planning/v2/drafts/${versionId}`);
  return res.data;
}

/** D-198 — the draft as it would be with these unsaved adjustments (nothing is written). */
export async function evaluateDraft(versionId: number, input: PlanningAdjustmentsInput): Promise<DraftReopenResponseV2> {
  const res = await apiClient.post(`/api/planning/v2/drafts/${versionId}/evaluate`, input, { timeout: 30_000 });
  return res.data;
}

/**
 * Saves the editor's adjustments directly onto this draft's own Missions — never a new
 * generate()/PlanningVersion. All or nothing (409 PLANNING_ADJUSTMENTS_INVALID).
 */
export async function updateDraft(versionId: number, input: PlanningAdjustmentsInput): Promise<DraftUpdateResultV2> {
  const res = await apiClient.patch(`/api/planning/v2/drafts/${versionId}`, input, { timeout: 30_000 });
  return res.data;
}

/**
 * "Supprimer le brouillon" — only ever succeeds for a version that is still entirely
 * DRAFT (backend enforces this, 409 PLANNING_VERSION_NOT_DRAFT otherwise). Never touches
 * a SurgeonSchedulePost or any mission outside this version.
 *
 * Same extended timeout as updateDraft() above, for the same reason: a large draft (~100
 * missions) can take longer than apiClient's default 10s to delete server-side. Found via
 * a real browser walkthrough — the deletion always completed and committed correctly, but
 * the manager saw a false "timeout" error and a stale "brouillon existant" screen. The
 * backend delete itself was also sped up (single bulk DELETE instead of one per mission,
 * see PlanningDraftService::delete()); this timeout bump is a second, independent safety
 * margin, not a substitute for that fix.
 */
export async function deletePlanningVersionDraft(versionId: number): Promise<void> {
  await apiClient.delete(`/api/planning/versions/${versionId}`, { timeout: 30_000 });
}

/**
 * D-115bis follow-up — a manager's explicit review of a RECONSTRUCTED scope (a legacy
 * group-scoped draft whose scope was only ever inferred from persisted Missions, never
 * captured live at generate() time). `siteIds` is typically the reopen() response's own
 * `scopeSiteIds` guess, editable before submitting — the manager can add a site the
 * reconstruction missed or remove one it wrongly kept. Backend refuses (409) if the scope
 * is already CONFIRMED — never silently re-accepted.
 */
export async function confirmDraftScope(versionId: number, siteIds: number[]): Promise<DraftVersionSummaryV2> {
  const res = await apiClient.post(`/api/planning/v2/drafts/${versionId}/confirm-scope`, { siteIds });
  return res.data;
}

// ── Modification mode (Planning V2 unified editor) — Batch 16 ────────────────

export interface ApplyModificationsResult {
  created: number;
  updated: number;
  cancelled: number;
  released: number;
  unchanged: number;
  /** D-090 — planning-visible changes only (added/removed/modified in the diff), never a
   *  per-line-sent or per-cell-touched count. This is the number to show the manager. */
  functionalChanges: number;
  /** Distinct people who received a change-summary email for this operation. */
  usersNotified: number;
  /** Always equal to usersNotified today (one email per notified person, never more). */
  emailsSent: number;
}

/**
 * Applies a batch of editor-staged changes to an already-deployed PlanningVersion —
 * "Redéployer" in Modification mode. Triggers exactly one targeted, diff-based summary
 * email per actually-affected person server-side; never a global resend.
 */
export async function applyModifications(
  versionId: number,
  lines: PreviewLineV2[],
): Promise<ApplyModificationsResult> {
  const res = await apiClient.post(
    `/api/planning/versions/${versionId}/apply-modifications`,
    { lines },
    { timeout: 30_000 },
  );
  return res.data;
}

/**
 * "Supprimer ce mois" — cancels every cancellable mission (ASSIGNED/OPEN) of an
 * already-deployed PlanningVersion in one batch. Never a hard delete: the version and its
 * audit history are preserved, missions become CANCELLED, and exactly one targeted summary
 * email is sent per actually-affected person — same guarantees as applyModifications.
 */
export async function cancelAllMissions(versionId: number): Promise<ApplyModificationsResult> {
  const res = await apiClient.post(
    `/api/planning/versions/${versionId}/cancel-all`,
    {},
    { timeout: 30_000 },
  );
  return res.data;
}

/**
 * "Vérifier les conflits" — a manual safety-net audit of an already-ACTIVE PlanningVersion,
 * never a regeneration. See backend PlanningVersionAuditService (D-106) for the full rule
 * set; this call is idempotent and safe to invoke repeatedly.
 */
export async function verifyConflicts(versionId: number): Promise<VerifyConflictsResponse> {
  const res = await apiClient.post(
    `/api/planning/versions/${versionId}/verify-conflicts`,
    {},
    { timeout: 30_000 },
  );
  return res.data;
}

export interface ResendPlanningResult {
  missionCount: number;
  email: string;
}

/**
 * D-090 (anomalie fonctionnelle 1) — "Renvoyer le planning par e-mail" à un seul
 * utilisateur, indépendamment de tout redéploiement/diff. `versionId` doit être la version
 * actuellement publiée (ACTIVE) — le backend refuse explicitement un brouillon.
 */
export async function resendPlanning(versionId: number, userId: number): Promise<ResendPlanningResult> {
  const res = await apiClient.post(
    `/api/planning/versions/${versionId}/resend/${userId}`,
    {},
    { timeout: 30_000 },
  );
  return res.data;
}

// ── Living planning — Batch 15G ───────────────────────────────────────────────

export async function fetchCoverageSummary(versionId: number): Promise<CoverageSummary> {
  const res = await apiClient.get(`/api/planning/versions/${versionId}/coverage-summary`);
  return res.data as CoverageSummary;
}

export async function releaseMission(id: number): Promise<void> {
  await apiClient.post(`/api/missions/${id}/release`);
}

/**
 * D-156 — `confirmEncodingData` + motif : correction contrôlée d'une mission qui porte déjà
 * des interventions / du matériel (le serveur répond 409 MISSION_HAS_ENCODING_DATA sinon,
 * `confirmable: true` quand cette confirmation suffit).
 */
export async function reassignMission(
  id: number,
  instrumentistId: number,
  confirmation?: { encodingDataReason: string },
): Promise<void> {
  await apiClient.post(`/api/missions/${id}/reassign`, {
    instrumentistId,
    ...(confirmation ? { confirmEncodingData: true, encodingDataReason: confirmation.encodingDataReason } : {}),
  });
}

export async function fetchMissionAudit(id: number): Promise<MissionAuditEvent[]> {
  const res = await apiClient.get(`/api/missions/${id}/audit`);
  return res.data as MissionAuditEvent[];
}

export async function fetchMissionEligibleInstrumentists(
  missionId: number,
  policy?: EligibilityEnforcementPolicy,
): Promise<MissionEligibilityResponse> {
  const res = await apiClient.get(`/api/missions/${missionId}/eligible-instrumentists`, {
    params: policy ? { policy } : undefined,
  });
  return res.data as MissionEligibilityResponse;
}

/**
 * D-102 (Lot 2) — eligibility-aware roster for a slot with no persisted Mission yet
 * (Preview Editor: new/edited preview line, bulk-assign, Mode Modification "add
 * mission" draft). Backend is the source of truth for ABSENT/SCHEDULE_CONFLICT/
 * NO_SITE_MEMBERSHIP — never recomputed here.
 */
/**
 * D-165 — one unsaved editor line of the same day, sent so the backend evaluates conflicts
 * against the day as it is being composed (an edited mission's proposed slot replaces its
 * saved one; a cancelled one no longer counts). Display only: saving re-validates.
 */
export interface RosterProposal {
  missionId: number | null;
  instrumentistId: number | null;
  startTime: string;
  endTime: string;
  surgeonId: number | null;
  siteId: number | null;
  cancelled: boolean;
  /** D-156 — a simultaneous BLOC room of the same surgeon and site is one prestation, never a conflict (backend rule). */
  missionType?: string | null;
}

export async function fetchRosterEligibility(params: {
  siteId?: number | null;
  date: string;
  startTime: string;
  endTime: string;
  excludeMissionId?: number | null;
  surgeonId?: number | null;
  /** D-156 — the slot's mission type (a line not saved yet). */
  missionType?: string | null;
  policy?: EligibilityEnforcementPolicy;
  proposals?: RosterProposal[];
}): Promise<RosterEligibilityResponse> {
  if (params.proposals && params.proposals.length > 0) {
    const res = await apiClient.post(`/api/planning/v2/eligible-instrumentists`, {
      siteId: params.siteId ?? null,
      date: params.date,
      startTime: params.startTime,
      endTime: params.endTime,
      excludeMissionId: params.excludeMissionId ?? null,
      surgeonId: params.surgeonId ?? null,
      missionType: params.missionType ?? null,
      policy: params.policy,
      proposals: params.proposals,
    });
    return res.data as RosterEligibilityResponse;
  }
  const res = await apiClient.get(`/api/planning/v2/eligible-instrumentists`, {
    params: {
      siteId: params.siteId ?? undefined,
      date: params.date,
      startTime: params.startTime,
      endTime: params.endTime,
      excludeMissionId: params.excludeMissionId ?? undefined,
      surgeonId: params.surgeonId ?? undefined,
      missionType: params.missionType ?? undefined,
      policy: params.policy,
    },
  });
  return res.data as RosterEligibilityResponse;
}

/** « Salles libérées » (Lot D) — vue manager, tous les sites. */
export async function getAvailableRoomsForManager(params?: {
  siteId?: number;
  status?: string;
  surgeonId?: number;
  includePast?: boolean;
  page?: number;
  limit?: number;
  dateFrom?: string;
  dateTo?: string;
  period?: ShiftPeriod;
  /** D-194 — origine : salle libérée par absence ou date de poste libre. */
  source?: "ABSENCE_RELEASE" | "FREE_POST";
}): Promise<ReleasedRoomSlotListResponse> {
  const res = await apiClient.get("/api/planning/available-rooms", { params });
  return res.data;
}

/**
 * « Salles libérées » (Lot D) — vue chirurgien, scopée serveur à ses propres affiliations.
 * `dateFrom`/`dateTo` (intégration planning chirurgien, revue 2026-09-07) permettent au
 * calendrier de ne requêter que la fenêtre visible (mois/semaine affiché) — jamais tout
 * l'historique. `includePast` n'existe volontairement pas ici : le backend l'ignore de toute
 * façon côté chirurgien (§9), inutile de l'exposer côté client.
 */
export async function getMyAvailableRooms(params?: {
  siteId?: number;
  status?: string;
  page?: number;
  limit?: number;
  dateFrom?: string;
  dateTo?: string;
  period?: ShiftPeriod;
}): Promise<ReleasedRoomSlotListResponse> {
  const res = await apiClient.get("/api/me/available-rooms", { params });
  return res.data;
}

/**
 * D-161 — le créneau annoncé par une notification, relu par le serveur à l'ouverture (mêmes
 * règles de visibilité que la liste). 404 `ROOM_SLOT_UNAVAILABLE` s'il ne l'est plus.
 */
export async function getMyAvailableRoom(slotId: number): Promise<ReleasedRoomSlotV2> {
  const res = await apiClient.get(`/api/me/available-rooms/${slotId}`);
  return res.data;
}

/**
 * D-124 — « Reprendre cette salle ». UNE seule action métier : le serveur réserve la salle ET
 * crée la Mission OPEN dans la même transaction — jamais deux appels côté client. 409
 * `ROOM_SLOT_ALREADY_TAKEN` (+ `error.takenBy`) si un autre chirurgien l'a prise avant.
 */
export async function takeOverReleasedRoom(slotId: number, opts?: { firmCommitmentAcknowledged?: boolean }): Promise<ReleasedRoomSlotV2> {
  // D-194 (D-2) — a free post's date is reserved only with the acknowledgement of the firm-commitment
  // warning the dialog showed (refused by the server otherwise: FREE_POST_COMMITMENT_NOT_ACKNOWLEDGED).
  const res = await apiClient.post(`/api/available-rooms/${slotId}/take-over`, opts?.firmCommitmentAcknowledged ? { firmCommitmentAcknowledged: true } : undefined);
  return res.data;
}

/** D-124 — « Libérer la salle » : annule la Mission de reprise et rend le créneau disponible. */
export async function releaseReleasedRoom(slotId: number): Promise<ReleasedRoomSlotV2> {
  const res = await apiClient.post(`/api/available-rooms/${slotId}/release`);
  return res.data;
}

/** D-194 (Batch 03, D-2) — le chirurgien demande l'annulation motivée de sa réservation ferme. */
export async function requestRoomCancellation(slotId: number, reason: string): Promise<ReleasedRoomSlotV2> {
  const res = await apiClient.post(`/api/available-rooms/${slotId}/cancellation-request`, { reason });
  return res.data;
}

/** D-194 (D-2) — un manager annule directement une réservation ; il choisit le sort de la salle. */
export async function cancelRoomReservation(slotId: number, reason: string, reopenRoom: boolean): Promise<ReleasedRoomSlotV2> {
  const res = await apiClient.post(`/api/available-rooms/${slotId}/cancel-reservation`, { reason, reopenRoom });
  return res.data;
}

/** D-194 (D-2) — demandes d'annulation (managers) ; PENDING par défaut. */
export async function getRoomCancellationRequests(status: "PENDING" | "ALL" = "PENDING"): Promise<{ items: RoomCancellationRequestItemV2[] }> {
  const res = await apiClient.get(`/api/planning/room-cancellation-requests`, { params: { status } });
  return res.data;
}

export async function acceptRoomCancellation(id: number, reopenRoom: boolean, comment?: string): Promise<RoomCancellationRequestItemV2> {
  const res = await apiClient.post(`/api/planning/room-cancellation-requests/${id}/accept`, { reopenRoom, comment: comment || null });
  return res.data;
}

export async function refuseRoomCancellation(id: number, comment?: string): Promise<RoomCancellationRequestItemV2> {
  const res = await apiClient.post(`/api/planning/room-cancellation-requests/${id}/refuse`, { comment: comment || null });
  return res.data;
}

/** Compteur seul (badge CTA planning chirurgien) — jamais la liste complète. */
export async function getMyAvailableRoomsCount(params?: {
  siteId?: number;
  dateFrom?: string;
  dateTo?: string;
  period?: ShiftPeriod;
}): Promise<ReleasedRoomSlotCountResponse> {
  const res = await apiClient.get("/api/me/available-rooms/count", { params });
  return res.data;
}

// ── Postes libres (D-194) ────────────────────────────────────────────────────

export async function getFreePosts(params?: { siteId?: number; status?: FreePostStatus }): Promise<{ items: FreeSchedulePostV2[]; horizonEnd: string }> {
  const res = await apiClient.get("/api/planning/free-posts", { params });
  return res.data;
}

export async function getFreePost(id: number): Promise<FreeSchedulePostV2> {
  const res = await apiClient.get(`/api/planning/free-posts/${id}`);
  return res.data;
}

export async function createFreePost(data: FreePostInput): Promise<FreeSchedulePostV2> {
  const res = await apiClient.post("/api/planning/free-posts", data);
  return res.data;
}

export async function updateFreePost(id: number, data: Partial<Omit<FreePostInput, "siteId">>): Promise<FreeSchedulePostV2 & { impact: FreePostImpactV2 }> {
  const res = await apiClient.patch(`/api/planning/free-posts/${id}`, data);
  return res.data;
}

export async function previewFreePost(data: FreePostPreviewInput): Promise<FreePostPreviewV2> {
  const res = await apiClient.post("/api/planning/free-posts/preview", data);
  return res.data;
}

export async function previewFreePostConversion(surgeonPostId: number, effectiveDate: string): Promise<FreePostConversionPreviewV2> {
  const res = await apiClient.get(`/api/planning/surgeon-posts/${surgeonPostId}/convert-to-free-post/preview`, { params: { effectiveDate } });
  return res.data;
}

export async function convertToFreePost(surgeonPostId: number, data: { effectiveDate: string; fingerprint: string; title: string }): Promise<FreeSchedulePostV2> {
  const res = await apiClient.post(`/api/planning/surgeon-posts/${surgeonPostId}/convert-to-free-post`, data);
  return res.data;
}

export async function deactivateFreePost(id: number): Promise<FreeSchedulePostV2 & { impact: FreePostImpactV2 }> {
  const res = await apiClient.post(`/api/planning/free-posts/${id}/deactivate`);
  return res.data;
}

export async function reactivateFreePost(id: number): Promise<FreeSchedulePostV2 & { impact: FreePostImpactV2 }> {
  const res = await apiClient.post(`/api/planning/free-posts/${id}/reactivate`);
  return res.data;
}

export async function getFreePostOccurrences(id: number, params?: { from?: string; to?: string }): Promise<{ items: FreePostOccurrenceV2[] }> {
  const res = await apiClient.get(`/api/planning/free-posts/${id}/occurrences`, { params });
  return res.data;
}

export async function getPreassignmentCandidates(postId: number): Promise<{ dates: PreassignmentDateV2[]; candidates: PreassignmentCandidateV2[] }> {
  return (await apiClient.get(`/api/planning/free-posts/${postId}/preassignment-candidates`)).data;
}

export async function offerPreassignment(postId: number, data: { instrumentistId: number; occurrenceIds: number[] }): Promise<PreassignmentOfferResultV2> {
  return (await apiClient.post(`/api/planning/free-posts/${postId}/preassignment-offers`, data)).data;
}

export async function releasePreassignment(id: number): Promise<void> {
  await apiClient.post(`/api/planning/free-post-preassignments/${id}/release`);
}

export async function withdrawFreePostOccurrence(slotId: number): Promise<FreePostOccurrenceV2> {
  const res = await apiClient.post(`/api/planning/free-post-occurrences/${slotId}/withdraw`);
  return res.data;
}

export async function restoreFreePostOccurrence(slotId: number): Promise<FreePostOccurrenceV2> {
  const res = await apiClient.post(`/api/planning/free-post-occurrences/${slotId}/restore`);
  return res.data;
}

export async function rescheduleFreePostOccurrence(slotId: number, data: { startTime: string; endTime: string }): Promise<FreePostOccurrenceV2> {
  const res = await apiClient.patch(`/api/planning/free-post-occurrences/${slotId}/schedule`, data);
  return res.data;
}

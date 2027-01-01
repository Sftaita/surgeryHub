import * as React from "react";
import {
  Box, Button, Checkbox, Chip, CircularProgress, Dialog, DialogActions, DialogContent, DialogTitle,
  FormControlLabel, IconButton, Stack, Tooltip, Typography,
} from "@mui/material";
import RocketLaunchOutlinedIcon from "@mui/icons-material/RocketLaunchOutlined";
import SearchOutlinedIcon from "@mui/icons-material/SearchOutlined";
import CheckCircleOutlinedIcon from "@mui/icons-material/CheckCircleOutlined";
import ErrorOutlineOutlinedIcon from "@mui/icons-material/ErrorOutlineOutlined";
import SyncOutlinedIcon from "@mui/icons-material/SyncOutlined";
import EventBusyOutlinedIcon from "@mui/icons-material/EventBusyOutlined";
import CalendarTodayOutlinedIcon from "@mui/icons-material/CalendarTodayOutlined";
import ChevronRightOutlinedIcon from "@mui/icons-material/ChevronRightOutlined";
import AddIcon from "@mui/icons-material/Add";
import CheckIcon from "@mui/icons-material/Check";
import EditOutlinedIcon from "@mui/icons-material/EditOutlined";
import ArrowBackOutlinedIcon from "@mui/icons-material/ArrowBackOutlined";
import DeleteOutlineOutlinedIcon from "@mui/icons-material/DeleteOutlineOutlined";
import { useMutation, useQuery, useQueryClient } from "@tanstack/react-query";
import ShieldOutlinedIcon from "@mui/icons-material/ShieldOutlined";

import { fetchSites } from "../../sites/api/sites.api";
import { getSurgeons } from "../../manager-surgeons/api/surgeons.api";
import { fetchAllMissions } from "../../missions/api/missions.api";
import {
  getSiteGroups, getSurgeonPosts, deployPlanningV2,
  applyModifications, cancelAllMissions, resendPlanning, verifyConflicts, extractErrorV2, type ApplyModificationsResult,
  reopenDraft, deletePlanningVersionDraft, confirmDraftScope,
} from "../api/planningV2.api";
import { listPlanningVersions } from "../../planning-manager/api/planning.api";
import type { DraftReopenResponseV2, PlanningLineValues, PreviewLineStatus, PreviewLineV2, RejectedAssignmentV2, VerifyConflictsResponse } from "../api/planningV2.types";
import { usePlanningConstruction } from "../api/usePlanningConstruction";
import {
  confirmChange, discardAdjustment, dropChange, editLine, putBackLine, removeLine, restoreLine,
  type AdditionValues, type LineNames,
} from "../api/constructionAdjustments";
import InfoOutlinedIcon from "@mui/icons-material/InfoOutlined";
import FolderOpenOutlinedIcon from "@mui/icons-material/FolderOpenOutlined";
import {
  buildMonthChipIds, monthIdToYearMonth, yearMonthToMonthId,
  aggregateGenerated, aggregateDeploy, type AggregatedGenerated, type AggregatedDeploy,
  severityOf, filterLines, countBySeverity, type SeverityFilter,
  groupLinesByDayAndSurgeon, formatDayHeader,
  lineKeyV2, getFreedInstrumentists, buildRosterProposals, missionToPreviewLine,
} from "../api/generatePreviewGrouping";
import { useRosterEligibility, useMergedRosterEligibility, type RosterSlot } from "../api/useRosterEligibility";
import { candidateGhostLabel, conflictSentence, eligibilityReasonLabel } from "../api/eligibilityReasons";
import { useToast } from "../../../ui/toast/useToast";
import { SearchableSelect, type SearchableOption } from "../components/SearchableSelect";
import { candidatePickerOptions } from "../components/candidatePickerOptions";
import { NonAffiliatedToggle } from "../components/NonAffiliatedToggle";
import { Inspector, type LineEditability, type NewMissionDraft } from "../components/Inspector";
import { ConstructionInspector } from "../components/ConstructionInspector";
import { PersonAvatar, EmptyAvatar } from "../../../ui/avatar/PersonAvatar";
import { resolveApiAssetUrl } from "../../../api/apiAssetUrl";
import { planningV2Colors, planningV2Radii, planningV2Shadows } from "../theme/tokens";
import { apiClient } from "../../../api/apiClient";
import { invalidateOperationalPlanning } from "../../missions/dispatch/missionDispatch.api";
import { OPERATIONAL_FOCUS_QUERY_OPTIONS } from "../../missions/sync/liveQueryOptions";

type PlanningEditorMode = "generation" | "modification";

// Génération = medical blue (existing brand). Modification = amber — "attention, this is in
// production; your changes only take effect after redeploy" (handoff: MODES-Generation-vs-Modification.md).
const MODIFICATION_ACCENT = { main: "#B5761A", hover: "#7A4E12", bg: "#FBF6E9" };
const GENERATION_ACCENT = { main: planningV2Colors.brand, hover: planningV2Colors.brandHover, bg: planningV2Colors.infoBg };
// CAS D (D-115) — a reopened draft still uses the Génération flow/accent, this is only for
// the "Brouillon" pill/border so it reads as distinct from a fresh, never-generated preview.
const DRAFT_ACCENT = { main: "#8A6420", hover: "#6B4D18", bg: "#FAF5E9" };

const STATUS_TOKENS: Record<PreviewLineStatus, { label: string; fg: string; bg: string; dot: string; icon: React.ReactElement }> = {
  COVERED:   { label: "OK",                   fg: "#2C7D5F", bg: "#EFFAF5", dot: "#5BBE96", icon: <CheckCircleOutlinedIcon sx={{ fontSize: 14 }} /> },
  UNCOVERED: { label: "Mission ouverte",      fg: planningV2Colors.infoFg, bg: planningV2Colors.infoBg, dot: "#7AA0D4", icon: <SyncOutlinedIcon sx={{ fontSize: 14 }} /> },
  MODIFIED:  { label: "Modifié",              fg: "#3B6296", bg: "#EFF4FB", dot: "#7AA0D4", icon: <SyncOutlinedIcon sx={{ fontSize: 14 }} /> },
  CONFLICT:  { label: "Conflit",              fg: "#A8554F", bg: "#FBF2F1", dot: "#D58A84", icon: <ErrorOutlineOutlinedIcon sx={{ fontSize: 14 }} /> },
  SKIPPED:   { label: "Chirurgien absent",    fg: "#8A6420", bg: "#FAF5E9", dot: "#DBAB4E", icon: <EventBusyOutlinedIcon sx={{ fontSize: 14 }} /> },
};

// D-165 — labels of a saved mission's own status once past OPEN/ASSIGNED (mirrors
// App\Enum\MissionStatus::label()), shown next to the coverage badge in Mode Modification.
const MISSION_STATUS_LABELS: Record<string, string> = {
  IN_PROGRESS: "En cours",
  ENCODING_IN_PROGRESS: "Encodage en cours",
  DECLARED: "Déclarée",
  SUBMITTED: "Soumise",
  VALIDATED: "Validée",
  CLOSED: "Clôturée",
};

// D-152 — a CONFLICT line whose instrumentist is incompatible with the surgeon.
const BLOCKED_TOKENS = { ...STATUS_TOKENS.CONFLICT, label: "Bloqué — instrumentiste incompatible" };
// D-198 — taken out of the planning being built, by the manager.
const REMOVED_TOKENS = { ...STATUS_TOKENS.SKIPPED, label: "Retiré", fg: planningV2Colors.textSecondary, bg: "#F1F4F7", dot: "#98A2AE" };
// D-198 — just edited: the server has not said yet whether it is possible.
const CHECKING_TOKENS = { ...REMOVED_TOKENS, label: "Vérification…" };

const FILTER_CHIPS: Array<{ key: SeverityFilter; label: string; dot: string }> = [
  { key: "all", label: "Tout", dot: "#98A2AE" },
  { key: "ok", label: "OK", dot: "#5BBE96" },
  { key: "info", label: "Missions ouvertes", dot: "#7AA0D4" },
  { key: "warn", label: "À surveiller", dot: "#DBAB4E" },
  { key: "crit", label: "Conflits", dot: "#D58A84" },
];

const MONTH_LABELS = [
  "Janvier", "Février", "Mars", "Avril", "Mai", "Juin",
  "Juillet", "Août", "Septembre", "Octobre", "Novembre", "Décembre",
];

/** First and last day of consecutive or separate months (min and max of the date field). */
function monthRange(monthIds: number[]): { min: string; max: string } {
  if (monthIds.length === 0) return { min: "", max: "" };
  const first = monthIdToYearMonth(Math.min(...monthIds));
  const last = monthIdToYearMonth(Math.max(...monthIds));
  const prefix = ({ year, month }: { year: number; month: number }) => `${year}-${String(month).padStart(2, "0")}`;
  return { min: `${prefix(first)}-01`, max: `${prefix(last)}-${String(new Date(last.year, last.month, 0).getDate()).padStart(2, "0")}` };
}

function defaultYearMonth(): { year: number; month: number } {
  const now = new Date();
  return { year: now.getFullYear(), month: now.getMonth() + 1 };
}

// D-101/D-102 — shared reason labels (eligibilityReasons.ts), not duplicated here.
const reasonLabel = eligibilityReasonLabel;

/** `onUnsavedChange` — how many changes would be lost by leaving the screen. */
export function GeneratePlanningTab({ onUnsavedChange }: { onUnsavedChange?: (count: number) => void } = {}) {
  const toast = useToast();
  const queryClient = useQueryClient();
  const { year: defYear, month: defMonth } = defaultYearMonth();

  const monthChipIds = React.useMemo(() => buildMonthChipIds({ year: defYear, month: defMonth }, 6), [defYear, defMonth]);
  const [selectedMonthIds, setSelectedMonthIds] = React.useState<number[]>([monthChipIds[0]]);
  const [targetId, setTargetId] = React.useState<number | null>(null);

  const [generated, setGenerated] = React.useState<AggregatedGenerated | null>(null);
  const [deployed, setDeployed] = React.useState<AggregatedDeploy | null>(null);
  const [genFilter, setGenFilter] = React.useState<SeverityFilter>("all");

  // ── Mode Modification — editing an already-generated/deployed PlanningVersion in place ────
  // Same editor, same state shape as Génération; only the data source, palette and CTAs differ.
  // See handoff `MODES-Generation-vs-Modification.md` and docs/planning-v2-architecture-freeze.md §L
  // ("planning vivant": post-deploy changes mutate Missions directly, never a new generate/deploy cycle).
  const [modificationVersionId, setModificationVersionId] = React.useState<number | null>(null);
  const [modificationLabel, setModificationLabel] = React.useState<string | null>(null);
  const [newLines, setNewLines] = React.useState<PreviewLineV2[]>([]);
  const [isCreatingMission, setIsCreatingMission] = React.useState(false);
  const [modificationApplied, setModificationApplied] = React.useState<ApplyModificationsResult | null>(null);
  const [deleteMonthConfirmOpen, setDeleteMonthConfirmOpen] = React.useState(false);
  // D-090/D-091 — populated when deploy() is blocked by PlanningDraftConflictException
  // (409 DRAFT_CONFLICTS): either an absence was registered after generate() ran
  // (type: 'ABSENCE'), or the surgeon/instrumentist is now double-booked on another
  // active mission, same site or another one (type: 'CROSS_SITE_CONFLICT'). Never
  // silently dropped or auto-resolved — the manager must see exactly which mission/
  // date/person/site is conflicting.
  const [draftConflicts, setDraftConflicts] = React.useState<Array<{
    type?: string; missionId: number; date: string; siteName: string | null;
    surgeonName: string | null; instrumentistName: string | null; reason: string;
    conflictingMissionId?: number; conflictingSiteName?: string | null; conflictingStartAt?: string; conflictingEndAt?: string;
  }> | null>(null);
  // D-196 Révision 1 — the D-091 follow-up waiver is closed: a conflict is resolved by hand
  // (the server answers `waivable: false` and refuses any authorization).
  // D-090 (anomalie fonctionnelle 1) — "Renvoyer le planning par e-mail" à un utilisateur,
  // indépendamment de tout redéploiement. Only offered in Modification mode: that's the
  // only place modificationVersionId is guaranteed to be the currently ACTIVE (published)
  // version — resend must never target a DRAFT.
  const [resendDialogOpen, setResendDialogOpen] = React.useState(false);
  const [resendUserId, setResendUserId] = React.useState<number | "">("");
  // Lot 6 (D-106) — manual "Vérifier les conflits" scan result, shown in its own dialog
  // (never the resend/delete dialogs) so a manager clicking it never confuses a safety-net
  // audit with a generation/deploy action.
  const [verifyResult, setVerifyResult] = React.useState<VerifyConflictsResponse | null>(null);
  const nextDraftIdRef = React.useRef(-1);

  // ── CAS D (D-115) — reopening an already-persisted DRAFT PlanningVersion for further
  // editing. Distinct from Mode Modification: a draft still uses the Génération accent/
  // flow (preview/generated/deployed), its lines come from reopenDraft() (real Missions,
  // overlaid with a fresh SKIPPED/UNCOVERED computation), and further edits are saved onto
  // the SAME version via updateDraft() — never generate() again (409 guard would refuse it).
  const [draftDivergent, setDraftDivergent] = React.useState(false);
  const [deleteDraftTarget, setDeleteDraftTarget] = React.useState<{ id: number; label: string } | null>(null);
  // D-115bis follow-up — a legacy group-scoped draft whose scope was only ever
  // reconstructed from persisted Missions (never captured live at generate() time). Backend
  // refuses (409) every mutating action (save/deploy/ajout) until confirmScopeMutation below
  // succeeds — these two just drive the read-only banner/dialog and the matching frontend
  // disable, they are never themselves the source of truth for the block.
  const [draftScopeSource, setDraftScopeSource] = React.useState<"SNAPSHOT" | "RECONSTRUCTED" | "CONFIRMED" | null>(null);
  const [draftScopeSiteIds, setDraftScopeSiteIds] = React.useState<number[] | null>(null);
  const [confirmScopeSelection, setConfirmScopeSelection] = React.useState<Set<number> | null>(null);
  const mode: PlanningEditorMode = modificationVersionId !== null ? "modification" : "generation";
  const isModification = mode === "modification";
  const accent = isModification ? MODIFICATION_ACCENT : GENERATION_ACCENT;

  // D-198 — « + Ajouter un poste »: the date is prefilled when opened from a day.
  const [adding, setAdding] = React.useState<{ date: string } | null>(null);
  // D-198 — leaving with unsaved changes is confirmed: `proceed` runs once accepted.
  const [discardPrompt, setDiscardPrompt] = React.useState<{ count: number; proceed: () => void } | null>(null);

  // ── Mode Modification: local edits before redeploy ───────────────────────────────────────
  const [editedLines, setEditedLines] = React.useState<Map<string, Partial<PreviewLineV2>>>(new Map());
  const [selectedKeys, setSelectedKeys] = React.useState<Set<string>>(new Set());
  const [bulkInstrumentistId, setBulkInstrumentistId] = React.useState<number | "">("");
  const [selectedLineKey, setSelectedLineKey] = React.useState<string | null>(null);

  const instrumentistsQuery = useQuery({
    queryKey: ["instrumentists-all"],
    queryFn: async () => {
      const r = await apiClient.get("/api/instrumentists", { params: { active: true } });
      return r.data.items as { id: number; displayName: string; profilePicturePath?: string | null }[];
    },
    staleTime: 5 * 60_000,
  });
  const instrumentists = instrumentistsQuery.data ?? [];
  const instrumentistOptions: SearchableOption[] = instrumentists.map((i) => ({
    id: i.id, label: i.displayName, avatarUrl: resolveApiAssetUrl(i.profilePicturePath) ?? null,
  }));

  // Absences/reassignment annotations for the line currently selected in the inspector are
  // computed further below, once `selectedLine` is resolved from effectiveLines.

  const sitesQuery = useQuery({ queryKey: ["sites"], queryFn: fetchSites });
  const groupsQuery = useQuery({ queryKey: ["planning-v2", "site-groups"], queryFn: getSiteGroups });
  const surgeonsQuery = useQuery({ queryKey: ["surgeons-all"], queryFn: () => getSurgeons({ active: true }), staleTime: 5 * 60_000 });
  const surgeonOptions: SearchableOption[] = (surgeonsQuery.data?.items ?? []).map((s) => ({
    id: s.id, label: s.displayName, avatarUrl: resolveApiAssetUrl(s.profilePicturePath) ?? null,
  }));
  const siteOptionsForCreate: SearchableOption[] = (sitesQuery.data ?? []).map((s) => ({ id: s.id, label: s.name }));

  // ── D-198 — the planning being built (preview, then draft): the manager's changes are kept in
  // the hook, evaluated by the server after each edit, and replayed on every recalculation.
  const lineNames = React.useMemo<LineNames>(() => {
    const surgeons = new Map((surgeonsQuery.data?.items ?? []).map((s) => [s.id, s.displayName]));
    const sites = new Map((sitesQuery.data ?? []).map((s) => [s.id, s.name]));
    const people = new Map((instrumentistsQuery.data ?? []).map((i) => [i.id, i.displayName]));
    return { surgeon: (id) => surgeons.get(id), site: (id) => sites.get(id), instrumentist: (id) => people.get(id) };
  }, [surgeonsQuery.data, sitesQuery.data, instrumentistsQuery.data]);
  const construction = usePlanningConstruction(
    lineNames,
    (err) => toast.error(`Vos modifications sont conservées mais n'ont pas pu être vérifiées — ${extractErrorV2(err)}`),
  );
  // CAS D (D-115) — a reopened draft stays in the "generation" flow (preview/generated/
  // deployed), this only flags it for the header badge/actions and the save-vs-generate
  // button swap below.
  const draftVersionId = construction.versionIds?.length === 1 ? construction.versionIds[0] : null;
  const isDraft = draftVersionId !== null;
  const draftScopeNeedsConfirmation = isDraft && draftScopeSource === "RECONSTRUCTED";

  // Mode Modification — loads the real Missions of the month being edited, mapped to the
  // same PreviewLineV2 shape so every render/filter/edit path below stays unchanged.
  // D-125 — the version's OPERATIONAL scope (period + sites: generated missions AND those
  // created manually before/after generation or from an accepted surgeon request), never
  // only its provenance (`planningVersionId`), and every page (the API caps at 100).
  const modificationMissionsQuery = useQuery({
    queryKey: ["planning-v2", "modification-missions", modificationVersionId],
    queryFn: async () => {
      const items = await fetchAllMissions({ planningScopeOf: modificationVersionId! });
      return items.filter((m) => m.status !== "REJECTED").map(missionToPreviewLine);
    },
    enabled: modificationVersionId !== null,
    ...OPERATIONAL_FOCUS_QUERY_OPTIONS,
  });

  // Sites and site-groups share one searchable field — ids are offset for groups so
  // they stay distinguishable without inventing a second id namespace on the wire.
  const GROUP_ID_OFFSET = 1_000_000;
  const targetOptions: SearchableOption[] = React.useMemo(() => {
    const siteOpts = (sitesQuery.data ?? []).map((s) => ({ id: s.id, label: s.name, sub: "Site" }));
    const groupOpts = (groupsQuery.data?.items ?? []).map((g) => ({ id: g.id + GROUP_ID_OFFSET, label: g.name, sub: "Groupe de sites" }));
    return [...siteOpts, ...groupOpts];
  }, [sitesQuery.data, groupsQuery.data]);

  const target = React.useMemo(() => {
    if (targetId === null) return null;
    if (targetId >= GROUP_ID_OFFSET) return { siteId: null as number | null, siteGroupId: targetId - GROUP_ID_OFFSET };
    return { siteId: targetId, siteGroupId: null as number | null };
  }, [targetId]);

  const activePostsQuery = useQuery({
    queryKey: ["planning-v2", "active-posts-count", targetId],
    queryFn: () => getSurgeonPosts({
      siteId: target?.siteId ?? undefined,
      siteGroupId: target?.siteGroupId ?? undefined,
      active: true,
    }),
    enabled: !!target,
  });
  const activePostsCount = activePostsQuery.data?.items.length ?? 0;

  const historyQuery = useQuery({
    queryKey: ["planning-v2", "versions-history", targetId],
    queryFn: () => listPlanningVersions({ limit: 10, siteId: targetId !== null && targetId < GROUP_ID_OFFSET ? targetId : undefined }),
    enabled: !construction.isOpen && !generated,
  });

  // D-156 lot 1 — the month ↔ ACTIVE/DRAFT version match below must never depend on the
  // 10-row history list: for a site group (no siteId filter) or a busy site, an ACTIVE
  // version could drop out of it and its month could no longer be opened in Modification
  // mode although its missions are live everywhere else.
  const scopeVersionsQuery = useQuery({
    queryKey: ["planning-v2", "versions-history", targetId, "scope-match"],
    queryFn: async () => {
      const siteId = targetId !== null && targetId < GROUP_ID_OFFSET ? targetId : undefined;
      const [active, draft] = await Promise.all([
        listPlanningVersions({ limit: 100, status: "ACTIVE", siteId }),
        listPlanningVersions({ limit: 100, status: "DRAFT", siteId }),
      ]);
      return [...active.items, ...draft.items];
    },
    enabled: !construction.isOpen && !generated,
  });

  function toggleMonth(id: number) {
    setSelectedMonthIds((prev) => (prev.includes(id) ? prev.filter((m) => m !== id) : [...prev, id]));
  }

  function enterModification(version: { id: number; periodStart: string; site?: { name: string } | null }) {
    resetGen();
    setNewLines([]);
    setIsCreatingMission(false);
    setModificationApplied(null);
    const d = new Date(version.periodStart);
    setModificationLabel(`${MONTH_LABELS[d.getMonth()]} ${d.getFullYear()} · ${version.site?.name ?? "Tous sites"}`);
    setModificationVersionId(version.id);
  }

  function exitModification() {
    setModificationVersionId(null);
    setModificationLabel(null);
    setEditedLines(new Map());
    setSelectedKeys(new Set());
    setSelectedLineKey(null);
    setNewLines([]);
    setIsCreatingMission(false);
    setModificationApplied(null);
  }

  // ── CAS D (D-115) — reopen an already-persisted draft ───────────────────────

  /** Runs `proceed` at once, or after confirmation when it would lose unsaved changes. */
  function confirmDiscard(count: number, proceed: () => void) {
    if (count === 0) proceed();
    else setDiscardPrompt({ count, proceed });
  }

  function exitDraft() {
    confirmDiscard(construction.pendingCount, resetGen);
  }

  /** What the header says about the draft on screen. */
  function showDraftVersion(data: DraftReopenResponseV2) {
    setDraftDivergent(data.divergent);
    setDraftScopeSource(data.version.scopeSource);
    setDraftScopeSiteIds(data.version.scopeSiteIds);
  }

  const openDraftMutation = useMutation({
    mutationFn: (versionId: number) => reopenDraft(versionId),
    onSuccess: (data) => {
      // A draft reopen always supersedes whatever the screen was showing before —
      // Modification mode, a fresh unsaved preview, all of it.
      exitModification();
      resetGen();
      const d = new Date(data.version.periodStart);
      const monthId = yearMonthToMonthId({ year: d.getFullYear(), month: d.getMonth() + 1 });
      // D-115bis — a group-scoped draft's selector entry is offset the same way the
      // options list itself builds group ids (see targetOptions above).
      const { siteId, siteGroupId } = data.version;
      const openedTargetId = siteId ?? (siteGroupId != null ? siteGroupId + GROUP_ID_OFFSET : 0);
      construction.openDraft(data, { targetId: openedTargetId, siteId, siteGroupId: siteId === null ? siteGroupId : null }, monthId);
      setSelectedMonthIds([monthId]);
      if (openedTargetId !== 0) setTargetId(openedTargetId);
      showDraftVersion(data);
      if (data.divergent) {
        toast.warning("Le modèle de planning (postes, absences…) a changé depuis la création de ce brouillon — les lignes ci-dessous reflètent l'état actuel, vos affectations déjà enregistrées sont conservées.");
      }
    },
    onError: (err) => toast.error(extractErrorV2(err)),
  });

  // Recette D-156 (A9) — once missions are generated or saved, the editor shows the persisted
  // draft itself, so that a later edit is saved onto it — never kept only locally while deploy()
  // publishes the draft without it. The hook reloads it; `generated` is the deploy step.
  function onDraftsWritten({ drafts, reloaded }: { drafts: DraftReopenResponseV2[]; reloaded: boolean }) {
    // The drafts' missions just changed: availabilities computed against the old ones are stale.
    void queryClient.invalidateQueries({ queryKey: ["planning-v2", "roster-eligibility"] });
    setSelectedKeys(new Set());
    if (drafts.length === 1) showDraftVersion(drafts[0]);
    if (!reloaded) {
      toast.warning("Brouillon enregistré, mais l'affichage n'a pas pu être rechargé — ouvrez le brouillon avant toute nouvelle modification.");
    }
  }

  // D-101 — never silent: the backend refused to keep an ABSENT/SCHEDULE_CONFLICT/
  // INACTIVE/NO_SITE_MEMBERSHIP candidate on a line, and left it UNCOVERED instead.
  function warnRejections(rejections: RejectedAssignmentV2[]) {
    if (rejections.length === 0) return;
    const detail = rejections
      .map((r) => `${r.requestedInstrumentistName} — ${r.date ?? "date inconnue"} (${r.reasons.map(reasonLabel).join(", ")})`)
      .join(" · ");
    toast.warning(`${rejections.length} affectation(s) refusée(s) et laissée(s) non couverte(s) : ${detail}`);
  }

  /** D-198 — nothing was saved: the changes stay, the planning is recomputed with the reasons. */
  function onSaveRefused(err: any) {
    if (err?.response?.data?.error?.code === "PLANNING_ADJUSTMENTS_INVALID") {
      const first = err.response.data.error.lines?.[0]?.lineKey;
      if (first) setSelectedLineKey(first);
      void construction.refresh();
    }
    toast.error(extractErrorV2(err));
  }

  const saveDraftMutation = useMutation({
    mutationFn: () => construction.save(),
    onSuccess: (saved) => {
      const { result } = saved;
      toast.success(`Brouillon enregistré — ${result.created} créée(s), ${result.updated} mise(s) à jour, ${result.removed} retirée(s)`);
      setGenerated(aggregateGenerated(saved.versions));
      onDraftsWritten(saved);
      warnRejections(result.rejectedAssignments);
    },
    onError: onSaveRefused,
  });

  const deleteDraftMutation = useMutation({
    mutationFn: (versionId: number) => deletePlanningVersionDraft(versionId),
    onSuccess: (_data, versionId) => {
      toast.success("Brouillon supprimé — ce mois est de nouveau générable.");
      setDeleteDraftTarget(null);
      if (draftVersionId === versionId) {
        resetGen();
      }
      queryClient.invalidateQueries({ queryKey: ["planning-v2", "versions-history"] });
    },
    onError: (err) => {
      setDeleteDraftTarget(null);
      toast.error(extractErrorV2(err));
    },
  });

  // D-115bis follow-up — a manager's explicit review of a RECONSTRUCTED draft's scope.
  // Backend is the actual source of truth (update()/deploy() refuse a RECONSTRUCTED draft
  // regardless of what this screen shows) — draftScopeSource/draftScopeSiteIds here only
  // drive the banner/disable and are refreshed from this mutation's own response, never
  // assumed correct ahead of it.
  const confirmScopeMutation = useMutation({
    mutationFn: () => confirmDraftScope(draftVersionId!, Array.from(confirmScopeSelection ?? [])),
    onSuccess: (version) => {
      toast.success("Périmètre confirmé — le brouillon peut maintenant être modifié et déployé.");
      setDraftScopeSource(version.scopeSource);
      setDraftScopeSiteIds(version.scopeSiteIds);
      setConfirmScopeSelection(null);
    },
    onError: (err) => toast.error(extractErrorV2(err)),
  });

  const previewMutation = useMutation({
    // D-198 — same months, same site: a recalculation, every change is replayed on fresh data.
    mutationFn: async () => {
      const recalculation = construction.covers(targetId, selectedMonthIds);
      await construction.preview({ targetId: targetId!, ...target! }, selectedMonthIds);
      return recalculation;
    },
    onSuccess: (recalculation) => {
      if (recalculation) return;
      setSelectedKeys(new Set());
      setSelectedLineKey(null);
      setAdding(null);
      setGenerated(null);
      setDeployed(null);
      setGenFilter("all");
    },
    onError: (err) => toast.error(extractErrorV2(err)),
  });

  const generateMutation = useMutation({
    mutationFn: () => construction.generate(),
    onSuccess: (written) => {
      const data = aggregateGenerated(written.versions);
      setGenerated(data);
      toast.success(`Brouillon créé — ${data.created} mission(s) créée(s)`);
      onDraftsWritten(written);
      warnRejections(data.versions.flatMap((v) => v.rejectedAssignments ?? []));
    },
    onError: (err: any) => {
      if (err?.response?.status === 409 && err?.response?.data?.code === "PREVIEW_EXPIRED") {
        toast.warning("Le planning a changé depuis la prévisualisation : il vient d'être recalculé et vos modifications sont conservées. Vérifiez-le, puis relancez la génération.");
        // The operation lasts until the recalculation is done: a new attempt at once would be refused again.
        return construction.refresh(true);
      }
      onSaveRefused(err);
    },
  });

  const deployMutation = useMutation({
    mutationFn: async () => {
      // A9 — deploy() publishes the persisted draft only: never with local edits pending.
      if (pendingDraftEdits > 0) {
        throw new Error("Des modifications ne sont pas encore enregistrées dans le brouillon : enregistrez-les ou réinitialisez-les avant de déployer.");
      }
      const results = [];
      for (const v of generated!.versions) {
        results.push(await deployPlanningV2(v.versionId));
      }
      return aggregateDeploy(results);
    },
    onSuccess: (data) => {
      toast.success(`Planning déployé — ${data.missionCount} mission(s) publiée(s)`);
      setDeployed(data);
      // D-156 lot 1 — deployed missions must show up in Missions, the published planning,
      // personal plannings and dashboards right away.
      void invalidateOperationalPlanning(queryClient);
    },
    onError: (err: any) => {
      if (err?.response?.status === 409 && err?.response?.data?.code === "MULTI_ROOM_CONFIRMATION_REQUIRED") {
        const groups: Array<{ date: string; instrumentistName: string | null; surgeonName: string | null; slots: string[] }> = err.response.data.groups ?? [];
        toast.error(`Déploiement bloqué — ${groups.length} affectation(s) multi-salles à confirmer : ${groups
          .map((g) => `${g.date} · ${g.instrumentistName ?? "—"} · ${g.surgeonName ?? "—"} (${g.slots.join(", ")})`).join(" ; ")}`);
        return;
      }
      if (err?.response?.status === 409 && err?.response?.data?.code === "DRAFT_CONFLICTS") {
        setDraftConflicts(err.response.data.conflicts ?? []);
        toast.error(`Déploiement bloqué — ${(err.response.data.conflicts ?? []).length} conflit(s) à résoudre`);
        return;
      }
      toast.error(extractErrorV2(err));
    },
  });


  // D-196 Révision 3 — which editor line the server refused (error.line), see displayLines.
  const [rejectedLineKey, setRejectedLineKey] = React.useState<string | null>(null);
  // Any new edit of the planning clears the flag: the next "apply" decides again.
  React.useEffect(() => {
    setRejectedLineKey(null);
  }, [editedLines]);

  const applyModsMutation = useMutation({
    mutationFn: () => applyModifications(modificationVersionId!, effectiveLines),
    onSuccess: async (result) => {
      // D-090 — functionalChanges/usersNotified are diff-derived (planning-visible changes
      // only), never the raw created+updated+cancelled+released mutation count: that count
      // used to include every mission whose schedule spuriously compared as "changed" (D-089
      // timezone bug) or that the frontend re-sent unedited — neither is what the manager
      // means by "how many things did I just change".
      toast.success(
        result.functionalChanges > 0
          ? `Planning mis à jour — ${result.functionalChanges} changement(s), ${result.usersNotified} personne(s) prévenue(s)`
          : "Aucun changement à appliquer",
      );
      setModificationApplied(result);
      setRejectedLineKey(null);
      setEditedLines(new Map());
      setNewLines([]);
      setSelectedLineKey(null);
      setIsCreatingMission(false);
      // D-165 — every screen showing these missions or their availability: the eligibility
      // rosters (cached per slot — a stale one kept reporting the old conflict after a
      // successful save), the published planning, mission lists and alerts (D-156 lot 1:
      // the operational planning views share one invalidation).
      queryClient.invalidateQueries({ queryKey: ["planning-v2", "roster-eligibility"] });
      queryClient.invalidateQueries({ queryKey: ["planning-v2", "alerts"] });
      void invalidateOperationalPlanning(queryClient);
      // The mutation itself is already confirmed applied server-side above — but the list
      // still shows what was on screen *before* the redeploy until this refetch lands. If it
      // fails (session expired between the two requests, network blip…), that stale view
      // would otherwise look identical to "nothing was saved" — surface it explicitly rather
      // than leaving the user staring at pre-edit data with no explanation.
      const refreshed = await modificationMissionsQuery.refetch();
      if (refreshed.isError) {
        toast.error("Les changements sont enregistrés, mais l'affichage n'a pas pu être actualisé — rechargez la page.");
      }
    },
    onError: (err: any) => {
      // CAS C (D-116) — this session's version was archived by a concurrent redeploy for
      // the same site/month. Nothing was silently written to a stale/invisible version:
      // the backend refused up front. Exit back to the fresh list rather than let the
      // manager keep editing a version that no longer exists as "the" published planning.
      if (err?.response?.status === 409 && err?.response?.data?.error?.code === "PLANNING_VERSION_NOT_ACTIVE") {
        toast.error("Ce planning a été republié entre-temps par quelqu'un d'autre — rien n'a été enregistré. Rouvrez-le pour reprendre vos modifications sur la version actuelle.");
        exitModification();
        queryClient.invalidateQueries({ queryKey: ["planning-v2", "versions-history"] });
        return;
      }
      // D-196 Révision 3 — the server names the refused line (and the engagement in
      // conflict, already in its message): flag that line, select it in the inspector.
      const refused = err?.response?.data?.error?.line as
        | { existingMissionId: number | null; date: string | null; startTime: string | null; endTime: string | null; surgeonId: number | null }
        | undefined;
      if (refused) {
        const match = effectiveLines.find((l) => refused.existingMissionId != null
          ? l.existingMissionId === refused.existingMissionId
          : l.existingMissionId == null && l.date === refused.date && l.startTime === refused.startTime && l.endTime === refused.endTime && l.surgeonId === refused.surgeonId);
        if (match) {
          setRejectedLineKey(lineKeyV2(match));
          setSelectedLineKey(lineKeyV2(match));
        }
      }
      toast.error(extractErrorV2(err));
    },
  });

  const resendMutation = useMutation({
    mutationFn: () => resendPlanning(modificationVersionId!, resendUserId as number),
    onSuccess: (result) => {
      toast.success(`Planning renvoyé à ${result.email} (${result.missionCount} mission(s))`);
      setResendDialogOpen(false);
      setResendUserId("");
    },
    onError: (err) => toast.error(extractErrorV2(err)),
  });

  const cancelAllMutation = useMutation({
    mutationFn: () => cancelAllMissions(modificationVersionId!),
    onSuccess: (result) => {
      setDeleteMonthConfirmOpen(false);
      toast.success(result.cancelled > 0 ? `${result.cancelled} mission(s) annulée(s) — mois supprimé` : "Rien à annuler, ce mois était déjà vide");
      exitModification();
      void invalidateOperationalPlanning(queryClient);
    },
    onError: (err) => {
      setDeleteMonthConfirmOpen(false);
      toast.error(extractErrorV2(err));
    },
  });

  // Lot 6 (D-106) — never a regeneration: re-audits the already-ACTIVE version's current
  // state and applies the same corrections the automatic pipelines would have. Query
  // invalidation covers everything the scan could have changed: alerts (badge + tab list),
  // and the modification-mode mission list (a mission's own status/instrumentist can change).
  const verifyConflictsMutation = useMutation({
    mutationFn: () => verifyConflicts(modificationVersionId!),
    onSuccess: async (result) => {
      setVerifyResult(result);
      void invalidateOperationalPlanning(queryClient);
      const refreshed = await modificationMissionsQuery.refetch();
      if (refreshed.isError) {
        toast.error("La vérification est terminée, mais l'affichage n'a pas pu être actualisé — rechargez la page.");
      }
    },
    onError: (err) => toast.error(extractErrorV2(err)),
  });

  function resetGen() {
    construction.clear();
    setGenerated(null);
    setDeployed(null);
    setGenFilter("all");
    setEditedLines(new Map());
    setSelectedKeys(new Set());
    setSelectedLineKey(null);
    setAdding(null);
    setDraftDivergent(false);
    setDraftScopeSource(null);
    setDraftScopeSiteIds(null);
    setConfirmScopeSelection(null);
  }

  // The planning being built comes from the server with the manager's changes already in it;
  // Modification sources the real Missions of the PlanningVersion being edited, plus any
  // not-yet-applied local creations.
  const lines: PreviewLineV2[] = isModification ? [...(modificationMissionsQuery.data ?? []), ...newLines] : construction.lines;

  // Merge local edits (reassignment, schedule, cancel, release) over the base lines for display and submit.
  const effectiveLines = React.useMemo<PreviewLineV2[]>(
    () => lines.map((line) => {
      const patch = editedLines.get(lineKeyV2(line));
      return patch ? { ...line, ...patch } : line;
    }),
    [lines, editedLines],
  );

  // D-196 Révision 3 — the line the server refused at the last "apply" (Mode Modification),
  // identified by the server itself (error.line): shown as a conflict until it is edited.
  // Display only — the lines sent to the server keep their own status.
  const displayLines = React.useMemo<PreviewLineV2[]>(
    () => rejectedLineKey === null ? effectiveLines : effectiveLines.map((l) => (lineKeyV2(l) === rejectedLineKey ? { ...l, status: "CONFLICT" as const } : l)),
    [effectiveLines, rejectedLineKey],
  );
  const filteredLines = filterLines(displayLines, genFilter);
  const dayGroups = groupLinesByDayAndSurgeon(filteredLines);
  const severityCounts = countBySeverity(displayLines);
  const dirtyCount = isModification ? editedLines.size : construction.pendingCount;
  const unsavedCount = isModification ? dirtyCount + newLines.length : construction.pendingCount;
  React.useEffect(() => { onUnsavedChange?.(unsavedCount); }, [onUnsavedChange, unsavedCount]);
  React.useEffect(() => () => onUnsavedChange?.(0), [onUnsavedChange]);
  const baseByKey = React.useMemo(() => new Map(lines.map((l) => [lineKeyV2(l), l])), [lines]);

  // D-165 — what the backend lets the manager change on a saved mission in Mode
  // Modification, read from its `allowedActions` (never derived from its status here):
  // `reschedule` → times (also while IN_PROGRESS), `cancel` → instrumentist and
  // cancellation (OPEN/ASSIGNED only). Preview/new lines are fully editable.
  function editabilityOf(line: PreviewLineV2): LineEditability {
    if (!isModification || line.existingMissionId == null || !line.existingMissionActions) {
      return { schedule: true, instrumentist: true, cancel: true };
    }
    const actions = line.existingMissionActions;
    const open = actions.includes("cancel");
    return { schedule: actions.includes("reschedule"), instrumentist: open, cancel: open };
  }
  // A9 — edits made once the missions exist (draft generated or reopened) that are not yet
  // saved onto the draft: deploy() would publish the draft without them.
  const pendingDraftEdits = generated && !isModification ? construction.pendingCount : 0;
  // D-156 — multi-room groups proposed by the posts and still to confirm (server state of the
  // draft, minus what the manager has just confirmed or reassigned locally). Deploy is also
  // refused server-side (409 MULTI_ROOM_CONFIRMATION_REQUIRED); this only explains it upfront.
  const pendingMultiRoomGroups = isModification ? 0 : new Set(effectiveLines.filter(multiRoomPending).map((l) => l.multiRoomGroupKey)).size;
  const deployBlockedByMultiRoom = !!generated && construction.versionIds !== null && pendingDraftEdits === 0 && pendingMultiRoomGroups > 0;
  // D-198 — the selectors moved since the preview: what is on screen is no longer what is selected.
  const selectionMoved = !isModification && construction.isOpen && !construction.covers(targetId, selectedMonthIds);
  // Editing stays possible while the server works (what is entered meanwhile is kept); a second
  // operation on the same planning, or leaving it, waits for the first one.
  const constructionBusy = previewMutation.isPending || generateMutation.isPending || saveDraftMutation.isPending || deployMutation.isPending;
  // While it is being published, the draft is read-only: an edit made then could no longer be saved.
  const constructionLocked = draftScopeNeedsConfirmation || deployMutation.isPending;
  const saveBlocked = constructionBusy || construction.isChecking || construction.unresolved.length > 0;

  // `isPending` only disables the buttons at the next render: a double click would still send the
  // operation twice, and the second answer would turn a saved addition into a pending removal.
  const operationRunning = React.useRef(false);
  function runOnce(mutation: { mutateAsync: () => Promise<unknown> }) {
    if (operationRunning.current) return;
    operationRunning.current = true;
    // Failures are already reported by the mutation's own onError.
    mutation.mutateAsync().catch(() => undefined).finally(() => { operationRunning.current = false; });
  }

  // ── Line edit helpers ──────────────────────────────────────────────────────

  /** D-198 — the lines behind a selection, that can still be changed. */
  function selectedLines(): PreviewLineV2[] {
    return effectiveLines.filter((l) => selectedKeys.has(lineKeyV2(l)) && l.status !== "SKIPPED");
  }

  function handleEditLine(key: string, patch: Partial<PreviewLineV2>) {
    setEditedLines((prev) => {
      const next = new Map(prev);
      next.set(key, { ...(next.get(key) ?? {}), ...patch });
      return next;
    });
  }

  function handleResetLine(key: string) {
    setEditedLines((prev) => {
      const next = new Map(prev);
      next.delete(key);
      return next;
    });
  }

  function handleInstrumentistChange(line: PreviewLineV2, newId: number | null) {
    const key = lineKeyV2(line);
    if (newId === null) {
      // Chirurgien absent (SKIPPED): there is no post to cover, so removing the instrumentist
      // must never reopen this line to the pool (UNCOVERED) — it stays SKIPPED. Only a line that
      // was genuinely covered goes back to UNCOVERED when its instrumentist is removed.
      handleEditLine(key, {
        instrumentistId: null,
        instrumentistName: null,
        blockedReason: null,
        status: line.status === "SKIPPED" ? "SKIPPED" : "UNCOVERED",
      });
    } else {
      const inst = instrumentists.find((i) => i.id === newId);
      handleEditLine(key, {
        instrumentistId: newId,
        instrumentistName: inst?.displayName ?? null,
        blockedReason: null,
        status: line.status === "SKIPPED" ? "UNCOVERED" : (line.status === "UNCOVERED" || line.status === "CONFLICT" ? "COVERED" : line.status),
      });
      // D-165 — never touch another line here: a real overlap is reported by the backend
      // roster (who, when, saved or proposed) and, on save, by the backend itself; a
      // same-day but successive slot (07:45–14:00 then 14:45–18:00) is not a conflict.
    }
  }

  function toggleSelected(key: string) {
    setSelectedKeys((prev) => {
      const next = new Set(prev);
      next.has(key) ? next.delete(key) : next.add(key);
      return next;
    });
  }

  function handleBulkAssign() {
    if (bulkInstrumentistId === "") return;
    const inst = instrumentists.find((i) => i.id === bulkInstrumentistId);
    if (!inst) return;
    if (!isModification) {
      construction.change(selectedLines(), (map, l) => editLine(map, l, { instrumentistId: inst.id }));
      setSelectedKeys(new Set());
      setBulkInstrumentistId("");
      return;
    }
    setEditedLines((prev) => {
      const next = new Map(prev);
      for (const key of selectedKeys) {
        const line = effectiveLines.find((l) => lineKeyV2(l) === key);
        if (!line || line.status === "SKIPPED" || !editabilityOf(line).instrumentist) continue;
        next.set(key, {
          ...(next.get(key) ?? {}),
          instrumentistId: inst.id,
          instrumentistName: inst.displayName,
          blockedReason: null,
          status: line.status === "UNCOVERED" || line.status === "CONFLICT" ? "COVERED" : line.status,
        });
      }
      return next;
    });
    setSelectedKeys(new Set());
    setBulkInstrumentistId("");
  }

  // ── D-156 — targeted confirmation of the multi-room assignments proposed by the posts ──
  // The server computes the groups (multiRoomGroupKey) and their state; the editor only
  // records "confirmed this exact group", saved with the draft and
  // checked again by deploy() — a group whose composition or times changed no longer matches.

  /** Still to confirm: proposed by the posts, not confirmed in the draft nor locally. */
  function multiRoomPending(line: PreviewLineV2): boolean {
    return line.multiRoomConfirmation === "REQUIRED" && !multiRoomConfirmedHere(line);
  }

  /** Confirmed in the editor, maybe not saved yet. */
  function multiRoomConfirmedHere(line: PreviewLineV2): boolean {
    return !!line.multiRoomGroupKey && construction.isConfirmed(line.multiRoomGroupKey);
  }

  /** Applies "confirm the common assignment" to every group touched by the selection (several dates at once). */
  function handleBulkConfirmMultiRoom() {
    const keys = effectiveLines
      .filter((l) => selectedKeys.has(lineKeyV2(l)) && multiRoomPending(l))
      .map((l) => l.multiRoomGroupKey!);
    construction.confirmMultiRoom([...new Set(keys)]);
    setSelectedKeys(new Set());
  }

  /** "Laisser à pourvoir" for the selection — the post keeps its usual instrumentist. */
  function handleBulkLeaveOpen() {
    if (!isModification) {
      construction.change(selectedLines(), (map, l) => editLine(map, l, { instrumentistId: null }));
      setSelectedKeys(new Set());
      return;
    }
    setEditedLines((prev) => {
      const next = new Map(prev);
      for (const key of selectedKeys) {
        const line = effectiveLines.find((l) => lineKeyV2(l) === key);
        if (!line || line.status === "SKIPPED") continue;
        next.set(key, { ...(next.get(key) ?? {}), instrumentistId: null, instrumentistName: null, status: "UNCOVERED" });
      }
      return next;
    });
    setSelectedKeys(new Set());
  }

  function handleBulkSkip() {
    if (!isModification) {
      construction.change(selectedLines(), removeLine);
      setSelectedKeys(new Set());
      return;
    }
    setEditedLines((prev) => {
      const next = new Map(prev);
      for (const key of selectedKeys) {
        const line = effectiveLines.find((l) => lineKeyV2(l) === key);
        if (line && !editabilityOf(line).cancel) continue;
        // Clear the instrumentist together with the status — a SKIPPED line must never keep
        // showing a stale name/avatar as if still assigned (matches handleInstrumentistChange).
        next.set(key, { ...(next.get(key) ?? {}), status: "SKIPPED" as PreviewLineStatus, instrumentistId: null, instrumentistName: null, blockedReason: null });
      }
      return next;
    });
    setSelectedKeys(new Set());
  }

  // ── Schedule / cancel / release / create — Inspector actions ─────────────────────────────

  function handleScheduleChange(line: PreviewLineV2, patch: { startTime?: string; endTime?: string }) {
    handleEditLine(lineKeyV2(line), patch);
  }

  function handleCancelMission(line: PreviewLineV2) {
    // A line just drafted in this Modification session (existingMissionId null, staged in
    // newLines — never persisted) has nothing to "cancel" server-side: remove it outright
    // instead of marking it SKIPPED, which would still submit it to apply-modifications as
    // a brand-new mission (createFromLine() branches only on existingMissionId, not status).
    const key = lineKeyV2(line);
    if (newLines.some((l) => lineKeyV2(l) === key)) {
      setNewLines((prev) => prev.filter((l) => lineKeyV2(l) !== key));
      setEditedLines((prev) => {
        if (!prev.has(key)) return prev;
        const next = new Map(prev);
        next.delete(key);
        return next;
      });
      setSelectedLineKey((prev) => (prev === key ? null : prev));
      return;
    }
    // Clear the instrumentist together with the status — see handleBulkSkip() for why.
    handleEditLine(key, { status: "SKIPPED", instrumentistId: null, instrumentistName: null, blockedReason: null });
  }

  function handleReleaseMission(line: PreviewLineV2) {
    handleInstrumentistChange(line, null);
  }

  function handleStartCreate() {
    setSelectedLineKey(null);
    setIsCreatingMission(true);
  }

  function handleCancelCreate() {
    setIsCreatingMission(false);
  }

  function handleSubmitCreate(draft: NewMissionDraft) {
    const surgeon = surgeonsQuery.data?.items.find((s) => s.id === draft.surgeonId);
    const site = sitesQuery.data?.find((s) => s.id === draft.siteId);
    const instrumentist = draft.instrumentistId !== null ? instrumentists.find((i) => i.id === draft.instrumentistId) : undefined;
    const draftId = nextDraftIdRef.current--;
    const newLine: PreviewLineV2 = {
      date: draft.date,
      postId: draftId,
      surgeonId: draft.surgeonId ?? 0,
      surgeonName: surgeon?.displayName ?? "—",
      missionType: draft.missionType,
      startTime: draft.startTime,
      endTime: draft.endTime,
      siteId: draft.siteId,
      siteName: site?.name ?? null,
      instrumentistId: draft.instrumentistId,
      instrumentistName: instrumentist?.displayName ?? null,
      status: draft.instrumentistId !== null ? "COVERED" : "UNCOVERED",
      existingMissionId: null,
      existingInstrumentistId: null,
      existingInstrumentistName: null,
      freedFrom: false,
    };
    setNewLines((prev) => [...prev, newLine]);
    setIsCreatingMission(false);
    setSelectedLineKey(lineKeyV2(newLine));
  }

  function openAddition(date: string) {
    setSelectedLineKey(null);
    setAdding({ date });
  }

  /** D-198 — a one-off post of the planning being built: shown at once, evaluated by the server. */
  function handleAdd(values: AdditionValues) {
    setAdding(null);
    setGenFilter("all");
    setSelectedLineKey(construction.add(values));
  }

  const selectedLine = selectedLineKey ? effectiveLines.find((l) => lineKeyV2(l) === selectedLineKey) ?? null : null;

  // D-102 — eligibility-aware roster for the line currently selected in the inspector,
  // scoped to its exact slot (site/date/times). Backend is the sole source of truth for
  // ABSENT/SCHEDULE_CONFLICT/INACTIVE/NO_SITE_MEMBERSHIP — never recomputed client-side.
  // PLANNING_MODIFICATION in Mode Modification, STRICT_ASSIGNMENT in Génération — both block
  // SCHEDULE_CONFLICT since D-196 Révision 1 (revises D-091).
  // D-165 — the editor's other unsaved lines of that day go with the request, so the
  // backend's SCHEDULE_CONFLICT reflects the day being composed (and says whether the
  // conflict is with a saved mission or a proposed line) — never decided client-side.
  const editedKeys = React.useMemo(
    () => (isModification ? new Set(editedLines.keys()) : construction.adjustedKeys),
    [isModification, editedLines, construction.adjustedKeys],
  );
  // Hours being typed (end before start): the server would only answer 400.
  const selectedLineSlot: RosterSlot | null = selectedLine && selectedLine.startTime < selectedLine.endTime
    ? {
        siteId: selectedLine.siteId,
        date: selectedLine.date,
        startTime: selectedLine.startTime,
        endTime: selectedLine.endTime,
        excludeMissionId: selectedLine.existingMissionId,
        surgeonId: selectedLine.surgeonId,
        missionType: selectedLine.missionType,
        proposals: buildRosterProposals(effectiveLines, selectedLine, editedKeys),
      }
    : null;
  const selectedLineRosterQuery = useRosterEligibility(
    selectedLineSlot,
    isModification ? "PLANNING_MODIFICATION" : "STRICT_ASSIGNMENT",
  );

  // D-196 — the pickers show the site's affiliated instrumentists (server pickerGroup);
  // the non-affiliated ones only on request, greyed and never selectable.
  const [showNonAffiliated, setShowNonAffiliated] = React.useState(false);

  // Per-option annotations scoped to the line currently selected — the backend roster
  // reflects that exact slot for ABSENT/SCHEDULE_CONFLICT (saved missions AND, D-165, the
  // editor's proposed lines)/INACTIVE/NO_SITE_MEMBERSHIP. D-196: a conflict blocks under every
  // policy (the server's `selectable`), Mode Modification included.
  const selectedPicker = React.useMemo(() => {
    if (!selectedLine || !selectedLineRosterQuery.data) return null;
    return candidatePickerOptions(selectedLineRosterQuery.data.candidates, showNonAffiliated, selectedLine.instrumentistId, (c): SearchableOption => {
      const base = instrumentistOptions.find((o) => o.id === c.id);
      return c.selectable
        ? { id: c.id, label: c.name, avatarUrl: base?.avatarUrl, badge: candidateGhostLabel(c) ?? undefined }
        : { id: c.id, label: c.name, avatarUrl: base?.avatarUrl, disabled: true, badge: candidateGhostLabel(c) ?? undefined };
    });
  }, [instrumentistOptions, selectedLine, selectedLineRosterQuery.data, showNonAffiliated]);
  const instrumentistOptionsForSelected: SearchableOption[] = React.useMemo(() => {
    if (!selectedLine) return instrumentistOptions;
    // D-152 — until the backend roster for this slot is known, nobody is selectable: a
    // blocked (or otherwise ineligible) person must never be picked unchecked.
    if (!selectedLineRosterQuery.data) {
      return instrumentistOptions.map((o) => ({ ...o, disabled: true, badge: "Vérification de l'éligibilité…" }));
    }
    return selectedPicker?.options ?? [];
  }, [instrumentistOptions, selectedLine, selectedLineRosterQuery.data, selectedPicker]);

  // D-165 — why the line's CURRENT instrumentist is in conflict, in full ("X est déjà
  // affectée au Dr Y de 07:45 à 18:00 — planning publié."), straight from the roster.
  const selectedConflictMessage = React.useMemo(() => {
    if (!selectedLine || selectedLine.instrumentistId === null) return null;
    const current = selectedLineRosterQuery.data?.candidates.find((c) => c.id === selectedLine.instrumentistId);
    return current ? conflictSentence(current) : null;
  }, [selectedLine, selectedLineRosterQuery.data]);

  // D-152 — only freed instrumentists the backend roster accepts for this line (never one
  // blocked by its surgeon, never before the roster is known).
  const selectableForSelected = new Set(
    (selectedLineRosterQuery.data?.candidates ?? []).filter((c) => c.selectable).map((c) => c.id),
  );
  const freedForSelected = selectedLine
    ? getFreedInstrumentists(effectiveLines, selectedLine).filter((f) => selectableForSelected.has(f.id))
    : [];

  // D-102 — bulk-assign bar: eligibility merged across every selected line's own slot
  // (conservative — a candidate must be selectable for all of them to appear selectable).
  const bulkSlots: RosterSlot[] = React.useMemo(
    () => [...selectedKeys]
      .map((key) => effectiveLines.find((l) => lineKeyV2(l) === key))
      .filter((l): l is PreviewLineV2 => !!l && l.status !== "SKIPPED")
      .map((l) => ({
        siteId: l.siteId, date: l.date, startTime: l.startTime, endTime: l.endTime, excludeMissionId: l.existingMissionId, surgeonId: l.surgeonId,
        proposals: buildRosterProposals(effectiveLines, l, editedKeys),
      })),
    [selectedKeys, effectiveLines, editedKeys],
  );
  const bulkRoster = useMergedRosterEligibility(bulkSlots, isModification ? "PLANNING_MODIFICATION" : "STRICT_ASSIGNMENT");
  const bulkPicker = React.useMemo(() => {
    if (bulkSlots.length === 0 || bulkRoster.candidates.length === 0) return null;
    return candidatePickerOptions(bulkRoster.candidates, showNonAffiliated, null, (c): SearchableOption => {
      const base = instrumentistOptions.find((o) => o.id === c.id);
      return {
        id: c.id,
        label: c.name,
        avatarUrl: base?.avatarUrl,
        disabled: !c.selectable,
        badge: !c.selectable
          ? (bulkSlots.length > 1 ? "Indisponible pour cette sélection" : candidateGhostLabel(c) ?? undefined)
          : undefined,
      };
    });
  }, [instrumentistOptions, bulkSlots.length, bulkRoster.candidates, showNonAffiliated]);
  const bulkInstrumentistOptions: SearchableOption[] = bulkPicker?.options ?? instrumentistOptions;

  // D-198 — sites of the planning being built: a saved draft's own scope, else the selected site or group.
  const constructionSiteIds = draftScopeSiteIds
    ?? (construction.scope?.siteId != null
      ? [construction.scope.siteId]
      : groupsQuery.data?.items.find((g) => g.id === construction.scope?.siteGroupId)?.sites.map((s) => s.id) ?? []);
  const constructionOptions = {
    surgeons: surgeonOptions,
    sites: siteOptionsForCreate.filter((s) => constructionSiteIds.includes(s.id)),
    instrumentists: instrumentistOptions,
  };
  const canAddPost = !isModification && !constructionLocked;
  const constructionRange = monthRange(construction.monthIds);

  const monthsLabel = selectedMonthIds.length === 0
    ? "Sélectionnez au moins un mois"
    : selectedMonthIds.length === 1
      ? `${MONTH_LABELS[monthIdToYearMonth(selectedMonthIds[0]).month - 1]} ${monthIdToYearMonth(selectedMonthIds[0]).year}`
      : `${selectedMonthIds.length} mois`;

  const stepIndex = deployed ? 3 : generated ? 2 : construction.isOpen ? 1 : 0;

  return (
    <Box>
      <Stack direction={{ xs: "column", md: "row" }} alignItems="flex-start" justifyContent="space-between" spacing={2} sx={{ mb: isModification || isDraft ? 2.25 : 0 }}>
        <Box>
          {isModification && (
            <Box sx={{
              display: "inline-flex", alignItems: "center", gap: 0.6, fontSize: 11, fontWeight: 700,
              letterSpacing: "0.04em", textTransform: "uppercase", color: accent.main, bgcolor: accent.bg,
              px: 1.1, py: 0.35, borderRadius: planningV2Radii.pill, mb: 1,
            }}>
              Modification · Planning déployé
            </Box>
          )}
          {isDraft && (
            <Box sx={{
              display: "inline-flex", alignItems: "center", gap: 0.6, fontSize: 11, fontWeight: 700,
              letterSpacing: "0.04em", textTransform: "uppercase", color: DRAFT_ACCENT.main, bgcolor: DRAFT_ACCENT.bg,
              px: 1.1, py: 0.35, borderRadius: planningV2Radii.pill, mb: 1,
            }}>
              Brouillon existant
            </Box>
          )}
          <Typography sx={{ fontSize: 22, fontWeight: 800, letterSpacing: "-0.02em" }}>
            {isModification ? `Modifier le planning — ${modificationLabel}` : "Générer le planning"}
          </Typography>
          <Typography sx={{ fontSize: 13.5, color: planningV2Colors.textMuted, mt: 0.5 }}>
            {isModification
              ? "Vous retrouvez exactement le planning déployé. Vos changements ne prennent effet qu'après redéploiement."
              : isDraft
                ? "Vous reprenez un brouillon déjà enregistré. Vos modifications sont sauvegardées sur ce même brouillon."
                : "Prévisualisez, vérifiez, puis déployez les missions des mois sélectionnés."}
          </Typography>
          {isDraft && draftDivergent && (
            <Stack direction="row" alignItems="center" spacing={0.75} sx={{ mt: 1, p: 1, borderRadius: planningV2Radii.button, bgcolor: DRAFT_ACCENT.bg, border: `1px solid ${DRAFT_ACCENT.main}33`, maxWidth: 560 }}>
              <InfoOutlinedIcon sx={{ fontSize: 16, color: DRAFT_ACCENT.main, flex: "none" }} />
              <Typography sx={{ fontSize: 12, color: DRAFT_ACCENT.main, fontWeight: 600 }}>
                Le modèle de planning (postes, absences…) a changé depuis la création de ce brouillon —
                les lignes ci-dessous reflètent l&apos;état actuel, vos affectations déjà enregistrées sont conservées.
              </Typography>
            </Stack>
          )}
          {draftScopeNeedsConfirmation && (
            <Stack direction="row" alignItems="center" spacing={1} sx={{ mt: 1, p: 1, borderRadius: planningV2Radii.button, bgcolor: "#FEF3F2", border: "1px solid #FDA29B", maxWidth: 640 }}>
              <ErrorOutlineOutlinedIcon sx={{ fontSize: 16, color: "#B42318", flex: "none" }} />
              <Typography sx={{ fontSize: 12, color: "#B42318", fontWeight: 600, flex: 1 }}>
                Le périmètre de ce brouillon ancien a été reconstruit automatiquement et doit être
                confirmé avant toute modification ou déploiement.
              </Typography>
              <Button
                size="small" variant="outlined" color="error"
                onClick={() => setConfirmScopeSelection(new Set(draftScopeSiteIds ?? []))}
                sx={{ textTransform: "none", fontWeight: 700, flex: "none", height: 28 }}
              >
                Confirmer le périmètre
              </Button>
            </Stack>
          )}
        </Box>
        {isModification && (
          <Stack direction="row" useFlexGap spacing={1} sx={{ flexShrink: 0, flexWrap: "wrap", maxWidth: "100%", "& .MuiButton-root": { whiteSpace: "nowrap" } }}>
            <Button
              startIcon={<DeleteOutlineOutlinedIcon sx={{ fontSize: 16 }} />}
              onClick={() => setDeleteMonthConfirmOpen(true)}
              sx={{ height: 38, px: 2, borderRadius: planningV2Radii.button, textTransform: "none", fontWeight: 600, color: "#B42318", border: "1px solid #FDA29B", "&:hover": { bgcolor: "#FEF3F2" } }}
            >
              Supprimer ce mois
            </Button>
            <Button
              startIcon={<ArrowBackOutlinedIcon sx={{ fontSize: 16 }} />}
              onClick={() => confirmDiscard(unsavedCount, exitModification)}
              sx={{ height: 38, px: 2, borderRadius: planningV2Radii.button, textTransform: "none", fontWeight: 600, color: planningV2Colors.textStrong, border: "1px solid #DDE2E8" }}
            >
              Quitter la modification
            </Button>
          </Stack>
        )}
        {isDraft && (
          <Stack direction="row" useFlexGap spacing={1} sx={{ flexShrink: 0, flexWrap: "wrap", maxWidth: "100%", "& .MuiButton-root": { whiteSpace: "nowrap" } }}>
            <Button
              startIcon={<DeleteOutlineOutlinedIcon sx={{ fontSize: 16 }} />}
              disabled={constructionBusy}
              onClick={() => setDeleteDraftTarget({ id: draftVersionId!, label: monthsLabel })}
              sx={{ height: 38, px: 2, borderRadius: planningV2Radii.button, textTransform: "none", fontWeight: 600, color: "#B42318", border: "1px solid #FDA29B", "&:hover": { bgcolor: "#FEF3F2" } }}
            >
              Supprimer le brouillon
            </Button>
            <Button
              startIcon={<ArrowBackOutlinedIcon sx={{ fontSize: 16 }} />}
              disabled={constructionBusy}
              onClick={exitDraft}
              sx={{ height: 38, px: 2, borderRadius: planningV2Radii.button, textTransform: "none", fontWeight: 600, color: planningV2Colors.textStrong, border: "1px solid #DDE2E8" }}
            >
              Quitter le brouillon
            </Button>
          </Stack>
        )}
      </Stack>

      {/* D-198 — unsaved changes are never dropped without saying so. */}
      <Dialog open={discardPrompt !== null} onClose={() => setDiscardPrompt(null)} maxWidth="xs" fullWidth>
        <DialogTitle sx={{ fontSize: 16, fontWeight: 700 }}>Abandonner vos modifications ?</DialogTitle>
        <DialogContent>
          <Typography sx={{ fontSize: 13.5, color: planningV2Colors.textMuted }}>
            {discardPrompt?.count} modification{(discardPrompt?.count ?? 0) > 1 ? "s" : ""} de ce planning ne {(discardPrompt?.count ?? 0) > 1 ? "sont" : "est"} pas
            encore enregistrée{(discardPrompt?.count ?? 0) > 1 ? "s" : ""} et {(discardPrompt?.count ?? 0) > 1 ? "seront perdues" : "sera perdue"}.
          </Typography>
        </DialogContent>
        <DialogActions sx={{ px: 3, pb: 2.5 }}>
          <Button onClick={() => setDiscardPrompt(null)} sx={{ textTransform: "none", fontWeight: 600 }}>Continuer l&apos;édition</Button>
          <Button
            variant="contained" disableElevation color="error"
            onClick={() => { discardPrompt?.proceed(); setDiscardPrompt(null); }}
            sx={{ textTransform: "none", fontWeight: 600 }}
          >
            Abandonner
          </Button>
        </DialogActions>
      </Dialog>

      {/* CAS D (D-115) — "Supprimer ce brouillon ?" confirmation, from the header action above
          or from the idle-state "Brouillon existant" card / history list below. */}
      <Dialog open={deleteDraftTarget !== null} onClose={() => setDeleteDraftTarget(null)} maxWidth="xs" fullWidth>
        <DialogTitle sx={{ fontSize: 16, fontWeight: 700 }}>Supprimer le brouillon {deleteDraftTarget?.label} ?</DialogTitle>
        <DialogContent>
          <Typography sx={{ fontSize: 13.5, color: planningV2Colors.textMuted }}>
            Les modifications apportées à ce brouillon seront perdues.
            <br />
            Aucune mission déjà publiée ne sera supprimée, et les postes récurrents des chirurgiens ne seront pas modifiés.
          </Typography>
        </DialogContent>
        <DialogActions sx={{ px: 3, pb: 2.5 }}>
          <Button onClick={() => setDeleteDraftTarget(null)} sx={{ textTransform: "none", fontWeight: 600 }}>
            Annuler
          </Button>
          <Button
            variant="contained" disableElevation color="error" disabled={deleteDraftMutation.isPending}
            onClick={() => deleteDraftTarget && deleteDraftMutation.mutate(deleteDraftTarget.id)}
            sx={{ textTransform: "none", fontWeight: 600 }}
          >
            {deleteDraftMutation.isPending ? "Suppression…" : "Supprimer le brouillon"}
          </Button>
        </DialogActions>
      </Dialog>

      {/* D-115bis follow-up — the manager's explicit review of a RECONSTRUCTED scope. Never
          re-reads the SiteGroup's current membership: the checklist starts from the
          reconstructed guess already shown via reopenDraft() (draftScopeSiteIds), and the
          manager's own additions/removals are what gets sent — see confirmScope() backend-side. */}
      <Dialog open={confirmScopeSelection !== null} onClose={() => setConfirmScopeSelection(null)} maxWidth="xs" fullWidth>
        <DialogTitle sx={{ fontSize: 16, fontWeight: 700 }}>Confirmer le périmètre du brouillon</DialogTitle>
        <DialogContent>
          <Typography sx={{ fontSize: 13.5, color: planningV2Colors.textMuted, mb: 1.5 }}>
            Ce brouillon a été généré avant que le périmètre exact (sites) ne soit mémorisé. La liste
            ci-dessous a été reconstruite à partir des missions déjà enregistrées — un site qui n&apos;a eu
            aucune mission ce mois-là (ex. chirurgien absent) peut y manquer. Vérifiez, ajoutez ou retirez
            un site si nécessaire, puis confirmez.
          </Typography>
          <Stack>
            {(sitesQuery.data ?? []).map((site) => (
              <FormControlLabel
                key={site.id}
                control={
                  <Checkbox
                    size="small"
                    checked={confirmScopeSelection?.has(site.id) ?? false}
                    onChange={(e) => {
                      setConfirmScopeSelection((prev) => {
                        const next = new Set(prev ?? []);
                        if (e.target.checked) next.add(site.id); else next.delete(site.id);
                        return next;
                      });
                    }}
                  />
                }
                label={<Typography sx={{ fontSize: 13.5 }}>{site.name}</Typography>}
              />
            ))}
          </Stack>
        </DialogContent>
        <DialogActions sx={{ px: 3, pb: 2.5 }}>
          <Button onClick={() => setConfirmScopeSelection(null)} sx={{ textTransform: "none", fontWeight: 600 }}>
            Annuler
          </Button>
          <Button
            variant="contained" disableElevation
            disabled={confirmScopeMutation.isPending || (confirmScopeSelection?.size ?? 0) === 0}
            onClick={() => confirmScopeMutation.mutate()}
            sx={{ textTransform: "none", fontWeight: 700 }}
          >
            {confirmScopeMutation.isPending ? "Confirmation…" : "Confirmer le périmètre"}
          </Button>
        </DialogActions>
      </Dialog>

      <Dialog open={deleteMonthConfirmOpen} onClose={() => setDeleteMonthConfirmOpen(false)} maxWidth="xs" fullWidth>
        <DialogTitle sx={{ fontSize: 16, fontWeight: 700 }}>Supprimer {modificationLabel} ?</DialogTitle>
        <DialogContent>
          <Typography sx={{ fontSize: 13.5, color: planningV2Colors.textMuted }}>
            Toutes les missions assignées ou ouvertes de ce mois seront <strong>annulées</strong>.
            Les chirurgiens et instrumentistes concernés en seront informés par email. Cette action
            n&apos;efface rien de l&apos;historique et n&apos;est pas automatiquement réversible.
          </Typography>
        </DialogContent>
        <DialogActions sx={{ px: 3, pb: 2.5 }}>
          <Button onClick={() => setDeleteMonthConfirmOpen(false)} sx={{ textTransform: "none", fontWeight: 600 }}>
            Annuler
          </Button>
          <Button
            variant="contained" disableElevation color="error" disabled={cancelAllMutation.isPending}
            onClick={() => runOnce(cancelAllMutation)}
            sx={{ textTransform: "none", fontWeight: 600 }}
          >
            {cancelAllMutation.isPending ? "Suppression…" : "Confirmer la suppression"}
          </Button>
        </DialogActions>
      </Dialog>

      {/* D-090 (anomalie fonctionnelle 1) — renvoi manuel du planning publié à une personne. */}
      <Dialog open={resendDialogOpen} onClose={() => { setResendDialogOpen(false); setResendUserId(""); }} maxWidth="xs" fullWidth>
        <DialogTitle sx={{ fontSize: 16, fontWeight: 700 }}>Renvoyer le planning par e-mail</DialogTitle>
        <DialogContent>
          <Typography sx={{ fontSize: 13, color: planningV2Colors.textMuted, mb: 2 }}>
            Renvoie à la personne choisie son planning actuellement publié pour {modificationLabel ?? "cette période"},
            sans prévenir personne d&apos;autre. N&apos;a aucun effet sur le planning lui-même.
          </Typography>
          <SearchableSelect
            label="Destinataire"
            options={[...instrumentistOptions, ...surgeonOptions]}
            value={resendUserId === "" ? null : resendUserId}
            onChange={(id) => setResendUserId(id ?? "")}
            placeholder="Rechercher un instrumentiste ou un chirurgien…"
          />
        </DialogContent>
        <DialogActions sx={{ px: 3, pb: 2.5 }}>
          <Button onClick={() => { setResendDialogOpen(false); setResendUserId(""); }} sx={{ textTransform: "none", fontWeight: 600 }}>
            Annuler
          </Button>
          <Button
            variant="contained" disableElevation disabled={resendUserId === "" || resendMutation.isPending}
            onClick={() => runOnce(resendMutation)}
            sx={{ textTransform: "none", fontWeight: 600 }}
          >
            {resendMutation.isPending ? "Envoi…" : "Envoyer"}
          </Button>
        </DialogActions>
      </Dialog>

      {/* Lot 6 (D-106) — "Vérifier les conflits" result. A pure report of what the scan
          found/corrected — never a form, nothing to confirm; closing it is the only action. */}
      <Dialog open={verifyResult !== null} onClose={() => setVerifyResult(null)} maxWidth="sm" fullWidth>
        <DialogTitle sx={{ fontSize: 16, fontWeight: 700 }}>Vérification terminée</DialogTitle>
        <DialogContent>
          {verifyResult && verifyResult.issuesFound === 0 ? (
            <Stack spacing={1.5}>
              <Typography sx={{ fontSize: 13.5, color: planningV2Colors.textMuted }}>
                Aucun conflit détecté — {verifyResult.checkedMissions} mission{verifyResult.checkedMissions > 1 ? "s" : ""} vérifiée{verifyResult.checkedMissions > 1 ? "s" : ""}.
              </Typography>
              {/* D-167 — a stale alert resolved by the scan is not an anomaly, but the manager
                  must still learn that it left the Alertes tab. */}
              {verifyResult.alertsResolved > 0 && (
                <Typography sx={{ fontSize: 13, color: planningV2Colors.textMuted }}>
                  · {verifyResult.alertsResolved} alerte{verifyResult.alertsResolved > 1 ? "s" : ""} obsolète{verifyResult.alertsResolved > 1 ? "s" : ""} résolue{verifyResult.alertsResolved > 1 ? "s" : ""} — le conflit n&apos;existe plus
                </Typography>
              )}
            </Stack>
          ) : verifyResult && (
            <Stack spacing={1.5}>
              <Typography sx={{ fontSize: 13.5, color: planningV2Colors.textStrong, fontWeight: 600 }}>
                {verifyResult.issuesFound} anomalie{verifyResult.issuesFound > 1 ? "s" : ""} détectée{verifyResult.issuesFound > 1 ? "s" : ""} sur {verifyResult.checkedMissions} mission{verifyResult.checkedMissions > 1 ? "s" : ""} vérifiée{verifyResult.checkedMissions > 1 ? "s" : ""}
              </Typography>
              {verifyResult.automaticCorrections > 0 && (
                <Typography sx={{ fontSize: 13, color: planningV2Colors.textMuted }}>
                  · {verifyResult.automaticCorrections} corrigée{verifyResult.automaticCorrections > 1 ? "s" : ""} automatiquement (absence, restauration oubliée)
                </Typography>
              )}
              {verifyResult.alertsCreated > 0 && (
                <Typography sx={{ fontSize: 13, color: planningV2Colors.textMuted }}>
                  · {verifyResult.alertsCreated} alerte{verifyResult.alertsCreated > 1 ? "s" : ""} signalée{verifyResult.alertsCreated > 1 ? "s" : ""} (conflit horaire, instrumentiste inactif) — à traiter dans l&apos;onglet Alertes
                </Typography>
              )}
              {verifyResult.alertsResolved > 0 && (
                <Typography sx={{ fontSize: 13, color: planningV2Colors.textMuted }}>
                  · {verifyResult.alertsResolved} alerte{verifyResult.alertsResolved > 1 ? "s" : ""} obsolète{verifyResult.alertsResolved > 1 ? "s" : ""} résolue{verifyResult.alertsResolved > 1 ? "s" : ""}
                </Typography>
              )}
              {(() => {
                const uncovered = verifyResult.issues.filter((i) => i.action === "RELEASED_TO_POOL" || i.action === "RESTORED_OPEN").length;
                if (uncovered === 0) return null;
                return (
                  <Box sx={{ p: 1.5, borderRadius: 1.5, bgcolor: "#FAF5E9", border: "1px solid #EEDFC0", mt: 0.5 }}>
                    <Typography sx={{ fontSize: 13, fontWeight: 600, color: "#8A6420" }}>
                      {uncovered} mission{uncovered > 1 ? "s ont" : " a"} été laissée{uncovered > 1 ? "s" : ""} non couverte{uncovered > 1 ? "s" : ""} et doit{uncovered > 1 ? "vent" : ""} être réaffectée{uncovered > 1 ? "s" : ""}.
                    </Typography>
                  </Box>
                );
              })()}
            </Stack>
          )}
        </DialogContent>
        <DialogActions sx={{ px: 3, pb: 2.5 }}>
          <Button variant="contained" disableElevation onClick={() => setVerifyResult(null)} sx={{ textTransform: "none", fontWeight: 600 }}>
            Fermer
          </Button>
        </DialogActions>
      </Dialog>

      {/* D-090/D-091 — deploy() blocked by an absence or a cross-site conflict detected at
          revalidation time. Both causes share the same structured 409 shape (`type` tells
          them apart); the `reason` text on each entry already spells out the specific
          cause, sites and time slots involved, so a single generic list covers both.
          D-196 Révision 1 — no conflict can be authorized any more (D-091 follow-up closed);
          a D-156 multi-room prestation goes through its own confirmation. Deduplicated by pair below: the
          backend checks the surgeon and instrumentist sides independently and can report
          the exact same pair twice — the manager must see it once, not twice. */}
      {(() => {
        // Canonical, direction-agnostic pair key — the backend reports a CROSS_SITE_CONFLICT
        // once per side (mission A's own entry names B as `conflictingMissionId`, and B's own
        // entry names A right back), so raw missionId/conflictingMissionId order alone would
        // treat "648-649" and "649-648" as two different pairs. Sorted low-high.
        const pairKey = (a: number, b: number) => [a, b].sort((x, y) => x - y).join("-");
        const raw = draftConflicts ?? [];
        const seenPairs = new Set<string>();
        const rows = raw.filter((c) => {
          if (c.conflictingMissionId === undefined) return true; // ABSENCE — no pair to dedupe
          const key = pairKey(c.missionId, c.conflictingMissionId);
          if (seenPairs.has(key)) return false;
          seenPairs.add(key);
          return true;
        });

        return (
          <Dialog open={draftConflicts !== null} onClose={() => setDraftConflicts(null)} maxWidth="sm" fullWidth>
            <DialogTitle sx={{ fontSize: 16, fontWeight: 700 }}>
              Déploiement bloqué — {rows.length} conflit(s) à résoudre
            </DialogTitle>
            <DialogContent>
              <Typography sx={{ fontSize: 13.5, color: planningV2Colors.textMuted, mb: 2 }}>
                Une absence a été enregistrée, ou une personne est désormais planifiée sur deux
                créneaux qui se chevauchent, depuis la génération de ce brouillon. Réaffectez,
                retirez ou corrigez les éléments ci-dessous, puis redéployez.
              </Typography>
              <Stack spacing={1.25}>
                {rows.map((c) => {
                  const key = c.conflictingMissionId !== undefined ? pairKey(c.missionId, c.conflictingMissionId) : null;
                  return (
                    <Box key={key ?? `${c.missionId}-absence`} sx={{ p: 1.5, borderRadius: 1.5, bgcolor: "#FBF2F1", border: "1px solid #F0D8D6" }}>
                      <Stack direction="row" alignItems="flex-start" spacing={0.5}>
                        <Box sx={{ flex: 1 }}>
                          <Typography sx={{ fontSize: 13, fontWeight: 600 }}>
                            {c.date} — {c.instrumentistName ?? c.surgeonName ?? "—"}
                            {c.siteName ? ` (${c.siteName})` : ""}
                            {c.type === "CROSS_SITE_CONFLICT" && c.conflictingSiteName ? ` ↔ ${c.conflictingSiteName}` : ""}
                          </Typography>
                          <Typography sx={{ fontSize: 12.5, color: planningV2Colors.textMuted }}>{c.reason}</Typography>

                        </Box>
                      </Stack>
                    </Box>
                  );
                })}
              </Stack>
            </DialogContent>
            <DialogActions sx={{ px: 3, pb: 2.5 }}>
              <Button onClick={() => setDraftConflicts(null)} sx={{ textTransform: "none", fontWeight: 600 }}>
                Fermer
              </Button>

            </DialogActions>
          </Dialog>
        );
      })()}

      {!isModification && (
        <>
          <Box sx={{ mt: 3 }} />
          <Stepper stepIndex={stepIndex} />

          <Box sx={{ mb: 2.75 }}>
            <Stack direction="row" alignItems="baseline" spacing={1} sx={{ mb: 1 }}>
              <Typography sx={{ fontSize: 12, fontWeight: 700, color: planningV2Colors.textBody }}>Mois</Typography>
              <Typography sx={{ fontSize: 12, color: planningV2Colors.textSecondary }}>
                {selectedMonthIds.length === 0
                  ? "Sélectionnez au moins un mois"
                  : `${selectedMonthIds.length} mois · ${activePostsCount} poste${activePostsCount > 1 ? "s" : ""}`}
              </Typography>
            </Stack>
            <Stack direction="row" spacing={1} sx={{ flexWrap: "wrap" }} useFlexGap>
              {monthChipIds.map((id) => {
                const ym = monthIdToYearMonth(id);
                const selected = selectedMonthIds.includes(id);
                // D-115bis — a selected group must only match ITS OWN drafts, never any
                // other group's (both persist site=null; siteGroupId is what tells them
                // apart). A version predating this fix (siteGroupId null) never matches a
                // group selection — same as before, no worse than the prior blanket 400.
                const matchesScope = (v: { site?: { id: number } | null; siteGroupId?: number | null }) =>
                  targetId === null
                  || (targetId >= GROUP_ID_OFFSET ? v.siteGroupId === targetId - GROUP_ID_OFFSET : v.site?.id === targetId);
                // Only an ACTIVE (currently live) version is eligible for Modification mode —
                // a DRAFT was never deployed (nothing to redeploy against post-deploy), and an
                // ARCHIVED one is already superseded by a newer ACTIVE version for this same
                // period+site (editing it would be a dead end: apply-modifications/cancel-all
                // both reject anything that isn't ACTIVE server-side).
                const matchedActiveVersion = scopeVersionsQuery.data?.find((v) => {
                  const d = new Date(v.periodStart);
                  return v.status === "ACTIVE" && d.getFullYear() === ym.year && d.getMonth() + 1 === ym.month && matchesScope(v);
                });
                // CAS D (D-115) — a DRAFT for this exact month/scope is reopenable, never a
                // dead end: "Ouvrir le brouillon" continues editing the SAME PlanningVersion.
                const matchedDraftVersion = !matchedActiveVersion ? scopeVersionsQuery.data?.find((v) => {
                  const d = new Date(v.periodStart);
                  return v.status === "DRAFT" && d.getFullYear() === ym.year && d.getMonth() + 1 === ym.month && matchesScope(v);
                }) : undefined;
                const matchedVersion = matchedActiveVersion ?? matchedDraftVersion;
                const suffix = matchedActiveVersion ? " · déjà généré" : matchedDraftVersion ? " · Brouillon" : "";
                return (
                  <Stack key={id} direction="row" alignItems="center" spacing={0.5}>
                    <Chip
                      clickable
                      onClick={() => toggleMonth(id)}
                      icon={selected ? <CheckIcon sx={{ fontSize: 14, color: "#fff !important" }} /> : undefined}
                      label={`${MONTH_LABELS[ym.month - 1]} ${ym.year}${suffix}`}
                      sx={{
                        height: 36, fontSize: 13, fontWeight: 600, borderRadius: planningV2Radii.pill,
                        bgcolor: selected ? planningV2Colors.brand : "#F8FAFC",
                        color: selected ? "#fff" : planningV2Colors.textBody,
                        border: `1px solid ${matchedVersion ? MODIFICATION_ACCENT.main : selected ? planningV2Colors.brand : "#E7EBEF"}`,
                        "&:hover": { bgcolor: selected ? planningV2Colors.brandHover : "#F1F4F7" },
                      }}
                    />
                    {matchedActiveVersion && (
                      <Tooltip title="Modifier ce mois déjà généré">
                        <IconButton
                          size="small"
                          aria-label="Modifier ce mois déjà généré"
                          onClick={() => enterModification(matchedActiveVersion)}
                          sx={{
                            width: 30, height: 30, border: `1px solid ${MODIFICATION_ACCENT.main}`,
                            color: MODIFICATION_ACCENT.main, "&:hover": { bgcolor: MODIFICATION_ACCENT.bg },
                          }}
                        >
                          <EditOutlinedIcon sx={{ fontSize: 15 }} />
                        </IconButton>
                      </Tooltip>
                    )}
                    {matchedDraftVersion && (
                      <Tooltip title="Ouvrir le brouillon">
                        <IconButton
                          size="small"
                          aria-label="Ouvrir le brouillon"
                          onClick={() => openDraftMutation.mutate(matchedDraftVersion.id)}
                          disabled={openDraftMutation.isPending}
                          sx={{
                            width: 30, height: 30, border: `1px solid ${MODIFICATION_ACCENT.main}`,
                            color: MODIFICATION_ACCENT.main, "&:hover": { bgcolor: MODIFICATION_ACCENT.bg },
                          }}
                        >
                          <FolderOpenOutlinedIcon sx={{ fontSize: 15 }} />
                        </IconButton>
                      </Tooltip>
                    )}
                  </Stack>
                );
              })}
            </Stack>
          </Box>

          <Stack direction="row" spacing={1.75} sx={{ mb: 2.75, flexWrap: "wrap" }} useFlexGap>
            <Box sx={{ flex: 1, minWidth: 220 }}>
              <SearchableSelect
                label="Site ou groupe de sites"
                required
                icon={<SearchOutlinedIcon sx={{ fontSize: 16, color: planningV2Colors.textSecondary, mr: 0.5 }} />}
                options={targetOptions}
                value={targetId}
                onChange={setTargetId}
                placeholder="Rechercher un site ou groupe…"
              />
            </Box>
            <Box sx={{ display: "flex", alignItems: "flex-end" }}>
              <Button
                variant="contained" disableElevation
                disabled={!target || selectedMonthIds.length === 0 || constructionBusy}
                onClick={() => confirmDiscard(construction.pendingOutside(targetId, selectedMonthIds), () => runOnce(previewMutation))}
                sx={{
                  height: 42, px: 2.5, borderRadius: planningV2Radii.button, textTransform: "none", fontWeight: 600,
                  bgcolor: !target || selectedMonthIds.length === 0 ? "#E7EBEF" : planningV2Colors.textTitle,
                  color: !target || selectedMonthIds.length === 0 ? "#98A2AE" : "#fff",
                  cursor: !target || selectedMonthIds.length === 0 ? "not-allowed" : "pointer",
                  "&:hover": { bgcolor: !target || selectedMonthIds.length === 0 ? "#E7EBEF" : "#243240" },
                  "&.Mui-disabled": { bgcolor: "#E7EBEF", color: "#98A2AE" },
                }}
              >
                Prévisualiser
              </Button>
            </Box>
          </Stack>
        </>
      )}

      {/* Idle state: ready prompt + generation history */}
      {!isModification && !construction.isOpen && !previewMutation.isPending && (
        <>
          <Box sx={{ bgcolor: "#fff", border: "1px dashed #DDE2E8", borderRadius: planningV2Radii.cardLg, p: 7, textAlign: "center" }}>
            <Box sx={{ width: 52, height: 52, borderRadius: planningV2Radii.cardLg, bgcolor: planningV2Colors.infoBg, display: "flex", alignItems: "center", justifyContent: "center", mx: "auto", mb: 1.75 }}>
              <RocketLaunchOutlinedIcon sx={{ fontSize: 24, color: planningV2Colors.brand }} />
            </Box>
            <Typography sx={{ fontSize: 15, fontWeight: 700 }}>Prêt à générer {monthsLabel}</Typography>
            <Typography sx={{ fontSize: 13, color: planningV2Colors.textMuted, mt: 0.75, maxWidth: 380, mx: "auto" }}>
              Choisissez les mois et le périmètre, puis lancez la prévisualisation pour vérifier chaque poste avant de déployer.
            </Typography>
          </Box>

          <Box sx={{ mt: 3.5 }}>
            <Stack direction="row" alignItems="center" spacing={1} sx={{ mb: 1.5 }}>
              <Typography sx={{ fontSize: 11, fontWeight: 700, letterSpacing: "0.06em", textTransform: "uppercase", color: planningV2Colors.textSecondary }}>
                Plannings déjà générés
              </Typography>
              <Typography sx={{ fontSize: 11, fontWeight: 600, color: planningV2Colors.textMuted, bgcolor: "#F1F4F7", px: 1, py: 0.2, borderRadius: planningV2Radii.pill, fontVariantNumeric: "tabular-nums" }}>
                {historyQuery.data?.total ?? 0}
              </Typography>
            </Stack>
            <Box sx={{ bgcolor: "#fff", border: `1px solid ${planningV2Colors.cardBorder}`, borderRadius: planningV2Radii.cardLg, overflow: "hidden", boxShadow: planningV2Shadows.card }}>
              {historyQuery.isLoading ? (
                <Box sx={{ display: "flex", justifyContent: "center", py: 3 }}><CircularProgress size={24} /></Box>
              ) : (historyQuery.data?.items.length ?? 0) === 0 ? (
                <Typography sx={{ fontSize: 13, color: planningV2Colors.textSecondary, textAlign: "center", py: 3 }}>
                  Aucun planning généré pour le moment.
                </Typography>
              ) : (
                historyQuery.data!.items.map((v) => {
                  // ACTIVE enters Modification mode; DRAFT reopens via CAS D (D-115) — both
                  // real, live-editable states. ARCHIVED alone is a dead end (already
                  // superseded by a newer ACTIVE version for this same period+site).
                  const isDraft = v.status === "DRAFT";
                  const isEditable = v.status === "ACTIVE" || isDraft;
                  const statusLabel = v.status === "ACTIVE" ? "Déployé" : v.status === "ARCHIVED" ? "Archivé" : "Brouillon";
                  const openRow = () => (isDraft ? openDraftMutation.mutate(v.id) : enterModification(v));
                  return (
                    <Stack
                      key={v.id} direction="row" alignItems="center" spacing={2}
                      onClick={isEditable ? openRow : undefined}
                      sx={{
                        px: 2.25, py: 1.75, cursor: isEditable ? "pointer" : "default",
                        borderBottom: `1px solid ${planningV2Colors.divider}`,
                        "&:last-child": { borderBottom: "none" },
                        "&:hover": isEditable ? { bgcolor: "#FAFBFC" } : undefined,
                      }}
                    >
                      <Box sx={{ width: 38, height: 38, borderRadius: planningV2Radii.button, flex: "none", bgcolor: planningV2Colors.infoBg, display: "flex", alignItems: "center", justifyContent: "center" }}>
                        <CalendarTodayOutlinedIcon sx={{ fontSize: 17, color: planningV2Colors.brand }} />
                      </Box>
                      <Box sx={{ width: 160, flex: "none" }}>
                        <Typography sx={{ fontSize: 14, fontWeight: 700, fontVariantNumeric: "tabular-nums" }}>
                          {MONTH_LABELS[new Date(v.periodStart).getMonth()]} {new Date(v.periodStart).getFullYear()}
                        </Typography>
                        <Typography sx={{ fontSize: 12, color: planningV2Colors.textSecondary }}>{v.site?.name ?? v.siteGroupName ?? "Tous sites"}</Typography>
                      </Box>
                      <Stack direction="row" spacing={2.25} sx={{ flex: 1 }}>
                        <Typography sx={{ fontSize: 12.5, color: planningV2Colors.textBody }}>
                          <Box component="span" sx={{ fontWeight: 700, color: planningV2Colors.textTitle, fontVariantNumeric: "tabular-nums" }}>{v.summary.total}</Box> missions
                        </Typography>
                        <Typography sx={{ fontSize: 12.5, color: planningV2Colors.textBody }}>
                          <Box component="span" sx={{ fontWeight: 700, color: planningV2Colors.warnFg, fontVariantNumeric: "tabular-nums" }}>{v.summary.open}</Box> ouvertes
                        </Typography>
                        {v.deployedAt && (
                          <Typography sx={{ fontSize: 12, color: planningV2Colors.textSecondary }}>
                            Déployé le <Box component="span" sx={{ fontVariantNumeric: "tabular-nums" }}>{new Date(v.deployedAt).toLocaleDateString("fr-FR")}</Box>
                          </Typography>
                        )}
                      </Stack>
                      <Chip
                        size="small"
                        label={statusLabel}
                        sx={{
                          height: 24, fontSize: 11.5, fontWeight: 700,
                          bgcolor: v.status === "ACTIVE" ? "#EFFAF5" : v.status === "ARCHIVED" ? "#F1F4F7" : planningV2Colors.warnBg,
                          color: v.status === "ACTIVE" ? "#2C7D5F" : v.status === "ARCHIVED" ? planningV2Colors.textSecondary : planningV2Colors.warnFg,
                        }}
                      />
                      {isDraft && (
                        <Tooltip title="Supprimer le brouillon">
                          <IconButton
                            size="small"
                            aria-label="Supprimer le brouillon"
                            onClick={(e) => {
                              e.stopPropagation();
                              setDeleteDraftTarget({
                                id: v.id,
                                label: `${MONTH_LABELS[new Date(v.periodStart).getMonth()]} ${new Date(v.periodStart).getFullYear()}`,
                              });
                            }}
                            sx={{ width: 30, height: 30, color: planningV2Colors.textSecondary, "&:hover": { color: "#A8554F", bgcolor: "#FBF2F1" } }}
                          >
                            <DeleteOutlineOutlinedIcon sx={{ fontSize: 16 }} />
                          </IconButton>
                        </Tooltip>
                      )}
                      {isEditable && (
                        <Stack direction="row" alignItems="center" spacing={0.4} sx={{ color: MODIFICATION_ACCENT.main, flex: "none" }}>
                          <Typography sx={{ fontSize: 12, fontWeight: 700 }}>{isDraft ? "Ouvrir" : "Modifier"}</Typography>
                          <ChevronRightOutlinedIcon sx={{ fontSize: 18 }} />
                        </Stack>
                      )}
                    </Stack>
                  );
                })
              )}
            </Box>
          </Box>
        </>
      )}

      {/* Loading */}
      {previewMutation.isPending && (
        <Box sx={{ bgcolor: "#fff", border: `1px solid ${planningV2Colors.cardBorder}`, borderRadius: planningV2Radii.cardLg, p: 7, textAlign: "center", boxShadow: planningV2Shadows.card }}>
          <CircularProgress size={34} sx={{ mb: 1.75, color: planningV2Colors.brand }} />
          <Typography sx={{ fontSize: 14, fontWeight: 600, color: planningV2Colors.textBody }}>
            Analyse des postes et des disponibilités…
          </Typography>
        </Box>
      )}
      {isModification && modificationMissionsQuery.isLoading && (
        <Box sx={{ bgcolor: "#fff", border: `1px solid ${planningV2Colors.cardBorder}`, borderRadius: planningV2Radii.cardLg, p: 7, textAlign: "center", boxShadow: planningV2Shadows.card }}>
          <CircularProgress size={34} sx={{ mb: 1.75, color: accent.main }} />
          <Typography sx={{ fontSize: 14, fontWeight: 600, color: planningV2Colors.textBody }}>
            Chargement du planning déployé…
          </Typography>
        </Box>
      )}

      {/* Modification applied — success recap */}
      {isModification && modificationApplied && (
        <Box sx={{ bgcolor: "#fff", border: "1px solid #BCE9D6", borderRadius: planningV2Radii.cardLg, p: 5, textAlign: "center", boxShadow: planningV2Shadows.card, mb: 2.75 }}>
          <Box sx={{ width: 52, height: 52, borderRadius: planningV2Radii.pill, bgcolor: "#EFFAF5", display: "flex", alignItems: "center", justifyContent: "center", mx: "auto", mb: 1.75 }}>
            <CheckCircleOutlinedIcon sx={{ fontSize: 26, color: "#2C7D5F" }} />
          </Box>
          <Typography sx={{ fontSize: 16, fontWeight: 700 }}>Planning redéployé</Typography>
          <Typography sx={{ fontSize: 13, color: planningV2Colors.textMuted, mt: 0.75, mb: 2 }}>
            {modificationApplied.functionalChanges} changement{modificationApplied.functionalChanges > 1 ? "s" : ""} de planning
            {" · "}{modificationApplied.usersNotified} personne{modificationApplied.usersNotified > 1 ? "s" : ""} concernée{modificationApplied.usersNotified > 1 ? "s" : ""}
            {" · "}{modificationApplied.emailsSent} email{modificationApplied.emailsSent > 1 ? "s" : ""} envoyé{modificationApplied.emailsSent > 1 ? "s" : ""}.
            <br />
            {modificationApplied.created} créée{modificationApplied.created > 1 ? "s" : ""} · {modificationApplied.updated} modifiée{modificationApplied.updated > 1 ? "s" : ""} · {modificationApplied.cancelled} annulée{modificationApplied.cancelled > 1 ? "s" : ""} · {modificationApplied.released} libérée{modificationApplied.released > 1 ? "s" : ""}.
          </Typography>
          <Stack direction="row" spacing={1.25} justifyContent="center">
            <Button onClick={() => setModificationApplied(null)} sx={{ height: 38, px: 2.25, borderRadius: planningV2Radii.button, border: "1px solid #DDE2E8", color: planningV2Colors.textStrong, textTransform: "none", fontWeight: 600 }}>
              Continuer la modification
            </Button>
            <Button
              onClick={exitModification}
              sx={{ height: 38, px: 2.25, borderRadius: planningV2Radii.button, bgcolor: planningV2Colors.textTitle, color: "#fff", textTransform: "none", fontWeight: 600, "&:hover": { bgcolor: "#243240" } }}
            >
              Terminer
            </Button>
          </Stack>
        </Box>
      )}

      {/* Preview / Modification editor — same two-pane layout, same filters/selection/list for both modes */}
      {(construction.isOpen || (isModification && modificationMissionsQuery.data)) && !deployed && !modificationApplied && (
        <Stack direction={{ xs: "column", md: "row" }} spacing={2.5} alignItems={{ xs: "stretch", md: "flex-start" }}>
        <Box sx={{ flex: 1, minWidth: 0 }}>
          <Stack direction="row" spacing={1.25} sx={{ mb: 1.75, flexWrap: "wrap" }} useFlexGap>
            {FILTER_CHIPS.map((chip) => {
              const n = chip.key === "all" ? lines.length : severityCounts[chip.key];
              const active = genFilter === chip.key;
              return (
                <Box
                  key={chip.key}
                  component="button"
                  onClick={() => setGenFilter(active ? "all" : chip.key)}
                  sx={{
                    display: "flex", alignItems: "center", gap: 0.9, px: 1.5, py: 0.75,
                    border: `1px solid ${active ? planningV2Colors.textTitle : planningV2Colors.cardBorder}`,
                    borderRadius: planningV2Radii.pill, fontSize: 12.5, fontWeight: 600, cursor: "pointer",
                    fontFamily: "inherit", bgcolor: active ? planningV2Colors.textTitle : "#fff",
                    color: active ? "#fff" : planningV2Colors.textStrong,
                  }}
                >
                  <Box sx={{ width: 8, height: 8, borderRadius: "999px", bgcolor: chip.dot }} />
                  {chip.label}
                  <Box component="span" sx={{ color: active ? "rgba(255,255,255,.75)" : planningV2Colors.textSecondary, fontVariantNumeric: "tabular-nums" }}>{n}</Box>
                </Box>
              );
            })}
            {canAddPost && (
              <Button
                size="small" onClick={() => openAddition("")}
                startIcon={<AddIcon sx={{ fontSize: 16 }} />}
                sx={{ ml: "auto", height: 34, px: 1.5, borderRadius: planningV2Radii.pill, textTransform: "none", fontWeight: 700, fontSize: 12.5, color: planningV2Colors.brand, border: `1px solid ${planningV2Colors.brand}` }}
              >
                Ajouter un poste
              </Button>
            )}
          </Stack>

          {!isModification && construction.unresolved.length > 0 && (
            <Box data-testid="unresolved-adjustments" sx={{ mb: 1.75, p: 1.5, borderRadius: planningV2Radii.cardLg, bgcolor: "#FBF2F1", border: "1px solid #F0D8D6" }}>
              <Typography sx={{ fontSize: 13, fontWeight: 700, color: "#A8554F" }}>
                {construction.unresolved.length} modification{construction.unresolved.length > 1 ? "s" : ""} à revoir : le planning a changé entre-temps
              </Typography>
              {construction.unresolved.map((u) => (
                <Stack key={u.lineKey} direction="row" alignItems="center" justifyContent="space-between" spacing={1} flexWrap="wrap" sx={{ mt: 0.75 }}>
                  <Typography sx={{ fontSize: 12.5, flex: 1, minWidth: 200 }}>
                    {[u.date && formatDayHeader(u.date), u.surgeonName].filter(Boolean).join(" · ")}{u.date || u.surgeonName ? " — " : ""}{u.message}
                  </Typography>
                  <Button size="small" onClick={() => construction.changeByKey(u.lineKey, (map) => discardAdjustment(map, u.lineKey))} sx={{ textTransform: "none", fontWeight: 600 }}>
                    Abandonner cette modification
                  </Button>
                </Stack>
              ))}
            </Box>
          )}

          {!isModification && construction.evaluationFailed && (
            <Stack direction="row" alignItems="center" spacing={1} sx={{ mb: 1.75, p: 1.25, borderRadius: planningV2Radii.cardLg, bgcolor: planningV2Colors.warnBg }}>
              <Typography sx={{ fontSize: 12.5, flex: 1, color: planningV2Colors.warnFg, fontWeight: 600 }}>Vos dernières modifications n&apos;ont pas pu être vérifiées. Elles sont conservées.</Typography>
              <Button size="small" onClick={() => void construction.refresh()} sx={{ textTransform: "none", fontWeight: 600 }}>Réessayer</Button>
            </Stack>
          )}

          {/* Bulk action bar */}
          {!isModification && deployMutation.isPending && (
            <Stack data-testid="deploying" role="status" direction="row" alignItems="center" spacing={1.25} sx={{ mb: 1.75, p: 1.25, borderRadius: planningV2Radii.cardLg, bgcolor: planningV2Colors.infoBg }}>
              <CircularProgress size={16} />
              <Typography sx={{ fontSize: 12.5, fontWeight: 600, color: planningV2Colors.textStrong }}>Déploiement en cours : le planning n&apos;est plus modifiable jusqu&apos;à la fin de l&apos;opération.</Typography>
            </Stack>
          )}
          {selectedKeys.size > 0 && !deployMutation.isPending && (
            <Stack
              direction="row" alignItems="center" spacing={1.5} flexWrap="wrap"
              sx={{ mb: 1.75, p: 1.25, borderRadius: planningV2Radii.cardLg, bgcolor: planningV2Colors.infoBg, border: `1px solid ${planningV2Colors.cardBorder}` }}
            >
              <Typography sx={{ fontSize: 12.5, fontWeight: 700, color: planningV2Colors.textStrong }}>
                {selectedKeys.size} poste{selectedKeys.size > 1 ? "s" : ""} sélectionné{selectedKeys.size > 1 ? "s" : ""}
              </Typography>
              <Box sx={{ minWidth: 200 }}>
                <SearchableSelect
                  label="Assigner à" required
                  options={bulkInstrumentistOptions}
                  value={bulkInstrumentistId === "" ? null : bulkInstrumentistId}
                  onChange={(id) => setBulkInstrumentistId(id ?? "")}
                  placeholder="Choisir un instrumentiste…"
                  footer={<NonAffiliatedToggle checked={showNonAffiliated} onChange={setShowNonAffiliated} count={bulkPicker?.nonAffiliatedCount ?? 0} />}
                />
              </Box>
              <Button
                size="small" variant="contained" disableElevation disabled={bulkInstrumentistId === ""}
                onClick={handleBulkAssign}
                sx={{ height: 36, borderRadius: planningV2Radii.button, textTransform: "none", fontWeight: 600, bgcolor: planningV2Colors.brand, "&:hover": { bgcolor: planningV2Colors.brandHover } }}
              >
                Assigner
              </Button>
              {effectiveLines.some((l) => selectedKeys.has(lineKeyV2(l)) && multiRoomPending(l)) && (
                <Button size="small" variant="outlined" onClick={handleBulkConfirmMultiRoom} data-testid="bulk-confirm-multi-room"
                  sx={{ height: 36, borderRadius: planningV2Radii.button, textTransform: "none", fontWeight: 600 }}>
                  Confirmer les affectations multi-salles
                </Button>
              )}
              <Button size="small" color="inherit" onClick={handleBulkLeaveOpen} data-testid="bulk-leave-open" sx={{ textTransform: "none", fontWeight: 600 }}>
                Laisser à pourvoir
              </Button>
              <Button size="small" color="inherit" onClick={handleBulkSkip} sx={{ textTransform: "none", fontWeight: 600 }}>
                Ignorer la sélection
              </Button>
              <Button size="small" color="inherit" onClick={() => setSelectedKeys(new Set())} sx={{ textTransform: "none" }}>
                Désélectionner
              </Button>
            </Stack>
          )}

          {dirtyCount > 0 && (
            <Stack direction="row" alignItems="center" justifyContent="flex-end" spacing={1} sx={{ mb: 1.25 }}>
              <Typography sx={{ fontSize: 12, fontWeight: 600, color: planningV2Colors.warnFg }}>
                {dirtyCount} modification{dirtyCount > 1 ? "s" : ""} locale{dirtyCount > 1 ? "s" : ""}{" "}
                {generated || isDraft
                  ? `non enregistrée${dirtyCount > 1 ? "s" : ""} dans le brouillon`
                  : `non générée${dirtyCount > 1 ? "s" : ""}`}
              </Typography>
              <Button size="small" color="inherit" onClick={() => (isModification ? setEditedLines(new Map()) : construction.discardAll())} sx={{ textTransform: "none" }}>
                Tout réinitialiser
              </Button>
            </Stack>
          )}

          {filteredLines.length === 0 ? (
            <Box sx={{ bgcolor: "#fff", border: `1px solid ${planningV2Colors.cardBorder}`, borderRadius: planningV2Radii.cardLg, p: 4, textAlign: "center" }}>
              <Typography sx={{ fontSize: 13.5, color: planningV2Colors.textMuted }}>
                {lines.length === 0
                  ? "Aucune occurrence pour cette période — vérifiez que des postes actifs existent."
                  : "Aucun poste dans ce filtre · Choisissez Tout pour revoir l'ensemble."}
              </Typography>
            </Box>
          ) : (
            <Stack spacing={1.75}>
              {dayGroups.map((day) => (
                <Box key={day.dateKey}>
                  <Stack direction="row" alignItems="center" spacing={1.25} sx={{ mb: 1 }}>
                    <Typography sx={{ fontSize: 13, fontWeight: 700, color: planningV2Colors.textTitle, fontVariantNumeric: "tabular-nums" }}>
                      {formatDayHeader(day.dateKey)}
                    </Typography>
                    <Box sx={{ flex: 1, height: "1px", bgcolor: planningV2Colors.divider }} />
                    <Chip
                      size="small"
                      label={`${day.postsCount} poste${day.postsCount > 1 ? "s" : ""}`}
                      sx={{ height: 22, fontSize: 11, fontWeight: 700, bgcolor: "#F1F4F7", color: planningV2Colors.textSecondary }}
                    />
                    {canAddPost && (
                      <Button
                        size="small" startIcon={<AddIcon sx={{ fontSize: 14 }} />} onClick={() => openAddition(day.dateKey)}
                        aria-label={`Ajouter un poste le ${formatDayHeader(day.dateKey)}`}
                        sx={{ minWidth: 0, height: 24, px: 1, textTransform: "none", fontSize: 11.5, fontWeight: 700, color: planningV2Colors.brand, "& .MuiButton-startIcon": { mr: 0.4 } }}
                      >
                        Ajouter
                      </Button>
                    )}
                  </Stack>

                  <Box sx={{ bgcolor: "#fff", border: `1px solid ${planningV2Colors.cardBorder}`, borderRadius: planningV2Radii.cardLg, overflow: "hidden", boxShadow: planningV2Shadows.card }}>
                    {day.surgeons.map((surgeon, sIdx) => (
                      <Box key={surgeon.surgeonId} sx={{ borderTop: sIdx > 0 ? `1px solid ${planningV2Colors.divider}` : "none" }}>
                        <Stack direction="row" alignItems="center" spacing={1.1} sx={{ px: 2, py: 1.1, bgcolor: "#FAFBFC" }}>
                          <PersonAvatar name={surgeon.surgeonName} photoUrl={resolveApiAssetUrl(surgeon.surgeonPhotoPath)} size="xs" />
                          <Typography sx={{ fontSize: 12.5, fontWeight: 700, color: planningV2Colors.textTitle }}>{surgeon.surgeonName}</Typography>
                          <Typography sx={{ fontSize: 11.5, color: planningV2Colors.textSecondary }}>
                            {surgeon.lines.length} poste{surgeon.lines.length > 1 ? "s" : ""}
                          </Typography>
                        </Stack>
                        {surgeon.lines.map((line, lIdx) => {
                          const tokens = line.checking ? CHECKING_TOKENS : line.removed ? REMOVED_TOKENS : line.blockedReason ? BLOCKED_TOKENS : STATUS_TOKENS[line.status];
                          const key = lineKeyV2(line);
                          const dirty = isModification && editedLines.has(key);
                          const blocking = line.issues?.filter((i) => i.severity === "BLOCKING") ?? [];
                          const notes = line.issues?.filter((i) => i.severity !== "BLOCKING") ?? [];
                          const isSelectedInInspector = selectedLineKey === key;
                          // D-125 — a pre-existing, already-published mission is never modified by
                          // generate() (backend R-01): shown as the existing reality, not editable here.
                          const lockedExisting = !isModification && !!line.existingMissionStatus && line.existingMissionStatus !== "DRAFT";
                          const editability = editabilityOf(line);
                          // D-165 — a saved mission past OPEN/ASSIGNED shows its real status
                          // (e.g. « OK · En cours ») inside the coverage badge.
                          const startedLabel = isModification && line.existingMissionStatus && !["OPEN", "ASSIGNED", "CANCELLED", "DRAFT"].includes(line.existingMissionStatus)
                            ? MISSION_STATUS_LABELS[line.existingMissionStatus] ?? line.existingMissionStatus
                            : null;
                          // D-165 — an edited line says what is still published until it is saved.
                          const base = dirty ? baseByKey.get(key) : undefined;
                          const previousLabel = base && (base.status !== line.status || base.instrumentistId !== line.instrumentistId)
                            ? `${isModification ? "Publié" : "Avant"} : ${STATUS_TOKENS[base.status].label}${base.instrumentistName && base.instrumentistId !== line.instrumentistId ? ` · ${base.instrumentistName}` : ""}`
                            : null;
                          return (
                            <React.Fragment key={lIdx}>
                            <Stack
                              data-testid={`line-${key}`} direction="row" alignItems="center" spacing={1.5}
                              onClick={lockedExisting ? undefined : () => { setSelectedLineKey(key); setIsCreatingMission(false); setAdding(null); }}
                              sx={{
                                px: 2, py: 1.1, borderTop: `1px solid ${planningV2Colors.divider}`, cursor: "pointer", flexWrap: { xs: "wrap", md: "nowrap" }, rowGap: 0.75,
                                bgcolor: isSelectedInInspector ? accent.bg : severityOf(line.status) === "crit" ? "#FBF2F1" : "transparent",
                                borderLeft: isSelectedInInspector ? `3px solid ${accent.main}` : "3px solid transparent",
                                ...(lockedExisting ? { cursor: "default" } : {}),
                              }}
                            >
                              <Checkbox
                                size="small"
                                disabled={lockedExisting || !editability.instrumentist || constructionLocked}
                                checked={selectedKeys.has(key)}
                                onClick={(e) => e.stopPropagation()}
                                onChange={() => toggleSelected(key)}
                                sx={{ p: 0, flex: "none" }}
                              />
                              <Box sx={{ width: 6, height: 6, borderRadius: "999px", bgcolor: tokens.dot, flex: "none" }} />
                              <Typography sx={{ fontSize: 12.5, color: planningV2Colors.textBody, minWidth: 90 }} noWrap>{line.siteName ?? "—"}</Typography>
                              <Box sx={{ minWidth: 100, maxWidth: 128, flex: "none" }}>
                                <Typography sx={{ fontSize: 12.5, color: planningV2Colors.textStrong, fontVariantNumeric: "tabular-nums" }}>
                                  {line.startTime}–{line.endTime}
                                </Typography>
                                {/* D-156 — server-computed multi-room group; once the instrumentist is
                                    edited locally the server decides again on save (an explicit
                                    assignment counts as confirmation). */}
                                {!("instrumentistId" in (editedLines.get(key) ?? {})) && !line.checking && line.multiRoomCount != null && line.multiRoomCount > 1 && (
                                  multiRoomPending(line) ? (
                                    <Box data-testid="multi-room-required" sx={{ lineHeight: 1.2 }}>
                                      <Typography
                                        title={`Les postes proposent la même personne sur ${line.multiRoomCount} missions simultanées : confirmez cette affectation commune, ou répartissez / laissez à pourvoir certaines missions, avant de déployer.`}
                                        component="span"
                                        sx={{ fontSize: 10.5, fontWeight: 700, color: planningV2Colors.warnFg, lineHeight: 1.2 }}
                                      >
                                        Multi-salles — affectation à confirmer
                                      </Typography>{" "}
                                      <Box
                                        component="button" type="button" data-testid="multi-room-confirm"
                                        onClick={(e: React.MouseEvent) => { e.stopPropagation(); construction.confirmMultiRoom([line.multiRoomGroupKey!]); }}
                                        sx={{ border: 0, background: "none", p: 0, cursor: "pointer", fontFamily: "inherit", fontSize: 10.5, fontWeight: 800, color: planningV2Colors.brand, textDecoration: "underline" }}
                                      >
                                        Confirmer
                                      </Box>
                                    </Box>
                                  ) : (
                                    <Typography
                                      data-testid="multi-room-chip"
                                      title={`${line.multiRoomCount} missions simultanées confiées à la même personne : une seule prestation (présence et encodage communs).`}
                                      sx={{ fontSize: 10.5, fontWeight: 700, color: planningV2Colors.brand, lineHeight: 1.2 }}
                                    >
                                      Multi-salles · {line.multiRoomCount} missions
                                      {line.multiRoomConfirmation === "CONFIRMED" || multiRoomConfirmedHere(line) ? " · confirmée" : ""}
                                    </Typography>
                                  )
                                )}
                              </Box>
                              <Stack
                                direction="row" alignItems="center" spacing={0.9}
                                // D-152 — a blocked line keeps its instrumentist's name visible (the post stays identifiable).
                                sx={{ flex: { xs: "1 1 150px", md: line.blockedReason ? "1 1 auto" : 1 }, minWidth: 0, overflow: "hidden" }}
                              >
                                {line.status === "SKIPPED" ? (
                                  // Chirurgien absent — there is no post to cover: never the old
                                  // instrumentist, never "À pourvoir" (which implies a slot to
                                  // fill), never an assignment affordance. See docs/decisions.md.
                                  <Typography sx={{ fontSize: 12.5, color: planningV2Colors.textSecondary }}>/</Typography>
                                ) : line.instrumentistName ? (
                                  <Stack
                                    // D-165 — the name never collapses to its avatar behind the chips.
                                    direction="row" alignItems="center" spacing={0.9} sx={{ minWidth: 72, opacity: line.blockedReason ? 0.5 : 1 }}
                                    aria-label={line.blockedReason ? `${line.instrumentistName} — Bloqué, instrumentiste incompatible avec le chirurgien` : undefined}
                                  >
                                    <PersonAvatar name={line.instrumentistName} photoUrl={resolveApiAssetUrl(line.instrumentistPhotoPath)} size="xs" />
                                    <Typography sx={{ fontSize: 12.5, color: planningV2Colors.textStrong }} noWrap>{line.instrumentistName}</Typography>
                                  </Stack>
                                ) : (
                                  <>
                                    <EmptyAvatar size={22} />
                                    <Typography sx={{ fontSize: 12, fontWeight: 600, fontStyle: "italic", color: planningV2Colors.warnFg }}>
                                      À pourvoir
                                    </Typography>
                                  </>
                                )}
                                {line.status !== "SKIPPED" && !lockedExisting && !dirty && (
                                  <EditOutlinedIcon sx={{ fontSize: 13, color: planningV2Colors.textSecondary, flex: "none" }} />
                                )}
                                {/* D-198 — what the manager did on this occurrence, never a new status. */}
                                {!isModification && !line.removed && (line.manual ? (
                                  <Chip label="Ajout manuel" size="small" data-testid="line-manual" title="Poste ponctuel, sans poste récurrent." sx={{ height: 18, fontSize: 10, fontWeight: 700, bgcolor: "#EEF3FB", color: planningV2Colors.brand, flex: "none" }} />
                                ) : line.modified && (
                                  <Chip
                                    label="Modifié" size="small" data-testid="line-modified" title="Différent du poste récurrent, pour cette date uniquement."
                                    sx={{ height: 18, fontSize: 10, fontWeight: 700, bgcolor: planningV2Colors.warnBg, color: planningV2Colors.warnFg, flex: "none" }}
                                  />
                                ))}
                                {!line.removed && notes.length > 0 && (
                                  <Tooltip title={notes.map((n) => n.message).join(" ")}>
                                    <InfoOutlinedIcon aria-label={notes.map((n) => n.message).join(" ")} sx={{ fontSize: 15, flex: "none", color: notes.some((n) => n.severity === "WARNING") ? planningV2Colors.warnFg : planningV2Colors.textSecondary }} />
                                  </Tooltip>
                                )}
                                {lockedExisting && (
                                  <Chip
                                    label="Mission existante — conservée" size="small"
                                    title="Mission déjà publiée avant la génération : la génération ne la modifie jamais."
                                    sx={{ height: 18, fontSize: 10, fontWeight: 700, bgcolor: "#EEF3FB", color: planningV2Colors.brand, flex: "none" }}
                                  />
                                )}
                                {line.pendingOfferName && (
                                  <Chip
                                    label={`Demande envoyée · ${line.pendingOfferName}`} size="small"
                                    title="En attente de sa réponse — la mission n'est pas encore couverte."
                                    sx={{ height: 18, fontSize: 10, fontWeight: 700, bgcolor: "#EEF3FB", color: planningV2Colors.brand, flex: "none" }}
                                  />
                                )}
                                {line.offerDeclinedByName && (
                                  <Chip
                                    label={`Refusée par ${line.offerDeclinedByName}`} size="small"
                                    sx={{ height: 18, fontSize: 10, fontWeight: 700, bgcolor: planningV2Colors.warnBg, color: planningV2Colors.warnFg, flex: "none" }}
                                  />
                                )}
                                {dirty && (
                                  <Chip
                                    label="Édité" size="small"
                                    data-testid="line-edited"
                                    // D-165 — what is still published/saved until this edit is applied.
                                    title={`${previousLabel ? `${previousLabel}. ` : ""}${isModification ? "Modification locale — rien n'est publié avant « Redéployer »." : "Modification locale, pas encore enregistrée."}`}
                                    onDelete={(e) => { e.stopPropagation(); handleResetLine(key); }}
                                    sx={{ height: 18, fontSize: 10, fontWeight: 700, bgcolor: planningV2Colors.warnBg, color: planningV2Colors.warnFg, flex: "none" }}
                                  />
                                )}
                              </Stack>
                              <Box sx={{
                                display: "inline-flex", alignItems: "center", gap: 0.6, fontSize: 11.5, fontWeight: 700,
                                color: tokens.fg, bgcolor: tokens.bg, px: 1, py: 0.4, borderRadius: planningV2Radii.pill, width: "fit-content", flex: "none",
                                // D-152 — the long blocked label wraps instead of covering the instrumentist's name.
                                ...(line.blockedReason ? { flex: "0 1 auto", minWidth: 0, maxWidth: 135, lineHeight: 1.25 } : {}),
                              }}>
                                <Box sx={{ width: 6, height: 6, borderRadius: "999px", bgcolor: tokens.dot }} />
                                {tokens.label}
                                {startedLabel && (
                                  <Box
                                    component="span" data-testid="line-mission-status"
                                    title={editability.schedule ? "Mission commencée : seuls ses horaires prévus du jour peuvent être corrigés." : "Mission commencée : plus modifiable depuis le planning."}
                                    sx={{ fontWeight: 600, color: planningV2Colors.textStrong }}
                                  >
                                    · {startedLabel}
                                  </Box>
                                )}
                              </Box>
                            </Stack>
                            {!line.checking && !line.removed && !line.blockedReason && blocking.length > 0 && (
                              <Typography data-testid="line-blocking" sx={{ px: 2, pb: 1, pl: 6.5, fontSize: 11.5, color: "#A8554F", bgcolor: isSelectedInInspector ? accent.bg : "#FBF2F1" }}>
                                {blocking.map((b) => b.message).join(" ")}
                              </Typography>
                            )}
                            </React.Fragment>
                          );
                        })}
                      </Box>
                    ))}
                  </Box>
                </Box>
              ))}
            </Stack>
          )}

          <Stack direction="row" justifyContent="space-between" alignItems="center" spacing={1.5} flexWrap="wrap" sx={{ mt: 2.25 }}>
            <Typography sx={{ fontSize: 12.5, color: planningV2Colors.textMuted }}>
              {lines.length} poste{lines.length > 1 ? "s" : ""} analysé{lines.length > 1 ? "s" : ""}
              {severityCounts.info + severityCounts.crit > 0
                ? ` · ${severityCounts.info + severityCounts.crit} à corriger avant déploiement`
                : ""}
            </Typography>
            <Stack direction="row" spacing={1.25}>
              {!isModification && (
                <Button disabled={constructionBusy} onClick={() => confirmDiscard(construction.pendingCount, resetGen)} sx={{ height: 40, px: 2, borderRadius: planningV2Radii.button, border: "1px solid #DDE2E8", color: planningV2Colors.textStrong, textTransform: "none", fontWeight: 600 }}>
                  Recommencer
                </Button>
              )}
              {isModification ? (
                <>
                  <Button
                    disabled={verifyConflictsMutation.isPending}
                    onClick={() => verifyConflictsMutation.mutate()}
                    startIcon={verifyConflictsMutation.isPending ? <CircularProgress size={15} /> : <ShieldOutlinedIcon sx={{ fontSize: 17 }} />}
                    sx={{ height: 40, px: 2, borderRadius: planningV2Radii.button, border: "1px solid #DDE2E8", color: planningV2Colors.textStrong, textTransform: "none", fontWeight: 600 }}
                  >
                    Vérifier les conflits
                  </Button>
                  <Button
                    onClick={() => setResendDialogOpen(true)}
                    sx={{ height: 40, px: 2, borderRadius: planningV2Radii.button, border: "1px solid #DDE2E8", color: planningV2Colors.textStrong, textTransform: "none", fontWeight: 600 }}
                  >
                    Renvoyer le planning…
                  </Button>
                  <Button
                    variant="contained" disableElevation disabled={applyModsMutation.isPending || dirtyCount + newLines.length === 0}
                    onClick={() => runOnce(applyModsMutation)}
                    startIcon={<RocketLaunchOutlinedIcon />}
                    sx={{ height: 40, px: 2.25, borderRadius: planningV2Radii.button, textTransform: "none", fontWeight: 600, bgcolor: accent.main, boxShadow: planningV2Shadows.button, "&:hover": { bgcolor: accent.hover } }}
                  >
                    Redéployer
                  </Button>
                </>
              ) : !generated ? (
                construction.versionIds !== null ? (
                  <Tooltip title={draftScopeNeedsConfirmation ? "Confirmez d'abord le périmètre de ce brouillon (voir le bandeau ci-dessus)." : ""}>
                    <span>
                      <Button
                        variant="contained" disableElevation disabled={draftScopeNeedsConfirmation || saveBlocked} onClick={() => runOnce(saveDraftMutation)}
                        sx={{ height: 40, px: 2.25, borderRadius: planningV2Radii.button, textTransform: "none", fontWeight: 600, bgcolor: planningV2Colors.brand, boxShadow: planningV2Shadows.button, "&:hover": { bgcolor: planningV2Colors.brandHover } }}
                      >
                        {saveDraftMutation.isPending ? "Enregistrement…" : "Enregistrer les modifications"}
                      </Button>
                    </span>
                  </Tooltip>
                ) : (
                  <Button
                    variant="contained" disableElevation disabled={saveBlocked || selectionMoved} onClick={() => runOnce(generateMutation)}
                    sx={{ height: 40, px: 2.25, borderRadius: planningV2Radii.button, textTransform: "none", fontWeight: 600, bgcolor: planningV2Colors.brand, boxShadow: planningV2Shadows.button, "&:hover": { bgcolor: planningV2Colors.brandHover } }}
                  >
                    {dirtyCount > 0 ? "Générer avec modifications" : "Générer les missions"}
                  </Button>
                )
              ) : pendingDraftEdits > 0 ? (
                // A9 — edits after generation are saved onto the draft first, never lost.
                <Button
                  variant="contained" disableElevation disabled={draftScopeNeedsConfirmation || saveBlocked} onClick={() => runOnce(saveDraftMutation)}
                  data-testid="save-draft-before-deploy"
                  sx={{ height: 40, px: 2.25, borderRadius: planningV2Radii.button, textTransform: "none", fontWeight: 600, bgcolor: planningV2Colors.brand, boxShadow: planningV2Shadows.button, "&:hover": { bgcolor: planningV2Colors.brandHover } }}
                >
                  {saveDraftMutation.isPending ? "Enregistrement…" : "Enregistrer les modifications"}
                </Button>
              ) : (
                <Button
                  variant="contained" disableElevation disabled={constructionBusy || deployBlockedByMultiRoom} onClick={() => runOnce(deployMutation)}
                  startIcon={<RocketLaunchOutlinedIcon />}
                  sx={{ height: 40, px: 2.25, borderRadius: planningV2Radii.button, textTransform: "none", fontWeight: 600, bgcolor: planningV2Colors.brand, boxShadow: planningV2Shadows.button, "&:hover": { bgcolor: planningV2Colors.brandHover } }}
                >
                  {deployMutation.isPending ? "Déploiement…" : "Déployer le planning"}
                </Button>
              )}
            </Stack>
          </Stack>

          {selectionMoved && !generated && !isDraft && (
            <Typography data-testid="selection-moved" sx={{ mt: 1.5, fontSize: 12.5, fontWeight: 600, color: planningV2Colors.warnFg }}>
              Le site ou les mois sélectionnés ont changé : relancez « Prévisualiser » avant de générer.
            </Typography>
          )}

          {pendingMultiRoomGroups > 0 && (
            <Typography data-testid="multi-room-pending" sx={{ mt: 1.5, fontSize: 12.5, fontWeight: 600, color: planningV2Colors.warnFg }}>
              {`${pendingMultiRoomGroups} affectation(s) multi-salles proposée(s) par les postes à confirmer, répartir ou laisser à pourvoir avant de déployer (« Confirmer » sur la ligne, ou sélectionnez plusieurs dates).`}
            </Typography>
          )}

          {pendingDraftEdits > 0 && (
            <Typography data-testid="pending-draft-edits" sx={{ mt: 1.5, fontSize: 12.5, fontWeight: 600, color: planningV2Colors.warnFg }}>
              {`${pendingDraftEdits} modification(s) faite(s) après la génération ne sont pas encore dans le brouillon : enregistrez-les avant de déployer, ou réinitialisez-les.`}
            </Typography>
          )}

          {generated && !isModification && (
            <Typography sx={{ mt: 1.5, fontSize: 12.5, color: planningV2Colors.textMuted }}>
              Au déploiement, chaque chirurgien et chaque instrumentiste reçoit son planning par e-mail.
            </Typography>
          )}
        </Box>

        {!isModification && (
          <ConstructionInspector
            options={constructionOptions}
            line={selectedLine}
            isAdjusted={!!selectedLineKey && construction.isAdjusted(selectedLineKey)}
            isDraft={construction.versionIds !== null}
            instrumentistOptions={instrumentistOptionsForSelected}
            rosterLoading={!!selectedLine && selectedLineRosterQuery.isLoading}
            nonAffiliatedCount={selectedPicker?.nonAffiliatedCount ?? 0}
            showNonAffiliated={showNonAffiliated}
            onShowNonAffiliatedChange={setShowNonAffiliated}
            freedInstrumentists={freedForSelected}
            readOnly={constructionLocked}
            readOnlyHint={draftScopeNeedsConfirmation ? "Confirmez d'abord le périmètre de ce brouillon." : "Déploiement en cours…"}
            adding={adding}
            dateRange={constructionRange}
            onEdit={(patch) => selectedLine && construction.change([selectedLine], (map, l) => editLine(map, l, patch))}
            onRestore={() => selectedLine && construction.change([selectedLine], restoreLine)}
            onDiscard={() => selectedLineKey && construction.changeByKey(selectedLineKey, (map) => discardAdjustment(map, selectedLineKey))}
            onRemove={() => selectedLine && construction.change([selectedLine], removeLine)}
            onPutBack={() => selectedLine && construction.change([selectedLine], putBackLine)}
            onKeepChange={(issue) => selectedLineKey && construction.changeByKey(selectedLineKey, (map) => confirmChange(map, selectedLineKey, issue.field as keyof PlanningLineValues, issue.current))}
            onDropChange={(issue) => selectedLineKey && construction.changeByKey(selectedLineKey, (map) => dropChange(map, selectedLineKey, issue.field as keyof PlanningLineValues))}
            onStartAdd={openAddition}
            onAdd={handleAdd}
            onCancelAdd={() => setAdding(null)}
          />
        )}
        {isModification && <Inspector
          line={selectedLine}
          isDirty={!!selectedLineKey && editedLines.has(selectedLineKey)}
          instrumentistOptions={instrumentistOptionsForSelected}
          freedInstrumentists={freedForSelected}
          absencesLoading={!!selectedLine && selectedLineRosterQuery.isLoading}
          accent={accent}
          onInstrumentistChange={(newId) => selectedLine && handleInstrumentistChange(selectedLine, newId)}
          onScheduleChange={(patch) => selectedLine && handleScheduleChange(selectedLine, patch)}
          onCancelMission={() => selectedLine && handleCancelMission(selectedLine)}
          onReleaseMission={() => selectedLine && handleReleaseMission(selectedLine)}
          onReset={() => selectedLineKey && handleResetLine(selectedLineKey)}
          editability={selectedLine ? editabilityOf(selectedLine) : undefined}
          conflictMessage={selectedConflictMessage}
          showNonAffiliated={showNonAffiliated}
          onShowNonAffiliatedChange={setShowNonAffiliated}
          nonAffiliatedCount={selectedPicker?.nonAffiliatedCount ?? 0}
          previousLine={selectedLine && selectedLineKey && editedLines.has(selectedLineKey) ? baseByKey.get(selectedLineKey) ?? null : null}
          isCreating={isCreatingMission}
          surgeonOptions={surgeonOptions}
          siteOptions={siteOptionsForCreate}
          onStartCreate={handleStartCreate}
          onSubmitCreate={handleSubmitCreate}
          onCancelCreate={handleCancelCreate}
        />}
        </Stack>
      )}

      {/* Deployed success */}
      {deployed && (
        <Box sx={{ bgcolor: "#fff", border: "1px solid #BCE9D6", borderRadius: planningV2Radii.cardLg, p: 5, textAlign: "center", boxShadow: planningV2Shadows.card }}>
          <Box sx={{ width: 52, height: 52, borderRadius: planningV2Radii.pill, bgcolor: "#EFFAF5", display: "flex", alignItems: "center", justifyContent: "center", mx: "auto", mb: 1.75 }}>
            <CheckCircleOutlinedIcon sx={{ fontSize: 26, color: "#2C7D5F" }} />
          </Box>
          <Typography sx={{ fontSize: 16, fontWeight: 700 }}>Planning déployé pour {monthsLabel}</Typography>
          <Typography sx={{ fontSize: 13, color: planningV2Colors.textMuted, mt: 0.75, mb: 2, maxWidth: 420, mx: "auto" }}>
            Les missions sont publiées et les instrumentistes notifiées. Les postes sans instrumentiste sont ouverts en missions disponibles.
          </Typography>
          <Button
            onClick={resetGen}
            sx={{ height: 38, px: 2.25, borderRadius: planningV2Radii.button, bgcolor: planningV2Colors.textTitle, color: "#fff", textTransform: "none", fontWeight: 600, "&:hover": { bgcolor: "#243240" } }}
          >
            Générer d'autres mois
          </Button>
        </Box>
      )}

    </Box>
  );
}

function Stepper({ stepIndex }: { stepIndex: number }) {
  const steps = ["Prévisualiser", "Générer les missions", "Déployer"];
  return (
    <Stack direction="row" alignItems="center" useFlexGap spacing={1} sx={{ mb: 3, flexWrap: "wrap" }}>
      {steps.map((label, i) => {
        const state = i < stepIndex ? "done" : i === stepIndex ? "active" : "todo";
        return (
          <React.Fragment key={label}>
            <Stack
              direction="row" alignItems="center" spacing={1}
              sx={{
                px: 1.5, py: 0.75, borderRadius: planningV2Radii.pill, fontSize: 12.5, fontWeight: 700, whiteSpace: "nowrap",
                color: state === "todo" ? planningV2Colors.textSecondary : "#fff",
                bgcolor: state === "todo" ? "#F1F4F7" : planningV2Colors.brand,
              }}
            >
              <Box sx={{
                width: 18, height: 18, borderRadius: "999px", display: "flex", alignItems: "center", justifyContent: "center",
                fontSize: 11, fontWeight: 700, bgcolor: state === "todo" ? "#E7EBEF" : "rgba(255,255,255,.25)",
                color: state === "todo" ? planningV2Colors.textSecondary : "#fff",
              }}>
                {i + 1}
              </Box>
              <Typography component="span" sx={{ fontSize: 12.5, fontWeight: 700, color: state === "todo" ? planningV2Colors.textSecondary : "#fff" }}>
                {label}
              </Typography>
            </Stack>
            {i < steps.length - 1 && (
              <Box sx={{ display: { xs: "none", sm: "block" }, flex: 1, height: 2, maxWidth: 40, borderRadius: "999px", bgcolor: i < stepIndex ? planningV2Colors.brand : "#E7EBEF" }} />
            )}
          </React.Fragment>
        );
      })}
    </Stack>
  );
}

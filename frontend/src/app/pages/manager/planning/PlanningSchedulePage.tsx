import * as React from "react";
import {
  Alert, Box, Button, Checkbox, Chip, CircularProgress,
  Dialog, DialogActions, DialogContent, DialogContentText, DialogTitle,
  ListSubheader, MenuItem, Paper, Select, Stack, ToggleButton, ToggleButtonGroup,
  Table, TableBody, TableCell, TableContainer, TableHead, TableRow, TextField,
  Link, Tooltip, Typography,
} from "@mui/material";
import { Link as RouterLink } from "react-router-dom";
import LockOpenIcon   from "@mui/icons-material/LockOpen";
import BlockIcon      from "@mui/icons-material/Block";
import SwapHorizIcon  from "@mui/icons-material/SwapHoriz";
import { useMutation, useQuery, useQueryClient } from "@tanstack/react-query";
import { fetchAllMissions } from "../../../features/missions/api/missions.api";
import { dispatchMission, invalidateOperationalPlanning } from "../../../features/missions/dispatch/missionDispatch.api";
import type { Mission, MissionStatus } from "../../../features/missions/api/missions.types";
import { fetchSites } from "../../../features/sites/api/sites.api";
import { useToast } from "../../../ui/toast/useToast";
import {
  releaseMission, extractErrorV2,
} from "../../../features/planning-v2/api/planningV2.api";
import { CoverageBanner }      from "../../../features/planning-v2/components/CoverageBanner";
import { MissionHistoryDrawer } from "../../../features/planning-v2/components/MissionHistoryDrawer";
import { CancelMissionDialog }  from "../../../features/missions/cancellation/CancelMissionDialog";
import { ChangeInstrumentistDialog } from "../../../features/missions/reassignment/ChangeInstrumentistDialog";
import { BatchReassignmentDialog } from "../../../features/missions/reassignment/BatchReassignmentDialog";
import { useRosterEligibility, type RosterSlot } from "../../../features/planning-v2/api/useRosterEligibility";
import { groupCandidatesForPicker } from "../../../features/planning-v2/api/candidatePickerGroups";
import { NonAffiliatedToggle } from "../../../features/planning-v2/components/NonAffiliatedToggle";
import { candidateGhostLabel } from "../../../features/planning-v2/api/eligibilityReasons";
import { OPERATIONAL_LIVE_QUERY_OPTIONS } from "../../../features/missions/sync/liveQueryOptions";

// ── Helpers ───────────────────────────────────────────────────────────────────

/**
 * Display only — the calendar week a date belongs to: its Monday (YYYY-MM-DD, sort key, never
 * crosses a year change badly) and its ISO number (label). D-197: no parity is ever derived from
 * it — the rotations are a continuous alternation decided by the server.
 */
export function calendarWeekOf(dateStr: string): { monday: string; number: number } {
  const d = new Date(Date.UTC(
    +dateStr.slice(0, 4), +dateStr.slice(5, 7) - 1, +dateStr.slice(8, 10),
  ));
  const day = d.getUTCDay() || 7;
  const monday = new Date(d);
  monday.setUTCDate(d.getUTCDate() - day + 1);
  d.setUTCDate(d.getUTCDate() + 4 - day);
  const y0 = new Date(Date.UTC(d.getUTCFullYear(), 0, 1));
  return {
    monday: monday.toISOString().slice(0, 10),
    number: Math.ceil(((d.getTime() - y0.getTime()) / 86_400_000 + 1) / 7),
  };
}

function formatDate(dateStr: string): string {
  return new Date(dateStr + "T00:00:00").toLocaleDateString("fr-BE", {
    day: "2-digit", month: "2-digit", year: "numeric",
  });
}
function formatDateShort(dateStr: string): string {
  return new Date(dateStr + "T00:00:00").toLocaleDateString("fr-BE", {
    day: "2-digit", month: "2-digit",
  });
}
function getDayName(dateStr: string): string {
  const s = new Date(dateStr + "T00:00:00").toLocaleDateString("fr-BE", { weekday: "long" });
  return s.charAt(0).toUpperCase() + s.slice(1);
}
function getPeriod(startTime: string, endTime: string): string {
  const startsMorning = parseInt(startTime.split(":")[0], 10) < 12;
  // Recette D-156 : une mission 07:45–18:00 n'est pas « Matin » — elle couvre la journée.
  if (startsMorning && endTime > "13:30") return "Journée";
  return startsMorning ? "Matin" : "Après-midi";
}
function displayName(u: { firstname?: string | null; lastname?: string | null; email?: string } | null | undefined): string {
  if (!u) return "—";
  const n = `${u.firstname ?? ""} ${u.lastname ?? ""}`.trim();
  return n || u.email || "—";
}

// ── Mission → row ─────────────────────────────────────────────────────────────

interface ScheduleRow {
  missionId:          number;
  date:               string;
  surgeonName:        string;
  missionType:        "BLOCK" | "CONSULTATION";
  startTime:          string;
  endTime:            string;
  instrumentistId:    number | null;
  instrumentistName:  string | null;
  siteId:             number | null;
  siteName:           string | null;
  status:             MissionStatus;
  canEdit:            boolean;
  canRelease:         boolean;
  canCancel:          boolean;
  /** D-182 — annulation impossible : bouton désactivé avec cette raison (serveur). */
  cancelBlockedReason: string | null;
  canReassign:        boolean;
}

function toRow(m: Mission): ScheduleRow {
  const date      = m.startAt.slice(0, 10);
  const startTime = m.startAt.slice(11, 16);
  const endTime   = m.endAt.slice(11, 16);
  const status    = (m.status ?? "OPEN") as MissionStatus;
  return {
    missionId:         m.id,
    date,
    surgeonName:       displayName(m.surgeon),
    missionType:       m.type,
    startTime,
    endTime,
    instrumentistId:   m.instrumentist?.id ?? null,
    instrumentistName: m.instrumentist ? displayName(m.instrumentist) : null,
    siteId:            m.site?.id ?? null,
    // D-156 — libellé de salle facultatif affiché avec le site.
    siteName:          m.site?.name ? `${m.site.name}${m.roomLabel ? ` · ${m.roomLabel}` : ""}` : null,
    status,
    canEdit:    status === "OPEN",
    canRelease: status === "ASSIGNED",
    // D-182 — servi par le backend (OPEN, ASSIGNED, mission du jour commencée…), jamais
    // déduit du statut : plus besoin de remettre la mission au pool avant de l'annuler.
    canCancel:  (m.allowedActions ?? []).includes("cancel"),
    // D-182 — mission facturée, clôturée, prestation multi-salles… : jamais une opération
    // engagée puis refusée, l'action est désactivée avec la raison du serveur.
    cancelBlockedReason: !(m.allowedActions ?? []).includes("cancel") && m.cancellation?.blockedReason
      && m.cancellation.blockedReason.code !== "CANCELLATION_NOT_POSSIBLE"
      ? m.cancellation.blockedReason.message
      : null,
    // D-181 — servi par le backend (y compris une mission du jour déjà commencée), jamais déduit du statut.
    canReassign: (m.allowedActions ?? []).includes("reassign"),
  };
}

// ── Dates ─────────────────────────────────────────────────────────────────────

/** YYYY-MM-DD of the browser's local calendar day (never the UTC day). */
function toLocalYmd(d: Date): string {
  const p = (n: number) => String(n).padStart(2, "0");
  return `${d.getFullYear()}-${p(d.getMonth() + 1)}-${p(d.getDate())}`;
}

/** The calendar day after `ymd` — turns an inclusive "Au" date into the API's exclusive `to`. */
function nextLocalYmd(ymd: string): string {
  const [y, m, d] = ymd.split("-").map(Number);
  return toLocalYmd(new Date(y, m - 1, d + 1));
}

// ── Grouping ──────────────────────────────────────────────────────────────────

interface DayGroup  { date: string; rows: ScheduleRow[] }
interface WeekGroup { monday: string; weekNumber: number; label: string; days: DayGroup[] }

function groupRows(rows: ScheduleRow[]): WeekGroup[] {
  const byDate: Record<string, ScheduleRow[]> = {};
  for (const r of rows) (byDate[r.date] ??= []).push(r);

  for (const date of Object.keys(byDate)) {
    byDate[date].sort((a, b) => {
      const nc = a.surgeonName.localeCompare(b.surgeonName, "fr");
      if (nc !== 0) return nc;
      return (parseInt(a.startTime, 10) < 12 ? 0 : 1) - (parseInt(b.startTime, 10) < 12 ? 0 : 1);
    });
  }

  const byWeek: Record<string, WeekGroup> = {};
  for (const date of Object.keys(byDate).sort()) {
    const { monday, number } = calendarWeekOf(date);
    if (!byWeek[monday]) byWeek[monday] = { monday, weekNumber: number, label: "", days: [] };
    byWeek[monday].days.push({ date, rows: byDate[date] });
  }
  for (const wg of Object.values(byWeek)) {
    const first = wg.days[0].date;
    const last  = wg.days[wg.days.length - 1].date;
    wg.label = `Semaine ${wg.weekNumber}  —  du ${formatDateShort(first)} au ${formatDate(last)}`;
  }
  // Chronological (by Monday): 2026-W53 (with 1 January 2027) comes before 2027-W01.
  return Object.values(byWeek).sort((a, b) => a.monday.localeCompare(b.monday));
}

// ── Status config ─────────────────────────────────────────────────────────────

const STATUS_LABEL: Record<string, {
  label: string;
  color: "default" | "info" | "success" | "warning" | "error" | "primary" | "secondary";
  sx?: object;
}> = {
  DRAFT:       { label: "Brouillon",  color: "default"   },
  OPEN:        { label: "À réserver", color: "info"      },
  ASSIGNED:    { label: "Assigné",    color: "success"   },
  // Recette D-156 — absents, ces statuts (désormais chargés, lot 1) retombaient sur « À réserver ».
  IN_PROGRESS:          { label: "En cours",          color: "success" },
  ENCODING_IN_PROGRESS: { label: "Encodage en cours", color: "warning" },
  DECLARED:    { label: "Déclaré",    color: "warning"   },
  REJECTED:    { label: "Rejeté",     color: "error"     },
  SUBMITTED:   { label: "Soumis",     color: "primary"   },
  VALIDATED:   { label: "Validé",     color: "secondary" },
  CLOSED:      { label: "Clôturé",    color: "default"   },
  CANCELLED:   { label: "Annulé",     color: "default",  sx: { bgcolor: "#616161", color: "#fff" } },
};

// ── InstrumentistCell ─────────────────────────────────────────────────────────

function ScheduleInstrumentistCell({
  row, onUpdated,
}: {
  row:            ScheduleRow;
  onUpdated:      (missionId: number, instId: number | null, name: string | null) => void;
}) {
  const toast = useToast();
  const queryClient = useQueryClient();

  // D-102 — real-time eligibility for this mission's exact slot (STRICT_ASSIGNMENT: this
  // is a direct assign, same policy the backend guard applies on assign-instrumentist).
  // Never recomputed client-side — the backend roster is the sole source of truth.
  const slot: RosterSlot | null = row.canEdit
    ? { siteId: row.siteId, date: row.date, startTime: row.startTime, endTime: row.endTime, excludeMissionId: row.missionId }
    : null;
  const rosterQuery = useRosterEligibility(slot, "STRICT_ASSIGNMENT");
  const candidates = rosterQuery.data?.candidates ?? null;
  // D-196 — sections from the server's pickerGroup; non-affiliated hidden unless asked for
  // (the current instrumentist always stays listed).
  const [showNonAffiliated, setShowNonAffiliated] = React.useState(false);
  const picker = candidates ? groupCandidatesForPicker(candidates, true) : null;

  // D-156 lot 1 — only OPEN rows are editable here (canEdit). An OPEN mission is published:
  // assigning it is the DIRECT dispatch (POST /assign-directly — audit, notification,
  // OPEN → ASSIGNED), never the DRAFT-only /assign-instrumentist, which always answered
  // 409 MISSION_NOT_DRAFT on this screen.
  const assignMutation = useMutation({
    mutationFn: ({ instrumentistId }: { instrumentistId: number }) =>
      dispatchMission(row.missionId, { mode: "DIRECT", instrumentistId }),
    onSuccess: (_d, { instrumentistId }) => {
      const name = candidates?.find((c) => c.id === instrumentistId)?.name ?? null;
      onUpdated(row.missionId, instrumentistId, name);
      void invalidateOperationalPlanning(queryClient, row.missionId);
      toast.success("Instrumentiste affecté");
    },
    onError: (err) => toast.error(extractErrorV2(err)),
  });

  if (!row.canEdit) {
    return (
      <Typography variant="body2" color={row.instrumentistName ? "text.primary" : "text.disabled"}>
        {row.instrumentistName ?? "—"}
      </Typography>
    );
  }

  return (
    <Select
      size="small"
      value={row.instrumentistId ?? ""}
      onChange={(e) => {
        const val = e.target.value as number | "";
        if (val === "") return;
        assignMutation.mutate({ instrumentistId: val });
      }}
      displayEmpty
      disabled={assignMutation.isPending}
      sx={{
        fontSize: 13,
        "& .MuiSelect-select": { py: "3px", pr: "28px !important" },
        "& fieldset": { border: "none" },
        "&:hover fieldset": { border: "1px solid" },
        "&.Mui-focused fieldset": { border: "1px solid" },
        color: row.instrumentistId ? "text.primary" : "text.disabled",
        minWidth: 120, maxWidth: "100%",
      }}
    >
      <MenuItem value=""><em>Non assigné</em></MenuItem>
      {picker
        ? [
            ...picker.sections.flatMap((section) => {
              const shown = section.candidates.filter((c) => section.group !== "NOT_AFFILIATED" || showNonAffiliated || c.id === row.instrumentistId);
              return shown.length === 0 ? [] : [
                <ListSubheader key={`h-${section.group}`} sx={{ lineHeight: "28px", fontSize: 11 }}>{section.label}</ListSubheader>,
                ...shown.map((c) => (
                  <MenuItem
                    key={c.id}
                    value={c.id}
                    disabled={!c.selectable}
                    aria-disabled={!c.selectable}
                    data-testid={`schedule-instrumentist-option-${c.id}`}
                    sx={{ opacity: c.selectable ? 1 : 0.5 }}
                  >
                    {c.name}{!c.selectable ? ` — ${candidateGhostLabel(c) ?? ""}` : ""}
                  </MenuItem>
                )),
              ];
            }),
            ...(picker.nonAffiliatedCount > 0
              ? [
                  <ListSubheader key="non-affiliated-toggle" onClick={(e) => e.stopPropagation()} onKeyDown={(e) => e.stopPropagation()}>
                    <NonAffiliatedToggle checked={showNonAffiliated} onChange={setShowNonAffiliated} count={picker.nonAffiliatedCount} />
                  </ListSubheader>,
                ]
              : []),
          ]
        : [
            // D-152 (réserve 1) — while the backend roster loads (or if it failed), only the
            // current instrumentist: never the whole list of accounts, never an unchecked choice.
            ...(row.instrumentistId !== null
              ? [<MenuItem key={row.instrumentistId} value={row.instrumentistId}>{row.instrumentistName ?? `#${row.instrumentistId}`}</MenuItem>]
              : []),
            <MenuItem key="roster-pending" disabled data-testid="schedule-instrumentist-roster-pending">
              {rosterQuery.isError ? "Liste des instrumentistes indisponible" : "Chargement des instrumentistes…"}
            </MenuItem>,
          ]}
    </Select>
  );
}

// ── Page ──────────────────────────────────────────────────────────────────────

type StatusFilter = "ALL" | "OPEN" | "ASSIGNED" | "CANCELLED";

export default function PlanningSchedulePage() {
  const queryClient = useQueryClient();
  const toast = useToast();

  // D-156 lot 1 — local calendar dates (toISOString() gave the UTC date: one day off
  // between midnight and 02:00 in Brussels).
  const [from,         setFrom]         = React.useState(() => {
    const d = new Date(); d.setDate(d.getDate() - 7); return toLocalYmd(d);
  });
  const [to,           setTo]           = React.useState(() => {
    const d = new Date(); d.setMonth(d.getMonth() + 1); return toLocalYmd(d);
  });
  const [siteId,       setSiteId]       = React.useState<number | "">("");
  const [versionId,    setVersionId]    = React.useState<number | "">("");
  const [statusFilter, setStatusFilter] = React.useState<StatusFilter>("ALL");
  const [rows,         setRows]         = React.useState<ScheduleRow[]>([]);
  const [loaded,       setLoaded]       = React.useState(false);
  // D-125 — filters actually applied by "Charger le planning". The query is keyed on them
  // and stays enabled afterwards, so any invalidation (a mission created, dispatched,
  // accepted, claimed, declined… anywhere in the app) refreshes this view by itself.
  const [applied,      setApplied]      = React.useState<{ from: string; to: string; siteId: number | "" } | null>(null);

  // Drawer / dialog state
  const [drawerMissionId, setDrawerMissionId]   = React.useState<number | null>(null);
  const [drawerOpen,      setDrawerOpen]        = React.useState(false);

  const [releaseTarget, setReleaseTarget]       = React.useState<number | null>(null);
  const [cancelTarget,  setCancelTarget]        = React.useState<number | null>(null);
  const [reassignTarget, setReassignTarget]     = React.useState<ScheduleRow | null>(null);
  // D-181 — réaffectation multiple (absence imprévue sur plusieurs missions).
  const [selectedIds, setSelectedIds]           = React.useState<number[]>([]);
  // The missions of the operation are fixed when the dialog opens (the selection is cleared once done).
  const [batchIds, setBatchIds]                 = React.useState<number[] | null>(null);

  const sitesQuery = useQuery({ queryKey: ["sites"], queryFn: fetchSites });
  const missionsQuery = useQuery({
    queryKey: ["planning-schedule", applied?.from, applied?.to, applied?.siteId],
    queryFn: async () => {
      // Every page — the API caps at 100 per call (D-125).
      // D-156 lot 1 — "Au" is an inclusive calendar day for the manager, while the API's
      // `to` is an exclusive bound: send the day after, or that whole day was missing.
      const items = await fetchAllMissions({
        from: applied!.from, to: nextLocalYmd(applied!.to),
        ...(applied!.siteId ? { siteId: applied!.siteId as number } : {}),
      });
      return items as Mission[];
    },
    enabled: applied !== null,
    staleTime: 0,
    ...OPERATIONAL_LIVE_QUERY_OPTIONS,
  });

  // Server state → table rows (optimistic mutations below patch `rows` locally, then the
  // invalidation's refetch lands here and replaces them with the backend's truth).
  React.useEffect(() => {
    if (!missionsQuery.data) return;
    // Published planning: DRAFT (never published) and REJECTED are intentionally absent —
    // DRAFTs are counted in the banner below so the manager knows why they are not here.
    const filtered = missionsQuery.data.filter((m) => m.status !== "DRAFT" && m.status !== "REJECTED");
    setRows(filtered.map(toRow));
    setLoaded(true);
  }, [missionsQuery.data]);

  function handleLoad() {
    const same = applied !== null && applied.from === from && applied.to === to && applied.siteId === siteId;
    if (same) {
      void missionsQuery.refetch();
    } else {
      setApplied({ from, to, siteId });
    }
  }

  function handleUpdated(missionId: number, instId: number | null, name: string | null) {
    setRows((prev) =>
      prev.map((r) =>
        r.missionId === missionId
          ? { ...r, instrumentistId: instId, instrumentistName: name }
          : r,
      ),
    );
  }

  function handleRowClick(row: ScheduleRow) {
    setDrawerMissionId(row.missionId);
    setDrawerOpen(true);
  }

  function invalidateCoverage() {
    // D-125 — the whole operational planning (this table, the calendar, coverage…).
    void invalidateOperationalPlanning(queryClient);
  }

  // ── Release mutation ──────────────────────────────────────────────────────

  const releaseMut = useMutation({
    mutationFn: (missionId: number) => releaseMission(missionId),
    onMutate: (missionId) => {
      const prev = rows.find((r) => r.missionId === missionId);
      // Optimistic: ASSIGNED → OPEN, remove instrumentist
      setRows((r) =>
        r.map((row) =>
          row.missionId === missionId
            ? { ...row, status: "OPEN" as MissionStatus, instrumentistId: null, instrumentistName: null,
                canEdit: true, canRelease: false, canCancel: true, cancelBlockedReason: null, canReassign: false }
            : row,
        ),
      );
      return { prev };
    },
    onError: (_e, missionId, ctx) => {
      // Rollback
      if (ctx?.prev) {
        setRows((r) =>
          r.map((row) => (row.missionId === missionId ? ctx.prev! : row)),
        );
      }
      toast.error("Erreur lors de la remise au pool");
    },
    onSuccess: () => {
      toast.success("Mission remise au pool");
      invalidateCoverage();
    },
    onSettled: () => setReleaseTarget(null),
  });

  const filteredRows = statusFilter === "ALL" ? rows : rows.filter((r) => r.status === statusFilter);
  const draftCount = (missionsQuery.data ?? []).filter((m) => m.status === "DRAFT").length;
  const weeks = groupRows(filteredRows);
  const selectable = new Set(rows.filter((r) => r.canReassign).map((r) => r.missionId));
  const selection = selectedIds.filter((id) => selectable.has(id));
  const toggleSelected = (id: number) =>
    setSelectedIds((prev) => (prev.includes(id) ? prev.filter((x) => x !== id) : [...prev, id]));

  return (
    <Stack spacing={3}>
      <Typography variant="h6" fontWeight={700}>Planning publié</Typography>

      {/* Coverage banner — shown when a versionId is provided */}
      {versionId !== "" && <CoverageBanner versionId={versionId as number} />}

      {/* D-156 lot 1 — a manual mission saved as draft exists in Missions but is not part of
          the published planning until it is published: say so instead of leaving it invisible. */}
      {draftCount > 0 && (
        <Alert severity="info" data-testid="schedule-draft-notice">
          {draftCount === 1
            ? "1 mission en brouillon sur cette période n'est pas encore publiée : elle n'apparaît pas dans ce planning."
            : `${draftCount} missions en brouillon sur cette période ne sont pas encore publiées : elles n'apparaissent pas dans ce planning.`}{" "}
          <Link component={RouterLink} to="/app/m/missions?status=DRAFT&period=all">Voir les brouillons dans Missions</Link>
        </Alert>
      )}

      {/* Filters */}
      <Paper variant="outlined" sx={{ p: 2.5, borderRadius: 2 }}>
        <Stack spacing={2}>
          <Stack direction="row" spacing={2} flexWrap="wrap" useFlexGap alignItems="flex-end">
            <TextField
              label="Du" type="date" size="small" value={from}
              onChange={(e) => setFrom(e.target.value)}
              InputLabelProps={{ shrink: true }}
            />
            <TextField
              label="Au" type="date" size="small" value={to}
              onChange={(e) => setTo(e.target.value)}
              InputLabelProps={{ shrink: true }}
            />
            <Select
              value={siteId} onChange={(e) => setSiteId(e.target.value as number | "")}
              displayEmpty size="small" sx={{ minWidth: 160 }}
            >
              <MenuItem value="">Tous les sites</MenuItem>
              {(sitesQuery.data ?? []).map((s: any) => (
                <MenuItem key={s.id} value={s.id}>{s.name}</MenuItem>
              ))}
            </Select>
            <TextField
              label="Version (optionnel)"
              type="number"
              size="small"
              value={versionId}
              onChange={(e) => setVersionId(e.target.value === "" ? "" : Number(e.target.value))}
              InputLabelProps={{ shrink: true }}
              sx={{ width: 140 }}
              inputProps={{ min: 1, "aria-label": "Numéro de version du planning" }}
            />
            <Button
              variant="contained" disableElevation
              onClick={handleLoad}
              disabled={!from || !to || missionsQuery.isFetching}
            >
              {missionsQuery.isFetching ? <CircularProgress size={16} /> : "Charger le planning"}
            </Button>
          </Stack>

          {/* Status filter */}
          <Stack direction="row" alignItems="center" spacing={1} flexWrap="wrap" useFlexGap>
            <Typography variant="caption" color="text.secondary" sx={{ fontWeight: 600 }}>
              Statut :
            </Typography>
            <ToggleButtonGroup
              value={statusFilter}
              exclusive
              onChange={(_e, v) => v && setStatusFilter(v as StatusFilter)}
              size="small"
              aria-label="Filtre par statut"
            >
              <ToggleButton value="ALL"       sx={{ fontSize: 11, py: 0.3, px: 1.5 }}>Tous</ToggleButton>
              <ToggleButton value="OPEN"      sx={{ fontSize: 11, py: 0.3, px: 1.5 }}>Ouverts</ToggleButton>
              <ToggleButton value="ASSIGNED"  sx={{ fontSize: 11, py: 0.3, px: 1.5 }}>Assignés</ToggleButton>
              <ToggleButton value="CANCELLED" sx={{ fontSize: 11, py: 0.3, px: 1.5 }}>Annulés</ToggleButton>
            </ToggleButtonGroup>
          </Stack>
        </Stack>
      </Paper>

      {/* D-181 — réaffectation multiple */}
      {selection.length > 0 && (
        <Stack direction="row" spacing={1.5} alignItems="center" data-testid="schedule-selection-bar">
          <Typography variant="body2" fontWeight={600}>
            {selection.length} mission{selection.length > 1 ? "s" : ""} sélectionnée{selection.length > 1 ? "s" : ""}
          </Typography>
          <Button size="small" variant="contained" disableElevation startIcon={<SwapHorizIcon fontSize="small" />}
            onClick={() => setBatchIds(selection)} data-testid="schedule-batch-reassign">
            Réaffecter la sélection
          </Button>
          <Button size="small" onClick={() => setSelectedIds([])}>Tout désélectionner</Button>
        </Stack>
      )}

      {/* Empty states */}
      {!loaded && !missionsQuery.isFetching && (
        <Box sx={{ display: "flex", flexDirection: "column", alignItems: "center", py: 8, gap: 2 }}>
          <Typography variant="h6" fontWeight={600} color="text.secondary">Aucun planning chargé</Typography>
          <Typography variant="body2" color="text.secondary" textAlign="center" sx={{ maxWidth: 360 }}>
            Sélectionnez une période et cliquez sur <strong>Charger le planning</strong>.
          </Typography>
        </Box>
      )}

      {loaded && filteredRows.length === 0 && (
        <Alert severity="info">
          {rows.length === 0
            ? "Aucune mission publiée sur cette période."
            : "Aucune mission ne correspond au filtre sélectionné."}
        </Alert>
      )}

      {/* Planning table */}
      {weeks.map((week, index) => (
        <Box key={week.monday}>
          <Box sx={{
            px: 2, py: 1,
            // Alternating header colours only to separate weeks visually (never a rotation parity).
            bgcolor: index % 2 === 0 ? "primary.main" : "secondary.main",
            borderRadius: "8px 8px 0 0",
            color: "white",
          }}>
            <Typography variant="subtitle2" fontWeight={700} sx={{ letterSpacing: 0.3 }}>
              {week.label}
            </Typography>
          </Box>

          <TableContainer component={Paper} variant="outlined" sx={{ borderRadius: "0 0 8px 8px", borderTop: "none" }}>
            <Table size="small" sx={{ tableLayout: "fixed" }}>
              <TableHead>
                <TableRow sx={{ bgcolor: "grey.50" }}>
                  <TableCell sx={{ width: 36, px: 0.5 }} aria-label="Sélection" />
                  <TableCell sx={{ width: 88,  fontWeight: 700, fontSize: 12 }}>Jour</TableCell>
                  <TableCell sx={{ width: 90,  fontWeight: 700, fontSize: 12 }}>Date</TableCell>
                  <TableCell sx={{ width: 150, fontWeight: 700, fontSize: 12 }}>Chirurgien</TableCell>
                  <TableCell sx={{ width: 90,  fontWeight: 700, fontSize: 12 }}>Période</TableCell>
                  <TableCell sx={{ width: 160, fontWeight: 700, fontSize: 12 }}>Instrumentiste</TableCell>
                  <TableCell sx={{ width: 88,  fontWeight: 700, fontSize: 12 }}>Site</TableCell>
                  <TableCell sx={{ width: 110, fontWeight: 700, fontSize: 12 }}>Statut</TableCell>
                  <TableCell sx={{ width: 120, fontWeight: 700, fontSize: 12 }}>Actions</TableCell>
                </TableRow>
              </TableHead>

              <TableBody>
                {week.days.map(({ date, rows: dayRows }) =>
                  dayRows.map((row, idx) => {
                    const isFirst = idx === 0;
                    const isLast  = idx === dayRows.length - 1;
                    const cfg     = STATUS_LABEL[row.status] ?? STATUS_LABEL.OPEN;

                    return (
                      <TableRow
                        key={row.missionId}
                        onClick={() => handleRowClick(row)}
                        sx={{
                          cursor: "pointer",
                          "&:hover": { bgcolor: "grey.50" },
                          "& td": {
                            fontSize: 13, py: 0.7,
                            borderBottom: isLast ? "2px solid" : "1px solid",
                            borderColor: isLast ? "grey.300" : "grey.100",
                          },
                        }}
                      >
                        <TableCell sx={{ px: 0.5 }} onClick={(e) => e.stopPropagation()}>
                          {row.canReassign && (
                            <Checkbox
                              size="small" checked={selection.includes(row.missionId)} onChange={() => toggleSelected(row.missionId)}
                              inputProps={{ "aria-label": "Sélectionner pour réaffectation", "data-testid": `schedule-select-${row.missionId}` } as React.InputHTMLAttributes<HTMLInputElement>}
                            />
                          )}
                        </TableCell>
                        {isFirst && (
                          <TableCell rowSpan={dayRows.length} sx={{ fontWeight: 700, verticalAlign: "top", pt: "9px !important" }}>
                            {getDayName(date)}
                          </TableCell>
                        )}
                        {isFirst && (
                          <TableCell rowSpan={dayRows.length} sx={{ verticalAlign: "top", pt: "9px !important", color: "text.secondary" }}>
                            {formatDate(date)}
                          </TableCell>
                        )}

                        <TableCell sx={{ fontWeight: 500 }}>{row.surgeonName}</TableCell>
                        <TableCell sx={{ color: "text.secondary" }}>
                          {getPeriod(row.startTime, row.endTime)}
                          {/* D-156 — deux salles simultanées restent identifiables : l'horaire est affiché. */}
                          <Box component="span" sx={{ display: "block", fontSize: 12, fontVariantNumeric: "tabular-nums" }}>
                            {row.startTime.replace(":", "h")}–{row.endTime.replace(":", "h")}
                          </Box>
                        </TableCell>

                        <TableCell sx={{ py: "2px !important" }} onClick={(e) => e.stopPropagation()}>
                          <ScheduleInstrumentistCell
                            row={row}
                            onUpdated={handleUpdated}
                          />
                        </TableCell>

                        <TableCell sx={{ color: "text.secondary" }}>{row.siteName ?? "—"}</TableCell>

                        <TableCell>
                          <Chip
                            label={cfg.label}
                            size="small"
                            color={cfg.color}
                            variant={row.status === "OPEN" ? "outlined" : "filled"}
                            sx={{ fontSize: 11, height: 20, ...(cfg.sx ?? {}) }}
                          />
                        </TableCell>

                        {/* Actions column — stop propagation so row click doesn't open drawer */}
                        <TableCell onClick={(e) => e.stopPropagation()}>
                          <Stack direction="row" spacing={0.5}>
                            {row.canRelease && (
                              <Button
                                size="small"
                                variant="outlined"
                                color="warning"
                                startIcon={<LockOpenIcon fontSize="small" />}
                                aria-label="Remettre au pool"
                                onClick={() => setReleaseTarget(row.missionId)}
                                sx={{ fontSize: 11, py: 0.3, px: 1, minWidth: 0 }}
                              >
                                Pool
                              </Button>
                            )}
                            {(row.canCancel || row.cancelBlockedReason) && (
                              <Tooltip title={row.cancelBlockedReason ? `Annulation impossible : ${row.cancelBlockedReason}` : ""} arrow>
                                {/* span : un bouton désactivé ne reçoit pas le survol de l'infobulle. */}
                                <span>
                                  <Button
                                    size="small"
                                    variant="outlined"
                                    color="error"
                                    startIcon={<BlockIcon fontSize="small" />}
                                    aria-label="Annuler la mission"
                                    disabled={!row.canCancel}
                                    data-testid={`cancel-mission-${row.missionId}`}
                                    onClick={() => setCancelTarget(row.missionId)}
                                    sx={{ fontSize: 11, py: 0.3, px: 1, minWidth: 0 }}
                                  >
                                    Annuler
                                  </Button>
                                </span>
                              </Tooltip>
                            )}
                            {row.canReassign && (
                              <Button
                                size="small"
                                variant="outlined"
                                color="info"
                                startIcon={<SwapHorizIcon fontSize="small" />}
                                aria-label="Changer d'instrumentiste"
                                onClick={() => setReassignTarget(row)}
                                sx={{ fontSize: 11, py: 0.3, px: 1, minWidth: 0 }}
                              >
                                ↔
                              </Button>
                            )}
                          </Stack>
                        </TableCell>
                      </TableRow>
                    );
                  }),
                )}
              </TableBody>
            </Table>
          </TableContainer>
        </Box>
      ))}

      {/* Release confirm dialog */}
      <Dialog open={releaseTarget !== null} onClose={() => setReleaseTarget(null)} maxWidth="xs" fullWidth>
        <DialogTitle>Remettre au pool ?</DialogTitle>
        <DialogContent>
          <DialogContentText>
            L'instrumentiste sera désengagé. La mission repassera en statut "À réserver".
          </DialogContentText>
        </DialogContent>
        <DialogActions>
          <Button onClick={() => setReleaseTarget(null)} disabled={releaseMut.isPending}>
            Annuler
          </Button>
          <Button
            onClick={() => releaseTarget !== null && releaseMut.mutate(releaseTarget)}
            disabled={releaseMut.isPending}
            color="warning"
            variant="contained"
            disableElevation
            aria-label="Remettre au pool"
          >
            {releaseMut.isPending ? "En cours…" : "Remettre au pool"}
          </Button>
        </DialogActions>
      </Dialog>

      {/* D-182 — annulation : programme annulé ou mission remplacée par une mission existante */}
      <CancelMissionDialog
        open={cancelTarget !== null}
        missionId={cancelTarget}
        onClose={() => { setCancelTarget(null); invalidateCoverage(); }}
        onCancelled={() => toast.success("Mission annulée")}
      />

      {/* D-181 — « Changer d'instrumentiste » (une mission) et réaffectation multiple */}
      <ChangeInstrumentistDialog
        open={reassignTarget !== null}
        missionId={reassignTarget?.missionId ?? null}
        onClose={() => { setReassignTarget(null); invalidateCoverage(); }}
      />
      <BatchReassignmentDialog
        open={batchIds !== null}
        missionIds={batchIds ?? []}
        onClose={() => { setBatchIds(null); invalidateCoverage(); }}
        onDone={() => setSelectedIds([])}
      />

      {/* Mission history drawer */}
      <MissionHistoryDrawer
        missionId={drawerMissionId}
        open={drawerOpen}
        onClose={() => setDrawerOpen(false)}
      />
    </Stack>
  );
}

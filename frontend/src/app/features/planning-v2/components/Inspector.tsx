import * as React from "react";
import { Alert, Box, Button, Stack, TextField, Typography } from "@mui/material";
import CloseOutlinedIcon from "@mui/icons-material/CloseOutlined";
import DeleteOutlineOutlinedIcon from "@mui/icons-material/DeleteOutlineOutlined";
import UnpublishedOutlinedIcon from "@mui/icons-material/UnpublishedOutlined";
import AddCircleOutlineOutlinedIcon from "@mui/icons-material/AddCircleOutlineOutlined";

import type { PreviewLineV2 } from "../api/planningV2.types";
import type { FreedInstrumentist } from "../api/generatePreviewGrouping";
import { SearchableSelect, type SearchableOption } from "./SearchableSelect";
import { useRosterEligibility, type RosterSlot } from "../api/useRosterEligibility";
import { candidateGhostLabel } from "../api/eligibilityReasons";
import { candidatePickerOptions } from "./candidatePickerOptions";
import { NonAffiliatedToggle } from "./NonAffiliatedToggle";
import { planningV2Colors, planningV2Radii } from "../theme/tokens";

export interface InspectorAccent {
  main: string;
  hover: string;
  bg: string;
}

export interface NewMissionDraft {
  date: string;
  startTime: string;
  endTime: string;
  missionType: "BLOCK" | "CONSULTATION";
  surgeonId: number | null;
  siteId: number | null;
  instrumentistId: number | null;
}

/**
 * D-165 — what may be changed on the inspected line, from the saved mission's backend
 * `allowedActions` (see GeneratePlanningTab's editabilityOf): an IN_PROGRESS mission keeps
 * only its times; a mission past that point is read-only. Absent → everything editable.
 */
export interface LineEditability {
  schedule: boolean;
  instrumentist: boolean;
  cancel: boolean;
}

interface InspectorProps {
  /** null = nothing selected — shows the empty state. */
  line: PreviewLineV2 | null;
  isDirty: boolean;
  isModification: boolean;
  instrumentistOptions: SearchableOption[];
  freedInstrumentists: FreedInstrumentist[];
  absencesLoading: boolean;
  accent: InspectorAccent;
  onInstrumentistChange: (newId: number | null) => void;
  onScheduleChange: (patch: { startTime?: string; endTime?: string }) => void;
  onCancelMission: () => void;
  onReleaseMission: () => void;
  onReset: () => void;
  editability?: LineEditability;
  /** D-165 — backend-sourced explanation of the current instrumentist's schedule conflict. */
  conflictMessage?: string | null;
  /** D-196 — « Afficher les instrumentistes non affiliés » (shared by the editor's pickers). */
  showNonAffiliated?: boolean;
  onShowNonAffiliatedChange?: (show: boolean) => void;
  /** D-196 — non-affiliated candidates of the selected line's roster (toggle hidden at 0). */
  nonAffiliatedCount?: number;
  /** D-165 — the line as saved/published, when it has local unsaved edits. */
  previousLine?: PreviewLineV2 | null;
  // ── Create-new-mission mode (Modification, or a reopened DRAFT — CAS C) ──
  /** Whether "Ajouter" itself should be offered — Modification (ACTIVE) or a reopened
   *  DRAFT, never plain Génération/Preview. Deliberately separate from `isModification`,
   *  which stays strictly "this line belongs to an ACTIVE version" for every other
   *  Modification-only affordance below (schedule fields, "Remettre au pool", etc.). */
  canAddMission: boolean;
  isCreating: boolean;
  surgeonOptions: SearchableOption[];
  siteOptions: SearchableOption[];
  onStartCreate: () => void;
  onSubmitCreate: (draft: NewMissionDraft) => void;
  onCancelCreate: () => void;
}

const MISSION_TYPE_LABEL: Record<string, string> = { BLOCK: "Bloc opératoire", CONSULTATION: "Consultation" };

export function Inspector({
  line, isDirty, isModification, instrumentistOptions, freedInstrumentists, absencesLoading, accent,
  onInstrumentistChange, onScheduleChange, onCancelMission, onReleaseMission, onReset,
  editability = { schedule: true, instrumentist: true, cancel: true }, conflictMessage = null, previousLine = null,
  showNonAffiliated = false, onShowNonAffiliatedChange, nonAffiliatedCount = 0,
  canAddMission, isCreating, surgeonOptions, siteOptions, onStartCreate, onSubmitCreate, onCancelCreate,
}: InspectorProps) {
  const [draft, setDraft] = React.useState<NewMissionDraft>({
    date: "", startTime: "08:00", endTime: "13:00", missionType: "BLOCK",
    surgeonId: null, siteId: null, instrumentistId: null,
  });

  React.useEffect(() => {
    if (isCreating) {
      setDraft({ date: "", startTime: "08:00", endTime: "13:00", missionType: "BLOCK", surgeonId: null, siteId: null, instrumentistId: null });
    }
  }, [isCreating]);

  const canSubmitCreate = draft.date !== "" && draft.surgeonId !== null && draft.siteId !== null;

  // D-102 — create-mission draft has no persisted Mission yet: eligibility is fetched for
  // the slot as filled in so far (site/date/times), same backend source of truth as the
  // edit picker. Falls back to the raw unannotated list until the slot is complete.
  const createSlot: RosterSlot | null = isCreating && draft.siteId !== null && draft.date !== ""
    ? { siteId: draft.siteId, date: draft.date, startTime: draft.startTime, endTime: draft.endTime, surgeonId: draft.surgeonId }
    : null;
  const createRosterQuery = useRosterEligibility(createSlot, isModification ? "PLANNING_MODIFICATION" : "STRICT_ASSIGNMENT");
  // D-196 — same sections as every manager picker (server pickerGroup).
  const createPicker = React.useMemo(() => {
    if (!createSlot || !createRosterQuery.data) return null;
    return candidatePickerOptions(createRosterQuery.data.candidates, showNonAffiliated, draft.instrumentistId, (c): SearchableOption => {
      const base = instrumentistOptions.find((o) => o.id === c.id);
      return {
        id: c.id,
        label: c.name,
        avatarUrl: base?.avatarUrl,
        disabled: !c.selectable,
        badge: candidateGhostLabel(c) ?? undefined,
      };
    });
  }, [instrumentistOptions, createSlot, createRosterQuery.data, showNonAffiliated, draft.instrumentistId]);
  const createInstrumentistOptions: SearchableOption[] = createPicker?.options ?? instrumentistOptions;
  const nonAffiliatedToggle = (count: number) => onShowNonAffiliatedChange
    ? <NonAffiliatedToggle checked={showNonAffiliated} onChange={onShowNonAffiliatedChange} count={count} />
    : null;

  return (
    <Box
      sx={{
        width: { xs: "100%", md: 320 }, flexShrink: 0, position: { xs: "static", md: "sticky" }, top: 16,
        alignSelf: { xs: "stretch", md: "flex-start" }, boxSizing: "border-box",
        bgcolor: "#fff", border: `1px solid ${planningV2Colors.cardBorder}`, borderRadius: planningV2Radii.cardLg,
        overflow: "hidden", maxHeight: "calc(100vh - 32px)", display: "flex", flexDirection: "column",
      }}
    >
      <Stack direction="row" alignItems="center" justifyContent="space-between" sx={{ px: 2, py: 1.5, borderBottom: `1px solid ${planningV2Colors.divider}`, bgcolor: "#FAFBFC" }}>
        <Typography sx={{ fontSize: 12.5, fontWeight: 700, color: planningV2Colors.textTitle }}>
          {isCreating ? "Nouvelle mission" : "Détail"}
        </Typography>
        {canAddMission && !isCreating && (
          <Button
            size="small" startIcon={<AddCircleOutlineOutlinedIcon sx={{ fontSize: 15 }} />}
            onClick={onStartCreate}
            sx={{ fontSize: 11.5, fontWeight: 700, textTransform: "none", color: accent.main, minWidth: 0, px: 1 }}
          >
            Ajouter
          </Button>
        )}
      </Stack>

      <Box sx={{ p: 2, overflowY: "auto" }}>
        {isCreating ? (
          <Stack spacing={1.75}>
            <TextField
              label="Date" type="date" size="small" fullWidth InputLabelProps={{ shrink: true }}
              value={draft.date} onChange={(e) => setDraft((d) => ({ ...d, date: e.target.value }))}
            />
            <Stack direction="row" spacing={1.25}>
              <TextField
                label="Début" type="time" size="small" fullWidth InputLabelProps={{ shrink: true }}
                value={draft.startTime} onChange={(e) => setDraft((d) => ({ ...d, startTime: e.target.value }))}
              />
              <TextField
                label="Fin" type="time" size="small" fullWidth InputLabelProps={{ shrink: true }}
                value={draft.endTime} onChange={(e) => setDraft((d) => ({ ...d, endTime: e.target.value }))}
              />
            </Stack>
            <Stack direction="row" spacing={1}>
              {(["BLOCK", "CONSULTATION"] as const).map((t) => (
                <Box
                  key={t} component="button" type="button" onClick={() => setDraft((d) => ({ ...d, missionType: t }))}
                  sx={{
                    flex: 1, height: 34, borderRadius: planningV2Radii.button, border: `1px solid ${draft.missionType === t ? accent.main : planningV2Colors.cardBorder}`,
                    bgcolor: draft.missionType === t ? accent.bg : "#fff", color: draft.missionType === t ? accent.main : planningV2Colors.textBody,
                    fontSize: 12.5, fontWeight: 600, cursor: "pointer", fontFamily: "inherit",
                  }}
                >
                  {MISSION_TYPE_LABEL[t]}
                </Box>
              ))}
            </Stack>
            <SearchableSelect label="Chirurgien" required options={surgeonOptions} value={draft.surgeonId} onChange={(id) => setDraft((d) => ({ ...d, surgeonId: id }))} placeholder="Rechercher un chirurgien…" />
            <SearchableSelect label="Site" required options={siteOptions} value={draft.siteId} onChange={(id) => setDraft((d) => ({ ...d, siteId: id }))} placeholder="Rechercher un site…" />
            <Box>
              <SearchableSelect
                label="Instrumentiste"
                options={createInstrumentistOptions}
                value={draft.instrumentistId}
                onChange={(id) => setDraft((d) => ({ ...d, instrumentistId: id }))}
                placeholder="Rechercher un instrumentiste…"
                footer={nonAffiliatedToggle(createPicker?.nonAffiliatedCount ?? 0)}
              />
              {createSlot && createRosterQuery.isLoading && (
                <Typography sx={{ fontSize: 11, color: planningV2Colors.textSecondary, mt: 0.5 }}>
                  Vérification des disponibilités…
                </Typography>
              )}
            </Box>
            <Stack direction="row" spacing={1} sx={{ pt: 1 }}>
              <Button fullWidth size="small" color="inherit" onClick={onCancelCreate} sx={{ textTransform: "none" }}>Annuler</Button>
              <Button
                fullWidth size="small" variant="contained" disableElevation disabled={!canSubmitCreate}
                onClick={() => onSubmitCreate(draft)}
                sx={{ textTransform: "none", fontWeight: 600, bgcolor: accent.main, "&:hover": { bgcolor: accent.hover } }}
              >
                Ajouter
              </Button>
            </Stack>
          </Stack>
        ) : line === null ? (
          <Typography sx={{ fontSize: 12.5, color: planningV2Colors.textMuted, textAlign: "center", py: 4 }}>
            Sélectionnez une ligne pour l&apos;éditer.
          </Typography>
        ) : (
          <Stack spacing={1.75}>
            <Box>
              <Typography sx={{ fontSize: 11, color: planningV2Colors.textSecondary }}>Chirurgien</Typography>
              <Typography sx={{ fontSize: 13.5, fontWeight: 700 }}>{line.surgeonName}</Typography>
            </Box>
            <Box>
              <Typography sx={{ fontSize: 11, color: planningV2Colors.textSecondary }}>Site · Type</Typography>
              <Typography sx={{ fontSize: 13 }}>{line.siteName ?? "—"} · {MISSION_TYPE_LABEL[line.missionType] ?? line.missionType}</Typography>
            </Box>

            {isModification ? (
              <Stack direction="row" spacing={1.25}>
                <TextField
                  label="Début" type="time" size="small" fullWidth InputLabelProps={{ shrink: true }}
                  disabled={!editability.schedule}
                  value={line.startTime} onChange={(e) => onScheduleChange({ startTime: e.target.value })}
                />
                <TextField
                  label="Fin" type="time" size="small" fullWidth InputLabelProps={{ shrink: true }}
                  disabled={!editability.schedule}
                  value={line.endTime} onChange={(e) => onScheduleChange({ endTime: e.target.value })}
                />
              </Stack>
            ) : (
              <Box>
                <Typography sx={{ fontSize: 11, color: planningV2Colors.textSecondary }}>Horaire</Typography>
                <Typography sx={{ fontSize: 13, fontVariantNumeric: "tabular-nums" }}>{line.startTime} – {line.endTime}</Typography>
              </Box>
            )}

            {line.status === "SKIPPED" ? (
              // Chirurgien absent — no post to cover: a neutral, explicit state, never a
              // dropdown/active-assignment UX that could suggest this line needs an
              // instrumentiste. See docs/decisions.md.
              <Box>
                <Typography sx={{ fontSize: 11, color: planningV2Colors.textSecondary }}>Instrumentiste</Typography>
                <Typography sx={{ fontSize: 13.5, fontWeight: 700 }}>/</Typography>
                <Typography sx={{ fontSize: 11.5, color: planningV2Colors.warnFg, mt: 0.25 }}>Chirurgien absent</Typography>
              </Box>
            ) : (
              <Box>
                <SearchableSelect
                  label="Instrumentiste"
                  options={instrumentistOptions}
                  value={line.instrumentistId}
                  onChange={onInstrumentistChange}
                  disabled={!editability.instrumentist}
                  placeholder="Rechercher un instrumentiste…"
                  footer={editability.instrumentist ? nonAffiliatedToggle(nonAffiliatedCount) : null}
                />
                {isModification && line.existingMissionId !== null && !editability.instrumentist && (
                  <Typography data-testid="inspector-locked" sx={{ fontSize: 11.5, color: planningV2Colors.textSecondary, mt: 0.5 }}>
                    {editability.schedule
                      ? "Mission commencée : l'instrumentiste ne peut plus être changé·e ni la mission annulée depuis le planning ; seuls les horaires prévus du jour peuvent être corrigés."
                      : "Mission commencée et plus modifiable depuis le planning."}
                  </Typography>
                )}
                {conflictMessage && (
                  <Alert severity="warning" sx={{ mt: 1, py: 0, fontSize: 12 }} data-testid="inspector-conflict">
                    {conflictMessage}
                  </Alert>
                )}
                {previousLine && (previousLine.instrumentistId !== line.instrumentistId || previousLine.startTime !== line.startTime || previousLine.endTime !== line.endTime) && (
                  <Typography data-testid="inspector-previous" sx={{ fontSize: 11.5, color: planningV2Colors.textSecondary, mt: 0.75 }}>
                    {isModification ? "Actuellement publié" : "Avant modification"} : {previousLine.startTime}–{previousLine.endTime} · {previousLine.instrumentistName ?? "sans instrumentiste"}
                  </Typography>
                )}
                {absencesLoading && (
                  <Typography sx={{ fontSize: 11, color: planningV2Colors.textSecondary, mt: 0.5 }}>
                    Vérification des disponibilités…
                  </Typography>
                )}
                {line.blockedReason && (
                  <Alert severity="error" sx={{ mt: 1, py: 0, fontSize: 12 }} data-testid="inspector-blocked">
                    Bloqué — instrumentiste incompatible : {line.instrumentistName} ne sera pas affecté·e à
                    cette mission. Choisissez un autre instrumentiste, ou corrigez le poste récurrent dans
                    l'onglet Postes.
                  </Alert>
                )}
              </Box>
            )}

            {line.status !== "SKIPPED" && editability.instrumentist && freedInstrumentists.length > 0 && (
              <Box>
                <Typography sx={{ fontSize: 11, fontWeight: 700, color: planningV2Colors.textSecondary, mb: 0.5 }}>
                  Libérés disponibles
                </Typography>
                <Stack spacing={0.75}>
                  {freedInstrumentists.map((f) => (
                    <Stack
                      key={f.id} direction="row" alignItems="center" justifyContent="space-between"
                      sx={{ px: 1, py: 0.75, bgcolor: "#F0FDF4", border: "1px solid #BBF7D0", borderRadius: planningV2Radii.button }}
                    >
                      <Box>
                        <Typography sx={{ fontSize: 12, fontWeight: 600 }}>{f.name}</Typography>
                        <Typography sx={{ fontSize: 10, color: "#2C7D5F" }}>{f.reason}</Typography>
                      </Box>
                      <Button size="small" variant="text" color="success" onClick={() => onInstrumentistChange(f.id)}>
                        Assigner
                      </Button>
                    </Stack>
                  ))}
                </Stack>
              </Box>
            )}

            <Stack spacing={0.75} sx={{ pt: 1, borderTop: `1px dashed ${planningV2Colors.divider}` }}>
              {isModification && line.status !== "SKIPPED" && line.instrumentistId !== null && editability.instrumentist && (
                <Button
                  size="small" color="inherit" startIcon={<UnpublishedOutlinedIcon sx={{ fontSize: 15 }} />}
                  onClick={onReleaseMission}
                  sx={{ justifyContent: "flex-start", textTransform: "none", fontSize: 12.5 }}
                >
                  Remettre au pool (ouverte)
                </Button>
              )}
              <Button
                size="small" color="error" startIcon={<DeleteOutlineOutlinedIcon sx={{ fontSize: 15 }} />}
                disabled={!editability.cancel}
                onClick={onCancelMission}
                sx={{ justifyContent: "flex-start", textTransform: "none", fontSize: 12.5 }}
              >
                {isModification
                  ? (line.existingMissionId === null ? "Supprimer" : "Annuler la mission")
                  : "Ignorer cette ligne"}
              </Button>
              <Button
                size="small" color="inherit" disabled={!isDirty} startIcon={<CloseOutlinedIcon sx={{ fontSize: 15 }} />}
                onClick={onReset}
                sx={{ justifyContent: "flex-start", textTransform: "none", fontSize: 12.5 }}
              >
                Réinitialiser la ligne
              </Button>
            </Stack>
          </Stack>
        )}
      </Box>
    </Box>
  );
}

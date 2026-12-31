import * as React from "react";
import { Alert, Box, Button, Stack, TextField, Typography } from "@mui/material";
import AddCircleOutlineOutlinedIcon from "@mui/icons-material/AddCircleOutlineOutlined";
import DeleteOutlineOutlinedIcon from "@mui/icons-material/DeleteOutlineOutlined";
import RestoreOutlinedIcon from "@mui/icons-material/RestoreOutlined";
import UndoOutlinedIcon from "@mui/icons-material/UndoOutlined";
import { useQuery } from "@tanstack/react-query";

import { formatLongDateWithDay, type PlanningLineIssue, type PlanningLineValues, type PreviewLineV2, type ShiftPeriod } from "../api/planningV2.types";
import { getShiftPeriods } from "../api/planningV2.api";
import type { AdditionValues } from "../api/constructionAdjustments";
import type { FreedInstrumentist } from "../api/generatePreviewGrouping";
import { useRosterEligibility, type RosterSlot } from "../api/useRosterEligibility";
import { candidateGhostLabel } from "../api/eligibilityReasons";
import { candidatePickerOptions } from "./candidatePickerOptions";
import { NonAffiliatedToggle } from "./NonAffiliatedToggle";
import { SearchableSelect, type SearchableOption } from "./SearchableSelect";
import { planningV2Colors, planningV2Radii } from "../theme/tokens";

const PERIOD_LABELS: Record<ShiftPeriod, string> = { MATIN: "Matin", APRES_MIDI: "Après-midi", JOURNEE: "Journée" };
const MISSION_TYPE_LABELS: Record<string, string> = { BLOCK: "Bloc opératoire", CONSULTATION: "Consultation" };
const ISSUE_ALERT = { BLOCKING: "error", WARNING: "warning", INFO: "info" } as const;

export interface ConstructionOptions {
  surgeons: SearchableOption[];
  /** Only the sites of the planning being built. */
  sites: SearchableOption[];
  instrumentists: SearchableOption[];
}

interface Props {
  options: ConstructionOptions;
  /** null = nothing selected. */
  line: PreviewLineV2 | null;
  /** The line has a change that is not saved in the draft yet. */
  isAdjusted: boolean;
  isDraft: boolean;
  instrumentistOptions: SearchableOption[];
  rosterLoading: boolean;
  nonAffiliatedCount: number;
  showNonAffiliated: boolean;
  onShowNonAffiliatedChange: (show: boolean) => void;
  freedInstrumentists: FreedInstrumentist[];
  /** The sites or the draft's scope must be confirmed first. */
  readOnly: boolean;
  /** Why nothing can be changed, when `readOnly`. */
  readOnlyHint: string;
  /** null = no addition in progress; `date` prefilled when opened from a day. */
  adding: { date: string } | null;
  /** First and last day of the months being built. */
  dateRange: { min: string; max: string };
  onEdit: (patch: Partial<AdditionValues>) => void;
  onRestore: () => void;
  onDiscard: () => void;
  onRemove: () => void;
  onPutBack: () => void;
  onKeepChange: (issue: PlanningLineIssue) => void;
  onDropChange: (issue: PlanningLineIssue) => void;
  onStartAdd: (date: string) => void;
  onAdd: (values: AdditionValues) => void;
  onCancelAdd: () => void;
}

/** D-198 — right-hand panel of the planning being built: edits one occurrence, or adds a one-off post. */
export function ConstructionInspector(props: Props) {
  const { line, adding, readOnly } = props;
  const ref = React.useRef<HTMLDivElement>(null);
  // Below `md` the panel sits under the list: bring it into view when it opens on something.
  const focusKey = adding ? `add:${adding.date}` : line?.lineKey ?? null;
  React.useEffect(() => {
    if (focusKey !== null && window.matchMedia?.("(max-width: 899.95px)").matches) {
      ref.current?.scrollIntoView({ behavior: "smooth", block: "start" });
    }
  }, [focusKey]);

  return (
    <Box
      ref={ref}
      data-testid="construction-inspector"
      sx={{
        width: { xs: "100%", md: 320 }, flexShrink: 0, position: { xs: "static", md: "sticky" }, top: 16,
        alignSelf: { xs: "stretch", md: "flex-start" }, boxSizing: "border-box",
        bgcolor: "#fff", border: `1px solid ${planningV2Colors.cardBorder}`, borderRadius: planningV2Radii.cardLg,
        overflow: "hidden", maxHeight: { xs: "none", md: "calc(100vh - 32px)" }, display: "flex", flexDirection: "column",
      }}
    >
      <Box sx={{ px: 2, py: 1.5, borderBottom: `1px solid ${planningV2Colors.divider}`, bgcolor: "#FAFBFC" }}>
        <Typography sx={{ fontSize: 12.5, fontWeight: 700, color: planningV2Colors.textTitle }}>
          {adding ? "Ajouter un poste ponctuel" : "Détail du poste"}
        </Typography>
      </Box>
      <Box sx={{ p: 2, overflowY: "auto" }}>
        {adding
          ? <AdditionForm key={adding.date} {...props} initialDate={adding.date} />
          : line === null
            ? <Typography sx={{ fontSize: 12.5, color: planningV2Colors.textMuted, textAlign: "center", py: 4 }}>
                {readOnly ? props.readOnlyHint : "Sélectionnez une ligne pour la modifier."}
              </Typography>
            : line.status === "SKIPPED" ? <SkippedLine {...props} line={line} /> : <LineEditor key={line.lineKey} {...props} line={line} />}
      </Box>
    </Box>
  );
}

// ── One line ─────────────────────────────────────────────────────────────────

function LineEditor({
  options, line, isAdjusted, isDraft, readOnly, instrumentistOptions, rosterLoading, nonAffiliatedCount, showNonAffiliated, onShowNonAffiliatedChange,
  freedInstrumentists, dateRange, onEdit, onRestore, onDiscard, onRemove, onKeepChange, onDropChange,
}: Props & { line: PreviewLineV2 }) {
  const issues = line.issues ?? [];
  const unsavedAddition = !!line.manual && line.existingMissionId === null;
  const issueProps = { issues, options, onKeepChange, onDropChange };

  return (
    <Stack spacing={1.75}>
      <Box>
        <Typography sx={{ fontSize: 13.5, fontWeight: 700 }}>{MISSION_TYPE_LABELS[line.missionType] ?? line.missionType}</Typography>
        {!unsavedAddition && <Typography sx={{ fontSize: 12.5, color: planningV2Colors.textBody }}>{formatLongDateWithDay(line.date)}</Typography>}
        <Typography sx={{ fontSize: 11.5, color: planningV2Colors.textSecondary, mt: 0.25 }}>
          {line.manual
            ? "Ajout manuel : ce poste n'existe que dans ce planning."
            : "Seule cette date est modifiée, jamais le poste récurrent."}
        </Typography>
      </Box>
      {unsavedAddition && (
        <DateField value={line.date} range={dateRange} disabled={readOnly} onChange={(date) => onEdit({ date })} />
      )}
      <Issues {...issueProps} fields={["date", null]} />

      <Box>
        <SearchableSelect
          label="Chirurgien" required disabled={readOnly} options={options.surgeons} value={line.surgeonId}
          onChange={(id) => id !== null && onEdit({ surgeonId: id })} placeholder="Rechercher un chirurgien…"
        />
        <Issues {...issueProps} fields={["surgeonId"]} />
      </Box>
      <Box>
        <SearchableSelect
          label="Site" required disabled={readOnly} options={options.sites} value={line.siteId}
          onChange={(id) => id !== null && onEdit({ siteId: id })} placeholder="Choisir un site…"
        />
        <Issues {...issueProps} fields={["siteId"]} />
      </Box>
      <Box>
        <Hours siteId={line.siteId} startTime={line.startTime} endTime={line.endTime} disabled={readOnly} onChange={onEdit} />
        <Issues {...issueProps} fields={["startTime", "endTime"]} />
      </Box>
      <Box>
        <SearchableSelect
          label="Instrumentiste" disabled={readOnly} options={instrumentistOptions} value={line.instrumentistId}
          onChange={(instrumentistId) => onEdit({ instrumentistId })} placeholder="À pourvoir"
          footer={<NonAffiliatedToggle checked={showNonAffiliated} onChange={onShowNonAffiliatedChange} count={nonAffiliatedCount} />}
        />
        {rosterLoading && <Checking />}
        {line.blockedReason && (
          <Alert severity="error" sx={{ mt: 1, py: 0, fontSize: 12 }} data-testid="inspector-blocked">
            Bloqué — instrumentiste incompatible : {line.instrumentistName} ne sera pas affecté·e à cette
            mission. Choisissez un autre instrumentiste, ou corrigez le poste récurrent dans l&apos;onglet Postes.
          </Alert>
        )}
        <Issues {...issueProps} issues={line.blockedReason ? issues.filter((i) => i.code !== "SURGEON_INCOMPATIBILITY") : issues} fields={["instrumentistId"]} />
      </Box>

      {!readOnly && freedInstrumentists.length > 0 && (
        <Box>
          <Typography sx={{ fontSize: 11, fontWeight: 700, color: planningV2Colors.textSecondary, mb: 0.5 }}>Libérés disponibles</Typography>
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
                <Button size="small" variant="text" color="success" onClick={() => onEdit({ instrumentistId: f.id })}>Assigner</Button>
              </Stack>
            ))}
          </Stack>
        </Box>
      )}

      {line.initial && (line.modified || isAdjusted) && (
        <Typography data-testid="inspector-initial" sx={{ fontSize: 11.5, color: planningV2Colors.textSecondary }}>
          Prévu par le poste récurrent : {describeValues(line.initial, options)}
        </Typography>
      )}

      {!readOnly && (
        <Stack spacing={0.75} sx={{ pt: 1, borderTop: `1px dashed ${planningV2Colors.divider}` }}>
          {line.initial && line.modified && (
            <ActionButton icon={<RestoreOutlinedIcon sx={{ fontSize: 15 }} />} onClick={onRestore}>Rétablir les valeurs initiales</ActionButton>
          )}
          {isAdjusted && isDraft && !unsavedAddition && (
            <ActionButton icon={<UndoOutlinedIcon sx={{ fontSize: 15 }} />} onClick={onDiscard}>Annuler ce qui n&apos;est pas enregistré</ActionButton>
          )}
          <ActionButton danger icon={<DeleteOutlineOutlinedIcon sx={{ fontSize: 15 }} />} onClick={onRemove}>
            {line.manual ? "Supprimer cet ajout" : "Retirer du planning"}
          </ActionButton>
        </Stack>
      )}
    </Stack>
  );
}

function SkippedLine({ line, readOnly, onPutBack, onStartAdd }: Props & { line: PreviewLineV2 }) {
  return (
    <Stack spacing={1.75}>
      <Box>
        <Typography sx={{ fontSize: 13.5, fontWeight: 700 }}>{line.surgeonName}</Typography>
        <Typography sx={{ fontSize: 12.5, color: planningV2Colors.textBody }}>
          {formatLongDateWithDay(line.date)} · {line.siteName ?? "—"} · {line.startTime}–{line.endTime}
        </Typography>
      </Box>
      {line.removed ? (
        <>
          <Typography sx={{ fontSize: 12.5, color: planningV2Colors.textMuted }}>
            {line.manual ? "Ajout supprimé : il disparaîtra à l'enregistrement." : "Retiré de ce planning. Le poste récurrent n'est pas modifié."}
          </Typography>
          {!readOnly && <ActionButton icon={<RestoreOutlinedIcon sx={{ fontSize: 15 }} />} onClick={onPutBack}>Remettre dans le planning</ActionButton>}
        </>
      ) : (
        <>
          <Box>
            <Typography sx={{ fontSize: 11, color: planningV2Colors.textSecondary }}>Instrumentiste</Typography>
            <Typography sx={{ fontSize: 13.5, fontWeight: 700 }}>/</Typography>
            <Typography sx={{ fontSize: 11.5, color: planningV2Colors.warnFg, mt: 0.25 }}>Chirurgien absent</Typography>
          </Box>
          {!readOnly && <ActionButton icon={<AddCircleOutlineOutlinedIcon sx={{ fontSize: 15 }} />} onClick={() => onStartAdd(line.date)}>Ajouter un poste ce jour-là</ActionButton>}
        </>
      )}
    </Stack>
  );
}

// ── Addition ─────────────────────────────────────────────────────────────────

function AdditionForm({ options, readOnly, initialDate, dateRange, showNonAffiliated, onShowNonAffiliatedChange, onAdd, onCancelAdd }: Props & { initialDate: string }) {
  const [date, setDate] = React.useState(initialDate);
  const [siteId, setSiteId] = React.useState<number | null>(options.sites.length === 1 ? options.sites[0].id : null);
  const [surgeonId, setSurgeonId] = React.useState<number | null>(null);
  const [missionType, setMissionType] = React.useState<"BLOCK" | "CONSULTATION">("BLOCK");
  const [hours, setHours] = React.useState({ startTime: "", endTime: "" });
  const [instrumentistId, setInstrumentistId] = React.useState<number | null>(null);

  const { startTime, endTime } = hours;
  const slot: RosterSlot | null = siteId !== null && date !== "" && startTime !== "" && endTime !== ""
    ? { siteId, date, startTime, endTime, surgeonId, missionType }
    : null;
  const rosterQuery = useRosterEligibility(slot, "STRICT_ASSIGNMENT");
  const picker = rosterQuery.data
    ? candidatePickerOptions(rosterQuery.data.candidates, showNonAffiliated, instrumentistId, (c): SearchableOption => ({
        id: c.id, label: c.name, avatarUrl: options.instrumentists.find((o) => o.id === c.id)?.avatarUrl,
        disabled: !c.selectable, badge: candidateGhostLabel(c) ?? undefined,
      }))
    : null;
  const complete = slot !== null && surgeonId !== null;

  return (
    <Stack spacing={1.75}>
      <Typography sx={{ fontSize: 11.5, color: planningV2Colors.textSecondary }}>
        Pour cette date uniquement : aucun poste récurrent n&apos;est créé.
      </Typography>
      <DateField value={date} range={dateRange} onChange={setDate} />
      <SearchableSelect label="Site" required options={options.sites} value={siteId} onChange={setSiteId} placeholder="Choisir un site…" />
      <SearchableSelect label="Chirurgien" required options={options.surgeons} value={surgeonId} onChange={setSurgeonId} placeholder="Rechercher un chirurgien…" />
      <Stack direction="row" spacing={1}>
        {(["BLOCK", "CONSULTATION"] as const).map((t) => (
          <Choice key={t} selected={missionType === t} onClick={() => setMissionType(t)}>{MISSION_TYPE_LABELS[t]}</Choice>
        ))}
      </Stack>
      <Hours siteId={siteId} startTime={startTime} endTime={endTime} prefill onChange={(patch) => setHours((h) => ({ ...h, ...patch }))} />
      <Box>
        <SearchableSelect
          label="Instrumentiste" disabled={slot === null} options={picker?.options ?? []} value={instrumentistId} onChange={setInstrumentistId}
          placeholder={slot === null ? "Choisissez d'abord la date, le site et les horaires" : "À pourvoir"}
          footer={<NonAffiliatedToggle checked={showNonAffiliated} onChange={onShowNonAffiliatedChange} count={picker?.nonAffiliatedCount ?? 0} />}
        />
        {slot !== null && rosterQuery.isLoading && <Checking />}
      </Box>
      <Stack direction="row" spacing={1} sx={{ pt: 1 }}>
        <Button fullWidth size="small" color="inherit" onClick={onCancelAdd} sx={{ textTransform: "none" }}>Annuler</Button>
        <Button
          fullWidth size="small" variant="contained" disableElevation disabled={!complete || readOnly}
          onClick={() => complete && onAdd({ date, siteId: siteId!, surgeonId: surgeonId!, missionType, startTime, endTime, instrumentistId })}
          sx={{ px: 1, whiteSpace: "nowrap", textTransform: "none", fontWeight: 600, bgcolor: planningV2Colors.brand, "&:hover": { bgcolor: planningV2Colors.brandHover } }}
        >
          Ajouter au planning
        </Button>
      </Stack>
    </Stack>
  );
}

// ── Fields ───────────────────────────────────────────────────────────────────

/** The site's own periods fill in the times, which stay editable. */
function Hours({ siteId, startTime, endTime, disabled, prefill, onChange }: {
  siteId: number | null; startTime: string; endTime: string; disabled?: boolean; prefill?: boolean;
  onChange: (patch: { startTime?: string; endTime?: string }) => void;
}) {
  const query = useQuery({
    queryKey: ["planning-v2", "shift-periods", siteId],
    queryFn: () => getShiftPeriods(siteId as number),
    enabled: siteId !== null,
  });
  const periods = (query.data?.items ?? []).filter((p) => p.active);
  // A new addition takes the hours of its site's period, the same one when the site changes; hours
  // typed by hand are never replaced.
  const chosen = React.useRef<ShiftPeriod | null>(null);
  const choose = (p: { period: ShiftPeriod; startTime: string; endTime: string }) => {
    chosen.current = p.period;
    onChange({ startTime: p.startTime, endTime: p.endTime });
  };
  const type = (patch: { startTime?: string; endTime?: string }) => {
    chosen.current = null;
    onChange(patch);
  };
  React.useEffect(() => {
    if (!prefill || periods.length === 0 || (chosen.current === null && (startTime !== "" || endTime !== ""))) return;
    choose(periods.find((p) => p.period === chosen.current) ?? periods[0]);
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [prefill, periods.map((p) => p.id).join()]);

  return (
    <Stack spacing={1}>
      <Typography sx={{ fontSize: 12, fontWeight: 700, color: planningV2Colors.textBody }}>Période et horaires</Typography>
      {periods.length > 0 && (
        <Stack direction="row" spacing={0.75}>
          {periods.map((p) => (
            <Choice
              key={p.id} disabled={disabled} selected={p.startTime === startTime && p.endTime === endTime}
              title={`${p.startTime}–${p.endTime}`} onClick={() => choose(p)}
            >
              {PERIOD_LABELS[p.period]}
            </Choice>
          ))}
        </Stack>
      )}
      <Stack direction="row" spacing={1.25}>
        <TimeField label="Début" value={startTime} disabled={disabled} onChange={(v) => type({ startTime: v })} />
        <TimeField label="Fin" value={endTime} disabled={disabled} onChange={(v) => type({ endTime: v })} />
      </Stack>
    </Stack>
  );
}

/** Keeps a half-typed time to itself: only a complete one is a change. */
function TimeField({ label, value, disabled, onChange }: { label: string; value: string; disabled?: boolean; onChange: (value: string) => void }) {
  const [text, setText] = React.useState(value);
  React.useEffect(() => setText(value), [value]);
  return (
    <TextField
      label={label} type="time" size="small" fullWidth disabled={disabled} InputLabelProps={{ shrink: true }} value={text}
      onChange={(e) => { setText(e.target.value); if (/^\d{2}:\d{2}$/.test(e.target.value)) onChange(e.target.value); }}
      onBlur={() => setText(value)}
    />
  );
}

function DateField({ value, range, disabled, onChange }: { value: string; range: { min: string; max: string }; disabled?: boolean; onChange: (value: string) => void }) {
  const [text, setText] = React.useState(value);
  React.useEffect(() => setText(value), [value]);
  const isInRange = (v: string) => v >= range.min && v <= range.max;
  return (
    <TextField
      label="Date" type="date" size="small" fullWidth disabled={disabled} InputLabelProps={{ shrink: true }}
      inputProps={range} value={text} error={text !== "" && !isInRange(text)}
      helperText={text !== "" && !isInRange(text) ? "Cette date est hors du planning en construction." : undefined}
      onChange={(e) => { setText(e.target.value); if (isInRange(e.target.value)) onChange(e.target.value); }}
      onBlur={() => setText(value)}
    />
  );
}

function Choice({ selected, disabled, title, onClick, children }: { selected: boolean; disabled?: boolean; title?: string; onClick: () => void; children: React.ReactNode }) {
  return (
    <Box
      component="button" type="button" onClick={onClick} disabled={disabled} title={title} aria-pressed={selected}
      sx={{
        flex: 1, minHeight: 34, px: 0.5, borderRadius: planningV2Radii.button, border: `1px solid ${selected ? planningV2Colors.brand : planningV2Colors.cardBorder}`,
        bgcolor: selected ? planningV2Colors.infoBg : "#fff", color: selected ? planningV2Colors.brand : planningV2Colors.textBody,
        fontSize: 12, fontWeight: 600, cursor: disabled ? "default" : "pointer", fontFamily: "inherit",
      }}
    >
      {children}
    </Box>
  );
}

function ActionButton({ icon, danger, onClick, children }: { icon: React.ReactNode; danger?: boolean; onClick: () => void; children: React.ReactNode }) {
  return (
    <Button size="small" color={danger ? "error" : "inherit"} startIcon={icon} onClick={onClick} sx={{ justifyContent: "flex-start", textTransform: "none", fontSize: 12.5 }}>
      {children}
    </Button>
  );
}

function Checking() {
  return <Typography sx={{ fontSize: 11, color: planningV2Colors.textSecondary, mt: 0.5 }}>Vérification des disponibilités…</Typography>;
}

function Issues({ issues, fields, options, onKeepChange, onDropChange }: {
  issues: PlanningLineIssue[]; fields: Array<PlanningLineIssue["field"]>; options: ConstructionOptions;
  onKeepChange: (issue: PlanningLineIssue) => void; onDropChange: (issue: PlanningLineIssue) => void;
}) {
  return (
    <>
      {issues.filter((i) => fields.includes(i.field ?? null)).map((issue, n) => (
        <Alert key={n} severity={ISSUE_ALERT[issue.severity]} data-testid={`issue-${issue.code}`} sx={{ mt: 1, py: 0, fontSize: 12 }}>
          {issue.message}
          {issue.code === "BASE_CHANGED" && (
            <Stack direction="row" spacing={1} flexWrap="wrap" sx={{ mt: 0.5 }}>
              <Button size="small" onClick={() => onKeepChange(issue)} sx={{ textTransform: "none" }}>Garder mon choix</Button>
              <Button size="small" onClick={() => onDropChange(issue)} sx={{ textTransform: "none" }}>
                Reprendre {describeValue(issue.field as keyof PlanningLineValues, issue.current ?? null, options)}
              </Button>
            </Stack>
          )}
        </Alert>
      ))}
    </>
  );
}

function describeValue(field: keyof PlanningLineValues, value: number | string | null, options: ConstructionOptions): string {
  const list = field === "surgeonId" ? options.surgeons : field === "siteId" ? options.sites : field === "instrumentistId" ? options.instrumentists : null;
  if (list === null) return String(value);
  if (value === null) return "« à pourvoir »";
  return list.find((o) => o.id === value)?.label ?? "la valeur actuelle";
}

function describeValues(values: PlanningLineValues, options: ConstructionOptions): string {
  return [
    describeValue("surgeonId", values.surgeonId, options),
    describeValue("siteId", values.siteId, options),
    `${values.startTime}–${values.endTime}`,
    values.instrumentistId === null ? "à pourvoir" : describeValue("instrumentistId", values.instrumentistId, options),
  ].join(" · ");
}

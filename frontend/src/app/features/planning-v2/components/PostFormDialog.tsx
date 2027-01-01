import * as React from "react";
import {
  Alert, Box, Button, CircularProgress, Dialog, IconButton, Stack, ToggleButton, ToggleButtonGroup, Typography,
} from "@mui/material";
import CloseIcon from "@mui/icons-material/Close";
import CalendarTodayOutlinedIcon from "@mui/icons-material/CalendarTodayOutlined";
import RepeatOutlinedIcon from "@mui/icons-material/RepeatOutlined";
import EventRepeatOutlinedIcon from "@mui/icons-material/EventRepeatOutlined";
import PersonOutlineOutlinedIcon from "@mui/icons-material/PersonOutlineOutlined";
import PlaceOutlinedIcon from "@mui/icons-material/PlaceOutlined";
import { useQuery } from "@tanstack/react-query";

import type { SurgeonSchedulePostV2, SurgeonPostInput, MissionType, ShiftPeriod, RecurrencePreviewInput, RecurrencePreviewV2 } from "../api/planningV2.types";
import type { Site } from "../../sites/api/sites.api";
import { extractErrorV2, getShiftPeriods, previewSurgeonPostRecurrence } from "../api/planningV2.api";
import { formatLongDate, formatLongDateWithDay } from "../api/planningV2.types";
import { useDebouncedValue } from "../../../ui/hooks/useDebouncedValue";
import { fetchIncompatibilitiesOf } from "../../incompatibilities/api/incompatibilities.api";
import { SearchableSelect, type SearchableOption } from "./SearchableSelect";
import {
  RECURRENCE_PRESET_OPTIONS, LAUNCH_RECURRENCE_PRESET_OPTIONS, presetIsMonthly, presetToRecurrence, recurrenceToPreset, referenceDateForEdit,
  type RecurrencePresetKey,
} from "../api/recurrencePresets";
import { planningV2Colors, planningV2Radii, planningV2Shadows } from "../theme/tokens";

export type SimplePersonOption = SearchableOption;

interface Props {
  open: boolean;
  onClose: () => void;
  onSubmit: (input: SurgeonPostInput) => void;
  submitting: boolean;
  sites: Site[];
  surgeons: SearchableOption[];
  instrumentists: SearchableOption[];
  /** When set, the dialog edits this post; otherwise it creates a new one. */
  editingPost?: SurgeonSchedulePostV2 | null;
  /** Pre-fills the surgeon field when opened from "Ajouter un poste pour {Prénom}". */
  preselectedSurgeonId?: number | null;
}

const WEEKDAYS: Array<{ value: number; label: string }> = [
  { value: 1, label: "Lun" }, { value: 2, label: "Mar" }, { value: 3, label: "Mer" },
  { value: 4, label: "Jeu" }, { value: 5, label: "Ven" },
];

const WEEKDAYS_FULL: Array<{ value: number; label: string }> = [
  { value: 1, label: "Lundi" }, { value: 2, label: "Mardi" }, { value: 3, label: "Mercredi" },
  { value: 4, label: "Jeudi" }, { value: 5, label: "Vendredi" }, { value: 6, label: "Samedi" }, { value: 7, label: "Dimanche" },
];

const MONTH_WEEKS: Array<{ value: number; label: string }> = [
  { value: 1, label: "1er" }, { value: 2, label: "2e" }, { value: 3, label: "3e" }, { value: 4, label: "4e" }, { value: 5, label: "5e" },
];

const PERIODS: Array<{ value: ShiftPeriod; label: string; sub: string }> = [
  { value: "MATIN", label: "Matin", sub: "08h–13h" },
  { value: "APRES_MIDI", label: "Après-midi", sub: "13h–18h" },
  { value: "JOURNEE", label: "Journée", sub: "08h–18h" },
];

function today(): string {
  return new Date().toISOString().slice(0, 10);
}

export function PostFormDialog({
  open, onClose, onSubmit, submitting, sites, surgeons, instrumentists, editingPost, preselectedSurgeonId,
}: Props) {
  const isEdit = !!editingPost;

  const [surgeonId, setSurgeonId] = React.useState<number | null>(null);
  const [siteId, setSiteId] = React.useState<number | null>(null);
  const [type, setType] = React.useState<MissionType>("BLOCK");
  const [period, setPeriod] = React.useState<ShiftPeriod>("MATIN");
  const [instrumentistId, setInstrumentistId] = React.useState<number | null>(null);
  const [startDate, setStartDate] = React.useState(today());
  const [endDate, setEndDate] = React.useState("");
  const [preset, setPreset] = React.useState<RecurrencePresetKey>("WEEKLY");
  const [weekdays, setWeekdays] = React.useState<number[]>([1]);
  const [monthWeeks, setMonthWeeks] = React.useState<number[]>([1]);
  /** D-197 — « Date de référence de la rotation » (une semaine sur deux), distinct from the start date. */
  const [referenceDate, setReferenceDate] = React.useState("");

  React.useEffect(() => {
    if (!open) return;
    if (editingPost) {
      setSurgeonId(editingPost.surgeon.id);
      setSiteId(editingPost.site.id);
      setType(editingPost.type);
      setPeriod(editingPost.period);
      setInstrumentistId(editingPost.instrumentist?.id ?? null);
      setStartDate(editingPost.startDate);
      setEndDate(editingPost.endDate ?? "");
      setPreset(recurrenceToPreset(editingPost.recurrence));
      setWeekdays(editingPost.recurrence.weekdays.length ? editingPost.recurrence.weekdays : [1]);
      setMonthWeeks(editingPost.recurrence.monthWeeks.length ? editingPost.recurrence.monthWeeks : [1]);
      setReferenceDate(referenceDateForEdit(editingPost.recurrence));
    } else {
      setSurgeonId(preselectedSurgeonId ?? null);
      setSiteId(null);
      setType("BLOCK");
      setPeriod("MATIN");
      setInstrumentistId(null);
      setStartDate(today());
      setEndDate("");
      setPreset("WEEKLY");
      setWeekdays([1]);
      setMonthWeeks([1]);
      setReferenceDate("");
    }
  }, [open, editingPost, preselectedSurgeonId]);

  // Only offer periods actually configured (and active) for the selected site —
  // otherwise the manager can pick a valid-looking period that the backend will
  // reject at submit time with a 422 (D-…: enforced in SurgeonSchedulePostService).
  const shiftPeriodsQuery = useQuery({
    queryKey: ["planning-v2", "shift-periods", siteId],
    queryFn: () => getShiftPeriods(siteId as number),
    enabled: open && siteId !== null,
  });
  const configuredPeriods = new Set(
    (shiftPeriodsQuery.data?.items ?? []).filter((p) => p.active).map((p) => p.period),
  );
  const availablePeriods = siteId === null ? PERIODS : PERIODS.filter((p) => configuredPeriods.has(p.value));
  const periodsLoaded = siteId === null || shiftPeriodsQuery.isSuccess;

  React.useEffect(() => {
    if (!periodsLoaded || availablePeriods.length === 0) return;
    if (!availablePeriods.some((p) => p.value === period)) {
      setPeriod(availablePeriods[0].value);
    }
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [periodsLoaded, availablePeriods.map((p) => p.value).join(",")]);

  // D-152 — instrumentists blocked for the chosen surgeon stay listed, greyed « Bloqué par le
  // chirurgien », never selectable (the backend refuses such a post); nobody is selectable
  // before the surgeon's incompatibilities are known.
  const incompatibilitiesQuery = useQuery({
    queryKey: ["incompatibilities", "surgeon", surgeonId],
    queryFn: () => fetchIncompatibilitiesOf("surgeon", surgeonId as number),
    enabled: open && surgeonId !== null,
  });
  const instrumentistOptions: SearchableOption[] = React.useMemo(() => {
    if (surgeonId === null) return instrumentists;
    if (!incompatibilitiesQuery.data) {
      return instrumentists.map((o) => ({ ...o, disabled: true, badge: "Vérification de l'éligibilité…" }));
    }
    const blocked = new Set(incompatibilitiesQuery.data.filter((i) => i.active).map((i) => i.instrumentist.id));
    return instrumentists.map((o) => (blocked.has(o.id) ? { ...o, disabled: true, badge: "Bloqué par le chirurgien" } : o));
  }, [instrumentists, surgeonId, incompatibilitiesQuery.data]);

  const monthly = presetIsMonthly(preset);
  const alternating = preset === "EVERY_OTHER_WEEK";
  const recurrenceComplete = startDate !== "" && weekdays.length > 0 && (!monthly || monthWeeks.length > 0)
    && (!alternating || referenceDate !== "");

  /**
   * D-197 — the recurrence sent to the server: always an explicit pattern; an alternation is
   * counted from its reference date. Editing a post, the server keeps the stored (historical)
   * anchor as long as the reference date stays in the same phase, so saving never re-phases it.
   */
  const recurrence = presetToRecurrence(preset, weekdays, startDate, monthWeeks, alternating ? referenceDate : undefined);

  // D-197 — preview of the next six occurrences, computed by the server engine (never on the
  // client), refreshed on every change of the configuration.
  // Debounced by value (a JSON key), never by object identity: a new object each render would
  // re-arm the debounce on every render.
  const previewKey = useDebouncedValue(
    recurrenceComplete ? JSON.stringify({ recurrence, startDate, endDate: endDate || null, postId: editingPost?.id }) : null,
    250,
  );
  const previewInput = React.useMemo(
    () => (previewKey !== null ? (JSON.parse(previewKey) as RecurrencePreviewInput) : null),
    [previewKey],
  );
  const previewQuery = useQuery({
    queryKey: ["planning-v2", "recurrence-preview", previewInput],
    queryFn: () => previewSurgeonPostRecurrence(previewInput!),
    enabled: open && previewInput !== null,
    retry: false,
    staleTime: 0,
  });
  const previewBlocked = recurrenceComplete && previewQuery.isError;

  const canSubmit = surgeonId !== null && siteId !== null && recurrenceComplete && !previewBlocked
    && availablePeriods.length > 0;

  const surgeonName = surgeons.find((s) => s.id === surgeonId)?.label ?? "";
  const siteName = sites.find((s) => s.id === siteId)?.name ?? "";
  const periodLabel = PERIODS.find((p) => p.value === period)?.label ?? "";
  const presetLabel = RECURRENCE_PRESET_OPTIONS.find((p) => p.key === preset)?.label ?? "";

  const formSummary = surgeonId && siteId
    ? `${surgeonName} · ${siteName} · ${periodLabel} · ${presetLabel.toLowerCase()}`
    : "Complétez le formulaire pour voir le résumé.";

  function handleSubmit(event: React.MouseEvent) {
    if (event.detail > 1) return; // second click of a double click: `submitting` may not be rendered yet
    if (!canSubmit) return;
    onSubmit({
      surgeonId: surgeonId as number,
      siteId: siteId as number,
      type,
      period,
      instrumentistId: instrumentistId ?? null,
      startDate,
      endDate: endDate || null,
      recurrence,
    });
  }

  const siteOptions: SearchableOption[] = sites.map((s) => ({ id: s.id, label: s.name }));

  return (
    <Dialog
      open={open}
      onClose={onClose}
      maxWidth="sm"
      fullWidth
      slotProps={{ paper: { sx: { borderRadius: planningV2Radii.modal, boxShadow: planningV2Shadows.modal, overflow: "hidden" } } }}
    >
      <Stack direction="row" alignItems="center" justifyContent="space-between" sx={{ px: 2.75, py: 2.25, borderBottom: `1px solid ${planningV2Colors.divider}` }}>
        <Box>
          <Typography sx={{ fontSize: 16, fontWeight: 700 }}>{isEdit ? "Modifier le poste" : "Ajouter un poste"}</Typography>
          <Typography sx={{ fontSize: 12.5, color: planningV2Colors.textSecondary, mt: 0.25 }}>
            Un créneau récurrent pour un chirurgien
          </Typography>
        </Box>
        <IconButton onClick={onClose} sx={{ bgcolor: "#F1F4F7", "&:hover": { bgcolor: "#E7EBEF" } }}>
          <CloseIcon fontSize="small" />
        </IconButton>
      </Stack>

      <Box sx={{ px: 2.75, py: 2.5, maxHeight: "64vh", overflowY: "auto", display: "flex", flexDirection: "column", gap: 2.25 }}>
        <SearchableSelect
          label="Chirurgien"
          required
          icon={<PersonOutlineOutlinedIcon sx={{ fontSize: 16, color: planningV2Colors.textSecondary, mr: 0.5 }} />}
          options={surgeons}
          value={surgeonId}
          onChange={setSurgeonId}
          placeholder="Rechercher un chirurgien…"
        />

        <Stack direction="row" spacing={2} flexWrap="wrap" useFlexGap>
          <Box sx={{ flex: 1, minWidth: 200 }}>
            <SearchableSelect
              label="Site"
              required
              icon={<PlaceOutlinedIcon sx={{ fontSize: 16, color: planningV2Colors.textSecondary, mr: 0.5 }} />}
              options={siteOptions}
              value={siteId}
              onChange={setSiteId}
              placeholder="Rechercher un site…"
            />
          </Box>
          <Box>
            <Typography sx={{ fontSize: 12, fontWeight: 700, color: planningV2Colors.textBody, mb: 1 }}>Activité</Typography>
            <ToggleButtonGroup exclusive value={type} onChange={(_, v) => v && setType(v)} size="small">
              <ToggleButton value="BLOCK">Bloc</ToggleButton>
              <ToggleButton value="CONSULTATION">Consultation</ToggleButton>
            </ToggleButtonGroup>
          </Box>
        </Stack>

        <Box>
          <Typography sx={{ fontSize: 12, fontWeight: 700, color: planningV2Colors.textBody, mb: 1 }}>Période</Typography>
          {siteId !== null && periodsLoaded && availablePeriods.length === 0 ? (
            <Alert severity="warning" sx={{ fontSize: 12.5 }}>
              Aucune période active configurée pour {siteName || "ce site"}. Configurez-les depuis Planning → Réglages avant de créer un poste.
            </Alert>
          ) : (
            <ToggleButtonGroup exclusive value={period} onChange={(_, v) => v && setPeriod(v)} size="small">
              {availablePeriods.map((p) => (
                <ToggleButton key={p.value} value={p.value} sx={{ flexDirection: "column", lineHeight: 1.3, py: 0.75 }}>
                  <span>{p.label}</span>
                  <Typography component="span" sx={{ fontSize: 11, opacity: 0.7, fontVariantNumeric: "tabular-nums" }}>{p.sub}</Typography>
                </ToggleButton>
              ))}
            </ToggleButtonGroup>
          )}
        </Box>

        <SearchableSelect
          label="Récurrence"
          required
          icon={<RepeatOutlinedIcon sx={{ fontSize: 16, color: planningV2Colors.textSecondary, mr: 0.5 }} />}
          options={LAUNCH_RECURRENCE_PRESET_OPTIONS.map((o) => ({ id: hashKey(o.key), label: o.label }))}
          value={hashKey(preset)}
          onChange={(id) => {
            const found = LAUNCH_RECURRENCE_PRESET_OPTIONS.find((o) => hashKey(o.key) === id);
            if (found) setPreset(found.key);
          }}
        />

        {monthly ? (
          <Stack spacing={1.75}>
            <Box>
              <Typography sx={{ fontSize: 12, fontWeight: 700, color: planningV2Colors.textBody, mb: 1 }}>Occurrences</Typography>
              <ToggleButtonGroup value={monthWeeks} onChange={(_, v) => setMonthWeeks(v)} size="small">
                {MONTH_WEEKS.map((w) => (
                  <ToggleButton key={w.value} value={w.value}>{w.label}</ToggleButton>
                ))}
              </ToggleButtonGroup>
            </Box>
            <Box>
              <Typography sx={{ fontSize: 12, fontWeight: 700, color: planningV2Colors.textBody, mb: 1 }}>Jours</Typography>
              <ToggleButtonGroup value={weekdays} onChange={(_, v) => setWeekdays(v)} size="small">
                {WEEKDAYS_FULL.map((d) => (
                  <ToggleButton key={d.value} value={d.value}>{d.label}</ToggleButton>
                ))}
              </ToggleButtonGroup>
            </Box>
          </Stack>
        ) : (
          <Box>
            <Typography sx={{ fontSize: 12, fontWeight: 700, color: planningV2Colors.textBody, mb: 1 }}>Jours</Typography>
            <ToggleButtonGroup value={weekdays} onChange={(_, v) => setWeekdays(v)} size="small">
              {WEEKDAYS.map((d) => (
                <ToggleButton key={d.value} value={d.value}>{d.label}</ToggleButton>
              ))}
            </ToggleButtonGroup>
          </Box>
        )}

        {alternating && (
          <Box>
            <Typography sx={{ fontSize: 12, fontWeight: 700, color: planningV2Colors.textBody, mb: 1 }}>
              Date de référence de la rotation <Typography component="span" sx={{ color: "#C0392B", fontWeight: 700 }}>*</Typography>
            </Typography>
            <Box sx={{ maxWidth: 260 }}>
              <DateField
                icon={<EventRepeatOutlinedIcon sx={{ fontSize: 15, color: planningV2Colors.textSecondary }} />}
                value={referenceDate}
                onChange={setReferenceDate}
                ariaLabel="Date de référence de la rotation"
              />
            </Box>
            <Typography sx={{ fontSize: 12, color: planningV2Colors.textSecondary, mt: 0.75, lineHeight: 1.45 }}>
              Sélectionnez une date à laquelle ce poste est effectivement prévu. Le poste se répétera ensuite toutes les deux semaines, indépendamment du changement d'année.
            </Typography>
          </Box>
        )}

        <Stack direction="row" spacing={2}>
          <Box sx={{ flex: 1 }}>
            <Typography sx={{ fontSize: 12, fontWeight: 700, color: planningV2Colors.textBody, mb: 1 }}>Date de début</Typography>
            <DateField icon={<CalendarTodayOutlinedIcon sx={{ fontSize: 15, color: planningV2Colors.textSecondary }} />} value={startDate} onChange={setStartDate} />
          </Box>
          <Box sx={{ flex: 1 }}>
            <Typography sx={{ fontSize: 12, fontWeight: 700, color: planningV2Colors.textBody, mb: 1 }}>
              Date de fin <Typography component="span" sx={{ fontWeight: 500, color: planningV2Colors.textSecondary }}>· optionnelle</Typography>
            </Typography>
            <DateField icon={<CalendarTodayOutlinedIcon sx={{ fontSize: 15, color: planningV2Colors.textSecondary }} />} value={endDate} onChange={setEndDate} placeholder="Sans fin" />
          </Box>
        </Stack>

        <OccurrencePreview
          complete={recurrenceComplete}
          alternating={alternating}
          loading={previewQuery.isFetching}
          error={previewQuery.isError ? extractErrorV2(previewQuery.error) : null}
          data={previewQuery.isError ? undefined : previewQuery.data}
        />

        <SearchableSelect
          label="Instrumentiste"
          icon={<PersonOutlineOutlinedIcon sx={{ fontSize: 16, color: planningV2Colors.textSecondary, mr: 0.5 }} />}
          options={instrumentistOptions}
          value={instrumentistId}
          onChange={setInstrumentistId}
          placeholder="Rechercher une instrumentiste…"
        />
      </Box>

      <Stack direction="row" alignItems="center" justifyContent="space-between" spacing={1.5}
        sx={{ px: 2.75, py: 2, borderTop: `1px solid ${planningV2Colors.divider}`, bgcolor: "#F8FAFC" }}
      >
        <Typography sx={{ fontSize: 12.5, color: planningV2Colors.textMuted, flex: 1, minWidth: 0 }} noWrap>
          {formSummary}
        </Typography>
        <Stack direction="row" spacing={1.25}>
          <Button onClick={onClose} sx={{ height: 40, px: 2, borderRadius: planningV2Radii.button, border: `1px solid #DDE2E8`, color: planningV2Colors.textStrong, textTransform: "none", fontWeight: 600 }}>
            Annuler
          </Button>
          <Button
            variant="contained" disableElevation disabled={!canSubmit || submitting} onClick={handleSubmit}
            sx={{
              height: 40, px: 2.25, borderRadius: planningV2Radii.button, textTransform: "none", fontWeight: 600,
              bgcolor: planningV2Colors.brand, boxShadow: planningV2Shadows.button,
              "&:hover": { bgcolor: planningV2Colors.brandHover },
            }}
          >
            {isEdit ? "Enregistrer" : "Enregistrer le poste"}
          </Button>
        </Stack>
      </Stack>
    </Dialog>
  );
}

/**
 * D-197 — « Prochaines occurrences »: what the server engine computes for the configuration being
 * edited (six dates from today, inside the validity), exceptions of an existing post marked.
 */
function OccurrencePreview({ complete, alternating, loading, error, data }: {
  complete: boolean;
  alternating: boolean;
  loading: boolean;
  error: string | null;
  data: RecurrencePreviewV2 | undefined;
}) {
  return (
    <Box sx={{ border: `1px solid ${planningV2Colors.cardBorder}`, borderRadius: planningV2Radii.button, bgcolor: "#F8FAFC", px: 1.75, py: 1.5 }}>
      <Stack direction="row" alignItems="center" spacing={1} sx={{ mb: 1 }}>
        <Typography sx={{ fontSize: 12, fontWeight: 700, color: planningV2Colors.textBody }}>Prochaines occurrences</Typography>
        {loading && <CircularProgress size={12} thickness={5} />}
      </Stack>
      {!complete ? (
        <Typography sx={{ fontSize: 12.5, color: planningV2Colors.textSecondary }}>
          {alternating ? "Choisissez la date de référence de la rotation pour voir les prochaines occurrences." : "Complétez la récurrence pour voir les prochaines occurrences."}
        </Typography>
      ) : error ? (
        <Alert severity="warning" sx={{ fontSize: 12.5, py: 0 }}>{error}</Alert>
      ) : data && data.occurrences.length === 0 ? (
        <Typography sx={{ fontSize: 12.5, color: planningV2Colors.textSecondary }}>Aucune occurrence à venir dans la période de validité du poste.</Typography>
      ) : data ? (
        <Stack spacing={0.5} component="ol" sx={{ m: 0, pl: 2.25 }}>
          {data.occurrences.map((o) => (
            <Typography key={o.date} component="li" sx={{ fontSize: 13, fontWeight: 600, color: o.exception ? planningV2Colors.textSecondary : planningV2Colors.textTitle, fontVariantNumeric: "tabular-nums" }}>
              <Box component="span" sx={{ textDecoration: o.exception === "CANCELLED" ? "line-through" : "none" }}>{formatLongDateWithDay(o.date)}</Box>
              {o.exception === "CANCELLED" && <Box component="span" sx={{ fontWeight: 500 }}> — annulée (exception)</Box>}
              {o.exception === "MOVED" && <Box component="span" sx={{ fontWeight: 500 }}> — déplacée{o.movedTo ? ` au ${formatLongDate(o.movedTo)}` : ""} (exception)</Box>}
            </Typography>
          ))}
        </Stack>
      ) : null}
      {data?.phaseChanged && !error && (
        <Alert severity="info" sx={{ fontSize: 12.5, mt: 1.25 }}>
          Cette date de référence change la rotation du poste. Les missions déjà publiées ne sont pas modifiées : la nouvelle rotation s'appliquera aux prochains plannings générés.
        </Alert>
      )}
    </Box>
  );
}

function DateField({ icon, value, onChange, ariaLabel }: { icon: React.ReactNode; value: string; onChange: (v: string) => void; placeholder?: string; ariaLabel?: string }) {
  return (
    <Box
      sx={{
        display: "flex", alignItems: "center", gap: 1.1, height: 42, px: 1.6,
        border: `1px solid ${planningV2Colors.cardBorder}`, borderRadius: planningV2Radii.button, bgcolor: "#F8FAFC",
      }}
    >
      {icon}
      <Box
        component="input"
        type="date"
        aria-label={ariaLabel}
        value={value}
        onChange={(e: React.ChangeEvent<HTMLInputElement>) => onChange(e.target.value)}
        sx={{
          border: "none", background: "transparent", outline: "none", fontFamily: "inherit",
          fontSize: 13.5, fontWeight: 600, color: value ? planningV2Colors.textTitle : planningV2Colors.textSecondary,
          width: "100%", fontVariantNumeric: "tabular-nums",
        }}
      />
    </Box>
  );
}

// Stable small-int key for preset strings, so they can flow through SearchableSelect's
// numeric id contract without introducing a second option-shape just for this field.
function hashKey(key: string): number {
  let h = 0;
  for (let i = 0; i < key.length; i++) h = (h * 31 + key.charCodeAt(i)) | 0;
  return Math.abs(h);
}

import * as React from "react";
import {
  Alert, Box, Button, CircularProgress, Dialog, IconButton, Stack, TextField, ToggleButton, ToggleButtonGroup, Typography,
} from "@mui/material";
import CloseIcon from "@mui/icons-material/Close";
import PlaceOutlinedIcon from "@mui/icons-material/PlaceOutlined";
import RepeatOutlinedIcon from "@mui/icons-material/RepeatOutlined";
import { useQuery } from "@tanstack/react-query";

import type { FreePostInput, FreePostPreviewInput, FreePostPreviewV2, FreeSchedulePostV2, ShiftPeriod } from "../api/planningV2.types";
import { formatLongDate, formatLongDateWithDay } from "../api/planningV2.types";
import type { Site } from "../../sites/api/sites.api";
import { extractErrorV2, getShiftPeriods, previewFreePost } from "../api/planningV2.api";
import { useDebouncedValue } from "../../../ui/hooks/useDebouncedValue";
import { SearchableSelect, type SearchableOption } from "./SearchableSelect";
import {
  LAUNCH_RECURRENCE_PRESET_OPTIONS, presetIsMonthly, presetToRecurrence, recurrenceToPreset, referenceDateForEdit,
  type RecurrencePresetKey,
} from "../api/recurrencePresets";
import { planningV2Colors, planningV2Radii, planningV2Shadows } from "../theme/tokens";

interface Props {
  open: boolean;
  onClose: () => void;
  onSubmit: (input: FreePostInput) => void;
  submitting: boolean;
  sites: Site[];
  /** When set, the dialog edits this free post (its site cannot change); otherwise it creates one. */
  editingPost?: FreeSchedulePostV2 | null;
}

const PERIODS: Array<{ value: ShiftPeriod; label: string }> = [
  { value: "MATIN", label: "Matin" },
  { value: "APRES_MIDI", label: "Après-midi" },
  { value: "JOURNEE", label: "Journée" },
];

const WEEKDAYS: Array<{ value: number; label: string }> = [
  { value: 1, label: "Lun" }, { value: 2, label: "Mar" }, { value: 3, label: "Mer" },
  { value: 4, label: "Jeu" }, { value: 5, label: "Ven" }, { value: 6, label: "Sam" }, { value: 7, label: "Dim" },
];

const MONTH_WEEKS: Array<{ value: number; label: string }> = [
  { value: 1, label: "1er" }, { value: 2, label: "2e" }, { value: 3, label: "3e" }, { value: 4, label: "4e" }, { value: 5, label: "5e" },
];

function today(): string {
  return new Date().toISOString().slice(0, 10);
}

/**
 * D-194 — « Ajouter un poste libre » / « Modifier le poste libre » : un créneau récurrent sans
 * chirurgien. Le titre proposé, les horaires par défaut, les prochaines dates et l'impact d'une
 * modification sur les dates déjà publiées viennent du serveur (jamais calculés ici). Activer /
 * désactiver un poste et les exceptions date par date sont des actions dédiées du détail du poste.
 */
export function FreePostFormDialog({ open, onClose, onSubmit, submitting, sites, editingPost }: Props) {
  const isEdit = !!editingPost;

  const [title, setTitle] = React.useState("");
  const [titleTouched, setTitleTouched] = React.useState(false);
  const [siteId, setSiteId] = React.useState<number | null>(null);
  const [period, setPeriod] = React.useState<ShiftPeriod>("JOURNEE");
  const [startTime, setStartTime] = React.useState("");
  const [endTime, setEndTime] = React.useState("");
  const [hoursTouched, setHoursTouched] = React.useState(false);
  const [startDate, setStartDate] = React.useState(today());
  const [endDate, setEndDate] = React.useState("");
  const [preset, setPreset] = React.useState<RecurrencePresetKey>("WEEKLY");
  const [weekdays, setWeekdays] = React.useState<number[]>([1]);
  const [monthWeeks, setMonthWeeks] = React.useState<number[]>([1]);
  const [referenceDate, setReferenceDate] = React.useState("");
  const [leadDays, setLeadDays] = React.useState("14");

  React.useEffect(() => {
    if (!open) return;
    if (editingPost) {
      setTitle(editingPost.title);
      setTitleTouched(true);
      setSiteId(editingPost.site.id);
      setPeriod(editingPost.period);
      setStartTime(editingPost.startTime);
      setEndTime(editingPost.endTime);
      setHoursTouched(true);
      setStartDate(editingPost.startDate);
      setEndDate(editingPost.endDate ?? "");
      setPreset(recurrenceToPreset(editingPost.recurrence));
      setWeekdays(editingPost.recurrence.weekdays.length ? editingPost.recurrence.weekdays : [1]);
      setMonthWeeks(editingPost.recurrence.monthWeeks.length ? editingPost.recurrence.monthWeeks : [1]);
      setReferenceDate(referenceDateForEdit(editingPost.recurrence));
      setLeadDays(String(editingPost.releaseLeadDays ?? 14));
    } else {
      setTitle("");
      setTitleTouched(false);
      setSiteId(null);
      setPeriod("JOURNEE");
      setStartTime("");
      setEndTime("");
      setHoursTouched(false);
      setStartDate(today());
      setEndDate("");
      setPreset("WEEKLY");
      setWeekdays([1]);
      setMonthWeeks([1]);
      setReferenceDate("");
      setLeadDays("14");
    }
  }, [open, editingPost]);

  const shiftPeriodsQuery = useQuery({
    queryKey: ["planning-v2", "shift-periods", siteId],
    queryFn: () => getShiftPeriods(siteId as number),
    enabled: open && siteId !== null,
  });
  const configured = new Set((shiftPeriodsQuery.data?.items ?? []).filter((p) => p.active).map((p) => p.period));
  const availablePeriods = siteId === null ? PERIODS : PERIODS.filter((p) => configured.has(p.value));
  const periodsLoaded = siteId === null || shiftPeriodsQuery.isSuccess;

  React.useEffect(() => {
    if (!periodsLoaded || availablePeriods.length === 0) return;
    if (!availablePeriods.some((p) => p.value === period)) setPeriod(availablePeriods[0].value);
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [periodsLoaded, availablePeriods.map((p) => p.value).join(",")]);

  const monthly = presetIsMonthly(preset);
  const alternating = preset === "EVERY_OTHER_WEEK";
  const recurrenceComplete = startDate !== "" && weekdays.length > 0 && (!monthly || monthWeeks.length > 0)
    && (!alternating || referenceDate !== "");
  const recurrence = presetToRecurrence(preset, weekdays, startDate, monthWeeks, alternating ? referenceDate : undefined);
  const sendHours = hoursTouched && startTime !== "" && endTime !== "";

  // Server preview (D-197 engine): next dates, dates inside the 13-week horizon, suggested title,
  // the site's default hours and — editing — what saving would do to already published dates.
  const previewKey = useDebouncedValue(
    recurrenceComplete && siteId !== null
      ? JSON.stringify({
        postId: editingPost?.id, siteId, period, startDate, endDate: endDate || null, recurrence,
        ...(sendHours ? { startTime, endTime } : {}),
      } satisfies FreePostPreviewInput)
      : null,
    250,
  );
  const previewInput = React.useMemo(() => (previewKey ? (JSON.parse(previewKey) as FreePostPreviewInput) : null), [previewKey]);
  const previewQuery = useQuery({
    queryKey: ["planning-v2", "free-post-preview", previewInput],
    queryFn: () => previewFreePost(previewInput!),
    enabled: open && previewInput !== null,
    retry: false,
    staleTime: 0,
  });
  const preview = previewQuery.isError ? undefined : previewQuery.data;

  React.useEffect(() => {
    if (!preview) return;
    if (!titleTouched && preview.suggestedTitle) setTitle(preview.suggestedTitle);
    if (!hoursTouched && preview.defaultHours) {
      setStartTime(preview.defaultHours.startTime);
      setEndTime(preview.defaultHours.endTime);
    }
  }, [preview, titleTouched, hoursTouched]);

  const canSubmit = title.trim() !== "" && siteId !== null && recurrenceComplete && availablePeriods.length > 0
    && !previewQuery.isError && startTime !== "" && endTime !== "" && leadDays !== "";

  // Recette D-194 (A-01) — a double click fired two creations before `submitting` re-rendered the
  // button disabled: one submission per opening, released when the request ends.
  const inFlight = React.useRef(false);
  React.useEffect(() => { if (!submitting) inFlight.current = false; }, [submitting]);
  React.useEffect(() => { inFlight.current = false; }, [open]);

  function handleSubmit() {
    if (!canSubmit || submitting || inFlight.current) return;
    inFlight.current = true;
    onSubmit({
      title: title.trim(),
      siteId: siteId as number,
      period,
      startTime,
      endTime,
      startDate,
      endDate: endDate || null,
      recurrence,
      releaseLeadDays: Number(leadDays),
    });
  }

  const siteOptions: SearchableOption[] = sites.map((s) => ({ id: s.id, label: s.name }));
  const siteName = sites.find((s) => s.id === siteId)?.name ?? editingPost?.site.name ?? "";

  return (
    <Dialog
      open={open} onClose={onClose} maxWidth="sm" fullWidth
      slotProps={{ paper: { sx: { borderRadius: planningV2Radii.modal, boxShadow: planningV2Shadows.modal, overflow: "hidden" } } }}
    >
      <Stack direction="row" alignItems="center" justifyContent="space-between" sx={{ px: 2.75, py: 2.25, borderBottom: `1px solid ${planningV2Colors.divider}` }}>
        <Box>
          <Typography sx={{ fontSize: 16, fontWeight: 700 }}>{isEdit ? "Modifier le poste libre" : "Ajouter un poste libre"}</Typography>
          <Typography sx={{ fontSize: 12.5, color: planningV2Colors.textSecondary, mt: 0.25 }}>
            Un créneau récurrent sans chirurgien : ses dates sont proposées dans « Salles disponibles ».
          </Typography>
        </Box>
        <IconButton onClick={onClose} aria-label="Fermer" sx={{ bgcolor: "#F1F4F7", "&:hover": { bgcolor: "#E7EBEF" } }}>
          <CloseIcon fontSize="small" />
        </IconButton>
      </Stack>

      <Box sx={{ px: 2.75, py: 2.5, maxHeight: "64vh", overflowY: "auto", display: "flex", flexDirection: "column", gap: 2.25 }}>
        {isEdit ? (
          <Box>
            <FieldLabel>Site</FieldLabel>
            <Stack direction="row" spacing={0.75} alignItems="center">
              <PlaceOutlinedIcon sx={{ fontSize: 16, color: planningV2Colors.textSecondary }} />
              <Typography sx={{ fontSize: 13.5, fontWeight: 600 }}>{siteName}</Typography>
            </Stack>
            <Typography sx={{ fontSize: 12, color: planningV2Colors.textSecondary, mt: 0.5 }}>
              Le site d'un poste libre ne change pas : créez un autre poste pour un autre site.
            </Typography>
          </Box>
        ) : (
          <SearchableSelect
            label="Site" required
            icon={<PlaceOutlinedIcon sx={{ fontSize: 16, color: planningV2Colors.textSecondary, mr: 0.5 }} />}
            options={siteOptions} value={siteId} onChange={setSiteId} placeholder="Rechercher un site…"
          />
        )}

        <Box>
          <FieldLabel>Titre du poste</FieldLabel>
          <TextField
            size="small" fullWidth value={title} inputProps={{ maxLength: 120, "aria-label": "Titre du poste" }}
            placeholder="Ex. Mercredi – Delta salle 4"
            onChange={(e) => { setTitle(e.target.value); setTitleTouched(true); }}
          />
        </Box>

        <Box>
          <FieldLabel>Période</FieldLabel>
          {siteId !== null && periodsLoaded && availablePeriods.length === 0 ? (
            <Alert severity="warning" sx={{ fontSize: 12.5 }}>
              Aucune période active configurée pour {siteName || "ce site"}. Configurez-les depuis Planning → Réglages.
            </Alert>
          ) : (
            <ToggleButtonGroup exclusive size="small" value={period} onChange={(_, v) => { if (v) { setPeriod(v); if (!isEdit) setHoursTouched(false); } }}>
              {availablePeriods.map((p) => <ToggleButton key={p.value} value={p.value}>{p.label}</ToggleButton>)}
            </ToggleButtonGroup>
          )}
        </Box>

        <Stack direction="row" spacing={2}>
          <Box sx={{ flex: 1 }}>
            <FieldLabel>Début</FieldLabel>
            <TextField size="small" type="time" fullWidth value={startTime} inputProps={{ "aria-label": "Heure de début" }}
              onChange={(e) => { setStartTime(e.target.value); setHoursTouched(true); }} />
          </Box>
          <Box sx={{ flex: 1 }}>
            <FieldLabel>Fin</FieldLabel>
            <TextField size="small" type="time" fullWidth value={endTime} inputProps={{ "aria-label": "Heure de fin" }}
              onChange={(e) => { setEndTime(e.target.value); setHoursTouched(true); }} />
          </Box>
        </Stack>

        <SearchableSelect
          label="Récurrence" required
          icon={<RepeatOutlinedIcon sx={{ fontSize: 16, color: planningV2Colors.textSecondary, mr: 0.5 }} />}
          options={LAUNCH_RECURRENCE_PRESET_OPTIONS.map((o, i) => ({ id: i + 1, label: o.label }))}
          value={LAUNCH_RECURRENCE_PRESET_OPTIONS.findIndex((o) => o.key === preset) + 1}
          onChange={(id) => { const found = LAUNCH_RECURRENCE_PRESET_OPTIONS[(id ?? 0) - 1]; if (found) setPreset(found.key); }}
        />

        {monthly && (
          <Box>
            <FieldLabel>Occurrences dans le mois</FieldLabel>
            <ToggleButtonGroup size="small" value={monthWeeks} onChange={(_, v) => setMonthWeeks(v)}>
              {MONTH_WEEKS.map((w) => <ToggleButton key={w.value} value={w.value}>{w.label}</ToggleButton>)}
            </ToggleButtonGroup>
          </Box>
        )}
        <Box>
          <FieldLabel>Jours</FieldLabel>
          <ToggleButtonGroup size="small" value={weekdays} onChange={(_, v) => setWeekdays(v)}>
            {WEEKDAYS.map((d) => <ToggleButton key={d.value} value={d.value}>{d.label}</ToggleButton>)}
          </ToggleButtonGroup>
        </Box>

        {alternating && (
          <Box>
            <FieldLabel required>Date de référence de la rotation</FieldLabel>
            <TextField size="small" type="date" value={referenceDate} sx={{ maxWidth: 220 }}
              inputProps={{ "aria-label": "Date de référence de la rotation" }} onChange={(e) => setReferenceDate(e.target.value)} />
            <Typography sx={{ fontSize: 12, color: planningV2Colors.textSecondary, mt: 0.75, lineHeight: 1.45 }}>
              Une date à laquelle ce poste a effectivement lieu. Il se répète ensuite toutes les deux semaines, indépendamment du changement d'année.
            </Typography>
          </Box>
        )}

        <Stack direction="row" spacing={2}>
          <Box sx={{ flex: 1 }}>
            <FieldLabel>Date de début</FieldLabel>
            <TextField size="small" type="date" fullWidth value={startDate} inputProps={{ "aria-label": "Date de début" }} onChange={(e) => setStartDate(e.target.value)} />
          </Box>
          <Box sx={{ flex: 1 }}>
            <FieldLabel optional>Date de fin</FieldLabel>
            <TextField size="small" type="date" fullWidth value={endDate} inputProps={{ "aria-label": "Date de fin" }} onChange={(e) => setEndDate(e.target.value)} />
          </Box>
        </Stack>

        <Box>
          <FieldLabel>Libération de l'instrumentiste sans réservation</FieldLabel>
          <Stack direction="row" spacing={1} alignItems="center">
            <TextField size="small" type="number" value={leadDays} sx={{ width: 90 }} inputProps={{ "aria-label": "Jours avant la date", min: 0, max: 60 }} onChange={(e) => setLeadDays(e.target.value)} />
            <Typography sx={{ fontSize: 13 }}>jours avant la date. Le créneau reste proposé aux chirurgiens.</Typography>
          </Stack>
        </Box>

        <FreePostPreview
          complete={recurrenceComplete && siteId !== null}
          loading={previewQuery.isFetching}
          error={previewQuery.isError ? extractErrorV2(previewQuery.error) : null}
          data={preview}
        />

        <Typography sx={{ fontSize: 12, color: planningV2Colors.textSecondary }}>
          Les exceptions (date retirée, horaires d'un jour) se gèrent date par date dans le détail du poste.
        </Typography>
      </Box>

      <Stack direction="row" justifyContent="flex-end" spacing={1.25} sx={{ px: 2.75, py: 2, borderTop: `1px solid ${planningV2Colors.divider}`, bgcolor: "#F8FAFC" }}>
        <Button onClick={onClose} sx={{ height: 40, px: 2, borderRadius: planningV2Radii.button, border: "1px solid #DDE2E8", color: planningV2Colors.textStrong, textTransform: "none", fontWeight: 600 }}>
          Annuler
        </Button>
        <Button
          variant="contained" disableElevation disabled={!canSubmit || submitting} onClick={handleSubmit}
          sx={{ height: 40, px: 2.25, borderRadius: planningV2Radii.button, textTransform: "none", fontWeight: 600, bgcolor: planningV2Colors.brand, boxShadow: planningV2Shadows.button, "&:hover": { bgcolor: planningV2Colors.brandHover } }}
        >
          {isEdit ? "Enregistrer" : "Créer le poste libre"}
        </Button>
      </Stack>
    </Dialog>
  );
}

function FieldLabel({ children, required, optional }: { children: React.ReactNode; required?: boolean; optional?: boolean }) {
  return (
    <Typography sx={{ fontSize: 12, fontWeight: 700, color: planningV2Colors.textBody, mb: 1 }}>
      {children}
      {required && <Typography component="span" sx={{ color: "#C0392B", fontWeight: 700 }}> *</Typography>}
      {optional && <Typography component="span" sx={{ fontWeight: 500, color: planningV2Colors.textSecondary }}> · optionnelle</Typography>}
    </Typography>
  );
}

/** Next dates and — editing — the server's impact on already published dates, before saving. */
function FreePostPreview({ complete, loading, error, data }: {
  complete: boolean; loading: boolean; error: string | null; data: FreePostPreviewV2 | undefined;
}) {
  const impact = data?.impact ?? null;
  const changes = impact ? impact.created + impact.withdrawn + impact.restored + impact.retimed : 0;
  return (
    <Box sx={{ border: `1px solid ${planningV2Colors.cardBorder}`, borderRadius: planningV2Radii.button, bgcolor: "#F8FAFC", px: 1.75, py: 1.5 }}>
      <Stack direction="row" alignItems="center" spacing={1} sx={{ mb: 1 }}>
        <Typography sx={{ fontSize: 12, fontWeight: 700, color: planningV2Colors.textBody }}>Prochaines dates</Typography>
        {loading && <CircularProgress size={12} thickness={5} />}
      </Stack>
      {!complete ? (
        <Typography sx={{ fontSize: 12.5, color: planningV2Colors.textSecondary }}>Choisissez le site et complétez la récurrence pour voir les prochaines dates.</Typography>
      ) : error ? (
        <Alert severity="warning" sx={{ fontSize: 12.5, py: 0 }}>{error}</Alert>
      ) : data && data.occurrences.length === 0 ? (
        <Typography sx={{ fontSize: 12.5, color: planningV2Colors.textSecondary }}>Aucune date à venir dans la période de validité.</Typography>
      ) : data ? (
        <>
          <Stack spacing={0.5} component="ol" sx={{ m: 0, pl: 2.25 }}>
            {data.occurrences.map((d) => (
              <Typography key={d} component="li" sx={{ fontSize: 13, fontWeight: 600, fontVariantNumeric: "tabular-nums" }}>{formatLongDateWithDay(d)}</Typography>
            ))}
          </Stack>
          <Typography sx={{ fontSize: 12, color: planningV2Colors.textSecondary, mt: 1 }}>
            {data.occurrencesInHorizon} date{data.occurrencesInHorizon > 1 ? "s" : ""} publiée{data.occurrencesInHorizon > 1 ? "s" : ""} dans « Salles disponibles » jusqu'au {formatLongDate(data.horizonEnd)} ; les suivantes au fil des semaines.
          </Typography>
        </>
      ) : null}
      {impact && !error && changes > 0 && (
        <Alert severity="info" sx={{ fontSize: 12.5, mt: 1.25 }} data-testid="free-post-impact">
          En enregistrant : {[
            impact.created ? `${impact.created} date(s) ajoutée(s)` : null,
            impact.withdrawn ? `${impact.withdrawn} date(s) non réservée(s) retirée(s)` : null,
            impact.restored ? `${impact.restored} date(s) remise(s) à disposition` : null,
            impact.retimed ? `${impact.retimed} date(s) aux nouveaux horaires` : null,
          ].filter(Boolean).join(" · ")}.
        </Alert>
      )}
      {impact && !error && impact.reservedKept.length > 0 && (
        <Alert severity="warning" sx={{ fontSize: 12.5, mt: 1.25 }} data-testid="free-post-reserved-kept">
          {impact.reservedKept.length} date(s) déjà réservée(s) ne correspondent plus à la récurrence et sont conservées telles quelles :{" "}
          {impact.reservedKept.map((r) => `${formatLongDate(r.date)}${r.reservedBy ? ` (${r.reservedBy})` : ""}`).join(", ")}.
          Une réservation ne s'annule jamais par une modification du poste.
        </Alert>
      )}
    </Box>
  );
}

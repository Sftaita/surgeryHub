import * as React from "react";
import { Alert, Box, Button, CircularProgress, Dialog, DialogActions, DialogContent, DialogTitle, Stack, TextField, Typography } from "@mui/material";
import { useMutation, useQuery } from "@tanstack/react-query";

import type { FreePostConversionPreviewV2, FreeSchedulePostV2, SurgeonSchedulePostV2 } from "../api/planningV2.types";
import { formatLongDate, formatLongDateWithDay, summarizeRecurrence } from "../api/planningV2.types";
import { convertToFreePost, extractErrorV2, previewFreePostConversion } from "../api/planningV2.api";
import { planningV2Colors } from "../theme/tokens";

const MANUAL_LABELS: Record<string, string> = { MOVED: "date déplacée", TIME_OVERRIDE: "horaires modifiés", INSTRUMENTIST_OVERRIDE: "instrumentiste remplacée" };

/** D-194 (lot 02b) — the nominative post stops the day before; the server says what each date becomes, before anything is written. */
export function ConvertToFreePostDialog({ post, onClose, onConverted }: {
  post: SurgeonSchedulePostV2 | null; onClose: () => void; onConverted: (free: FreeSchedulePostV2) => void;
}) {
  const [date, setDate] = React.useState("");
  const [title, setTitle] = React.useState<string | null>(null);
  React.useEffect(() => { setDate(""); setTitle(null); }, [post?.id]);

  const preview = useQuery({
    queryKey: ["planning-v2", "free-post-conversion", post?.id, date],
    queryFn: () => previewFreePostConversion(post!.id, date),
    enabled: !!post && /^\d{4}-\d{2}-\d{2}$/.test(date),
    retry: false, gcTime: 0, staleTime: 0,
  });
  const sending = React.useRef(false);
  const mutation = useMutation({
    mutationFn: (p: FreePostConversionPreviewV2) => convertToFreePost(post!.id, { effectiveDate: date, fingerprint: p.fingerprint, title: title ?? p.suggestedTitle }),
    onSuccess: (free) => onConverted(free),
    // The refusal may come from a situation that changed: show the current one.
    onError: () => { void preview.refetch(); },
    onSettled: () => { sending.current = false; },
  });
  const p = preview.data;
  const blocked = (p?.blockingDrafts.length ?? 0) > 0;
  const submit = () => {
    if (!p || sending.current) return;
    sending.current = true;
    mutation.mutate(p);
  };

  return (
    <Dialog open={!!post} onClose={mutation.isPending ? undefined : onClose} maxWidth="sm" fullWidth>
      <DialogTitle sx={{ fontSize: 17, fontWeight: 700 }}>Convertir en poste libre</DialogTitle>
      <DialogContent>
        {post && (
          <Stack spacing={2}>
            <Typography sx={{ fontSize: 13.5 }}>
              {post.surgeon.name ?? post.surgeon.email} · {post.site.name} · {summarizeRecurrence(post.recurrence)}. Le poste s'arrête la veille de la date choisie, puis ses dates sont proposées à tous les chirurgiens du site.
            </Typography>
            <TextField
              type="date" size="small" label="Poste libre à partir du" value={date} disabled={mutation.isPending}
              onChange={(e) => { setDate(e.target.value); mutation.reset(); }} slotProps={{ inputLabel: { shrink: true } }}
            />
            {preview.isFetching && !p && <Box sx={{ textAlign: "center" }}><CircularProgress size={22} /></Box>}
            {preview.isError && <Alert severity="error">{extractErrorV2(preview.error)}</Alert>}
            {mutation.isError && <Alert severity="error">{extractErrorV2(mutation.error)}</Alert>}
            {p && blocked && (
              <Alert severity="warning">
                Un planning en construction couvre ces dates ({p.blockingDrafts.map((d) => `${formatLongDate(d.periodStart)} – ${formatLongDate(d.periodEnd)}`).join(", ")}). Publiez-le ou supprimez-le avant de convertir.
              </Alert>
            )}
            {p && !blocked && (
              <>
                <TextField size="small" label="Titre du poste libre" value={title ?? p.suggestedTitle} onChange={(e) => setTitle(e.target.value)} disabled={mutation.isPending} slotProps={{ htmlInput: { maxLength: 120 } }} />
                <Typography sx={{ fontSize: 13.5 }}>
                  Dernier jour du poste actuel : <strong>{formatLongDate(p.nominativeEnd)}</strong>.{" "}
                  {p.offeredDates.length > 0
                    ? `${p.offeredDates.length} date${p.offeredDates.length > 1 ? "s" : ""} proposée${p.offeredDates.length > 1 ? "s" : ""} d'ici au ${formatLongDate(p.horizonEnd)}, à partir du ${formatLongDate(p.offeredDates[0])}.`
                    : "Aucune date proposée pour le moment."}
                </Typography>
                {p.withheld.length > 0 && (
                  <DateList title="Dates non proposées" items={p.withheld.map((w) => [w.date, withheldLabel(w)])} />
                )}
                {p.manualExceptions.length > 0 && (
                  <DateList title="Exceptions non reprises, à revoir après la conversion" items={p.manualExceptions.map((m) => [m.date, MANUAL_LABELS[m.type] ?? "exception"])} />
                )}
                <Typography sx={{ fontSize: 12.5, color: planningV2Colors.textSecondary }}>
                  Les missions publiées restent telles quelles. Personne n'est prévenu par cette action.
                </Typography>
              </>
            )}
          </Stack>
        )}
      </DialogContent>
      <DialogActions>
        <Button onClick={onClose} disabled={mutation.isPending} sx={{ textTransform: "none" }}>Annuler</Button>
        <Button variant="contained" disableElevation onClick={submit} disabled={!p || blocked || preview.isFetching || mutation.isPending || (title ?? p.suggestedTitle).trim() === ""} sx={{ textTransform: "none" }}>
          Convertir
        </Button>
      </DialogActions>
    </Dialog>
  );
}

function withheldLabel(w: FreePostConversionPreviewV2["withheld"][number]): string {
  if (w.reason === "MISSION") return `mission conservée${w.mission?.instrumentist ? ` (${w.mission.instrumentist})` : ""}`;
  return w.reason === "RELEASED_ROOM" ? "salle déjà libérée par une absence" : "date annulée";
}

function DateList({ title, items }: { title: string; items: Array<[string, string]> }) {
  return (
    <Box>
      <Typography sx={{ fontSize: 13, fontWeight: 700 }}>{title}</Typography>
      <Box component="ul" sx={{ m: 0, pl: 2.5, maxHeight: 180, overflowY: "auto", fontSize: 13 }}>
        {items.map(([date, label]) => <li key={date}>{formatLongDateWithDay(date)} : {label}</li>)}
      </Box>
    </Box>
  );
}

import * as React from "react";
import {
  Alert, Box, Button, Chip, CircularProgress, Dialog, DialogActions, DialogContent, DialogTitle, Stack, TextField, Typography,
} from "@mui/material";
import EditOutlinedIcon from "@mui/icons-material/EditOutlined";
import { useMutation, useQuery, useQueryClient } from "@tanstack/react-query";

import type { PreassignmentV2, FreeSchedulePostV2, FreePostOccurrenceV2, FreePostWithdrawnReason } from "../api/planningV2.types";
import { formatLongDate, formatLongDateWithDay, summarizeRecurrence } from "../api/planningV2.types";
import {
  deactivateFreePost, extractErrorV2, getFreePostOccurrences, reactivateFreePost, releasePreassignment,
  rescheduleFreePostOccurrence, restoreFreePostOccurrence, withdrawFreePostOccurrence,
} from "../api/planningV2.api";
import { useToast } from "../../../ui/toast/useToast";
import { EmptyAvatar } from "../../../ui/avatar/PersonAvatar";
import { formatDeadline } from "../../room-takeover/roomTakeoverFormat";
import { PreassignmentOfferDialog } from "./PreassignmentOfferDialog";
import { planningV2Colors, planningV2Radii, planningV2Shadows } from "../theme/tokens";

const PERIOD_LABELS: Record<string, string> = { MATIN: "Matin", APRES_MIDI: "Après-midi", JOURNEE: "Journée" };

const WITHDRAWN_LABELS: Record<FreePostWithdrawnReason, string> = {
  MANAGER_EXCEPTION: "Retirée (exception)",
  POST_DEACTIVATED: "Retirée (poste désactivé)",
  POST_CHANGED: "Retirée (récurrence modifiée)",
  RESERVATION_CANCELLED: "Retirée (réservation annulée)",
};

export const FREE_POSTS_QUERY_KEY = ["planning-v2", "free-posts"] as const;

/**
 * D-194 — the selected free post: its configuration, the server's counters and its materialized
 * dates (13-week horizon) with the one-off actions the server allows on each of them.
 */
export function FreePostDetail({ post, onEdit }: { post: FreeSchedulePostV2; onEdit: (p: FreeSchedulePostV2) => void }) {
  const toast = useToast();
  const qc = useQueryClient();
  const [confirmToggle, setConfirmToggle] = React.useState(false);
  const [confirmWithdraw, setConfirmWithdraw] = React.useState<FreePostOccurrenceV2 | null>(null);
  const [offering, setOffering] = React.useState(false);
  const [releasing, setReleasing] = React.useState<FreePostOccurrenceV2 | null>(null);
  const [rescheduling, setRescheduling] = React.useState<FreePostOccurrenceV2 | null>(null);

  const occurrencesQuery = useQuery({
    queryKey: [...FREE_POSTS_QUERY_KEY, post.id, "occurrences"],
    queryFn: () => getFreePostOccurrences(post.id),
  });

  function refresh() {
    qc.invalidateQueries({ queryKey: FREE_POSTS_QUERY_KEY });
    qc.invalidateQueries({ queryKey: ["planning-v2", "available-rooms"] });
  }

  const toggleMutation = useMutation({
    mutationFn: () => (post.status === "ACTIVE" ? deactivateFreePost(post.id) : reactivateFreePost(post.id)),
    onSuccess: (res) => {
      const kept = res.impact.reservedKept.length;
      toast.success(res.status === "ACTIVE"
        ? `Poste libre réactivé · ${res.impact.restored + res.impact.created} date(s) remise(s) à disposition`
        : `Poste libre désactivé · ${res.impact.withdrawn} date(s) retirée(s)${kept ? ` · ${kept} réservation(s) conservée(s)` : ""}`);
      setConfirmToggle(false);
      refresh();
    },
    onError: (err) => toast.error(extractErrorV2(err)),
  });
  const occurrenceMutation = useMutation({
    mutationFn: async (action: { kind: "withdraw" | "restore"; slot: FreePostOccurrenceV2 } | { kind: "reschedule"; slot: FreePostOccurrenceV2; startTime: string; endTime: string }) => {
      if (action.kind === "reschedule") {
        return rescheduleFreePostOccurrence(action.slot.id, { startTime: action.startTime, endTime: action.endTime });
      }
      if (action.kind === "withdraw") return withdrawFreePostOccurrence(action.slot.id);
      return restoreFreePostOccurrence(action.slot.id);
    },
    onSuccess: (_, action) => {
      toast.success(action.kind === "withdraw" ? "Date retirée" : action.kind === "restore" ? "Date remise à disposition" : "Horaires de la date modifiés");
      setConfirmWithdraw(null);
      setRescheduling(null);
      refresh();
    },
    onError: (err) => toast.error(extractErrorV2(err)),
  });

  const releasingNow = React.useRef(false); // a double click: one request
  const releaseMutation = useMutation({
    mutationFn: (preassignmentId: number) => releasePreassignment(preassignmentId),
    onSuccess: () => toast.success("Instrumentiste libérée. La date reste proposée aux chirurgiens."),
    onError: (err) => toast.error(extractErrorV2(err)),
    onSettled: () => { releasingNow.current = false; setReleasing(null); refresh(); },
  });

  const active = post.status === "ACTIVE";

  return (
    <>
      <Stack direction="row" justifyContent="space-between" alignItems="flex-start" flexWrap="wrap" gap={1.5} sx={{ mb: 2.75 }}>
        <Stack direction="row" spacing={1.75} alignItems="center" sx={{ minWidth: 0 }}>
          <EmptyAvatar size={56} />
          <Box sx={{ minWidth: 0 }}>
            <Stack direction="row" spacing={1} alignItems="center">
              <Typography sx={{ fontSize: 21, fontWeight: 800, letterSpacing: "-0.02em" }}>{post.title}</Typography>
              {!active && <Chip size="small" label="Inactif" />}
            </Stack>
            <Typography sx={{ fontSize: 13, color: planningV2Colors.textMuted, mt: 0.4 }}>
              Poste libre · {post.site.name} · {PERIOD_LABELS[post.period]} {post.startTime}–{post.endTime}
              {post.convertedFrom && ` · à la suite du poste de ${post.convertedFrom.surgeonName ?? "son titulaire"}`}
            </Typography>
          </Box>
        </Stack>
        <Stack direction="row" spacing={1}>
          {active && (
            <Button size="small" variant="outlined" onClick={() => setOffering(true)} sx={{ textTransform: "none", fontWeight: 600 }}>
              Proposer à une instrumentiste
            </Button>
          )}
          {post.allowedActions.edit && (
            <Button size="small" startIcon={<EditOutlinedIcon />} onClick={() => onEdit(post)} sx={{ textTransform: "none", fontWeight: 600 }}>
              Modifier
            </Button>
          )}
          {(post.allowedActions.deactivate || post.allowedActions.reactivate) && (
            <Button size="small" color={active ? "warning" : "primary"} onClick={() => setConfirmToggle(true)} sx={{ textTransform: "none", fontWeight: 600 }}>
              {active ? "Désactiver" : "Réactiver"}
            </Button>
          )}
        </Stack>
      </Stack>

      <Box sx={{ maxWidth: 760, display: "flex", flexDirection: "column", gap: 2 }}>
        <Box sx={{ bgcolor: "#fff", border: `1px solid ${planningV2Colors.cardBorder}`, borderRadius: planningV2Radii.card, p: 2, boxShadow: planningV2Shadows.card }}>
          <Typography sx={{ fontSize: 13.5, fontWeight: 600 }}>{summarizeRecurrence(post.recurrence)}</Typography>
          <Typography sx={{ fontSize: 12.5, color: planningV2Colors.textMuted, mt: 0.5 }}>
            Du {formatLongDate(post.startDate)}{post.endDate ? ` au ${formatLongDate(post.endDate)}` : " · sans date de fin"}
          </Typography>
          {post.releaseLeadDays !== undefined && (
            <Typography sx={{ fontSize: 12.5, color: planningV2Colors.textMuted, mt: 0.5 }}>
              Instrumentiste préaffectée libérée {post.releaseLeadDays === 0 ? "le jour même" : `${post.releaseLeadDays} jour${post.releaseLeadDays > 1 ? "s" : ""} avant`} si personne n'a réservé
            </Typography>
          )}
          <Stack direction="row" spacing={1} sx={{ mt: 1.5 }} flexWrap="wrap" useFlexGap>
            <Chip size="small" label={`${post.counters.available} disponible${post.counters.available > 1 ? "s" : ""}`} sx={{ bgcolor: planningV2Colors.infoBg, color: planningV2Colors.infoFg, fontWeight: 600 }} />
            <Chip size="small" label={`${post.counters.reserved} réservée${post.counters.reserved > 1 ? "s" : ""}`} sx={{ fontWeight: 600 }} />
            <Chip size="small" label={`${post.counters.withdrawn} retirée${post.counters.withdrawn > 1 ? "s" : ""}`} sx={{ fontWeight: 600 }} />
            {post.counters.nextAvailable && (
              <Typography sx={{ fontSize: 12.5, color: planningV2Colors.textSecondary, alignSelf: "center" }}>
                Prochaine date disponible : {formatLongDate(post.counters.nextAvailable)}
              </Typography>
            )}
          </Stack>
        </Box>

        <Box sx={{ bgcolor: "#fff", border: `1px solid ${planningV2Colors.cardBorder}`, borderRadius: planningV2Radii.card, boxShadow: planningV2Shadows.card, overflow: "hidden" }}>
          <Typography sx={{ px: 2, py: 1.5, fontSize: 12, fontWeight: 700, letterSpacing: "0.06em", textTransform: "uppercase", color: planningV2Colors.textSecondary, borderBottom: `1px solid ${planningV2Colors.divider}` }}>
            Dates jusqu'au {formatLongDate(post.horizonEnd)}
          </Typography>
          {occurrencesQuery.isLoading ? (
            <Box sx={{ display: "flex", justifyContent: "center", py: 4 }}><CircularProgress size={22} /></Box>
          ) : occurrencesQuery.isError ? (
            <Alert severity="error" sx={{ m: 2 }}>{extractErrorV2(occurrencesQuery.error)}</Alert>
          ) : (occurrencesQuery.data?.items ?? []).length === 0 ? (
            <Typography sx={{ fontSize: 12.5, color: planningV2Colors.textSecondary, textAlign: "center", py: 3 }}>Aucune date dans l'horizon.</Typography>
          ) : (
            (occurrencesQuery.data?.items ?? []).map((o, idx, all) => (
              <Stack
                key={o.id} direction="row" alignItems="center" spacing={1.5} data-testid={`free-post-occurrence-${o.occurrenceDate}`}
                sx={{ px: 2, py: 1.25, borderBottom: idx < all.length - 1 ? `1px solid ${planningV2Colors.divider}` : "none", opacity: o.status === "WITHDRAWN" ? 0.6 : 1 }}
              >
                <Typography sx={{ width: 210, flex: "none", fontSize: 13, fontWeight: 600, fontVariantNumeric: "tabular-nums", textDecoration: o.status === "WITHDRAWN" ? "line-through" : "none" }}>
                  {formatLongDateWithDay(o.occurrenceDate)}
                </Typography>
                <Typography sx={{ width: 90, flex: "none", fontSize: 12.5, color: planningV2Colors.textBody, fontVariantNumeric: "tabular-nums" }}>
                  {o.startTime}–{o.endTime}
                </Typography>
                <Box sx={{ flex: 1, minWidth: 0 }}>
                  <OccurrenceStatus occurrence={o} />
                  {o.preassignment && o.status === "AVAILABLE" && preassignmentText(o.preassignment) && (
                    <Typography sx={{ fontSize: 12, color: planningV2Colors.textSecondary }}>{preassignmentText(o.preassignment)}</Typography>
                  )}
                </Box>
                {o.allowedActions.releaseInstrumentist && (
                  <Button size="small" onClick={() => setReleasing(o)} sx={{ textTransform: "none", fontSize: 12 }}>
                    {o.preassignment?.status === "PENDING" ? "Retirer la proposition" : "Libérer l'instrumentiste"}
                  </Button>
                )}
                {o.allowedActions.reschedule && (
                  <Button size="small" onClick={() => setRescheduling(o)} sx={{ textTransform: "none", fontSize: 12 }}>Horaires</Button>
                )}
                {o.allowedActions.withdraw && (
                  <Button size="small" color="warning" onClick={() => setConfirmWithdraw(o)} sx={{ textTransform: "none", fontSize: 12 }}>Retirer</Button>
                )}
                {o.allowedActions.restore && (
                  <Button size="small" onClick={() => occurrenceMutation.mutate({ kind: "restore", slot: o })} disabled={occurrenceMutation.isPending} sx={{ textTransform: "none", fontSize: 12 }}>
                    Remettre à disposition
                  </Button>
                )}
              </Stack>
            ))
          )}
        </Box>
      </Box>

      <Dialog open={confirmToggle} onClose={() => setConfirmToggle(false)} maxWidth="xs" fullWidth>
        <DialogTitle sx={{ fontSize: 16, fontWeight: 700 }}>{active ? "Désactiver ce poste libre ?" : "Réactiver ce poste libre ?"}</DialogTitle>
        <DialogContent>
          <Typography sx={{ fontSize: 13.5 }}>
            {active
              ? `Ses dates non réservées (${post.counters.available}) sont retirées des salles disponibles. Les dates déjà réservées (${post.counters.reserved}) sont conservées : une réservation ne s'annule jamais par cette action.`
              : "Ses dates à venir sont de nouveau proposées dans les salles disponibles, sauf celles que vous aviez retirées une à une."}
          </Typography>
        </DialogContent>
        <DialogActions>
          <Button onClick={() => setConfirmToggle(false)} sx={{ textTransform: "none" }}>Annuler</Button>
          <Button variant="contained" disableElevation disabled={toggleMutation.isPending} onClick={() => toggleMutation.mutate()} sx={{ textTransform: "none" }}>
            {active ? "Désactiver" : "Réactiver"}
          </Button>
        </DialogActions>
      </Dialog>

      <Dialog open={!!confirmWithdraw} onClose={() => setConfirmWithdraw(null)} maxWidth="xs" fullWidth>
        <DialogTitle sx={{ fontSize: 16, fontWeight: 700 }}>Retirer cette date ?</DialogTitle>
        <DialogContent>
          <Typography sx={{ fontSize: 13.5 }}>
            {confirmWithdraw && `Le ${formatLongDateWithDay(confirmWithdraw.occurrenceDate)} ne sera plus proposé dans les salles disponibles. Vous pourrez le remettre à disposition tant que la date n'est pas passée.`}
          </Typography>
        </DialogContent>
        <DialogActions>
          <Button onClick={() => setConfirmWithdraw(null)} sx={{ textTransform: "none" }}>Annuler</Button>
          <Button variant="contained" color="warning" disableElevation disabled={occurrenceMutation.isPending}
            onClick={() => confirmWithdraw && occurrenceMutation.mutate({ kind: "withdraw", slot: confirmWithdraw })} sx={{ textTransform: "none" }}>
            Retirer la date
          </Button>
        </DialogActions>
      </Dialog>

      <PreassignmentOfferDialog
        post={post} open={offering} onClose={() => setOffering(false)}
        onOffered={(res) => {
          if (res.offered.length > 0) toast.success(`${res.offered.length} date(s) proposée(s). L'instrumentiste est prévenue.`);
          refresh();
        }}
      />

      <Dialog open={!!releasing} onClose={() => setReleasing(null)} maxWidth="xs" fullWidth>
        <DialogTitle sx={{ fontSize: 16, fontWeight: 700 }}>{releasing?.preassignment?.status === "PENDING" ? "Retirer la proposition ?" : "Libérer l'instrumentiste ?"}</DialogTitle>
        <DialogContent>
          <Typography sx={{ fontSize: 13.5 }}>
            {releasing?.preassignment && `${releasing.preassignment.instrumentist.name} est prévenue pour le ${formatLongDateWithDay(releasing.occurrenceDate)}. La date reste proposée aux chirurgiens.`}
          </Typography>
        </DialogContent>
        <DialogActions>
          <Button onClick={() => setReleasing(null)} sx={{ textTransform: "none" }}>Annuler</Button>
          <Button variant="contained" color="warning" disableElevation disabled={releaseMutation.isPending}
            onClick={() => {
              if (!releasing?.preassignment || releasingNow.current) return;
              releasingNow.current = true;
              releaseMutation.mutate(releasing.preassignment.id);
            }} sx={{ textTransform: "none" }}>
            Confirmer
          </Button>
        </DialogActions>
      </Dialog>

      <RescheduleDialog
        occurrence={rescheduling}
        submitting={occurrenceMutation.isPending}
        onClose={() => setRescheduling(null)}
        onSubmit={(startTime, endTime) => rescheduling && occurrenceMutation.mutate({ kind: "reschedule", slot: rescheduling, startTime, endTime })}
      />
    </>
  );
}

/** The last preassignment of a date, as the manager reads it; nothing once it has simply ended. */
export function preassignmentText(p: PreassignmentV2): string | null {
  if (p.status === "PENDING") return `${p.instrumentist.name} · réponse attendue avant le ${formatDeadline(p.respondBy)}`;
  if (p.status === "ACCEPTED") return `${p.instrumentist.name} · préaffectation acceptée, libération le ${formatLongDate(p.releaseOn)} sans réservation`;
  return p.status === "REFUSED" ? `${p.instrumentist.name} a refusé cette date` : null;
}

export function OccurrenceStatus({ occurrence: o }: { occurrence: FreePostOccurrenceV2 }) {
  if (o.status === "CLAIMED") {
    return (
      <Typography sx={{ fontSize: 12.5, fontWeight: 700, color: planningV2Colors.ok }} noWrap>
        Réservée{o.reservedBy ? ` · ${o.reservedBy.name}` : ""}
      </Typography>
    );
  }
  if (o.status === "WITHDRAWN" && o.occupiedBy) {
    const m = o.occupiedBy.mission;
    return <Typography sx={{ fontSize: 12.5, color: planningV2Colors.textSecondary }}>{m ? `Non proposée · mission conservée${m.surgeon ? ` de ${m.surgeon}` : ""}` : "Non proposée · salle déjà libérée par une absence"}</Typography>;
  }
  if (o.status === "WITHDRAWN") {
    return <Typography sx={{ fontSize: 12.5, color: planningV2Colors.textSecondary }} noWrap>{o.withdrawnReason ? WITHDRAWN_LABELS[o.withdrawnReason] ?? "Retirée" : "Retirée"}</Typography>;
  }
  return <Typography sx={{ fontSize: 12.5, fontWeight: 600, color: planningV2Colors.infoFg }}>Disponible</Typography>;
}

function RescheduleDialog({ occurrence, submitting, onClose, onSubmit }: {
  occurrence: FreePostOccurrenceV2 | null; submitting: boolean; onClose: () => void; onSubmit: (start: string, end: string) => void;
}) {
  const [start, setStart] = React.useState("");
  const [end, setEnd] = React.useState("");
  React.useEffect(() => {
    if (occurrence) { setStart(occurrence.startTime ?? ""); setEnd(occurrence.endTime ?? ""); }
  }, [occurrence]);
  return (
    <Dialog open={!!occurrence} onClose={onClose} maxWidth="xs" fullWidth>
      <DialogTitle sx={{ fontSize: 16, fontWeight: 700 }}>
        Horaires du {occurrence ? formatLongDateWithDay(occurrence.occurrenceDate) : ""}
      </DialogTitle>
      <DialogContent>
        <Stack direction="row" spacing={2} sx={{ pt: 1 }}>
          <TextField size="small" type="time" label="Début" value={start} onChange={(e) => setStart(e.target.value)} slotProps={{ inputLabel: { shrink: true } }} />
          <TextField size="small" type="time" label="Fin" value={end} onChange={(e) => setEnd(e.target.value)} slotProps={{ inputLabel: { shrink: true } }} />
        </Stack>
        <Typography sx={{ fontSize: 12, color: planningV2Colors.textSecondary, mt: 1.25 }}>
          Ne concerne que cette date : les autres dates gardent les horaires du poste.
        </Typography>
      </DialogContent>
      <DialogActions>
        <Button onClick={onClose} sx={{ textTransform: "none" }}>Annuler</Button>
        <Button variant="contained" disableElevation disabled={submitting || !start || !end} onClick={() => onSubmit(start, end)} sx={{ textTransform: "none" }}>
          Enregistrer
        </Button>
      </DialogActions>
    </Dialog>
  );
}

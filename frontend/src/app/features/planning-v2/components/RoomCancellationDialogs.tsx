import * as React from "react";
import { useMutation, useQuery, useQueryClient } from "@tanstack/react-query";
import {
  Alert, Box, Button, Chip, CircularProgress, Dialog, DialogActions, DialogContent, DialogTitle, FormControlLabel,
  Radio, RadioGroup, Stack, TextField, Typography,
} from "@mui/material";

import {
  acceptRoomCancellation, cancelRoomReservation, getRoomCancellationRequests, refuseRoomCancellation,
} from "../api/planningV2.api";
import type { ReleasedRoomSlotV2, RoomCancellationRequestItemV2 } from "../api/planningV2.types";
import { useToast } from "../../../ui/toast/useToast";
import { invalidateOperationalPlanning } from "../../missions/dispatch/missionDispatch.api";
import { planningV2Colors } from "../theme/tokens";

export const ROOM_CANCELLATION_REQUESTS_KEY = ["planning-v2", "room-cancellation-requests"] as const;

type ApiError = { code?: string; message?: string };
function apiErrorOf(err: unknown): ApiError {
  return (err as { response?: { data?: { error?: ApiError } } })?.response?.data?.error ?? {};
}

function dateLabel(ymd: string): string {
  return new Date(`${ymd.slice(0, 10)}T00:00:00`).toLocaleDateString("fr-BE", { weekday: "long", day: "numeric", month: "long" });
}

function useRefreshRooms() {
  const qc = useQueryClient();
  return React.useCallback(() => {
    void qc.invalidateQueries({ queryKey: ["planning-v2", "available-rooms"] });
    void qc.invalidateQueries({ queryKey: ROOM_CANCELLATION_REQUESTS_KEY });
    void qc.invalidateQueries({ queryKey: ["planning-v2", "free-posts"] });
    void invalidateOperationalPlanning(qc);
  }, [qc]);
}

/** D-194 (D-2) — the room's fate, chosen by the manager: offered again, or withdrawn. */
function RoomFateChoice({ value, onChange }: { value: "reopen" | "withdraw" | ""; onChange: (v: "reopen" | "withdraw") => void }) {
  return (
    <RadioGroup value={value} onChange={(e) => onChange(e.target.value as "reopen" | "withdraw")} sx={{ mt: 1 }}>
      <FormControlLabel value="reopen" control={<Radio size="small" />} label="Remettre la salle à disposition des chirurgiens" />
      <FormControlLabel value="withdraw" control={<Radio size="small" />} label="Retirer cette date (la salle n'est plus proposée)" />
    </RadioGroup>
  );
}

/**
 * D-194 (D-2) — « Annuler la réservation » (manager) : motif obligatoire, sort de la salle au choix.
 * La mission est annulée par le serveur (workflow existant) ; une demande en attente est acceptée avec.
 */
export function CancelReservationDialog({ slot, onClose }: { slot: ReleasedRoomSlotV2 | null; onClose: () => void }) {
  const toast = useToast();
  const refresh = useRefreshRooms();
  const [reason, setReason] = React.useState("");
  const [fate, setFate] = React.useState<"reopen" | "withdraw" | "">("");
  React.useEffect(() => { setReason(slot?.cancellationRequest?.status === "PENDING" ? slot.cancellationRequest.reason : ""); setFate(""); }, [slot]);

  const mutation = useMutation({
    mutationFn: () => cancelRoomReservation(slot!.id, reason.trim(), fate === "reopen"),
    onSuccess: () => {
      toast.success(fate === "reopen" ? "Réservation annulée — la salle est de nouveau disponible." : "Réservation annulée — la date est retirée.");
      onClose();
    },
    onError: (err) => toast.error(apiErrorOf(err).message ?? "Impossible d'annuler cette réservation."),
    onSettled: refresh,
  });

  const instrumentist = slot?.takeoverMission?.instrumentist?.name;
  return (
    <Dialog open={slot !== null} onClose={() => !mutation.isPending && onClose()} maxWidth="xs" fullWidth>
      <DialogTitle>Annuler la réservation ?</DialogTitle>
      <DialogContent>
        {slot && (
          <Stack spacing={0.5} sx={{ mb: 1.5 }}>
            <Typography fontWeight={700} sx={{ wordBreak: "break-word" }}>{slot.freePost?.title ?? "Poste libre"}</Typography>
            <Typography sx={{ fontSize: 14 }}>{slot.site?.name ?? "—"} · {dateLabel(slot.occurrenceDate)} · {slot.startTime}–{slot.endTime}</Typography>
            <Typography sx={{ fontSize: 14 }}>Réservée par {slot.claimedBy?.name ?? "—"}</Typography>
          </Stack>
        )}
        <Typography sx={{ fontSize: 14 }}>
          La mission instrumentiste sera annulée{instrumentist ? ` et ${instrumentist} en sera informé(e)` : ""}.
        </Typography>
        <TextField label="Motif" required multiline minRows={2} fullWidth value={reason} onChange={(e) => setReason(e.target.value)}
          inputProps={{ maxLength: 1000 }} sx={{ mt: 2 }} />
        <RoomFateChoice value={fate} onChange={setFate} />
      </DialogContent>
      <DialogActions>
        <Button onClick={onClose} disabled={mutation.isPending}>Fermer</Button>
        <Button variant="contained" color="error" disabled={mutation.isPending || reason.trim() === "" || fate === ""} onClick={() => mutation.mutate()}>
          Annuler la réservation
        </Button>
      </DialogActions>
    </Dialog>
  );
}

/**
 * D-194 (D-2) — demandes d'annulation en attente : rien ne change pour le chirurgien ni pour
 * l'instrumentiste tant qu'un manager n'a pas accepté. Accepter : la mission est annulée et le
 * manager choisit le sort de la salle ; refuser : la réservation reste.
 */
export function RoomCancellationRequestsPanel() {
  const toast = useToast();
  const refresh = useRefreshRooms();
  const query = useQuery({ queryKey: [...ROOM_CANCELLATION_REQUESTS_KEY, "PENDING"], queryFn: () => getRoomCancellationRequests("PENDING") });
  const [target, setTarget] = React.useState<{ request: RoomCancellationRequestItemV2; decision: "accept" | "refuse" } | null>(null);
  const [comment, setComment] = React.useState("");
  const [fate, setFate] = React.useState<"reopen" | "withdraw" | "">("");
  React.useEffect(() => { setComment(""); setFate(""); }, [target]);

  const mutation = useMutation({
    mutationFn: () => target!.decision === "accept"
      ? acceptRoomCancellation(target!.request.id, fate === "reopen", comment.trim())
      : refuseRoomCancellation(target!.request.id, comment.trim()),
    onSuccess: () => {
      toast.success(target!.decision === "accept" ? "Demande acceptée — la réservation est annulée." : "Demande refusée — la réservation est maintenue.");
      setTarget(null);
    },
    onError: (err) => {
      toast.error(apiErrorOf(err).message ?? "Impossible d'enregistrer la décision.");
      setTarget(null);
    },
    onSettled: refresh,
  });

  const items = query.data?.items ?? [];
  if (query.isLoading) {
    return <Box sx={{ py: 1 }}><CircularProgress size={18} /></Box>;
  }
  if (query.isError) {
    return <Alert severity="error" sx={{ mb: 2 }}>Impossible de charger les demandes d'annulation.</Alert>;
  }
  if (items.length === 0) {
    return null;
  }

  return (
    <Box sx={{ mb: 2.5, border: `1px solid ${planningV2Colors.cardBorder}`, borderRadius: 2, p: 1.5 }} data-testid="room-cancellation-requests">
      <Stack direction="row" spacing={1} alignItems="center" sx={{ mb: 1 }}>
        <Typography sx={{ fontWeight: 700, fontSize: 14.5 }}>Demandes d'annulation en attente</Typography>
        <Chip size="small" color="warning" label={items.length} />
      </Stack>
      <Stack spacing={1}>
        {items.map((r) => (
          <Stack key={r.id} direction={{ xs: "column", sm: "row" }} spacing={1} alignItems={{ sm: "center" }} justifyContent="space-between"
            data-testid={`room-cancellation-request-${r.id}`} sx={{ borderTop: "1px solid #EEF1F4", pt: 1 }}>
            <Box sx={{ minWidth: 0 }}>
              <Typography sx={{ fontSize: 14, fontWeight: 600, wordBreak: "break-word" }}>
                {r.requestedBy.name} — {r.room.freePost?.title ?? "Poste libre"}
              </Typography>
              <Typography sx={{ fontSize: 13, color: "text.secondary" }}>
                {r.room.site?.name ?? "—"} · {dateLabel(r.room.occurrenceDate)} · {r.room.startTime}–{r.room.endTime}
                {r.mission?.instrumentist ? ` · ${r.mission.instrumentist.name}` : " · sans instrumentiste"}
              </Typography>
              <Typography sx={{ fontSize: 13, mt: 0.25, wordBreak: "break-word" }}>Motif : {r.reason}</Typography>
            </Box>
            {r.allowedActions.decide && (
              <Stack direction="row" spacing={1} sx={{ flexShrink: 0 }}>
                <Button size="small" variant="outlined" onClick={() => setTarget({ request: r, decision: "refuse" })}>Refuser</Button>
                <Button size="small" variant="contained" color="error" onClick={() => setTarget({ request: r, decision: "accept" })}>Accepter</Button>
              </Stack>
            )}
          </Stack>
        ))}
      </Stack>

      <Dialog open={target !== null} onClose={() => !mutation.isPending && setTarget(null)} maxWidth="xs" fullWidth>
        <DialogTitle>{target?.decision === "accept" ? "Accepter l'annulation ?" : "Refuser l'annulation ?"}</DialogTitle>
        <DialogContent>
          {target && (
            <Typography sx={{ fontSize: 14, mb: 1 }}>
              {target.request.requestedBy.name} · {target.request.room.site?.name ?? "—"} · {dateLabel(target.request.room.occurrenceDate)}
            </Typography>
          )}
          {target?.decision === "accept" ? (
            <>
              <Typography sx={{ fontSize: 14 }}>
                La mission sera annulée{target.request.mission?.instrumentist ? ` et ${target.request.mission.instrumentist.name} en sera informé(e)` : ""}.
              </Typography>
              <RoomFateChoice value={fate} onChange={setFate} />
            </>
          ) : (
            <Typography sx={{ fontSize: 14 }}>La réservation reste ferme ; le chirurgien sera informé de votre refus.</Typography>
          )}
          <TextField label="Commentaire (facultatif, visible du chirurgien)" multiline minRows={2} fullWidth value={comment}
            onChange={(e) => setComment(e.target.value)} inputProps={{ maxLength: 1000 }} sx={{ mt: 2 }} />
        </DialogContent>
        <DialogActions>
          <Button onClick={() => setTarget(null)} disabled={mutation.isPending}>Fermer</Button>
          <Button variant="contained" color={target?.decision === "accept" ? "error" : "primary"}
            disabled={mutation.isPending || (target?.decision === "accept" && fate === "")} onClick={() => mutation.mutate()}>
            {target?.decision === "accept" ? "Accepter et annuler" : "Refuser la demande"}
          </Button>
        </DialogActions>
      </Dialog>
    </Box>
  );
}

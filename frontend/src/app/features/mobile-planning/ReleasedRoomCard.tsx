import * as React from "react";
import { useMutation, useQueryClient } from "@tanstack/react-query";
import {
  Alert,
  Box,
  Button,
  Dialog,
  DialogActions,
  DialogContent,
  DialogTitle,
  Stack,
  TextField,
  Typography,
} from "@mui/material";
import MeetingRoomOutlinedIcon from "@mui/icons-material/MeetingRoomOutlined";
import CheckCircleOutlineIcon from "@mui/icons-material/CheckCircleOutline";

import { releaseReleasedRoom, requestRoomCancellation, takeOverReleasedRoom } from "../planning-v2/api/planningV2.api";
import type { ReleasedRoomSlotV2 } from "../planning-v2/api/planningV2.types";
import { DateTile } from "../../ui/mobile/DateTile";
import { StatusPill } from "../../ui/mobile/StatusPill";
import { useToast } from "../../ui/toast/useToast";
import { AVAILABLE_ROOM_PERIOD_LABELS, parseYmdToLocalDate } from "./planningPrimitives";
import { invalidateOperationalPlanning } from "../missions/dispatch/missionDispatch.api";

const BLUE_700 = "#1B5FD0";
const SHADOW_XS = "0 1px 2px rgba(22,32,43,.05)";

type ApiError = { code?: string; message?: string; takenBy?: { id: number; name: string } | null };

function apiErrorOf(err: unknown): ApiError {
  const data = (err as { response?: { data?: { error?: ApiError } } })?.response?.data;
  return data?.error ?? {};
}

/**
 * Recette D-194 (O-3) — une réservation ferme (D-2), une reprise ou une demande ne part jamais en
 * différé. Ces actions utilisent `networkMode: "always"` : hors ligne, la requête échoue tout de
 * suite et le chirurgien est prévenu, au lieu de rester en attente sans message, dialogue bloqué,
 * puis de partir seule au retour du réseau, peut-être longtemps après la confirmation.
 */
function connectionErrorMessage(err: unknown, what: string): string | null {
  if ((err as { response?: unknown })?.response) return null;
  if (typeof navigator !== "undefined" && navigator.onLine === false) {
    return `Vous êtes hors ligne : ${what} n'a pas été envoyée. Réessayez une fois la connexion rétablie.`;
  }
  if ((err as { code?: string })?.code === "ERR_NETWORK") {
    return `La connexion a été interrompue : ${what} n'a peut-être pas abouti. Vérifiez l'état de la salle avant de réessayer.`;
  }
  return null;
}

/** « du Dr X » plutôt que « de Dr X » — le nom arrive déjà préfixé « Dr » du serveur. */
function absenceOf(name: string | null | undefined): string {
  if (!name) return "d'un confrère";
  return name.startsWith("Dr ") ? `du ${name}` : `de ${name}`;
}

function formatLongDate(ymd: string): string {
  const label = parseYmdToLocalDate(ymd.slice(0, 10)).toLocaleDateString("fr-BE", { weekday: "long", day: "numeric", month: "long" });
  return label.charAt(0).toUpperCase() + label.slice(1);
}

/** D-194 (D-2) — texte imposé, affiché avant toute réservation d'une date de poste libre. */
export const FIRM_RESERVATION_WARNING =
  "La réservation de cette salle constitue un engagement ferme. Toute annulation ultérieure devra être soumise à l'approbation d'un manager.";

function timeLabelOf(slot: ReleasedRoomSlotV2): string {
  return slot.startTime && slot.endTime ? `${slot.startTime}–${slot.endTime}` : (AVAILABLE_ROOM_PERIOD_LABELS[slot.period] ?? slot.period);
}

/**
 * D-124 — « Reprendre une salle libérée », côté chirurgien. Le composant n'infère RIEN : les
 * CTA n'apparaissent que si `slot.allowedActions` (calculé par le backend : Voter + état) les
 * autorise, l'état affiché (« Salle reprise », Mission « À pourvoir » / instrumentiste) vient
 * tel quel du serveur, et chaque action est UN seul appel métier — la réservation de la salle
 * et la création de la Mission sont atomiques côté serveur. Après toute réponse (succès ou
 * 409), l'état serveur est rechargé : jamais un masquage local qui pourrait mentir.
 */
export function ReleasedRoomCard({ slot }: { slot: ReleasedRoomSlotV2 }) {
  const queryClient = useQueryClient();
  const toast = useToast();
  const [confirm, setConfirm] = React.useState<"takeOver" | "release" | "cancellation" | null>(null);
  const [reason, setReason] = React.useState("");
  const isFreePost = slot.source === "FREE_POST";

  const refreshServerState = React.useCallback(() => {
    void invalidateOperationalPlanning(queryClient);
  }, [queryClient]);

  const takeOver = useMutation({
    mutationFn: () => takeOverReleasedRoom(slot.id, isFreePost ? { firmCommitmentAcknowledged: true } : undefined),
    networkMode: "always",
    onSuccess: () => {
      toast.success(isFreePost ? "Salle réservée — la mission instrumentiste est créée." : "Salle reprise — la mission instrumentiste est créée.");
    },
    onError: (err) => {
      const offline = connectionErrorMessage(err, isFreePost ? "la réservation" : "la reprise");
      const e = apiErrorOf(err);
      if (offline) {
        toast.error(offline);
      } else if (e.code === "ROOM_SLOT_ALREADY_TAKEN") {
        toast.warning(e.message ?? (isFreePost ? "Cette salle vient d'être réservée par un confrère." : "Cette salle vient d'être reprise par un confrère."));
      } else {
        toast.error(e.message ?? "Impossible de reprendre cette salle.");
      }
    },
    onSettled: () => {
      setConfirm(null);
      refreshServerState();
    },
  });

  const release = useMutation({
    mutationFn: () => releaseReleasedRoom(slot.id),
    networkMode: "always",
    onSuccess: () => {
      toast.success("Salle libérée — elle est de nouveau disponible pour vos confrères.");
    },
    onError: (err) => {
      toast.error(connectionErrorMessage(err, "la libération") ?? apiErrorOf(err).message ?? "Impossible de libérer cette salle.");
    },
    onSettled: () => {
      setConfirm(null);
      refreshServerState();
    },
  });

  // D-194 (D-2) — the surgeon only ASKS; a manager decides. Nothing changes until then.
  const cancellation = useMutation({
    mutationFn: () => requestRoomCancellation(slot.id, reason.trim()),
    networkMode: "always",
    onSuccess: () => {
      toast.success("Demande d'annulation envoyée — un manager va la traiter. Votre réservation reste ferme d'ici là.");
      setReason("");
    },
    onError: (err) => {
      toast.error(connectionErrorMessage(err, "la demande d'annulation") ?? apiErrorOf(err).message ?? "Impossible d'envoyer la demande d'annulation.");
    },
    onSettled: () => {
      setConfirm(null);
      refreshServerState();
    },
  });

  const start = parseYmdToLocalDate(slot.occurrenceDate.slice(0, 10));
  const isClaimed = slot.status === "CLAIMED";
  const mission = slot.takeoverMission;
  const busy = takeOver.isPending || release.isPending || cancellation.isPending;
  const pendingRequest = slot.cancellationRequest?.status === "PENDING" ? slot.cancellationRequest : null;
  const refusedRequest = slot.cancellationRequest?.status === "REFUSED" ? slot.cancellationRequest : null;

  return (
    <Box
      data-testid={`available-room-row-${slot.id}`}
      sx={{
        background: "#fff", border: "1px solid #E7EBEF", borderRadius: "16px", padding: "14px 16px",
        boxShadow: SHADOW_XS, display: "flex", flexDirection: "column", gap: "12px",
      }}
    >
      <Box sx={{ display: "flex", alignItems: "center", gap: "14px" }}>
        <DateTile
          day={String(start.getDate()).padStart(2, "0")}
          month={start.toLocaleDateString("fr-BE", { month: "short" }).replace(".", "").toUpperCase()}
          variant="aVenir"
          preset="list"
        />
        <MeetingRoomOutlinedIcon sx={{ color: BLUE_700, fontSize: 20 }} />
        <Box sx={{ flex: 1, minWidth: 0 }}>
          <Typography sx={{ fontSize: 15, fontWeight: 700 }} noWrap>
            {slot.site?.name ?? "—"} — {timeLabelOf(slot)}
          </Typography>
          <Typography sx={{ mt: "3px", fontSize: 13, color: "text.secondary" }} noWrap title={isFreePost ? slot.freePost?.title : undefined}>
            {isFreePost ? `Poste libre — ${slot.freePost?.title ?? "—"}` : `${slot.surgeon?.name ?? "—"} absent`}
            {isClaimed && !slot.claimedByMe && slot.claimedBy ? ` → ${isFreePost ? "Réservée" : "Salle reprise"} par ${slot.claimedBy.name}` : ""}
          </Typography>
        </Box>
        {isClaimed
          ? <StatusPill variant="confirmee" label={isFreePost ? "Réservée" : "Salle reprise"} />
          : <StatusPill variant="aVenir" label="Disponible" />}
      </Box>

      {isClaimed && slot.claimedByMe && (
        <Stack spacing={0.75} data-testid={`released-room-mine-${slot.id}`}>
          <Stack direction="row" spacing={0.75} alignItems="center">
            <CheckCircleOutlineIcon sx={{ fontSize: 18, color: "#2C7D5F" }} />
            <Typography sx={{ fontSize: 13.5, fontWeight: 600 }}>{isFreePost ? "Vous avez réservé cette salle" : "Vous avez repris cette salle"}</Typography>
          </Stack>
          {pendingRequest && (
            <Stack direction="row" spacing={1} alignItems="center" data-testid={`released-room-cancellation-pending-${slot.id}`}>
              <StatusPill variant="enAttente" label="Annulation demandée" />
              <Typography sx={{ fontSize: 13, color: "text.secondary" }}>
                En attente de la décision d'un manager. Votre réservation reste ferme d'ici là.
              </Typography>
            </Stack>
          )}
          {refusedRequest && (
            <Typography sx={{ fontSize: 13, color: "text.secondary" }} data-testid={`released-room-cancellation-refused-${slot.id}`}>
              Votre demande d'annulation a été refusée{refusedRequest.decisionComment ? ` : ${refusedRequest.decisionComment}` : ""}.
            </Typography>
          )}
          {mission && (
            <Stack direction="row" spacing={1} alignItems="center">
              <Typography sx={{ fontSize: 13, color: "text.secondary" }}>Mission instrumentiste :</Typography>
              {mission.instrumentist
                ? <StatusPill variant="confirmee" label={mission.instrumentist.name} />
                : mission.status === "OPEN"
                  ? <StatusPill variant="enAttente" label="À pourvoir" />
                  : <StatusPill variant="refusee" label="Annulée" />}
            </Stack>
          )}
        </Stack>
      )}

      {(slot.allowedActions.takeOver || slot.allowedActions.release || slot.allowedActions.requestCancellation) && (
        <Stack direction="row" justifyContent="flex-end" spacing={1}>
          {slot.allowedActions.requestCancellation && (
            <Button size="small" variant="outlined" color="inherit" disabled={busy} onClick={() => setConfirm("cancellation")}>
              Demander l'annulation
            </Button>
          )}
          {slot.allowedActions.release && (
            <Button size="small" variant="outlined" color="inherit" disabled={busy} onClick={() => setConfirm("release")}>
              Libérer la salle
            </Button>
          )}
          {slot.allowedActions.takeOver && (
            <Button size="small" variant="contained" disabled={busy} onClick={() => setConfirm("takeOver")}>
              {isFreePost ? "Réserver cette salle" : "Reprendre cette salle"}
            </Button>
          )}
        </Stack>
      )}

      <Dialog open={confirm === "takeOver" && isFreePost} onClose={() => !busy && setConfirm(null)} maxWidth="xs" fullWidth>
        <DialogTitle>Réserver cette salle ?</DialogTitle>
        <DialogContent>
          <Stack spacing={0.5} sx={{ mb: 2 }}>
            <Typography fontWeight={700} sx={{ wordBreak: "break-word" }}>{slot.freePost?.title ?? "Poste libre"}</Typography>
            <Typography>{slot.site?.name ?? "—"}</Typography>
            <Typography>{formatLongDate(slot.occurrenceDate)}</Typography>
            <Typography>{timeLabelOf(slot)}</Typography>
          </Stack>
          <Typography sx={{ fontSize: 14 }}>
            En confirmant, cette salle vous sera réservée et une mission instrumentiste sera créée et proposée aux
            instrumentistes éligibles du site.
          </Typography>
          <Alert severity="warning" sx={{ mt: 2 }} data-testid="firm-reservation-warning">{FIRM_RESERVATION_WARNING}</Alert>
        </DialogContent>
        <DialogActions>
          <Button onClick={() => setConfirm(null)} disabled={busy}>Annuler</Button>
          <Button variant="contained" onClick={() => takeOver.mutate()} disabled={busy}>Confirmer la réservation</Button>
        </DialogActions>
      </Dialog>

      <Dialog open={confirm === "cancellation"} onClose={() => !busy && setConfirm(null)} maxWidth="xs" fullWidth>
        <DialogTitle>Demander l'annulation ?</DialogTitle>
        <DialogContent>
          <Typography sx={{ fontSize: 14 }}>
            {slot.site?.name ?? "—"} · {formatLongDate(slot.occurrenceDate)} · {timeLabelOf(slot)}
          </Typography>
          <Typography sx={{ fontSize: 14, mt: 1.5 }}>
            Votre réservation est un engagement ferme : un manager décidera de l'annuler ou non. D'ici là, la salle
            reste réservée et la mission instrumentiste reste active.
          </Typography>
          <TextField
            label="Motif"
            required
            multiline
            minRows={3}
            fullWidth
            value={reason}
            onChange={(e) => setReason(e.target.value)}
            inputProps={{ maxLength: 1000 }}
            sx={{ mt: 2 }}
          />
        </DialogContent>
        <DialogActions>
          <Button onClick={() => setConfirm(null)} disabled={busy}>Fermer</Button>
          <Button variant="contained" onClick={() => cancellation.mutate()} disabled={busy || reason.trim() === ""}>Envoyer la demande</Button>
        </DialogActions>
      </Dialog>

      <Dialog open={confirm === "takeOver" && !isFreePost} onClose={() => !busy && setConfirm(null)} maxWidth="xs" fullWidth>
        <DialogTitle>Reprendre cette salle ?</DialogTitle>
        <DialogContent>
          <Stack spacing={0.5} sx={{ mb: 2 }}>
            <Typography fontWeight={700}>{slot.site?.name ?? "—"}</Typography>
            <Typography>{formatLongDate(slot.occurrenceDate)}</Typography>
            <Typography>{timeLabelOf(slot)}</Typography>
            <Typography sx={{ color: "text.secondary", fontSize: 14 }}>
              Salle libérée suite à l'absence {absenceOf(slot.surgeon?.name)}
            </Typography>
          </Stack>
          <Typography sx={{ fontSize: 14 }}>
            En confirmant, cette salle vous sera réservée et une mission instrumentiste sera créée.
          </Typography>
          {/* D-177 — ordre de diffusion décidé par le backend à la reprise (priorité 48 h ou pool). */}
          <Typography sx={{ fontSize: 14, mt: 1 }}>
            Elle est d'abord proposée pendant 48 h à l'instrumentiste habituel(le) de ce créneau, s'il est disponible ;
            sinon, ou si elle n'est pas acceptée dans ce délai, aux instrumentistes éligibles du site.
          </Typography>
        </DialogContent>
        <DialogActions>
          <Button onClick={() => setConfirm(null)} disabled={busy}>Annuler</Button>
          <Button variant="contained" onClick={() => takeOver.mutate()} disabled={busy}>Reprendre la salle</Button>
        </DialogActions>
      </Dialog>

      <Dialog open={confirm === "release"} onClose={() => !busy && setConfirm(null)} maxWidth="xs" fullWidth>
        <DialogTitle>Libérer la salle ?</DialogTitle>
        <DialogContent>
          <Typography sx={{ fontSize: 14 }}>
            {slot.site?.name ?? "—"} · {formatLongDate(slot.occurrenceDate)} · {timeLabelOf(slot)}
          </Typography>
          <Typography sx={{ fontSize: 14, mt: 1.5 }}>
            La mission instrumentiste associée sera annulée
            {mission?.instrumentist ? ` et ${mission.instrumentist.name} en sera informée` : ""}. La salle redeviendra
            disponible pour vos confrères.
          </Typography>
        </DialogContent>
        <DialogActions>
          <Button onClick={() => setConfirm(null)} disabled={busy}>Annuler</Button>
          <Button variant="contained" color="error" onClick={() => release.mutate()} disabled={busy}>Libérer la salle</Button>
        </DialogActions>
      </Dialog>
    </Box>
  );
}

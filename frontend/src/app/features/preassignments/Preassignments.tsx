import * as React from "react";
import { Alert, Box, Button, Checkbox, Dialog, DialogActions, DialogContent, DialogTitle, FormControlLabel, Stack, Typography } from "@mui/material";
import ScheduleOutlinedIcon from "@mui/icons-material/ScheduleOutlined";
import { useMutation, useQuery, useQueryClient } from "@tanstack/react-query";

import { useToast } from "../../ui/toast/useToast";
import { formatDeadline } from "../room-takeover/roomTakeoverFormat";
import { formatLongDateWithDay } from "../planning-v2/api/planningV2.types";
import { extractErrorV2 } from "../planning-v2/api/planningV2.api";
import { requestMissionSync } from "../missions/sync/missionSyncBus";
import {
  answerPreassignments, fetchMyPreassignments, MY_PREASSIGNMENTS_KEY, withdrawPreassignment,
  type MyPreassignment, type PreassignmentAnswer,
} from "./preassignments.api";

const CARD = { background: "#fff", border: "1px solid #E7EBEF", borderRadius: "18px", p: 2, boxShadow: "0 1px 2px rgba(22,32,43,.05)" };
const GREEN = "#2C7D5F";
const GRAY = "#566270";

export function useMyPreassignments(enabled = true) {
  return useQuery({ queryKey: MY_PREASSIGNMENTS_KEY, queryFn: fetchMyPreassignments, enabled });
}

function useRefresh() {
  const qc = useQueryClient();
  // The promise ends once the list is up to date: the buttons stay disabled until then.
  return () => {
    qc.invalidateQueries({ queryKey: ["missions"] });
    qc.invalidateQueries({ queryKey: ["mission"] });
    qc.invalidateQueries({ queryKey: ["notifications"] });
    requestMissionSync();
    return qc.invalidateQueries({ queryKey: MY_PREASSIGNMENTS_KEY });
  };
}

/** Proposals waiting for an answer, one card per proposal. Nothing when there is none. */
export function PreassignmentOffers({ items }: { items: MyPreassignment[] }) {
  const offers = new Map<string, MyPreassignment[]>();
  for (const item of items) {
    if (item.allowedActions.answer) offers.set(item.offerRef, [...(offers.get(item.offerRef) ?? []), item]);
  }
  const [result, setResult] = React.useState<{ answer: PreassignmentAnswer; dates: Record<number, string> } | null>(null);
  if (offers.size === 0 && !result) return null;
  return (
    <Stack spacing={1.5} data-testid="preassignment-offers">
      {result && (
        <Alert severity="warning" onClose={() => setResult(null)}>
          {result.answer.rejected.map((r) => (
            <div key={r.id}>{result.dates[r.id] ? `${formatLongDateWithDay(result.dates[r.id])} : ` : ""}{r.message}</div>
          ))}
        </Alert>
      )}
      {[...offers.entries()].map(([ref, dates]) => (
        <OfferCard key={ref} dates={dates} onRejected={(answer) => setResult({ answer, dates: Object.fromEntries(dates.map((d) => [d.id, d.date])) })} />
      ))}
    </Stack>
  );
}

function OfferCard({ dates, onRejected }: { dates: MyPreassignment[]; onRejected: (answer: PreassignmentAnswer) => void }) {
  const toast = useToast();
  const refresh = useRefresh();
  const first = dates[0];
  const [unchecked, setUnchecked] = React.useState<Set<number>>(new Set());
  const selected = dates.filter((d) => !unchecked.has(d.id)).map((d) => d.id);
  const sending = React.useRef(false);
  const mutation = useMutation({
    mutationFn: ({ accept }: { accept: boolean }) => answerPreassignments(selected, accept),
    onSuccess: (answer, { accept }) => {
      const n = answer.done.length;
      if (n > 0) toast.success(`${n} date${n > 1 ? "s" : ""} ${accept ? "acceptée" : "refusée"}${n > 1 ? "s" : ""}.`);
      if (answer.rejected.length > 0) onRejected(answer);
    },
    onError: (err) => toast.error(extractErrorV2(err)),
    onSettled: async () => { await refresh(); setUnchecked(new Set()); sending.current = false; },
  });
  const send = (accept: boolean) => {
    if (sending.current || selected.length === 0) return;
    sending.current = true;
    mutation.mutate({ accept });
  };
  const all = selected.length === dates.length;

  return (
    <Box sx={CARD} data-testid="preassignment-offer">
      <Typography sx={{ fontSize: 16, fontWeight: 800, color: GREEN }}>{first.site.name}</Typography>
      <Typography sx={{ fontSize: 13.5, fontWeight: 600 }}>{first.title} · plage opératoire sans chirurgien désigné</Typography>
      <Typography sx={{ fontSize: 13, color: GRAY, mt: 0.75 }}>
        En acceptant, vous gardez ces dates. Elles ne deviennent des missions que si un chirurgien les réserve ; sinon elles sont retirées automatiquement de votre planning.
      </Typography>
      <Typography sx={{ fontSize: 13, fontWeight: 700, color: GREEN, mt: 0.75 }}>
        Réponse attendue avant le {formatDeadline(dates.map((d) => d.respondBy).sort()[0])}
      </Typography>
      <Stack sx={{ my: 1 }}>
        {dates.map((d) => (
          <FormControlLabel
            key={d.id}
            control={(
              <Checkbox
                size="small" checked={!unchecked.has(d.id)} disabled={mutation.isPending}
                onChange={(e) => setUnchecked((prev) => { const next = new Set(prev); if (e.target.checked) next.delete(d.id); else next.add(d.id); return next; })}
              />
            )}
            label={<Typography sx={{ fontSize: 14 }}>{formatLongDateWithDay(d.date)} · {d.startTime}–{d.endTime}</Typography>}
          />
        ))}
      </Stack>
      <Stack direction="row" spacing={1}>
        <Button fullWidth variant="outlined" color="inherit" disabled={mutation.isPending || selected.length === 0} onClick={() => send(false)} sx={{ textTransform: "none", fontWeight: 700 }}>
          {all ? "Tout refuser" : `Refuser (${selected.length})`}
        </Button>
        <Button fullWidth variant="contained" disableElevation disabled={mutation.isPending || selected.length === 0} onClick={() => send(true)} sx={{ textTransform: "none", fontWeight: 700 }}>
          {all ? "Tout accepter" : `Accepter (${selected.length})`}
        </Button>
      </Stack>
    </Box>
  );
}

/** An accepted date is not a mission: dotted outline, never a mission status, no hours and no encoding. */
export function AcceptedPreassignmentRow({ item }: { item: MyPreassignment }) {
  return (
    <Box data-testid={`preassignment-${item.date}`} sx={{ border: "1.5px dashed #98A2AE", borderRadius: "16px", background: "#F7F9FB", p: 1.75 }}>
      <Stack direction="row" spacing={1.25} alignItems="flex-start">
        <ScheduleOutlinedIcon sx={{ fontSize: 20, color: GRAY, mt: 0.25 }} />
        <Box sx={{ flex: 1, minWidth: 0 }}>
          <Typography sx={{ fontSize: 14.5, fontWeight: 700 }}>{formatLongDateWithDay(item.date)} · {item.startTime}–{item.endTime}</Typography>
          <Typography sx={{ fontSize: 13, color: GRAY }}>{item.site.name} · {item.title}</Typography>
          <Typography sx={{ fontSize: 12.5, fontWeight: 600, color: GRAY, mt: 0.5 }}>Préaffectation acceptée · En attente d'un chirurgien</Typography>
          <Typography sx={{ fontSize: 12.5, color: GRAY }}>Libération automatique le {formatLongDateWithDay(item.releaseOn)} sans réservation</Typography>
          <WithdrawButton item={item} />
        </Box>
      </Stack>
    </Box>
  );
}

/** Shown only when the server allows it (up to J-14, reserved or not). */
export function WithdrawButton({ item }: { item: MyPreassignment }) {
  const toast = useToast();
  const refresh = useRefresh();
  const [open, setOpen] = React.useState(false);
  const sending = React.useRef(false); // a double click: one request
  const mutation = useMutation({
    mutationFn: () => withdrawPreassignment(item.id),
    onSuccess: () => toast.success("Désistement enregistré. Le manager est prévenu."),
    onError: (err) => toast.error(extractErrorV2(err)),
    onSettled: async () => { await refresh(); setOpen(false); sending.current = false; },
  });
  if (!item.allowedActions.withdraw) return null;
  return (
    <>
      <Button size="small" color="error" onClick={() => setOpen(true)} sx={{ textTransform: "none", fontWeight: 700, px: 0, mt: 0.5 }}>Me désister</Button>
      <Dialog open={open} onClose={() => (mutation.isPending ? undefined : setOpen(false))} maxWidth="xs" fullWidth>
        <DialogTitle sx={{ fontSize: 16, fontWeight: 700 }}>Vous désister du {formatLongDateWithDay(item.date)} ?</DialogTitle>
        <DialogContent>
          <Typography sx={{ fontSize: 13.5 }}>
            {item.missionId !== null
              ? "Un chirurgien a réservé cette date : sa réservation est conservée, et la mission est proposée aux autres instrumentistes. Le chirurgien et le manager sont prévenus."
              : "Cette date est retirée de vos préaffectations. Le manager est prévenu."}
          </Typography>
          <Typography sx={{ fontSize: 12.5, color: GRAY, mt: 1 }}>
            Possible jusqu'au {formatLongDateWithDay(item.withdrawUntil)} ; ensuite, contactez le manager.
          </Typography>
        </DialogContent>
        <DialogActions>
          <Button onClick={() => setOpen(false)} disabled={mutation.isPending} sx={{ textTransform: "none" }}>Annuler</Button>
          <Button variant="contained" color="error" disableElevation disabled={mutation.isPending} onClick={() => { if (!sending.current) { sending.current = true; mutation.mutate(); } }} sx={{ textTransform: "none" }}>Me désister</Button>
        </DialogActions>
      </Dialog>
    </>
  );
}

/** On a mission born from a preassignment: the same withdrawal, from the mission itself. */
export function MissionWithdrawal({ missionId }: { missionId: number }) {
  const { data } = useMyPreassignments();
  const item = data?.find((p) => p.missionId === missionId);
  return item ? <WithdrawButton item={item} /> : null;
}

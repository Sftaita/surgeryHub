import * as React from "react";
import { Alert, Box, Button, Dialog, DialogActions, DialogContent, DialogTitle, Typography } from "@mui/material";
import dayjs from "dayjs";
import { useOnline } from "../pendingWrites";
import { KEEP_DAYS, WARN_DAYS, withDependents } from "../offline/outbox";
import type { Field, PendingOp } from "../offline/outboxStore";
import { useOffline } from "../offline/runtime";

const DAY = 86_400_000;
const n = (count: number, one: string, many: string) => `${count} ${count > 1 ? many : one}`;
const limit = (op: PendingOp) => dayjs(op.createdAt + KEEP_DAYS * DAY).format("DD/MM/YYYY [à] HH:mm");

/** What the person must read first, in one line; null when everything is saved. */
export function useDeviceNotice(): { severity: "error" | "warning" | "info"; text: string } | null {
  const { state: { ops } } = useOffline();
  const online = useOnline();
  if (ops.length === 0) return null;
  const decide = ops.filter((o) => o.state !== "waiting").length;
  if (decide > 0) return { severity: "error", text: `${n(decide, "saisie demande", "saisies demandent")} votre attention : elle${decide > 1 ? "s ne sont pas enregistrées" : " n'est pas enregistrée"}.` };
  const oldest = ops.reduce((a, b) => (a.createdAt < b.createdAt ? a : b));
  const count = `${n(ops.length, "saisie gardée", "saisies gardées")} sur cet appareil`;
  if (oldest.createdAt < Date.now() - WARN_DAYS * DAY) return { severity: "error", text: `${count}, pas encore enregistrée${ops.length > 1 ? "s" : ""}. Connectez-vous à Internet avant le ${limit(oldest)} : ensuite, l'envoi s'arrête.` };
  return online
    ? { severity: "info", text: `${count}, envoi en cours.` }
    : { severity: "warning", text: `Hors connexion : ${count}. L'envoi se fera au retour du réseau.` };
}

function Values({ title, fields, other }: { title: string; fields: Field[]; other: Field[] }) {
  return (
    <Box sx={{ flex: "1 1 180px", minWidth: 0, border: "1px solid #E4E9EE", borderRadius: "10px", p: "10px 12px" }}>
      <Typography component="h4" sx={{ fontSize: 12.5, fontWeight: 700 }}>{title}</Typography>
      {fields.map(([label, value]) => {
        const differs = other.length > 0 && other.find(([l]) => l === label)?.[1] !== value;
        return <Typography key={label} sx={{ fontSize: 13, mt: "4px", overflowWrap: "anywhere" }}>{label} : <Box component="span" sx={{ fontWeight: differs ? 700 : 400 }}>{value}</Box></Typography>;
      })}
    </Box>
  );
}

function Entry({ op, ops }: { op: PendingOp; ops: PendingOp[] }) {
  const { outbox } = useOffline();
  const [confirming, setConfirming] = React.useState(false);
  const [busy, setBusy] = React.useState(false);
  const run = (action: Promise<void>) => { setBusy(true); void action.finally(() => setBusy(false)); };
  const removal = op.kind.endsWith(".delete");
  const conflict = op.state === "conflict" && op.server;
  const lost = withDependents(ops, op).length;
  return (
    <Box component="li" data-testid="pending-entry" data-state={op.state} sx={{ listStyle: "none", py: "12px", borderTop: "1px solid #E4E9EE" }}>
      <Typography component="h3" sx={{ fontSize: 14, fontWeight: 700 }}>{op.title}</Typography>
      <Typography sx={{ fontSize: 12.5, color: "#5A6675" }}>
        Saisie le {dayjs(op.createdAt).format("DD/MM/YYYY [à] HH:mm")}{op.state === "waiting" ? ` · sur cet appareil, gardée jusqu'au ${limit(op)}` : ""}
      </Typography>
      {op.state !== "waiting" && (
        <Alert severity={conflict ? "warning" : "error"} sx={{ mt: "8px", fontSize: 13 }}>
          {op.state === "expired"
            ? `Cette saisie a plus de ${KEEP_DAYS} jours : elle n'est plus envoyée${op.attempted ? ", mais un envoi antérieur a pu aboutir" : ""}. Comparez avec l'encodage, refaites-la si besoin, puis supprimez-la d'ici.`
            : op.message}
        </Alert>
      )}
      <Box sx={{ mt: "8px", display: "flex", gap: "8px", flexWrap: "wrap" }}>
        <Values title={removal ? "Vous l'avez supprimé" : "Votre saisie"} fields={op.fields} other={conflict ? op.server!.fields : []} />
        {conflict && <Values title="Sur le serveur" fields={op.server!.fields} other={op.fields} />}
      </Box>
      {op.state !== "waiting" && (confirming ? (
        <Box sx={{ mt: "8px" }}>
          <Typography sx={{ fontSize: 13 }}>{lost > 1 ? `Supprimer cette saisie et les ${lost - 1} qui en dépendent ?` : "Supprimer cette saisie ?"} Elle ne sera pas enregistrée.</Typography>
          <Button size="small" disabled={busy} onClick={() => setConfirming(false)}>Annuler</Button>
          <Button size="small" color="error" variant="contained" disableElevation disabled={busy} onClick={() => run(outbox!.discard(op.seq))}>Supprimer</Button>
        </Box>
      ) : (
        <Box sx={{ mt: "8px", display: "flex", gap: "8px", flexWrap: "wrap" }}>
          {conflict && <Button size="small" variant="contained" disableElevation disabled={busy} onClick={() => run(outbox!.keepMine(op.seq))}>{removal ? "Supprimer quand même" : "Garder ma saisie"}</Button>}
          <Button size="small" variant="outlined" color={conflict ? "primary" : "error"} disabled={busy} onClick={() => (conflict && lost === 1 ? run(outbox!.discard(op.seq)) : setConfirming(true))}>{conflict ? "Garder celle du serveur" : "Supprimer cette saisie"}</Button>
        </Box>
      ))}
    </Box>
  );
}

/** Everything that is on the device and not on the server; the only place where an entry can be dropped. */
export function PendingEntriesDialog({ open, onClose }: { open: boolean; onClose: () => void }) {
  const { state: { ops } } = useOffline();
  const sorted = [...ops].sort((a, b) => Number(a.state === "waiting") - Number(b.state === "waiting") || a.seq - b.seq);
  return (
    <Dialog open={open} onClose={onClose} maxWidth="sm" fullWidth scroll="paper" aria-labelledby="pending-entries-title" sx={{ zIndex: (t) => t.zIndex.modal + 2 }}>
      <DialogTitle id="pending-entries-title" sx={{ fontSize: 16, fontWeight: 700 }}>Saisies gardées sur cet appareil</DialogTitle>
      <DialogContent>
        {sorted.length === 0
          ? <Typography sx={{ fontSize: 13.5 }}>Tout est enregistré.</Typography>
          : <Box component="ul" sx={{ m: 0, p: 0 }}>{sorted.map((op) => <Entry key={op.seq} op={op} ops={ops} />)}</Box>}
      </DialogContent>
      <DialogActions sx={{ px: 3, pb: 2.5 }}><Button onClick={onClose}>Fermer</Button></DialogActions>
    </Dialog>
  );
}

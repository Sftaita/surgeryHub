import * as React from "react";
import { UNSAFE_DataRouterContext, useBlocker } from "react-router-dom";
import { Alert, Box, Button, Dialog, DialogActions, DialogContent, DialogTitle, Typography } from "@mui/material";
import { registerLeaveGuard } from "../../../ui/useUnsavedChangesGuard";
import { erasePending, useOffline } from "../offline/runtime";
import { PendingEntriesDialog, useDeviceNotice } from "./PendingEntries";
import { acknowledgeIssue, useOnline, usePendingWrites, useWriteIssue, watchWriteFailures } from "../pendingWrites";

const SLOW_MS = 3000;
const saisies = (n: number) => (n > 1 ? `${n} saisies ne sont pas encore enregistrées` : "1 saisie n'est pas encore enregistrée");

/** Sans réseau, un autre écran peut ne pas s'ouvrir : on prévient avant de quitter l'encodage. */
export function LeaveEncodingGuard() {
  return React.useContext(UNSAFE_DataRouterContext) ? <OfflineBlocker /> : null;
}

function OfflineBlocker() {
  const online = useOnline();
  const count = usePendingWrites().length;
  const blocker = useBlocker(({ currentLocation, nextLocation }) => count > 0 && !online && currentLocation.pathname !== nextLocation.pathname);
  const blocked = blocker.state === "blocked";
  // Réseau revenu ou saisie envoyée : plus rien à demander.
  React.useEffect(() => { if (blocked && (count === 0 || online)) blocker.reset(); }, [blocked, count, online, blocker]);
  return (
    <Dialog open={blocked} onClose={() => blocker.reset?.()} maxWidth="xs" fullWidth>
      <DialogTitle sx={{ fontSize: 16, fontWeight: 700 }}>Rester sur cet écran ?</DialogTitle>
      <DialogContent>
        <Typography sx={{ fontSize: 13.5 }}>Vous êtes hors connexion et {saisies(count)}. Restez ici jusqu&apos;au retour du réseau : en quittant, vous risquez de {count > 1 ? "les" : "la"} perdre.</Typography>
      </DialogContent>
      <DialogActions sx={{ px: 3, pb: 2.5 }}>
        <Button color="error" onClick={() => blocker.proceed?.()}>Quitter quand même</Button>
        <Button variant="contained" disableElevation onClick={() => blocker.reset?.()}>Rester</Button>
      </DialogActions>
    </Dialog>
  );
}

/** BL-142 — visible sur tous les écrans : une saisie en attente survit à la navigation, pas à la fermeture. */
export function PendingWritesNotice() {
  const online = useOnline();
  const pending = usePendingWrites();
  const issue = useWriteIssue();
  const count = pending.length;
  const kept = useOffline().state.ops.length;
  const device = useDeviceNotice();
  const [list, setList] = React.useState(false);
  const [erasing, setErasing] = React.useState(false);
  const oldest = count ? Math.min(...pending) : 0;
  const [slow, setSlow] = React.useState(false);
  const [leaving, setLeaving] = React.useState<(() => void) | null>(null);

  React.useEffect(() => watchWriteFailures(), []);

  React.useEffect(() => {
    setSlow(false);
    if (!oldest) return;
    const t = setTimeout(() => setSlow(true), Math.max(0, oldest + SLOW_MS - Date.now()));
    return () => clearTimeout(t);
  }, [oldest]);

  React.useEffect(() => {
    if (count + kept === 0) return;
    return registerLeaveGuard((proceed) => setLeaving(() => proceed));
  }, [count, kept]);

  let notice: React.ReactNode = null;
  if (issue.expired > 0) {
    notice = <Alert severity="error" variant="filled" onClose={acknowledgeIssue}>Votre session a pris fin avant l&apos;envoi : {issue.expired > 1 ? `${issue.expired} saisies n'ont pas été enregistrées` : "1 saisie n'a pas été enregistrée"}. Reconnectez-vous, puis vérifiez l&apos;encodage.</Alert>;
  } else if (issue.kept > 0) {
    notice = <Alert severity="warning" variant="filled" onClose={acknowledgeIssue}>Votre session a pris fin. {issue.kept > 1 ? `${issue.kept} saisies sont gardées` : "1 saisie est gardée"} sur cet appareil : reconnectez-vous avec le même compte pour {issue.kept > 1 ? "les" : "l'"}{issue.kept > 1 ? " " : ""}envoyer.</Alert>;
  } else if (count > 0 && !online) {
    notice = <Alert severity="warning" variant="filled">Hors connexion : {saisies(count)}. Gardez l&apos;application ouverte, l&apos;envoi reprendra au retour du réseau.</Alert>;
  } else if (issue.unconfirmed > 0) {
    notice = <Alert severity="error" variant="filled" onClose={acknowledgeIssue}>Connexion perdue : {issue.unconfirmed > 1 ? `${issue.unconfirmed} saisies ne sont pas confirmées` : "1 saisie n'est pas confirmée"}. Vérifiez l&apos;encodage avant de recommencer.</Alert>;
  } else if (count > 0 && slow) {
    notice = <Alert severity="info" variant="filled">Connexion lente : {saisies(count)}. Gardez l&apos;application ouverte.</Alert>;
  }

  if (notice === null && device) {
    notice = <Alert severity={device.severity} variant="filled" action={<Button color="inherit" size="small" onClick={() => setList(true)}>Voir</Button>}>{device.text}</Alert>;
  }

  return (
    <>
      <PendingEntriesDialog open={list} onClose={() => setList(false)} />
      {notice && (
        <Box role="status" data-testid="pending-writes-notice" sx={{ position: "fixed", left: 12, right: 12, bottom: "calc(84px + env(safe-area-inset-bottom))", zIndex: (t) => t.zIndex.modal - 1 /* l'avis dure : il ne doit jamais couvrir les boutons d'une fenêtre */, maxWidth: 520, mx: "auto" }}>
          {notice}
        </Box>
      )}
      <Dialog open={leaving !== null && count + kept > 0} onClose={() => setLeaving(null)} maxWidth="xs" fullWidth>
        <DialogTitle sx={{ fontSize: 16, fontWeight: 700 }}>Se déconnecter maintenant ?</DialogTitle>
        <DialogContent>
          <Typography sx={{ fontSize: 13.5 }}>{saisies(count + kept)}. {kept > 0 ? `${count + kept > 1 ? "Elles seront supprimées" : "Elle sera supprimée"} de cet appareil` : count > 1 ? "Elles seront perdues" : "Elle sera perdue"} si vous vous déconnectez. Restez connecté pour {count + kept > 1 ? "les" : "la"} conserver.</Typography>
        </DialogContent>
        <DialogActions sx={{ px: 3, pb: 2.5 }}>
          <Button onClick={() => setLeaving(null)}>Rester connecté</Button>
          <Button variant="contained" disableElevation color="error" disabled={erasing} onClick={() => {
            setErasing(true);
            void erasePending().then(() => { leaving?.(); setLeaving(null); }).finally(() => setErasing(false));
          }}>{kept > 0 ? "Supprimer et se déconnecter" : "Se déconnecter"}</Button>
        </DialogActions>
      </Dialog>
    </>
  );
}

import * as React from "react";
import { Alert, Box, Button, Dialog, DialogActions, DialogContent, DialogTitle, Typography } from "@mui/material";
import { registerLeaveGuard } from "../../../ui/useUnsavedChangesGuard";
import { acknowledgeIssue, useOnline, usePendingWrites, useWriteIssue, watchWriteFailures } from "../pendingWrites";

const SLOW_MS = 3000;
const saisies = (n: number) => (n > 1 ? `${n} saisies ne sont pas encore enregistrées` : "1 saisie n'est pas encore enregistrée");

/** BL-142 — visible sur tous les écrans : une saisie en attente survit à la navigation, pas à la fermeture. */
export function PendingWritesNotice() {
  const online = useOnline();
  const pending = usePendingWrites();
  const issue = useWriteIssue();
  const count = pending.length;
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
    if (count === 0) return;
    const warn = (e: BeforeUnloadEvent) => { e.preventDefault(); };
    window.addEventListener("beforeunload", warn);
    const release = registerLeaveGuard((proceed) => setLeaving(() => proceed));
    return () => { window.removeEventListener("beforeunload", warn); release(); };
  }, [count]);

  let notice: React.ReactNode = null;
  if (issue.expired > 0) {
    notice = <Alert severity="error" variant="filled" onClose={acknowledgeIssue}>Votre session a pris fin avant l&apos;envoi : {issue.expired > 1 ? `${issue.expired} saisies n'ont pas été enregistrées` : "1 saisie n'a pas été enregistrée"}. Reconnectez-vous, puis vérifiez l&apos;encodage.</Alert>;
  } else if (count > 0 && !online) {
    notice = <Alert severity="warning" variant="filled">Hors connexion : {saisies(count)}. Gardez l&apos;application ouverte, l&apos;envoi reprendra au retour du réseau.</Alert>;
  } else if (issue.unconfirmed > 0) {
    notice = <Alert severity="error" variant="filled" onClose={acknowledgeIssue}>Connexion perdue : {issue.unconfirmed > 1 ? `${issue.unconfirmed} saisies ne sont pas confirmées` : "1 saisie n'est pas confirmée"}. Vérifiez l&apos;encodage avant de recommencer.</Alert>;
  } else if (count > 0 && slow) {
    notice = <Alert severity="info" variant="filled">Connexion lente : {saisies(count)}. Gardez l&apos;application ouverte.</Alert>;
  }

  return (
    <>
      {notice && (
        <Box role="status" data-testid="pending-writes-notice" sx={{ position: "fixed", left: 12, right: 12, bottom: "calc(84px + env(safe-area-inset-bottom))", zIndex: (t) => t.zIndex.modal + 1, maxWidth: 520, mx: "auto" }}>
          {notice}
        </Box>
      )}
      <Dialog open={leaving !== null && count > 0} onClose={() => setLeaving(null)} maxWidth="xs" fullWidth>
        <DialogTitle sx={{ fontSize: 16, fontWeight: 700 }}>Se déconnecter maintenant ?</DialogTitle>
        <DialogContent>
          <Typography sx={{ fontSize: 13.5 }}>{saisies(count)}. {count > 1 ? "Elles seront perdues" : "Elle sera perdue"} si vous vous déconnectez.</Typography>
        </DialogContent>
        <DialogActions sx={{ px: 3, pb: 2.5 }}>
          <Button onClick={() => setLeaving(null)}>Rester connecté</Button>
          <Button variant="contained" disableElevation color="error" onClick={() => { leaving?.(); setLeaving(null); }}>Se déconnecter</Button>
        </DialogActions>
      </Dialog>
    </>
  );
}

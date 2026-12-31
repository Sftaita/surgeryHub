import * as React from "react";
import { Button, Dialog, DialogActions, DialogContent, DialogTitle, Typography } from "@mui/material";
import { useBlocker } from "react-router-dom";

/**
 * Unsaved changes are never dropped without saying so: closing or reloading the page asks the
 * browser's own confirmation, leaving the screen (menu, link, Back button) asks ours.
 */
export function useUnsavedChangesGuard(count: number) {
  const dirty = count > 0;
  const blocker = useBlocker(({ currentLocation, nextLocation }) => dirty && currentLocation.pathname !== nextLocation.pathname);
  const [pending, setPending] = React.useState<(() => void) | null>(null);

  React.useEffect(() => {
    if (!dirty) return;
    const warn = (e: BeforeUnloadEvent) => { e.preventDefault(); };
    window.addEventListener("beforeunload", warn);
    return () => window.removeEventListener("beforeunload", warn);
  }, [dirty]);

  const blocked = blocker.state === "blocked";
  const stay = () => { if (blocked) blocker.reset(); setPending(null); };
  const leave = () => { if (blocked) blocker.proceed(); pending?.(); setPending(null); };

  return {
    /** Runs `proceed` at once, or after confirmation while changes are not saved. */
    confirmLeave: (proceed: () => void) => { if (dirty) setPending(() => proceed); else proceed(); },
    dialog: (
      <Dialog open={blocked || pending !== null} onClose={stay} maxWidth="xs" fullWidth>
        <DialogTitle sx={{ fontSize: 16, fontWeight: 700 }}>Quitter sans enregistrer ?</DialogTitle>
        <DialogContent>
          <Typography sx={{ fontSize: 13.5 }}>
            {count > 1 ? `${count} modifications ne sont pas encore enregistrées et seront perdues.` : "1 modification n'est pas encore enregistrée et sera perdue."}
          </Typography>
        </DialogContent>
        <DialogActions sx={{ px: 3, pb: 2.5 }}>
          <Button onClick={stay} sx={{ textTransform: "none", fontWeight: 600 }}>Continuer l&apos;édition</Button>
          <Button variant="contained" disableElevation color="error" onClick={leave} sx={{ textTransform: "none", fontWeight: 600 }}>Quitter</Button>
        </DialogActions>
      </Dialog>
    ),
  };
}

import * as React from "react";
import { Button, Dialog, DialogActions, DialogContent, DialogTitle, Typography } from "@mui/material";
import { useBlocker } from "react-router-dom";

type LeaveGuard = (proceed: () => void) => void;

/** Whoever holds unsaved changes, for actions outside it (signing out). */
const guards: LeaveGuard[] = [];

export function registerLeaveGuard(guard: LeaveGuard): () => void {
  guards.push(guard);
  return () => { const i = guards.indexOf(guard); if (i >= 0) guards.splice(i, 1); };
}

/** Runs `proceed` at once, or after each guard has confirmed the loss of its unsaved changes. */
export function leaveSafely(proceed: () => void) { guards.reduce<() => void>((next, guard) => () => guard(next), proceed)(); }

/**
 * Unsaved changes are never dropped without saying so: closing or reloading the page asks the
 * browser's own confirmation, leaving the screen (menu, link, Back button) asks ours.
 */
export function useUnsavedChangesGuard(count: number) {
  const dirty = count > 0;
  const leaving = React.useRef(false); // the user has confirmed: nothing asks twice
  const blocker = useBlocker(({ currentLocation, nextLocation }) => dirty && !leaving.current && currentLocation.pathname !== nextLocation.pathname);
  const [pending, setPending] = React.useState<(() => void) | null>(null);

  React.useEffect(() => {
    if (!dirty) return;
    const warn = (e: BeforeUnloadEvent) => { e.preventDefault(); };
    const ask = (proceed: () => void) => setPending(() => proceed);
    window.addEventListener("beforeunload", warn);
    const release = registerLeaveGuard(ask);
    return () => { window.removeEventListener("beforeunload", warn); release(); };
  }, [dirty]);

  const blocked = blocker.state === "blocked";
  const stay = () => { if (blocked) blocker.reset(); setPending(null); };
  const leave = () => { leaving.current = true; if (blocked) blocker.proceed(); pending?.(); setPending(null); leaving.current = false; };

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

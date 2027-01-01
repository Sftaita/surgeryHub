import * as React from "react";
import { Alert, Button, Dialog, DialogActions, DialogContent, DialogTitle, Paper, Stack, TextField, Typography } from "@mui/material";
import { useMutation } from "@tanstack/react-query";
import { changePassword, newPasswordProblem, passwordErrorMessage } from "../../auth/password.api";
import { useToast } from "../../ui/toast/useToast";

const EMPTY = { current: "", next: "", confirm: "" };

/** BL-115 — change le mot de passe ; les autres appareils sont déconnectés par le serveur. */
export function ChangePasswordCard() {
  const toast = useToast();
  const [open, setOpen] = React.useState(false);
  const [values, setValues] = React.useState(EMPTY);
  const [problem, setProblem] = React.useState<string | null>(null);
  const save = useMutation({
    mutationFn: () => changePassword(values.current, values.next),
    onSuccess: () => { toast.success("Mot de passe modifié. Vos autres appareils ont été déconnectés."); close(); },
  });
  function close() { setOpen(false); setValues(EMPTY); setProblem(null); save.reset(); }
  const field = (key: keyof typeof EMPTY, label: string, autoComplete: string, helperText?: string) => (
    <TextField label={label} type="password" required fullWidth autoComplete={autoComplete} helperText={helperText} value={values[key]} onChange={(e) => setValues((v) => ({ ...v, [key]: e.target.value }))} disabled={save.isPending} />
  );

  return (
    <Paper variant="outlined" sx={{ p: 2, borderRadius: 3 }}>
      <Stack direction="row" alignItems="center" justifyContent="space-between" spacing={2}>
        <Typography variant="subtitle2" fontWeight={700}>Mot de passe</Typography>
        <Button variant="outlined" size="small" onClick={() => setOpen(true)}>Changer de mot de passe</Button>
      </Stack>
      <Dialog open={open} onClose={() => { if (!save.isPending) close(); }} maxWidth="xs" fullWidth>
        <form onSubmit={(e) => { e.preventDefault(); const found = newPasswordProblem(values.next, values.confirm); setProblem(found); if (!found) save.mutate(); }}>
          <DialogTitle>Changer de mot de passe</DialogTitle>
          <DialogContent>
            <Stack spacing={2} sx={{ pt: 1 }}>
              {field("current", "Mot de passe actuel", "current-password")}
              {field("next", "Nouveau mot de passe", "new-password", "8 caractères minimum.")}
              {field("confirm", "Confirmer le nouveau mot de passe", "new-password")}
              {(problem || save.isError) && <Alert severity="error">{problem ?? passwordErrorMessage(save.error)}</Alert>}
            </Stack>
          </DialogContent>
          <DialogActions sx={{ px: 3, pb: 2.5 }}>
            <Button onClick={close} disabled={save.isPending}>Annuler</Button>
            <Button type="submit" variant="contained" disabled={save.isPending}>{save.isPending ? "Enregistrement…" : "Enregistrer"}</Button>
          </DialogActions>
        </form>
      </Dialog>
    </Paper>
  );
}

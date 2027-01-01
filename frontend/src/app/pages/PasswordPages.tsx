import * as React from "react";
import { Alert, Button, Link, TextField, Typography } from "@mui/material";
import { useMutation } from "@tanstack/react-query";
import { Link as RouterLink, useLocation } from "react-router-dom";
import { newPasswordProblem, passwordErrorMessage, requestPasswordLink, resetPassword } from "../auth/password.api";
import { PublicPageShell } from "../ui/PublicPageShell";

/** BL-115 — la réponse est la même que le compte existe ou non. */
export function ForgotPasswordPage() {
  const [email, setEmail] = React.useState("");
  const send = useMutation({ mutationFn: () => requestPasswordLink(email.trim()) });

  return (
    <PublicPageShell>
      <Typography variant="h5" component="h1" fontWeight={700}>Mot de passe oublié</Typography>
      {send.isSuccess ? (
        <Alert severity="success">{send.data} Le lien est valable une heure. Pensez à regarder dans les indésirables.</Alert>
      ) : (
        <form onSubmit={(e) => { e.preventDefault(); send.mutate(); }} style={{ display: "grid", gap: 16 }}>
          <Typography variant="body2" color="text.secondary">Saisissez votre adresse e-mail. Vous recevrez un lien pour choisir un nouveau mot de passe.</Typography>
          <TextField label="E-mail" type="email" required fullWidth autoFocus autoComplete="email" value={email} onChange={(e) => setEmail(e.target.value)} disabled={send.isPending} />
          {send.isError && <Alert severity="error">{passwordErrorMessage(send.error)}</Alert>}
          <Button type="submit" variant="contained" size="large" disabled={send.isPending}>{send.isPending ? "Envoi…" : "Envoyer le lien"}</Button>
        </form>
      )}
      <Link component={RouterLink} to="/login">Retour à la connexion</Link>
    </PublicPageShell>
  );
}

export function ResetPasswordPage() {
  const token = useLocation().hash.slice(1);
  const [password, setPassword] = React.useState("");
  const [confirm, setConfirm] = React.useState("");
  const [problem, setProblem] = React.useState<string | null>(null);
  const save = useMutation({ mutationFn: () => resetPassword(token, password) });
  const submit = (e: React.FormEvent) => {
    e.preventDefault();
    const found = newPasswordProblem(password, confirm);
    setProblem(found);
    if (!found) save.mutate();
  };

  return (
    <PublicPageShell>
      <Typography variant="h5" component="h1" fontWeight={700}>Nouveau mot de passe</Typography>
      {save.isSuccess ? (
        <>
          <Alert severity="success">Mot de passe modifié. Vos appareils ont été déconnectés : reconnectez-vous avec le nouveau.</Alert>
          <Button component={RouterLink} to="/login" variant="contained" size="large">Se connecter</Button>
        </>
      ) : (
        <>
          <form onSubmit={submit} style={{ display: "grid", gap: 16 }}>
            <TextField label="Nouveau mot de passe" type="password" required fullWidth autoFocus autoComplete="new-password" helperText="8 caractères minimum." value={password} onChange={(e) => setPassword(e.target.value)} disabled={save.isPending} />
            <TextField label="Confirmer le mot de passe" type="password" required fullWidth autoComplete="new-password" value={confirm} onChange={(e) => setConfirm(e.target.value)} disabled={save.isPending} />
            {(problem || save.isError) && <Alert severity="error">{problem ?? passwordErrorMessage(save.error)}</Alert>}
            <Button type="submit" variant="contained" size="large" disabled={save.isPending}>{save.isPending ? "Enregistrement…" : "Enregistrer"}</Button>
          </form>
          <Link component={RouterLink} to="/forgot-password">Demander un nouveau lien</Link>
        </>
      )}
    </PublicPageShell>
  );
}

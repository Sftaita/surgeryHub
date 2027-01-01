import { apiClient } from "../api/apiClient";
import { isPersistentAuth, writeAuth } from "./authStorage";

export const MIN_PASSWORD = 8;

export const requestPasswordLink = async (email: string): Promise<string> => (await apiClient.post("/api/auth/password/forgot", { email })).data.message;

export const resetPassword = async (token: string, password: string): Promise<void> => { await apiClient.post("/api/auth/password/reset", { token, password }); };

/** Le serveur ferme toutes les sessions ; cet appareil reçoit la sienne en réponse. */
export async function changePassword(currentPassword: string, password: string): Promise<void> {
  const persistent = isPersistentAuth();
  const { data } = await apiClient.post("/api/me/password", { currentPassword, password, rememberMe: persistent });
  writeAuth({ accessToken: data.token, refreshToken: data.refresh_token }, persistent);
}

export function passwordErrorMessage(err: unknown): string {
  const e = err as { response?: { data?: { message?: string; error?: { message?: string } } } } | null;
  return e?.response?.data?.error?.message ?? e?.response?.data?.message ?? "Le serveur n'a pas répondu. Vérifiez votre connexion, puis réessayez.";
}

/** Contrôle de saisie ; le serveur garde le dernier mot. */
export function newPasswordProblem(password: string, confirm: string): string | null {
  if (password.length < MIN_PASSWORD) return `Le mot de passe doit compter au moins ${MIN_PASSWORD} caractères.`;
  return password === confirm ? null : "Les deux mots de passe sont différents.";
}

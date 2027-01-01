/**
 * D-199 — ce que le serveur remet à un appareil après une connexion réussie, un jeton par compte. Il est
 * présenté à la connexion suivante : l'appareil connu n'attend pas quand quelqu'un d'autre force le compte.
 * Il ne donne aucun accès et ne contient ni nom ni adresse : il reste donc après une déconnexion.
 */
const KEY = "surgicalhub.devices.v1";
const MAX = 5;

export function readDeviceTokens(): string[] {
  try {
    const list = JSON.parse(localStorage.getItem(KEY) ?? "[]");
    return Array.isArray(list) ? list.filter((t): t is string => typeof t === "string").slice(0, MAX) : [];
  } catch {
    return [];
  }
}

/** À la connexion : le compte qui vient d'entrer passe en tête, les plus anciens sortent. */
export function rememberDeviceToken(token: unknown) {
  if (typeof token !== "string") return;
  try {
    localStorage.setItem(KEY, JSON.stringify([token, ...readDeviceTokens()].slice(0, MAX)));
  } catch {
    // stockage refusé : l'appareil sera simplement traité comme nouveau
  }
}

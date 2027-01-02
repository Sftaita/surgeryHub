import { useSyncExternalStore } from "react";
import { onlineManager, useMutationState, type Mutation } from "@tanstack/react-query";
import { queryClient } from "../../providers/queryClient";
import { pendingOnDevice } from "./offline/runtime";

/**
 * BL-142 (phase A) — saisies d'encodage que le serveur n'a pas encore confirmées. Hors connexion, elles
 * attendent en mémoire : elles partent au retour du réseau, mais disparaissent si l'application se ferme.
 */
const KEY = "encoding-write";
export const encodingWriteKey = (missionId: number) => [KEY, missionId] as const;

const isEncodingWrite = (m: Mutation<unknown, Error, unknown, unknown>) => m.options.mutationKey?.[0] === KEY;
const pendingFilter = { status: "pending" as const, predicate: isEncodingWrite };

export const countPendingWrites = () => queryClient.getMutationCache().findAll(pendingFilter).length;
export const usePendingWrites = () => useMutationState({ filters: pendingFilter, select: (m) => m.state.submittedAt });
export const useOnline = () => useSyncExternalStore((cb) => onlineManager.subscribe(cb), () => onlineManager.isOnline());

/** Aucune réponse du serveur : la saisie a pu arriver ou non. */
export function isNetworkFailure(err: unknown): boolean {
  const e = err as { isAxiosError?: boolean; response?: unknown; code?: string } | null;
  return !!e?.isAxiosError && !e.response && e.code !== "ERR_CANCELED";
}
export const NETWORK_FAILURE_MESSAGE = "Connexion perdue : le serveur n'a pas confirmé cette action.";

// ── Ce que la personne doit vérifier : reste affiché jusqu'à ce qu'elle l'ait vu ──
export type WriteIssue = { unconfirmed: number; expired: number; /** Phase B : gardées sur l'appareil pour la même personne. */ kept: number };
const NONE: WriteIssue = { unconfirmed: 0, expired: 0, kept: 0 };
let issue = NONE;
const listeners = new Set<() => void>();
function setIssue(next: WriteIssue) { issue = next; listeners.forEach((l) => l()); }
export const useWriteIssue = () => useSyncExternalStore((cb) => { listeners.add(cb); return () => listeners.delete(cb); }, () => issue);
export const acknowledgeIssue = () => setIssue(NONE);
export const acknowledgeKept = () => { if (issue.kept > 0) setIssue({ ...issue, kept: 0 }); };

// Hors de React : les saisies partent, et la fermeture reste protégée, même si un écran a planté.
queryClient.mount();
const warn = (e: BeforeUnloadEvent) => { e.preventDefault(); };
queryClient.getMutationCache().subscribe(() => {
  if (countPendingWrites() > 0) window.addEventListener("beforeunload", warn);
  else window.removeEventListener("beforeunload", warn);
});

/** Le serveur n'a pas répondu : on le dit, et on relit les données réelles. */
export function watchWriteFailures(): () => void {
  return queryClient.getMutationCache().subscribe((event) => {
    if (event.type !== "updated" || event.action.type !== "error") return;
    if (!isEncodingWrite(event.mutation) || !isNetworkFailure(event.action.error)) return;
    setIssue({ ...issue, unconfirmed: issue.unconfirmed + 1 });
    void queryClient.invalidateQueries();
  });
}

/** Session terminée par le serveur : les saisies en attente ne partiront plus, on le dit sur l'écran de connexion. */
export function reportExpiredSession() {
  const lost = countPendingWrites();
  const kept = pendingOnDevice();
  if (lost + kept > 0) setIssue({ unconfirmed: 0, expired: lost, kept });
}

/** Une saisie en attente ne doit jamais partir sous le compte de la personne suivante. */
export function forgetSessionData() {
  queryClient.clear();
}

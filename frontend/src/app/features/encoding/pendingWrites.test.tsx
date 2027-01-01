import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { act, render, screen, waitFor } from "@testing-library/react";
import userEvent from "@testing-library/user-event";
import { onlineManager, QueryClientProvider, useMutation } from "@tanstack/react-query";
import { queryClient } from "../../providers/queryClient";
import { leaveSafely } from "../../ui/useUnsavedChangesGuard";
import { PendingWritesNotice } from "./components/PendingWritesNotice";
import { acknowledgeIssue, encodingWriteKey, forgetSessionData, reportExpiredSession } from "./pendingWrites";

const send = vi.fn();
function Writer() {
  const m = useMutation({ mutationKey: encodingWriteKey(12), mutationFn: send });
  return <button onClick={() => m.mutate(undefined)}>Saisir</button>;
}
const open = () => render(<QueryClientProvider client={queryClient}><Writer /><PendingWritesNotice /></QueryClientProvider>);
const write = () => userEvent.click(screen.getByRole("button", { name: "Saisir" }));
const closing = () => { const e = new Event("beforeunload", { cancelable: true }); window.dispatchEvent(e); return e.defaultPrevented; };

describe("saisies non confirmées (BL-142, phase A)", () => {
  beforeEach(() => { send.mockReset(); queryClient.clear(); act(() => acknowledgeIssue()); });
  afterEach(() => act(() => onlineManager.setOnline(true)));

  it("hors connexion : le dit, protège la fermeture, puis envoie une seule fois au retour du réseau", async () => {
    send.mockResolvedValue("ok");
    open();
    expect(closing()).toBe(false);
    act(() => onlineManager.setOnline(false));
    await write();
    expect(await screen.findByText(/Hors connexion : 1 saisie n'est pas encore enregistrée/)).toBeInTheDocument();
    expect(send).not.toHaveBeenCalled();
    expect(closing()).toBe(true);
    act(() => onlineManager.setOnline(true));
    await waitFor(() => expect(screen.queryByTestId("pending-writes-notice")).toBeNull());
    await waitFor(() => expect(closing()).toBe(false));
    expect(send).toHaveBeenCalledTimes(1);
  });

  it("la déconnexion demande confirmation, puis rien ne part sous le compte suivant", async () => {
    const signOut = vi.fn(() => forgetSessionData());
    open();
    act(() => onlineManager.setOnline(false));
    await write();
    act(() => leaveSafely(signOut));
    await userEvent.click(await screen.findByRole("button", { name: "Rester connecté" }));
    expect(signOut).not.toHaveBeenCalled();
    act(() => leaveSafely(signOut));
    await userEvent.click(await screen.findByRole("button", { name: "Se déconnecter" }));
    expect(signOut).toHaveBeenCalledTimes(1);
    act(() => onlineManager.setOnline(true));
    await new Promise((r) => setTimeout(r, 50));
    expect(send).not.toHaveBeenCalled();
  });

  it("sans réponse du serveur, la saisie est annoncée non confirmée jusqu'à lecture", async () => {
    send.mockRejectedValue({ isAxiosError: true, code: "ECONNABORTED", message: "timeout" });
    open();
    await write();
    expect(await screen.findByText(/1 saisie n'est pas confirmée/)).toBeInTheDocument();
    await userEvent.click(screen.getByRole("button", { name: /close|fermer/i }));
    expect(screen.queryByTestId("pending-writes-notice")).toBeNull();
  });

  it("un refus du serveur n'est pas une perte de connexion", async () => {
    send.mockRejectedValue({ isAxiosError: true, response: { status: 409 } });
    open();
    await write();
    await waitFor(() => expect(send).toHaveBeenCalled());
    expect(screen.queryByTestId("pending-writes-notice")).toBeNull();
  });

  it("session expirée avec des saisies en attente : la perte reste annoncée", async () => {
    open();
    act(() => onlineManager.setOnline(false));
    await write();
    act(() => { reportExpiredSession(); forgetSessionData(); });
    expect(await screen.findByText(/1 saisie n'a pas été enregistrée/)).toBeInTheDocument();
  });
});

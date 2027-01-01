import { describe, expect, it, vi } from "vitest";
import { act, render, screen, waitFor } from "@testing-library/react";
import userEvent from "@testing-library/user-event";
import * as React from "react";
import { createMemoryRouter, Link, RouterProvider } from "react-router-dom";
import { leaveSafely, useUnsavedChangesGuard } from "./useUnsavedChangesGuard";

function Screen() {
  const [count, setCount] = React.useState(0);
  const [tab, setTab] = React.useState("A");
  const guard = useUnsavedChangesGuard(count);
  return (
    <>
      {guard.dialog}
      <p>Onglet {tab}</p>
      <button onClick={() => setCount(2)}>Modifier</button>
      <button onClick={() => guard.confirmLeave(() => setTab("B"))}>Onglet suivant</button>
      <Link to="/ailleurs">Ailleurs</Link>
    </>
  );
}
function open() {
  render(<RouterProvider router={createMemoryRouter([{ path: "/", element: <Screen /> }, { path: "/ailleurs", element: <p>Autre écran</p> }])} />);
  return userEvent.setup();
}
const reload = () => { const e = new Event("beforeunload", { cancelable: true }); window.dispatchEvent(e); return e.defaultPrevented; };

describe("useUnsavedChangesGuard", () => {
  it("sans modification : aucune question", async () => {
    const user = open();
    expect(reload()).toBe(false);
    await user.click(screen.getByText("Onglet suivant"));
    expect(screen.getByText("Onglet B")).toBeInTheDocument();
    await user.click(screen.getByText("Ailleurs"));
    expect(screen.getByText("Autre écran")).toBeInTheDocument();
  });

  it("avec des modifications : rechargement, onglet et navigation demandent confirmation", async () => {
    const user = open();
    await user.click(screen.getByText("Modifier"));
    expect(reload()).toBe(true);

    await user.click(screen.getByText("Onglet suivant"));
    expect(await screen.findByText(/2 modifications ne sont pas encore enregistrées/)).toBeInTheDocument();
    await user.click(screen.getByRole("button", { name: "Continuer l'édition" }));
    await waitFor(() => expect(screen.queryByRole("dialog")).not.toBeInTheDocument());
    expect(screen.getByText("Onglet A")).toBeInTheDocument();

    await user.click(screen.getByText("Ailleurs"));
    await user.click(await screen.findByRole("button", { name: "Continuer l'édition" }));
    await waitFor(() => expect(screen.queryByRole("dialog")).not.toBeInTheDocument());
    expect(screen.queryByText("Autre écran")).not.toBeInTheDocument();

    await user.click(screen.getByText("Ailleurs"));
    await user.click(await screen.findByRole("button", { name: "Quitter" }));
    expect(await screen.findByText("Autre écran")).toBeInTheDocument();
  });

  it("déconnexion : immédiate sans modification, confirmée une seule fois sinon", async () => {
    const signOut = vi.fn();
    const user = open();
    leaveSafely(signOut);
    expect(signOut).toHaveBeenCalledTimes(1);

    await user.click(screen.getByText("Modifier"));
    act(() => leaveSafely(signOut));
    await user.click(await screen.findByRole("button", { name: "Continuer l'édition" }));
    expect(signOut).toHaveBeenCalledTimes(1);
    act(() => leaveSafely(signOut));
    await user.click(await screen.findByRole("button", { name: "Quitter" }));
    expect(signOut).toHaveBeenCalledTimes(2);
  });
});

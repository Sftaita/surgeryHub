import { beforeEach, describe, expect, it, vi } from "vitest";
import { render, screen, waitFor, within } from "@testing-library/react";
import userEvent from "@testing-library/user-event";
import { QueryClient, QueryClientProvider } from "@tanstack/react-query";
import { MemoryRouter, Route, Routes } from "react-router-dom";

const api = vi.hoisted(() => ({ getStatement: vi.fn(), resendStatement: vi.fn(), sendStatement: vi.fn(), markStatementPaid: vi.fn(), getStatementPdfUrl: vi.fn() }));
vi.mock("../../../features/billing-instrumentist/api/statement.api", () => api);
vi.mock("../../../ui/toast/useToast", () => ({ useToast: () => ({ success: vi.fn(), error: vi.fn() }) }));

import InstrumentistStatementDetailPage from "./InstrumentistStatementDetailPage";

const delivery = (status: string, extra = {}) => ({ status, recipient: "ines@exemple.test", queuedAt: "2027-01-01T08:00:00Z", sentAt: null, failedAt: null, failureReason: null, ...extra });
const statement = (emailDelivery: unknown, status = "SENT") => ({
  id: 7, number: "DEC-7", status, periodStart: "2026-12-01", periodEnd: "2026-12-31", totalAmount: "100.00", currency: "EUR", lines: [], corrections: [],
  instrumentist: { id: 3, email: "ines@exemple.test", displayName: "Ines" }, paidAmount: "0.00", remainingAmount: "100.00", overpaidAmount: "0.00", paymentStatus: "UNPAID",
  generatedAt: "2027-01-01T07:00:00Z", sentAt: null, paidAt: null, pdfPath: null, emailDelivery,
});

function open(data: unknown) {
  api.getStatement.mockResolvedValue(data);
  render(
    <QueryClientProvider client={new QueryClient({ defaultOptions: { queries: { retry: false } } })}>
      <MemoryRouter initialEntries={["/s/7"]}><Routes><Route path="/s/:id" element={<InstrumentistStatementDetailPage />} /></Routes></MemoryRouter>
    </QueryClientProvider>,
  );
}

describe("InstrumentistStatementDetailPage — e-mail du décompte (BL-130)", () => {
  beforeEach(() => vi.clearAllMocks());

  it("montre l'échec d'envoi et ne renvoie qu'après confirmation", async () => {
    api.resendStatement.mockResolvedValue({});
    open(statement(delivery("FAILED", { failedAt: "2027-01-01T08:01:00Z" })));
    expect(await screen.findByText(/n'est pas parti/)).toBeInTheDocument();
    await userEvent.click(screen.getByRole("button", { name: "Renvoyer" }));
    expect(api.resendStatement).not.toHaveBeenCalled();
    await userEvent.click(within(await screen.findByRole("dialog")).getByRole("button", { name: "Renvoyer" }));
    await waitFor(() => expect(api.resendStatement).toHaveBeenCalledWith(7, { emailTo: "ines@exemple.test" }));
  });

  it("interdit le renvoi tant que l'e-mail précédent est en cours", async () => {
    open(statement(delivery("QUEUED")));
    expect(await screen.findByText(/en cours d'envoi/)).toBeInTheDocument();
    expect(screen.getByRole("button", { name: "Renvoyer" })).toBeDisabled();
  });

  it("rappelle un envoi déjà réussi avant d'en faire un second", async () => {
    open(statement(delivery("SENT", { sentAt: "2027-01-01T08:01:00Z" })));
    await userEvent.click(await screen.findByRole("button", { name: "Renvoyer" }));
    expect(await screen.findByText(/Il a déjà été envoyé à ines@exemple.test/)).toBeInTheDocument();
  });
});

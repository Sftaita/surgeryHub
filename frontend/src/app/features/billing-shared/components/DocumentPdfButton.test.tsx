import { beforeEach, describe, expect, it, vi } from "vitest";
import { render, screen, waitFor } from "@testing-library/react";
import userEvent from "@testing-library/user-event";
import { apiClient } from "../../../api/apiClient";
import { DocumentPdfButton } from "./DocumentPdfButton";

const error = vi.fn();
vi.mock("../../../ui/toast/useToast", () => ({ useToast: () => ({ success: vi.fn(), error, info: vi.fn(), warning: vi.fn() }) }));

describe("DocumentPdfButton", () => {
  beforeEach(() => { error.mockClear(); URL.createObjectURL = vi.fn(() => "blob:x"); URL.revokeObjectURL = vi.fn(); });

  it("télécharge le PDF avec la session, sous le nom donné par le serveur", async () => {
    const get = vi.spyOn(apiClient, "get").mockResolvedValue({ data: new Blob(["%PDF"]), headers: { "content-disposition": 'attachment; filename="facture-7.pdf"' } });
    let name = "";
    vi.spyOn(HTMLAnchorElement.prototype, "click").mockImplementation(function (this: HTMLAnchorElement) { name = this.download; });
    render(<DocumentPdfButton url="/api/firm-invoices/7/pdf" />);
    expect(screen.queryByRole("link")).not.toBeInTheDocument();
    await userEvent.click(screen.getByRole("button", { name: "Télécharger PDF" }));
    await waitFor(() => expect(name).toBe("facture-7.pdf"));
    expect(get).toHaveBeenCalledWith("/api/firm-invoices/7/pdf", expect.objectContaining({ responseType: "blob" }));
  });

  it("annonce un téléchargement impossible", async () => {
    vi.spyOn(apiClient, "get").mockRejectedValue(new Error("500"));
    render(<DocumentPdfButton url="/api/firm-invoices/7/pdf" />);
    await userEvent.click(screen.getByRole("button", { name: "Télécharger PDF" }));
    await waitFor(() => expect(error).toHaveBeenCalledWith("Le PDF n'a pas pu être téléchargé. Réessayez."));
  });
});

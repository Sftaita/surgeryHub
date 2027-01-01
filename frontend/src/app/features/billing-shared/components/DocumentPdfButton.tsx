import * as React from "react";
import { Button, CircularProgress } from "@mui/material";
import PictureAsPdfIcon from "@mui/icons-material/PictureAsPdf";
import { useToast } from "../../../ui/toast/useToast";
import { downloadDocumentPdf } from "../api/documentPdf.api";

/**
 * PDF of an invoice, a statement or a correction. Fetched with the session (a plain link would be sent
 * without the token and answered 401), then saved.
 */
export function DocumentPdfButton({ url, label = "Télécharger PDF", size }: { url: string; label?: string; size?: "small" }) {
  const toast = useToast();
  const [busy, setBusy] = React.useState(false);
  const run = async () => {
    setBusy(true);
    try {
      await downloadDocumentPdf(url);
    } catch {
      toast.error("Le PDF n'a pas pu être téléchargé. Réessayez.");
    } finally {
      setBusy(false);
    }
  };
  return (
    <Button size={size} variant="outlined" startIcon={busy ? <CircularProgress size={14} /> : <PictureAsPdfIcon />} disabled={busy}
      onClick={(e) => { e.stopPropagation(); void run(); }}>
      {label}
    </Button>
  );
}

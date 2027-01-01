import { formatMoney } from "../../../features/financial-statistics/components/FinancialAmount";
import * as React from "react";
import {
  Alert,
  Box,
  Button,
  Chip,
  CircularProgress,
  Dialog,
  DialogActions,
  DialogContent,
  DialogContentText,
  DialogTitle,
  Divider,
  Paper,
  Stack,
  Table,
  TableBody,
  TableCell,
  TableHead,
  TableRow,
  TextField,
  Typography,
} from "@mui/material";
import ArrowBackIcon from "@mui/icons-material/ArrowBack";
import { DocumentPdfButton } from "../../../features/billing-shared/components/DocumentPdfButton";
import SendIcon from "@mui/icons-material/Send";
import { useParams, useNavigate } from "react-router-dom";
import { useQuery, useMutation, useQueryClient } from "@tanstack/react-query";
import {
  getStatement,
  resendStatement,
  sendStatement,
  type StatementEmailDelivery,
  markStatementPaid,
  getStatementPdfUrl,
} from "../../../features/billing-instrumentist/api/statement.api";
import type { InvoiceStatus } from "../../../features/billing-firm/api/firmInvoice.api";
import { useToast } from "../../../ui/toast/useToast";
import DocumentFinancePanel from "../../../features/billing-shared/components/DocumentFinancePanel";

const STATUS_COLORS: Record<InvoiceStatus, "default" | "info" | "warning" | "success" | "error"> = {
  DRAFT: "default", GENERATED: "info", SENT: "warning", PAID: "success", CANCELLED: "error", ABANDONED: "default",
};
function statusLabel(s: InvoiceStatus) {
  return { DRAFT: "Brouillon", GENERATED: "Généré", SENT: "Envoyé", PAID: "Payé", CANCELLED: "Annulé", ABANDONED: "Abandonné" }[s];
}
function extractError(err: unknown): string {
  const e = err as any;
  return e?.response?.data?.error?.message ?? e?.message ?? String(err);
}

const moment = (iso: string | null) => (iso ? new Date(iso).toLocaleString("fr-BE", { dateStyle: "short", timeStyle: "short" }) : "");

/** Le sort réel de l'e-mail : « Envoyé » sur le décompte veut dire émis, pas reçu. */
function DeliveryNotice({ delivery }: { delivery: StatementEmailDelivery | null }) {
  if (!delivery) return <Alert severity="info">Aucun e-mail n'a été envoyé pour ce décompte.</Alert>;
  const to = delivery.recipient ?? "l'instrumentiste";
  if (delivery.status === "FAILED") {
    const reason = delivery.failureReason?.split(" — ").slice(1).join(" — ");
    return <Alert severity="error">L'e-mail à {to} n'est pas parti le {moment(delivery.failedAt)}{reason ? ` : ${reason}` : ""}. Vous pouvez le renvoyer.</Alert>;
  }
  if (delivery.status === "SENT") return <Alert severity="success">E-mail envoyé à {to} le {moment(delivery.sentAt)}.</Alert>;
  return <Alert severity="info">E-mail à {to} en cours d'envoi…</Alert>;
}

export default function InstrumentistStatementDetailPage() {
  const { id } = useParams<{ id: string }>();
  const navigate = useNavigate();
  const toast = useToast();
  const qc = useQueryClient();

  const [emailTo, setEmailTo] = React.useState("");

  const stmtQuery = useQuery({
    queryKey: ["instrumentist-statement", Number(id)],
    queryFn: () => getStatement(Number(id)),
    enabled: !!id,
    refetchInterval: (q) => (q.state.data?.emailDelivery?.status === "QUEUED" ? 4000 : false),
  });
  const [confirmResend, setConfirmResend] = React.useState(false);
  const savedEmail = stmtQuery.data?.instrumentist.email ?? "";

  React.useEffect(() => {
    setEmailTo(savedEmail);
  }, [savedEmail]);

  const sendMutation = useMutation({
    mutationFn: () => sendStatement(Number(id), { emailTo }),
    onSuccess: () => {
      toast.success("Décompte émis, e-mail en cours d'envoi");
      qc.invalidateQueries({ queryKey: ["instrumentist-statement", Number(id)] });
      qc.invalidateQueries({ queryKey: ["instrumentist-statements"] });
    },
    onError: (err) => toast.error(extractError(err)),
  });

  const resendMutation = useMutation({
    mutationFn: () => resendStatement(Number(id), { emailTo }),
    onSuccess: () => toast.success("E-mail en cours d'envoi"),
    onError: (err) => toast.error(extractError(err)),
    onSettled: () => {
      setConfirmResend(false);
      qc.invalidateQueries({ queryKey: ["instrumentist-statement", Number(id)] });
    },
  });

  const markPaidMutation = useMutation({
    mutationFn: () => markStatementPaid(Number(id)),
    onSuccess: () => {
      toast.success("Décompte marqué payé");
      qc.invalidateQueries({ queryKey: ["instrumentist-statement", Number(id)] });
      qc.invalidateQueries({ queryKey: ["instrumentist-statements"] });
    },
    onError: (err) => toast.error(extractError(err)),
  });

  if (stmtQuery.isLoading) return <CircularProgress />;
  if (!stmtQuery.data) return <Typography>Décompte introuvable</Typography>;

  const stmt = stmtQuery.data;
  const issued = stmt.status === "SENT" || stmt.status === "PAID";
  const delivery = stmt.emailDelivery ?? null;

  return (
    <Stack spacing={3}>
      <Stack direction="row" spacing={1} alignItems="center">
        <Button startIcon={<ArrowBackIcon />} onClick={() => navigate("/app/m/billing/statements")} size="small">
          Retour
        </Button>
        <Typography variant="h6" fontWeight={700} sx={{ flex: 1 }}>
          Décompte {String(stmt.periodMonth).padStart(2, "0")}/{stmt.periodYear} — {stmt.instrumentist.displayName}
        </Typography>
        <Chip label={statusLabel(stmt.status)} color={STATUS_COLORS[stmt.status]} />
      </Stack>

      <Paper variant="outlined" sx={{ p: 2.5, borderRadius: 2 }}>
        <Stack direction="row" spacing={4} flexWrap="wrap">
          <Box>
            <Typography variant="caption" color="text.secondary">Instrumentiste</Typography>
            <Typography fontWeight={600}>{stmt.instrumentist.displayName ?? stmt.instrumentist.email}</Typography>
          </Box>
          <Box>
            <Typography variant="caption" color="text.secondary">Période</Typography>
            <Typography fontWeight={600}>{String(stmt.periodMonth).padStart(2, "0")}/{stmt.periodYear}</Typography>
          </Box>
          <Box>
            <Typography variant="caption" color="text.secondary">Total</Typography>
            <Typography variant="h5" fontWeight={700} color="success.main">{formatMoney(stmt.totalAmount)}</Typography>
          </Box>
          {stmt.sentAt && (
            <Box>
              <Typography variant="caption" color="text.secondary">Envoyé le</Typography>
              <Typography>{new Date(stmt.sentAt).toLocaleDateString("fr-BE")}</Typography>
            </Box>
          )}
          {stmt.paidAt && (
            <Box>
              <Typography variant="caption" color="text.secondary">Payé le</Typography>
              <Typography>{new Date(stmt.paidAt).toLocaleDateString("fr-BE")}</Typography>
            </Box>
          )}
        </Stack>
      </Paper>

      <Paper variant="outlined" sx={{ borderRadius: 2, overflow: "hidden" }}>
        <Box sx={{ px: 2, py: 1.5, bgcolor: "grey.50" }}>
          <Typography variant="subtitle2" fontWeight={700}>Prestations ({stmt.lines?.length ?? 0})</Typography>
        </Box>
        <Box sx={{ overflowX: "auto" }}>
          <Table size="small">
            <TableHead>
              <TableRow>
                <TableCell>Date</TableCell>
                <TableCell>Type</TableCell>
                <TableCell>Chirurgien</TableCell>
                <TableCell>Site</TableCell>
                <TableCell align="right">Durée/Qté</TableCell>
                <TableCell align="right">Tarif</TableCell>
                <TableCell align="right">Total</TableCell>
              </TableRow>
            </TableHead>
            <TableBody>
              {(stmt.lines ?? []).map((line) => (
                <TableRow key={line.id}>
                  <TableCell>{line.missionDate ?? "—"}</TableCell>
                  <TableCell>
                    <Chip
                      label={line.lineType === "BLOC" ? "Bloc" : "Consultation"}
                      size="small"
                      color={line.lineType === "BLOC" ? "primary" : "secondary"}
                      variant="outlined"
                    />
                  </TableCell>
                  <TableCell>{line.surgeonName ?? "—"}</TableCell>
                  <TableCell>{line.siteName ?? "—"}</TableCell>
                  <TableCell align="right">
                    {line.lineType === "BLOC"
                      ? `${line.durationMinutesRounded}min → ${Number(line.quantity).toFixed(2)}h`
                      : "1 consultation"}
                  </TableCell>
                  <TableCell align="right">{formatMoney(line.rateSnapshot)}</TableCell>
                  <TableCell align="right"><strong>{formatMoney(line.totalAmount)}</strong></TableCell>
                </TableRow>
              ))}
            </TableBody>
          </Table>
        </Box>
      </Paper>

      {/* Solde, paiements, remboursements, notes de crédit/débit (EPIC Exécution & Valorisation, Lots 4-6) */}
      <DocumentFinancePanel
        resource="instrumentist-statements"
        document={stmt}
        lines={(stmt.lines ?? []).map((l) => ({ id: l.id, descriptionSnapshot: l.descriptionSnapshot ?? `${l.lineType === "BLOC" ? "Bloc" : "Consultation"} — ${l.surgeonName ?? ""}`, totalAmount: l.totalAmount }))}
        correctionsBasePath="/app/m/billing/instrumentist-statement-corrections"
        onChanged={() => qc.invalidateQueries({ queryKey: ["instrumentist-statement", Number(id)] })}
      />

      <Paper variant="outlined" sx={{ p: 2.5, borderRadius: 2 }}>
        <Stack spacing={2}>
          <Typography variant="subtitle2" fontWeight={700}>Actions</Typography>
          <Stack direction="row" spacing={1}>
            <DocumentPdfButton url={getStatementPdfUrl(stmt.id)} />
            {stmt.status !== "PAID" && (
              <Button variant="outlined" color="success" onClick={() => markPaidMutation.mutate()} disabled={markPaidMutation.isPending}>
                Marquer payé
              </Button>
            )}
          </Stack>

          {issued && (
            <>
              <Divider />
              <Typography variant="subtitle2">E-mail à l'instrumentiste</Typography>
              <DeliveryNotice delivery={delivery} />
              <Stack spacing={1.5}>
                <TextField label="À (email instrumentiste)" value={emailTo} onChange={(e) => setEmailTo(e.target.value)} size="small" sx={{ maxWidth: 400 }} />
                <Button
                  variant="outlined"
                  startIcon={<SendIcon />}
                  onClick={() => setConfirmResend(true)}
                  disabled={!emailTo || resendMutation.isPending || delivery?.status === "QUEUED"}
                  sx={{ alignSelf: "flex-start" }}
                >
                  {delivery ? "Renvoyer" : "Envoyer par e-mail"}
                </Button>
              </Stack>
              <Dialog open={confirmResend} onClose={() => setConfirmResend(false)}>
                <DialogTitle>{delivery ? "Renvoyer le décompte ?" : "Envoyer le décompte ?"}</DialogTitle>
                <DialogContent>
                  <DialogContentText>
                    {delivery?.status === "SENT" ? `Il a déjà été envoyé à ${delivery.recipient} le ${moment(delivery.sentAt)}. ` : ""}
                    Le décompte partira à {emailTo}{delivery ? ", avec le même PDF" : ""}.
                  </DialogContentText>
                </DialogContent>
                <DialogActions>
                  <Button onClick={() => setConfirmResend(false)}>Annuler</Button>
                  <Button variant="contained" disableElevation onClick={() => resendMutation.mutate()} disabled={resendMutation.isPending}>
                    {delivery ? "Renvoyer" : "Envoyer"}
                  </Button>
                </DialogActions>
              </Dialog>
            </>
          )}

          {stmt.status === "GENERATED" && (
            <>
              <Divider />
              <Typography variant="subtitle2">Envoyer par email</Typography>
              <Stack spacing={1.5}>
                <TextField
                  label="À (email instrumentiste)"
                  value={emailTo}
                  onChange={(e) => setEmailTo(e.target.value)}
                  size="small"
                  sx={{ maxWidth: 400 }}
                />
                <Button
                  variant="contained"
                  disableElevation
                  startIcon={<SendIcon />}
                  onClick={() => sendMutation.mutate()}
                  disabled={!emailTo || sendMutation.isPending}
                  sx={{ alignSelf: "flex-start" }}
                >
                  {sendMutation.isPending ? <CircularProgress size={16} /> : "Envoyer"}
                </Button>
              </Stack>
            </>
          )}
        </Stack>
      </Paper>
    </Stack>
  );
}

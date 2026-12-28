import * as React from "react";
import {
  Alert, Box, Button, CircularProgress, MenuItem, Select, Stack, Table, TableBody,
  TableCell, TableHead, TableRow, TablePagination, TextField, Typography,
} from "@mui/material";

import { getAvailableRoomsForManager, getAbsenceCommunicationSettings } from "../api/planningV2.api";
import { getSurgeons } from "../../manager-surgeons/api/surgeons.api";
import type { SurgeonListItemDTO } from "../../manager-surgeons/api/surgeons.types";
import { useQuery } from "@tanstack/react-query";
import { planningV2Colors } from "../theme/tokens";
import { LiftPriorityDialog, ReleasedRoomHistoryDrawer, RoomOperationalStatus } from "../../room-takeover/RoomTakeoverComponents";
import type { ReleasedRoomSlotV2 } from "../api/planningV2.types";
import { CancelReservationDialog, RoomCancellationRequestsPanel } from "../components/RoomCancellationDialogs";

const PERIOD_LABELS: Record<string, string> = { MATIN: "Matin", APRES_MIDI: "Après-midi", JOURNEE: "Journée" };

/**
 * « Salles libérées » (Lot D, post D-114) — vue manager, tous les sites (aucun scoping par
 * site n'existe pour ce rôle dans ce projet, même règle que partout ailleurs). Indépendante
 * des emails Room Release et du toggle `notifyColleaguesEnabled` : un créneau BLOCK réellement
 * libéré est listé ici même si les emails collègues sont désactivés pour le site concerné.
 *
 * D-177 — chaque salle reprise affiche son état opérationnel (proposition prioritaire avec
 * destinataire et échéance, pool ouvert, instrumentiste confirmé), l'alerte « intervention
 * avant l'échéance », la levée manager de la priorité et l'historique complet du créneau.
 */
export function AvailableRoomsTab() {
  const [siteId, setSiteId] = React.useState<number | "">("");
  const [surgeonId, setSurgeonId] = React.useState<number | "">("");
  const [page, setPage] = React.useState(0);
  const [limit, setLimit] = React.useState(25);
  const [historySlotId, setHistorySlotId] = React.useState<number | null>(null);
  const [liftTarget, setLiftTarget] = React.useState<ReleasedRoomSlotV2 | null>(null);
  const [cancelTarget, setCancelTarget] = React.useState<ReleasedRoomSlotV2 | null>(null);
  // D-194 — origin and date filters (server-side).
  const [source, setSource] = React.useState<"" | "ABSENCE_RELEASE" | "FREE_POST">("");
  const [dateFrom, setDateFrom] = React.useState("");
  const [dateTo, setDateTo] = React.useState("");

  React.useEffect(() => { setPage(0); }, [siteId, surgeonId, source, dateFrom, dateTo]);

  const query = useQuery({
    queryKey: ["planning-v2", "available-rooms", { siteId, surgeonId, source, dateFrom, dateTo, page, limit }],
    queryFn: () => getAvailableRoomsForManager({
      siteId: siteId === "" ? undefined : siteId,
      surgeonId: surgeonId === "" ? undefined : surgeonId,
      source: source === "" ? undefined : source,
      dateFrom: dateFrom || undefined,
      dateTo: dateTo || undefined,
      page: page + 1,
      limit,
    }),
  });

  const sitesQuery = useQuery({
    queryKey: ["planning-v2", "absence-communication-settings"],
    queryFn: () => getAbsenceCommunicationSettings(),
  });

  const surgeonsQuery = useQuery({
    queryKey: ["manager-surgeons", "active"],
    queryFn: () => getSurgeons({ active: true }),
  });

  const items = query.data?.items ?? [];

  return (
    <Box>
      <Typography sx={{ fontSize: 14, color: planningV2Colors.textMuted, maxWidth: 560, mb: 2 }}>
        Créneaux opératoires BLOCK réellement libérés par les chirurgiens, ou proposés par un poste libre — visibles ici
        indépendamment de leur annonce aux chirurgiens (notifications « Salle opératoire disponible »).
      </Typography>

      <Stack direction="row" spacing={1.25} flexWrap="wrap" useFlexGap sx={{ mb: 2 }}>
        <Select
          size="small" displayEmpty value={siteId} onChange={(e) => setSiteId(e.target.value as number | "")}
          sx={{ minWidth: 160, fontSize: 13.5 }}
        >
          <MenuItem value="">Tous les sites</MenuItem>
          {(sitesQuery.data?.items ?? []).map((s) => (
            <MenuItem key={s.site.id} value={s.site.id}>{s.site.name}</MenuItem>
          ))}
        </Select>
        <Select
          size="small" displayEmpty value={surgeonId} onChange={(e) => setSurgeonId(e.target.value as number | "")}
          sx={{ minWidth: 200, fontSize: 13.5 }}
        >
          <MenuItem value="">Tous les chirurgiens</MenuItem>
          {(surgeonsQuery.data?.items ?? []).map((s: SurgeonListItemDTO) => (
            <MenuItem key={s.id} value={s.id}>{s.displayName}</MenuItem>
          ))}
        </Select>
        <Select
          size="small" displayEmpty value={source} onChange={(e) => setSource(e.target.value as typeof source)}
          sx={{ minWidth: 190, fontSize: 13.5 }} inputProps={{ "aria-label": "Origine" }}
        >
          <MenuItem value="">Toutes les origines</MenuItem>
          <MenuItem value="ABSENCE_RELEASE">Libérées par absence</MenuItem>
          <MenuItem value="FREE_POST">Postes libres</MenuItem>
        </Select>
        <TextField size="small" type="date" label="Du" value={dateFrom} onChange={(e) => setDateFrom(e.target.value)}
          InputLabelProps={{ shrink: true }} sx={{ width: 160 }} />
        <TextField size="small" type="date" label="Au" value={dateTo} onChange={(e) => setDateTo(e.target.value)}
          InputLabelProps={{ shrink: true }} sx={{ width: 160 }} />
      </Stack>

      {/* D-194 (D-2) — pending cancellation requests of firm free-post reservations. */}
      <RoomCancellationRequestsPanel />

      {query.isError && <Alert severity="error" sx={{ mb: 2 }}>Impossible de charger les salles disponibles.</Alert>}

      {query.isLoading ? (
        <Box sx={{ display: "flex", justifyContent: "center", py: 6 }}>
          <CircularProgress size={28} />
        </Box>
      ) : items.length === 0 ? (
        <Alert severity="info">Aucune salle disponible ne correspond à ces filtres.</Alert>
      ) : (
        <>
          <Box sx={{ overflowX: "auto" }}>
            <Table size="small">
              <TableHead>
                <TableRow>
                  <TableCell>Date</TableCell>
                  <TableCell>Établissement</TableCell>
                  <TableCell>Période / horaires</TableCell>
                  <TableCell>Origine</TableCell>
                  <TableCell>Statut</TableCell>
                  <TableCell>Publiée le</TableCell>
                  <TableCell />
                </TableRow>
              </TableHead>
              <TableBody>
                {items.map((slot) => (
                  <TableRow key={slot.id} hover>
                    <TableCell>{new Date(`${slot.occurrenceDate}T00:00:00`).toLocaleDateString("fr-BE")}</TableCell>
                    <TableCell>{slot.site?.name ?? "—"}</TableCell>
                    <TableCell>
                      {slot.startTime && slot.endTime ? `${slot.startTime}–${slot.endTime}` : (PERIOD_LABELS[slot.period] ?? slot.period)}
                    </TableCell>
                    {/* D-194 — origin decided by the server: a surgeon's released room or a free post's date. */}
                    <TableCell>
                      {slot.source === "FREE_POST"
                        ? `Poste libre — ${slot.freePost?.title ?? "—"}`
                        : `Libérée par ${slot.surgeon?.name ?? "—"}`}
                    </TableCell>
                    <TableCell>
                      {slot.status === "CLAIMED" ? (
                        <>
                          {slot.source === "FREE_POST" ? "Réservée" : "Reprise"} par {slot.claimedBy?.name ?? "—"}
                          {slot.cancellationRequest?.status === "PENDING" && (
                            <Typography component="span" sx={{ display: "block", fontSize: 12.5, color: planningV2Colors.warnFg }}>
                              Annulation demandée — en attente de décision
                            </Typography>
                          )}
                          {slot.takeoverMission?.status === "CANCELLED" && (
                            <Typography component="span" sx={{ display: "block", fontSize: 12.5, color: planningV2Colors.critFg }}>
                              Mission annulée
                            </Typography>
                          )}
                          {slot.operational && (
                            <RoomOperationalStatus operational={slot.operational} instrumentistName={slot.takeoverMission?.instrumentist?.name} />
                          )}
                        </>
                      ) : slot.status === "WITHDRAWN" ? "Retirée" : "Disponible"}
                    </TableCell>
                    <TableCell>{new Date(slot.createdAt).toLocaleString("fr-BE")}</TableCell>
                    <TableCell align="right" sx={{ whiteSpace: "nowrap" }}>
                      {slot.operational?.state === "PRIORITY_PENDING" && slot.takeoverMission && (
                        <Button size="small" color="warning" onClick={() => setLiftTarget(slot)} data-testid={`lift-priority-${slot.id}`}>
                          Lever la priorité
                        </Button>
                      )}
                      {slot.allowedActions.cancelReservation && (
                        <Button size="small" color="error" onClick={() => setCancelTarget(slot)} data-testid={`cancel-reservation-${slot.id}`}>
                          Annuler la réservation
                        </Button>
                      )}
                      <Button size="small" onClick={() => setHistorySlotId(slot.id)} data-testid={`room-history-${slot.id}`}>Historique</Button>
                    </TableCell>
                  </TableRow>
                ))}
              </TableBody>
            </Table>
          </Box>
          <TablePagination
            component="div"
            count={query.data?.total ?? 0}
            page={page}
            onPageChange={(_, p) => setPage(p)}
            rowsPerPage={limit}
            onRowsPerPageChange={(e) => { setLimit(parseInt(e.target.value, 10)); setPage(0); }}
            rowsPerPageOptions={[10, 25, 50]}
          />
        </>
      )}

      <ReleasedRoomHistoryDrawer slotId={historySlotId} onClose={() => setHistorySlotId(null)} />
      <CancelReservationDialog slot={cancelTarget} onClose={() => setCancelTarget(null)} />
      <LiftPriorityDialog
        open={liftTarget !== null}
        missionId={liftTarget?.takeoverMission?.id ?? null}
        recipientName={liftTarget?.operational?.priority?.instrumentist?.name}
        onClose={() => setLiftTarget(null)}
      />
    </Box>
  );
}

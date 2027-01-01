import { Alert, Box, Button, CircularProgress, Stack, Typography } from "@mui/material";
import { useNavigate } from "react-router-dom";

import { formatLongDateWithDay } from "../../features/planning-v2/api/planningV2.types";
import { AcceptedPreassignmentRow, PreassignmentOffers, useMyPreassignments, WithdrawButton } from "../../features/preassignments/Preassignments";

/** D-194 (lot 04) — my proposals and conditional commitments on free posts. */
export default function PreassignmentsPage() {
  const navigate = useNavigate();
  const query = useMyPreassignments();
  if (query.isLoading) return <Box sx={{ display: "flex", justifyContent: "center", py: 6 }}><CircularProgress size={28} /></Box>;
  if (query.isError) return <Alert severity="error" action={<Button onClick={() => query.refetch()}>Réessayer</Button>}>Impossible de charger vos préaffectations.</Alert>;
  const items = query.data ?? [];
  const accepted = items.filter((i) => i.status === "ACCEPTED");
  const reserved = items.filter((i) => i.status === "CONVERTED");
  return (
    <Stack spacing={2.5}>
      <PreassignmentOffers items={items} />
      {items.length === 0 && (
        <Box sx={{ background: "#fff", border: "1px solid #E7EBEF", borderRadius: "18px", p: 4, textAlign: "center" }}>
          <Typography color="text.secondary" fontWeight={600}>Aucune préaffectation en cours</Typography>
        </Box>
      )}
      {accepted.length > 0 && (
        <Stack spacing={1.25}>
          <Typography sx={{ fontSize: 12, fontWeight: 800, letterSpacing: "0.07em" }}>EN ATTENTE D'UN CHIRURGIEN</Typography>
          {accepted.map((i) => <AcceptedPreassignmentRow key={i.id} item={i} />)}
        </Stack>
      )}
      {reserved.length > 0 && (
        <Stack spacing={1.25}>
          <Typography sx={{ fontSize: 12, fontWeight: 800, letterSpacing: "0.07em" }}>RÉSERVÉES PAR UN CHIRURGIEN</Typography>
          {reserved.map((i) => (
            <Box key={i.id} data-testid={`preassignment-${i.date}`} sx={{ background: "#fff", border: "1px solid #E7EBEF", borderRadius: "16px", p: 1.75 }}>
              <Typography sx={{ fontSize: 14.5, fontWeight: 700 }}>{formatLongDateWithDay(i.date)} · {i.startTime}–{i.endTime}</Typography>
              <Typography sx={{ fontSize: 13, color: "text.secondary" }}>{i.site.name} · {i.title}</Typography>
              <Stack direction="row" spacing={2}>
                <Button size="small" onClick={() => navigate(`/app/i/missions/${i.missionId}`)} sx={{ textTransform: "none", fontWeight: 700, px: 0, mt: 0.5 }}>Voir la mission</Button>
                <WithdrawButton item={i} />
              </Stack>
            </Box>
          ))}
        </Stack>
      )}
    </Stack>
  );
}

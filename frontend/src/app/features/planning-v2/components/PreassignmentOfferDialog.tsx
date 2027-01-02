import * as React from "react";
import {
  Alert, Box, Button, Checkbox, CircularProgress, Dialog, DialogActions, DialogContent, DialogTitle, FormControlLabel, Radio, Stack, TextField, Typography,
} from "@mui/material";
import { useMutation, useQuery } from "@tanstack/react-query";

import type { FreeSchedulePostV2, PreassignmentCandidateV2, PreassignmentOfferResultV2 } from "../api/planningV2.types";
import { formatLongDateWithDay } from "../api/planningV2.types";
import { extractErrorV2, getPreassignmentCandidates, offerPreassignment } from "../api/planningV2.api";
import { planningV2Colors } from "../theme/tokens";

/** D-194 (lot 04) — who can take which dates, and why not: everything is said by the server, date by date. */
export function PreassignmentOfferDialog({ post, open, onClose, onOffered }: {
  post: FreeSchedulePostV2; open: boolean; onClose: () => void; onOffered: (result: PreassignmentOfferResultV2) => void;
}) {
  const [search, setSearch] = React.useState("");
  const [person, setPerson] = React.useState<PreassignmentCandidateV2 | null>(null);
  const [excluded, setExcluded] = React.useState<Set<number>>(new Set());
  const [result, setResult] = React.useState<PreassignmentOfferResultV2 | null>(null);
  React.useEffect(() => { if (open) { setSearch(""); setPerson(null); setExcluded(new Set()); setResult(null); } }, [open, post.id]);

  const query = useQuery({
    queryKey: ["planning-v2", "free-posts", post.id, "candidates"],
    queryFn: () => getPreassignmentCandidates(post.id),
    enabled: open, staleTime: 0, gcTime: 0,
  });
  const sending = React.useRef(false);
  const ids = (person?.dates ?? []).filter((d) => d.selectable && !excluded.has(d.occurrenceId)).map((d) => d.occurrenceId);
  const mutation = useMutation({
    mutationFn: () => offerPreassignment(post.id, { instrumentistId: person!.id, occurrenceIds: ids }),
    onSuccess: (res) => { onOffered(res); if (res.skipped.length > 0) setResult(res); else onClose(); },
    onSettled: () => { sending.current = false; },
  });
  const people = (query.data?.candidates ?? []).filter((c) => c.name.toLowerCase().includes(search.trim().toLowerCase()));
  const blocked = (query.data?.dates ?? []).filter((d) => !d.selectable);
  const choose = (c: PreassignmentCandidateV2) => { setPerson(c); setExcluded(new Set()); mutation.reset(); };

  return (
    <Dialog open={open} onClose={mutation.isPending ? undefined : onClose} maxWidth="sm" fullWidth>
      <DialogTitle sx={{ fontSize: 17, fontWeight: 700 }}>Proposer « {post.title} » à une instrumentiste</DialogTitle>
      <DialogContent>
        {query.isLoading ? <Box sx={{ textAlign: "center", py: 3 }}><CircularProgress size={22} /></Box>
          : query.isError ? <Alert severity="error">{extractErrorV2(query.error)}</Alert>
          : result ? (
            <Alert severity="warning">
              {result.offered.length} date{result.offered.length > 1 ? "s" : ""} proposée{result.offered.length > 1 ? "s" : ""}. Non proposées :
              {result.skipped.map((s) => <div key={s.occurrenceId}>{s.date ? formatLongDateWithDay(s.date) : "Date"} : {s.message}</div>)}
            </Alert>
          ) : (
            <Stack spacing={1.5}>
              <Typography sx={{ fontSize: 13 }}>
                La proposition expire après 7 jours, et au plus tard à la date de libération. Elle n'occupe l'instrumentiste qu'une fois acceptée.
              </Typography>
              {mutation.isError && <Alert severity="error">{extractErrorV2(mutation.error)}</Alert>}
              {blocked.length > 0 && (
                <Box component="details" sx={{ fontSize: 12.5, color: planningV2Colors.textSecondary }}>
                  <summary>{blocked.length} date{blocked.length > 1 ? "s" : ""} non proposable{blocked.length > 1 ? "s" : ""}</summary>
                  <Box component="ul" sx={{ m: 0, pl: 2.5 }}>{blocked.map((d) => <li key={d.occurrenceId}>{formatLongDateWithDay(d.date)} : {d.reason}</li>)}</Box>
                </Box>
              )}
              {(query.data?.candidates.length ?? 0) === 0
                ? <Alert severity="info">Aucune date n'est à proposer pour le moment.</Alert>
                : <TextField size="small" label="Rechercher" value={search} onChange={(e) => setSearch(e.target.value)} disabled={mutation.isPending} />}
              <Box sx={{ maxHeight: 380, overflowY: "auto" }}>
                {people.map((c) => {
                  const chosen = person?.id === c.id;
                  const none = c.eligibleCount === 0;
                  return (
                    <Box key={c.id} data-testid={`candidate-${c.id}`} sx={{ borderBottom: `1px solid ${planningV2Colors.divider}`, py: 0.75, opacity: none ? 0.6 : 1 }}>
                      <FormControlLabel
                        control={<Radio size="small" checked={chosen} disabled={none || mutation.isPending} onChange={() => choose(c)} />}
                        label={(
                          <Typography sx={{ fontSize: 13.5 }}>
                            <strong>{c.name}</strong> · {none ? `indisponible : ${[...new Set(c.dates.map((d) => d.reason))].join(", ")}` : `disponible ${c.eligibleCount}/${c.total} date${c.total > 1 ? "s" : ""}`}
                          </Typography>
                        )}
                      />
                      {chosen && (
                        <Stack sx={{ pl: 4 }}>
                          {c.dates.map((d) => (
                            <FormControlLabel
                              key={d.occurrenceId} disabled={!d.selectable || mutation.isPending}
                              control={(
                                <Checkbox
                                  size="small" checked={d.selectable && !excluded.has(d.occurrenceId)}
                                  onChange={(e) => setExcluded((prev) => { const next = new Set(prev); if (e.target.checked) next.delete(d.occurrenceId); else next.add(d.occurrenceId); return next; })}
                                />
                              )}
                              label={<Typography sx={{ fontSize: 13 }}>{formatLongDateWithDay(d.date)}{d.reason ? ` : ${d.reason}` : ""}</Typography>}
                            />
                          ))}
                        </Stack>
                      )}
                    </Box>
                  );
                })}
              </Box>
            </Stack>
          )}
      </DialogContent>
      <DialogActions>
        <Button onClick={onClose} disabled={mutation.isPending} sx={{ textTransform: "none" }}>{result ? "Fermer" : "Annuler"}</Button>
        {!result && (
          <Button
            variant="contained" disableElevation disabled={ids.length === 0 || mutation.isPending} sx={{ textTransform: "none" }}
            onClick={() => { if (!sending.current) { sending.current = true; mutation.mutate(); } }}
          >
            Proposer{ids.length > 0 ? ` ${ids.length} date${ids.length > 1 ? "s" : ""}` : ""}
          </Button>
        )}
      </DialogActions>
    </Dialog>
  );
}

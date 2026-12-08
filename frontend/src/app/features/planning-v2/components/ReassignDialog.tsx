import * as React from "react";
import {
  Alert, Box, Button, CircularProgress, Dialog, IconButton, Stack, TextField, Typography,
} from "@mui/material";
import CloseIcon from "@mui/icons-material/Close";
import CheckIcon from "@mui/icons-material/Check";
import { useQuery } from "@tanstack/react-query";

import type { CandidateEligibility, PlanningAlertV2 } from "../api/planningV2.types";
import { getEligibleInstrumentists, extractErrorV2 } from "../api/planningV2.api";
import { candidateGhostLabel } from "../api/eligibilityReasons";
import { groupCandidatesForPicker } from "../api/candidatePickerGroups";
import { NonAffiliatedToggle } from "./NonAffiliatedToggle";
import { PersonAvatar } from "../../../ui/avatar/PersonAvatar";
import { planningV2Colors, planningV2Radii, planningV2Shadows } from "../theme/tokens";

type View = "list" | "compare";

interface Props {
  open: boolean;
  onClose: () => void;
  alert: PlanningAlertV2 | null;
  onConfirm: (instrumentistId: number, note: string) => void;
  submitting: boolean;
}

export function ReassignDialog({ open, onClose, alert, onConfirm, submitting }: Props) {
  const [selectedId, setSelectedId] = React.useState<number | null>(null);
  const [note, setNote] = React.useState("");
  const [view, setView] = React.useState<View>("list");
  const [showNonAffiliated, setShowNonAffiliated] = React.useState(false);

  React.useEffect(() => {
    if (open) {
      setSelectedId(null);
      setNote("");
      setView("list");
      setShowNonAffiliated(false);
    }
  }, [open, alert?.id]);

  const eligibleQuery = useQuery({
    queryKey: ["planning-v2", "alerts", alert?.id, "eligible-instrumentists"],
    queryFn: () => getEligibleInstrumentists(alert!.id),
    enabled: open && !!alert,
  });

  if (!alert) return null;

  // D-196 — sections and selectability from the server; non-affiliated hidden by default.
  const { sections, nonAffiliatedCount, visible: candidates } = groupCandidatesForPicker(eligibleQuery.data?.candidates ?? [], showNonAffiliated);
  const selected = candidates.find((c) => c.id === selectedId && c.selectable) ?? null;

  function selectCandidate(c: CandidateEligibility) {
    if (!c.selectable) return;
    setSelectedId(c.id);
  }

  return (
    <Dialog
      open={open} onClose={onClose} maxWidth="sm" fullWidth
      slotProps={{ paper: { sx: { borderRadius: planningV2Radii.modal, boxShadow: planningV2Shadows.modal, maxHeight: "88vh" } } }}
    >
      <Box sx={{ px: 2.75, py: 2.25, borderBottom: `1px solid ${planningV2Colors.divider}` }}>
        <Stack direction="row" alignItems="flex-start" justifyContent="space-between" spacing={1.5}>
          <Box>
            <Typography sx={{ fontSize: 16, fontWeight: 700 }}>Réassigner une instrumentiste</Typography>
            <Typography sx={{ fontSize: 12.5, color: planningV2Colors.textSecondary, mt: 0.4 }}>
              {alert.mission.startAt?.slice(0, 10)} · {alert.mission.site?.name ?? "—"}
            </Typography>
          </Box>
          <IconButton onClick={onClose} sx={{ bgcolor: "#F1F4F7", "&:hover": { bgcolor: "#E7EBEF" }, flex: "none" }}>
            <CloseIcon fontSize="small" />
          </IconButton>
        </Stack>
        <Stack direction="row" spacing={0.5} sx={{ mt: 1.75, bgcolor: "#F1F4F7", p: 0.5, borderRadius: planningV2Radii.button, width: "fit-content" }}>
          <ViewTab active={view === "list"} onClick={() => setView("list")} label="Liste classée" />
          <ViewTab active={view === "compare"} onClick={() => setView("compare")} label="Comparer" />
        </Stack>
        <Box sx={{ mt: 1 }}>
          <NonAffiliatedToggle checked={showNonAffiliated} onChange={setShowNonAffiliated} count={nonAffiliatedCount} />
        </Box>
      </Box>

      <Box sx={{ flex: 1, overflowY: "auto", px: 2.75, py: 2, minHeight: 200 }}>
        {eligibleQuery.isLoading ? (
          <Box sx={{ display: "flex", justifyContent: "center", py: 4 }}><CircularProgress size={24} /></Box>
        ) : eligibleQuery.isError ? (
          <Alert severity="error">{extractErrorV2(eligibleQuery.error)}</Alert>
        ) : candidates.length === 0 ? (
          <Alert severity="warning">Aucune instrumentiste éligible trouvée pour ce créneau.</Alert>
        ) : view === "list" ? (
          <Stack spacing={1.1}>
            {sections.map((section) => (
            <Stack key={section.group} spacing={1.1} data-testid={`reassign-section-${section.group}`}>
            <SectionHeader label={section.label} />
            {section.candidates.map((c) => {
              const isSelected = c.id === selectedId && c.selectable;
              const ghostLabel = candidateGhostLabel(c);
              return (
                <Stack
                  key={c.id} direction="row" alignItems="center" spacing={1.75}
                  onClick={() => selectCandidate(c)}
                  aria-disabled={!c.selectable}
                  data-testid={`reassign-candidate-${c.id}`}
                  sx={{
                    p: 1.5, borderRadius: planningV2Radii.card, cursor: c.selectable ? "pointer" : "not-allowed",
                    border: `1.5px solid ${isSelected ? planningV2Colors.brand : planningV2Colors.cardBorder}`,
                    bgcolor: isSelected ? planningV2Colors.selectedBg : "#fff",
                    opacity: c.selectable ? 1 : 0.5,
                  }}
                >
                  <PersonAvatar name={c.name} size="md" />
                  <Box sx={{ flex: 1, minWidth: 0 }}>
                    <Typography sx={{ fontSize: 14, fontWeight: 700, color: planningV2Colors.textTitle }}>{c.name}</Typography>
                    <Typography sx={{ fontSize: 12, color: planningV2Colors.textMuted, mt: 0.3 }}>
                      {c.sites && c.sites.length > 0 ? c.sites.join(", ") : c.email}
                    </Typography>
                  </Box>
                  {ghostLabel && (
                    <Typography sx={{ fontSize: 11, fontWeight: 600, color: planningV2Colors.textMuted, flex: "none" }}>
                      {ghostLabel}
                    </Typography>
                  )}
                  <Box sx={{
                    width: 32, height: 32, borderRadius: "999px", flex: "none", display: "flex", alignItems: "center", justifyContent: "center",
                    border: `2px solid ${isSelected ? planningV2Colors.brand : "#E7EBEF"}`,
                    bgcolor: isSelected ? planningV2Colors.brand : "transparent",
                    color: isSelected ? "#fff" : "transparent",
                  }}>
                    <CheckIcon sx={{ fontSize: 18 }} />
                  </Box>
                </Stack>
              );
            })}
            </Stack>
            ))}
          </Stack>
        ) : (
          <Stack spacing={1.5}>
          {sections.map((section) => (
          <Box key={section.group}>
          <SectionHeader label={section.label} />
          <Box sx={{ display: "grid", gridTemplateColumns: "repeat(3, 1fr)", gap: 1.25, mt: 1 }}>
            {section.candidates.map((c) => {
              const isSelected = c.id === selectedId && c.selectable;
              const ghostLabel = candidateGhostLabel(c);
              return (
                <Box
                  key={c.id} onClick={() => selectCandidate(c)}
                  aria-disabled={!c.selectable}
                  data-testid={`reassign-candidate-compare-${c.id}`}
                  sx={{
                    p: 1.5, borderRadius: planningV2Radii.card, cursor: c.selectable ? "pointer" : "not-allowed", position: "relative",
                    border: `1.5px solid ${isSelected ? planningV2Colors.brand : planningV2Colors.cardBorder}`,
                    bgcolor: isSelected ? planningV2Colors.selectedBg : "#fff",
                    opacity: c.selectable ? 1 : 0.5,
                  }}
                >
                  <Box sx={{ mb: 1.25 }}>
                    <PersonAvatar name={c.name} size="md" />
                  </Box>
                  <Typography sx={{ fontSize: 13.5, fontWeight: 700 }}>{c.name}</Typography>
                  <Typography sx={{ fontSize: 11, color: planningV2Colors.textSecondary, mt: 0.3, mb: 1 }}>
                    {c.sites && c.sites.length > 0 ? c.sites.join(", ") : c.email}
                  </Typography>
                  {ghostLabel && (
                    <Typography sx={{ fontSize: 10.5, fontWeight: 600, color: planningV2Colors.textMuted }}>
                      {ghostLabel}
                    </Typography>
                  )}
                </Box>
              );
            })}
          </Box>
          </Box>
          ))}
          </Stack>
        )}
      </Box>

      <Stack direction="row" alignItems="center" justifyContent="space-between" spacing={1.5}
        sx={{ px: 2.75, py: 2, borderTop: `1px solid ${planningV2Colors.divider}`, bgcolor: "#F8FAFC" }}
      >
        <TextField
          size="small" placeholder="Note (optionnel)" value={note} onChange={(e) => setNote(e.target.value)}
          sx={{ flex: 1, maxWidth: 280, "& .MuiOutlinedInput-root": { borderRadius: planningV2Radii.button, bgcolor: "#fff" } }}
        />
        <Stack direction="row" spacing={1.25}>
          <Button onClick={onClose} sx={{ height: 40, px: 2, borderRadius: planningV2Radii.button, border: "1px solid #DDE2E8", color: planningV2Colors.textStrong, textTransform: "none", fontWeight: 600 }}>
            Annuler
          </Button>
          <Button
            variant="contained" disableElevation disabled={selected === null || submitting}
            onClick={() => selected && onConfirm(selected.id, note)}
            sx={{ height: 40, px: 2.25, borderRadius: planningV2Radii.button, textTransform: "none", fontWeight: 600, bgcolor: planningV2Colors.brand, boxShadow: planningV2Shadows.button, "&:hover": { bgcolor: planningV2Colors.brandHover } }}
          >
            Confirmer la réassignation
          </Button>
        </Stack>
      </Stack>
    </Dialog>
  );
}

function SectionHeader({ label }: { label: string }) {
  return (
    <Typography sx={{ fontSize: 11, fontWeight: 700, letterSpacing: ".04em", textTransform: "uppercase", color: planningV2Colors.textSecondary }}>
      {label}
    </Typography>
  );
}

function ViewTab({ active, onClick, label }: { active: boolean; onClick: () => void; label: string }) {
  return (
    <Box
      component="button" onClick={onClick}
      sx={{
        border: "none", cursor: "pointer", fontFamily: "inherit", fontSize: 12.5, fontWeight: 700,
        px: 1.5, py: 0.75, borderRadius: "7px",
        bgcolor: active ? "#fff" : "transparent", color: active ? planningV2Colors.textTitle : planningV2Colors.textSecondary,
        boxShadow: active ? "0 1px 2px rgba(22,32,43,.08)" : "none",
      }}
    >
      {label}
    </Box>
  );
}

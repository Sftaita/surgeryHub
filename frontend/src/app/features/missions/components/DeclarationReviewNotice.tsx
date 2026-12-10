import { Alert, Box, Typography } from "@mui/material";

import type { MissionDeclarationReview } from "../api/missions.types";
import { eligibilityReasonLabel } from "../../planning-v2/api/eligibilityReasons";

function hhmm(iso: string | null): string {
  if (!iso) return "—";
  return new Date(iso).toLocaleTimeString("fr-FR", { hour: "2-digit", minute: "2-digit", timeZone: "Europe/Brussels" });
}

/**
 * D-196 (B01-3) — shown to the manager before approving an instrumentist-declared mission:
 * what the declaration reveals (conflict with her other missions, absence…), exactly as computed
 * by the server (`declarationReview`). Never blocking — the activity really happened; the
 * manager decides knowingly.
 */
export default function DeclarationReviewNotice({ review }: { review?: MissionDeclarationReview | null }) {
  if (!review || review.reasons.length === 0) return null;

  return (
    <Alert severity="warning" sx={{ mb: 2 }} data-testid="declaration-review-notice">
      <Typography sx={{ fontWeight: 600, fontSize: 14 }}>
        Cette déclaration révèle : {review.reasons.map(eligibilityReasonLabel).join(", ")}.
      </Typography>
      {review.conflicts.length > 0 && (
        <Box component="ul" sx={{ m: 0, mt: 0.5, pl: 2.5 }}>
          {review.conflicts.map((c) => (
            <li key={c.missionId ?? `${c.startAt}-${c.siteName}`}>
              <Typography sx={{ fontSize: 13 }}>
                Mission #{c.missionId ?? "—"} — {c.siteName ?? "site inconnu"}
                {c.surgeonName ? `, ${c.surgeonName}` : ""} ({hhmm(c.startAt)}–{hhmm(c.endAt)})
              </Typography>
            </li>
          ))}
        </Box>
      )}
      <Typography sx={{ fontSize: 13, mt: 0.5 }}>
        L'activité a réellement eu lieu : vous pouvez l'approuver en connaissance de cause.
      </Typography>
    </Alert>
  );
}

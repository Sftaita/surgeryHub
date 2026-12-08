import { FormControlLabel, Switch, Typography } from "@mui/material";

import { SHOW_NON_AFFILIATED_LABEL } from "../api/candidatePickerGroups";
import { planningV2Colors } from "../theme/tokens";

interface Props {
  checked: boolean;
  onChange: (checked: boolean) => void;
  /** How many non-affiliated instrumentists the server listed (the toggle is hidden at 0). */
  count: number;
}

/**
 * D-196 — « Afficher les instrumentistes non affiliés » under a manager picker. The listed
 * ones stay greyed and never selectable (server `selectable: false`).
 */
export function NonAffiliatedToggle({ checked, onChange, count }: Props) {
  if (count === 0) return null;

  return (
    <FormControlLabel
      control={<Switch size="small" checked={checked} onChange={(e) => onChange(e.target.checked)} inputProps={{ "aria-label": SHOW_NON_AFFILIATED_LABEL }} />}
      label={
        <Typography sx={{ fontSize: 12.5, color: planningV2Colors.textSecondary }}>
          {SHOW_NON_AFFILIATED_LABEL} ({count})
        </Typography>
      }
      data-testid="show-non-affiliated-toggle"
      sx={{ ml: 0 }}
    />
  );
}

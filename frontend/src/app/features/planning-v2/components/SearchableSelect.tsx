import * as React from "react";
import { Autocomplete, Box, TextField, Typography } from "@mui/material";
import SearchOutlinedIcon from "@mui/icons-material/SearchOutlined";

import { planningV2Colors, planningV2Radii } from "../theme/tokens";
import { PersonAvatar } from "../../../ui/avatar/PersonAvatar";

export interface SearchableOption {
  id: number;
  label: string;
  sub?: string;
  /** Present (even if null, for "no photo") → renders a PersonAvatar before the label. */
  avatarUrl?: string | null;
  /** Greyed-out styling — e.g. on leave that day, still selectable, just visually deprioritized. */
  muted?: boolean;
  /**
   * D-102 — real ghost: visible for context but not selectable (ABSENT/INACTIVE, or
   * SCHEDULE_CONFLICT under STRICT_ASSIGNMENT). Never computed client-side — mirrors the
   * backend's `selectable` field (see eligibilityReasons.ts / MissionEligibilityService).
   * Implies `muted` visually; unlike `muted` alone, it also blocks the click/keyboard selection.
   */
  disabled?: boolean;
  /** Small informational pill after the label — e.g. "En congé", "Déjà affecté ailleurs". */
  badge?: string;
  /**
   * D-196 — section header of the option (instrumentist pickers: the server's pickerGroup
   * label). When any option has one, the list is shown in sections, in the options' order.
   */
  group?: string;
}

interface Props {
  label: string;
  placeholder?: string;
  options: SearchableOption[];
  value: number | null;
  onChange: (id: number | null) => void;
  icon?: React.ReactNode;
  disabled?: boolean;
  required?: boolean;
  /** D-196 — rendered under the field (e.g. the « non affiliés » toggle). */
  footer?: React.ReactNode;
}

/**
 * D-125 — accent/case-insensitive, word-order-independent matching: every whitespace-
 * separated fragment typed must appear somewhere in the label (or its secondary line,
 * e.g. an email). "sal" / "dec" / "decorte salve" / "Décorte" all find "Salve Decorte".
 * Strictly broader than MUI's default contiguous-substring filter (a single fragment
 * behaves exactly as before), so no existing picker loses a match.
 */
export function normalizeSearchText(value: string): string {
  return value.normalize("NFD").replace(/\p{M}/gu, "").toLowerCase();
}

export function matchesSearch(option: Pick<SearchableOption, "label" | "sub">, query: string): boolean {
  const haystack = normalizeSearchText(`${option.label} ${option.sub ?? ""}`);
  return normalizeSearchText(query).split(/\s+/).filter(Boolean).every((fragment) => haystack.includes(fragment));
}

/**
 * Searchable combobox for chirurgien/site/instrumentiste/récurrence pickers — built on
 * MUI Autocomplete (full keyboard nav + ARIA combobox/listbox already built in) rather
 * than a custom dropdown, per the handoff spec: "Utiliser le Select du DS si extensible".
 * Styled to read as a single rounded trigger rather than a traditional outlined field.
 */
export function SearchableSelect({ label, placeholder, options, value, onChange, icon, disabled, required, footer }: Props) {
  const selected = options.find((o) => o.id === value) ?? null;
  const id = React.useId();
  const grouped = options.some((o) => o.group !== undefined);

  return (
    <Box>
      <Typography
        component="label"
        htmlFor={id}
        sx={{ display: "block", fontSize: 12, fontWeight: 700, color: planningV2Colors.textBody, mb: 1 }}
      >
        {label}
        {!required && (
          <Typography component="span" sx={{ fontWeight: 500, color: planningV2Colors.textSecondary, ml: 0.5 }}>
            · optionnelle
          </Typography>
        )}
      </Typography>
      <Autocomplete
        id={id}
        disabled={disabled}
        options={options}
        value={selected}
        onChange={(_, v) => {
          if (v?.disabled) return;
          onChange(v?.id ?? null);
        }}
        getOptionLabel={(o) => o.label}
        groupBy={grouped ? (o) => o.group ?? "" : undefined}
        filterOptions={(opts, state) => opts.filter((o) => matchesSearch(o, state.inputValue))}
        isOptionEqualToValue={(o, v) => o.id === v.id}
        getOptionDisabled={(o) => !!o.disabled}
        noOptionsText="Aucun résultat"
        renderOption={(props, option) => (
          <Box
            component="li"
            {...props}
            key={option.id}
            aria-disabled={option.disabled || undefined}
            sx={{ display: "flex", alignItems: "center", gap: 1, opacity: option.disabled || option.muted ? 0.5 : 1 }}
          >
            {option.avatarUrl !== undefined && <PersonAvatar name={option.label} photoUrl={option.avatarUrl} size="xs" />}
            <Box sx={{ display: "flex", flexDirection: "column", alignItems: "flex-start", flex: 1, minWidth: 0 }}>
              <Typography sx={{ fontSize: 13.5 }}>{option.label}</Typography>
              {option.sub && (
                <Typography sx={{ fontSize: 11, color: planningV2Colors.textSecondary }}>{option.sub}</Typography>
              )}
            </Box>
            {option.badge && (
              <Typography
                sx={{
                  fontSize: 10, fontWeight: 700, flexShrink: 0, whiteSpace: "nowrap",
                  color: option.disabled ? planningV2Colors.textSecondary : planningV2Colors.warnFg,
                  bgcolor: option.disabled ? "#F1F4F7" : planningV2Colors.warnBg,
                  px: 0.9, py: 0.3, borderRadius: planningV2Radii.pill,
                }}
              >
                {option.badge}
              </Typography>
            )}
          </Box>
        )}
        renderInput={(params) => (
          <TextField
            {...params}
            placeholder={placeholder ?? "Rechercher…"}
            slotProps={{
              input: {
                ...params.InputProps,
                startAdornment: icon ?? <SearchOutlinedIcon sx={{ fontSize: 16, color: planningV2Colors.textSecondary, mr: 0.5 }} />,
              },
            }}
            sx={{
              "& .MuiOutlinedInput-root": {
                borderRadius: planningV2Radii.button,
                background: "#F8FAFC",
                fontSize: 13.5,
                fontWeight: 600,
              },
            }}
          />
        )}
      />
      {footer}
    </Box>
  );
}

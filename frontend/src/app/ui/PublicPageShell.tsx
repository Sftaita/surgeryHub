import * as React from "react";
import { Box, Stack } from "@mui/material";
import { dvh } from "./dvh";

/** Cadre des pages publiques hors connexion : invitation, mot de passe. */
export function PublicPageShell({ children }: { children: React.ReactNode }) {
  return (
    <Box
      sx={{
        ...dvh("minHeight", "100vh"),
        display: "flex",
        alignItems: "center",
        justifyContent: "center",
        p: 2,
        bgcolor: "grey.50",
      }}
    >
      <Box
        sx={{
          width: "100%",
          maxWidth: 540,
          bgcolor: "background.paper",
          border: "1px solid",
          borderColor: "divider",
          borderRadius: 3,
          p: { xs: 2.5, sm: 4 },
        }}
      >
        <Stack spacing={2.5}>{children}</Stack>
      </Box>
    </Box>
  );
}

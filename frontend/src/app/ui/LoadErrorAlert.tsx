import { Alert, Button } from "@mui/material";

/** Loading failed: said as such (never shown as an empty list), with a retry. */
export function LoadErrorAlert({ queries }: { queries: { isError: boolean; refetch: () => unknown }[] }) {
  const failed = queries.filter((q) => q.isError);
  if (failed.length === 0) return null;
  return (
    <Alert severity="error" action={<Button color="inherit" size="small" onClick={() => failed.forEach((q) => void q.refetch())}>Réessayer</Button>}>
      Impossible de charger les données.
    </Alert>
  );
}

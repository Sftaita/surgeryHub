import * as React from "react";
import { Box, Button, Chip, Stack, Typography } from "@mui/material";
import { Link as RouterLink, useSearchParams } from "react-router-dom";
import AutoAwesomeOutlinedIcon from "@mui/icons-material/AutoAwesomeOutlined";
import CalendarViewWeekIcon from "@mui/icons-material/CalendarViewWeek";

import { PlanningV2Tabs, type PlanningV2TabKey } from "../../../features/planning-v2/components/PlanningV2Tabs";
import { SurgeonPostsTab } from "../../../features/planning-v2/tabs/SurgeonPostsTab";
import { GeneratePlanningTab } from "../../../features/planning-v2/tabs/GeneratePlanningTab";
import { PlanningAlertsTab } from "../../../features/planning-v2/tabs/PlanningAlertsTab";
import { AvailableRoomsTab } from "../../../features/planning-v2/tabs/AvailableRoomsTab";
import { PlanningSettingsTab } from "../../../features/planning-v2/tabs/PlanningSettingsTab";
import { useQuery } from "@tanstack/react-query";
import { getAlerts } from "../../../features/planning-v2/api/planningV2.api";
import { HelpButton } from "../../../features/help/HelpButton";
import { useUnsavedChangesGuard } from "../../../ui/useUnsavedChangesGuard";

/**
 * Planning V2 — the official manager planning UI as of the Batch 13 cutover. The
 * "Construire" sidebar entry (Planning > Construire, D-079) and the bare
 * /app/m/planning route both point here now. "Planning publié" (PlanningSchedulePage)
 * was removed from the sidebar in D-079 but stays reachable via the button below, per
 * the reorg brief ("reste accessible depuis Construire"). V1's other pages
 * (PlanningTemplatesPage, PlanningGeneratePage, PlanningVersionsListPage,
 * PlanningVersionDetailPage, SpecialtiesPage) were removed entirely, see D-048 errata.
 */
export default function PlanningV2Page() {
  // D-194 — `?tab=rooms` (notification « Demande d'annulation d'une salle ») opens the tab directly.
  const [searchParams] = useSearchParams();
  const initialTab = searchParams.get("tab");
  const [tab, setTab] = React.useState<PlanningV2TabKey>(
    initialTab === "rooms" || initialTab === "generate" || initialTab === "alerts" || initialTab === "settings" ? initialTab : "posts",
  );

  const [unsavedCount, setUnsavedCount] = React.useState(0);
  const guard = useUnsavedChangesGuard(unsavedCount);

  // Light badge count — open alerts only, just to draw attention to the tab. Failure
  // to load is silent here (the Alertes tab itself shows the real error state).
  const openAlertsQuery = useQuery({
    queryKey: ["planning-v2", "alerts", "badge-count"],
    queryFn: () => getAlerts({ status: "OPEN", limit: 1 }),
    staleTime: 30_000,
  });

  return (
    <Stack spacing={2.5}>
      {guard.dialog}
      <Stack direction="row" alignItems="center" justifyContent="space-between" flexWrap="wrap" gap={1.5}>
        <Stack direction="row" alignItems="center" spacing={1.25} flexWrap="wrap" useFlexGap>
          <Typography variant="h6" fontWeight={700}>Planning</Typography>
          <Chip
            size="small"
            icon={<AutoAwesomeOutlinedIcon fontSize="small" />}
            label="Planning V2 — nouveau module"
            color="primary"
            variant="outlined"
          />
          <HelpButton topicId="planning-v2" />
        </Stack>
        <Button
          component={RouterLink}
          to="/app/m/planning/living"
          size="small"
          variant="outlined"
          startIcon={<CalendarViewWeekIcon />}
        >
          Planning publié
        </Button>
      </Stack>

      <Box sx={{ bgcolor: "background.paper", borderRadius: 2, border: "1px solid", borderColor: "divider" }}>
        <PlanningV2Tabs value={tab} onChange={(next) => next !== tab && guard.confirmLeave(() => setTab(next))} alertBadgeCount={openAlertsQuery.data?.total} />
        <Box sx={{ p: { xs: 2, md: 3 } }}>
          {tab === "posts" && <SurgeonPostsTab />}
          {tab === "generate" && <GeneratePlanningTab onUnsavedChange={setUnsavedCount} />}
          {tab === "alerts" && <PlanningAlertsTab />}
          {tab === "rooms" && <AvailableRoomsTab />}
          {tab === "settings" && <PlanningSettingsTab />}
        </Box>
      </Box>
    </Stack>
  );
}

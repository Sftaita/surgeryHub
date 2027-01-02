import { withPending, withPendingHours, withPendingPresence } from "../../features/encoding/offline/entries";
import { useOffline } from "../../features/encoding/offline/runtime";
import * as React from "react";
import { useNavigate, useParams } from "react-router-dom";
import { useQuery, useQueryClient } from "@tanstack/react-query";
import { Alert, Box, Button, CircularProgress, Stack, Typography } from "@mui/material";
import ArrowBackIcon from "@mui/icons-material/ArrowBack";
import dayjs from "dayjs";
import "dayjs/locale/fr";

import { fetchMissionById, getMissionExecution } from "../../features/missions/api/missions.api";
import type { UserRef } from "../../features/missions/api/missions.types";
import { getEncodingBackTarget } from "../../layouts/scrollRestoration";
import { resolveApiAssetUrl } from "../../api/apiAssetUrl";
import { fetchMissionEncoding } from "../../features/encoding/api/encoding.api";
import { usePendingWrites } from "../../features/encoding/pendingWrites";
import { LeaveEncodingGuard } from "../../features/encoding/components/PendingWritesNotice";
import InterventionsSection from "../../features/encoding/components/InterventionsSection";
import { EncodeHeader } from "../../features/encoding/components/EncodeHeader";
import { MissionReadOnlyCard } from "../../features/encoding/components/MissionReadOnlyCard";
import { WorkedHoursCard } from "../../features/encoding/components/WorkedHoursCard";
import SubmitDialog from "../../features/missions/components/SubmitDialog";
import EditServiceHoursDialog from "../../features/missions/components/EditServiceHoursDialog";
import { fetchPrestation, fetchPrestationEncoding } from "../../features/prestations/api/prestations.api";
import { PrestationPanel } from "../../features/prestations/components/PrestationPanel";
import PrestationHoursDialog from "../../features/prestations/components/PrestationHoursDialog";
import PrestationSubmitDialog from "../../features/prestations/components/PrestationSubmitDialog";
import { SPECIALTIES } from "../../features/planning-manager/api/planning.api";

dayjs.locale("fr");

const GRAY_700 = "#3A4754";
const GRAY_500 = "#727E8C";
const GRAY_150 = "#E7EBEF";

function extractErrorMessage(err: any): string {
  return (
    err?.response?.data?.error?.message ??
    err?.response?.data?.message ??
    err?.response?.data?.detail ??
    err?.message ??
    String(err)
  );
}

function missionTypeLabel(type: string): string {
  return type === "CONSULTATION" ? "Consultation" : "Bloc opératoire";
}

/**
 * Aucune notion de "spécialité principale" n'existe dans le modèle (User.specialties
 * est un tableau plat, sans ordre de priorité ni champ dédié) — on prend donc la
 * première spécialité renvoyée par l'API, jamais une sélection arbitraire. Absence de
 * spécialité => pas de suffixe (jamais "· undefined").
 */
function surgeonSpecialtyLabel(surgeon: UserRef | null | undefined): string | null {
  const value = surgeon?.specialties?.[0];
  if (!value) return null;
  return SPECIALTIES.find((s) => s.value === value)?.label ?? value;
}

export default function MissionEncodingPage() {
  const { id } = useParams<{ id: string }>();
  const navigate = useNavigate();
  const queryClient = useQueryClient();

  const { state: device } = useOffline();
  const unsent = usePendingWrites().length + device.ops.length;
  const [openSubmit, setOpenSubmit] = React.useState(false);
  const [openEditHours, setOpenEditHours] = React.useState(false);
  // Aucun timestamp de sauvegarde n'existe côté backend (MissionEncodingResponse
  // n'en a pas) — reflète la dernière mutation réussie observée sur cet appareil,
  // pas une donnée serveur.
  const [lastSavedAt, setLastSavedAt] = React.useState<Date | null>(null);

  const missionId = Number(id);
  const isValidId = Number.isFinite(missionId) && missionId > 0;

  // Route mémorisée par MobileLayout au moment d'entrer dans l'encodage (voir
  // scrollRestoration.ts) — jamais navigate(-1), imprévisible sur lien profond ou
  // notification (pourrait sortir de l'app ou atterrir sur une entrée d'historique
  // sans rapport). Repli sur /app/i/today si l'écran a été ouvert directement.
  const handleBack = () => navigate(getEncodingBackTarget());

  const {
    data: mission,
    isLoading: isMissionLoading,
    error: missionError,
  } = useQuery({
    queryKey: ["mission", missionId],
    queryFn: () => fetchMissionById(missionId),
    enabled: isValidId,
  });

  const canEncoding =
    mission?.allowedActions?.includes("encoding") ||
    mission?.allowedActions?.includes("edit_encoding");

  // D-146 bis — consultation en lecture seule d'une mission validée / clôturée : mêmes
  // composants, aucune action d'écriture (canEdit / canSubmit / canEditHours restent faux).
  const canView = !canEncoding && (mission?.allowedActions?.includes("view_encoding") ?? false);

  // D-156 — la prestation (calculée par le serveur) décide du mode : 2+ missions
  // simultanées = une présence commune et une soumission commune.
  const { data: prestation, isLoading: isPrestationLoading } = useQuery({
    queryKey: ["prestation", missionId],
    queryFn: () => fetchPrestation(missionId),
    enabled: isValidId && !!mission,
  });
  const isPrestation = (prestation?.size ?? 1) > 1;
  // Complément D-156 — un seul encodage par prestation multi-salles : le serveur désigne la
  // mission qui reçoit les nouvelles interventions (referenceMissionId) et sert toute la
  // prestation en une liste (historique compris, chaque élément sur sa mission d'origine) ;
  // l'instrumentiste ne choisit jamais de salle.
  const encodingMissionId = isPrestation && prestation ? prestation.referenceMissionId : missionId;
  const encodingQueryKey = React.useMemo(
    () => (isPrestation ? ["prestationEncoding", missionId] : ["missionEncoding", missionId]),
    [isPrestation, missionId],
  );

  const canSubmit = isPrestation
    ? prestation?.allowedActions.includes("submit") ?? false
    : mission?.allowedActions?.includes("submit") ?? false;
  const canEditHours = isPrestation
    ? prestation?.allowedActions.includes("edit_presence") ?? false
    : mission?.allowedActions?.includes("edit_hours") ?? false;

  // Même query key que EditServiceHoursDialog.tsx (mutation) et le tiroir mission manager
  // (lecture) — une seule source de vérité pour les heures prestées, jamais un champ
  // dérivé de ["mission", missionId] (voir formatExecutionHours()).
  const { data: serverExecution } = useQuery({
    queryKey: ["mission-execution", missionId],
    queryFn: () => getMissionExecution(missionId),
    enabled: isValidId && !!mission,
  });

  const {
    data: serverEncoding,
    isLoading: isEncodingLoading,
    error: encodingError,
  } = useQuery({
    queryKey: encodingQueryKey,
    queryFn: () => (isPrestation ? fetchPrestationEncoding(missionId) : fetchMissionEncoding(missionId)),
    enabled: isValidId && !!mission && !isPrestationLoading && (!!canEncoding || canView),
  });

  // BL-142 — données du serveur, complétées par ce qui attend encore sur cet appareil.
  const encoding = React.useMemo(() => serverEncoding && withPending(serverEncoding, device), [serverEncoding, device]);
  const execution = withPendingHours(serverExecution, missionId, device);
  const savedAt = Math.max(lastSavedAt?.getTime() ?? 0, device.confirmedAt ?? 0);

  if (!isValidId) return <Typography>Identifiant invalide</Typography>;
  if (isMissionLoading) return <CircularProgress />;

  if (missionError) {
    return (
      <Stack spacing={2}>
        <Button variant="outlined" size="small" startIcon={<ArrowBackIcon />} onClick={handleBack}>
          Retour
        </Button>
        <Typography color="error">{extractErrorMessage(missionError)}</Typography>
      </Stack>
    );
  }

  if (!mission) return <Typography>Mission introuvable</Typography>;

  if (!canEncoding && !canView) {
    return (
      <Stack spacing={2}>
        <Button variant="outlined" size="small" startIcon={<ArrowBackIcon />} onClick={handleBack}>
          Retour
        </Button>
        <Typography color="text.secondary">
          L'encodage n'est pas disponible pour cette mission.
        </Typography>
      </Stack>
    );
  }

  if (isPrestationLoading || isEncodingLoading) return <CircularProgress />;

  if (encodingError) {
    return (
      <Stack spacing={2}>
        <Button variant="outlined" size="small" startIcon={<ArrowBackIcon />} onClick={handleBack}>
          Retour
        </Button>
        <Typography color="error">{extractErrorMessage(encodingError)}</Typography>
      </Stack>
    );
  }

  if (!encoding) return <Typography>Données d'encodage introuvables</Typography>;

  const canEdit =
    encoding?.mission?.allowedActions?.includes("encoding") ||
    encoding?.mission?.allowedActions?.includes("edit_encoding") ||
    false;

  const surgeon = mission.surgeon;
  const specialtyLabel = surgeonSpecialtyLabel(surgeon);
  const surgeonName = surgeon
    ? `Dr. ${[surgeon.firstname, surgeon.lastname].filter(Boolean).join(" ").trim() || surgeon.displayName || surgeon.email}`
    : null;
  const dateLabel = dayjs(mission.startAt).format("dddd D MMMM YYYY").replace(/^\w/, (c) => c.toUpperCase());
  const scheduledLabel = mission.startAt && mission.endAt
    ? `${dayjs(mission.startAt).format("HH[h]mm")} → ${dayjs(mission.endAt).format("HH[h]mm")}`
    : "—";

  return (
    <Box>
      <LeaveEncodingGuard />
      <EncodeHeader
        missionId={mission.id}
        dateLabel={dateLabel}
        typeLabel={missionTypeLabel(mission.type)}
        onBack={handleBack}
        helpTopicId="mission-encoding"
        savedAt={unsent > 0 || savedAt === 0 ? null : new Date(savedAt)}
        title={isPrestation ? "Prestation multi-salles" : undefined}
      />

      <Box
        sx={{
          mt: "-28px", mx: "auto", position: "relative",
          display: "flex", flexDirection: "column", gap: "18px",
          width: "100%", maxWidth: 760, padding: "0 16px 20px",
          "@media (min-width:600px)": { maxWidth: 680, gap: "20px", padding: "0 20px 24px" },
          "@media (min-width:900px)": { maxWidth: 720 },
          "@media (min-width:1280px)": { maxWidth: 760, gap: "22px" },
          "@media (max-height:480px) and (orientation:landscape)": { gap: "14px" },
          // BL-142 — l'avis reste affiché : la fin de page doit pouvoir passer au-dessus.
          ...(device.ops.length > 0 ? { pb: "150px !important" } : {}),
        }}
      >
        <MissionReadOnlyCard
          surgeonName={surgeonName}
          surgeonPhotoUrl={resolveApiAssetUrl(surgeon?.profilePicturePath)}
          specialtyLabel={specialtyLabel}
          siteName={mission.site?.name ?? "—"}
          siteAddress={mission.site?.address ?? null}
          dateLabel={dateLabel}
          // Complément D-156 — prestation : l'horaire de la journée, jamais celui d'une salle.
          scheduledLabel={isPrestation && prestation
            ? `${dayjs(prestation.planned.startAt).format("HH[h]mm")} → ${dayjs(prestation.planned.endAt).format("HH[h]mm")}`
            : scheduledLabel}
        />

        {/* Anomalie écran d'encodage (commit dédié) — EncodingStatusPanel (statut +
            signaux de cohérence informationnels + historique commentaires manager)
            formait un résumé intermédiaire redondant avec le véritable récapitulatif
            affiché par SubmitDialog après "Terminer l'encodage". Côté manager, ces
            signaux et commentaires sont lus dans le tiroir mission (ManagerMissionDrawer). */}

        {/* D-171 — encodage repris et validé par la coordination ; heures restées à déclarer. */}
        {mission?.lastEncodingTakeover && (
          <Alert severity={mission.hoursPendingAfterValidation ? "warning" : "info"} data-testid="encoding-taken-over">
            Votre encodage a été repris et validé par {mission.lastEncodingTakeover.byName ?? "la coordination"} le{" "}
            {dayjs(mission.lastEncodingTakeover.at).locale("fr").format("D MMMM YYYY [à] HH:mm")}. Ce que vous aviez encodé a été conservé.
            {mission.hoursPendingAfterValidation ? " Vos heures prestées restent à déclarer ci-dessous." : ""}
          </Alert>
        )}

        {/* Zone 1 — "TEMPS DE TRAVAIL" (docs/design/Instruction design/Page encodage
            instrumentiste, DOCUMENTATION.md §1/§2) : bac neutre gris, une seule carte,
            aucune touche de vert — le vert n'appartient qu'aux interventions (zone 2). */}
        {isPrestation && prestation ? (
          <PrestationPanel
            prestation={withPendingPresence(prestation, device)}
            canEditHours={canEditHours}
            onEditHours={() => setOpenEditHours(true)}
          />
        ) : (
        <Box
          sx={{
            display: "flex", flexDirection: "column", gap: "14px",
            background: GRAY_150, borderRadius: "16px", padding: "12px 11px 13px",
            "@media (min-width:600px)": { borderRadius: "18px", padding: "13px 13px 14px" },
          }}
        >
          <Box sx={{ display: "flex", alignItems: "center", gap: "9px", padding: "0 3px" }}>
            <Box sx={{ width: 20, height: 20, flexShrink: 0, borderRadius: "6px", background: GRAY_700, color: "#fff", display: "grid", placeItems: "center", fontSize: 11.5, fontWeight: 800 }}>
              1
            </Box>
            <Box sx={{ flex: 1, fontSize: 11.5, fontWeight: 800, letterSpacing: ".1em", textTransform: "uppercase", color: GRAY_700 }}>
              Temps de travail
            </Box>
            <Box sx={{ flexShrink: 0, fontSize: 11.5, fontWeight: 700, color: GRAY_500 }}>1 saisie</Box>
          </Box>
          <WorkedHoursCard execution={execution} canEdit={canEditHours} onOpen={() => setOpenEditHours(true)} />
        </Box>
        )}

        {/* Interventions — entries (EPIC Revue instrumentiste, Lot 3, commit 8) est la
            source de vérité du rendu : liste unifiée interventions réelles + drafts,
            déjà triée par orderIndex. `interventions` (legacy) n'est plus transmis que
            pour l'enrichissement Lot 6 (suggestedMaterials/coherence), jamais pour
            construire la liste elle-même. Zone 2 (bac vert + progression + pied de
            validation) est entièrement rendue par InterventionsSection. */}
        <InterventionsSection
          key={encodingMissionId}
          missionId={encodingMissionId}
          canEdit={canEdit}
          entries={encoding.entries ?? []}
          legacyInterventions={encoding.interventions ?? []}
          catalog={encoding.catalog}
          surgeonId={encoding.mission.surgeonId}
          encodingQueryKey={encodingQueryKey}
          onSaved={() => {
            setLastSavedAt(new Date());
            if (isPrestation) {
              void queryClient.invalidateQueries({ queryKey: ["prestation", missionId] });
              void queryClient.invalidateQueries({ queryKey: ["prestationEncoding", missionId] });
            }
          }}
          canSubmit={canSubmit}
          onValidate={() => setOpenSubmit(true)}
          // Compteurs du serveur : exactement les interventions de la liste affichée.
          progress={encoding.progress}
          prestationSize={isPrestation ? prestation?.size : undefined}
          submitLabel={isPrestation ? "Soumettre la prestation" : undefined}
        />
      </Box>

      {isPrestation && prestation ? (
        <PrestationSubmitDialog
          open={openSubmit}
          anchorMissionId={mission.id}
          prestation={prestation}
          onClose={() => setOpenSubmit(false)}
          onSubmitted={() => {
            setOpenSubmit(false);
            handleBack();
          }}
          helpTopicId="mission-encoding"
        />
      ) : (
      <SubmitDialog
        open={openSubmit}
        mission={mission}
        onClose={() => setOpenSubmit(false)}
        onSubmitted={() => {
          queryClient.invalidateQueries({ queryKey: ["mission", mission.id] });
          queryClient.invalidateQueries({ queryKey: ["missionEncoding", mission.id] });
          queryClient.invalidateQueries({ queryKey: ["missions"] });
          handleBack();
        }}
        helpTopicId="mission-encoding"
        onCompleteHours={canEditHours ? () => { setOpenSubmit(false); setOpenEditHours(true); } : undefined}
      />
      )}

      {isPrestation && prestation && canEditHours && openEditHours && (
        <PrestationHoursDialog
          open={openEditHours}
          onClose={() => setOpenEditHours(false)}
          anchorMissionId={mission.id}
          prestation={prestation}
          onSaved={() => setLastSavedAt(new Date())}
          helpTopicId="mission-encoding"
        />
      )}

      {!isPrestation && canEditHours && openEditHours && (
        <EditServiceHoursDialog
          open={openEditHours}
          onClose={() => setOpenEditHours(false)}
          mission={mission}
          onSaved={() => setLastSavedAt(new Date())}
          helpTopicId="mission-encoding"
        />
      )}
    </Box>
  );
}

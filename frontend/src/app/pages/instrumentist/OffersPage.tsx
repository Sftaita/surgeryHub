import { PreassignmentOffers, useMyPreassignments } from "../../features/preassignments/Preassignments";
import { LoadErrorAlert } from "../../ui/LoadErrorAlert";
import * as React from "react";
import { useQuery, useQueryClient } from "@tanstack/react-query";
import { Box, Button, CircularProgress, Dialog, DialogActions, DialogContent, DialogTitle, Stack, Typography } from "@mui/material";
import { Navigate, useNavigate } from "react-router-dom";

import dayjs from "dayjs";
import "dayjs/locale/fr";

import {
  fetchInstrumentistOffersWithFallback,
  claimMission,
  markOffersSeen,
} from "../../features/missions/api/missions.api";
import type { Mission, MissionType } from "../../features/missions/api/missions.types";
import { removeMyAbsenceDay } from "../../features/self-absences/api/selfAbsences.api";
import { useToast } from "../../ui/toast/useToast";
import { useAuth } from "../../auth/AuthContext";
import { isMobileRole } from "../../auth/roles";
import { requestMissionSync } from "../../features/missions/sync/missionSyncBus";
import { declineMissionOffer } from "../../features/missions/dispatch/missionDispatch.api";
import { formatDeadline } from "../../features/room-takeover/roomTakeoverFormat";
import { DateTile } from "../../ui/mobile/DateTile";
import { StatusPill } from "../../ui/mobile/StatusPill";
import { PersonAvatar } from "../../ui/avatar/PersonAvatar";
import { resolveApiAssetUrl } from "../../api/apiAssetUrl";

dayjs.locale("fr");

const GREEN_50 = "#EFFAF5";
const GREEN_100 = "#DDF4EA";
const GREEN_500 = "#42A882";
const GREEN_600 = "#338F6E";
const GREEN_700 = "#2C7D5F";
const GREEN_800 = "#1F6B4F";
const GREEN_900 = "#144D38";
const GRAY_200 = "#DDE2E8";
const GRAY_400 = "#98A2AE";
const GRAY_600 = "#566270";
const GRAY_800 = "#243240";
const BORDER_SUBTLE = "#E7EBEF";
const SHADOW_XS = "0 1px 2px rgba(22,32,43,.05)";

type FilterKey = "all" | MissionType;

const CHIPS: Array<{ key: FilterKey; label: string }> = [
  { key: "all", label: "Toutes" },
  { key: "BLOCK", label: "Bloc opératoire" },
  { key: "CONSULTATION", label: "Consultation" },
];

function missionTypeLabel(type: MissionType): string {
  return type === "CONSULTATION" ? "Consultation" : "Bloc opératoire";
}

function formatTime(iso?: string): string {
  if (!iso) return "—";
  return dayjs(iso).format("HH[h]mm");
}

function durationLabel(startAt?: string, endAt?: string): string {
  if (!startAt || !endAt) return "";
  const mins = dayjs(endAt).diff(dayjs(startAt), "minute");
  if (mins <= 0) return "";
  const h = Math.floor(mins / 60);
  const m = mins % 60;
  return m > 0 ? `${h}h${String(m).padStart(2, "0")}` : `${h}h00`;
}

function surgeonLabel(mission: Mission): string | null {
  const s = mission.surgeon;
  if (!s) return null;
  const fn = (s.firstname ?? "").trim();
  const ln = (s.lastname ?? "").trim();
  const full = `${fn} ${ln}`.trim();
  if (full) return `Dr. ${full}`;
  return (s as any).displayName?.trim() || null;
}

function extractErrorMessage(err: any): string {
  return (
    err?.response?.data?.error?.message ??
    err?.response?.data?.message ??
    err?.response?.data?.detail ??
    err?.message ??
    String(err)
  );
}

function ClockIcon() {
  return (
    <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke={GREEN_700} strokeWidth="2" strokeLinecap="round" strokeLinejoin="round">
      <circle cx="12" cy="12" r="9" /><path d="M12 7v5l3 2" />
    </svg>
  );
}
function CheckIcon() {
  return (
    <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke={GREEN_700} strokeWidth="2.4" strokeLinecap="round" strokeLinejoin="round">
      <path d="M20 6 9 17l-5-5" />
    </svg>
  );
}

// ─── Offer card ─────────────────────────────────────────────────────────────
function OfferCard({
  mission,
  claimed,
  onClaim,
  onDecline,
  onViewPlanning,
  loading,
  disabled,
}: {
  mission: Mission;
  claimed: boolean;
  onClaim: () => void;
  onDecline: () => void;
  onViewPlanning: () => void;
  loading: boolean;
  disabled: boolean;
}) {
  // D-125 — a request sent to me personally by the manager (backend allowedActions, never
  // inferred): accept (= the existing claim) or decline.
  const isPersonalRequest = !claimed && (mission.allowedActions ?? []).includes("decline_offer");
  // BL-136 — le serveur dit si je peux la prendre ; un congé se lève depuis la fenêtre habituelle.
  const block = claimed ? null : mission.claimBlock;
  const blocked = !!block && !block.resolvable;
  const start = mission.startAt ? dayjs(mission.startAt) : null;
  const surgeon = surgeonLabel(mission);
  const dur = durationLabel(mission.startAt, mission.endAt);

  return (
    <Box sx={{ background: "#fff", border: `1px solid ${BORDER_SUBTLE}`, borderRadius: "18px", padding: "16px", boxShadow: SHADOW_XS, opacity: 1, transition: "opacity 300ms" }}>
      <Stack direction="row" spacing={1.75} alignItems="center">
        <DateTile
          day={start ? start.format("DD") : "—"}
          month={start ? start.format("MMM").replace(".", "").toUpperCase() : ""}
          variant={claimed ? "aVenir" : "proposee"}
          preset="offer"
        />
        <Box sx={{ flex: 1, minWidth: 0 }}>
          <Typography sx={{ fontSize: 16, fontWeight: 800, letterSpacing: "-0.01em", color: GREEN_700 }} noWrap>
            {mission.site?.name ?? "—"}
          </Typography>
          {mission.site?.address && (
            <Typography sx={{ mt: "2px", fontSize: 13, color: GRAY_600 }} noWrap>
              {mission.site.address}
            </Typography>
          )}
        </Box>
        <StatusPill variant={claimed ? "aVenir" : "proposee"} label={claimed ? "Attribuée" : isPersonalRequest ? "Pour vous" : "Proposée"} />
      </Stack>

      <Box sx={{ borderTop: "1px dashed", borderColor: GRAY_200, my: "14px" }} />

      <Stack spacing={1.25}>
        <Stack direction="row" alignItems="center" spacing={1.375}>
          <Box sx={{ width: 34, height: 34, borderRadius: "999px", background: GREEN_50, display: "flex", alignItems: "center", justifyContent: "center", flexShrink: 0 }}>
            <ClockIcon />
          </Box>
          <Typography sx={{ fontSize: 14, fontWeight: 700, color: GRAY_800, fontVariantNumeric: "tabular-nums" }}>
            {formatTime(mission.startAt)} → {formatTime(mission.endAt)}
          </Typography>
          {dur && <Typography sx={{ fontSize: 13, color: GRAY_400, fontVariantNumeric: "tabular-nums" }}>· {dur}</Typography>}
        </Stack>
        {/* D-177 — priorité de reprise de salle : réservée à moi seule jusqu'à l'échéance. */}
        {isPersonalRequest && mission.targetedOffer?.priority && (
          <Typography sx={{ fontSize: 13, fontWeight: 700, color: GREEN_700 }} data-testid="offer-priority-deadline">
            Réservée pour vous jusqu'au {formatDeadline(mission.targetedOffer.expiresAt)} — ensuite proposée aux autres instrumentistes.
          </Typography>
        )}
        {surgeon && (
          <Stack direction="row" alignItems="center" spacing={1.375}>
            <PersonAvatar name={surgeon} photoUrl={resolveApiAssetUrl(mission.surgeon?.profilePicturePath)} size="sm" />
            <Typography sx={{ fontSize: 14, color: "#3A4754" }}>{surgeon}</Typography>
          </Stack>
        )}
        <Stack direction="row" alignItems="center" spacing={1} sx={{ mt: "2px" }}>
          <Box sx={{ display: "inline-flex", alignItems: "center", height: 24, px: "10px", borderRadius: "999px", background: GREEN_100, color: GREEN_800, fontSize: 12, fontWeight: 700 }}>
            {missionTypeLabel(mission.type)}
          </Box>
        </Stack>
      </Stack>

      {block && (
        <Typography data-testid="offer-claim-block" sx={{ mt: "14px", padding: "11px 13px", borderRadius: "11px", background: "#FEF6E7", color: "#8A5A00", fontSize: 13.5, fontWeight: 600 }}>
          {block.message}{blocked ? " Vous ne pouvez pas prendre cette mission." : ""}
        </Typography>
      )}
      {claimed ? (
        <Stack direction="row" alignItems="center" spacing={1.125} sx={{ mt: "14px", padding: "11px 13px", background: GREEN_50, borderRadius: "11px" }}>
          <CheckIcon />
          <Typography sx={{ flex: 1, fontSize: 13.5, fontWeight: 600, color: GREEN_800 }}>Ajoutée à votre planning</Typography>
          <Box
            component="button"
            type="button"
            onClick={onViewPlanning}
            sx={{ border: "none", background: "none", p: 0, fontWeight: 800, color: GREEN_700, fontFamily: "inherit", fontSize: 13.5, cursor: "pointer" }}
          >
            Voir
          </Box>
        </Stack>
      ) : blocked ? null : (
        <Box
          component="button"
          type="button"
          disabled={loading || disabled}
          onClick={onClaim}
          sx={{
            mt: "16px", width: "100%", height: 46, border: "none", borderRadius: "12px",
            background: GREEN_500, color: "#fff", fontFamily: "inherit", fontSize: 14, fontWeight: 700, cursor: "pointer",
            boxShadow: "0 4px 12px rgba(66,168,130,.32)", transition: "background 150ms",
            "&:hover": { background: GREEN_600 }, "&:disabled": { opacity: 0.6, cursor: "default" },
          }}
        >
          {loading ? "…" : isPersonalRequest ? "Accepter la mission" : "Prendre la mission"}
        </Box>
      )}
      {isPersonalRequest && (
        <>
          <Typography sx={{ mt: "10px", fontSize: 12.5, color: GRAY_600, textAlign: "center" }}>
            {/* D-177 — une priorité de reprise de salle n'est pas une demande du manager. */}
            {mission.targetedOffer?.priority
              ? "Reprise de salle : cette mission vous est proposée en priorité, comme instrumentiste habituel(le) de ce créneau."
              : "Le manager vous propose cette mission personnellement."}
          </Typography>
          <Box
            component="button"
            type="button"
            disabled={loading || disabled}
            onClick={onDecline}
            sx={{
              mt: "8px", width: "100%", height: 40, borderRadius: "12px", border: `1px solid ${GRAY_200}`,
              background: "#fff", color: GRAY_800, fontFamily: "inherit", fontSize: 13.5, fontWeight: 700, cursor: "pointer",
              "&:disabled": { opacity: 0.6, cursor: "default" },
            }}
          >
            Refuser
          </Box>
        </>
      )}
    </Box>
  );
}

// ─── Page ────────────────────────────────────────────────────────────────────
export default function OffersPage() {
  const toast = useToast();
  const queryClient = useQueryClient();
  const navigate = useNavigate();
  const { state } = useAuth();

  if (state.status !== "authenticated") return <Navigate to="/login" replace />;
  const role = state.user.role;
  if (!isMobileRole(role) || role !== "INSTRUMENTIST")
    return <Navigate to="/app/m/missions" replace />;

  const [loadingClaimId, setLoadingClaimId] = React.useState<number | null>(null);
  const [filter, setFilter] = React.useState<FilterKey>("all");
  // La mission "prise" quitte immédiatement les résultats de la requête offres
  // (elle n'est plus une offre) — conservée localement pour afficher la
  // confirmation "Ajoutée à votre planning" au lieu de la faire disparaître.
  const [claimedMissions, setClaimedMissions] = React.useState<Mission[]>([]);
  // BUG A (2026-09-09) — le backend expose une cause structurée (jamais parsée depuis le
  // message texte, voir MissionClaimIneligibleException) quand le claim échoue parce que
  // l'instrumentiste est déclaré absent ce jour-là. `date` reste toujours une seule date
  // (celle de la mission) même si l'absence couvre une période plus large.
  const [absenceBlock, setAbsenceBlock] = React.useState<{
    absenceId: number;
    date: string;
    absenceDateStart: string;
    absenceDateEnd: string;
  } | null>(null);
  const [removingAbsence, setRemovingAbsence] = React.useState(false);
  // D-125 — refus d'une demande nominative (confirmation explicite, jamais implicite).
  const [declineTarget, setDeclineTarget] = React.useState<Mission | null>(null);
  const [declining, setDeclining] = React.useState(false);

  const offersQuery = useQuery({
    queryKey: ["missions", "offers"],
    queryFn: () => fetchInstrumentistOffersWithFallback(1, 100),
  });
  const { data, isLoading, isFetching } = offersQuery;
  const preassignmentsQuery = useMyPreassignments();

  // Lot 6 (audit PWA/mobile/admin 2026-07-29) — "la consultation de l'écran Offres
  // remet le badge à zéro après chargement réussi" : une seule fois par montage de
  // cette page (pas à chaque refetch en arrière-plan pendant que l'écran reste ouvert).
  const markedOffersSeenRef = React.useRef(false);
  React.useEffect(() => {
    if (data && !markedOffersSeenRef.current) {
      markedOffersSeenRef.current = true;
      markOffersSeen()
        .then(() => queryClient.invalidateQueries({ queryKey: ["missions", "offers", "unread-count"] }))
        .catch(() => {});
    }
  }, [data, queryClient]);

  const openMissions = data?.items ?? [];
  const allMissions = [...claimedMissions, ...openMissions.filter((m) => !claimedMissions.some((c) => c.id === m.id))];
  const missions = filter === "all" ? allMissions : allMissions.filter((m) => m.type === filter);

  const handleClaim = async (mission: Mission) => {
    if (loadingClaimId !== null) return;
    setLoadingClaimId(mission.id);
    try {
      await claimMission(mission.id);
      setClaimedMissions((prev) => [...prev, mission]);
      toast.success(
        "Mission attribuée.\nMerci de consulter le programme opératoire afin de préparer au mieux cette journée.",
      );
      queryClient.invalidateQueries({ queryKey: ["missions"] });
      requestMissionSync();
    } catch (err: any) {
      const status = err?.response?.status;
      const apiError = err?.response?.data?.error;
      if (status === 409 && apiError?.code === "MISSION_CLAIM_INELIGIBLE" && apiError?.reason === "ABSENT" && apiError?.absenceId) {
        // Jamais de claim automatique ensuite (§16) — on affiche juste l'explication et,
        // sur confirmation explicite, on retire uniquement ce jour de l'absence.
        setAbsenceBlock({
          absenceId: apiError.absenceId,
          date: apiError.date,
          absenceDateStart: apiError.absenceDateStart,
          absenceDateEnd: apiError.absenceDateEnd,
        });
      } else if (status === 409) {
        toast.warning(extractErrorMessage(err));
      } else if (status === 403) {
        toast.warning("Cette offre n'est plus disponible pour vous.");
      } else {
        toast.error(extractErrorMessage(err));
      }
      queryClient.invalidateQueries({ queryKey: ["missions"] });
      requestMissionSync();
    } finally {
      setLoadingClaimId(null);
    }
  };

  const handleDecline = async () => {
    if (!declineTarget) return;
    setDeclining(true);
    try {
      await declineMissionOffer(declineTarget.id);
      toast.success(
        declineTarget.targetedOffer?.priority
          ? "Priorité refusée. La mission est proposée aux autres instrumentistes."
          : "Demande refusée. Le manager est prévenu.",
      );
      setDeclineTarget(null);
      queryClient.invalidateQueries({ queryKey: ["missions"] });
      requestMissionSync();
    } catch (err) {
      toast.error(extractErrorMessage(err));
      queryClient.invalidateQueries({ queryKey: ["missions"] });
    } finally {
      setDeclining(false);
    }
  };

  const handleRemoveAbsenceDay = async () => {
    if (!absenceBlock) return;
    setRemovingAbsence(true);
    try {
      await removeMyAbsenceDay(absenceBlock.absenceId, absenceBlock.date);
      toast.success(
        `Absence retirée pour le ${dayjs(absenceBlock.date).format("D MMMM")}.\nVous pouvez maintenant prendre la mission.`,
      );
      setAbsenceBlock(null);
      // Rafraîchit offres/missions/absences — l'éligibilité doit refléter le retrait
      // immédiatement si l'utilisateur reclique sur "Prendre la mission".
      queryClient.invalidateQueries({ queryKey: ["missions"] });
      queryClient.invalidateQueries({ queryKey: ["absences"] });
      requestMissionSync();
    } catch (err) {
      toast.error(extractErrorMessage(err));
    } finally {
      setRemovingAbsence(false);
    }
  };

  if (isLoading) {
    return (
      <Box sx={{ display: "flex", justifyContent: "center", py: 6 }}>
        <CircularProgress size={28} />
      </Box>
    );
  }

  return (
    <Stack spacing={2}>
      {isFetching && (
        <Box sx={{ display: "flex", justifyContent: "flex-end" }}>
          <CircularProgress size={16} />
        </Box>
      )}

      <Stack direction="row" spacing={1} flexWrap="wrap" useFlexGap>
        {CHIPS.map((c) => {
          const active = filter === c.key;
          return (
            <Box
              key={c.key}
              component="button"
              type="button"
              onClick={() => setFilter(c.key)}
              sx={{
                height: 38, px: "15px", borderRadius: "999px", border: "none", fontFamily: "inherit",
                fontSize: 13.5, fontWeight: 600, cursor: "pointer",
                background: active ? GREEN_900 : "#fff",
                color: active ? "#fff" : GRAY_600,
                boxShadow: active ? `0 0 0 2px #fff, ${SHADOW_XS}` : SHADOW_XS,
              }}
            >
              {c.label}
            </Box>
          );
        })}
      </Stack>

      <LoadErrorAlert queries={[offersQuery, preassignmentsQuery]} />
      <PreassignmentOffers items={preassignmentsQuery.data ?? []} />
      {missions.length === 0 ? offersQuery.isError ? null : (
        <Box sx={{ background: "#fff", border: `1px solid ${BORDER_SUBTLE}`, borderRadius: "18px", p: 4, textAlign: "center" }}>
          <Typography variant="body1" color="text.secondary" fontWeight={600}>
            Aucune offre disponible
          </Typography>
          <Typography variant="caption" color="text.disabled">
            Revenez plus tard pour consulter les nouvelles missions
          </Typography>
        </Box>
      ) : (
        <Stack spacing={1.625}>
          {missions.map((m) => (
            <OfferCard
              key={m.id}
              mission={m}
              claimed={claimedMissions.some((c) => c.id === m.id)}
              onClaim={() => handleClaim(m)}
              onDecline={() => setDeclineTarget(m)}
              onViewPlanning={() => navigate("/app/i/planning")}
              loading={loadingClaimId === m.id}
              disabled={loadingClaimId !== null && loadingClaimId !== m.id}
            />
          ))}
        </Stack>
      )}

      {/* D-125 — refus d'une demande nominative : toujours une confirmation explicite. */}
      <Dialog open={declineTarget !== null} onClose={() => (declining ? undefined : setDeclineTarget(null))} maxWidth="xs" fullWidth>
        <DialogTitle sx={{ fontSize: 16, fontWeight: 700 }}>Refuser cette mission ?</DialogTitle>
        <DialogContent>
          <Typography sx={{ fontSize: 13.5, color: GRAY_600 }}>
            {/* D-177 — refuser une priorité ouvre le pool aussitôt (sans notification manager). */}
            {declineTarget?.targetedOffer?.priority
              ? "Votre priorité prend fin : la mission sera proposée immédiatement aux autres instrumentistes éligibles."
              : "Le manager sera prévenu et pourra la proposer à quelqu'un d'autre."}
          </Typography>
        </DialogContent>
        <DialogActions sx={{ px: 3, pb: 2.5 }}>
          <Button onClick={() => setDeclineTarget(null)} disabled={declining} sx={{ textTransform: "none", fontWeight: 600 }}>
            Annuler
          </Button>
          <Button variant="contained" color="error" onClick={handleDecline} disabled={declining} sx={{ textTransform: "none", fontWeight: 700 }}>
            {declining ? "…" : "Refuser"}
          </Button>
        </DialogActions>
      </Dialog>

      {/* BUG A (2026-09-09) — claim bloqué par une absence. Jamais de retrait automatique :
          l'action reste une confirmation explicite de l'utilisateur (§9, §16). */}
      <Dialog open={absenceBlock !== null} onClose={() => setAbsenceBlock(null)} maxWidth="xs" fullWidth>
        <DialogTitle sx={{ fontSize: 16, fontWeight: 700 }}>Impossible de prendre cette mission</DialogTitle>
        {absenceBlock && (
          <DialogContent>
            <Typography sx={{ fontSize: 13.5, mb: 1.5 }}>
              Vous êtes déclaré(e) absent(e) le {dayjs(absenceBlock.date).format("D MMMM YYYY")}.
            </Typography>
            {absenceBlock.absenceDateStart === absenceBlock.absenceDateEnd ? (
              <Typography sx={{ fontSize: 13.5, color: GRAY_600 }}>
                Retirer cette absence afin de pouvoir prendre cette mission ?
              </Typography>
            ) : (
              <>
                <Typography sx={{ fontSize: 13.5, color: GRAY_600, mb: 1 }}>
                  Vous êtes absent(e) du {dayjs(absenceBlock.absenceDateStart).format("D MMMM")} au{" "}
                  {dayjs(absenceBlock.absenceDateEnd).format("D MMMM YYYY")}.
                </Typography>
                <Typography sx={{ fontSize: 13.5, color: GRAY_600 }}>
                  Voulez-vous retirer uniquement le {dayjs(absenceBlock.date).format("D MMMM")} de cette période ? Les
                  autres jours d&apos;absence resteront inchangés.
                </Typography>
              </>
            )}
          </DialogContent>
        )}
        <DialogActions sx={{ px: 3, pb: 2.5 }}>
          <Button onClick={() => setAbsenceBlock(null)} sx={{ textTransform: "none", fontWeight: 600 }}>
            Annuler
          </Button>
          <Button
            variant="contained"
            disableElevation
            disabled={removingAbsence}
            onClick={handleRemoveAbsenceDay}
            sx={{ textTransform: "none", fontWeight: 700, background: GREEN_500, "&:hover": { background: GREEN_600 } }}
          >
            {removingAbsence
              ? "…"
              : absenceBlock && absenceBlock.absenceDateStart !== absenceBlock.absenceDateEnd
                ? `Retirer uniquement le ${dayjs(absenceBlock.date).format("D MMMM")}`
                : "Retirer l'absence"}
          </Button>
        </DialogActions>
      </Dialog>
    </Stack>
  );
}

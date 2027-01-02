<?php

namespace App\Service;

use App\Entity\Mission;
use App\Entity\User;
use App\Enum\CatalogueRequestKind;
use App\Enum\NotificationType;
use App\Notification\PreassignmentNotifier;
use App\Notification\ReleasedRoomAvailabilityNotifier;

/**
 * Point 4 (audit UX) — cible de navigation structurée pour une notification, calculée
 * côté serveur à partir de champs contrôlés (NotificationType, Mission FK, rôle du
 * destinataire) — jamais reconstruite côté frontend à partir d'un texte libre.
 *
 * Deux familles :
 * - notification rattachée à une Mission précise (`NotificationEvent.mission`, posé par
 *   MissionLifecycleChangedMessageHandler et consorts) → détail mission, route dérivée
 *   du rôle du destinataire ;
 * - notification agrégée (aucune Mission unique — déploiement, alerte planning, pool
 *   OPEN) → écran/contexte le plus pertinent pour ce type, jamais une mission arbitraire.
 *
 * Le chirurgien dispose depuis le Lot 2 du socle mobile partagé (D-095) d'un vrai
 * écran de détail mission (`/app/s/missions/{id}`, MissionDetailContent généralisé)
 * et d'un vrai planning (`/app/s/planning`) — les notifications chirurgien y renvoient
 * désormais directement, plus de repli générique vers `/app/s`.
 */
final class NotificationTargetResolver
{
    public function resolve(
        NotificationType $type,
        ?Mission $mission,
        User $recipient,
        ?int $requestId = null,
        ?CatalogueRequestKind $kind = null,
        ?int $roomSlotId = null,
    ): ?string {
        $roles = $recipient->getRoles();
        $isManager = in_array('ROLE_MANAGER', $roles, true) || in_array('ROLE_ADMIN', $roles, true);
        $isInstrumentist = in_array('ROLE_INSTRUMENTIST', $roles, true);
        $isSurgeon = in_array('ROLE_SURGEON', $roles, true);

        // Follow-up to D-093 — override ahead of the generic mission-based branch below:
        // a new catalogue proposal is actionable from CatalogueRequestsPage
        // (/app/m/catalogue/requests), not from the mission detail screen. The mission
        // FK still exists on the NotificationEvent for context/audit, it's just not
        // where a manager treats the request.
        //
        // Correctif workflow Demandes Catalogue (2026-09-04) — le deep-link porte
        // désormais le couple (kind, requestId) : MaterialItemRequest et
        // InterventionTypeRequest ont des espaces d'ID indépendants et peuvent partager
        // le même id, `requestId` seul serait ambigu côté frontend.
        if ($type === NotificationType::CATALOGUE_REQUEST_CREATED && $isManager) {
            if ($requestId !== null && $kind !== null) {
                return sprintf('/app/m/catalogue/requests?kind=%s&requestId=%d', $kind->value, $requestId);
            }
            return '/app/m/catalogue/requests';
        }

        // D-125 — une demande nominative s'accepte/se refuse depuis l'écran Offres (seul
        // écran exposant ces deux actions), jamais depuis le détail de mission.
        if ($type === NotificationType::MISSION_OFFERED && $isInstrumentist) {
            return '/app/i/offers';
        }

        // Lot 5 (D-099) — même raisonnement : une nouvelle SurgeonMissionRequest se
        // traite sur l'onglet dédié de MissionsListPage, jamais un détail de mission
        // (aucune Mission n'existe encore à ce stade). Un rejet n'a pas de Mission non
        // plus (état terminal, jamais créée) — renvoie sur "Mes demandes" (§11).
        if ($type === NotificationType::SURGEON_MISSION_REQUEST_CREATED && $isManager) {
            return '/app/m/missions/requests';
        }
        if ($type === NotificationType::SURGEON_MISSION_REQUEST_REJECTED && $isSurgeon) {
            return '/app/s/requests';
        }

        // D-124 — le CTA « Prendre la mission » doit mener au mécanisme de claim existant, qui
        // vit sur l'écran Offres (MissionDetailPage n'expose aucun bouton claim) — jamais une
        // route de détail où l'instrumentiste ne pourrait rien faire. La Mission reste liée au
        // NotificationEvent pour le contexte.
        // Centre de notifications — même raisonnement pour une offre du pool rattachée à SA
        // mission (H3) : le détail de mission n'expose pas la prise de mission.
        if (in_array($type, [NotificationType::ROOM_TAKEOVER_MISSION_OFFER, NotificationType::OPEN_MISSION_AVAILABLE], true) && $isInstrumentist) {
            return '/app/i/offers';
        }

        // D-161 — une salle disponible se reprend depuis « Salles disponibles », ouverte sur le
        // créneau annoncé (le serveur y revérifie qu'il est toujours disponible).
        if ($type === NotificationType::ROOM_SLOT_AVAILABLE && $isSurgeon) {
            return ReleasedRoomAvailabilityNotifier::roomsPath($roomSlotId);
        }

        // D-194 (lots 04 et 05) — pre-assignments and new free posts.
        if (in_array($type, [NotificationType::PREASSIGNMENT_OFFERED, NotificationType::PREASSIGNMENT_UPDATED], true) && $isInstrumentist) {
            return PreassignmentNotifier::INSTRUMENTIST_PATH;
        }
        if ($type === NotificationType::PREASSIGNMENT_MANAGER && $isManager) {
            return PreassignmentNotifier::MANAGER_PATH;
        }
        if ($type === NotificationType::FREE_POST_PUBLISHED && $isSurgeon) {
            return PreassignmentNotifier::SURGEON_PATH;
        }

        // D-194 (D-2) — a cancellation request is decided from « Salles disponibles » (managers);
        // the decision leads the surgeon back to his rooms.
        if ($type === NotificationType::ROOM_CANCELLATION_REQUESTED && $isManager) {
            return '/app/m/planning/v2?tab=rooms';
        }
        if ($type === NotificationType::ROOM_CANCELLATION_DECIDED && $isSurgeon) {
            return ReleasedRoomAvailabilityNotifier::roomsPath(null);
        }

        // D-143 — une relance ou un signalement mène directement à l'écran qui permet d'agir :
        // l'encodage pour l'instrumentiste et le chirurgien, le suivi des encodages (tiroir de
        // la mission ouvert) pour le manager.
        if ($mission !== null) {
            if ($type === NotificationType::ENCODING_REMINDER && $isInstrumentist) {
                return sprintf('/app/i/missions/%d/encoding', $mission->getId());
            }
            if ($type === NotificationType::ENCODING_ESCALATION && $isManager) {
                return sprintf('/app/m/billing/encodings?missionId=%d', $mission->getId());
            }
            // D-155 — renvoi en correction d'une activité déclarée sans instrumentiste : son encodage chirurgien.
            if (in_array($type, [NotificationType::ENCODING_SUBMITTED, NotificationType::ENCODING_ANOMALY_RESOLVED, NotificationType::ENCODING_CORRECTION_REQUESTED], true) && $isSurgeon) {
                return sprintf('/app/s/missions/%d/encoding', $mission->getId());
            }
            if (in_array($type, [NotificationType::ENCODING_ANOMALY_INSTRUMENTIST, NotificationType::ENCODING_CORRECTION_REQUESTED, NotificationType::ENCODING_UPDATED_BY_SURGEON, NotificationType::ENCODING_TAKEN_OVER], true) && $isInstrumentist) {
                return sprintf('/app/i/missions/%d/encoding', $mission->getId());
            }
        }

        // H2 (D-127) / D-151 — the instrumentist no longer holds this mission: she opens the
        // minimal "Affectation annulée" view of it (MissionVoter::VIEW_FORMER_ASSIGNMENT), the
        // generic instrumentist route below.

        if ($mission !== null) {
            if ($isManager) {
                return '/app/m/missions/' . $mission->getId();
            }
            if ($isInstrumentist) {
                return '/app/i/missions/' . $mission->getId();
            }
            if ($isSurgeon) {
                return '/app/s/missions/' . $mission->getId();
            }
            return null;
        }

        return match ($type) {
            NotificationType::PLANNING_DEPLOYED_MANAGER => '/app/m/missions',
            NotificationType::PLANNING_DEPLOYED_INSTRUMENTIST => '/app/i/planning',
            NotificationType::PLANNING_DEPLOYED_SURGEON => '/app/s/planning',
            NotificationType::OPEN_MISSION_AVAILABLE => '/app/i/offers',
            NotificationType::PLANNING_ALERT => $isManager ? '/app/m/planning/v2' : null,
            NotificationType::PLANNING_CHANGE_SUMMARY => $isInstrumentist ? '/app/i/planning' : ($isSurgeon ? '/app/s/planning' : null),
            NotificationType::PLANNING_RESENT_MANUAL => $isManager ? '/app/m/missions' : ($isInstrumentist ? '/app/i/planning' : ($isSurgeon ? '/app/s/planning' : null)),
            // Purement informatif ou sans cible connue aujourd'hui — jamais une route
            // devinée. Le frontend traite `null` comme non cliquable.
            default => null,
        };
    }
}

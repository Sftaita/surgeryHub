<?php

namespace App\Enum;

enum AuditEventType: string
{
    case MISSION_DECLARED = 'MISSION_DECLARED';
    case MISSION_DECLARED_APPROVED = 'MISSION_DECLARED_APPROVED';
    case MISSION_DECLARED_REJECTED = 'MISSION_DECLARED_REJECTED';

    // H5b (D-132) — a manager's DRAFT mission work, silent until now: created by hand, edited
    // (structured before → after), instrumentist set / cleared before publication. Nobody is
    // notified (a DRAFT is not communicated — D-127); the mission's history still says who did it.
    case MISSION_CREATED_MANUALLY            = 'MISSION_CREATED_MANUALLY';
    case MISSION_DRAFT_UPDATED               = 'MISSION_DRAFT_UPDATED';
    case MISSION_DRAFT_INSTRUMENTIST_CHANGED = 'MISSION_DRAFT_INSTRUMENTIST_CHANGED';

    // Planning generation & deployment
    case PLANNING_GENERATED              = 'PLANNING_GENERATED';
    case PLANNING_UNASSIGNED_HANDLED     = 'PLANNING_UNASSIGNED_HANDLED';
    case PLANNING_DEPLOYED               = 'PLANNING_DEPLOYED';
    case PLANNING_ARCHIVED               = 'PLANNING_ARCHIVED';
    case MISSION_CREATED_FROM_PLANNING   = 'MISSION_CREATED_FROM_PLANNING';
    case MISSION_OPENED_FROM_PLANNING    = 'MISSION_OPENED_FROM_PLANNING';
    case MISSION_ASSIGNED_FROM_PLANNING  = 'MISSION_ASSIGNED_FROM_PLANNING';

    // Planning V2 alerts (Batch 4) — only written on an actual state change, never on an
    // idempotent no-op repeat of the same transition.
    case PLANNING_ALERT_ACKNOWLEDGED = 'PLANNING_ALERT_ACKNOWLEDGED';
    case PLANNING_ALERT_RESOLVED     = 'PLANNING_ALERT_RESOLVED';
    case PLANNING_ALERT_IGNORED      = 'PLANNING_ALERT_IGNORED';

    // Planning V2 alert actions (Batch 5) — the actual Mission mutation, paired with the
    // alert resolution it always triggers.
    case PLANNING_ALERT_REASSIGNED          = 'PLANNING_ALERT_REASSIGNED';
    case PLANNING_ALERT_OPENED_AS_AVAILABLE = 'PLANNING_ALERT_OPENED_AS_AVAILABLE';

    // Post-deploy living planning transitions (Batch 15A — dispatched in 15B+) ─
    case MISSION_RELEASED_TO_POOL          = 'MISSION_RELEASED_TO_POOL';
    case MISSION_CANCELLED_POST_DEPLOY     = 'MISSION_CANCELLED_POST_DEPLOY';
    case MISSION_REASSIGNED_POST_DEPLOY    = 'MISSION_REASSIGNED_POST_DEPLOY';

    // D-110 (J-14) — a Mission stayed OPEN into the 14-day-before-start window with no
    // escalation yet sent for the current OPEN episode; dispatched by
    // CheckUncoveredEscalationsCommand, at most once per episode (see
    // mission.uncoveredEscalationSentAt).
    case MISSION_UNCOVERED_ESCALATION_SENT = 'MISSION_UNCOVERED_ESCALATION_SENT';
    case MISSION_TIME_CHANGED_POST_DEPLOY  = 'MISSION_TIME_CHANGED_POST_DEPLOY';
    case MISSION_ADDED_POST_DEPLOY         = 'MISSION_ADDED_POST_DEPLOY';
    case MISSION_CLAIMED_FROM_POOL         = 'MISSION_CLAIMED_FROM_POOL';

    // D-125 — the three distinct ways a manager puts a Mission into play (whatever its
    // origin: manual creation, accepted SurgeonMissionRequest, addition after generation),
    // plus the target's refusal of a nominative request. Written by MissionDispatchService /
    // MissionPostDeployService::assignDirectly(); names always snapshotted in the payload.
    //   MISSION_PUBLISHED_TO_POOL        → OPEN, visible to every eligible instrumentist
    //   MISSION_OFFERED_TO_INSTRUMENTIST → OPEN + TARGETED publication, awaits the target's
    //                                      answer (payload requiresAcceptance: true)
    //   MISSION_ASSIGNED_DIRECTLY        → ASSIGNED immediately, agreement obtained outside
    //                                      SurgicalHub (payload requiresAcceptance: false)
    //   MISSION_OFFER_DECLINED           → the target refused; Mission stays OPEN, uncovered
    case MISSION_PUBLISHED_TO_POOL        = 'MISSION_PUBLISHED_TO_POOL';
    case MISSION_OFFERED_TO_INSTRUMENTIST = 'MISSION_OFFERED_TO_INSTRUMENTIST';
    case MISSION_ASSIGNED_DIRECTLY        = 'MISSION_ASSIGNED_DIRECTLY';
    case MISSION_OFFER_DECLINED           = 'MISSION_OFFER_DECLINED';

    // Surgeon absence vs. future Post occurrences, no Mission generated yet (Lot 3, D-103).
    // mission is always null on this event — nothing to link to, that's the whole point.
    case PLANNING_OCCURRENCE_CANCELLED_DUE_TO_SURGEON_ABSENCE = 'PLANNING_OCCURRENCE_CANCELLED_DUE_TO_SURGEON_ABSENCE';

    // Symmetric case: an INSTRUMENTIST absence covers a future Post occurrence with no
    // Mission generated yet. Purely informational — mission is always null, and unlike the
    // surgeon case above this NEVER corresponds to a PlanningOccurrenceException (the
    // occurrence still happens, only the usual instrumentist is unavailable; generation-time
    // safety is Lot 1's revalidation, not a static exception). 'direction' in the payload
    // distinguishes NEWLY_IMPACTED from NO_LONGER_IMPACTED — see
    // InstrumentistAbsenceOccurrenceImpactService.
    case PLANNING_OCCURRENCE_INSTRUMENTIST_ABSENCE_NOTICE = 'PLANNING_OCCURRENCE_INSTRUMENTIST_ABSENCE_NOTICE';

    // Reversal of the two events above, when an absence is deleted/shortened and the
    // reconciliation determines it's safe (D-104, Lot 4). Never written unless the mission/
    // occurrence's most recent state was still exactly the one that absence had produced —
    // see AbsenceImpactReconciliationService.
    case PLANNING_OCCURRENCE_RESTORED_AFTER_ABSENCE               = 'PLANNING_OCCURRENCE_RESTORED_AFTER_ABSENCE';
    case MISSION_RESTORED_AFTER_SURGEON_ABSENCE                   = 'MISSION_RESTORED_AFTER_SURGEON_ABSENCE';
    case MISSION_ASSIGNMENT_RESTORED_AFTER_INSTRUMENTIST_ABSENCE  = 'MISSION_ASSIGNMENT_RESTORED_AFTER_INSTRUMENTIST_ABSENCE';

    // D-151 — surgeon refusal of a voluntary acceptance (ASSIGNED → OPEN, the refused
    // instrumentist can never take this mission back), and the surgeon's request for a
    // manager intervention on the current affectation (no state change).
    case MISSION_ASSIGNMENT_REFUSED_BY_SURGEON = 'MISSION_ASSIGNMENT_REFUSED_BY_SURGEON';
    case MISSION_ASSIGNMENT_REVIEW_REQUESTED   = 'MISSION_ASSIGNMENT_REVIEW_REQUESTED';

    // D-155 — activité réellement exécutée sans instrumentiste : déclarée (OPEN commencée →
    // ENCODING_IN_PROGRESS, par le chirurgien de la mission ou un manager) et, pour une
    // déclaration erronée, annulée par un manager avec motif (→ OPEN).
    case MISSION_EXECUTED_WITHOUT_INSTRUMENTIST_DECLARED = 'MISSION_EXECUTED_WITHOUT_INSTRUMENTIST_DECLARED';
    case MISSION_EXECUTED_WITHOUT_INSTRUMENTIST_CANCELLED = 'MISSION_EXECUTED_WITHOUT_INSTRUMENTIST_CANCELLED';

    // D-152 — surgeon–instrumentist incompatibility created / lifted (mission is null: it
    // concerns a pair of people, never one mission).
    case SURGEON_INSTRUMENTIST_INCOMPATIBILITY_CREATED = 'SURGEON_INSTRUMENTIST_INCOMPATIBILITY_CREATED';
    case SURGEON_INSTRUMENTIST_INCOMPATIBILITY_LIFTED  = 'SURGEON_INSTRUMENTIST_INCOMPATIBILITY_LIFTED';

    // Automated (D-064) — MissionStartDueCommand, ASSIGNED -> IN_PROGRESS on startAt.
    case MISSION_STARTED = 'MISSION_STARTED';

    // Encoding workflow (Lot 7, D-070) — MissionEncodingWorkflowService.
    case MISSION_ENCODING_STARTED   = 'MISSION_ENCODING_STARTED';
    case MISSION_ENCODING_COMPLETED = 'MISSION_ENCODING_COMPLETED';
    case MISSION_ENCODING_REOPENED  = 'MISSION_ENCODING_REOPENED';
    case MISSION_ENCODING_VALIDATED = 'MISSION_ENCODING_VALIDATED';
    case MISSION_ENCODING_REJECTED  = 'MISSION_ENCODING_REJECTED';
    // D-171 — un manager reprend l'encodage non soumis de l'instrumentiste affectée (confirmation
    // explicite) pour le terminer et le valider : instrumentiste, révision lue, heures manquantes.
    case MISSION_ENCODING_TAKEN_OVER = 'MISSION_ENCODING_TAKEN_OVER';

    /**
     * D-120 — Suivi des encodages (cockpit manager). Relance manuelle déclenchée depuis le
     * tiroir de détail, distincte des relances automatiques J+1/J+2/J+4 (D-143,
     * MISSION_ENCODING_AUTO_REMINDER_SENT ci-dessous). Ne mute aucun statut :
     * seule trace qu'un manager a explicitement renvoyé la notification "encodage à
     * finaliser" à l'instrumentiste, et quand.
     */
    case MISSION_ENCODING_MANUAL_REMINDER_SENT = 'MISSION_ENCODING_MANUAL_REMINDER_SENT';

    /**
     * D-136 — rappel manuel des heures réelles manquantes (cockpit Suivi des encodages),
     * distinct de la relance d'encodage ci-dessus. Journalisé au moment de la demande du
     * manager ; l'envoi (Push, repli email) est asynchrone et tracé dans OutboundNotification.
     */
    case MISSION_HOURS_MANUAL_REMINDER_SENT = 'MISSION_HOURS_MANUAL_REMINDER_SENT';

    /**
     * D-143 — relance automatique J+1/J+2/J+4 effectivement envoyée (acteur : compte
     * système). Payload : échéance, situation de l'encodage, canaux utilisés, raison de
     * l'e-mail, nombre de managers alertés (J+4). Le détail par canal reste dans
     * OutboundNotification, l'idempotence dans mission_encoding_reminder.
     */
    case MISSION_ENCODING_AUTO_REMINDER_SENT = 'MISSION_ENCODING_AUTO_REMINDER_SENT';

    // Exécution & Valorisation, Lot 1 — MissionExecutionService. Le réalisé, distinct
    // du planifié (Mission) et de la future valorisation financière (FinancialCalculation).
    case MISSION_EXECUTION_CREATED           = 'MISSION_EXECUTION_CREATED';
    case MISSION_EXECUTION_UPDATED           = 'MISSION_EXECUTION_UPDATED';
    case MISSION_EXECUTION_DURATION_CHANGED  = 'MISSION_EXECUTION_DURATION_CHANGED';
    case MISSION_EXECUTION_DISPUTE_OPENED    = 'MISSION_EXECUTION_DISPUTE_OPENED';
    case MISSION_EXECUTION_DISPUTE_RESOLVED  = 'MISSION_EXECUTION_DISPUTE_RESOLVED';
    case MISSION_EXECUTION_DISPUTE_REJECTED  = 'MISSION_EXECUTION_DISPUTE_REJECTED';

    // D-156 — présence réelle partagée d'une prestation regroupée multi-salles
    // (WorkedPresenceService). Enregistrés sur CHAQUE mission concernée, avec presenceId,
    // révision, avant/après et missions membres : l'historique de chaque mission reste lisible.
    case MISSION_EXECUTION_PRESENCE_DECLARED   = 'MISSION_EXECUTION_PRESENCE_DECLARED';
    case MISSION_EXECUTION_PRESENCE_UPDATED    = 'MISSION_EXECUTION_PRESENCE_UPDATED';
    case MISSION_EXECUTION_PRESENCE_LINKED     = 'MISSION_EXECUTION_PRESENCE_LINKED';
    case MISSION_EXECUTION_PRESENCE_DETACHED   = 'MISSION_EXECUTION_PRESENCE_DETACHED';
    /** Heures propres d'une mission (saisies avant le regroupement) converties explicitement en présence commune ; anciennes valeurs dans le payload. */
    case MISSION_EXECUTION_OWN_HOURS_CONVERTED = 'MISSION_EXECUTION_OWN_HOURS_CONVERTED';

    /** D-156 — libellé de salle facultatif modifié par un manager (avant/après). */
    case MISSION_ROOM_LABEL_CHANGED = 'MISSION_ROOM_LABEL_CHANGED';
    /** D-156 — réaffectation explicitement confirmée d'une mission qui porte déjà des interventions/matériel (restent sur la mission, auteurs conservés). */
    case MISSION_REASSIGNED_WITH_ENCODING_DATA = 'MISSION_REASSIGNED_WITH_ENCODING_DATA';
    /** D-181 — relais d'une mission commencée : enregistré sur la mission d'origine ET sur la mission de relais (payload `role`). */
    case MISSION_RELAYED = 'MISSION_RELAYED';
    /** D-182 — mission existante conservée à la place d'une mission annulée comme doublon (payload `cancelledMissionId`). */
    case MISSION_KEPT_AS_REPLACEMENT = 'MISSION_KEPT_AS_REPLACEMENT';

    // Exécution & Valorisation, Lot 2 (D-072) — historisation des tarifs.
    // PricingRuleVersioningService / InstrumentistRateService. Non rattachés à une
    // Mission — voir AuditService::recordGlobal() (AuditEvent.mission désormais
    // nullable pour ces événements catalogue/tarifaires uniquement).
    case PRICING_RULE_CREATED           = 'PRICING_RULE_CREATED';
    case PRICING_RULE_SCHEDULED         = 'PRICING_RULE_SCHEDULED';
    case PRICING_RULE_REPLACED          = 'PRICING_RULE_REPLACED';
    case PRICING_RULE_FUTURE_UPDATED    = 'PRICING_RULE_FUTURE_UPDATED';
    case PRICING_RULE_FUTURE_CANCELLED  = 'PRICING_RULE_FUTURE_CANCELLED';

    case INSTRUMENTIST_RATE_CREATED           = 'INSTRUMENTIST_RATE_CREATED';
    case INSTRUMENTIST_RATE_SCHEDULED         = 'INSTRUMENTIST_RATE_SCHEDULED';
    case INSTRUMENTIST_RATE_REPLACED          = 'INSTRUMENTIST_RATE_REPLACED';
    case INSTRUMENTIST_RATE_FUTURE_UPDATED    = 'INSTRUMENTIST_RATE_FUTURE_UPDATED';
    case INSTRUMENTIST_RATE_FUTURE_CANCELLED  = 'INSTRUMENTIST_RATE_FUTURE_CANCELLED';
    case INSTRUMENTIST_RATE_EFFECTIVE_DATE_CHANGED = 'INSTRUMENTIST_RATE_EFFECTIVE_DATE_CHANGED';

    // Exécution & Valorisation, Lot 3 (D-073) — FinancialCalculationService. Mission-
    // scopés (contrairement aux événements tarifaires du Lot 2) : AuditService::record()
    // classique, jamais recordGlobal().
    case FINANCIAL_CALCULATION_CREATED       = 'FINANCIAL_CALCULATION_CREATED';
    case FINANCIAL_CALCULATION_RECALCULATED  = 'FINANCIAL_CALCULATION_RECALCULATED';
    case FINANCIAL_CALCULATION_APPROVED      = 'FINANCIAL_CALCULATION_APPROVED';
    case FINANCIAL_CALCULATION_LOCKED        = 'FINANCIAL_CALCULATION_LOCKED';
    case FINANCIAL_CALCULATION_SUPERSEDED    = 'FINANCIAL_CALCULATION_SUPERSEDED';
    case FINANCIAL_CALCULATION_CANCELLED     = 'FINANCIAL_CALCULATION_CANCELLED';
    case FINANCIAL_CALCULATION_FAILED        = 'FINANCIAL_CALCULATION_FAILED';

    // D-186 — export PDF d'une vue « Statistiques financières » (lecture globale, recordGlobal()).
    case FINANCIAL_STATISTICS_EXPORTED       = 'FINANCIAL_STATISTICS_EXPORTED';

    // Exécution & Valorisation, Lot 4 (D-074) — bascule des documents financiers vers
    // les lignes figées de FinancialCalculation. CREATED_FROM_CALCULATION est émis
    // uniquement par la génération d'un brouillon (generateDraft(), D-137 — l'ancien
    // createFromEligibleLines() firme a été supprimé) — le chemin legacy
    // (generate()) n'émettait déjà aucun audit avant ce lot, comportement inchangé.
    // ISSUED est émis sur la transition GENERATED → SENT existante (markSent()), pour
    // les documents legacy ET nouveaux : c'est le vrai point de bascule "engagé vis-à-vis
    // du tiers" dans ce produit, pas la création. Pas d'événements FINANCIAL_LINES_
    // RESERVED/RELEASED séparés : CREATED_FROM_CALCULATION/CANCELLED portent déjà la
    // liste des lignes consommées/libérées dans leur payload (éviter un audit redondant).
    case FIRM_INVOICE_CREATED_FROM_CALCULATION = 'FIRM_INVOICE_CREATED_FROM_CALCULATION';
    case FIRM_INVOICE_ISSUED                   = 'FIRM_INVOICE_ISSUED';
    case FIRM_INVOICE_CANCELLED                = 'FIRM_INVOICE_CANCELLED';

    case INSTRUMENTIST_STATEMENT_CREATED_FROM_CALCULATION = 'INSTRUMENTIST_STATEMENT_CREATED_FROM_CALCULATION';
    case INSTRUMENTIST_STATEMENT_ISSUED                    = 'INSTRUMENTIST_STATEMENT_ISSUED';
    case INSTRUMENTIST_STATEMENT_CANCELLED                 = 'INSTRUMENTIST_STATEMENT_CANCELLED';

    // Exécution & Valorisation, Lot 5 (D-075) — DocumentPaymentService, générique aux
    // deux types de document (Payment.documentType les distingue dans le payload). Pas
    // de DOCUMENT_SENT séparé : la transition GENERATED → SENT réutilise
    // FIRM_INVOICE_ISSUED/INSTRUMENTIST_STATEMENT_ISSUED (Lot 4) — créés pour ce fait
    // précis mais jamais câblés jusqu'ici, câblés dans ce lot (voir issue()) plutôt que
    // de dupliquer un événement pour la même transition.
    case DOCUMENT_PAYMENT_RECORDED  = 'DOCUMENT_PAYMENT_RECORDED';
    case DOCUMENT_PARTIALLY_PAID    = 'DOCUMENT_PARTIALLY_PAID';
    case DOCUMENT_FULLY_PAID        = 'DOCUMENT_FULLY_PAID';

    // Exécution & Valorisation, Lot 6 (D-076) — FinancialCorrectionService, générique
    // aux deux familles de document. FINANCIAL_CORRECTION_ISSUED est distinct de
    // FIRM_INVOICE_ISSUED/INSTRUMENTIST_STATEMENT_ISSUED (Lot 4/5, toujours émis en
    // parallèle sur la transition GENERATED→SENT du document correctif lui-même) :
    // celui-ci porte le contexte propre à la correction (document racine, solde avant/
    // après) — pas un doublon, deux faits liés mais distincts.
    case CREDIT_NOTE_CREATED            = 'CREDIT_NOTE_CREATED';
    case DEBIT_NOTE_CREATED             = 'DEBIT_NOTE_CREATED';
    case FINANCIAL_CORRECTION_ISSUED    = 'FINANCIAL_CORRECTION_ISSUED';
    case REFUND_RECORDED                = 'REFUND_RECORDED';
    case DOCUMENT_NET_BALANCE_CHANGED   = 'DOCUMENT_NET_BALANCE_CHANGED';

    /**
     * EPIC Revue instrumentiste, Lot 3 — MissionInterventionDraftService::
     * createForRequest(). Un seul événement pour toute l'action utilisateur (créer une
     * InterventionTypeRequest ET son MissionInterventionDraft, atomique) — pas de
     * INTERVENTION_TYPE_REQUEST_CREATED distinct : aucune obligation d'audit
     * pré-existante ne portait sur la création d'une InterventionTypeRequest avant ce
     * lot (ni InterventionTypeRequestService ni MaterialItemRequestService — son
     * miroir structurel — n'auditaient leur création), donc rien à préserver en
     * doublon ici. Le payload porte interventionTypeRequestId ET draftId : les deux
     * identifiants sont retrouvables depuis ce seul événement.
     */
    case MISSION_INTERVENTION_DRAFT_CREATED = 'MISSION_INTERVENTION_DRAFT_CREATED';

    /**
     * EPIC Revue instrumentiste, Lot 3, commit 5 — MissionInterventionDraftService::
     * resolve(). Un seul événement pour toute la résolution (création de la
     * MissionIntervention réelle + transition InterventionTypeRequest→RESOLVED +
     * transition MissionInterventionDraft→CONVERTED + repointage de tout le matériel),
     * même principe que MISSION_INTERVENTION_DRAFT_CREATED : une seule action manager,
     * un seul fait à auditer. Le payload porte les deux compteurs de matériel repointé
     * (materialLinesMovedCount/materialItemRequestsMovedCount) pour que l'audit seul
     * suffise à vérifier qu'aucune ligne n'a été oubliée, sans recharger les entités.
     */
    case MISSION_INTERVENTION_DRAFT_RESOLVED = 'MISSION_INTERVENTION_DRAFT_RESOLVED';

    /**
     * EPIC Revue instrumentiste, Lot 3, commit 6 — MissionInterventionDraftService::
     * ignore() avec la stratégie KEEP_AS_HISTORY (par défaut aussi lorsqu'aucun matériel
     * n'est attaché au draft). Le matériel reste attaché au draft, gelé
     * (billingEligibility() = HISTORY_ONLY), en lecture seule (acceptsNewMaterial() =
     * false) — rien n'est repointé, aucune MissionIntervention n'est créée ni référencée.
     */
    case MISSION_INTERVENTION_DRAFT_IGNORED_AS_HISTORY = 'MISSION_INTERVENTION_DRAFT_IGNORED_AS_HISTORY';

    /**
     * EPIC Revue instrumentiste, Lot 3, commit 6 — MissionInterventionDraftService::
     * ignore() avec la stratégie REASSIGN : tout le matériel du draft est repointé vers
     * une MissionIntervention réelle déjà existante de la même mission (bulk UPDATE,
     * même principe que MISSION_INTERVENTION_DRAFT_RESOLVED). Distinct de ce dernier :
     * ici aucune nouvelle MissionIntervention n'est créée et la demande devient IGNORED
     * (pas RESOLVED) — deux faits métier réellement différents, deux événements distincts
     * plutôt qu'un seul type paramétré par un champ "strategy" (revue de conception :
     * un log d'audit doit rester lisible sans avoir à interpréter un payload).
     */
    case MISSION_INTERVENTION_DRAFT_MATERIAL_REASSIGNED = 'MISSION_INTERVENTION_DRAFT_MATERIAL_REASSIGNED';

    /**
     * Task 11 — InterventionTypeMergeService::merge(). Fusion explicite manager d'un
     * doublon de référentiel clinique dans son type canonique. recordGlobal() (pas de
     * Mission associée) — même famille que PRICING_RULE_* ci-dessus.
     */
    case INTERVENTION_TYPE_MERGED = 'INTERVENTION_TYPE_MERGED';

    /**
     * Lot 5 (D-099) — SurgeonMissionRequestService. CREATED : recordGlobal() (aucune
     * Mission n'existe encore). ACCEPTED : record() sur la Mission fraîchement créée
     * (payload porte aussi surgeonMissionRequestId). REJECTED : recordGlobal() (aucune
     * Mission n'existe, ni ne sera créée — état terminal).
     */
    case SURGEON_MISSION_REQUEST_CREATED  = 'SURGEON_MISSION_REQUEST_CREATED';
    case SURGEON_MISSION_REQUEST_ACCEPTED = 'SURGEON_MISSION_REQUEST_ACCEPTED';
    case SURGEON_MISSION_REQUEST_REJECTED = 'SURGEON_MISSION_REQUEST_REJECTED';

    /**
     * Lot 6 (D-100) — EncodingAnomalyReportService. Les deux événements sont toujours
     * rattachés à la Mission concernée (record(), jamais recordGlobal() — contrairement
     * à SurgeonMissionRequest, une Mission existe déjà dans les deux cas). Aucune
     * donnée patient dans le payload.
     */
    case ENCODING_ANOMALY_REPORTED = 'ENCODING_ANOMALY_REPORTED';
    case ENCODING_ANOMALY_RESOLVED = 'ENCODING_ANOMALY_RESOLVED';

    /**
     * Correctif workflow Demandes Catalogue (2026-09-04) — MaterialItemRequestService::
     * ignore(). Jusqu'ici aucune obligation d'audit ne portait sur MaterialItemRequest
     * (ni sa création ni sa résolution/ignore) — voir docblock de
     * MISSION_INTERVENTION_DRAFT_CREATED. Le payload porte reason/comment (tronqué) pour
     * que l'audit seul suffise à retrouver la justification sans recharger l'entité.
     */
    case MATERIAL_ITEM_REQUEST_IGNORED = 'MATERIAL_ITEM_REQUEST_IGNORED';

    /**
     * D-139 — MaterialItemRequestService::resolve(), pendant de
     * MATERIAL_ITEM_REQUEST_IGNORED : la résolution d'une demande matériel n'était jusqu'ici
     * tracée nulle part (contrairement à MISSION_INTERVENTION_DRAFT_RESOLVED côté types
     * d'intervention). Le payload porte l'élément du catalogue associé et la MaterialLine
     * créée.
     */
    case MATERIAL_ITEM_REQUEST_RESOLVED = 'MATERIAL_ITEM_REQUEST_RESOLVED';

    /**
     * BUG A (2026-09-09) — SelfAbsenceController::removeDay(). Mission-independent (uses
     * AuditService::recordGlobal(), not record()) since removing a single day from an
     * absence period has no one Mission to attach to — it may shrink/split/delete the
     * Absence and affect zero, one, or several missions via the existing reaction/
     * reconciliation services, which already have their own audit trail. This event is
     * specifically about the absence-period edit itself: which single date was removed,
     * and what the period looked like immediately before. No patient data in the payload.
     */
    case ABSENCE_DAY_REMOVED = 'ABSENCE_DAY_REMOVED';

    /**
     * D-124 — « Reprendre une salle libérée » (ReleasedOperatingRoomSlot). Aucune donnée
     * patient ; noms toujours snapshotés dans le payload (R-12).
     *
     * - ROOM_SLOT_MADE_AVAILABLE : recordGlobal() à la création d'un créneau libéré
     *   (ReleasedOperatingRoomSlotService) — aucune Mission à rattacher.
     * - ROOM_SLOT_TAKEN_OVER : record() sur la nouvelle Mission du repreneur (en plus du
     *   MISSION_ADDED_POST_DEPLOY que createPostDeploy() écrit déjà) — porte le créneau,
     *   le chirurgien absent, le repreneur, la Mission d'origine et l'instrumentiste
     *   initialement prévue.
     * - ROOM_SLOT_REOPENED : record() sur la Mission du repreneur (après son
     *   MISSION_CANCELLED_POST_DEPLOY) quand la salle redevient disponible — désistement
     *   explicite (`reason: TAKER_RELEASED`) ou absence ultérieure du repreneur
     *   (`reason: TAKER_ABSENT`).
     */
    case ROOM_SLOT_MADE_AVAILABLE = 'ROOM_SLOT_MADE_AVAILABLE';
    case ROOM_SLOT_TAKEN_OVER     = 'ROOM_SLOT_TAKEN_OVER';
    case ROOM_SLOT_REOPENED       = 'ROOM_SLOT_REOPENED';

    /**
     * D-177 — priorité exclusive de 48 heures de l'instrumentiste habituelle sur la mission
     * d'une reprise de salle. Toujours record() sur la Mission de reprise, noms snapshotés.
     *
     * - ROOM_TAKEOVER_PRIORITY_OFFERED : proposition nominative émise (publicationId,
     *   destinataire, offeredAt, expiresAt, missionStartsBeforeExpiry).
     * - ROOM_TAKEOVER_PRIORITY_BYPASSED : aucune priorité, publication directe au pool —
     *   `reason` (RoomTakeoverPoolReason : habituelle introuvable / absente / inéligible).
     * - ROOM_TAKEOVER_PRIORITY_ENDED : fin de la priorité — `endReason` (ACCEPTED, DECLINED,
     *   EXPIRED, RECIPIENT_UNAVAILABLE, LIFTED_BY_MANAGER, SUPERSEDED, MISSION_CLOSED), avec
     *   publicationId, destinataire, offeredAt, expiresAt (et justification / absenceId).
     * - ROOM_SLOT_TAKEOVER_REGULARIZED / _REVERTED : régularisation administrative d'une
     *   reprise antérieure (créneau lié à une Mission existante, sans notification ni
     *   priorité) et son retour arrière — `app:released-rooms:regularize-takeover`.
     */
    case ROOM_TAKEOVER_PRIORITY_OFFERED  = 'ROOM_TAKEOVER_PRIORITY_OFFERED';
    case ROOM_TAKEOVER_PRIORITY_BYPASSED = 'ROOM_TAKEOVER_PRIORITY_BYPASSED';
    case ROOM_TAKEOVER_PRIORITY_ENDED    = 'ROOM_TAKEOVER_PRIORITY_ENDED';
    case ROOM_SLOT_TAKEOVER_REGULARIZED          = 'ROOM_SLOT_TAKEOVER_REGULARIZED';
    case ROOM_SLOT_TAKEOVER_REGULARIZATION_REVERTED = 'ROOM_SLOT_TAKEOVER_REGULARIZATION_REVERTED';

    /**
     * D-194 — exceptions ponctuelles du manager sur une occurrence de poste libre (source FREE_POST
     * de `released_operating_room_slot`), recordGlobal() (aucune Mission : un poste libre n'en crée
     * pas avant réservation). Payload : roomSlotId, freePostId, freePostTitle, occurrenceDate,
     * période, horaires, site, auteur (noms snapshotés, R-12). Jamais sur une occurrence réservée.
     * - ROOM_SLOT_WITHDRAWN   : date retirée (AVAILABLE → WITHDRAWN, MANAGER_EXCEPTION).
     * - ROOM_SLOT_RESTORED    : date rendue (WITHDRAWN → AVAILABLE).
     * - ROOM_SLOT_RESCHEDULED : horaire ponctuel (+ fromStartTime / fromEndTime).
     */
    case ROOM_SLOT_WITHDRAWN    = 'ROOM_SLOT_WITHDRAWN';
    case ROOM_SLOT_RESTORED     = 'ROOM_SLOT_RESTORED';
    case ROOM_SLOT_RESCHEDULED  = 'ROOM_SLOT_RESCHEDULED';

    /**
     * D-194 (Batch 03, D-2) — réservation ferme d'une occurrence de poste libre. record() sur la
     * Mission de la réservation. Payload : snapshot de la salle (roomSlotId, freePostId,
     * freePostTitle, date, horaires, site), requestId, reason, auteur et décideur (noms
     * snapshotés, R-12).
     * - ROOM_SLOT_CANCELLATION_REQUESTED : le chirurgien demande l'annulation (motif obligatoire).
     *   Rien ne change : salle réservée, mission active, affectation inchangée.
     * - ROOM_SLOT_CANCELLATION_REFUSED   : un manager refuse la demande ; la réservation reste.
     * - ROOM_SLOT_RESERVATION_CANCELLED  : un manager accepte la demande, ou annule directement ;
     *   la mission est annulée par MissionPostDeployService::cancel(), la salle est remise à
     *   disposition ou retirée (`reopenRoom`).
     */
    case ROOM_SLOT_CANCELLATION_REQUESTED = 'ROOM_SLOT_CANCELLATION_REQUESTED';
    case ROOM_SLOT_CANCELLATION_REFUSED   = 'ROOM_SLOT_CANCELLATION_REFUSED';
    case ROOM_SLOT_RESERVATION_CANCELLED  = 'ROOM_SLOT_RESERVATION_CANCELLED';

    /**
     * D-194 (lot 04) — une préaffectation a changé : `status` (PENDING, ACCEPTED, REFUSED, ENDED, CONVERTED), `endReason`,
     * `withdrew` (désistement d'une mission réservée), date, poste, instrumentiste, auteur (noms figés, R-12 ; auteur nul = automatique).
     */
    case FREE_POST_PREASSIGNMENT = 'FREE_POST_PREASSIGNMENT';

    // D-147 — journal d'activité manager : regroupement des événements par domaine, pour
    // filtrer le journal. Purement descriptif (aucune règle métier ne s'appuie dessus).
    public const CATEGORY_MISSION         = 'MISSION';
    public const CATEGORY_SURGEON_REQUEST = 'SURGEON_REQUEST';
    public const CATEGORY_PLANNING        = 'PLANNING';
    public const CATEGORY_ENCODING        = 'ENCODING';
    public const CATEGORY_FINANCE         = 'FINANCE';
    public const CATEGORY_CATALOGUE       = 'CATALOGUE';

    public const CATEGORIES = [
        self::CATEGORY_MISSION,
        self::CATEGORY_SURGEON_REQUEST,
        self::CATEGORY_PLANNING,
        self::CATEGORY_ENCODING,
        self::CATEGORY_FINANCE,
        self::CATEGORY_CATALOGUE,
    ];

    public function category(): string
    {
        $v = $this->value;

        return match (true) {
            str_starts_with($v, 'SURGEON_MISSION_REQUEST_') => self::CATEGORY_SURGEON_REQUEST,
            str_starts_with($v, 'PLANNING_'),
            str_starts_with($v, 'ROOM_SLOT_'),
            $this === self::FREE_POST_PREASSIGNMENT,
            str_starts_with($v, 'ROOM_TAKEOVER_')           => self::CATEGORY_PLANNING,
            str_starts_with($v, 'MISSION_DECLARED'),
            str_starts_with($v, 'MISSION_ENCODING_'),
            str_starts_with($v, 'MISSION_EXECUTION_'),
            str_starts_with($v, 'MISSION_INTERVENTION_DRAFT_'),
            str_starts_with($v, 'ENCODING_ANOMALY_'),
            $this === self::MISSION_STARTED,
            $this === self::MISSION_HOURS_MANUAL_REMINDER_SENT => self::CATEGORY_ENCODING,
            str_starts_with($v, 'PRICING_RULE_'),
            str_starts_with($v, 'INSTRUMENTIST_RATE_'),
            str_starts_with($v, 'FINANCIAL_'),
            str_starts_with($v, 'FIRM_INVOICE_'),
            str_starts_with($v, 'INSTRUMENTIST_STATEMENT_'),
            str_starts_with($v, 'DOCUMENT_'),
            str_ends_with($v, '_NOTE_CREATED'),
            $this === self::REFUND_RECORDED                 => self::CATEGORY_FINANCE,
            $this === self::INTERVENTION_TYPE_MERGED,
            $this === self::MATERIAL_ITEM_REQUEST_IGNORED,
            $this === self::MATERIAL_ITEM_REQUEST_RESOLVED  => self::CATEGORY_CATALOGUE,
            default                                         => self::CATEGORY_MISSION,
        };
    }

    /** @return list<self> */
    public static function casesInCategory(string $category): array
    {
        return array_values(array_filter(self::cases(), static fn (self $t) => $t->category() === $category));
    }
}
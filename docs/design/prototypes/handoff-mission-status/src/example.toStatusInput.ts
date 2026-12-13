/**
 * EXEMPLE d'adaptateur — à réécrire avec les vrais champs de l'API.
 * Les noms ci-dessous (mission.status, mission.encoding?.status…) sont des suppositions.
 */
import type { MissionStatusInput, EncodingState } from './types';

export function toStatusInput(mission: any): MissionStatusInput {
  const enc: string | undefined = mission.encoding?.status;
  const encoding: EncodingState =
    enc === 'validated' ? 'validated'
    : enc === 'submitted' ? 'submitted'
    : enc === 'draft' || enc === 'in_progress' ? 'draft'
    : 'none';

  return {
    published: mission.status !== 'draft',
    cancelledAt: mission.status === 'cancelled' ? mission.cancelledAt ?? mission.updatedAt : null,
    hasInstrumentiste: !!mission.instrumentisteId,
    start: mission.startDate,
    end: mission.endDate,
    encoding,
    encodingDraftAt: mission.encoding?.updatedAt ?? null,
    submittedAt: mission.encoding?.submittedAt ?? null,
    locked: !!mission.encoding?.locked,
    lockedAt: mission.encoding?.lockedAt ?? null,
    lockedBy: mission.encoding?.lockedByName ?? null,
  };
}

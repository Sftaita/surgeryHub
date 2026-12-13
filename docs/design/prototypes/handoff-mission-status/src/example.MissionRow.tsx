/** EXEMPLE — seule la cellule statut change dans votre ligne existante. */
import { MissionStatusCell, deriveStatus } from './index';
import { toStatusInput } from './example.toStatusInput';

export function MissionRowStatus({ mission }: { mission: any }) {
  const status = deriveStatus(toStatusInput(mission));
  return <MissionStatusCell status={status} />;
}

/*
 Avant (à supprimer) :
   <StatusChip status={mission.status} />
   {mission.encodingLabel && <EncodingChip ... />}
   {mission.locked && <LockIcon />}
 Après :
   <MissionRowStatus mission={mission} />
*/

import type { MissionStatus } from './types';
import './mission-status.css';

interface Props {
  status: MissionStatus;
}

/** Cellule « Statut » de la liste des missions : une pastille + une ligne grise optionnelle. */
export function MissionStatusCell({ status }: Props) {
  return (
    <div className="mst-cell">
      <span className={'mst-pill mst-pill--' + status.key}>
        <span className="mst-dot" aria-hidden="true" />
        {status.label}
      </span>
      {status.caption ? <span className="mst-caption">{status.caption}</span> : null}
    </div>
  );
}

/**
 * EXEMPLE D'INTÉGRATION — remplace la vue pleine page `MissionDetail` de react-missions-manager.
 * La liste reste TOUJOURS montée ; le tiroir s'ouvre par-dessus.
 */
import React, { useCallback, useState } from 'react';
import { MissionDrawer, MissionDetailData } from './index';
import './mission-drawer.css';

declare function useMissionDetail(id: number | null): MissionDetailData | null; // ← hook API de l'app
declare const MissionsTable: React.FC<{ selectedId: number | null; onOpenMission: (id: number) => void }>;
declare const api: { reopenEncoding(id: number): void; recalculate(id: number): void; approveFinance(id: number): void; cancelMission(id: number): void };

export function MissionsManagerPage() {
  const [openedId, setOpenedId] = useState<number | null>(null);
  const detail = useMissionDetail(openedId);
  const close = useCallback(() => setOpenedId(null), []);

  return (
    <div className="page page--missions">
      {/* …toolbar, onglets… */}
      <MissionsTable selectedId={openedId} onOpenMission={setOpenedId} />
      <MissionDrawer
        mission={openedId != null ? detail : null}
        onClose={close}
        onReopenEncoding={api.reopenEncoding}
        onRecalculate={api.recalculate}
        onApprove={api.approveFinance}
        onCancelMission={api.cancelMission}
      />
    </div>
  );
}

export type MissionStatus = 'proposee' | 'avenir' | 'validee' | 'terminee';

export interface Material { id: string; name: string; ref: string; qty: number; }
export interface Intervention { id: string; name: string; firm: string; repLabel: string; materials: Material[]; }

export interface EncodingStep { label: 'Brouillon' | 'Soumis' | 'Validé'; when: string | null; done: boolean; }

/** Ligne financière telle que renvoyée par l'API — montants TOUJOURS positifs. */
export interface FinanceLine { id: string; code: string; description: string; qtyLabel: string; unitPrice: number; total: number; }
export interface FinanceGroup { beneficiary: 'firme' | 'instrumentiste'; who: string; lines: FinanceLine[]; }
/** 1 = calculé · 2 = approuvé · 3 = verrouillé */
export interface Finance { stage: 1 | 2 | 3; version: string; calculatedAt: string; groups: FinanceGroup[]; }

export interface HistoryEvent { id: string; when: string; what: string; who: string; }

export interface MissionDetailData {
  id: number;
  status: MissionStatus;
  statusLabel: string;
  type: string;
  site: string;
  /** 'DD/MM/YYYY HH:mm' */
  start: string;
  end: string;
  precision: string;
  surgeon: string;
  instrumentiste: string | null;
  /** Heures réellement prestées ('HH:mm'), null si pas encore déclarées. */
  real: { start: string; end: string } | null;
  steps: EncodingStep[];
  interventions: Intervention[];
  finance: Finance | null;
  history: HistoryEvent[];
}

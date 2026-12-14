import React, { useEffect, useRef, useState } from 'react';
import { MissionDetailData, EncodingStep } from './types';
import { compareHours, dayLabel, hh, initials, eur, signOf, signed, signFg, groupTotal, balanceOf } from './format';
import { useFollowScroll } from './useFollowScroll';
import { Icon } from './Icon';

interface Props {
  /** null = tiroir fermé. Le composant garde la dernière mission affichée pendant l'animation de sortie. */
  mission: MissionDetailData | null;
  onClose: () => void;
  onReopenEncoding: (id: number) => void;
  onRecalculate: (id: number) => void;
  onApprove: (id: number) => void;
  onCancelMission: (id: number) => void;
}

/* ---------- Étapes (encodage / calcul) ---------- */
function Steps({ steps }: { steps: { label: string; when: string; done: boolean }[] }) {
  return (
    <div className="mdw-steps">
      {steps.map((s) => (
        <div className="mdw-step" key={s.label}>
          <span className="mdw-step__bar" style={{ background: s.done ? 'var(--green-500)' : 'var(--gray-200)' }} />
          <span className="mdw-step__label" style={{ color: s.done ? 'var(--green-800)' : 'var(--gray-400)' }}>{s.label}</span>
          <span className="mdw-step__when tabular">{s.when}</span>
        </div>
      ))}
    </div>
  );
}

/* ---------- Heures : DÉBUT | DURÉE TOTALE | FIN ---------- */
function HoursCard({ m }: { m: MissionDetailData }) {
  const [, pS] = m.start.split(' ');
  const pE = m.end.split(' ')[1];
  const h = compareHours(pS, pE, m.real);
  const chip = (v: string, bg: string, fg: string, total?: boolean) => (
    <span className={`mdw-tl__val tabular${total ? ' mdw-tl__val--total' : ''}`} style={{ background: bg, color: fg }}>
      {total && <Icon name="clock" size={16} stroke={2.6} />}{v}
    </span>
  );
  return (
    <section className="mdw-card mdw-card--pad">
      <div className="mdw-card__head">
        <span className="mdw-eyebrow">HEURES</span>
        <span className="mdw-gap" style={{ color: h.labelFg }}>{h.label}</span>
        <span className="mdw-summary">{m.precision}</span>
      </div>
      <div className="mdw-tl">
        <div className="mdw-tl__row mdw-tl__row--heads" aria-hidden="true">
          <span className="mdw-tl__label" />
          <div className="mdw-tl__heads"><span>DÉBUT</span><span className="mdw-tl__heads-total">DURÉE TOTALE</span><span>FIN</span></div>
        </div>
        <div className="mdw-tl__row">
          <span className="mdw-tl__label">Planifié</span>
          <div className="mdw-tl__track mdw-tl__track--plan">
            {chip(h.pStart, 'var(--gray-150)', 'var(--gray-700)')}
            {chip(h.pTotal, 'var(--gray-150)', 'var(--gray-700)', true)}
            {chip(h.pEnd, 'var(--gray-150)', 'var(--gray-700)')}
          </div>
        </div>
        <div className="mdw-tl__row">
          <span className="mdw-tl__label">Réel</span>
          {h.started ? (
            <div className="mdw-tl__track">
              {chip(h.rStart.v, h.rStart.bg, h.rStart.fg)}
              {chip(h.rTotal.v, h.rTotal.bg, h.rTotal.fg, true)}
              {chip(h.rEnd.v, h.rEnd.bg, h.rEnd.fg)}
            </div>
          ) : <div className="mdw-tl__empty">Pas encore d’heures déclarées</div>}
        </div>
        <div className="mdw-tl__legend">
          <span><i style={{ background: 'var(--green-500)' }} />conforme au planifié</span>
          <span><i style={{ background: 'var(--amber-500)' }} />début plus tôt · fin plus tard · total plus long</span>
        </div>
      </div>
    </section>
  );
}

/* ---------- Encodage : accordéon exclusif, vertical ---------- */
function EncodingCard({ m, bodyRef }: { m: MissionDetailData; bodyRef: React.RefObject<HTMLDivElement> }) {
  const [openIdx, setOpenIdx] = useState<number>(0);
  const [follow, setFollow] = useState<number | null>(null);
  const followScroll = useFollowScroll(bodyRef);

  useEffect(() => { setOpenIdx(0); setFollow(null); }, [m.id]);
  // Après le commit : suivre la carte ouverte pendant que l'autre se referme.
  useEffect(() => { if (follow != null) followScroll(`[data-iv="${follow}"]`); }, [follow, followScroll]);

  const ivs = m.interventions;
  const refs = ivs.reduce((a, iv) => a + iv.materials.length, 0);
  const units = ivs.reduce((a, iv) => a + iv.materials.reduce((b, x) => b + x.qty, 0), 0);
  const steps = m.steps.map((s: EncodingStep) => ({ label: s.label, when: s.when ?? '—', done: s.done }));

  const toggle = (i: number) => {
    const opening = openIdx !== i;
    setOpenIdx(opening ? i : -1);
    setFollow(opening ? i : null);
  };

  return (
    <section className="mdw-card">
      <div className="mdw-card__head mdw-card__head--bordered">
        <span className="mdw-eyebrow">ENCODAGE</span>
        <span className="mdw-summary tabular">
          {ivs.length ? `${ivs.length} interventions · ${refs} références · ${units} unités` : 'rien d’encodé'}
        </span>
      </div>
      <Steps steps={steps} />
      <div className="mdw-ivs">
        {ivs.map((iv, i) => {
          const open = openIdx === i;
          return (
            <article className={`mdw-iv${open ? ' is-open' : ''}`} data-iv={i} key={iv.id}>
              <button type="button" className="mdw-iv__head" aria-expanded={open} onClick={() => toggle(i)}>
                <span className="mdw-iv__num tabular">{i + 1}</span>
                <span className="mdw-iv__titles">
                  <span className="mdw-iv__name">{iv.name}</span>
                  <span className="mdw-iv__firm">
                    {iv.firm} · {iv.repLabel} · {iv.materials.length ? `${iv.materials.length} référence${iv.materials.length > 1 ? 's' : ''}` : 'aucun matériel'}
                  </span>
                </span>
                <span className="mdw-iv__chev"><Icon name="chevronDown" size={16} stroke={2.4} /></span>
              </button>
              <div className="mdw-iv__panel">
                <div className="mdw-iv__inner">
                  {iv.materials.map((mat) => (
                    <div className="mdw-mat" key={mat.id}>
                      <span className="mdw-mat__text">
                        <span className="mdw-mat__name">{mat.name}</span>
                        <span className="mdw-mat__ref">{mat.ref}</span>
                      </span>
                      <span className="mdw-mat__qty tabular">×{mat.qty}</span>
                    </div>
                  ))}
                  {iv.materials.length === 0 && <p className="mdw-iv__empty">Aucun matériel encodé pour cette intervention.</p>}
                </div>
              </div>
            </article>
          );
        })}
        {ivs.length === 0 && (
          <p className="mdw-none"><Icon name="clock" />
            {m.status === 'terminee' ? 'Mission annulée — aucun encodage attendu.' : 'L’encodage s’ouvrira après la mission pour l’instrumentiste.'}
          </p>
        )}
      </div>
    </section>
  );
}

/* ---------- Calcul financier ---------- */
const FIN_LABEL = ['Calculé — en attente d’approbation', 'Approuvé — à verrouiller', 'Verrouillé'];

function FinanceCard({ m }: { m: MissionDetailData }) {
  const f = m.finance;
  return (
    <section className="mdw-card">
      <div className="mdw-card__head mdw-card__head--bordered">
        <span className="mdw-eyebrow">CALCUL FINANCIER</span>
        <span className="mdw-gap" style={{ color: !f ? 'var(--gray-400)' : f.stage === 3 ? 'var(--green-700)' : 'var(--blue-700)' }}>
          {f ? FIN_LABEL[f.stage - 1] : 'Non calculé'}
        </span>
      </div>
      {!f ? (
        <p className="mdw-fin__none">Le calcul sera disponible après validation de l’encodage.</p>
      ) : (
        <>
          <Steps steps={[
            { label: 'Calculé', when: `${f.version} · ${f.calculatedAt}`, done: f.stage >= 1 },
            { label: 'Approuvé', when: f.stage >= 2 ? 'fait' : 'à faire', done: f.stage >= 2 },
            { label: 'Verrouillé', when: f.stage >= 3 ? 'fait' : 'à faire', done: f.stage >= 3 },
          ]} />
          <div className="mdw-fin">
            {f.groups.map((g) => {
              const s = signOf(g);
              const fg = signFg(s);
              return (
                <div className="mdw-fin__group" key={g.beneficiary + g.who}>
                  <div className="mdw-fin__ghead">
                    <span className="mdw-fin__gtitle">{g.beneficiary === 'firme' ? 'Firme' : 'Instrumentiste'}</span>
                    <span className="mdw-fin__who">{g.who}</span>
                    <span className="mdw-fin__gtotal tabular" style={{ color: fg }}>{signed(groupTotal(g), s)}</span>
                  </div>
                  {g.lines.map((l) => (
                    <div className="mdw-fin__line" key={l.id}>
                      <span className="mdw-fin__desc"><span className="mdw-fin__code">{l.code}</span> {l.description}</span>
                      <span className="mdw-fin__qty tabular">{l.qtyLabel} × {eur(l.unitPrice)}</span>
                      <span className="mdw-fin__total tabular" style={{ color: fg }}>{signed(l.total, s)}</span>
                    </div>
                  ))}
                </div>
              );
            })}
            {(() => {
              const bal = balanceOf(f.groups);
              const neg = bal < 0;
              return (
                <div className="mdw-fin__balance">
                  <span className="mdw-fin__gtitle">Total</span>
                  <span className="mdw-fin__who">firme − instrumentiste</span>
                  <span className="mdw-fin__badge tabular"
                    style={{ background: neg ? 'var(--red-50)' : 'var(--green-50)', color: neg ? 'var(--red-600)' : 'var(--green-800)' }}>
                    {signed(bal, neg ? -1 : 1)}
                  </span>
                </div>
              );
            })()}
          </div>
          <p className="mdw-note"><Icon name="info" />Une fois verrouillé, le calcul est utilisable en facturation firme et en décompte instrumentiste.</p>
        </>
      )}
    </section>
  );
}

/* ---------- Historique : replié par défaut ---------- */
function HistoryCard({ m }: { m: MissionDetailData }) {
  const [open, setOpen] = useState(false);
  useEffect(() => setOpen(false), [m.id]);
  if (!m.history.length) return null;
  return (
    <section className="mdw-card">
      <button type="button" className="mdw-hist__toggle" aria-expanded={open} onClick={() => setOpen((o) => !o)}>
        <span className="mdw-eyebrow">HISTORIQUE</span>
        <span className="mdw-hist__count">{m.history.length} événements</span>
        <span className="mdw-hist__action">{open ? 'Masquer' : 'Voir le détail'}</span>
        <span className={`mdw-hist__chev${open ? ' is-open' : ''}`}><Icon name="chevronDown" size={16} stroke={2.4} /></span>
      </button>
      {open && (
        <div className="mdw-hist__list">
          {m.history.map((ev) => (
            <div className="mdw-hist__row" key={ev.id}>
              <span className="mdw-hist__when tabular">{ev.when}</span>
              <span className="mdw-hist__what">{ev.what} <span className="mdw-hist__who">· {ev.who}</span></span>
            </div>
          ))}
        </div>
      )}
    </section>
  );
}

/* ---------- Tiroir ---------- */
export function MissionDrawer({ mission, onClose, onReopenEncoding, onRecalculate, onApprove, onCancelMission }: Props) {
  const bodyRef = useRef<HTMLDivElement>(null);
  const lastRef = useRef<MissionDetailData | null>(mission);
  if (mission) lastRef.current = mission;
  const m = lastRef.current;
  const open = !!mission;

  useEffect(() => {
    if (!open) return;
    const onKey = (e: KeyboardEvent) => { if (e.key === 'Escape') onClose(); };
    window.addEventListener('keydown', onKey);
    return () => window.removeEventListener('keydown', onKey);
  }, [open, onClose]);

  useEffect(() => { if (bodyRef.current) bodyRef.current.scrollTop = 0; }, [mission?.id]);

  if (!m) return null;
  const [day, pS] = m.start.split(' ');
  const pE = m.end.split(' ')[1];
  const executed = !!m.finance || m.steps.some((s) => s.label === 'Validé' && s.done);

  return (
    <>
      <div className={`mdw-scrim${open ? ' is-open' : ''}`} onClick={onClose} aria-hidden="true" />
      <aside className={`mdw-drawer${open ? ' is-open' : ''}`} aria-label={`Mission ${m.id}`} aria-hidden={!open} role="dialog" aria-modal="true">
        <header className="mdw-head">
          <div className="mdw-head__titles">
            <div className="mdw-head__titleline">
              <h2 className="mdw-head__title">Mission #{m.id}</h2>
              {/* Remplacer par le StatusPill du design system de l'app */}
              <span className={`mdw-pill mdw-pill--${m.status}`}>{m.statusLabel}</span>
            </div>
            <p className="mdw-head__sub">{m.type} · {m.site} · {dayLabel(day)} · {hh(pS)} → {hh(pE)}</p>
          </div>
          <button type="button" className="mdw-iconbtn" onClick={onClose} aria-label="Fermer"><Icon name="close" size={16} stroke={2.6} /></button>
        </header>

        <div className="mdw-people">
          <div className="mdw-person">
            <span className="mdw-avatar mdw-avatar--green">{m.instrumentiste ? initials(m.instrumentiste) : '—'}</span>
            <span><span className="mdw-person__name" style={{ color: m.instrumentiste ? undefined : 'var(--gray-400)' }}>{m.instrumentiste ?? 'Non assignée'}</span><span className="mdw-person__role">Instrumentiste</span></span>
          </div>
          <div className="mdw-person">
            <span className="mdw-avatar">{initials(m.surgeon)}</span>
            <span><span className="mdw-person__name">Dr {m.surgeon}</span><span className="mdw-person__role">Chirurgien</span></span>
          </div>
        </div>

        <div className="mdw-body" ref={bodyRef}>
          <HoursCard m={m} />
          <EncodingCard m={m} bodyRef={bodyRef} />
          <FinanceCard m={m} />
          <HistoryCard m={m} />
        </div>

        <footer className="mdw-foot">
          <div className="mdw-foot__text">
            <span className="mdw-foot__title">{executed ? 'Encodage validé' : m.statusLabel}</span>
            <span className="mdw-foot__sub">
              {executed ? (m.finance ? FIN_LABEL[m.finance.stage - 1] : 'Calcul à générer') : m.instrumentiste ? 'Mission à venir' : 'En attente d’une instrumentiste'}
            </span>
          </div>
          {executed ? (
            <>
              <button type="button" className="mdw-btn mdw-btn--amber" onClick={() => onReopenEncoding(m.id)}><Icon name="reopen" stroke={2.2} />Rouvrir l’encodage</button>
              <button type="button" className="mdw-btn mdw-btn--ghost" onClick={() => onRecalculate(m.id)}><Icon name="retry" stroke={2.2} />Recalculer</button>
              <button type="button" className="mdw-btn mdw-btn--primary" onClick={() => onApprove(m.id)}
                disabled={!m.finance || m.finance.stage !== 1}><Icon name="check" stroke={2.8} />Approuver le calcul</button>
            </>
          ) : m.status !== 'terminee' && (
            <button type="button" className="mdw-btn mdw-btn--danger" onClick={() => onCancelMission(m.id)}>Annuler la mission</button>
          )}
        </footer>
      </aside>
    </>
  );
}

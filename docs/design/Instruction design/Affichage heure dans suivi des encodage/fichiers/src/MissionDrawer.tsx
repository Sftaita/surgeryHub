import React from 'react';
import { MissionRow } from './types';
import { STATE_TONE, initials, compareHours, HourValue } from './tokens';
import { Icon } from './Icon';

interface Props { mission: MissionRow; onClose: () => void; onRelance: () => void; onValidate: () => void; }

const CTA = {
  on:   { label: 'Valider l’encodage', bg: 'var(--green-600)', fg: '#fff' },
  off:  { label: 'Valider l’encodage', bg: 'var(--gray-150)', fg: 'var(--gray-400)' },
  done: { label: 'Encodage validé',    bg: 'var(--green-100)', fg: 'var(--green-800)' },
};

/** Début | durée totale (cellule extensible) | fin. Chaque valeur porte sa propre couleur (voir compareHours). */
function Timeline({ start, total, end, plan }: { start: HourValue; total: HourValue; end: HourValue; plan?: boolean }) {
  const chip = (h: HourValue, strong?: boolean) => (
    <span className={`sec-tl__val tabular${strong ? ' sec-tl__val--total' : ''}`} style={{ background: h.bg, color: h.fg }}>
      {strong && <Icon name="clock" size={13} stroke={2.6} />}{h.v}
    </span>
  );
  return (
    <div className={`sec-tl__track${plan ? ' sec-tl__track--plan' : ''}`}>
      {chip(start)}{chip(total, true)}{chip(end)}
    </div>
  );
}

/**
 * Tiroir de détail (560px). Desktop : la colonne de contenu se rétrécit, la liste reste visible.
 * Mobile : le même composant est rendu en feuille plein écran (classe .sec-drawer--sheet).
 */
export function MissionDrawer({ mission: m, onClose, onRelance, onValidate }: Props) {
  const tone = STATE_TONE[m.state];
  const cta = CTA[m.cta];
  const hc = compareHours(m.planRange, m.realRange);
  const refs = m.interventions.reduce((a, iv) => a + iv.materials.length, 0);
  const units = m.interventions.reduce((a, iv) => a + iv.materials.reduce((b, x) => b + x.qty, 0), 0);

  return (
    <aside className="sec-drawer" aria-label={`Mission ${m.id}`}>
      <header className="sec-drawer__head">
        <div className="sec-drawer__titles">
          <div className="sec-drawer__titleline">
            <h2 className="sec-drawer__title">Mission #{m.id}</h2>
            <span className="sec-pill" style={{ background: tone.bg, color: tone.fg }}>{m.state}</span>
            {m.late && (
              <span className="sec-pill sec-pill--late">
                <Icon name="clock" size={12} stroke={2.6} />{m.gapTone === 'bad' ? m.gap : 'en retard'}
              </span>
            )}
          </div>
          <p className="sec-drawer__sub">{m.site} · {m.date} {m.planRange}</p>
        </div>
        <button type="button" className="sec-iconbtn" onClick={onClose} aria-label="Fermer"><Icon name="close" size={16} stroke={2.6} /></button>
      </header>

      <div className="sec-drawer__people">
        {[{ n: m.nurse, r: 'Instrumentiste', green: true }, { n: m.surgeon, r: 'Chirurgien', green: false }].map((p) => (
          <div className="sec-person" key={p.r}>
            <span className={`sec-avatar${p.green ? ' sec-avatar--green' : ''}`}>{initials(p.n)}</span>
            <span className="sec-person__text">
              <span className="sec-person__name">{p.n}</span>
              <span className="sec-person__role">{p.r}</span>
            </span>
          </div>
        ))}
      </div>

      <div className="sec-drawer__body">
        <section className="sec-card">
          <div className="sec-card__head">
            <span className="sec-eyebrow">HEURES</span>
            <span className="sec-gap" style={{ color: hc.labelFg }}>{hc.label}</span>
          </div>
          <div className="sec-tl">
            <div className="sec-tl__row sec-tl__row--heads" aria-hidden="true">
              <span className="sec-bar__label" />
              <div className="sec-tl__heads"><span>DÉBUT</span><span className="sec-tl__heads-total">DURÉE TOTALE</span><span>FIN</span></div>
            </div>
            <div className="sec-tl__row">
              <span className="sec-bar__label">Planifié</span>
              <Timeline start={hc.pStart} total={hc.pTotal} end={hc.pEnd} plan />
            </div>
            <div className="sec-tl__row">
              <span className="sec-bar__label">Réel</span>
              {hc.started
                ? <Timeline start={hc.rStart!} total={hc.rTotal!} end={hc.rEnd!} />
                : <div className="sec-tl__empty">Pas encore d’heures déclarées</div>}
            </div>
            <div className="sec-tl__legend">
              <span><i style={{ background: 'var(--green-500)' }} />conforme au planifié</span>
              <span><i style={{ background: 'var(--amber-500)' }} />début plus tôt · fin plus tard · total plus long</span>
            </div>
          </div>
          <p className="sec-note"><Icon name="info" size={14} stroke={2.2} />{m.hoursNote}</p>
        </section>

        <section className="sec-card sec-steps">
          {m.steps.map((s) => (
            <div className="sec-step" key={s.label}>
              <span className="sec-step__bar" style={{ background: s.done ? 'var(--green-500)' : 'var(--gray-200)' }} />
              <span className="sec-step__label" style={{ color: s.done ? 'var(--green-800)' : 'var(--gray-400)' }}>{s.label}</span>
              <span className="sec-step__when tabular">{s.when}</span>
            </div>
          ))}
        </section>

        <section className="sec-card sec-ivs">
          <div className="sec-card__head sec-card__head--bordered">
            <span className="sec-eyebrow">INTERVENTIONS & MATÉRIEL</span>
            <span className="sec-summary tabular">
              {m.interventions.length === 0 ? 'rien d’encodé' : `${m.interventions.length} interventions · ${refs} références · ${units} unités`}
            </span>
          </div>
          <div className="sec-ivs__list">
            {m.interventions.map((iv, i) => (
              <article className="sec-iv" key={iv.id}>
                <header className="sec-iv__head">
                  <span className="sec-iv__num tabular">{i + 1}</span>
                  <span className="sec-iv__titles">
                    <span className="sec-iv__name">{iv.name}</span>
                    <span className="sec-iv__firm">{iv.firm}</span>
                  </span>
                  {iv.rep && (
                    <span className="sec-pill sec-pill--rep" title="Délégué présent">
                      <Icon name="rep" size={13} stroke={2.4} />Délégué présent
                    </span>
                  )}
                </header>
                {iv.materials.map((mat) => (
                  <div className="sec-mat" key={mat.id}>
                    <span className="sec-mat__text">
                      <span className="sec-mat__name">{mat.name}</span>
                      <span className="sec-mat__ref">{mat.ref}</span>
                    </span>
                    <span className="sec-mat__qty tabular">×{mat.qty}</span>
                  </div>
                ))}
              </article>
            ))}
            {m.interventions.length === 0 && (
              <p className="sec-empty"><Icon name="alert" size={17} stroke={2.2} />Aucun matériel encodé — l’instrumentiste n’a pas encore ouvert son encodage.</p>
            )}
          </div>
        </section>
      </div>

      <footer className="sec-drawer__foot">
        <div className="sec-drawer__foottext">
          <span className="sec-foot__title">{m.footTitle}</span>
          <span className="sec-foot__sub">{m.footSub}</span>
        </div>
        <button type="button" className="sec-btn sec-btn--ghost" onClick={onRelance}><Icon name="retry" size={15} stroke={2.2} />Relancer</button>
        <button type="button" className="sec-btn sec-btn--cta" onClick={onValidate} disabled={m.cta !== 'on'}
          style={{ background: cta.bg, color: cta.fg }}>
          <Icon name="check" size={16} stroke={2.8} />{cta.label}
        </button>
      </footer>
    </aside>
  );
}

import { useCallback, useEffect, useState } from 'react';
import { http } from '../lib/api/transport';
import { Users } from 'lucide-react';

// Family Introduction stages (2026-12-14): interest -> wali approval ->
// family call -> istikhara & meeting -> decision. Moving forward needs
// both sides: one suggests, the other confirms. Either side may close the
// introduction respectfully; only the person who closed it can reopen.
// Shown inside the conversation so the next family step is never a guess.
export default function FamilyIntroduction({ otherId, otherName }) {
  const [intro, setIntro] = useState(null);
  const [error, setError] = useState('');
  const [busy, setBusy] = useState(false);
  const [confirmDecline, setConfirmDecline] = useState(false);
  const [open, setOpen] = useState(false);

  const load = useCallback(() => {
    if (!otherId) return;
    http.get(`/api/profiles/${encodeURIComponent(otherId)}/family-introduction`)
      .then((d) => setIntro(d.introduction || null))
      .catch(() => setIntro(null)); // not mutual / unavailable: render nothing
  }, [otherId]);

  useEffect(() => { load(); }, [load]);

  if (!intro) return null;

  const act = async (action) => {
    setBusy(true);
    setError('');
    try {
      const d = await http.post(
        `/api/profiles/${encodeURIComponent(otherId)}/family-introduction`,
        { action }
      );
      setIntro(d.introduction || null);
      setConfirmDecline(false);
    } catch (e) {
      setError(e.message || 'That did not save. Please try again.');
      load();
    } finally {
      setBusy(false);
    }
  };

  const firstName = String(otherName || 'them').split(' ')[0];
  const stageIndex = intro.stages.findIndex((s) => s.key === intro.stage);

  const statusLine = intro.status === 'completed'
    ? 'You both confirmed your decision to proceed. May Allah bless your nikah journey.'
    : intro.status === 'declined'
      ? (intro.declinedByMe
        ? 'You closed this introduction. You can reopen it if you change your mind.'
        : 'This introduction has been closed respectfully. No reason is owed.')
      : intro.waitingOnMe
        ? `${firstName} suggested moving to: ${intro.pendingStageLabel}. Confirm only when you and your family are ready.`
        : intro.pendingByMe
          ? `You suggested: ${intro.pendingStageLabel}. It is with ${firstName} and their family now — no rush.`
          : `You are at: ${intro.stageLabel}. When both families are ready, suggest the next step.`;

  return (
    <div className="px-4 py-3 flex-shrink-0" style={{ borderBottom: '1px solid var(--color-border)', background: 'var(--color-surface)' }}>
      <button
        type="button"
        onClick={() => setOpen((v) => !v)}
        aria-expanded={open}
        className="w-full flex items-center gap-2 text-left"
      >
        <Users className="w-4 h-4 flex-shrink-0" style={{ color: 'var(--color-primary)' }} />
        <span className="flex-1 min-w-0">
          <span className="block text-sm font-semibold text-ink">Family introduction · {intro.stageLabel}</span>
          <span className="block text-xs text-muted truncate">{statusLine}</span>
        </span>
        <span className="text-xs font-semibold" style={{ color: 'var(--color-primary)' }}>{open ? 'Hide' : 'View'}</span>
      </button>

      {open && (
        <div className="mt-3 space-y-3">
          <ol className="flex flex-wrap gap-1.5" aria-label="Introduction stages">
            {intro.stages.map((s, i) => {
              const done = intro.status === 'completed' || i < stageIndex;
              const current = i === stageIndex && intro.status !== 'completed';
              return (
                <li
                  key={s.key}
                  aria-current={current ? 'step' : undefined}
                  className="text-[11px] font-semibold px-2 py-1 rounded-full"
                  style={{
                    background: done || current ? 'var(--color-primary-subtle)' : 'var(--color-canvas)',
                    color: done || current ? 'var(--color-primary)' : 'var(--color-ink-tertiary)',
                    border: `1px solid ${current ? 'var(--color-primary)' : 'var(--color-border)'}`,
                  }}
                >
                  {done ? '✓ ' : ''}{s.label}
                </li>
              );
            })}
          </ol>

          {error && <p className="text-xs" role="alert" style={{ color: 'var(--color-danger)' }}>{error}</p>}

          {intro.status === 'active' && !confirmDecline && (
            <div className="flex flex-wrap gap-2">
              {intro.waitingOnMe ? (
                <button type="button" disabled={busy} onClick={() => act('advance')}
                  className="button primary px-4 py-2 text-sm font-semibold">
                  Confirm: {intro.pendingStageLabel}
                </button>
              ) : !intro.pendingByMe && intro.nextStageLabel ? (
                <button type="button" disabled={busy} onClick={() => act('advance')}
                  className="button primary px-4 py-2 text-sm font-semibold">
                  Suggest next step: {intro.nextStageLabel}
                </button>
              ) : null}
              <button type="button" disabled={busy} onClick={() => setConfirmDecline(true)}
                className="button px-4 py-2 text-sm font-semibold"
                style={{ background: 'var(--color-elevated)', border: '1px solid var(--color-border)' }}>
                Close respectfully
              </button>
            </div>
          )}

          {intro.status === 'active' && confirmDecline && (
            <div className="rounded-xl p-3" style={{ background: 'var(--color-canvas)', border: '1px solid var(--color-border)' }}>
              <p className="text-sm text-ink mb-1">Close this introduction?</p>
              <p className="text-xs text-muted mb-3">
                {firstName} will be told the introduction has closed — no reason is asked for or shown.
                Only you can reopen it later.
              </p>
              <div className="flex gap-2">
                <button type="button" disabled={busy} onClick={() => act('decline')}
                  className="button px-4 py-2 text-sm font-semibold"
                  style={{ background: 'var(--color-danger)', color: '#fff' }}>
                  Yes, close it
                </button>
                <button type="button" disabled={busy} onClick={() => setConfirmDecline(false)}
                  className="button px-4 py-2 text-sm font-semibold"
                  style={{ background: 'var(--color-elevated)', border: '1px solid var(--color-border)' }}>
                  Keep it open
                </button>
              </div>
            </div>
          )}

          {intro.status === 'declined' && intro.declinedByMe && (
            <button type="button" disabled={busy} onClick={() => act('reopen')}
              className="button primary px-4 py-2 text-sm font-semibold">
              Reopen this introduction
            </button>
          )}

          <p className="text-[11px] text-muted">
            Your wali can follow these stages from the family view link in Settings. Messages stay
            between you two — stages only move when you both tap.
          </p>
        </div>
      )}
    </div>
  );
}

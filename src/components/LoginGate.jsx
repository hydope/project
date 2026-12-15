import { useEffect } from 'react';
import { createPortal } from 'react-dom';
import { Link } from 'react-router-dom';
import { Lock } from 'lucide-react';

// Signed-out gate shared by the community feed and the full-page post view, so
// the "reading is open, writing needs an account" rule reads identically on both.
//
// `reason` changes the heading and the body copy. The community feed and the
// favourites list share this component but mean different things by it, and
// reusing one fixed string made the favourites gate claim that reading is open
// to everyone — which is wrong, since a private list has nothing to show.
export default function LoginGate({ onClose, reason = 'community' }) {
  const COPY = {
    community: {
      title: 'Join the conversation',
      body: 'Create a free account or log in to comment, post, and join communities. Reading is open to everyone.',
      primary: 'Create free account',
    },
    favourites: {
      title: 'Sign in to see saved profiles',
      body: 'Saved profiles are private to your account, so you need to sign in to see them. Browsing profiles is open to everyone.',
      primary: 'Log in',
    },
    interest: {
      title: 'Express your interest',
      body: 'Create a free account to send interest to this profile. They will be notified, and if they accept you can start a conversation. It takes less than a minute.',
      primary: 'Create free account',
    },
  };
  const copy = COPY[reason] ?? COPY.community;

  // Scroll-lock while the gate is open, restoring whatever the page (or
  // another overlay, e.g. the mobile nav) had set before us.
  useEffect(() => {
    const previousOverflow = document.body.style.overflow;
    document.body.style.overflow = 'hidden';
    return () => { document.body.style.overflow = previousOverflow; };
  }, []);

  // Portal to <body>: this gate is rendered inside ProfileCard, whose
  // motion.article carries a hover transform (and .premium-card:hover
  // transforms too). A transformed ancestor becomes the containing
  // block for position:fixed descendants, so the .ai-backdrop's
  // inset:0 was sizing to the card — clipped by its overflow-hidden —
  // instead of the viewport. The portal escapes every transformed or
  // clipping ancestor, wherever the gate is mounted from.
  return createPortal(
    <div className="ai-backdrop" style={{ zIndex: 400, overflowY: 'auto' }} onClick={onClose}>
      <div className="ai-drawer" style={{ width: '380px', maxWidth: '95vw', margin: '2rem auto', borderRadius: 'var(--radius-xl)', position: 'relative', top: '20vh' }} onClick={e => e.stopPropagation()} role="dialog" aria-label={copy.title}>
        <div className="ai-drawer-header">
          <div className="ai-orb"><Lock className="w-4 h-4" /></div>
          <div><p className="ai-drawer-title">{copy.title}</p></div>
          <button className="ai-icon-btn" onClick={onClose} aria-label="Close"><span style={{ fontSize: '1.25rem' }}>×</span></button>
        </div>
        <div style={{ padding: '1.5rem' }}>
          <p style={{ fontSize: '0.9375rem', color: 'var(--color-ink-secondary)', marginBottom: '1.5rem', lineHeight: 1.6 }}>
            {copy.body}
          </p>
          <div style={{ display: 'flex', flexDirection: 'column', gap: '0.75rem' }}>
            {reason === 'favourites' ? (
              <Link to="/auth/login" className="button primary w-full text-center py-2.5 font-semibold" onClick={onClose}>{copy.primary}</Link>
            ) : (
              <Link to="/auth/register" className="button primary w-full text-center py-2.5 font-semibold" onClick={onClose}>{copy.primary}</Link>
            )}
            <Link
              to="/auth/login"
              className="button w-full text-center py-2.5 font-semibold"
              onClick={onClose}
              style={{ background: 'var(--color-elevated)', color: 'var(--color-ink)', border: '1px solid var(--color-border)' }}
            >
              {reason === 'favourites' ? 'Create a free account' : 'Log in'}
            </Link>
          </div>
        </div>
      </div>
    </div>,
    document.body,
  );
}

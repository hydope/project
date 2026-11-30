import { EyeOff, Users, BadgeCheck } from 'lucide-react';

// The trust strip (conversion batch, 2026-11-29): the three facts that
// decide a signup for this audience, stated where a visitor lands —
// photo privacy, family involvement, verified-only contact. Every line
// is a shipped behaviour, not a promise: photos are hidden from guests
// and member-controlled, wali workflows are built in, and sending an
// interest or a message requires a verified email. Shown on the
// homepage and the landing pages; Admin → Settings can switch it off
// (trust_strip_enabled) with no deploy.
const ITEMS = [
  {
    icon: EyeOff,
    title: 'Your photo stays private',
    body: 'Hidden from guests — you choose exactly who can see it.',
  },
  {
    icon: Users,
    title: 'Family can be part of it',
    body: 'Wali and guardian workflows are built in from the start.',
  },
  {
    icon: BadgeCheck,
    title: 'Verified members only',
    body: 'Email is verified before anyone can contact you. Messaging a match is free.',
  },
];

export default function TrustStrip() {
  return (
    <div
      className="grid gap-3 sm:grid-cols-3 my-6"
      role="list"
      aria-label="Why families trust Shia Rishta"
    >
      {ITEMS.map(({ icon: Icon, title, body }) => (
        <div
          key={title}
          role="listitem"
          className="flex gap-3 rounded-2xl p-4"
          style={{ background: 'var(--color-elevated)', border: '1px solid var(--color-border)' }}
        >
          <span
            className="w-9 h-9 rounded-xl flex items-center justify-center shrink-0"
            style={{ background: 'var(--color-primary-subtle)', color: 'var(--color-primary)' }}
            aria-hidden="true"
          >
            <Icon className="w-4.5 h-4.5" />
          </span>
          <span>
            <span className="block text-sm font-bold" style={{ color: 'var(--color-ink)' }}>{title}</span>
            <span className="block text-xs mt-0.5 leading-relaxed" style={{ color: 'var(--color-ink-secondary)' }}>{body}</span>
          </span>
        </div>
      ))}
    </div>
  );
}

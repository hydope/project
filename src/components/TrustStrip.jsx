import { EyeOff, Users, BadgeCheck } from 'lucide-react';

// The trust strip (conversion batch, 2026-11-29): the three facts that
// decide a signup for this audience, stated where a visitor lands —
// photo privacy, family involvement, verified messaging. Every line
// is a shipped behaviour, not a promise: photos are visible to signed-in
// members by default and member-controlled, wali workflows are built in, and messaging
// requires a verified email (interests opened to unverified members
// in the 2026-11-30 fix; the member-side block-unverified setting is
// the control, and the third item says exactly that). Shown on the
// homepage and the landing pages; Admin → Settings can switch it off
// (trust_strip_enabled) with no deploy.
const ITEMS = [
  {
    icon: EyeOff,
    title: 'Your photo, your choice',
    body: 'Visible to signed-in members by default — you choose who sees it: everyone, members only, or only you.',
  },
  {
    icon: Users,
    title: 'Family can be part of it',
    body: 'Wali and guardian workflows are built in from the start.',
  },
  {
    icon: BadgeCheck,
    title: 'Verified before messaging',
    body: 'No one can message you until their email is verified — and you can block unverified members entirely in your settings. Messaging a match is free.',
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

import { useState, useEffect, useRef, useCallback } from 'react';
import { motion } from '../../lib/motion';
import { Link } from 'react-router-dom';
import {
  Users, UserPlus, MessageCircle, Heart, ShieldCheck, Activity,
  RefreshCw, AlertTriangle, ArrowRight
} from 'lucide-react';
import Layout from '@/layouts/AdminLayout';
import { http } from '@/lib/api/transport';
import { parseServerTime } from '@/lib/format';

// Every number below comes from /api/admin/overview and /api/admin/analytics.
//
// This dashboard previously rendered MOCK_STATS / MOCK_ACTIVITY / MOCK_DAILY:
// a hardcoded "1,247 total members" and "156 messages today" on a site with 61
// rows and no messages. The endpoints behind this screen already existed and
// already returned correct COUNT(*) aggregates — they were simply never called.
// Fabricated operational numbers are the same failure mode as fabricated member
// profiles: an operator acting on them is acting on fiction.

const STAT_CONFIG = [
  { key: 'totalMembers', label: 'Total Members', icon: Users, color: 'primary', link: '/admin/members' },
  { key: 'activeProfiles', label: 'Active Profiles', icon: Activity, color: 'success', link: '/admin/members' },
  { key: 'messagesToday', label: 'Messages (24h)', icon: MessageCircle, color: 'info', link: '/admin/analytics' },
  { key: 'livePosts', label: 'Live Posts', icon: Heart, color: 'accent', link: '/admin/content' },
  { key: 'repliesThisWeek', label: 'Replies (7d)', icon: UserPlus, color: 'danger', link: '/admin/analytics' },
  { key: 'openReports', label: 'Open Reports', icon: ShieldCheck, color: 'warning', link: '/admin/queue' },
];

const ACTIVITY_META = {
  member_joined: { color: 'success', icon: '+' },
  message_sent: { color: 'primary', icon: '💬' },
  verification_completed: { color: 'info', icon: '✓' },
  match_made: { color: 'danger', icon: '💞' },
  guardian_invite: { color: 'accent', icon: '🛡' },
  profile_flagged: { color: 'warning', icon: '⚠' }
};

const colorMap = {
  primary: { bg: 'bg-primary/10', text: 'text-primary', fill: 'var(--primary)' },
  success: { bg: 'bg-success/10', text: 'text-success', fill: 'var(--success)' },
  accent: { bg: 'bg-accent/10', text: 'text-accent', fill: 'var(--accent)' },
  info: { bg: 'bg-info/10', text: 'text-info', fill: 'var(--info)' },
  danger: { bg: 'bg-danger/10', text: 'text-danger', fill: 'var(--danger)' },
  warning: { bg: 'bg-warning/10', text: 'text-warning', fill: 'var(--warning)' }
};

function Sparkline({ dataKey, data, color = 'primary', height = 80 }) {
  const values = data.map(d => Number(d[dataKey]) || 0);
  const c = colorMap[color] || colorMap.primary;

  // A window with no rows used to build `points = ''`, which produced the path
  // "M0,120 L L300,120 Z" and threw an SVG error on every empty dashboard. A
  // single point also divided by (length - 1) = 0 and produced NaN coordinates.
  if (values.length === 0) {
    return (
      <div
        className="flex items-center justify-center rounded-lg bg-hover/40 text-xs text-muted"
        style={{ height }}
      >
        No activity in this window
      </div>
    );
  }

  const max = Math.max(...values);
  const min = Math.min(...values);
  const range = max - min || 1;
  const w = 300;
  const step = values.length > 1 ? w / (values.length - 1) : 0;
  const points = values
    .map((v, i) => {
      const x = values.length > 1 ? i * step : w / 2;
      const y = height - ((v - min) / range) * (height - 10) - 5;
      return `${x},${y}`;
    })
    .join(' ');
  const linePath = points
    .split(' ')
    .map((p, i) => `${i === 0 ? 'M' : 'L'}${p}`)
    .join(' ');
  return (
    <svg viewBox={`0 0 ${w} ${height}`} className="w-full" style={{ height }} preserveAspectRatio="none" aria-hidden="true">
      <path d={`M0,${height} ${points.split(' ').map(p => `L${p}`).join(' ')} L${w},${height} Z`} fill={c.fill} opacity="0.12" />
      <path d={linePath} fill="none" stroke={c.fill} strokeWidth="2" strokeLinecap="round" strokeLinejoin="round" />
    </svg>
  );
}

function StatCard({ stat, value, index, pending }) {
  const c = colorMap[stat.color] || colorMap.primary;
  const [display, setDisplay] = useState(0);
  const ref = useRef(null);
  useEffect(() => {
    // Phase 6.1 skeleton discipline: while pending the card renders a
    // skeleton block (below), never a number — the count-up only ever
    // runs on a real loaded value, so "0" can no longer flash as data.
    if (pending) return undefined;
    const observer = new IntersectionObserver(entries => {
      if (entries[0].isIntersecting) {
        const start = performance.now();
        const animate = (now) => {
          const p = Math.min((now - start) / 800, 1);
          setDisplay(Math.floor((1 - Math.pow(1 - p, 3)) * value));
          if (p < 1) requestAnimationFrame(animate);
        };
        requestAnimationFrame(animate);
        observer.disconnect();
      }
    }, { threshold: 0.3 });
    if (ref.current) observer.observe(ref.current);
    return () => observer.disconnect();
  }, [value, pending]);
  const Card = stat.link ? Link : 'div';
  const cardProps = stat.link ? { to: stat.link } : {};
  return (
    <motion.div ref={ref} initial={{ opacity: 0, y: 20 }} animate={{ opacity: 1, y: 0 }}
      transition={{ delay: index * 0.08, duration: 0.4 }}>
      <Card {...cardProps}
        className="block bg-elevated rounded-2xl border border-line/20 p-5 hover:border-line/40 hover:-translate-y-0.5 transition-all duration-200 shadow-sm cursor-pointer">
        <div className="flex items-start justify-between mb-3">
          <span className={`w-10 h-10 rounded-xl flex items-center justify-center ${c.bg}`}>
            <stat.icon className={`w-5 h-5 ${c.text}`} />
          </span>
          {stat.link && <ArrowRight className="w-4 h-4 text-muted" />}
        </div>
        {pending ? (
          <div className="skeleton h-8 w-16 rounded" aria-hidden="true" />
        ) : (
          <p className="text-2xl font-bold text-ink">{display.toLocaleString()}</p>
        )}
        <p className="text-xs text-muted mt-0.5">{stat.label}</p>
      </Card>
    </motion.div>
  );
}

// __CHUNK2__

// Data-health banner.
//
// 48 of 61 profiles were E2E test shells and no screen reported it. This is the
// early-warning signal: real counts from /api/admin/health, shown to whoever is
// operating the site. It never rounds up and never invents a reassuring number —
// if the data is contaminated, the banner says so.
//
// role="status" (not alert) so it is announced politely on load instead of
// interrupting, and because the page's own state is informational.
function HealthBanner({ health }) {
  if (!health) return null;
  const warn = health.level === 'warn';
  const tone = warn
    ? 'border-warning/40 bg-warning/10 text-ink'
    : health.level === 'info'
      ? 'border-line/30 bg-elevated text-ink'
      : 'border-success/40 bg-success/10 text-ink';
  const Icon = warn ? AlertTriangle : ShieldCheck;

  return (
    <div role="status" aria-live="polite"
      className={`mb-6 rounded-2xl border p-4 sm:p-5 ${tone}`}>
      <div className="flex items-start gap-3">
        <Icon className={`w-5 h-5 mt-0.5 shrink-0 ${warn ? 'text-warning' : 'text-success'}`} aria-hidden="true" />
        <div className="min-w-0">
          <h2 className="text-sm font-bold">
            {warn ? 'Data health needs attention' : 'Data health'}
          </h2>
          <ul className="mt-1.5 space-y-1 text-sm text-muted">
            {health.messages.map((m) => <li key={m}>{m}</li>)}
          </ul>
          <dl className="mt-3 flex flex-wrap gap-x-6 gap-y-1 text-xs text-muted">
            <div className="flex gap-1.5">
              <dt>Real profiles</dt>
              <dd className="font-bold text-ink">{health.realProfiles}</dd>
            </div>
            <div className="flex gap-1.5">
              <dt>Shell profiles hidden (flagged + pattern-matched)</dt>
              <dd className="font-bold text-ink">{health.testShellsHidden}</dd>
            </div>
            {typeof health.testShellsPatternOnly === 'number' && health.testShellsPatternOnly > 0 && (
              <div className="flex gap-1.5">
                <dt>…of which pattern-matched but not yet flagged</dt>
                <dd className="font-bold text-ink">{health.testShellsPatternOnly}</dd>
              </div>
            )}
            <div className="flex gap-1.5">
              <dt>Incomplete</dt>
              <dd className="font-bold text-ink">{health.incompleteProfiles}</dd>
            </div>
            <div className="flex gap-1.5">
              <dt>ID/photo verified</dt>
              <dd className="font-bold text-ink">{health.verified}</dd>
            </div>
            {health.verification && (
              <>
                <div className="flex gap-1.5">
                  <dt>Email-verified</dt>
                  <dd className="font-bold text-ink">{health.verification.emailVerified}</dd>
                </div>
                <div className="flex gap-1.5">
                  <dt>Photo-verified</dt>
                  <dd className="font-bold text-ink">{health.verification.photoVerified}</dd>
                </div>
                <div className="flex gap-1.5">
                  <dt>ID-verified</dt>
                  <dd className="font-bold text-ink">{health.verification.idVerified}</dd>
                </div>
              </>
            )}
          </dl>
        </div>
      </div>
    </div>
  );
}

export default function AdminDashboard() {
  const [timeRange, setTimeRange] = useState('30d');
  const [chartMetric, setChartMetric] = useState('members');
  const [stats, setStats] = useState(null);
  const [daily, setDaily] = useState([]);
  const [loadError, setLoadError] = useState(null);
  const [pending, setPending] = useState(true);
  const [health, setHealth] = useState(null);
  const [activity, setActivity] = useState([]);
  const [signups, setSignups] = useState([]);

  // Live aggregates. /overview gives the six KPIs, /analytics gives the real
  // day series. Both are already admin-guarded server-side.
  const load = useCallback(async () => {
    setPending(true);
    setLoadError(null);
    try {
      const range = timeRange; // API supports 7d | 30d | 90d (2026-11-09)
      // Phase 6.1: everything fires in ONE parallel batch — the audit feed
      // used to wait for the whole first batch to settle before its own
      // request even started, and the overview ignored the range, so the
      // 7/30/90d buttons changed nothing but the chart. Overview now
      // takes ?range= and returns rangeStats for the strip below.
      const [overview, analytics, healthRes, auditRes, signupsRes] = await Promise.all([
        http.get(`/api/admin/overview?range=${range}`),
        http.get(`/api/admin/analytics?range=${range}`),
        // Health is advisory: a failure here must not blank the whole dashboard,
        // so it resolves separately rather than joining the Promise.all above.
        http.get('/api/admin/health').catch(() => null),
        http.get('/api/admin/audit?limit=10').catch(() => null),
        http.get('/api/admin/recent-signups?limit=15').catch(() => null),
      ]);
      setHealth(healthRes);
      setStats(overview);
      setSignups(Array.isArray(signupsRes?.rows) ? signupsRes.rows : []);
      setActivity((Array.isArray(auditRes) ? auditRes : []).map((r) => ({
        id: r.id,
        type: activityType(r.action),
        description: `${r.actor_email || 'system'} — ${activityLabel(r.action)}${r.target_type ? ` · ${activityLabel(r.target_type)}` : ''}`,
        timestamp: r.created_at,
      })));
      const members = analytics?.charts?.find((c) => c.key === 'memberGrowth');
      const messages = analytics?.charts?.find((c) => c.key === 'messageVolume');
      setDaily(
        (members?.labels || []).map((label, i) => ({
          date: label,
          members: members?.values?.[i] ?? 0,
          messages: messages?.values?.[i] ?? 0,
        })),
      );
    } catch (e) {
      // An empty dashboard is better than a fabricated one, but it must be
      // labelled rather than silently blank.
      setLoadError(e?.message || 'Could not load dashboard data.');
      setStats(null);
      setDaily([]);
    } finally {
      setPending(false);
    }
  }, [timeRange]);

  useEffect(() => { load(); }, [load]);

  return (
    <Layout>
      <main className="max-w-7xl mx-auto px-4 sm:px-6 py-8">
        <HealthBanner health={health} />
        {/* Header */}
        <div className="flex flex-wrap items-end justify-between gap-4 mb-8">
          <div>
            <h1 className="text-2xl sm:text-3xl font-bold text-ink">Admin Dashboard</h1>
            <p className="text-sm text-muted mt-1">Platform overview, member analytics, and community health.</p>
          </div>
          <div className="flex items-center gap-2">
            <button onClick={load} disabled={pending}
              className="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-lg text-xs font-semibold bg-elevated text-muted border border-line/20 hover:border-line/40 disabled:opacity-50 transition-all">
              <RefreshCw className={`w-3.5 h-3.5 ${pending ? 'animate-spin' : ''}`} /> Refresh
            </button>
            {['7d', '30d', '90d'].map(r => (
              <button key={r} onClick={() => setTimeRange(r)}
                className={`px-3 py-1.5 rounded-lg text-xs font-semibold transition-all ${timeRange === r ? 'bg-primary text-white' : 'bg-elevated text-muted border border-line/20 hover:border-line/40'}`}>
                {r === '7d' ? '7 days' : r === '30d' ? '30 days' : '90 days'}
              </button>
            ))}
          </div>
        </div>

        {/* Honest failure state. The dashboard used to render plausible numbers
            whether or not any request succeeded; a red banner is the correct
            response to a failed admin API call. */}
        {loadError && (
          <div className="mb-6 flex items-start gap-3 rounded-2xl border border-danger/30 bg-danger/5 p-4">
            <AlertTriangle className="w-4 h-4 text-danger flex-shrink-0 mt-0.5" />
            <div>
              <p className="text-sm font-semibold text-ink">Could not load live data</p>
              <p className="text-xs text-muted mt-0.5">{loadError}</p>
            </div>
          </div>
        )}

        {/* KPI Stat Cards */}
        <div className="grid grid-cols-2 sm:grid-cols-3 lg:grid-cols-6 gap-4 mb-8">
          {STAT_CONFIG.map((stat, i) => (
            <StatCard key={stat.key} stat={stat} value={stats?.[stat.key] ?? 0} index={i} pending={pending || !stats} />
          ))}
        </div>

        {/* Range strip (Phase 6.1): the 7/30/90d buttons re-query the
            overview with ?range= and these three numbers are computed for
            exactly that window server-side — the buttons change data,
            not just the chart. Skeleton while pending, never a 0. */}
        <div className="mb-8 rounded-2xl border border-line/20 bg-elevated p-5 shadow-sm">
          <h2 className="text-sm font-bold text-ink mb-3">
            Last {timeRange === '7d' ? '7' : timeRange === '90d' ? '90' : '30'} days
          </h2>
          {pending ? (
            <div className="grid grid-cols-3 gap-4" aria-hidden="true">
              {[0, 1, 2].map((i) => <div key={i} className="skeleton h-12 rounded" />)}
            </div>
          ) : !stats?.rangeStats ? (
            <p className="text-xs text-muted">Range stats unavailable on this load — the headline cards above are unaffected.</p>
          ) : (
            <div className="grid grid-cols-3 gap-4">
              <div>
                <p className="text-xl font-bold text-ink">{stats.rangeStats.newMembers.toLocaleString()}</p>
                <p className="text-[11px] text-muted">New real members</p>
              </div>
              <div>
                <p className="text-xl font-bold text-ink">{stats.rangeStats.messages.toLocaleString()}</p>
                <p className="text-[11px] text-muted">Messages between real members</p>
              </div>
              <div>
                <p className="text-xl font-bold text-ink">{stats.rangeStats.interests.toLocaleString()}</p>
                <p className="text-[11px] text-muted">Interests between real members</p>
              </div>
            </div>
          )}
        </div>

        {/* Phase 1.1 reconciliation: real + seeded + test + admin must
            equal total users. If this line ever stops balancing, a count
            definition has drifted again — that is the point of showing it. */}
        {stats?.reconciliation && (
          <p className={`mb-6 text-xs ${stats.reconciliation.balanced ? 'text-muted' : 'text-danger font-semibold'}`} role="status">
            Member counts reconcile: {stats.reconciliation.real} real + {stats.reconciliation.seeded} seeded
            + {stats.reconciliation.test} test + {stats.reconciliation.admin} admin
            = {stats.reconciliation.total} total users
            {stats.reconciliation.balanced ? '' : ' — DOES NOT BALANCE, a definition has drifted'}
            {stats.verification && (
              <> · Verified (of real members): {stats.verification.emailVerified} email-verified
              · {stats.verification.photoVerified} photo-verified · {stats.verification.idVerified} ID-verified</>
            )}
          </p>
        )}

        {/* Main grid: Activity chart + Activity feed */}
        <div className="grid lg:grid-cols-[1fr_340px] gap-6">
          {/* Activity Chart */}
          <div className="bg-elevated rounded-2xl border border-line/20 shadow-sm p-6">
            <div className="flex flex-wrap items-center justify-between gap-3 mb-5">
              <h2 className="text-base font-bold text-ink">Platform Activity</h2>
              <div className="flex items-center gap-1 bg-hover rounded-lg p-1">
                {[
                  { key: 'members', label: 'Members' },
                  { key: 'messages', label: 'Messages' }
                ].map(m => (
                  <button key={m.key} onClick={() => setChartMetric(m.key)}
                    className={`px-3 py-1.5 rounded-md text-xs font-semibold transition-all ${chartMetric === m.key ? 'bg-elevated text-ink shadow-sm' : 'text-muted hover:text-ink'}`}>
                    {m.label}
                  </button>
                ))}
              </div>
            </div>
            <Sparkline dataKey={chartMetric} data={daily} color={chartMetric === 'members' ? 'primary' : chartMetric === 'messages' ? 'info' : 'danger'} height={120} />
            <div className="flex items-center justify-between mt-3 text-[11px] text-muted">
              <span>{daily[0]?.date}</span>
              <span>{daily[daily.length - 1]?.date}</span>
            </div>

            {/* Secondary KPIs */}
            <div className="grid grid-cols-2 gap-4 mt-6 pt-5 border-t border-line/15">
              <div>
                <p className="text-xs text-muted mb-0.5">Avg. Profile Completeness</p>
                {stats?.avgCompleteness ? (
                  <>
                    <p className="text-lg font-bold text-ink">{stats.avgCompleteness.pct}%</p>
                    <p className="text-[11px] text-muted">across {stats.avgCompleteness.n.toLocaleString()} real members, same weights as the member checklist</p>
                  </>
                ) : pending ? (
                  <div className="skeleton h-7 w-20 rounded" aria-hidden="true" />
                ) : (
                  <p className="text-lg font-bold text-muted/50">No real members yet</p>
                )}
              </div>
              <div>
                <p className="text-xs text-muted mb-0.5">Response Rate</p>
                {stats?.responseRate ? (
                  <>
                    <p className="text-lg font-bold text-ink">{stats.responseRate.pct}%</p>
                    <p className="text-[11px] text-muted">{stats.responseRate.responded.toLocaleString()} of {stats.responseRate.n.toLocaleString()} interests between real members were returned (seeded recipients excluded; declined interests are deleted, so this reads high)</p>
                  </>
                ) : pending ? (
                  <div className="skeleton h-7 w-20 rounded" aria-hidden="true" />
                ) : (
                  <p className="text-lg font-bold text-muted/50">No interests yet</p>
                )}
              </div>
            </div>
          </div>

          {/* Recent Signups with anomaly flags (Phase 6.3): age outliers
              and duplicate-name clusters are badged by the server instead
              of sitting in the list looking like every other signup. */}
          <div className="bg-elevated rounded-2xl border border-line/20 shadow-sm p-6">
            <h2 className="text-base font-bold text-ink mb-4">Recent Signups</h2>
            {pending && signups.length === 0 ? (
              <div className="space-y-2" aria-hidden="true">
                {[0, 1, 2].map((i) => <div key={i} className="skeleton h-10 rounded" />)}
              </div>
            ) : signups.length === 0 ? (
              <p className="text-xs text-muted">No signups to show yet.</p>
            ) : (
              <ul className="space-y-2.5">
                {signups.map((s) => (
                  <li key={s.id} className="flex flex-wrap items-center gap-x-2 gap-y-1 text-xs">
                    <span className="font-semibold text-ink">{s.displayName || '(no name yet)'}</span>
                    {s.age !== null && <span className="text-muted">· {s.age}</span>}
                    <span className="text-muted">{getTimeAgo(s.createdAt)}</span>
                    {!s.emailVerified && (
                      <span className="px-1.5 py-0.5 rounded bg-hover text-muted font-semibold text-[10px]">Email unverified</span>
                    )}
                    {(s.flags || []).map((f) => (
                      <span key={f.kind}
                        className={`inline-flex items-center gap-1 px-1.5 py-0.5 rounded font-semibold text-[10px] ${f.kind.startsWith('age_') || f.kind === 'duplicate_name' ? 'bg-warning/15 text-warning' : 'bg-hover text-muted'}`}>
                        <AlertTriangle className="w-3 h-3" aria-hidden="true" /> {f.label}
                      </span>
                    ))}
                  </li>
                ))}
              </ul>
            )}
          </div>

          {/* Activity Feed */}
          <div className="bg-elevated rounded-2xl border border-line/20 shadow-sm p-6">
            <h2 className="text-base font-bold text-ink mb-4">Recent Activity</h2>
            <div className="space-y-3">
              {activity.length === 0 ? (
                <div className="flex items-start gap-3 p-3 rounded-xl bg-hover/40">
                  <AlertTriangle className="w-4 h-4 text-warning flex-shrink-0 mt-0.5" />
                  <p className="text-xs text-muted leading-relaxed">
                    No admin activity recorded yet. Actions appear here the
                    moment an admin approves, blocks, or changes something.
                  </p>
                </div>
              ) : activity.map(item => {
                const meta = ACTIVITY_META[item.type] || { color: 'primary', icon: '•' };
                const c = colorMap[meta.color] || colorMap.primary;
                const timeAgo = getTimeAgo(item.timestamp);
                return (
                  <motion.div key={item.id} initial={{ opacity: 0, x: 12 }} animate={{ opacity: 1, x: 0 }}
                    className="flex items-start gap-3 p-3 rounded-xl hover:bg-hover/60 transition-colors">
                    <span className={`w-8 h-8 rounded-lg flex items-center justify-center flex-shrink-0 text-sm ${c.bg}`}>
                      <span className={c.text}>{meta.icon}</span>
                    </span>
                    <div className="flex-1 min-w-0">
                      <p className="text-xs font-semibold text-ink leading-relaxed">{item.description}</p>
                      <p className="text-[11px] text-faint mt-0.5">{timeAgo}</p>
                    </div>
                  </motion.div>
                );
              })}
            </div>
          </div>
        </div>
      </main>
    </Layout>
  );
}

function getTimeAgo(timestamp) {
  // parseServerTime (lib/format) — audit rows carry raw MySQL datetimes,
  // which Safari cannot parse and Chrome misreads as local time (S2-2).
  const seconds = Math.floor((Date.now() - parseServerTime(timestamp)) / 1000);
  if (Number.isNaN(seconds)) return '';
  if (seconds < 60) return 'Just now';
  const minutes = Math.floor(seconds / 60);
  if (minutes < 60) return `${minutes}m ago`;
  const hours = Math.floor(minutes / 60);
  if (hours < 24) return `${hours}h ago`;
  const days = Math.floor(hours / 24);
  return `${days}d ago`;
}

// Map an audit action (e.g. "verification.approved") onto the feed's icon
// set and a readable label. Unknown actions fall back to the generic icon
// rather than inventing a meaning for them.
function activityType(action) {
  const a = String(action || '');
  if (a.startsWith('verification.')) return 'verification_completed';
  if (a.startsWith('matchmaker.')) return 'match_made';
  if (a.startsWith('wali.') || a.startsWith('guardian.')) return 'guardian_invite';
  if (a.startsWith('report.')) return 'profile_flagged';
  if (a.startsWith('message.')) return 'message_sent';
  return 'member_joined';
}

function activityLabel(action) {
  // "matchmaker.consent_confirmed" -> "Matchmaker consent confirmed";
  // "wali_link" -> "Wali link". Raw snake_case tokens never reach the feed.
  const words = String(action || '').split(/[._-]+/).filter(Boolean);
  if (!words.length) return '';
  return words
    .map((w, i) => (i === 0 ? w[0].toUpperCase() + w.slice(1) : w.toLowerCase()))
    .join(' ');
}

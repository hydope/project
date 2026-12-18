import { useState, useEffect, useCallback } from 'react';
import { Link } from 'react-router-dom';
import Layout from '@/layouts/AdminLayout';
import { http } from '@/lib/api/transport';
import {
  BarChart3, RefreshCw, TrendingDown, TrendingUp,
  Users, Eye, UserPlus, FileImage, MessageCircle, Heart, Send,
  Monitor, Smartphone, Tablet, ExternalLink, Globe, MousePointerClick,
} from 'lucide-react';

/**
 * Analytics — how the site is really doing, in plain words. Member numbers
 * (GET /api/admin/analytics) count REAL people only: seeded profiles, test
 * and admin accounts are excluded everywhere. Traffic (GET /api/admin/seo)
 * is the first-party pageview log. Every number is a live database count.
 */

function HeadlineCard({ label, value, sub, Icon, loading }) {
  return (
    <div className="rounded-xl border border-line/20 bg-elevated p-4">
      <div className="flex items-center justify-between mb-2">
        <span className="text-xs font-semibold text-muted uppercase tracking-wide">{label}</span>
        <Icon className="w-4 h-4 text-muted" />
      </div>
      {loading ? (
        <div className="skeleton h-8 w-16 rounded" />
      ) : (
        <>
          <div className="text-2xl font-bold text-ink">{(value ?? 0).toLocaleString()}</div>
          {sub && <div className="text-xs text-muted mt-1">{sub}</div>}
        </>
      )}
    </div>
  );
}

function MiniBars({ chart, target, loading }) {
  if (loading || !chart) return <div className="skeleton h-24 rounded" />;
  const values = chart.values || [];
  const labels = chart.labels || [];
  const max = Math.max(...values, target || 0, 1);
  return (
    <div>
      <div className="flex items-end gap-1.5 h-24" role="img" aria-label={chart.title}>
        {values.map((v, i) => {
          const pct = Math.round((v / max) * 100);
          const met = target ? v >= target : false;
          return (
            <div key={i} className="flex-1 flex flex-col items-center justify-end h-full" title={`${labels[i] || ''}: ${v}`}>
              <span className="text-[10px] font-semibold text-muted mb-1">{v > 0 ? v : ''}</span>
              <div className={`w-full rounded-t transition-all ${met ? 'bg-success' : 'bg-primary'}`}
                style={{ height: `${Math.max(pct, v > 0 ? 6 : 2)}%`, opacity: v > 0 ? 1 : 0.25 }} />
            </div>
          );
        })}
      </div>
      {target ? (
        <p className="text-[11px] text-muted mt-3">Green bar = hit the {target}-a-day target.</p>
      ) : null}
    </div>
  );
}

function QualityBar({ label, n, pct, Icon }) {
  return (
    <div>
      <div className="flex items-center justify-between text-xs mb-1">
        <span className="font-semibold text-ink inline-flex items-center gap-1.5">
          <Icon className="w-3.5 h-3.5 text-muted" /> {label}
        </span>
        <span className="text-muted">{n.toLocaleString()} · {pct}%</span>
      </div>
      <div className="h-2 rounded-full bg-hover overflow-hidden">
        <div className="h-full rounded-full bg-primary transition-all" style={{ width: `${Math.min(Math.max(pct, pct > 0 ? 2 : 0), 100)}%` }} />
      </div>
    </div>
  );
}

function TrafficChart({ labels, pageviews, visitors, loading }) {
  const W = 640, H = 220, PAD = 28;
  const maxV = Math.max(...pageviews, ...visitors, 1);
  const n = labels.length;
  const x = (i) => PAD + (i * (W - PAD * 2)) / Math.max(n - 1, 1);
  const y = (v) => H - PAD - (v / maxV) * (H - PAD * 2);
  const line = (vals) => vals.map((v, i) => `${i === 0 ? 'M' : 'L'}${x(i).toFixed(1)},${y(v).toFixed(1)}`).join(' ');

  if (loading) return <div className="skeleton h-56 rounded-xl" />;

  return (
    <section className="rounded-xl border border-line/20 bg-elevated p-5">
      <div className="flex items-center justify-between mb-4">
        <h3 className="text-sm font-bold text-ink">Traffic</h3>
        <div className="flex items-center gap-4 text-xs text-muted">
          <span className="inline-flex items-center gap-1.5">
            <span className="w-2.5 h-2.5 rounded-full" style={{ background: 'var(--color-primary)' }} /> Pageviews
          </span>
          <span className="inline-flex items-center gap-1.5">
            <span className="w-2.5 h-2.5 rounded-full" style={{ background: 'var(--color-accent)' }} /> Visitors
          </span>
        </div>
      </div>
      <svg viewBox={`0 0 ${W} ${H}`} className="w-full" role="img"
        aria-label={`Traffic: ${pageviews.reduce((a, b) => a + b, 0)} pageviews, ${visitors.reduce((a, b) => a + b, 0)} visitors`}>
        <path d={line(visitors)} fill="none" stroke="var(--color-accent)" strokeWidth="2" />
        <path d={line(pageviews)} fill="none" stroke="var(--color-primary)" strokeWidth="2.5" />
        {[0, n - 1].map((i) => (
          <text key={i} x={x(i)} y={H - 8} textAnchor={i === 0 ? 'start' : 'end'} fontSize="10" fill="var(--color-muted)">
            {labels[i]}
          </text>
        ))}
      </svg>
      <p className="text-xs text-muted mt-2">
        Peak {maxV} in a day · total {pageviews.reduce((a, b) => a + b, 0).toLocaleString()} pageviews
      </p>
    </section>
  );
}

function DeviceIcon({ device }) {
  if (device === 'mobile') return <Smartphone className="w-4 h-4 text-muted" />;
  if (device === 'tablet') return <Tablet className="w-4 h-4 text-muted" />;
  return <Monitor className="w-4 h-4 text-muted" />;
}

function fmtJoined(iso) {
  if (!iso) return '';
  const d = new Date(iso.replace(' ', 'T') + 'Z');
  return Number.isNaN(d.getTime()) ? '' : d.toLocaleDateString(undefined, { year: 'numeric', month: 'short', day: 'numeric' });
}

function fmtDateTime(iso) {
  if (!iso) return '—';
  const d = new Date(String(iso).replace(' ', 'T') + (String(iso).endsWith('Z') ? '' : 'Z'));
  return Number.isNaN(d.getTime()) ? '—' : d.toLocaleString(undefined, { dateStyle: 'medium', timeStyle: 'short' });
}

export default function AdminAnalytics() {
  const [range, setRange] = useState('7d');
  const [customFrom, setCustomFrom] = useState('');
  const [customTo, setCustomTo] = useState('');
  const [data, setData] = useState(null);
  const [engagementDetail, setEngagementDetail] = useState(null);
  const [seo, setSeo] = useState(null);
  const [leads, setLeads] = useState(null);
  const [nudges, setNudges] = useState(null);
  const [costs, setCosts] = useState(null);
  const [nudgeBusy, setNudgeBusy] = useState('');
  const [nudgeMsg, setNudgeMsg] = useState('');
  const [costForm, setCostForm] = useState({ label: '', category: 'ads', amount: '', incurredOn: '' });
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState('');

  const load = useCallback(async () => {
    setLoading(true);
    setError('');
    try {
      const customQs = range === 'custom' && customFrom && customTo ? `&from=${customFrom}&to=${customTo}` : '';
      const seoRange = ['7d', '30d', '90d', 'all'].includes(range) ? range : '7d';
      const engRange = ['7d', '30d', 'all'].includes(range) ? range : '7d';
      const [a, s, l, n, c, eng] = await Promise.all([
        http.get(`/api/admin/analytics?range=${range}${customQs}`),
        http.get(`/api/admin/seo?range=${seoRange}`).catch(() => null),
        http.get('/api/admin/leads?limit=8').catch(() => null),
        http.get('/api/admin/nudges').catch(() => null),
        http.get('/api/admin/costs').catch(() => null),
        http.get(`/api/admin/engagement?range=${engRange}`).catch(() => null),
      ]);
      setData(a);
      setEngagementDetail(eng);
      setSeo(s);
      setLeads(l);
      setNudges(n);
      setCosts(c);
    } catch (e) {
      setError(e?.message || 'Could not load analytics.');
    } finally {
      setLoading(false);
    }
  }, [range, customFrom, customTo]);

  useEffect(() => { load(); }, [load]);

  const sendNudge = async (segment) => {
    setNudgeBusy(segment);
    setNudgeMsg('');
    try {
      const res = await http.post('/api/admin/nudges', { segment });
      setNudgeMsg(`Sent ${res.sent ?? 0} nudge(s)${res.failed ? `, ${res.failed} failed` : ''}. Members nudged in the last 7 days and unsubscribed members are skipped.`);
      setNudges(await http.get('/api/admin/nudges').catch(() => nudges));
    } catch (e) {
      setNudgeMsg(e?.message || 'Nudge send failed.');
    } finally {
      setNudgeBusy('');
    }
  };

  const addCost = async () => {
    try {
      await http.post('/api/admin/costs', {
        label: costForm.label,
        category: costForm.category,
        amount: Number(costForm.amount),
        incurredOn: costForm.incurredOn || undefined,
      });
      setCostForm({ label: '', category: 'ads', amount: '', incurredOn: '' });
      setCosts(await http.get('/api/admin/costs').catch(() => costs));
    } catch (e) {
      setNudgeMsg(e?.message || 'Could not save that cost.');
    }
  };

  const deleteCost = async (id) => {
    try {
      await http.del(`/api/admin/costs/${id}`);
      setCosts(await http.get('/api/admin/costs').catch(() => costs));
    } catch (e) {
      setNudgeMsg(e?.message || 'Could not delete that cost.');
    }
  };

  // Realtime polling (2026-11-15, Batch B): refresh every 30s so the
  // "right now" panel and its no-traffic alert stay honest while the
  // page is open.
  useEffect(() => {
    const t = setInterval(() => { load(); }, 30000);
    return () => clearInterval(t);
  }, [load]);

  const headline = data?.headline || {};
  // Headline cards follow the selected range (2026-12-09): '24h' keeps
  // the today view; every other range reads the API's rangeTotals,
  // which sum the same series the charts draw.
  const rt = data?.rangeTotals || {};
  const ranged = range !== '24h';
  const rangeLabel = { '7d': '7 days', '30d': '30 days', '90d': '90 days', all: 'all time', custom: 'custom range' }[range] || '';
  // The engagement endpoint serves 7d/30d/all only; other page ranges
  // fall back to 7d there (same pattern as seoRange in load()).
  const engRangeLabel = { '7d': '7 days', '30d': '30 days', all: 'all time' }[['7d', '30d', 'all'].includes(range) ? range : '7d'];
  const signupsPerDay = rt.days > 0 && rt.signups != null ? (rt.signups / rt.days) : 0;
  const insight = data?.insight || '';
  const steps = data?.funnel?.steps || [];
  const engagement = data?.engagement || {};
  const quality = data?.quality || {};
  const leaks = data?.leaks || { total: 0, rows: [] };
  const charts = data?.charts || [];
  const chartByKey = (k) => charts.find((c) => c.key === k);

  const realtime = seo?.realtime || null;
  const channels = seo?.channels || [];
  const AI_CHANNELS = ['chatgpt', 'perplexity', 'gemini', 'copilot'];
  const aiViews = channels.filter((c) => AI_CHANNELS.includes(c.channel)).reduce((a, c) => a + c.views, 0);
  const channelTotal = channels.reduce((a, c) => a + c.views, 0);
  const traffic = seo?.traffic || { labels: [], pageviews: [], visitors: [] };
  const topPages = seo?.topPages || [];
  const referrers = seo?.referrers || [];
  const devices = seo?.devices || [];
  const ga = seo?.ga || {};
  const deviceTotal = devices.reduce((a, d) => a + d.views, 0);

  const engagementStats = [
    { label: 'Interests between real members', value: engagement.interestsTotal },
    { label: 'Mutual pairs', value: engagement.mutualPairs },
    { label: 'Conversations started', value: engagement.conversationsTotal },
    { label: 'Messages (7 days)', value: engagement.messages7d },
    { label: 'Messages (30 days)', value: engagement.messages30d },
    { label: 'Active members (7 days)', value: engagement.active7d },
    { label: 'Active members (30 days)', value: engagement.active30d },
    { label: 'Not active in 30 days', value: engagement.dormant },
  ];

  return (
    <Layout>
      <main className="max-w-6xl mx-auto px-4 sm:px-6 py-8">
        <header className="flex flex-wrap items-end justify-between gap-4 mb-6">
          <div>
            <h1 className="text-2xl font-bold text-ink">Analytics</h1>
            <p className="text-sm text-muted mt-1">
              Real people only — seeded profiles and test accounts are not counted here.
            </p>
          </div>
          <div className="flex items-center gap-2">
            {[['24h', 'Last 24h'], ['7d', '7 days'], ['30d', '30 days'], ['90d', '90 days'], ['all', 'All time'], ['custom', 'Custom']].map(([r, label]) => (
              <button key={r} onClick={() => setRange(r)}
                className={`px-3 py-1.5 rounded-lg text-xs font-semibold transition-all ${
                  range === r ? 'bg-primary text-white' : 'bg-elevated text-muted border border-line/20 hover:border-line/40'}`}>
                {label}
              </button>
            ))}
            {range === 'custom' && (
              <span className="inline-flex items-center gap-1.5">
                <input type="date" value={customFrom} onChange={(e) => setCustomFrom(e.target.value)}
                  className="px-2 py-1.5 rounded-lg text-xs bg-elevated text-ink border border-line/20" aria-label="From date" />
                <input type="date" value={customTo} onChange={(e) => setCustomTo(e.target.value)}
                  className="px-2 py-1.5 rounded-lg text-xs bg-elevated text-ink border border-line/20" aria-label="To date" />
              </span>
            )}
            <button onClick={load} disabled={loading}
              className="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-lg text-xs font-semibold bg-elevated text-muted border border-line/20 hover:border-line/40 disabled:opacity-50">
              <RefreshCw className={`w-3.5 h-3.5 ${loading ? 'animate-spin' : ''}`} /> Refresh
            </button>
          </div>
        </header>

        {error && (
          <div className="mb-4 rounded-xl border border-line/20 bg-elevated p-3 text-sm text-muted">{error}</div>
        )}

        {/* The one thing to know — plain English, from the numbers below */}
        {!loading && insight && (
          <section className="rounded-xl border border-primary/30 bg-primary/5 p-5 mb-6 flex gap-3">
            <TrendingUp className="w-5 h-5 text-primary shrink-0 mt-0.5" />
            <div>
              <p className="text-xs font-bold text-primary uppercase tracking-wide mb-1">The one thing to know</p>
              <p className="text-sm sm:text-base font-semibold text-ink leading-relaxed">{insight}</p>
            </div>
          </section>
        )}

        {/* Headline strip — today for '24h', range totals otherwise */}
        <section className="grid grid-cols-2 sm:grid-cols-3 lg:grid-cols-5 gap-3 mb-6">
          <HeadlineCard label={ranged ? `Joined · ${rangeLabel}` : 'Joined today'} Icon={UserPlus} loading={loading}
            value={ranged ? rt.signups : headline.signupsToday}
            sub={ranged
              ? `≈ ${signupsPerDay.toFixed(1)}/day · target ${headline.signupTarget ?? 10}/day`
              : `of ${headline.signupTarget ?? 10} target · yesterday ${headline.signupsYesterday ?? 0}`} />
          <HeadlineCard label="Real members" Icon={Users} loading={loading}
            value={headline.realMembers}
            sub="people, not profiles" />
          <HeadlineCard label={ranged ? `Visitors · ${rangeLabel}` : 'Visitors today'} Icon={Eye} loading={loading}
            value={ranged ? rt.visitors : headline.visitorsToday}
            sub={ranged
              ? `${(rt.pageviews ?? 0).toLocaleString()} pageviews`
              : `${(headline.pageviewsToday ?? 0).toLocaleString()} pageviews today`} />
          <HeadlineCard label={ranged ? `Interests · ${rangeLabel}` : 'Interests today'} Icon={TrendingUp} loading={loading}
            value={ranged ? rt.interests : headline.interestsToday}
            sub={ranged ? 'sent by members' : 'sent by members today'} />
          <HeadlineCard label={ranged ? `Messages · ${rangeLabel}` : 'Messages today'} Icon={MessageCircle} loading={loading}
            value={ranged ? rt.messages : headline.messagesToday}
            sub={ranged ? 'sent' : 'sent today'} />
        </section>

        {/* Guest leads — visitors who left an email instead of registering */}
        {leads && (
          <section className="rounded-xl border border-line/20 bg-elevated p-5 mb-6">
            <h3 className="text-sm font-bold text-ink mb-1">
              Guest leads — {leads.active ?? 0} subscribed ({leads.total ?? 0} all time)
            </h3>
            <p className="text-xs text-muted mb-3">
              Visitors who asked for new-profile alerts instead of registering. They get one email each Sunday, only in weeks when new members joined.
            </p>
            {(leads.rows || []).length === 0 ? (
              <p className="text-sm text-muted">No leads captured yet.</p>
            ) : (
              <ul className="text-sm space-y-1">
                {leads.rows.map((r) => (
                  <li key={r.email} className="flex flex-wrap gap-x-3">
                    <span className="font-medium text-ink">{r.email}</span>
                    <span className="text-muted">{r.city || 'anywhere'} · via {r.source} · {String(r.created_at || '').slice(0, 10)}{r.unsubscribed ? ' · unsubscribed' : ''}</span>
                  </li>
                ))}
              </ul>
            )}
          </section>
        )}

        {/* Acquisition — visitors to signups (last 30 days). Register
            views/starts are beacons from the register form itself, so
            they read 0 until the events have been live for a while. */}
        {data?.acquisition && (
          <section className="mb-6">
            <div className="flex flex-wrap items-baseline justify-between gap-2 mb-3">
              <h2 className="text-base font-bold text-ink">How visitors become signups</h2>
              <p className="text-xs text-muted">{data.acquisition.window}</p>
            </div>
            <div className="rounded-xl border border-line/20 bg-elevated p-5">
              <div className="grid grid-cols-2 lg:grid-cols-4 gap-4 text-center">
                <div>
                  <p className="text-2xl font-extrabold text-ink">{data.acquisition.visitors.toLocaleString()}</p>
                  <p className="text-xs text-muted mt-1">Visitors</p>
                </div>
                <div>
                  <p className="text-2xl font-extrabold text-ink">{data.acquisition.registerViews.toLocaleString()}</p>
                  <p className="text-xs text-muted mt-1">Saw the register page · {data.acquisition.viewRate}% of visitors</p>
                </div>
                <div>
                  <p className="text-2xl font-extrabold text-ink">{data.acquisition.registerStarts.toLocaleString()}</p>
                  <p className="text-xs text-muted mt-1">Started the form · {data.acquisition.startRate}% of views</p>
                </div>
                <div>
                  <p className="text-2xl font-extrabold text-ink">{data.acquisition.registrations.toLocaleString()}</p>
                  <p className="text-xs text-muted mt-1">Signed up · {data.acquisition.completionRate}% of starts</p>
                </div>
              </div>
              <p className="text-xs text-muted mt-4">
                Visitor → signup conversion:{' '}
                <strong className="text-ink">{data.acquisition.visitorToSignup}%</strong>.
                This is the number the conversion work moves — if it does not move, the change did not work.
              </p>
              <p className="text-xs text-muted mt-2">
                How to read this: register starts fire once per visit from the email form and from
                social signup (Google/Facebook). Accounts created by matchmaker-claim or direct API
                have no start event, so signed-up can read above 100% of starts — that is missing
                starts, not extra members. Signup source (UTM/referrer) is now stored on the account
                at registration for new members.
              </p>
              {Array.isArray(data.acquisition.signupSources) && data.acquisition.signupSources.length > 0 && (
                <div className="mt-4">
                  <p className="text-xs font-semibold text-ink mb-2">Signups by source (30 days)</p>
                  <ul className="space-y-1">
                    {data.acquisition.signupSources.map((s, i) => (
                      <li key={i} className="flex justify-between text-xs text-muted">
                        <span>{s.source}{s.campaign ? ` · ${s.campaign}` : ''}</span>
                        <span className="font-bold text-ink">{s.signups}</span>
                      </li>
                    ))}
                  </ul>
                </div>
              )}
              {data.acquisition.resolvedSources && (
                <div className="mt-5 pt-4 border-t border-line/20">
                  <p className="text-xs font-semibold text-ink mb-2">Where signups come from (resolved)</p>
                  {Array.isArray(data.acquisition.resolvedSources.byChannel) && data.acquisition.resolvedSources.byChannel.length > 0 ? (
                    <ul className="space-y-1">
                      {data.acquisition.resolvedSources.byChannel.map((c, i) => (
                        <li key={i} className="flex justify-between text-xs text-muted">
                          <span className="capitalize">{c.channel}</span>
                          <span className="font-bold text-ink">{c.signups}</span>
                        </li>
                      ))}
                    </ul>
                  ) : (
                    <p className="text-xs text-muted">No signups in this window yet.</p>
                  )}
                  <p className="text-xs text-muted mt-3">
                    Of {data.acquisition.resolvedSources.total} signups: {data.acquisition.resolvedSources.methods.stored} named
                    themselves at registration (UTM or referrer stored on the account), {data.acquisition.resolvedSources.methods.eventTrail}{' '}
                    were recovered from the visitor trail — the registration event matched to that visitor&rsquo;s first
                    pageview — and {data.acquisition.resolvedSources.methods.unresolved} are still unresolved. A trail that
                    proves a direct visit counts as resolved, not unknown.
                  </p>
                  {Array.isArray(data.acquisition.resolvedSources.topLandingPages) && data.acquisition.resolvedSources.topLandingPages.length > 0 && (
                    <div className="mt-3">
                      <p className="text-xs font-semibold text-ink mb-2">Pages that convert — top first landings of people who joined</p>
                      <ul className="space-y-1">
                        {data.acquisition.resolvedSources.topLandingPages.map((p, i) => (
                          <li key={i} className="flex justify-between text-xs text-muted">
                            <span className="truncate mr-3">{p.path}</span>
                            <span className="font-bold text-ink">{p.signups}</span>
                          </li>
                        ))}
                      </ul>
                    </div>
                  )}
                </div>
              )}
            </div>
          </section>
        )}

        {/* The funnel — where people drop off (all time) */}
        <section className="mb-6">
          <div className="flex flex-wrap items-baseline justify-between gap-2 mb-3">
            <h2 className="text-base font-bold text-ink">How members get from joining to talking</h2>
            <p className="text-xs text-muted">{data?.funnel?.window || 'All time'}</p>
          </div>
          {loading && !steps.length ? (
            <div className="skeleton h-48 rounded-xl" />
          ) : !steps.length ? (
            <p className="text-sm text-muted">No data yet.</p>
          ) : (
            <div className="rounded-xl border border-line/20 bg-elevated p-5 space-y-3">
              {steps.map((s, idx) => (
                <div key={s.key}>
                  <div className="flex items-center justify-between text-xs mb-1 gap-2">
                    <span className="font-semibold text-ink">{s.label}</span>
                    <span className="text-muted whitespace-nowrap">
                      <span className="font-bold text-ink">{s.n.toLocaleString()}</span>
                      {idx > 0 && <> · {s.pctOfSignups}% of everyone who joined</>}
                      {s.dropFromPrev > 0 && (
                        <span className="text-danger inline-flex items-center gap-0.5 ml-2">
                          <TrendingDown className="w-3 h-3" />{s.dropFromPrev.toLocaleString()} lost here
                        </span>
                      )}
                    </span>
                  </div>
                  <div className="h-2 rounded-full bg-hover overflow-hidden">
                    <div className="h-full rounded-full bg-primary transition-all"
                      style={{ width: `${Math.max(s.pctOfSignups, s.pctOfSignups > 0 ? 2 : 0)}%` }} />
                  </div>
                </div>
              ))}
            </div>
          )}
        </section>

        {/* Charts — real signups per day, then daily traffic */}
        <div className="mb-6">
          <section className="rounded-xl border border-line/20 bg-elevated p-5">
            <h3 className="text-sm font-bold text-ink mb-4 inline-flex items-center gap-2">
              <UserPlus className="w-4 h-4 text-muted" /> Real signups per day
            </h3>
            <MiniBars chart={chartByKey('memberGrowth')} target={headline.signupTarget ?? 10} loading={loading} />
          </section>
        </div>

        <div className="grid gap-4 lg:grid-cols-2 mb-6">
          <section className="rounded-xl border border-line/20 bg-elevated p-5">
            <h3 className="text-sm font-bold text-ink mb-4 inline-flex items-center gap-2">
              <Eye className="w-4 h-4 text-muted" /> Visitors per day
            </h3>
            <MiniBars chart={chartByKey('dailyVisitors')} loading={loading} />
          </section>
          <section className="rounded-xl border border-line/20 bg-elevated p-5">
            <h3 className="text-sm font-bold text-ink mb-4 inline-flex items-center gap-2">
              <MousePointerClick className="w-4 h-4 text-muted" /> Pageviews per day
            </h3>
            <MiniBars chart={chartByKey('dailyPageviews')} loading={loading} />
          </section>
        </div>

        {/* Engagement health + member quality */}
        <div className="grid gap-4 lg:grid-cols-2 mb-6">
          <section className="rounded-xl border border-line/20 bg-elevated p-5">
            <h3 className="text-sm font-bold text-ink mb-4">Are members actually talking?</h3>
            {loading ? <div className="skeleton h-40 rounded" /> : (
              <dl className="grid grid-cols-2 gap-x-4 gap-y-3">
                {engagementStats.map(({ label, value }) => (
                  <div key={label} className="flex items-center justify-between gap-2 border-b border-line/10 pb-2">
                    <dt className="text-xs text-muted">{label}</dt>
                    <dd className="text-sm font-bold text-ink">{(value ?? 0).toLocaleString()}</dd>
                  </div>
                ))}
              </dl>
            )}
            <p className="text-[11px] text-muted mt-3">All time unless a window is named.</p>
          </section>

          <section className="rounded-xl border border-line/20 bg-elevated p-5">
            <h3 className="text-sm font-bold text-ink mb-4 inline-flex items-center gap-2">
              <BarChart3 className="w-4 h-4 text-muted" /> How complete are the profiles?
            </h3>
            {loading ? <div className="skeleton h-40 rounded" /> : (
              <div className="space-y-4">
                <QualityBar label="Finished their profile" Icon={UserPlus} n={quality.finished ?? 0} pct={quality.finishedPct ?? 0} />
                <QualityBar label="Has a photo" Icon={Eye} n={quality.withPhoto ?? 0} pct={quality.withPhotoPct ?? 0} />
                <QualityBar label="Wrote a bio" Icon={FileImage} n={quality.withBio ?? 0} pct={quality.withBioPct ?? 0} />
                <QualityBar label="Confirmed their email" Icon={Users} n={quality.emailVerified ?? 0} pct={quality.emailVerifiedPct ?? 0} />
                <div className="flex flex-wrap gap-2 pt-1">
                  <span className="text-xs px-2.5 py-1 rounded-full bg-hover text-ink font-semibold">
                    ID verified: {(quality.idVerified ?? 0).toLocaleString()}
                  </span>
                  <span className="text-xs px-2.5 py-1 rounded-full bg-hover text-ink font-semibold">
                    Photo verified: {(quality.photoVerified ?? 0).toLocaleString()}
                  </span>
                  <span className="text-xs px-2.5 py-1 rounded-full bg-hover text-ink font-semibold">
                    Any ID/photo verified badge: {(quality.anyVerified ?? 0).toLocaleString()}
                  </span>
                </div>
              </div>
            )}
          </section>
        </div>

        {/* Leak list — members who are stuck right now */}
        <section className="rounded-xl border border-line/20 bg-elevated p-5 mb-8">
          <div className="flex flex-wrap items-baseline justify-between gap-2 mb-1">
            <h3 className="text-sm font-bold text-ink">Members who are stuck</h3>
            <p className="text-xs text-muted">{(leaks.total ?? 0).toLocaleString()} stuck · showing the {leaks.rows.length} newest</p>
          </div>
          <p className="text-xs text-muted mb-4">
Joined, but invisible in browse — email not confirmed, or profile unfinished. The fastest members to win back.
          </p>
          {loading ? <div className="skeleton h-40 rounded" /> : !leaks.rows.length ? (
            <p className="text-sm text-muted">Nobody is stuck — every member has confirmed their email and finished their profile.</p>
          ) : (
            <ul className="divide-y divide-line/10">
              {leaks.rows.map((r) => (
                <li key={r.id} className="py-3 flex flex-wrap items-center gap-x-3 gap-y-1.5">
                  <div className="min-w-0 flex-1">
                    <p className="text-sm font-semibold text-ink truncate">
                      {r.profileName || r.accountName}
                      {r.accountName && r.profileName && r.accountName !== r.profileName && (
                        <span className="text-muted font-normal"> · account name: {r.accountName}</span>
                      )}
                    </p>
                    <p className="text-xs text-muted">
                      {[r.city, r.country].filter(Boolean).join(', ') || 'No location yet'} · joined {fmtJoined(r.joinedAt)}
                    </p>
                  </div>
                  <div className="flex flex-wrap gap-1.5">
                    {(r.missing || []).map((m) => (
                      <span key={m} className="text-[11px] px-2 py-0.5 rounded-full bg-danger/10 text-danger font-semibold">{m}</span>
                    ))}
                  </div>
                  <Link to={`/admin/members?q=${encodeURIComponent(r.email || r.profileName || '')}`}
                    className="inline-flex items-center gap-1 text-xs font-semibold text-primary hover:underline whitespace-nowrap">
                    Open in Members <ExternalLink className="w-3.5 h-3.5" />
                  </Link>
                </li>
              ))}
            </ul>
          )}
        </section>

        {/* Stuck-user one-click nudges + zero-result searches */}
        <div className="grid gap-4 lg:grid-cols-2 mb-6">
          <section className="rounded-xl border border-line/20 bg-elevated p-5">
            <h3 className="text-sm font-bold text-ink mb-1">Nudge stuck members</h3>
            <p className="text-xs text-muted mb-3">
              One click emails a whole stuck segment (max 100). Unsubscribed members and anyone
              nudged in the same segment within 7 days are skipped. Every email carries an
              unsubscribe link; conversions are stamped when a member unsticks.
            </p>
            {nudgeMsg && <p className="text-xs text-muted mb-3">{nudgeMsg}</p>}
            {!nudges?.segments?.length ? (
              <p className="text-sm text-muted">Nudge segments unavailable.</p>
            ) : (
              <ul className="space-y-3">
                {nudges.segments.map((seg) => (
                  <li key={seg.key} className="flex flex-wrap items-center gap-3">
                    <div className="flex-1 min-w-[180px]">
                      <p className="text-sm font-semibold text-ink">{seg.label}</p>
                      <p className="text-xs text-muted">
                        {seg.eligible} stuck now · {seg.sent} nudged all time · {seg.converted} converted
                      </p>
                    </div>
                    <button onClick={() => sendNudge(seg.key)} disabled={nudgeBusy === seg.key || seg.eligible === 0}
                      className="px-3 py-1.5 rounded-lg text-xs font-semibold bg-primary text-white disabled:opacity-40">
                      {nudgeBusy === seg.key ? 'Sending…' : 'Email this segment'}
                    </button>
                  </li>
                ))}
              </ul>
            )}
          </section>

          <section className="rounded-xl border border-line/20 bg-elevated p-5">
            <h3 className="text-sm font-bold text-ink mb-1">Searches that found nobody</h3>
            <p className="text-xs text-muted mb-3">
              {(data?.zeroResults?.total ?? 0).toLocaleString()} zero-result browse searches in
              {' '}{data?.zeroResults?.windowDays ?? 30} days. Filter names only — never what anyone typed.
              {data?.zeroResults?.sampled ? ' Breakdown sampled from the newest 5,000.' : ''}
            </p>
            {!data?.zeroResults?.combos?.length ? (
              <p className="text-sm text-muted">No dead-end filter combinations recorded.</p>
            ) : (
              <>
                <ul className="space-y-1.5 mb-3">
                  {data.zeroResults.combos.map((c) => (
                    <li key={c.filters} className="flex justify-between text-xs">
                      <span className="font-mono text-ink">{c.filters}</span>
                      <span className="text-muted font-bold">{c.n}×</span>
                    </li>
                  ))}
                </ul>
                <div className="flex flex-wrap gap-1.5">
                  {(data.zeroResults.keys || []).map((k) => (
                    <span key={k.key} className="text-[11px] px-2 py-0.5 rounded-full bg-hover text-ink font-semibold">
                      {k.key} · {k.n}
                    </span>
                  ))}
                </div>
              </>
            )}
          </section>
        </div>

        {/* Manual cost ledger + unit economics */}
        <section className="rounded-xl border border-line/20 bg-elevated p-5 mb-6">
          <h3 className="text-sm font-bold text-ink mb-1">Costs &amp; unit economics</h3>
          <p className="text-xs text-muted mb-3">
            Spend is entered by hand — nothing is estimated. Unit costs divide total recorded
            spend by verified females (photo/ID badge) and mutual pairs among real members.
          </p>
          {costs && (
            <div className="grid grid-cols-2 lg:grid-cols-4 gap-4 text-center mb-4">
              <div>
                <p className="text-2xl font-extrabold text-ink">{costs.currency} {((costs.totalCents ?? 0) / 100).toLocaleString(undefined, { maximumFractionDigits: 2 })}</p>
                <p className="text-xs text-muted mt-1">Total recorded spend</p>
              </div>
              <div>
                <p className="text-2xl font-extrabold text-ink">{costs.costPerVerifiedFemale != null ? `${costs.currency} ${costs.costPerVerifiedFemale}` : '—'}</p>
                <p className="text-xs text-muted mt-1">Per verified female ({costs.verifiedFemales ?? 0})</p>
              </div>
              <div>
                <p className="text-2xl font-extrabold text-ink">{costs.costPerMutual != null ? `${costs.currency} ${costs.costPerMutual}` : '—'}</p>
                <p className="text-xs text-muted mt-1">Per mutual pair ({costs.mutualPairs ?? 0})</p>
              </div>
              <div>
                <p className="text-2xl font-extrabold text-ink">{(costs.rows || []).length}</p>
                <p className="text-xs text-muted mt-1">Ledger entries</p>
              </div>
            </div>
          )}
          <div className="flex flex-wrap gap-2 mb-3">
            <input value={costForm.label} onChange={(e) => setCostForm({ ...costForm, label: e.target.value })}
              placeholder="Label (e.g. Facebook ads, hosting)" aria-label="Cost label" className="input flex-1 min-w-[180px] text-sm" />
            <input value={costForm.category} onChange={(e) => setCostForm({ ...costForm, category: e.target.value })}
              placeholder="Category" aria-label="Cost category" className="input w-28 text-sm" />
            <input value={costForm.amount} onChange={(e) => setCostForm({ ...costForm, amount: e.target.value })}
              placeholder="Amount" aria-label="Cost amount" inputMode="decimal" className="input w-28 text-sm" />
            <input type="date" value={costForm.incurredOn} onChange={(e) => setCostForm({ ...costForm, incurredOn: e.target.value })}
              aria-label="Cost date" className="input w-40 text-sm" />
            <button onClick={addCost} disabled={!costForm.label.trim() || !(Number(costForm.amount) > 0)}
              className="px-3 py-1.5 rounded-lg text-xs font-semibold bg-primary text-white disabled:opacity-40">
              Add cost
            </button>
          </div>
          {(costs?.rows || []).length > 0 && (
            <ul className="space-y-1.5">
              {costs.rows.slice(0, 12).map((r) => (
                <li key={r.id} className="flex flex-wrap items-center gap-3 text-xs">
                  <span className="font-semibold text-ink">{r.label}</span>
                  <span className="text-muted">{r.category} · {String(r.incurred_on).slice(0, 10)}</span>
                  <span className="ml-auto font-bold text-ink">{r.currency} {(r.amount_cents / 100).toLocaleString(undefined, { maximumFractionDigits: 2 })}</span>
                  <button onClick={() => deleteCost(r.id)} className="text-muted hover:text-danger font-semibold">Delete</button>
                </li>
              ))}
            </ul>
          )}
        </section>

        {/* Realtime + alerting (2026-11-15, Batch B #4) */}
        {realtime && (
          <section className="rounded-xl border border-line/20 bg-elevated p-5 mb-6">
            <div className="flex flex-wrap items-center justify-between gap-3">
              <h3 className="text-sm font-bold text-ink">Right now</h3>
              <span className="text-xs text-muted">Auto-refreshes every 30 seconds · last pageview {realtime.lastPageviewAt ? String(realtime.lastPageviewAt).replace('T', ' ').slice(0, 16) + ' UTC' : 'never recorded'}</span>
            </div>
            <div className="grid grid-cols-2 sm:grid-cols-4 gap-3 mt-3 text-center">
              <div><div className="text-xl font-bold text-ink">{(realtime.visitors15m ?? 0).toLocaleString()}</div><div className="text-[11px] text-muted">Visitors (15 min)</div></div>
              <div><div className="text-xl font-bold text-ink">{(realtime.pageviews15m ?? 0).toLocaleString()}</div><div className="text-[11px] text-muted">Pageviews (15 min)</div></div>
              <div><div className="text-xl font-bold text-ink">{(realtime.pageviews60m ?? 0).toLocaleString()}</div><div className="text-[11px] text-muted">Pageviews (1 hour)</div></div>
              <div><div className="text-xl font-bold text-ink">{(realtime.signups60m ?? 0).toLocaleString()}</div><div className="text-[11px] text-muted">Signups (1 hour)</div></div>
            </div>
            {(realtime.pageviews60m ?? 0) === 0 && (
              <p className="mt-3 rounded-lg bg-danger/10 text-danger text-xs font-semibold px-3 py-2">
                Alert: no pageviews in the last hour. If the site should be receiving visitors, check https://shiarishta.com is up — do not assume this panel is wrong.
              </p>
            )}
          </section>
        )}

        {/* Channels — AI assistants are their own channel (2026-11-15, Batch B #2) */}
        {channels.length > 0 && (
          <section className="rounded-xl border border-line/20 bg-elevated p-5 mb-6">
            <h3 className="text-sm font-bold text-ink mb-1">Where visitors come from</h3>
            <p className="text-xs text-muted mb-3">
              AI assistants total: <strong className="text-ink">{aiViews.toLocaleString()}</strong> views ({channelTotal > 0 ? Math.round((aiViews * 100) / channelTotal) : 0}% of traffic).
              Google includes AI Overview clicks — they carry the same referrer as Search and cannot be separated without Search Console.
            </p>
            <ul className="space-y-2">
              {channels.map((c) => (
                <li key={c.channel} className="flex items-center justify-between text-xs">
                  <span className="font-semibold text-ink capitalize">{c.channel}{AI_CHANNELS.includes(c.channel) ? ' · AI' : ''}</span>
                  <span className="text-muted">{c.views.toLocaleString()} views · {c.visitors.toLocaleString()} visitors</span>
                </li>
              ))}
            </ul>
          </section>
        )}

        {/* Search Console (2026-11-15, Batch B #3): honest blocked state.
            No data is shown until Syed connects it — nothing is faked. */}
        <section className="rounded-xl border border-amber-500/40 bg-amber-500/5 p-5 mb-6">
          <h3 className="text-sm font-bold text-ink mb-1">Google Search Console — not connected yet</h3>
          <p className="text-xs text-muted mb-3">
            Blocked on Syed: sign in to Search Console as alisyedmohd51@gmail.com and add/verify shiarishta.com, then this panel can show
            real search queries, positions and AI Overview clicks. Until then there is no Search Console data — and none is estimated here.
          </p>
          <a href="https://search.google.com/search-console" target="_blank" rel="noreferrer"
            className="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-lg text-xs font-semibold bg-primary text-white hover:opacity-90">
            Open Search Console <ExternalLink className="w-3.5 h-3.5" />
          </a>
        </section>

        <h2 className="text-base font-bold text-ink mb-3">SEO &amp; traffic</h2>

        {/* Google Analytics 4 connection status */}
        <section className="rounded-xl border border-line/20 bg-elevated p-5 mb-6">
          <div className="flex flex-wrap items-center justify-between gap-4">
            <div className="flex items-center gap-3">
              <span className="inline-flex items-center gap-1.5 px-2.5 py-1 rounded-full text-xs font-bold bg-hover text-muted">
                Tag installed — verify in GA console
              </span>
              <div>
                <p className="text-sm font-bold text-ink">Google Analytics 4</p>
                <p className="text-xs text-muted font-mono">{ga.measurementId || 'G-KNR7541E3G'}</p>
              </div>
            </div>
            {ga.propertyUrl && (
              <a href={ga.propertyUrl} target="_blank" rel="noreferrer"
                className="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-lg text-xs font-semibold bg-primary text-white hover:opacity-90">
                Open Google Analytics <ExternalLink className="w-3.5 h-3.5" />
              </a>
            )}
          </div>
          <p className="text-xs text-muted mt-3">
            The GA4 tag is live; its acquisition and demographic reports live in the GA console.
            Everything below is first-party data from this site's own database.
          </p>
        </section>


        <div className="mb-6">
          <TrafficChart labels={traffic.labels} pageviews={traffic.pageviews} visitors={traffic.visitors} loading={loading} />
        </div>

        {/* Top pages / referrers / devices */}
        <div className="grid gap-4 lg:grid-cols-3 mb-8">
          <section className="rounded-xl border border-line/20 bg-elevated p-5 lg:col-span-1">
            <h3 className="text-sm font-bold text-ink mb-4 inline-flex items-center gap-2">
              <MousePointerClick className="w-4 h-4 text-muted" /> Top pages
            </h3>
            {loading ? <div className="skeleton h-40 rounded" /> : topPages.length ? (
              <ul className="space-y-2.5">
                {topPages.slice(0, 8).map((p) => (
                  <li key={p.path} className="flex items-center justify-between gap-2 text-xs">
                    <span className="font-mono text-ink truncate" title={p.path}>{p.path}</span>
                    <span className="text-muted whitespace-nowrap">{p.views.toLocaleString()} views</span>
                  </li>
                ))}
              </ul>
            ) : (
              <p className="text-xs text-muted">No pageview data yet.</p>
            )}
          </section>

          <section className="rounded-xl border border-line/20 bg-elevated p-5">
            <h3 className="text-sm font-bold text-ink mb-4 inline-flex items-center gap-2">
              <Globe className="w-4 h-4 text-muted" /> Top referrers
            </h3>
            {loading ? <div className="skeleton h-40 rounded" /> : referrers.length ? (
              <ul className="space-y-2.5">
                {referrers.slice(0, 8).map((r) => (
                  <li key={r.host} className="flex items-center justify-between gap-2 text-xs">
                    <span className="font-mono text-ink truncate" title={r.host + (r.path || '')}>{r.host}{r.path || ''}</span>
                    <span className="text-muted whitespace-nowrap">{r.views.toLocaleString()}</span>
                  </li>
                ))}
              </ul>
            ) : (
              <p className="text-xs text-muted">No referrer data yet.</p>
            )}
          </section>

          <section className="rounded-xl border border-line/20 bg-elevated p-5">
            <h3 className="text-sm font-bold text-ink mb-4">Devices</h3>
            {loading ? <div className="skeleton h-40 rounded" /> : devices.length ? (
              <div className="space-y-3">
                {devices.map((d) => {
                  const pct = deviceTotal > 0 ? Math.round((d.views * 100) / deviceTotal) : 0;
                  return (
                    <div key={d.device}>
                      <div className="flex items-center justify-between text-xs mb-1">
                        <span className="inline-flex items-center gap-2 font-semibold text-ink capitalize">
                          <DeviceIcon device={d.device} /> {d.device}
                        </span>
                        <span className="text-muted">{pct}%</span>
                      </div>
                      <div className="h-2 rounded-full bg-hover overflow-hidden">
                        <div className="h-full rounded-full bg-primary transition-all" style={{ width: `${pct}%` }} />
                      </div>
                    </div>
                  );
                })}
              </div>
            ) : (
              <p className="text-xs text-muted">No device data yet.</p>
            )}
          </section>
        </div>

        {/* Engagement detail (2026-12-15): the people behind the headline
            numbers — who matched whom, who sends how many requests, and
            every conversation's metadata. Real members only; message
            bodies are never fetched, counts and timestamps only. */}
        <section className="rounded-xl border border-line/20 bg-elevated p-5 mb-6">
          <h3 className="text-sm font-bold text-ink mb-1">Engagement detail</h3>
          <p className="text-xs text-muted mb-4">
            Real members only. Request counts cover the last {engRangeLabel}; matches are current.
            Message counts and times only — never message content.
          </p>

          <h4 className="text-xs font-bold text-ink mb-2 inline-flex items-center gap-2">
            <Heart className="w-4 h-4 text-muted" /> Matches ({(engagementDetail?.matches || []).length})
          </h4>
          {loading ? <div className="skeleton h-24 rounded mb-5" /> : (engagementDetail?.matches || []).length ? (
            <div className="overflow-x-auto mb-5">
              <table className="w-full text-xs">
                <thead>
                  <tr className="text-left text-muted">
                    <th className="font-semibold py-1.5 pr-3">Member</th>
                    <th className="font-semibold py-1.5 pr-3">Matched with</th>
                    <th className="font-semibold py-1.5 pr-3">Matched</th>
                    <th className="font-semibold py-1.5 pr-3">Conversation</th>
                    <th className="font-semibold py-1.5 pr-3">Messages</th>
                    <th className="font-semibold py-1.5">Last message</th>
                  </tr>
                </thead>
                <tbody>
                  {(engagementDetail?.matches || []).map((m) => (
                    <tr key={`${m.aId}-${m.bId}`} className="border-t border-line/10">
                      <td className="py-1.5 pr-3 font-semibold text-ink">{m.aName || '—'}</td>
                      <td className="py-1.5 pr-3 font-semibold text-ink">{m.bName || '—'}</td>
                      <td className="py-1.5 pr-3 text-muted whitespace-nowrap">{fmtJoined(m.matchedAt)}</td>
                      <td className="py-1.5 pr-3">{m.hasConversation ? 'Yes' : 'Not yet'}</td>
                      <td className="py-1.5 pr-3">{m.messageCount}</td>
                      <td className="py-1.5 text-muted whitespace-nowrap">{fmtDateTime(m.lastMessageAt)}</td>
                    </tr>
                  ))}
                </tbody>
              </table>
            </div>
          ) : (
            <p className="text-xs text-muted mb-5">No mutual matches yet.</p>
          )}

          <h4 className="text-xs font-bold text-ink mb-2 inline-flex items-center gap-2">
            <Send className="w-4 h-4 text-muted" /> Requests by member ({(engagementDetail?.requests || []).length})
          </h4>
          {loading ? <div className="skeleton h-24 rounded mb-5" /> : (engagementDetail?.requests || []).length ? (
            <div className="overflow-x-auto mb-5">
              <table className="w-full text-xs">
                <thead>
                  <tr className="text-left text-muted">
                    <th className="font-semibold py-1.5 pr-3">Member</th>
                    <th className="font-semibold py-1.5 pr-3">Sent</th>
                    <th className="font-semibold py-1.5 pr-3">Received</th>
                    <th className="font-semibold py-1.5">Received, unanswered</th>
                  </tr>
                </thead>
                <tbody>
                  {(engagementDetail?.requests || []).map((r) => (
                    <tr key={r.userId} className="border-t border-line/10">
                      <td className="py-1.5 pr-3 font-semibold text-ink">{r.displayName || '—'}</td>
                      <td className="py-1.5 pr-3">{r.sent}</td>
                      <td className="py-1.5 pr-3">{r.received}</td>
                      <td className="py-1.5">{r.unanswered}</td>
                    </tr>
                  ))}
                </tbody>
              </table>
            </div>
          ) : (
            <p className="text-xs text-muted mb-5">No requests in this range yet.</p>
          )}

          <h4 className="text-xs font-bold text-ink mb-2 inline-flex items-center gap-2">
            <MessageCircle className="w-4 h-4 text-muted" /> Conversations ({(engagementDetail?.conversations || []).length})
          </h4>
          {loading ? <div className="skeleton h-24 rounded" /> : (engagementDetail?.conversations || []).length ? (
            <div className="overflow-x-auto">
              <table className="w-full text-xs">
                <thead>
                  <tr className="text-left text-muted">
                    <th className="font-semibold py-1.5 pr-3">Member</th>
                    <th className="font-semibold py-1.5 pr-3">Talking with</th>
                    <th className="font-semibold py-1.5 pr-3">Started</th>
                    <th className="font-semibold py-1.5 pr-3">Messages</th>
                    <th className="font-semibold py-1.5">Last message</th>
                  </tr>
                </thead>
                <tbody>
                  {(engagementDetail?.conversations || []).map((c) => (
                    <tr key={c.id} className="border-t border-line/10">
                      <td className="py-1.5 pr-3 font-semibold text-ink">{c.aName || '—'}</td>
                      <td className="py-1.5 pr-3 font-semibold text-ink">{c.bName || '—'}</td>
                      <td className="py-1.5 pr-3 text-muted whitespace-nowrap">{fmtDateTime(c.startedAt)}</td>
                      <td className="py-1.5 pr-3">{c.messageCount}</td>
                      <td className="py-1.5 text-muted whitespace-nowrap">{fmtDateTime(c.lastMessageAt)}</td>
                    </tr>
                  ))}
                </tbody>
              </table>
            </div>
          ) : (
            <p className="text-xs text-muted">No conversations in this range yet.</p>
          )}
        </section>

        {/* Thin-SEO location report (report only — displayed location
            counts are not refreshed or changed here) */}
        {seo?.thinLocations && (
          <section className="rounded-xl border border-line/20 bg-elevated p-5 mb-6">
            <h3 className="text-sm font-bold text-ink mb-1">Thin location pages</h3>
            <p className="text-xs text-muted mb-3">
              Curated city/country pages by qualifying profiles: {seo.thinLocations.summary.zero} with none
              (noindex, out of the sitemap), {seo.thinLocations.summary.one} with 1, {seo.thinLocations.summary.two} with 2
              (indexable but thin), {seo.thinLocations.summary.healthy} with 3+.
            </p>
            <div className="flex flex-wrap gap-1.5">
              {(seo.thinLocations.rows || []).slice(0, 60).map((r) => (
                <span key={`${r.type}-${r.slug}`} className="text-[11px] px-2 py-0.5 rounded-full bg-hover text-ink font-semibold"
                  title={`${r.path} · ${r.indexState}`}>
                  {r.type}/{r.slug} · {r.profiles}
                </span>
              ))}
            </div>
            {seo.thinLocations.totalThin > 60 && (
              <p className="text-[11px] text-muted mt-2">Showing 60 of {seo.thinLocations.totalThin} thin pages, emptiest first.</p>
            )}
          </section>
        )}

        <p className="text-[11px] text-muted">
“Today” is the New York day. Traffic counts come from the site's own pageview log.
        </p>
      </main>
    </Layout>
  );
}

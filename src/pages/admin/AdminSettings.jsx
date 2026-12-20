import { useState, useEffect, useCallback } from 'react';
import { Link } from 'react-router-dom';
import Layout from '@/layouts/AdminLayout';
import { http } from '@/lib/api/transport';
import AiSettingsPanel from './AiSettingsPanel';
import {
  Settings, Users, Target, Sprout, BookOpen, Zap, Share2,
  Loader2, CheckCircle2, AlertCircle, ArrowRight, TrendingUp, Heart, HeartHandshake,
  ShieldCheck,
} from 'lucide-react';

/**
 * Site settings — the ONE home for behaviour an admin can change with no
 * code change and no deploy (Syed's order, 2026-11-23: flipping the
 * profile listing order took a code change plus a ~35-minute deploy,
 * which "doesn't make any sense"). Values live server-side in
 * app_settings (php-api/lib/siteSettings.php); this page edits them via
 * GET/PUT /api/admin/site-settings. Specialist editors that predate this
 * page (social publishing) are linked, not duplicated.
 *
 * New behaviour toggles belong HERE, as their own card, not in code.
 */

const ORDER_OPTIONS = [
  {
    value: 'latest',
    title: 'Latest first — seeded included',
    body: 'The directory, the homepage strip and both apps show the newest profiles first, whatever kind they are. A profile seeded today appears at the top alongside real members who joined today.',
  },
  {
    value: 'real_first',
    title: 'Real members first',
    body: 'Real members first, newest first; seeded profiles only after every real member. The directory looks fuller only once the real roster is exhausted.',
  },
];

const NUMERIC_FIELDS = ['signupTarget', 'seederDailyCount', 'seederFemaleCount', 'blogPostsPerDay', 'blogQueueTarget', 'matchmakerRetentionDays', 'verificationPendingCap'];

function fmtWhen(s) {
  if (!s) return null;
  const d = new Date(`${s.replace(' ', 'T')}Z`);
  return Number.isNaN(d.getTime()) ? String(s) : d.toLocaleString();
}

function CardMsg({ msg }) {
  if (!msg) return null;
  return (
    <div className={`mt-3 flex items-center gap-2 rounded-lg px-3 py-2 text-sm ${msg.ok ? 'bg-success/10 text-success' : 'bg-danger/10 text-danger'}`}>
      {msg.ok ? <CheckCircle2 className="w-4 h-4 shrink-0" /> : <AlertCircle className="w-4 h-4 shrink-0" />}
      <span>{msg.text}</span>
    </div>
  );
}

function Card({ icon: Icon, title, blurb, children, onSave, saving, msg, saveLabel = 'Save' }) {
  return (
    <section className="rounded-xl border border-line/20 bg-elevated p-5 mb-8">
      <h2 className="text-base font-bold text-ink mb-1 flex items-center gap-2">
        <Icon className="w-4 h-4 text-primary" /> {title}
      </h2>
      <p className="text-xs text-muted mb-4">{blurb}</p>
      {children}
      <div className="mt-4">
        <button
          type="button"
          onClick={onSave}
          disabled={saving}
          className="inline-flex items-center gap-1.5 px-4 py-2 rounded-lg text-sm font-semibold bg-primary text-white disabled:opacity-50"
        >
          {saving && <Loader2 className="w-4 h-4 animate-spin" />}
          {saveLabel}
        </button>
      </div>
      <CardMsg msg={msg} />
    </section>
  );
}

function NumberField({ label, value, onChange, min, max, hint }) {
  return (
    <label className="block">
      <span className="block text-sm font-semibold text-ink mb-1">{label}</span>
      <input
        type="number"
        min={min}
        max={max}
        value={value}
        onChange={(e) => onChange(e.target.value)}
        className="w-28 rounded-lg border border-line/30 bg-elevated px-3 py-2 text-sm text-ink"
      />
      {hint && <span className="block text-xs text-muted mt-1">{hint}</span>}
    </label>
  );
}

function ToggleField({ label, body, checked, onChange, disabled = false }) {
  return (
    <label className={`flex gap-3 items-start ${disabled ? 'opacity-60' : 'cursor-pointer'}`}>
      <input
        type="checkbox"
        checked={checked}
        onChange={(e) => onChange(e.target.checked)}
        disabled={disabled}
        className="mt-1 shrink-0"
      />
      <span>
        <span className="block text-sm font-semibold text-ink">{label}</span>
        <span className="block text-xs text-muted mt-0.5">{body}</span>
      </span>
    </label>
  );
}

export default function AdminSettings() {
  const [s, setS] = useState(null);
  const [updatedAt, setUpdatedAt] = useState(null);
  const [loadError, setLoadError] = useState('');
  const [cardState, setCardState] = useState({}); // key -> {saving, msg}

  const load = useCallback(async () => {
    try {
      const res = await http.get('/api/admin/site-settings');
      setS({
        profileListingOrder: res?.profileListingOrder === 'real_first' ? 'real_first' : 'latest',
        signupTarget: String(res?.signupTarget ?? 10),
        matchmakerRetentionDays: String(res?.matchmakerRetentionDays ?? 60),
        verificationPendingCap: String(res?.verificationPendingCap ?? 3),
        seederEnabled: !!res?.seederEnabled,
        seederDailyCount: String(res?.seederDailyCount ?? 5),
        seederFemaleCount: String(res?.seederFemaleCount ?? 4),
        blogPostsPerDay: String(res?.blogPostsPerDay ?? 3),
        blogQueueTarget: String(res?.blogQueueTarget ?? 90),
        weeklyDigestEnabled: !!res?.weeklyDigestEnabled,
        communitySeederEnabled: !!res?.communitySeederEnabled,
        communitySeederStopped: res?.communitySeederStopped === true,
        // !== false: a server that predates these fields must read as ON
        // (the surfaces' shipped default), never as silently off.
        heroSearchEnabled: res?.heroSearchEnabled !== false,
        trustStripEnabled: res?.trustStripEnabled !== false,
        verifyBannerEnabled: res?.verifyBannerEnabled !== false,
        // interestRequireVerified defaults OFF (the 2026-11-30 softened
        // gate), so it loads with === true, not !== false.
        interestRequireVerified: res?.interestRequireVerified === true,
        interestNudgeEnabled: res?.interestNudgeEnabled !== false,
        // Matches-only presence defaults ON (Syed's 2026-12-17 request).
        presenceMatchesEnabled: res?.presenceMatchesEnabled !== false,
        // Contact sharing between matches defaults ON (Syed's 2026-12-18 fix).
        contactSharingMatchesEnabled: res?.contactSharingMatchesEnabled !== false,
        // New-message notification emails default ON (2026-12-20).
        messageEmailNotificationsEnabled: res?.messageEmailNotificationsEnabled !== false,
        // Matching batch (2026-12-09): all three default ON, so they
        // load with !== false like the other on-by-default surfaces.
        waitingInterestsBannerEnabled: res?.waitingInterestsBannerEnabled !== false,
        activeSuggestionsEnabled: res?.activeSuggestionsEnabled !== false,
        photoNudgeEnabled: res?.photoNudgeEnabled !== false,
        // Facts-first defaults ON (the shipped default), so it loads
        // with !== false like the other on-by-default surfaces.
        aiFactsFirstEnabled: res?.aiFactsFirstEnabled !== false,
        // Phase 1.3/1.4 read-only live values from the same payload:
        // blog counts from the ONE blogCounts() query, and the published
        // completeness formula. Display only — never saved back.
        blogCounts: res?.blogCounts || null,
        blogDuplicateScheduledTitles: res?.blogDuplicateScheduledTitles || [],
        completenessFormula: res?.completenessFormula || '',
      });
      setUpdatedAt(res?.updatedAt || null);
    } catch (e) {
      setLoadError(e?.message || 'Could not load site settings.');
    }
  }, []);

  useEffect(() => { load(); }, [load]);

  const set = (field, value) => setS((prev) => (prev ? { ...prev, [field]: value } : prev));

  const saveCard = async (key, fields) => {
    setCardState((p) => ({ ...p, [key]: { saving: true, msg: null } }));
    try {
      const body = {};
      for (const f of fields) {
        body[f] = NUMERIC_FIELDS.includes(f) ? parseInt(s[f], 10) : s[f];
      }
      await http.put('/api/admin/site-settings', body);
      setCardState((p) => ({ ...p, [key]: { saving: false, msg: { ok: true, text: 'Saved — live within about a minute, no deploy.' } } }));
      load();
    } catch (e) {
      setCardState((p) => ({ ...p, [key]: { saving: false, msg: { ok: false, text: e?.message || 'Could not save. Try again.' } } }));
    }
  };

  const cs = (key) => cardState[key] || { saving: false, msg: null };

  return (
    <Layout>
      <div className="max-w-5xl mx-auto px-4 sm:px-6 py-6">
        <div className="flex items-center gap-3 mb-1">
          <Settings className="w-6 h-6" />
          <h1 className="text-xl font-bold">Settings</h1>
        </div>
        <p className="text-sm text-muted mb-6">
          Site behaviour you can change right here. Changes take effect on their own — no code, no deploy.
          {updatedAt && <> Last changed {fmtWhen(updatedAt)}.</>}
        </p>

        {loadError && (
          <div className="mb-4 flex items-center gap-2 rounded-lg px-3 py-2 text-sm bg-danger/10 text-danger">
            <AlertCircle className="w-4 h-4 shrink-0" /> <span>{loadError}</span>
          </div>
        )}

        {!s ? (
          <p className="flex items-center gap-2 text-sm text-muted"><Loader2 className="w-4 h-4 animate-spin" /> Loading…</p>
        ) : (
          <>
            <Card
              icon={Users}
              title="Profile listing order"
              blurb="How the public directory and the homepage profile strip are ordered. Match suggestions and member counts are unaffected — seeded profiles are never suggested as matches and never counted as real members, whichever order you pick."
              onSave={() => saveCard('listing', ['profileListingOrder'])}
              saving={cs('listing').saving}
              msg={cs('listing').msg}
              saveLabel="Save order"
            >
              <div className="space-y-3" role="radiogroup" aria-label="Profile listing order">
                {ORDER_OPTIONS.map((opt) => (
                  <label
                    key={opt.value}
                    className={`flex gap-3 rounded-lg border p-3.5 cursor-pointer transition-colors ${s.profileListingOrder === opt.value ? 'border-primary/60 bg-primary/5' : 'border-line/20 hover:border-line/40'}`}
                  >
                    <input
                      type="radio"
                      name="profile-listing-order"
                      value={opt.value}
                      checked={s.profileListingOrder === opt.value}
                      onChange={() => set('profileListingOrder', opt.value)}
                      className="mt-1 shrink-0"
                    />
                    <span>
                      <span className="block text-sm font-semibold text-ink">{opt.title}</span>
                      <span className="block text-xs text-muted mt-0.5">{opt.body}</span>
                    </span>
                  </label>
                ))}
              </div>
            </Card>

            <Card
              icon={TrendingUp}
              title="Conversion & growth"
              blurb="The visitor-facing surfaces from the 2026-11-29 conversion batch. Each one can be switched off here — no code, no deploy."
              onSave={() => saveCard('conversion', ['heroSearchEnabled', 'trustStripEnabled', 'verifyBannerEnabled'])}
              saving={cs('conversion').saving}
              msg={cs('conversion').msg}
            >
              <div className="space-y-4">
                <ToggleField
                  label="Hero search (search-first entry)"
                  body="The 'Start with who you are looking for' search on the homepage and landing pages. It lands guests on browse already filtered to their search."
                  checked={s.heroSearchEnabled}
                  onChange={(v) => set('heroSearchEnabled', v)}
                />
                <ToggleField
                  label="Trust strip"
                  body="The photo-privacy / family / verified-members strip on the homepage and landing pages."
                  checked={s.trustStripEnabled}
                  onChange={(v) => set('trustStripEnabled', v)}
                />
                <ToggleField
                  label="Verify-email banner"
                  body="The reminder banner signed-in members see until they verify their email. Turning it off stops the nagging everywhere at once."
                  checked={s.verifyBannerEnabled}
                  onChange={(v) => set('verifyBannerEnabled', v)}
                />
              </div>
            </Card>

            <Card
              icon={Heart}
              title="Matches & interests"
              blurb="The 2026-11-30 zero-mutual fix: interests are the top of the match funnel, so the gate and the reminders live here — not in code."
              onSave={() => saveCard('matches', ['interestRequireVerified', 'interestNudgeEnabled', 'presenceMatchesEnabled', 'contactSharingMatchesEnabled', 'messageEmailNotificationsEnabled'])}
              saving={cs('matches').saving}
              msg={cs('matches').msg}
            >
              <div className="space-y-4">
                <ToggleField
                  label="Require verified email to send interests"
                  body="OFF (the current rule): any signed-in member can express interest; email verification is still required before messaging, and members can refuse unverified senders in their own settings. ON restores the pre-2026-11-30 gate, under which half of all members could not send a single interest."
                  checked={s.interestRequireVerified}
                  onChange={(v) => set('interestRequireVerified', v)}
                />
                <ToggleField
                  label="Interest-waiting reminder emails"
                  body="The daily recovery run emails members who received an interest from a real member and never responded — naming who is waiting (day 1, day 3, then weekly) until they respond or pass. Respects each member's own email preferences."
                  checked={s.interestNudgeEnabled}
                  onChange={(v) => set('interestNudgeEnabled', v)}
                />
                <ToggleField
                  label="Online status & last seen for matches"
                  body="ON (Syed's 2026-12-17 rule): a member's online status and last seen show ONLY to their mutual matches — on the profile and in the chat header. Nobody else receives the timestamp at all. OFF hides presence from everyone, matches included."
                  checked={s.presenceMatchesEnabled}
                  onChange={(v) => set('presenceMatchesEnabled', v)}
                />
                <ToggleField
                  label="Contact sharing between matches"
                  body="ON (default, Syed's 2026-12-18 fix): once two members have matched (mutual interest), they may share contact details — email, phone, social handles — inside their conversation, as the removal notice always promised. OFF: contact details are removed from every chat message, matched or not. The polite-unmatch note always strips contact details either way."
                  checked={s.contactSharingMatchesEnabled}
                  onChange={(v) => set('contactSharingMatchesEnabled', v)}
                />
                <ToggleField
                  label="New-message notification emails"
                  body="ON (default, Syed's 2026-12-20 order): when a member receives a message, they get an email saying only that they have a new message — the sender's name and a link to the conversation, NEVER the message text itself, in the subject or the body. Each member's own Settings → Notifications email toggle still applies. OFF stops these emails for everyone at once; in-app notifications are unaffected."
                  checked={s.messageEmailNotificationsEnabled}
                  onChange={(v) => set('messageEmailNotificationsEnabled', v)}
                />
              </div>
            </Card>

            <Card
              icon={HeartHandshake}
              title="Matching"
              blurb="The 2026-12-09 matching batch: getting real members in front of each other instead of letting interests sit unanswered. Each surface can be switched off here — no code, no deploy."
              onSave={() => saveCard('matching', ['waitingInterestsBannerEnabled', 'activeSuggestionsEnabled', 'photoNudgeEnabled'])}
              saving={cs('matching').saving}
              msg={cs('matching').msg}
            >
              <div className="space-y-4">
                <ToggleField
                  label="Waiting-interests banner"
                  body="The dashboard banner that tells a signed-in member how many people are waiting for their response, linking straight to their Requests. Only shows when someone is actually waiting."
                  checked={s.waitingInterestsBannerEnabled}
                  onChange={(v) => set('waitingInterestsBannerEnabled', v)}
                />
                <ToggleField
                  label="Active-member suggestions"
                  body="After a member sends an interest, suggest up to three real members who were active in the last 7 days and have not been contacted yet — and rotate the First Connections / New This Week suggestions toward recently active members so the same few profiles are not always on top. Already-contacted members are excluded from suggestions either way."
                  checked={s.activeSuggestionsEnabled}
                  onChange={(v) => set('activeSuggestionsEnabled', v)}
                />
                {s.completenessFormula && (
                  <p className="text-xs text-muted rounded-lg border border-line/20 bg-hover/40 p-3">
                    <strong className="text-ink">Completeness formula (published, Phase 1.4):</strong> {s.completenessFormula}
                  </p>
                )}
                <ToggleField
                  label="Photo nudge before sending"
                  body="Once per session, a member with no photo of their own who is about to send an interest is told profiles with a photo get far more responses — with an Add a photo button and a Send anyway button. It never blocks a send."
                  checked={s.photoNudgeEnabled}
                  onChange={(v) => set('photoNudgeEnabled', v)}
                />
              </div>
            </Card>

            <Card
              icon={Users}
              title="Matchmaker submissions"
              blurb="How long a submitted profile is kept while it waits for the subject's confirmation and your review, before it is deleted automatically."
              onSave={() => saveCard('matchmaker', ['matchmakerRetentionDays'])}
              saving={cs('matchmaker').saving}
              msg={cs('matchmaker').msg}
            >
              <NumberField
                label="Keep pending submissions for (days)"
                value={s.matchmakerRetentionDays}
                onChange={(v) => set('matchmakerRetentionDays', v)}
                min={1}
                max={365}
                hint="Covers unconfirmed submissions and confirmed ones still awaiting review. The subject's confirmation email states this number."
              />
            </Card>

            <Card
              icon={ShieldCheck}
              title="Verification uploads"
              blurb="How many selfie / ID submissions one member may have waiting for review at once. Reviewed submissions free their slot. Uploads are also byte-checked server-side — only real JPEG, PNG or WebP images are accepted."
              onSave={() => saveCard('verification', ['verificationPendingCap'])}
              saving={cs('verification').saving}
              msg={cs('verification').msg}
            >
              <NumberField
                label="Max pending submissions per member"
                value={s.verificationPendingCap}
                onChange={(v) => set('verificationPendingCap', v)}
                min={1}
                max={20}
                hint="Default 3. A member at the cap is told politely to wait for a review before sending more."
              />
            </Card>

            <Card
              icon={Target}
              title="Goals"
              blurb="The daily signup target the Overview and Analytics pages measure against."
              onSave={() => saveCard('goals', ['signupTarget'])}
              saving={cs('goals').saving}
              msg={cs('goals').msg}
            >
              <NumberField
                label="Real signups per day — target"
                value={s.signupTarget}
                onChange={(v) => set('signupTarget', v)}
                min={1}
                max={50}
              />
            </Card>

            <Card
              icon={Sprout}
              title="Profile seeder"
              blurb="The daily seeder that adds sample profiles so the directory never looks empty. Turning it off stops new seeded profiles from the next run — existing ones stay. Pausing this used to need a code change; now it's this switch."
              onSave={() => saveCard('seeder', ['seederEnabled', 'seederDailyCount', 'seederFemaleCount'])}
              saving={cs('seeder').saving}
              msg={cs('seeder').msg}
            >
              <div className="space-y-4">
                <ToggleField
                  label="Seeder on"
                  body="When off, the daily run skips and adds nothing."
                  checked={s.seederEnabled}
                  onChange={(v) => set('seederEnabled', v)}
                />
                <div className="flex gap-6 flex-wrap">
                  <NumberField
                    label="Profiles per day"
                    value={s.seederDailyCount}
                    onChange={(v) => set('seederDailyCount', v)}
                    min={0}
                    max={20}
                  />
                  <NumberField
                    label="Of those, female"
                    value={s.seederFemaleCount}
                    onChange={(v) => set('seederFemaleCount', v)}
                    min={0}
                    max={20}
                    hint="The rest are male. Cannot exceed the daily total."
                  />
                </div>
              </div>
            </Card>

            <Card
              icon={BookOpen}
              title="Blog publishing"
              blurb="How fast the blog machine runs. Posts per day uses the fixed publish slots (morning / afternoon / night UTC); the queue target is how many scheduled posts the daily workflow keeps stocked."
              onSave={() => saveCard('blog', ['blogPostsPerDay', 'blogQueueTarget'])}
              saving={cs('blog').saving}
              msg={cs('blog').msg}
            >
              <div className="flex gap-6 flex-wrap">
                <label className="block">
                  <span className="block text-sm font-semibold text-ink mb-1">Posts per day</span>
                  <select
                    value={s.blogPostsPerDay}
                    onChange={(e) => set('blogPostsPerDay', e.target.value)}
                    className="w-28 rounded-lg border border-line/30 bg-elevated px-3 py-2 text-sm text-ink"
                  >
                    <option value="1">1</option>
                    <option value="2">2</option>
                    <option value="3">3</option>
                  </select>
                </label>
                <NumberField
                  label="Scheduled queue target"
                  value={s.blogQueueTarget}
                  onChange={(v) => set('blogQueueTarget', v)}
                  min={0}
                  max={300}
                  hint="Default 90 — about 30 days of posts."
                />
              </div>
              {s.blogCounts && (
                <p className="text-xs text-muted mt-3">
                  Live now (one count, same as the dashboard and Blog admin): {s.blogCounts.scheduled} scheduled
                  · {s.blogCounts.published} published · {s.blogCounts.drafts} drafts.
                </p>
              )}
              {(s.blogDuplicateScheduledTitles || []).length > 0 && (
                <p className="text-xs text-warning mt-2" role="alert">
                  Duplicate scheduled titles in the queue: {s.blogDuplicateScheduledTitles.map((d) => `“${d.title}” ×${d.count}`).join('; ')} — retitle or unschedule one of each pair in Blog admin.
                </p>
              )}
            </Card>

            <Card
              icon={Zap}
              title="Automations"
              blurb="Background jobs that run on their own schedule. Switching one off takes effect on its next run."
              onSave={() => saveCard('automations', s.communitySeederStopped ? ['weeklyDigestEnabled'] : ['weeklyDigestEnabled', 'communitySeederEnabled'])}
              saving={cs('automations').saving}
              msg={cs('automations').msg}
            >
              <div className="space-y-4">
                <ToggleField
                  label="Weekly digest email"
                  body="The Sunday email to members (and guest-lead alerts when new profiles joined that week)."
                  checked={s.weeklyDigestEnabled}
                  onChange={(v) => set('weeklyDigestEnabled', v)}
                />
                <ToggleField
                  label="Community seeder"
                  body={s.communitySeederStopped
                    ? 'Stopped in code on 17 Dec 2026 — it was posting as invented members, so the cron hard-refuses to run. This switch no longer controls it; restarting would need a deliberate code change.'
                    : 'Adds sample community posts daily so the rooms don\'t look empty.'}
                  checked={s.communitySeederStopped ? false : s.communitySeederEnabled}
                  onChange={(v) => set('communitySeederEnabled', v)}
                  disabled={s.communitySeederStopped}
                />
              </div>
            </Card>

            <Card
              icon={Zap}
              title="AI assistant"
              blurb="How the site assistant answers member questions. The NVIDIA key and model live in the connection panel below; this switch controls the answering strategy."
              onSave={() => saveCard('assistant', ['aiFactsFirstEnabled'])}
              saving={cs('assistant').saving}
              msg={cs('assistant').msg}
            >
              <div className="space-y-4">
                <ToggleField
                  label="Instant answers from verified facts"
                  body="ON (the current rule): when a question strongly matches a platform fact, the assistant replies with that fact instantly instead of waiting on the model — no 20–30 second typing indicator, and no generic fallback menu on a timeout. OFF restores model-first answering for every question; the facts still ground the model and are still the fallback when it fails."
                  checked={s.aiFactsFirstEnabled}
                  onChange={(v) => set('aiFactsFirstEnabled', v)}
                />
              </div>
            </Card>

            <AiSettingsPanel onChanged={load} />

            <section className="rounded-xl border border-line/20 bg-elevated p-5 mb-8">
              <h2 className="text-base font-bold text-ink mb-1 flex items-center gap-2">
                <Share2 className="w-4 h-4 text-primary" /> Social publishing
              </h2>
              <p className="text-xs text-muted mb-3">
                Daily caps, pause switches, posting slots, first-comment mode and storage for the story
                scheduler are managed in the scheduler's own settings, where today's usage sits next to them.
              </p>
              <Link
                to="/admin/social-scheduler"
                className="inline-flex items-center gap-1.5 text-sm font-semibold text-primary"
              >
                Open Social Scheduler settings <ArrowRight className="w-4 h-4" />
              </Link>
            </section>
          </>
        )}
      </div>
    </Layout>
  );
}

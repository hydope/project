import { useState, useEffect, useCallback, useRef } from 'react';
import { useNavigate } from 'react-router-dom';
import { motion, AnimatePresence } from '../lib/motion';
import {
  ChevronRight, ChevronLeft, Check, User, Moon, Landmark, GraduationCap,
  Heart, Shield, ClipboardCheck, Globe, Lock, UserRound,
  Sparkles, AlertCircle, Save, HeartHandshake, Camera, Loader2, PenLine
} from 'lucide-react';
import { useAuthedImage } from '../lib/api/useAuthedImage';
import Layout from '../layouts/MainLayout';
import { useAuth } from '../lib/auth/AuthContext';
import { api } from '../lib/api/client';
import { apiUrl, http } from '../lib/api/transport';
import { getMyProfile, saveMyProfile } from '../lib/storage';
import { cmToFeetInches, cmToHeightParts, heightPartsToCm, heightStringToParts } from '../lib/height';
import { addCitizenship, normalizeCitizenship, MAX_CITIZENSHIPS } from '../lib/citizenship';
import { logSubmit, logValidation, logEvent } from '../lib/eventLog';
import HeightChooser from '../components/HeightChooser';
import {
  SECTS, MARJA_OPTIONS, RELIGIOSITY_LEVELS, PRAYER_OPTIONS,
  MODESTY_OPTIONS_FEMALE, MODESTY_OPTIONS_MALE, DIET_OPTIONS, SYED_OPTIONS,
  MARITAL_STATUS_OPTIONS, TIMELINE_OPTIONS, RELOCATION_OPTIONS,
  FAMILY_INVOLVEMENT_OPTIONS, CHILDREN_OPTIONS, CHILDREN_PLANS_OPTIONS,
  PHOTO_ACCESS_OPTIONS, PROFILE_VISIBILITY_OPTIONS, MANAGEMENT_MODES,
  EDUCATION_OPTIONS, LANGUAGES, ETHNICITIES, SUB_ETHNICITIES, COUNTRIES,
  BUILD_OPTIONS, RESIDENCY_OPTIONS, CONVERT_OPTIONS, HOBBIES,
  PREF_EDUCATION_OPTIONS,
  INCOME_CURRENCIES, incomeBandsFor, defaultIncomeCurrency,
  ONBOARDING_STEPS
} from '../lib/onboardingData';
import { displayNameError, AGE_MIN, AGE_MAX } from '../lib/memberValidation';

const DRAFT_KEY = 'shiarishta_onboarding_draft';

// The draft key follows the signed-in account, never the bare browser.
// Two members sharing one device must never see each other's answers.
function sessionUid() {
  try {
    const raw = localStorage.getItem('sh_session');
    const uid = raw ? JSON.parse(raw).uid : null;
    return uid || 'signed-out';
  } catch { return 'signed-out'; }
}
const scopedDraftKey = () => `${DRAFT_KEY}::${sessionUid()}`;

// Drafts saved before the height chooser (2026-11-14) carry heights as
// typed strings; convert them once, here at restore time, into chooser
// parts. New drafts save parts directly and pass through untouched.
function normalizeRestoredData(raw) {
  if (!raw || typeof raw !== 'object') return raw;
  const d = { ...raw };
  for (const [strKey, partsKey] of [['height', 'heightParts'], ['prefHeightMin', 'prefHeightMinParts'], ['prefHeightMax', 'prefHeightMaxParts']]) {
    if (typeof d[strKey] === 'string' && d[strKey] && !d[partsKey]) d[partsKey] = heightStringToParts(d[strKey]);
    delete d[strKey];
  }
  return d;
}

const EMPTY_FORM = {
  // Step 1 — About you
  displayName: '', gender: '', seekingGender: '', age: '', city: '', country: '', heightParts: { feet: '', inches: '' }, maritalStatus: '', build: '',
  // Step 2 — Faith & practice
  sect: '', religiosity: '', prayer: '', marja: '', modesty: '', diet: '', convertStatus: '',
  // Step 3 — Background & lineage
  syedStatus: '', ethnicity: '', subEthnicity: '', languages: [], citizenships: [], residencyStatus: '', hobbies: [], hobbiesOther: '',
  // Step 4 — Education & career
  educationLevel: '', educationField: '', educationInstitution: '', profession: '', employer: '', incomeRange: '', incomeCurrency: '',
  // Step 5 — Marriage intentions
  timeline: '', relocation: '', familyInvolvement: '', childrenStatus: '', childrenPlans: '',
  prefAgeMin: '', prefAgeMax: '', prefHeightMinParts: { feet: '', inches: '' }, prefHeightMaxParts: { feet: '', inches: '' }, prefEducation: '', prefLocation: '', prefMustHaves: '',
  // Step 6 — Privacy & photos
  photoAccess: 'members', profileVisibility: 'public', managementMode: '', guardianName: '', guardianEmail: '',
  // Step 7 — Story
  bio: '', lookingFor: ''
};

// ── Published-member entry (2026-12-16) ─────────────────────────────────────
// /profile and /onboard are this same wizard. A member whose profile is
// already live must land on their live profile — not back at Step 1 with a
// stale draft resurrected over it. Before this gate, the wizard restored
// the draft (and its own locally-computed completeness) unconditionally,
// so the stale source of truth won the screen forever.
// "Published" is decided from the SERVER profile: every essential a live
// profile must carry is present. The completeness endpoint's `visible`
// verdict (the Dashboard's own signal) confirms it; a profile the member
// deliberately set private also counts as published — it is live, just
// hidden by choice.
const PROFILE_ESSENTIALS = ['displayName', 'gender', 'seekingGender', 'city', 'country', 'bio', 'expectations'];

function isPublishedProfile(p, recovery) {
  if (!p || p.error) return false;
  const has = (v) => (typeof v === 'string' ? v.trim() !== '' : !!v);
  if (!PROFILE_ESSENTIALS.every(k => has(p[k]))) return false;
  if (!recovery) return true;
  return recovery.visible === true || p.visibility === 'private';
}

const splitList = (v) => (typeof v === 'string' && v ? v.split(',').map(s => s.trim()).filter(Boolean) : []);

// Build wizard-shaped form data from a server profile (owner payload), so
// the live-profile view and edit mode start from the server's truth — never
// from a draft. A superset of the wizard's prefill map: it also carries
// seeking, citizenships, Syed status, children and the privacy/management
// choices, which the prefill map never restored.
function profileToWizardData(p) {
  const d = {
    ...EMPTY_FORM,
    heightParts: { feet: '', inches: '' },
    prefHeightMinParts: { feet: '', inches: '' },
    prefHeightMaxParts: { feet: '', inches: '' },
  };
  if (!p) return d;
  const str = (v) => (v == null ? '' : String(v));
  d.displayName = str(p.displayName);
  d.age = p.age != null ? String(p.age) : '';
  d.gender = str(p.gender);
  d.seekingGender = str(p.seekingGender);
  d.city = str(p.city);
  d.country = str(p.country);
  if (p.heightCm != null) d.heightParts = cmToHeightParts(p.heightCm);
  d.maritalStatus = str(p.maritalStatus);
  d.build = str(p.build);
  d.sect = str(p.sect);
  d.religiosity = str(p.religiosity);
  d.prayer = str(p.prayer);
  d.marja = str(p.marja);
  d.modesty = str(p.modesty);
  d.diet = str(p.diet);
  d.convertStatus = str(p.convertStatus);
  d.syedStatus = str(p.syedStatus);
  d.ethnicity = str(p.ethnicity);
  d.subEthnicity = str(p.subEthnicity);
  d.languages = splitList(p.languages);
  d.citizenships = splitList(p.citizenships);
  d.residencyStatus = str(p.residencyStatus);
  const hobbies = splitList(p.hobbies);
  d.hobbies = hobbies.filter(h => HOBBIES.includes(h));
  const otherHobbies = hobbies.filter(h => !HOBBIES.includes(h));
  if (otherHobbies.length) d.hobbiesOther = otherHobbies.join(', ');
  d.educationLevel = str(p.educationLevel);
  d.educationField = str(p.educationField);
  d.educationInstitution = str(p.educationInstitution);
  d.profession = str(p.profession);
  d.employer = str(p.employer);
  d.incomeRange = str(p.incomeRange);
  d.incomeCurrency = str(p.incomeCurrency);
  d.timeline = str(p.timeline);
  d.relocation = str(p.relocation);
  d.familyInvolvement = str(p.familyInvolvement);
  d.childrenStatus = str(p.children);
  d.childrenPlans = str(p.childrenPlans);
  d.prefAgeMin = p.prefAgeMin != null ? String(p.prefAgeMin) : '';
  d.prefAgeMax = p.prefAgeMax != null ? String(p.prefAgeMax) : '';
  if (p.prefHeightMinCm != null) d.prefHeightMinParts = cmToHeightParts(p.prefHeightMinCm);
  if (p.prefHeightMaxCm != null) d.prefHeightMaxParts = cmToHeightParts(p.prefHeightMaxCm);
  d.prefEducation = str(p.prefEducation);
  d.prefLocation = str(p.prefLocation);
  d.prefMustHaves = str(p.prefMustHaves);
  // Privacy: the wizard's photo options are the stored tiers 1:1 (retired
  // tiers collapse to 'members'); the stored profile visibility maps onto
  // the wizard's discoverable/hidden choices.
  d.photoAccess = ['public', 'members', 'private'].includes(p.photosVisibility) ? p.photosVisibility : 'members';
  d.profileVisibility = p.visibility === 'private' ? 'hidden' : 'public';
  d.managementMode = str(p.managementMode);
  d.bio = str(p.bio);
  d.lookingFor = str(p.expectations);
  return d;
}

// ── Per-step validation — returns a map of field → error message ────────────
function validateStep(step, d) {
  const e = {};
  if (step === 1) {
    // Phase 5.2c: the same placeholder-name guard as registration.
    const nameErr = displayNameError(d.displayName);
    if (nameErr) e.displayName = nameErr;
    if (!d.gender) e.gender = 'Please select how you identify.';
    if (!d.seekingGender) e.seekingGender = 'Please select who you are looking for.';
    const age = parseInt(d.age, 10);
    if (!d.age || Number.isNaN(age) || age < AGE_MIN || age > AGE_MAX) e.age = `Age must be between ${AGE_MIN} and ${AGE_MAX}.`;
    if (!d.city.trim()) e.city = 'City is required.';
    if (!d.country) e.country = 'Country is required.';
    // Height is optional and picked, not typed (2026-11-14) — the chooser
    // cannot produce an invalid value, so there is nothing to validate.
  }
  if (step === 2) {
    if (!d.sect) e.sect = 'Please select your sect / community.';
    if (!d.religiosity) e.religiosity = 'Please select your religiosity level.';
    if (!d.prayer) e.prayer = 'Please select your prayer practice.';
  }
  if (step === 3) {
    if (!d.ethnicity) e.ethnicity = 'Please select your ethnicity / heritage.';
    if (d.languages.length === 0) e.languages = 'Select at least one language you speak.';
  }
  if (step === 4) {
    if (!d.educationLevel) e.educationLevel = 'Please select your education level.';
    if (!d.profession.trim()) e.profession = 'Profession is required.';
  }
  if (step === 5) {
    if (!d.timeline) e.timeline = 'Please select your nikah timeline.';
    if (!d.familyInvolvement) e.familyInvolvement = 'Please select your family involvement preference.';
    // Partner preferences are optional, but a typed range must be sane —
    // the server enforces the same bounds, so the wizard should say so
    // before the save 400s.
    const amin = parseInt(d.prefAgeMin, 10);
    const amax = parseInt(d.prefAgeMax, 10);
    if (d.prefAgeMin !== '' && (Number.isNaN(amin) || amin < 18 || amin > 100)) e.prefAgeMin = 'Preferred age must be between 18 and 100.';
    if (d.prefAgeMax !== '' && (Number.isNaN(amax) || amax < 18 || amax > 100)) e.prefAgeMax = 'Preferred age must be between 18 and 100.';
    if (!e.prefAgeMin && !e.prefAgeMax && d.prefAgeMin !== '' && d.prefAgeMax !== '' && amin > amax) e.prefAgeMax = 'The age range is reversed.';
    const prefHMin = heightPartsToCm(d.prefHeightMinParts);
    const prefHMax = heightPartsToCm(d.prefHeightMaxParts);
    if (prefHMin !== null && prefHMax !== null && prefHMin > prefHMax) e.prefHeightMax = 'The height range is reversed — “to” is below “from”.';
  }
  if (step === 6) {
    if (!d.managementMode) e.managementMode = 'Please choose who manages this profile.';
    if (d.managementMode === 'guardian') {
      if (!d.guardianName.trim()) e.guardianName = 'Guardian name is required.';
      if (!/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(d.guardianEmail)) e.guardianEmail = 'Enter a valid guardian email.';
    }
  }
  if (step === 7) {
    // Your story (Phase 2.2): bio + looking-for live on their OWN step,
    // before Final check — the final check is review-only and can never
    // introduce a new required field.
    if (d.bio.trim().length < 30) e.bio = 'Your bio should be at least 30 characters — introduce yourself sincerely.';
    if (d.lookingFor.trim().length < 20) e.lookingFor = 'Describe what you are looking for (at least 20 characters).';
  }
  // Step 8 (Final check) validates nothing new — review-only by design.
  return e;
}

// ── Reusable form primitives ────────────────────────────────────────────────
function Field({ label, error, required, children, hint }) {
  return (
    <div>
      <label className="text-sm font-semibold text-ink mb-1.5 block">
        {label} {required && <span className="text-danger">*</span>}
      </label>
      {hint && <p className="text-xs text-muted mb-2 -mt-0.5">{hint}</p>}
      {children}
      {error && (
        <p className="mt-1.5 text-xs text-danger flex items-center gap-1" role="alert">
          <AlertCircle className="w-3.5 h-3.5 flex-shrink-0" /> {error}
        </p>
      )}
    </div>
  );
}

const inputCls = 'w-full px-4 py-3 rounded-xl border bg-elevated text-sm text-ink placeholder:text-muted focus:outline-none focus:ring-2 focus:ring-primary/25 focus:border-primary transition-all';

function TextInput({ error, ariaLabel, ...props }) {
  return <input className={`${inputCls} ${error ? 'border-danger' : 'border-line/30'}`} aria-label={ariaLabel} {...props} />;
}

function SelectInput({ value, onChange, options, placeholder = 'Select', error, ariaLabel, ...props }) {
  return (
    <div className="relative">
      <select value={value} onChange={onChange} aria-invalid={!!error} aria-label={ariaLabel}
        className={`${inputCls} appearance-none pr-10 ${error ? 'border-danger' : 'border-line/30'}`} {...props}>
        <option value="">{placeholder}</option>
        {options.map(o => {
          const val = typeof o === 'string' ? o : o.value;
          const lbl = typeof o === 'string' ? o : o.label;
          return <option key={val} value={val}>{lbl}</option>;
        })}
      </select>
      <ChevronRight className="w-4 h-4 absolute right-3.5 top-1/2 -translate-y-1/2 rotate-90 text-muted pointer-events-none" />
    </div>
  );
}

// Single-select card row — premium radio alternative
function OptionCards({ value, onChange, options, columns = 2 }) {
  return (
    <div className={`grid gap-2.5 ${columns === 1 ? 'grid-cols-1' : 'grid-cols-1 sm:grid-cols-2'}`}>
      {options.map(opt => {
        const val = typeof opt === 'string' ? opt : opt.value;
        const lbl = typeof opt === 'string' ? opt : opt.label;
        const desc = typeof opt === 'string' ? '' : opt.desc;
        const active = value === val;
        return (
          <button key={val} type="button" onClick={() => onChange(val)} aria-pressed={active}
            className={`text-left p-3.5 rounded-xl border-2 transition-all duration-200 ${active
              ? 'border-primary bg-primary/5 shadow-[0_0_0_4px_var(--primary-subtle)]'
              : 'border-line/20 bg-elevated hover:border-line/50 hover:-translate-y-0.5'}`}>
            <span className="flex items-center justify-between gap-2">
              <span className={`text-sm font-semibold ${active ? 'text-primary' : 'text-ink'}`}>{lbl}</span>
              <span className={`w-4 h-4 rounded-full border-2 flex-shrink-0 flex items-center justify-center ${active ? 'border-primary bg-primary' : 'border-line'}`}>
                {active && <Check className="w-2.5 h-2.5 text-white" strokeWidth={3.5} />}
              </span>
            </span>
            {desc && <span className="block text-xs text-muted mt-1 leading-relaxed">{desc}</span>}
          </button>
        );
      })}
    </div>
  );
}

// Multi-select chip group
function ChipGroup({ values, onToggle, options }) {
  return (
    <div className="flex flex-wrap gap-2">
      {options.map(opt => {
        const active = values.includes(opt);
        return (
          <button key={opt} type="button" onClick={() => onToggle(opt)} aria-pressed={active}
            className={`px-3.5 py-2 rounded-full text-xs font-semibold border-2 transition-all duration-150 ${active
              ? 'border-primary bg-primary text-white shadow-sm'
              : 'border-line/30 bg-elevated text-muted hover:border-primary/40 hover:text-ink'}`}>
            {active && <Check className="w-3 h-3 inline mr-1 -mt-0.5" strokeWidth={3} />}{opt}
          </button>
        );
      })}
    </div>
  );
}

// ── Main wizard ─────────────────────────────────────────────────────────────
const STEP_ICONS = [User, Moon, Landmark, GraduationCap, Heart, Shield, PenLine, ClipboardCheck];

export default function Onboard() {
  const navigate = useNavigate();
  const { user } = useAuth();
  const [step, setStep] = useState(1);
  const [data, setData] = useState(EMPTY_FORM);
  const [errors, setErrors] = useState({});
  const [draftReady, setDraftReady] = useState(false);
  const [draftRestored, setDraftRestored] = useState(false);
  // Phase 2.1: the draft payload carries the FURTHEST step reached; a
  // refresh resumes there (not merely the last-rendered step), and the
  // restored banner names that step.
  const [restoredStep, setRestoredStep] = useState(null);
  const furthestStepRef = useRef(1);
  // Round-2 fix (item 4): the furthest step is ALSO state — the step
  // rail and goTo() read it during render, and a ref alone left the
  // rail keyed on the CURRENT step, so jumping back from the review to
  // edit Step 1 rendered Steps 3–8 disabled and stranded the member
  // into re-walking every step to get back to the review.
  const [furthestStep, setFurthestStep] = useState(1);
  // Set when the member arrives at a step via the review's Edit button:
  // a "Back to review" action shows until they return to the final step.
  const [returnToReview, setReturnToReview] = useState(false);
  const [publishing, setPublishing] = useState(false);
  const [publishError, setPublishError] = useState('');
  // Verify banner (2026-11-01 stuck-signup fix): the wizard previously had
  // NO verify prompt at all — the only one lived on the dashboard, which a
  // new member only reaches after onboarding. Same resend call as Dashboard.
  const [verifyMsg, setVerifyMsg] = useState('');
  const [verifySending, setVerifySending] = useState(false);
  const [verifyUrl, setVerifyUrl] = useState('');
  // Entry gate (2026-12-16): 'checking' until the server profile has been
  // read, then 'live' for published members or 'wizard' for everyone else.
  // While 'checking', neither the wizard nor a draft restore may start.
  const [entryMode, setEntryMode] = useState('checking');
  const [serverProfile, setServerProfile] = useState(null);
  const [recovery, setRecovery] = useState(null);
  const [editMode, setEditMode] = useState(false);
  // Live-view publish state (Round-4, 2026-12-18): the entry gate routes
  // a member to the live view on ROW COMPLETENESS alone — verification
  // and the publish action play no part in it — so two states land here
  // with no next action: unverified (dead end: no resend anywhere) and
  // verified-but-never-published (finished via write-through saves,
  // never pressed Publish). There is no server-side published flag; the
  // only record of the publish action is the member-scoped local copy's
  // publishedAt stamp, read when the live view mounts.
  const [livePublished, setLivePublished] = useState(false);
  const [livePublishing, setLivePublishing] = useState(false);
  const [livePublishError, setLivePublishError] = useState('');
  const [justPublished, setJustPublished] = useState(false);
  const resendVerification = async () => {
    setVerifySending(true);
    setVerifyMsg('');
    setVerifyUrl('');
    try {
      const res = await http.post('/api/auth/verify/request', {});
      if (res?.devMode && res?.verifyUrl) {
        setVerifyUrl(res.verifyUrl);
        setVerifyMsg('Email sending is not configured yet — use this link to verify:');
      } else if (res?.alreadyVerified) {
        setVerifyMsg('Your email is already verified.');
      } else {
        setVerifyMsg(res?.message || 'Verification email sent — check your inbox.');
      }
    } catch (e) {
      setVerifyMsg(e?.message || 'Could not send verification email.');
    } finally {
      setVerifySending(false);
    }
  };
  // Role selection (member/guardian/matchmaker) — asked right after account
  // creation, before the profile steps. Defaults to member.
  const [, setRole] = useState('member');
  const [roleChosen, setRoleChosen] = useState(false);
  const [roleSaving, setRoleSaving] = useState(false);

  const totalSteps = ONBOARDING_STEPS.length;

  // Entry gate (2026-12-16): read the SERVER profile before anything else.
  // A published member lands on their live profile (ProfileLiveHome below)
  // and any stale draft is cleared on both stores — it must never resurrect
  // over a live profile. Everyone else gets the draft restore exactly as
  // before: server draft first (works from any device), localStorage as
  // fallback, resuming exactly where they left off.
  useEffect(() => {
    let cancelled = false;
    const restoreDraft = () => {
      const applyRestored = (draft) => {
        const restored = normalizeRestoredData(draft.data);
        setData(prev => ({ ...prev, ...restored, languages: restored?.languages || [], citizenships: restored?.citizenships || [] }));
        // Resume at the furthest step reached, recorded in the payload.
        const resume = Math.min(Math.max(draft.furthestStep || draft.step || 1, 1), totalSteps);
        setStep(resume);
        furthestStepRef.current = resume;
        setFurthestStep(resume);
        setRestoredStep(resume);
        setDraftRestored(true);
        // Item 7: a draft only exists because the member already passed
        // the "Who is this account for?" chooser — the choice is recorded
        // in the payload, so a refresh resumes the wizard instead of
        // re-asking the question.
        if (draft.roleChosen) setRoleChosen(true);
      };
      const readLocal = () => {
        try {
          const raw = localStorage.getItem(scopedDraftKey());
          return raw ? JSON.parse(raw) : null;
        } catch { return null; /* corrupted draft — start fresh */ }
      };
      http.get('/api/users/me/draft').then(res => {
        if (cancelled) return;
        const server = res?.draft && res.draft.data ? res.draft : null;
        const local = readLocal();
        // Freshest wins (item 7): the server save is debounced 1.5s
        // while localStorage is written synchronously, so an unconditional
        // server preference resumed members at an OLDER step than the one
        // they left — and the restored banner then named that older step
        // while they stood on a later one. furthestStep is the progress
        // marker both stores record; ties go to the server (cross-device
        // truth).
        const sF = server ? (server.furthestStep || server.step || 0) : -1;
        const lF = local && local.data ? (local.furthestStep || local.step || 0) : -1;
        const chosen = lF > sF ? local : server;
        if (chosen) applyRestored(chosen);
        setDraftReady(true);
        setEntryMode('wizard');
      }).catch(() => {
        if (cancelled) return;
        const local = readLocal();
        if (local && local.data) applyRestored(local);
        setDraftReady(true);
        setEntryMode('wizard');
      });
    };
    (async () => {
      let profile = null;
      let rec = null;
      try {
        const p = await api.getProfile('me');
        if (p && !p.error) profile = p;
      } catch { /* no profile row yet — wizard */ }
      try {
        const r = await http.get('/api/users/me/completeness');
        if (r && typeof r.percent === 'number') rec = r;
      } catch { /* the essentials alone decide */ }
      if (cancelled) return;
      if (rec) setRecovery(rec);
      if (isPublishedProfile(profile, rec)) {
        setServerProfile(profile);
        setData(profileToWizardData(profile));
        // Did THIS member complete the publish action (on this device)?
        // The local copy publish() stamps is the only record — see the
        // state note at the livePublished declaration.
        try { setLivePublished(!!getMyProfile()?.publishedAt); } catch { /* no local copy — treat as unpublished */ }
        // Draft hygiene: a published member's stale draft is deleted, not
        // restored — 'Draft restored' can never appear over a live profile.
        try { localStorage.removeItem(scopedDraftKey()); } catch { /* non-fatal */ }
        http.del('/api/users/me/draft').catch(() => { /* best-effort */ });
        setEntryMode('live');
        return;
      }
      restoreDraft();
    })();
    return () => { cancelled = true; };
  }, [totalSteps]);

  // Pre-fill from the server profile so republishing never wipes existing data
  // (e.g. a bio saved in Settings). Draft values take precedence when present.
  useEffect(() => {
    if (!draftReady) return;
    let cancelled = false;
    api.getProfile('me').then(p => {
      if (cancelled || !p || p.error) return;
      setData(prev => {
        // Only fill fields the wizard doesn't already have (from draft or user input)
        const filled = { ...prev };
        const map = {
          displayName: p.displayName, age: p.age, gender: p.gender, city: p.city,
          country: p.country, maritalStatus: p.maritalStatus, sect: p.sect,
          religiosity: p.religiosity, prayer: p.prayer, marja: p.marja,
          modesty: p.modesty, diet: p.diet, ethnicity: p.ethnicity, subEthnicity: p.subEthnicity,
          educationLevel: p.educationLevel, profession: p.profession,
          incomeRange: p.incomeRange, incomeCurrency: p.incomeCurrency || '', timeline: p.timeline, relocation: p.relocation,
          familyInvolvement: p.familyInvolvement, bio: p.bio, lookingFor: p.expectations,
          // Profile depth (2026-11-10).
          build: p.build, convertStatus: p.convertStatus, residencyStatus: p.residencyStatus,
          educationField: p.educationField, educationInstitution: p.educationInstitution,
          employer: p.employer,
          prefAgeMin: p.prefAgeMin != null ? String(p.prefAgeMin) : '',
          prefAgeMax: p.prefAgeMax != null ? String(p.prefAgeMax) : '',
          prefHeightMinParts: p.prefHeightMinCm != null ? cmToHeightParts(p.prefHeightMinCm) : { feet: '', inches: '' },
          prefHeightMaxParts: p.prefHeightMaxCm != null ? cmToHeightParts(p.prefHeightMaxCm) : { feet: '', inches: '' },
          heightParts: p.heightCm != null ? cmToHeightParts(p.heightCm) : { feet: '', inches: '' },
          prefEducation: p.prefEducation, prefLocation: p.prefLocation, prefMustHaves: p.prefMustHaves,
        };
        for (const [k, v] of Object.entries(map)) {
          if ((filled[k] === '' || filled[k] == null) && v) filled[k] = v;
        }
        // Height parts (2026-11-14): the ''-check above cannot see into a
        // { feet, inches } object, so fill those explicitly — only when
        // the wizard holds no pick yet and the profile carries a value.
        for (const k of ['heightParts', 'prefHeightMinParts', 'prefHeightMaxParts']) {
          const cur = filled[k];
          const v = map[k];
          if (v && (v.feet || v.inches) && (!cur || (!cur.feet && !cur.inches))) filled[k] = v;
        }
        if (typeof p.languages === 'string' && p.languages && filled.languages.length === 0) {
          filled.languages = p.languages.split(',').map(s => s.trim()).filter(Boolean);
        }
        // Hobbies come back as a comma string: known list items go to the
        // chips, anything else goes to the free-text "other" box.
        if (typeof p.hobbies === 'string' && p.hobbies && filled.hobbies.length === 0) {
          const all = p.hobbies.split(',').map(s => s.trim()).filter(Boolean);
          filled.hobbies = all.filter(h => HOBBIES.includes(h));
          const other = all.filter(h => !HOBBIES.includes(h));
          if (other.length > 0 && !filled.hobbiesOther) filled.hobbiesOther = other.join(', ');
        }
        return filled;
      });
    }).catch(() => { /* no existing profile — start fresh */ });
    return () => { cancelled = true; };
  }, [draftReady]);

  // Autosave the draft on every change (post-restore only) — localStorage AND
  // server, so a member can resume from any device. Server save is best-effort
  // and debounced; a failure never blocks the wizard.
  useEffect(() => {
    if (!draftReady) return;
    // The payload records BOTH the current step and the furthest step
    // reached, so a refresh resumes at the furthest point of progress.
    // roleChosen rides along (item 7): the chooser is a once-per-account
    // question, and the draft is the record that it was answered.
    const payload = { data, step, furthestStep: Math.max(furthestStepRef.current, step), roleChosen };
    try { localStorage.setItem(scopedDraftKey(), JSON.stringify(payload)); } catch { /* storage full — non-fatal */ }
    const t = setTimeout(() => {
      http.put('/api/users/me/draft', { draft: payload }).catch(() => { /* offline — local draft survives */ });
    }, 1500);
    return () => clearTimeout(t);
  }, [data, step, draftReady, roleChosen]);

  // The "Draft restored" banner names the step the member was restored
  // TO — once they navigate away from that step it must stop claiming
  // they are "back at" it (item 7: the banner said Step 1 while the
  // member stood on Step 2).
  useEffect(() => {
    if (draftRestored && restoredStep != null && step !== restoredStep) setDraftRestored(false);
  }, [step, draftRestored, restoredStep]);

  const update = useCallback((field, value) => {
    setData(prev => ({ ...prev, [field]: value }));
    setErrors(prev => (prev[field] ? { ...prev, [field]: undefined } : prev));
  }, []);

  const toggleIn = useCallback((field, val) => {
    setData(prev => ({
      ...prev,
      [field]: prev[field].includes(val) ? prev[field].filter(x => x !== val) : [...prev[field], val]
    }));
    setErrors(prev => (prev[field] ? { ...prev, [field]: undefined } : prev));
  }, []);

  // One completeness number (Phase 1.4, 2026-12-17): the SERVER percent
  // is the only number this page ever shows. The client-side fallback
  // formula is deleted as a display source — when the endpoint cannot be
  // reached the ring shows "—", never a locally computed rival number
  // (the wizard's own 40-field count once scored a stale draft at 57%
  // while the server scored the live profile at 85%).
  // Refetched after every progress save so the ring tracks the server.
  const refreshRecovery = useCallback(() => {
    http.get('/api/users/me/completeness')
      .then(r => { if (r && typeof r.percent === 'number') setRecovery(r); })
      .catch(() => { /* keep the last known number */ });
  }, []);

  const completeness = typeof recovery?.percent === 'number' ? recovery.percent : null;

  // Phase 2.2 publish gating: the gates payload comes from the SAME
  // server function the API enforces (lib/member_gates.php, delivered
  // on the completeness response). When publish cannot succeed, the
  // Publish button is never rendered as an active green button — it is
  // disabled with the reason ON the button, Resend beside it. Before
  // the gates payload lands, the auth flag is the fallback signal.
  const gates = recovery?.gates || null;
  const publishBlocked = !editMode && (gates ? !gates.canPublish : user?.emailVerified === false);
  const publishBlockReason = gates?.publishBlockReason || 'Verify your email to publish';

  // Build the server profile payload from wizard data, dropping empty fields.
  // The server 400s on an empty update, and omitting a field leaves its
  // stored value alone — so only filled answers are ever sent.
  const buildProfilePayload = (d) => {
    const payload = {
      displayName: d.displayName,
      age: d.age === '' ? null : parseInt(d.age, 10),
      gender: d.gender,
      seekingGender: d.seekingGender,
      city: d.city,
      country: d.country,
      // Stored as cm; the wizard holds chooser parts and derives it.
      heightCm: heightPartsToCm(d.heightParts),
      maritalStatus: d.maritalStatus,
      sect: d.sect,
      religiosity: d.religiosity,
      prayer: d.prayer,
      marja: d.marja,
      modesty: d.modesty,
      diet: d.diet,
      ethnicity: d.ethnicity,
      subEthnicity: d.subEthnicity || null,
      languages: Array.isArray(d.languages) ? d.languages.join(', ') : d.languages,
      citizenships: Array.isArray(d.citizenships) ? d.citizenships.join(', ') : d.citizenships,
      educationLevel: d.educationLevel,
      educationField: d.educationField,
      educationInstitution: d.educationInstitution,
      profession: d.profession,
      employer: d.employer,
      incomeRange: d.incomeRange,
      incomeCurrency: d.incomeCurrency || defaultIncomeCurrency(d.country),
      build: d.build,
      convertStatus: d.convertStatus,
      residencyStatus: d.residencyStatus,
      // Hobbies: the fixed-list chips plus the free-text "other" box,
      // merged into the comma string the server stores.
      hobbies: [...(Array.isArray(d.hobbies) ? d.hobbies : []),
        ...(d.hobbiesOther ? d.hobbiesOther.split(',').map(s => s.trim()).filter(Boolean) : [])].join(', '),
      // Partner preferences (2026-11-10): ranges as numbers/cm, 'Any'
      // education means no preference (sent as null, dropped by clean).
      prefAgeMin: d.prefAgeMin === '' ? null : parseInt(d.prefAgeMin, 10),
      prefAgeMax: d.prefAgeMax === '' ? null : parseInt(d.prefAgeMax, 10),
      prefHeightMinCm: heightPartsToCm(d.prefHeightMinParts),
      prefHeightMaxCm: heightPartsToCm(d.prefHeightMaxParts),
      prefEducation: d.prefEducation === 'Any' ? null : d.prefEducation,
      prefLocation: d.prefLocation,
      prefMustHaves: d.prefMustHaves,
      timeline: d.timeline,
      relocation: d.relocation,
      familyInvolvement: d.familyInvolvement,
      children: d.childrenStatus,
      childrenPlans: d.childrenPlans,
      photosVisibility: d.photoAccess,
      visibility: d.profileVisibility,
      managementMode: d.managementMode,
      guardianName: d.guardianName,
      guardianEmail: d.guardianEmail,
      bio: d.bio,
      expectations: d.lookingFor,
      syedStatus: d.syedStatus,
    };
    const clean = {};
    for (const [k, v] of Object.entries(payload)) {
      if (v === '' || v === null || v === undefined) continue;
      if (Number.isNaN(v)) continue;
      clean[k] = v;
    }
    return clean;
  };

  // Write-through payload (Dec 18 fix batch, item 1): buildProfilePayload
  // minus anything the server would reject as a SET, so one half-typed
  // field can never sink the whole save. The server validates only the
  // fields present — but it validates ALL of them, so a reversed age
  // range or a half-typed guardian block in the same PUT as a good city
  // change used to 400 the entire save and the member's work stayed
  // trapped in the draft (Settings kept showing the old city and an
  // empty Bio — the Dec 17 Brooklyn failure in new clothes).
  const buildWriteThroughPayload = (d) => {
    const clean = buildProfilePayload(d);
    // Age: only a plausible adult age writes through mid-wizard.
    if (clean.age != null && (!Number.isInteger(clean.age) || clean.age < AGE_MIN || clean.age > AGE_MAX)) delete clean.age;
    // Ranges: a reversed or half-typed range writes NEITHER bound.
    if (clean.prefAgeMin != null && clean.prefAgeMax != null && clean.prefAgeMin > clean.prefAgeMax) {
      delete clean.prefAgeMin;
      delete clean.prefAgeMax;
    }
    if (clean.prefHeightMinCm != null && clean.prefHeightMaxCm != null && clean.prefHeightMinCm > clean.prefHeightMaxCm) {
      delete clean.prefHeightMinCm;
      delete clean.prefHeightMaxCm;
    }
    // Guardian fields validate as a set server-side; an incomplete
    // guardian step writes nothing guardian-shaped.
    if (clean.managementMode === 'guardian'
      && (!clean.guardianName || !/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(clean.guardianEmail || ''))) {
      delete clean.managementMode;
      delete clean.guardianName;
      delete clean.guardianEmail;
    }
    // The server enforces name sanity when the name CHANGES; a name
    // being mid-typed into an invalid state must not 400 every save.
    if (clean.displayName && displayNameError(clean.displayName)) delete clean.displayName;
    // "What you're looking for" has a server minimum (20 chars)
    // enforced on change. A mid-typing partial is not a value the
    // server can accept, and this payload is the write-through for
    // EVERY field — sending a 9-char partial would 400 the whole save
    // and strand the step's other answers with it. Partials stay in
    // the form/draft until they reach the minimum; the full text
    // writes through the moment it qualifies, and publish() sends the
    // complete payload (buildProfilePayload) regardless. (Round-3,
    // item 1: the server no longer holds ANY field for unverified
    // members — content storage is ungated, only the publish ACTION
    // and messaging stay gated — so this strip is purely about the
    // length rule, not verification. An emptied field never reaches
    // here: buildProfilePayload's clean pass already drops ''.)
    if (typeof clean.expectations === 'string' && clean.expectations.trim().length < 20) delete clean.expectations;
    return clean;
  };

  // Best-effort save of what the member has filled SO FAR as a real profile
  // row (2026-11-01 stuck-signup fix). Before this, answers lived only in
  // the draft until the full 7-step publish — anyone who quit at step 3 had
  // no profile row at all and was invisible in browse/search. Partial PUT is
  // a safe upsert server-side (profiles.php validates only provided fields).
  // Never blocks the wizard — but failures are LOGGED, not swallowed
  // (Round-2, item 2): a silent catch is how a lost save stayed
  // invisible through a full verification replay. The member is never
  // interrupted; the failure lands in User Logs with its message.
  const saveProgress = () => {
    const clean = buildWriteThroughPayload(data);
    if (Object.keys(clean).length === 0) return;
    api.updateProfile(user?.uid || 'me', clean)
      .then(() => refreshRecovery())
      .catch((e) => { logEvent('error', 'wizard_save_failed', { form: 'onboarding', message: String(e?.message || 'save failed').slice(0, 200) }); });
  };

  // Continuous write-through (item 1): saveProgress used to fire only on
  // Continue (after the CURRENT step validated) and on Skip — so edits
  // on a step that currently fails validation, edits made after jumping
  // back with goTo(), and the final step's bio for an unverified member
  // never reached the profile record at all. Settings reads the profile,
  // so the member's own work was invisible to them until publish — and
  // publish is exactly what an unverified member cannot do. Now every
  // wizard edit debounce-saves the sanitized payload to the SAME profile
  // fields Settings reads (city and bio included); the draft remains the
  // resume store, the profile becomes the shared truth.
  const lastWriteThroughRef = useRef('');
  useEffect(() => {
    if (!draftReady || entryMode !== 'wizard') return;
    const clean = buildWriteThroughPayload(data);
    if (Object.keys(clean).length === 0) return;
    const key = JSON.stringify(clean);
    if (key === lastWriteThroughRef.current) return;
    const t = setTimeout(() => {
      lastWriteThroughRef.current = key;
      api.updateProfile(user?.uid || 'me', clean)
        .then(() => refreshRecovery())
        .catch((e) => { lastWriteThroughRef.current = ''; logEvent('error', 'wizard_write_through_failed', { form: 'onboarding', message: String(e?.message || 'save failed').slice(0, 200) }); });
    }, 1200);
    return () => clearTimeout(t);
    // buildWriteThroughPayload/publishBlocked derive from data + the
    // gates payload; the deps below cover every input they read.
  }, [data, draftReady, entryMode, publishBlocked]);

  // Onboarding step instrumentation (2026-11-15, Batch B #5): each step
  // the member REACHES is logged (kind 'onboarding'), so the funnel in
  // User Logs shows exactly where people stop — previously only
  // validation failures were visible, never successful progress.
  useEffect(() => {
    // Wizard arrivals only — a published member on the live landing never
    // "reaches step 1" (2026-12-16 entry gate).
    if (entryMode !== 'wizard') return;
    if (step > furthestStepRef.current) { furthestStepRef.current = step; setFurthestStep(step); }
    if (step === totalSteps) setReturnToReview(false);
    logEvent('onboarding', `step_${step}`, { form: 'onboarding', message: `reached step ${step} of ${totalSteps}` });
    // Intentionally [step, entryMode] — this logs step arrivals, not data edits.
  }, [step, entryMode]);

  const publish = async () => {
    // Backstop (Phase 2.2): the Story step owns bio/lookingFor
    // validation; if a restored draft reaches Final check short, Publish
    // routes back to that step instead of failing silently.
    const storyErrors = validateStep(7, data);
    if (Object.keys(storyErrors).length > 0) {
      setErrors(storyErrors);
      setStep(7);
      window.scrollTo({ top: 0, behavior: 'smooth' });
      return;
    }
    setPublishing(true);
    setPublishError('');
    try {
      // Publish is the moment a profile stops being "in progress" (2026-11-01,
      // Syed's order: no profile stays in progress, every profile completed).
      // Publishing requires a verified email — account creation, onboarding
      // and progress saves all still work unverified; only the final publish
      // asks for verification. Photo stays optional at publish: requiring one
      // would stall people again at a later step for privacy reasons, and the
      // dashboard completion flow keeps prompting for it after publish.
      // DOB gate (2026-12-16): a needsDob member's save is refused
      // server-side (403) no matter what the wizard collected — route to
      // the DOB step instead of attempting the save and surfacing a
      // dead-end error. RequireAuth also bounces setup routes here;
      // this is the in-wizard half for any session that slips through.
      if (user?.needsDob) {
        logSubmit('onboarding_publish', false, 'blocked: date of birth not confirmed');
        setPublishError('One quick thing first: confirm your date of birth. Your profile can’t save without it.');
        navigate('/auth/dob', { state: { from: '/onboard' } });
        return;
      }
      if (user?.emailVerified === false) {
        logSubmit('onboarding_publish', false, 'blocked: email not verified');
        setPublishError('Verify your email first — one tap, then publish. Use Resend above if the link never arrived.');
        return;
      }
      // Map the wizard's form fields to the backend profile columns.
      // Previously this only wrote to localStorage, so onboarding answers
      // never reached the database and other members saw an empty profile.
      const clean = buildProfilePayload(data);
      await api.updateProfile(user?.uid || 'me', clean);
      logSubmit('onboarding_publish', true);
      const profile = {
        ...data,
        age: parseInt(data.age, 10),
        uid: user?.uid || 'self',
        // Phase 1.4: publish never writes a completeness percent into the
        // local profile copy — the server percent is the only number, and
        // a stored local copy became a rival source that drifted.
        publishedAt: new Date().toISOString()
      };
      // Write the published profile to the member-scoped key that getMyProfile()
      // reads. A bare global key here is invisible to the dashboard and leaks
      // across accounts on shared devices.
      saveMyProfile(profile);
      try { localStorage.removeItem('shiarishta_my_profile'); } catch { /* legacy bare key */ }
      localStorage.removeItem(scopedDraftKey());
      // The server draft goes too (2026-12-16): a published member must
      // never meet their own stale draft again on the next /profile visit.
      http.del('/api/users/me/draft').catch(() => { /* best-effort */ });
      navigate('/dashboard');
    } catch (e) {
      logSubmit('onboarding_publish', false, e?.message || 'publish failed');
      setPublishError(e?.message || 'Could not save your profile. Please try again.');
    } finally {
      setPublishing(false);
    }
  };

  const goNext = () => {
    const e = validateStep(step, data);
    setErrors(e);
    // Event log (2026-11-15): which wizard fields block progress.
    if (Object.keys(e).length > 0) { logValidation(`onboarding_step_${step}`, e); return; }
    if (step < totalSteps) { saveProgress(); setStep(s => s + 1); window.scrollTo({ top: 0, behavior: 'smooth' }); }
    else publish();
  };

  const goBack = () => {
    setErrors({});
    if (step > 1) { setStep(s => s - 1); window.scrollTo({ top: 0, behavior: 'smooth' }); }
  };

  // Skip onboarding entirely — signup is NEVER blocked by onboarding
  // (Syed's order 2026-10-24). The draft autosaves, so the member can finish
  // later from the dashboard banner. Their account is fully usable now.
  const skipOnboarding = () => {
    const payload = { data, step, furthestStep: Math.max(furthestStepRef.current, step), roleChosen };
    try { localStorage.setItem(scopedDraftKey(), JSON.stringify(payload)); } catch { /* ignore */ }
    http.put('/api/users/me/draft', { draft: payload }).catch(() => { /* ignore */ });
    // Save whatever they filled as a real profile too — skipping must not
    // leave them invisible (2026-11-01 stuck-signup fix).
    saveProgress();
    navigate('/dashboard');
  };

  const goTo = (id, fromReview = false) => {
    // Movement is free BACKWARD, and forward up to the furthest step
    // already reached (Round-2 fix, item 4): those steps were completed
    // and validated on the way through, so forcing a Continue re-walk
    // to return to the review was a trap, not a check. Beyond the
    // furthest step, forward still requires Continue (validation),
    // exactly as before. Edit mode (from the live profile) may jump
    // freely: the profile is already published, so no step gates
    // another (2026-12-16).
    if (editMode || id < step || id <= furthestStepRef.current) {
      if (fromReview && id < totalSteps) setReturnToReview(true);
      setErrors({}); setStep(id); window.scrollTo({ top: 0, behavior: 'smooth' });
    }
  };

  // "Back to review" (Round-2 fix, item 4): validate the step being
  // edited (the same gate Continue applies), save, and jump straight
  // back to the review step — no re-walk through the steps in between.
  const backToReview = () => {
    const e = validateStep(step, data);
    setErrors(e);
    if (Object.keys(e).length > 0) { logValidation(`onboarding_step_${step}`, e); return; }
    saveProgress();
    setReturnToReview(false);
    setStep(totalSteps);
    window.scrollTo({ top: 0, behavior: 'smooth' });
  };

  // Live → wizard in edit mode, at the section the member tapped. The
  // wizard starts from the server profile (already loaded into `data` by
  // the entry gate), never from a draft.
  const enterEdit = (targetStep) => {
    setEditMode(true);
    setErrors({});
    setStep(targetStep);
    setDraftReady(true); // enables autosave + prefill for the edit session
    // A member editing a live profile chose their account role when they
    // created it — the "Who is this account for?" chooser is for new
    // accounts only. Without this, every Edit tap stopped at the chooser
    // (the draft that recorded the choice is deleted at publish, so
    // roleChosen never restored) and editing felt broken (2026-12-20,
    // Syed's report: "I can't edit my profile").
    setRoleChosen(true);
    setEntryMode('wizard');
    window.scrollTo({ top: 0, behavior: 'smooth' });
  };

  // Edit → back to the live profile, re-read from the server so progress
  // saves made during the edit session are reflected immediately.
  const backToLive = async () => {
    try {
      const p = await api.getProfile('me');
      if (p && !p.error) { setServerProfile(p); setData(profileToWizardData(p)); }
    } catch { /* keep the last known profile */ }
    refreshRecovery();
    setEditMode(false);
    setEntryMode('live');
    window.scrollTo({ top: 0, behavior: 'smooth' });
  };

  // Publish from the live view (Round-4): the SAME publish path the
  // wizard's final step runs — same guards (DOB, verified email), same
  // final save, same local publishedAt stamp and draft cleanup — minus
  // the navigation: the member is already looking at their live
  // profile, so the result is reflected here instead of on /dashboard.
  const publishFromLive = async () => {
    if (user?.needsDob) {
      logSubmit('onboarding_publish', false, 'blocked: date of birth not confirmed');
      setLivePublishError('One quick thing first: confirm your date of birth. Your profile can’t save without it.');
      navigate('/auth/dob', { state: { from: '/onboard' } });
      return;
    }
    if (user?.emailVerified === false) {
      // Backstop: the button only renders for verified members, but the
      // gate is the gate — publishing unverified is refused here too.
      logSubmit('onboarding_publish', false, 'blocked: email not verified');
      setLivePublishError('Verify your email first — one tap, then publish. Use Resend in the verification box above if the link never arrived.');
      return;
    }
    // Story minimums are the wizard's own validation; a shorter value
    // can only have arrived via Settings, and the fix belongs in the
    // editor — route there instead of failing the publish silently.
    if (Object.keys(validateStep(7, data)).length > 0) {
      enterEdit(7);
      return;
    }
    setLivePublishing(true);
    setLivePublishError('');
    try {
      const clean = buildProfilePayload(data);
      await api.updateProfile(user?.uid || 'me', clean);
      logSubmit('onboarding_publish', true);
      saveMyProfile({
        ...data,
        age: parseInt(data.age, 10),
        uid: user?.uid || 'self',
        publishedAt: new Date().toISOString()
      });
      try { localStorage.removeItem('shiarishta_my_profile'); } catch { /* legacy bare key */ }
      localStorage.removeItem(scopedDraftKey());
      http.del('/api/users/me/draft').catch(() => { /* best-effort */ });
      setLivePublished(true);
      setJustPublished(true);
      // Reflect the save: re-read the profile + completeness verdicts.
      try {
        const p = await api.getProfile('me');
        if (p && !p.error) { setServerProfile(p); setData(profileToWizardData(p)); }
      } catch { /* keep the last known profile */ }
      refreshRecovery();
    } catch (e) {
      logSubmit('onboarding_publish', false, e?.message || 'publish failed');
      setLivePublishError(e?.message || 'Could not save your profile. Please try again.');
    } finally {
      setLivePublishing(false);
    }
  };

  const stepProps = { data, update, errors, toggleIn };

  // ── Entry gate renders (2026-12-16) ───────────────────────────────────────
  // While the server profile is being read, render a plain loading state —
  // never flash the wizard (or a restored draft) at a published member.
  if (entryMode === 'checking') {
    return (
      <Layout>
        <main className="max-w-2xl mx-auto px-4 sm:px-6 py-24 text-center">
          <Loader2 className="w-8 h-8 animate-spin text-primary mx-auto" />
          <p className="text-sm text-muted mt-4">Loading your profile…</p>
        </main>
      </Layout>
    );
  }

  // A published member's /profile home: their live profile, not the wizard.
  if (entryMode === 'live') {
    return (
      <ProfileLiveHome
        data={data}
        profile={serverProfile}
        recovery={recovery}
        completeness={completeness}
        onEdit={enterEdit}
        onView={() => navigate(`/profiles/${serverProfile?.id || user?.uid}`)}
        onDashboard={() => navigate('/dashboard')}
        emailVerified={recovery ? recovery.emailVerified : user?.emailVerified}
        onResendVerification={resendVerification}
        verifySending={verifySending}
        verifyMsg={verifyMsg}
        verifyUrl={verifyUrl}
        onChangeEmail={() => navigate('/verify-pending')}
        showPublish={!livePublished}
        onPublish={publishFromLive}
        livePublishing={livePublishing}
        livePublishError={livePublishError}
        justPublished={justPublished}
      />
    );
  }

  // ── Role selection: shown once, right after account creation ──────────────
  const chooseRole = async (r) => {
    setRole(r);
    setRoleSaving(true);
    try {
      await http.post('/api/users/me/role', { role: r });
    } catch {
      // Non-fatal — the role defaults to member server-side; the user can
      // change it later in Settings.
    } finally {
      setRoleSaving(false);
      setRoleChosen(true);
    }
  };

  if (draftReady && !roleChosen && user?.role === 'member') {
    const options = [
      { v: 'member', icon: User, title: 'I\'m looking for myself', desc: 'Create your own marriage profile' },
      { v: 'guardian', icon: Shield, title: 'I\'m a parent / guardian', desc: 'Managing a profile for my child or ward' },
      { v: 'matchmaker', icon: HeartHandshake, title: 'I\'m a matchmaker', desc: 'I help families find rishtas (female profiles only)' },
    ];
    return (
      <Layout>
        <main className="max-w-2xl mx-auto px-4 sm:px-6 py-12 sm:py-16">
          <div className="text-center mb-8">
            <h1 className="text-2xl sm:text-3xl font-bold text-ink">Who is this account for?</h1>
            <p className="text-sm text-muted mt-2">You can change this later in Settings.</p>
          </div>
          <div className="space-y-3">
            {options.map(o => (
              <button
                key={o.v}
                onClick={() => chooseRole(o.v)}
                disabled={roleSaving}
                className="w-full flex items-center gap-4 p-5 rounded-2xl border text-left transition-all hover:border-primary hover:bg-primary/5 disabled:opacity-50"
                style={{ borderColor: 'var(--color-border)', background: 'var(--color-elevated)' }}
              >
                <span className="w-12 h-12 rounded-xl flex items-center justify-center flex-shrink-0" style={{ background: 'var(--color-primary-soft)', color: 'var(--color-primary)' }}>
                  <o.icon className="w-6 h-6" />
                </span>
                <span>
                  <span className="block font-semibold text-ink">{o.title}</span>
                  <span className="block text-sm text-muted mt-0.5">{o.desc}</span>
                </span>
              </button>
            ))}
          </div>
        </main>
      </Layout>
    );
  }

  return (
    <Layout>
      <main className="max-w-5xl mx-auto px-4 sm:px-6 py-8 sm:py-12">
        {/* Verify banner — the wizard previously had NO verify prompt at all
            (2026-11-01 stuck-signup fix). Unverified members see this on every
            step, with a working resend, until they verify. */}
        {user && user.emailVerified === false && (
          <div className="mb-6 rounded-xl border border-amber-500/40 bg-amber-500/10 px-4 py-3 flex flex-col sm:flex-row sm:items-center gap-3">
            <p className="text-sm flex-1" style={{ color: 'var(--color-ink)' }}>
              {/* Copy generated server-side from the gate function
                  (gates.copy.banner) — never hand-written per page. */}
              {gates?.copy?.banner || 'Verify your email to unlock messaging and publishing. Check your inbox for the verification link — it may be in spam.'}
              {verifyMsg && <span className="block mt-1 text-xs opacity-80">{verifyMsg}</span>}
              {verifyUrl && (
                <a href={verifyUrl} className="block mt-1 text-xs font-semibold underline break-all" style={{ color: 'var(--color-primary)' }}>
                  {verifyUrl}
                </a>
              )}
            </p>
            <div className="flex gap-2 shrink-0">
              <button
                onClick={resendVerification}
                disabled={verifySending}
                className="px-4 py-2 rounded-lg text-sm font-semibold text-white disabled:opacity-60"
                style={{ background: 'var(--color-primary)' }}
              >
                {verifySending ? 'Sending…' : 'Resend email'}
              </button>
              <button
                onClick={() => navigate('/verify-pending')}
                className="px-4 py-2 rounded-lg text-sm font-semibold"
                style={{ background: 'var(--color-elevated)', border: '1px solid var(--color-border)', color: 'var(--color-ink)' }}
              >
                Change email
              </button>
            </div>
          </div>
        )}
        {/* Header */}
        <div className="mb-8 sm:mb-10">
          <div className="flex items-center gap-2 text-xs font-bold uppercase tracking-widest text-primary mb-2">
            <Sparkles className="w-3.5 h-3.5" /> {editMode ? 'Edit profile' : 'Profile setup'}
          </div>
          <div className="flex flex-wrap items-end justify-between gap-4">
            <div>
              <h1 className="text-2xl sm:text-3xl font-bold text-ink">{editMode ? 'Update your profile' : 'Build a profile that truly represents you'}</h1>
              <p className="text-sm text-muted mt-1">Step {step} of {totalSteps} — {ONBOARDING_STEPS[step - 1].subtitle}{editMode ? ' · your profile stays live while you edit' : ''}</p>
            </div>
            <div className="flex items-center gap-3">
              {editMode && (
                <button onClick={backToLive} className="inline-flex items-center gap-1.5 text-xs font-semibold text-primary bg-primary/10 px-3 py-1.5 rounded-full hover:bg-primary/15 transition-colors">
                  <ChevronLeft className="w-3 h-3" /> Back to my profile
                </button>
              )}
              {draftRestored && !editMode && (
                <span className="inline-flex items-center gap-1.5 text-xs font-semibold text-primary bg-primary/10 px-3 py-1.5 rounded-full">
                  <Save className="w-3 h-3" /> Draft restored{restoredStep ? ` — back at Step ${restoredStep}: ${ONBOARDING_STEPS[restoredStep - 1]?.title || ''}` : ''}
                </span>
              )}
              <CompletenessRing value={completeness} />
            </div>
          </div>
          {/* Mobile progress bar */}
          <div className="lg:hidden mt-4 h-1.5 rounded-full bg-line/20 overflow-hidden">
            <motion.div className="h-full bg-gradient-to-r from-primary to-accent rounded-full"
              initial={false} animate={{ width: `${(step / totalSteps) * 100}%` }}
              transition={{ type: 'spring', stiffness: 120, damping: 20 }} />
          </div>
        </div>

        <div className="grid lg:grid-cols-[240px_1fr] gap-8">
          {/* Desktop step rail */}
          <aside>
            <div className="hidden lg:block sticky top-24 space-y-1">
              {ONBOARDING_STEPS.map(s => {
                const Icon = STEP_ICONS[s.id - 1];
                // Round-2 fix (item 4): "done" and the disabled state key
                // on the FURTHEST step reached, not the current step —
                // a completed step stays reachable after jumping back.
                const done = s.id !== step && s.id <= furthestStep;
                const active = s.id === step;
                return (
                  <button key={s.id} onClick={() => goTo(s.id)} disabled={s.id > furthestStep && !editMode}
                    className={`w-full flex items-center gap-3 px-3 py-2.5 rounded-xl text-left transition-all ${active ? 'bg-primary/10 ring-1 ring-primary/20' : done ? 'hover:bg-paper-dark cursor-pointer' : 'opacity-50 cursor-not-allowed'}`}>
                    <span className={`w-8 h-8 rounded-lg flex items-center justify-center flex-shrink-0 transition-colors ${active ? 'bg-primary text-white' : done ? 'bg-success/15 text-success' : 'bg-line/20 text-muted'}`}>
                      {done ? <Check className="w-4 h-4" strokeWidth={3} /> : <Icon className="w-4 h-4" />}
                    </span>
                    <span>
                      <span className={`block text-sm font-semibold ${active ? 'text-primary' : done ? 'text-ink' : 'text-muted'}`}>{s.title}</span>
                      <span className="block text-[11px] text-muted">{s.subtitle}</span>
                    </span>
                  </button>
                );
              })}
            </div>
          </aside>

          {/* Step card */}
          <div>
            <div className="bg-elevated rounded-2xl border border-line/20 shadow-sm p-6 sm:p-8 min-h-[420px]">
              <AnimatePresence mode="wait">
                <motion.div key={step}
                  initial={{ opacity: 0, x: 24 }} animate={{ opacity: 1, x: 0 }} exit={{ opacity: 0, x: -24 }}
                  transition={{ duration: 0.25, ease: 'easeOut' }}>
                  {step === 1 && <StepAbout {...stepProps} />}
                  {step === 2 && <StepFaith {...stepProps} />}
                  {step === 3 && <StepLineage {...stepProps} />}
                  {step === 4 && <StepCareer {...stepProps} />}
                  {step === 5 && <StepIntentions {...stepProps} />}
                  {step === 6 && <StepPrivacy {...stepProps} />}
                  {step === 7 && <StepStory {...stepProps} />}
                  {step === 8 && <StepReview data={data} goTo={goTo} />}
                </motion.div>
              </AnimatePresence>
            </div>

            {/* Navigation */}
            <div className="flex items-center justify-between mt-6">
              <button onClick={goBack} disabled={step === 1}
                className="flex items-center gap-2 text-sm font-semibold text-muted hover:text-ink disabled:opacity-0 transition-all px-2 py-2">
                <ChevronLeft className="w-4 h-4" /> Back
              </button>
              <div className="flex items-center gap-3">
                <span className="hidden sm:inline text-xs text-muted">Progress autosaves automatically</span>
                {/* No Skip on the Story step or the final step (Syed's order
                    2026-11-09: "Looking for" is mandatory). The Story step is
                    where lookingFor is collected, and skipping from there
                    would reach Publish without it. Skip stays on steps 1–6,
                    so signup is never blocked by onboarding, and the
                    dashboard "Create my profile" action resumes the draft. */}
                {step < totalSteps - 1 && !editMode && (
                  <button onClick={skipOnboarding} className="text-sm font-semibold text-muted hover:text-ink px-2 py-2 underline underline-offset-2">
                    Skip for now
                  </button>
                )}
                {publishError && (
                  <span className="text-xs font-medium" style={{ color: 'var(--color-danger)' }}>{publishError}</span>
                )}
                {/* Round-2 fix (item 4): arrived here from the review's
                    Edit — one tap back to the review, no re-walk. */}
                {returnToReview && step < totalSteps && (
                  <button onClick={backToReview} className="button primary px-5 py-3 font-semibold flex items-center gap-2">
                    <Check className="w-4 h-4" /> Back to review
                  </button>
                )}
                {step === totalSteps && publishBlocked ? (
                  /* Phase 2.2: Publish is NEVER an active green button when
                     it cannot succeed. Disabled, with the reason ON the
                     button, and the Resend control beside it. */
                  <>
                    <button disabled aria-disabled="true" className="px-7 py-3 font-semibold flex items-center gap-2 rounded-xl opacity-60 cursor-not-allowed"
                      style={{ background: 'var(--color-surface)', border: '1px solid var(--color-border)', color: 'var(--color-ink)' }}>
                      <Lock className="w-4 h-4" /> {publishBlockReason}
                    </button>
                    <button onClick={resendVerification} disabled={verifySending} className="button primary px-5 py-3 font-semibold disabled:opacity-60">
                      {verifySending ? 'Sending…' : 'Resend email'}
                    </button>
                  </>
                ) : (
                  <button onClick={goNext} disabled={publishing} className="button primary px-7 py-3 font-semibold flex items-center gap-2 disabled:opacity-70">
                    {publishing ? (
                      <><span className="w-4 h-4 border-2 border-white/40 border-t-white rounded-full animate-spin" /> Publishing…</>
                    ) : step === totalSteps ? (
                      <><Check className="w-4 h-4" /> {editMode ? 'Save changes' : 'Publish profile'}</>
                    ) : (
                      <>Continue <ChevronRight className="w-4 h-4" /></>
                    )}
                  </button>
                )}
              </div>
            </div>
          </div>
        </div>
      </main>
    </Layout>
  );
}

// Circular completeness indicator
function CompletenessRing({ value }) {
  // value === null means the server percent is unavailable: show "—",
  // never a locally computed number (Phase 1.4).
  const known = typeof value === 'number';
  return (
    <div className="relative w-14 h-14" role="status" aria-label={known ? `Profile ${value}% complete` : 'Profile completeness unavailable'}>
      <div className="w-full h-full rounded-full"
        style={{ background: `conic-gradient(var(--primary) ${(known ? value : 0) * 3.6}deg, var(--border-subtle) 0deg)` }} />
      <div className="absolute inset-[3px] rounded-full bg-elevated flex items-center justify-center">
        <span className="text-xs font-bold text-ink">{known ? `${value}%` : '—'}</span>
      </div>
    </div>
  );
}

// ── Step 1: About you ───────────────────────────────────────────────────────
function StepAbout({ data, update, errors }) {
  return (
    <div className="space-y-5">
      <h2 className="text-xl font-bold text-ink">The essentials</h2>
      <Field label="Display name" required error={errors.displayName} hint="What other members see — first name & initial is common, e.g. 'Zainab H.'">
        <TextInput value={data.displayName} onChange={e => update('displayName', e.target.value)} placeholder="Your display name" ariaLabel="Display name" error={errors.displayName} maxLength={40} />
      </Field>
      <div className="grid grid-cols-1 sm:grid-cols-2 gap-4">
        <Field label="I am a" required error={errors.gender}>
          <SelectInput value={data.gender} onChange={e => { update('gender', e.target.value); if (data.modesty) update('modesty', ''); }} error={errors.gender} placeholder="Select" options={[{ value: 'female', label: 'Woman' }, { value: 'male', label: 'Man' }]} ariaLabel="Gender" />
        </Field>
        <Field label="Looking for a" required error={errors.seekingGender}>
          <SelectInput value={data.seekingGender} onChange={e => update('seekingGender', e.target.value)} error={errors.seekingGender} placeholder="Select" options={[{ value: 'female', label: 'Woman' }, { value: 'male', label: 'Man' }]} ariaLabel="Looking for" />
        </Field>
        <Field label="Age" required error={errors.age}>
          <TextInput type="number" min="18" max="100" value={data.age} onChange={e => update('age', e.target.value)} placeholder="e.g. 27" ariaLabel="Age" error={errors.age} />
        </Field>
        <Field label="Height" hint="Pick it — no typing, no wrong format">
          <HeightChooser parts={data.heightParts} onChange={p => update('heightParts', p)} ariaLabel="Height" />
        </Field>
        <Field label="City" required error={errors.city}>
          <TextInput value={data.city} onChange={e => update('city', e.target.value)} placeholder="e.g. Chicago" ariaLabel="City" error={errors.city} />
        </Field>
        <Field label="Country" required error={errors.country}>
          <SelectInput value={data.country} onChange={e => update('country', e.target.value)} options={COUNTRIES} error={errors.country} ariaLabel="Country" />
        </Field>
      </div>
      <Field label="Marital status">
        <SelectInput value={data.maritalStatus} onChange={e => update('maritalStatus', e.target.value)} options={MARITAL_STATUS_OPTIONS} placeholder="Select" ariaLabel="Marital status" />
      </Field>
      <Field label="Build / body type" hint="Optional — shown on your profile so families get a fuller picture">
        <SelectInput value={data.build} onChange={e => update('build', e.target.value)} options={BUILD_OPTIONS} placeholder="Select" ariaLabel="Build" />
      </Field>
    </div>
  );
}

// ── Step 2: Faith & practice ────────────────────────────────────────────────
function StepFaith({ data, update, errors }) {
  const modestyOptions = data.gender === 'male' ? MODESTY_OPTIONS_MALE : MODESTY_OPTIONS_FEMALE;
  return (
    <div className="space-y-6">
      <div>
        <h2 className="text-xl font-bold text-ink">Your deen, your way</h2>
        <p className="text-sm text-muted mt-1">These answers power faithful, like-for-like matching — answer with honesty, not aspiration.</p>
      </div>
        <Field label="Sect / community" required error={errors.sect}>
          <SelectInput value={data.sect} onChange={e => update('sect', e.target.value)} options={SECTS} error={errors.sect} ariaLabel="Sect" />
        </Field>
      <Field label="Religiosity" required error={errors.religiosity}>
        <OptionCards value={data.religiosity} onChange={v => update('religiosity', v)} options={RELIGIOSITY_LEVELS} />
      </Field>
      <div className="grid grid-cols-1 sm:grid-cols-2 gap-4">
        <Field label="Daily prayers" required error={errors.prayer}>
          <SelectInput value={data.prayer} onChange={e => update('prayer', e.target.value)} options={PRAYER_OPTIONS} error={errors.prayer} ariaLabel="Daily prayers" />
        </Field>
        <Field label="Marja' followed" hint="The scholar you do taqleed of, if any">
          <SelectInput value={data.marja} onChange={e => update('marja', e.target.value)} options={MARJA_OPTIONS} placeholder="Select / not yet" ariaLabel="Marja followed" />
        </Field>
        <Field label={data.gender === 'male' ? 'Modesty practice' : 'Hijab & modesty'}>
          <SelectInput value={data.modesty} onChange={e => update('modesty', e.target.value)} options={modestyOptions} placeholder="Optional" ariaLabel="Modesty practice" />
        </Field>
        <Field label="Dietary practice">
          <SelectInput value={data.diet} onChange={e => update('diet', e.target.value)} options={DIET_OPTIONS} placeholder="Optional" ariaLabel="Dietary practice" />
        </Field>
        <Field label="Muslim background" hint="Optional — shown only if you choose to share it">
          <SelectInput value={data.convertStatus} onChange={e => update('convertStatus', e.target.value)} options={CONVERT_OPTIONS} placeholder="Optional" ariaLabel="Muslim background" />
        </Field>
      </div>
    </div>
  );
}

// ── Step 3: Background & lineage ────────────────────────────────────────────
function StepLineage({ data, update, errors, toggleIn }) {
  return (
    <div className="space-y-6">
      <div>
        <h2 className="text-xl font-bold text-ink">Heritage & identity</h2>
        <p className="text-sm text-muted mt-1">Family background matters in our community — share what you're comfortable with.</p>
      </div>
      <Field label="Syed / Sadat status" hint="Lineage status — many families consider this in matchmaking">
        <OptionCards value={data.syedStatus} onChange={v => update('syedStatus', v)} options={SYED_OPTIONS} />
      </Field>
      <div className="grid grid-cols-1 sm:grid-cols-2 gap-4">
        <Field label="Ethnicity / heritage" required error={errors.ethnicity}>
          <SelectInput value={data.ethnicity} onChange={e => { update('ethnicity', e.target.value); update('subEthnicity', ''); }} options={ETHNICITIES} error={errors.ethnicity} ariaLabel="Ethnicity" />
        </Field>
        <Field label="Citizenships" hint="Select all that apply — dual citizens welcome">
          <CitizenshipPicker values={data.citizenships} onToggle={v => toggleIn('citizenships', v)} onChange={next => update('citizenships', next)} />
        </Field>
      </div>
      {/* Optional sub-ethnicity (2026-10-24): e.g. South Asian → Indian / Pakistani.
          Only appears when the chosen group has sub-options; never required, and
          changing ethnicity clears it so a stale sub can't survive a group switch. */}
      {(SUB_ETHNICITIES[data.ethnicity] || []).length > 0 && (
        <Field label="Sub-ethnicity / community (optional)" hint="More specific, if you like — e.g. Indian, Pakistani. Leave blank to keep just the broad group.">
          <SelectInput value={data.subEthnicity} onChange={e => update('subEthnicity', e.target.value)} options={SUB_ETHNICITIES[data.ethnicity]} ariaLabel="Sub-ethnicity" />
        </Field>
      )}
      <Field label="Languages you speak" required error={errors.languages}>
        <ChipGroup values={data.languages} onToggle={v => toggleIn('languages', v)} options={LANGUAGES} ariaLabel="Languages" />
      </Field>
      <Field label="Residency / visa status" hint="Optional — citizenships are above; this is where you live now, legally">
        <SelectInput value={data.residencyStatus} onChange={e => update('residencyStatus', e.target.value)} options={RESIDENCY_OPTIONS} placeholder="Select" ariaLabel="Residency status" />
      </Field>
      <Field label="Hobbies & interests" hint="Pick a few — they show on your profile and families can filter by them">
        <ChipGroup values={data.hobbies} onToggle={v => toggleIn('hobbies', v)} options={HOBBIES} ariaLabel="Hobbies" />
      </Field>
      <Field label="Other hobbies" hint="Anything not listed — comma-separated, e.g. 'Calligraphy, Astronomy'">
        <TextInput value={data.hobbiesOther} onChange={e => update('hobbiesOther', e.target.value)} placeholder="e.g. Calligraphy, Astronomy" ariaLabel="Other hobbies" maxLength={200} />
      </Field>
    </div>
  );
}

// Compact dual-citizenship picker with selected-state chips
function CitizenshipPicker({ values, onToggle, onChange }) {
  const [draft, setDraft] = useState('');
  const [note, setNote] = useState('');
  const addTyped = () => {
    const next = addCitizenship(values, draft, COUNTRIES);
    if (next) { onChange(next); setDraft(''); setNote(''); return; }
    if (!normalizeCitizenship(draft)) setNote('Letters only, up to 40 characters — no commas or numbers.');
    else if (values.length >= MAX_CITIZENSHIPS) setNote(`Up to ${MAX_CITIZENSHIPS} citizenships.`);
    else setNote('Already in your list.');
  };
  return (
    <div>
      <div className="flex flex-wrap gap-2 min-h-[3.25rem] p-2 rounded-xl border border-line/30 bg-elevated">
        {values.length === 0 && <span className="text-xs text-muted self-center px-2">Tap a country below to add…</span>}
        {values.map(c => (
          <button key={c} type="button" onClick={() => onToggle(c)} aria-label={`Remove ${c}`}
            className="inline-flex items-center gap-1 px-2.5 py-1 rounded-lg bg-primary/10 text-primary text-xs font-semibold">
            {c} <span aria-hidden>×</span>
          </button>
        ))}
      </div>
      <div className="mt-2 flex flex-wrap gap-1.5 max-h-24 overflow-y-auto">
        {COUNTRIES.map(c => (
          <button key={c} type="button" onClick={() => onToggle(c)} aria-pressed={values.includes(c)}
            className={`px-2.5 py-1 rounded-md text-[11px] font-medium border transition-colors ${values.includes(c) ? 'bg-primary text-white border-primary' : 'border-line/30 text-muted hover:border-primary/40'}`}>
            {c}
          </button>
        ))}
      </div>
      {/* Write-your-own (2026-11-14): a citizenship the list does not
          carry can be typed — it is stored exactly like a listed one
          and appears in browse filters from the database. */}
      <div className="mt-2 flex gap-2">
        <input value={draft} onChange={e => { setDraft(e.target.value); setNote(''); }}
          onKeyDown={e => { if (e.key === 'Enter') { e.preventDefault(); addTyped(); } }}
          placeholder="Not listed? Type your citizenship" aria-label="Type a citizenship not in the list"
          maxLength={60}
          className="flex-1 px-3 py-2 rounded-lg border border-line/30 bg-elevated text-xs text-ink placeholder:text-muted focus:outline-none focus:ring-2 focus:ring-primary/25 focus:border-primary" />
        <button type="button" onClick={addTyped}
          className="px-3 py-2 rounded-lg bg-primary text-white text-xs font-semibold">
          Add
        </button>
      </div>
      {note && <p className="text-[11px] text-muted mt-1">{note}</p>}
    </div>
  );
}

// ── Step 4: Education & career ──────────────────────────────────────────────
function StepCareer({ data, update, errors }) {
  return (
    <div className="space-y-5">
      <div>
        <h2 className="text-xl font-bold text-ink">Work & study</h2>
        <p className="text-sm text-muted mt-1">Stability and ambition are attractive — share your path.</p>
      </div>
      <Field label="Education" required error={errors.educationLevel}>
        <SelectInput value={data.educationLevel} onChange={e => update('educationLevel', e.target.value)} options={EDUCATION_OPTIONS} error={errors.educationLevel} ariaLabel="Education" />
      </Field>
      <div className="grid grid-cols-1 sm:grid-cols-2 gap-4">
        <Field label="Field of study" hint="Optional — e.g. Medicine, Engineering, Islamic Studies">
          <TextInput value={data.educationField} onChange={e => update('educationField', e.target.value)} placeholder="e.g. Medicine" ariaLabel="Field of study" maxLength={120} />
        </Field>
        <Field label="Institution" hint="Optional — school or university">
          <TextInput value={data.educationInstitution} onChange={e => update('educationInstitution', e.target.value)} placeholder="e.g. University of Maryland" ariaLabel="Institution" maxLength={160} />
        </Field>
      </div>
      <Field label="Profession" required error={errors.profession} hint="What you do — 'Student', 'Software Engineer', 'Homemaker' all welcome">
          <TextInput value={data.profession} onChange={e => update('profession', e.target.value)} placeholder="Your profession or field of study" ariaLabel="Profession" error={errors.profession} maxLength={60} />
      </Field>
      <Field label="Employer / company" hint="Optional — where you work now">
        <TextInput value={data.employer} onChange={e => update('employer', e.target.value)} placeholder="e.g. Johns Hopkins Hospital" ariaLabel="Employer" maxLength={160} />
      </Field>
      <Field label="Income currency" hint="Pick your own currency — the income bands below are shown in it.">
          <SelectInput value={data.incomeCurrency || defaultIncomeCurrency(data.country)} onChange={e => {
            const next = e.target.value;
            update('incomeCurrency', next);
            // Bands differ per currency: a band picked in the old currency
            // would be meaningless in the new one, so it is re-picked —
            // except 'Prefer not to say', which means the same everywhere.
            if (data.incomeRange && data.incomeRange !== 'Prefer not to say') update('incomeRange', '');
          }}
           options={INCOME_CURRENCIES.map(c => ({ value: c.code, label: c.label }))}
           ariaLabel="Income currency" />
      </Field>
      <Field label="Income range" hint="Optional — some families ask, others prefer it stays private. You control visibility.">
          <SelectInput value={data.incomeRange} onChange={e => update('incomeRange', e.target.value)}
           options={incomeBandsFor(data.incomeCurrency || defaultIncomeCurrency(data.country))}
           placeholder="Optional" ariaLabel="Income range" />
      </Field>
    </div>
  );
}

// ── Step 5: Marriage intentions ─────────────────────────────────────────────
function StepIntentions({ data, update, errors }) {
  return (
    <div className="space-y-6">
      <div>
        <h2 className="text-xl font-bold text-ink">Timeline & family</h2>
        <p className="text-sm text-muted mt-1">Aligned timelines prevent heartbreak — be clear about where you stand.</p>
      </div>
      <Field label="Nikah timeline" required error={errors.timeline}>
        <OptionCards value={data.timeline} onChange={v => update('timeline', v)} options={TIMELINE_OPTIONS} />
      </Field>
      <Field label="Relocation openness">
        <OptionCards value={data.relocation} onChange={v => update('relocation', v)} options={RELOCATION_OPTIONS} />
      </Field>
      <Field label="Family involvement" required error={errors.familyInvolvement}>
        <OptionCards value={data.familyInvolvement} onChange={v => update('familyInvolvement', v)} options={FAMILY_INVOLVEMENT_OPTIONS} />
      </Field>
      <div className="grid grid-cols-1 sm:grid-cols-2 gap-4">
        <Field label="Current children status">
          <SelectInput value={data.childrenStatus} onChange={e => update('childrenStatus', e.target.value)} options={CHILDREN_OPTIONS} placeholder="Select" ariaLabel="Children status" />
        </Field>
        <Field label="Views on children">
          <SelectInput value={data.childrenPlans} onChange={e => update('childrenPlans', e.target.value)} options={CHILDREN_PLANS_OPTIONS} placeholder="Select" ariaLabel="Views on children" />
        </Field>
      </div>
      {/* Partner preferences (2026-11-10): the member's own criteria — they
          power the match sort, they are never browse filters on other
          people, and every one of them is optional. */}
      <div className="pt-2 border-t border-line/15">
        <h3 className="text-base font-bold text-ink mt-4 mb-1">What you are looking for</h3>
        <p className="text-sm text-muted mb-4">Optional — your preferences help us rank better matches for you. They are shown on your profile so families know what matters to you.</p>
        <div className="grid grid-cols-1 sm:grid-cols-2 gap-4">
          <Field label="Preferred age — from" error={errors.prefAgeMin}>
            <TextInput type="number" min="18" max="100" value={data.prefAgeMin} onChange={e => update('prefAgeMin', e.target.value)} placeholder="e.g. 22" ariaLabel="Preferred minimum age" error={errors.prefAgeMin} />
          </Field>
          <Field label="Preferred age — to" error={errors.prefAgeMax}>
            <TextInput type="number" min="18" max="100" value={data.prefAgeMax} onChange={e => update('prefAgeMax', e.target.value)} placeholder="e.g. 30" ariaLabel="Preferred maximum age" error={errors.prefAgeMax} />
          </Field>
          <Field label="Preferred height — from" error={errors.prefHeightMin}>
            <HeightChooser parts={data.prefHeightMinParts} onChange={p => update('prefHeightMinParts', p)} ariaLabel="Preferred minimum height" />
          </Field>
          <Field label="Preferred height — to" error={errors.prefHeightMax}>
            <HeightChooser parts={data.prefHeightMaxParts} onChange={p => update('prefHeightMaxParts', p)} ariaLabel="Preferred maximum height" />
          </Field>
          <Field label="Preferred education">
            <SelectInput value={data.prefEducation} onChange={e => update('prefEducation', e.target.value)} options={PREF_EDUCATION_OPTIONS} placeholder="Any" ariaLabel="Preferred education" />
          </Field>
          <Field label="Preferred location" hint="e.g. USA, or a city / state">
            <TextInput value={data.prefLocation} onChange={e => update('prefLocation', e.target.value)} placeholder="e.g. USA" ariaLabel="Preferred location" maxLength={120} />
          </Field>
        </div>
        <Field label="Must-haves" hint="The few things that matter most to you — comma-separated or a short sentence">
          <TextInput value={data.prefMustHaves} onChange={e => update('prefMustHaves', e.target.value)} placeholder="e.g. Prays daily, family-oriented, non-smoker" ariaLabel="Must-haves" maxLength={1000} />
        </Field>
      </div>
    </div>
  );
}

// ── Step 6 photo upload ──────────────────────────────────────────────────────
// M5 fix: onboarding had NO way to add a photo — "Privacy & photos" was
// visibility settings only. Uploads via POST /api/profiles/me/photo (the same
// endpoint Settings uses) so the photo exists before publish. Optional: the
// member can skip it and add one later from Settings.
function StepPhotoUpload() {
  const [photo, setPhoto] = useState(null);
  const [uploading, setUploading] = useState(false);
  const [error, setError] = useState('');
  const fileRef = useRef(null);

  // Returning member re-doing onboarding: show the photo they already have.
  useEffect(() => {
    api.getProfile('me').then(me => {
      if (me?.photo) setPhoto(me.photo);
    }).catch(() => {});
  }, []);

  const onFile = async (e) => {
    const file = e.target.files?.[0];
    if (!file) return;
    setError('');
    // Client-side type validation with the server's own wording
    // (Phase 2.3): the server sniffs the real bytes and answers
    // "Photo must be a JPEG, PNG or WebP image." — say it here first
    // instead of after a wasted upload. Server failure reasons are
    // surfaced verbatim below (err.message), never paraphrased.
    if (!['image/jpeg', 'image/png', 'image/webp'].includes(file.type)) {
      setError('Photo must be a JPEG, PNG or WebP image.');
      return;
    }
    // Fast feedback, same cap as the server (5 MB): without this an
    // oversize file is sent, the POST exceeds post_max_size, and the
    // server can only say the body never arrived.
    if (file.size > 5_000_000) {
      setError('Photo must be under 5 MB.');
      return;
    }
    setUploading(true);
    try {
      const res = await api.uploadPhoto(file);
      // Verify persistence before showing the photo: the backend returns the
      // photo path on success; re-fetch to confirm it stuck.
      const saved = res?.photo || (await api.getProfile('me').catch(() => null))?.photo || null;
      if (saved) {
        setPhoto(saved);
      } else {
        setError('The upload reached the server but the photo did not save. Please try again.');
      }
    } catch (err) {
      setError(err?.message || 'Could not upload that photo.');
    } finally {
      setUploading(false);
      if (fileRef.current) fileRef.current.value = '';
    }
  };

  const remove = async () => {
    setError('');
    try {
      await api.deletePhoto();
      setPhoto(null);
    } catch (err) {
      setError(err?.message || 'Could not remove the photo.');
    }
  };

  return (
    <Field label="Your photo" hint="A photo helps families recognise you — optional, and you control who sees it. Add one now or later from Settings; it follows the visibility rules you pick below.">
      <input ref={fileRef} type="file" accept="image/jpeg,image/png,image/webp" className="sr-file-input" onChange={onFile} aria-label="Upload a profile photo" />
      {photo ? (
        <div className="flex items-center gap-4">
          <img src={apiUrl(photo)} alt="Your profile photo" className="w-20 h-20 rounded-xl object-cover"
            style={{ border: '1px solid var(--color-border)' }} />
          <div className="flex gap-2 flex-wrap">
            <button type="button" onClick={() => fileRef.current?.click()} disabled={uploading} className="btn btn-secondary btn-sm">Change</button>
            <button type="button" onClick={remove} disabled={uploading} className="btn btn-ghost btn-sm">Remove</button>
          </div>
        </div>
      ) : (
        <button type="button" onClick={() => fileRef.current?.click()} disabled={uploading}
          className="w-full flex items-center justify-center gap-2 p-6 rounded-xl border-2 border-dashed transition-all disabled:opacity-60"
          style={{ borderColor: 'var(--color-border)', background: 'var(--color-surface)' }}>
          {uploading ? <Loader2 className="w-5 h-5 animate-spin" /> : <Camera className="w-5 h-5" />}
          <span className="text-sm font-medium">{uploading ? 'Uploading…' : 'Upload a photo'}</span>
        </button>
      )}
      {error && <p className="mt-2 text-xs" style={{ color: 'var(--color-danger)' }}>{error}</p>}
    </Field>
  );
}

// ── Step 6 video upload (2026-11-10) ───────────────────────────────────────
// Same discipline as the photo: one short video (30s, 25 MB), MP4/WebM,
// server-generated name, served through the same photo-tier gate. No
// transcoding — the file is stored as-is. The client checks duration before
// uploading (a <video> element reads loadedmetadata) so a too-long clip is
// refused instantly instead of after a 25 MB upload.
function StepVideoUpload() {
  const [video, setVideo] = useState(null);
  const [uploading, setUploading] = useState(false);
  const [error, setError] = useState('');
  const fileRef = useRef(null);
  const { url: videoUrl } = useAuthedImage(video);

  useEffect(() => {
    api.getProfile('me').then(me => {
      if (me?.video) setVideo(me.video);
    }).catch(() => {});
  }, []);

  const onFile = async (e) => {
    const file = e.target.files?.[0];
    if (!file) return;
    setError('');
    if (file.size > 25_000_000) {
      setError('Video must be under 25 MB.');
      return;
    }
    if (!/^video\/(mp4|webm)$/.test(file.type || '')) {
      setError('Video must be an MP4 or WebM file.');
      return;
    }
    // Duration check before the upload: a too-long clip is refused here,
    // not after 25 MB has crossed the wire.
    const tooLong = await new Promise(resolve => {
      const el = document.createElement('video');
      el.preload = 'metadata';
      el.onloadedmetadata = () => resolve(el.duration > 30);
      el.onerror = () => resolve(false); // unparseable here — the server decides
      el.src = URL.createObjectURL(file);
    });
    if (tooLong) {
      setError('Video must be 30 seconds or shorter.');
      return;
    }
    setUploading(true);
    try {
      const res = await api.uploadVideo(file);
      const saved = res?.video || (await api.getProfile('me').catch(() => null))?.video || null;
      if (saved) {
        setVideo(saved);
      } else {
        setError('The upload reached the server but the video did not save. Please try again.');
      }
    } catch (err) {
      setError(err?.message || 'Could not upload that video.');
    } finally {
      setUploading(false);
      if (fileRef.current) fileRef.current.value = '';
    }
  };

  const remove = async () => {
    setError('');
    try {
      await api.deleteVideo();
      setVideo(null);
    } catch (err) {
      setError(err?.message || 'Could not remove the video.');
    }
  };

  return (
    <Field label="A short video (optional)" hint="Up to 30 seconds — a hello, a few words about yourself. Same privacy as your photo: it follows the visibility rules you pick below. One video per profile; uploading a new one replaces it.">
      <input ref={fileRef} type="file" accept="video/mp4,video/webm" className="sr-file-input" onChange={onFile} aria-label="Upload a profile video" />
      {video ? (
        <div className="flex items-start gap-4">
          <video src={videoUrl || undefined} controls playsInline preload="metadata"
            className="w-36 aspect-[9/16] rounded-xl object-cover bg-black"
            style={{ border: '1px solid var(--color-border)' }} />
          <div className="flex gap-2 flex-wrap pt-1">
            <button type="button" onClick={() => fileRef.current?.click()} disabled={uploading} className="btn btn-secondary btn-sm">Replace</button>
            <button type="button" onClick={remove} disabled={uploading} className="btn btn-ghost btn-sm">Remove</button>
          </div>
        </div>
      ) : (
        <button type="button" onClick={() => fileRef.current?.click()} disabled={uploading}
          className="w-full flex items-center justify-center gap-2 p-6 rounded-xl border-2 border-dashed transition-all disabled:opacity-60"
          style={{ borderColor: 'var(--color-border)', background: 'var(--color-surface)' }}>
          {uploading ? <Loader2 className="w-5 h-5 animate-spin" /> : <Camera className="w-5 h-5" />}
          <span className="text-sm font-medium">{uploading ? 'Uploading…' : 'Upload a short video (30s max)'}</span>
        </button>
      )}
      {error && <p className="mt-2 text-xs" style={{ color: 'var(--color-danger)' }}>{error}</p>}
    </Field>
  );
}

// ── Step 6: Privacy & photos — the platform's signature control ─────────────
const PHOTO_ICONS = { globe: Globe, user: UserRound, lock: Lock };

function StepPrivacy({ data, update, errors }) {
  return (
    <div className="space-y-6">
      <div>
        <h2 className="text-xl font-bold text-ink">You control everything</h2>
        <p className="text-sm text-muted mt-1">Privacy is a right, not a premium feature. These settings can be changed anytime.</p>
      </div>

      <StepPhotoUpload />

      <StepVideoUpload />

      <Field label="Photo visibility" hint="Your photos, your rules — you decide who can open them, and you can change this any time.">
        <div className="grid gap-2.5">
          {PHOTO_ACCESS_OPTIONS.map(opt => {
            const Icon = PHOTO_ICONS[opt.icon];
            const active = data.photoAccess === opt.value;
            return (
              <button key={opt.value} type="button" onClick={() => update('photoAccess', opt.value)} aria-pressed={active}
                className={`flex items-start gap-3 p-4 rounded-xl border-2 text-left transition-all duration-200 ${active
                  ? 'border-primary bg-primary/5 shadow-[0_0_0_4px_var(--primary-subtle)]'
                  : 'border-line/20 bg-elevated hover:border-line/50'}`}>
                <span className={`w-9 h-9 rounded-lg flex items-center justify-center flex-shrink-0 ${active ? 'bg-primary text-white' : 'bg-line/15 text-muted'}`}>
                  <Icon className="w-4 h-4" />
                </span>
                <span className="flex-1">
                  <span className={`block text-sm font-semibold ${active ? 'text-primary' : 'text-ink'}`}>{opt.label}</span>
                  <span className="block text-xs text-muted mt-0.5">{opt.desc}</span>
                </span>
                {active && <Check className="w-5 h-5 text-primary flex-shrink-0" strokeWidth={3} />}
              </button>
            );
          })}
        </div>
        <p className="text-xs text-muted mt-2">Profiles with photos get more matches.</p>
      </Field>

      <Field label="Profile visibility">
        <OptionCards value={data.profileVisibility} onChange={v => update('profileVisibility', v)} options={PROFILE_VISIBILITY_OPTIONS} />
      </Field>

      {/* No "incognito" toggle (2026-11-09, P0 batch): it promised "view
          profiles without appearing in anyone's visitor list or online
          status" — but there is no visitor list and no online status
          anywhere in the product, so the toggle was a fiction. Profile
          visibility above is the real control for staying out of browse. */}

      <div className="p-3.5 rounded-xl bg-primary/5 border border-primary/15 flex items-start gap-2.5">
        <Lock className="w-4 h-4 text-primary flex-shrink-0 mt-0.5" />
        <p className="text-xs text-muted leading-relaxed">
          <strong className="text-ink font-semibold">You stay in control:</strong> photos stay blurred until you choose to reveal them, and you can hide them again at any time from Settings.
        </p>
      </div>

      <Field label="Profile management" required error={errors.managementMode}>
        <div className="grid gap-2.5 sm:grid-cols-2">
          {MANAGEMENT_MODES.map(mode => {
            const Icon = mode.value === 'self' ? UserRound : Shield;
            const active = data.managementMode === mode.value;
            return (
              <button key={mode.value} type="button" onClick={() => update('managementMode', mode.value)} aria-pressed={active}
                className={`p-4 rounded-xl border-2 text-left transition-all duration-200 ${active
                  ? 'border-primary bg-primary/5 shadow-[0_0_0_4px_var(--primary-subtle)]'
                  : 'border-line/20 bg-elevated hover:border-line/50'}`}>
                <span className={`w-9 h-9 rounded-lg flex items-center justify-center mb-2 ${active ? 'bg-primary text-white' : 'bg-line/15 text-muted'}`}>
                  <Icon className="w-4 h-4" />
                </span>
                <span className={`block text-sm font-semibold ${active ? 'text-primary' : 'text-ink'}`}>{mode.label}</span>
                <span className="block text-xs text-muted mt-0.5">{mode.desc}</span>
              </button>
            );
          })}
        </div>
      </Field>

      <AnimatePresence>
        {data.managementMode === 'guardian' && (
          <motion.div initial={{ opacity: 0, height: 0 }} animate={{ opacity: 1, height: 'auto' }} exit={{ opacity: 0, height: 0 }} className="overflow-hidden">
            <div className="grid grid-cols-1 sm:grid-cols-2 gap-4 pt-1">
              <Field label="Guardian's name" required error={errors.guardianName}>
                <TextInput value={data.guardianName} onChange={e => update('guardianName', e.target.value)} placeholder="e.g. Muhammad H. (father)" error={errors.guardianName} ariaLabel="Guardian's name" />
              </Field>
              <Field label="Guardian's email" required error={errors.guardianEmail} hint="They'll receive a secure link to view this profile — view only, they cannot edit it">
                <TextInput type="email" value={data.guardianEmail} onChange={e => update('guardianEmail', e.target.value)} placeholder="guardian@email.com" error={errors.guardianEmail} ariaLabel="Guardian's email" />
              </Field>
            </div>
          </motion.div>
        )}
      </AnimatePresence>
    </div>
  );
}

// ── Step 7: Review & publish ────────────────────────────────────────────────
const REVIEW_SECTIONS = [
  { step: 1, title: 'About you', fields: [['displayName', 'Name'], ['gender', 'I am a'], ['seekingGender', 'Seeking'], ['age', 'Age'], ['city', 'City'], ['country', 'Country'], ['heightParts', 'Height'], ['maritalStatus', 'Marital status'], ['build', 'Build']] },
  { step: 2, title: 'Faith & practice', fields: [['sect', 'Sect'], ['religiosity', 'Religiosity'], ['prayer', 'Prayers'], ['marja', "Marja'"], ['modesty', 'Modesty'], ['diet', 'Diet'], ['convertStatus', 'Muslim background']] },
  { step: 3, title: 'Background & lineage', fields: [['syedStatus', 'Syed status'], ['ethnicity', 'Ethnicity'], ['citizenships', 'Citizenships'], ['languages', 'Languages'], ['residencyStatus', 'Residency'], ['hobbies', 'Hobbies'], ['hobbiesOther', 'Other hobbies']] },
  { step: 4, title: 'Education & career', fields: [['educationLevel', 'Education'], ['educationField', 'Field of study'], ['educationInstitution', 'Institution'], ['profession', 'Profession'], ['employer', 'Employer'], ['incomeRange', 'Income']] },
  { step: 5, title: 'Marriage intentions', fields: [['timeline', 'Timeline'], ['relocation', 'Relocation'], ['familyInvolvement', 'Family involvement'], ['childrenStatus', 'Children'], ['childrenPlans', 'Views on children'], ['prefAgeMin', 'Preferred age from'], ['prefAgeMax', 'Preferred age to'], ['prefHeightMinParts', 'Preferred height from'], ['prefHeightMaxParts', 'Preferred height to'], ['prefEducation', 'Preferred education'], ['prefLocation', 'Preferred location'], ['prefMustHaves', 'Must-haves']] },
  { step: 6, title: 'Privacy & management', fields: [['photoAccess', 'Photo visibility'], ['profileVisibility', 'Profile visibility'], ['managementMode', 'Managed by']] }
];

const FIELD_LABELS = {
  female: 'Woman', male: 'Man',
  'sadat-both': 'Syed — both sides', 'syed-paternal': 'Syed — paternal', 'non-syed': 'No', prefer: 'Private',
  'very-practicing': 'Very practicing', practicing: 'Practicing', moderately: 'Moderately practicing', learning: 'Reconnecting', cultural: 'Culturally connected', 'prefer-not-to-say': 'Prefer not to say',
  now: 'Ready for nikah now', '6m': 'Within 6 months', '1y': 'Within 6–12 months', '2y': 'Within 1–2 years', exploring: 'Exploring openly',
  anywhere: 'Anywhere', 'same-country': 'Same country', 'same-city': 'Same city', discuss: 'Open to discuss',
  'from-start': 'From the start', 'after-match': 'After compatibility', 'wali-required': 'Wali in all talks', 'couple-first': 'Couple first',
  public: 'Everyone', members: 'Members only', private: 'Private',
  // Old drafts may still carry the retired values — both normalized to
  // 'members' at save, so the review screen says the same.
  request: 'Members only', match: 'Members only',
  discoverable: 'Discoverable', limited: 'Limited', hidden: 'Incognito',
  self: 'Self-managed', guardian: 'Guardian-managed',
  'Prefer not to say': 'Private'
};

function fmt(field, value) {
  // Height chooser parts render as the feet/inches form profiles show.
  if (field.endsWith('Parts')) { const cm = heightPartsToCm(value); return cm !== null ? cmToFeetInches(cm) : '—'; }
  if (Array.isArray(value)) return value.length ? value.join(', ') : '—';
  if (!value) return '—';
  return FIELD_LABELS[value] || value;
}

// ── Step 7: Your story (Phase 2.2) ────────────────────────────────────
// "About you" and "What you're looking for" are their OWN step, before
// Final check, with the character minimums stated here — Final check
// never introduces a required field a member hasn't already seen.
function StepStory({ data, update, errors }) {
  return (
    <div className="space-y-6">
      <div>
        <h2 className="text-xl font-bold text-ink">Your story</h2>
        <p className="text-sm text-muted mt-1">Two short pieces of writing — this is what families actually read. Minimums: 30 characters about you, 20 about what you are looking for.</p>
      </div>
      <Field label="About you" required error={errors.bio} hint={`${data.bio.trim().length}/30 characters minimum`}>
        <textarea rows={4} value={data.bio} onChange={e => update('bio', e.target.value)}
          placeholder="Tell others about yourself, your values, and what a peaceful home looks like to you…"
          className={`${inputCls} resize-none ${errors.bio ? 'border-danger' : 'border-line/30'}`} maxLength={1200} aria-label="About you" />
      </Field>
      <Field label="What you're looking for" required error={errors.lookingFor} hint={`${data.lookingFor.trim().length}/20 characters minimum`}>
        <textarea rows={3} value={data.lookingFor} onChange={e => update('lookingFor', e.target.value)}
          placeholder="Describe the partner and marriage you're hoping for…"
          className={`${inputCls} resize-none ${errors.lookingFor ? 'border-danger' : 'border-line/30'}`} maxLength={800} aria-label="What you are looking for" />
      </Field>
    </div>
  );
}

// ── Step 8: Final check — REVIEW ONLY (Phase 2.2) ─────────────────────
// No editors live here: every field was collected on its own step, and
// this screen can never introduce a new required field. Editing happens
// via the per-section Edit jumps.
const REVIEW_SECTIONS_WITH_STORY = [
  ...REVIEW_SECTIONS,
  { step: 7, title: 'Your story', fields: [['bio', 'About you'], ['lookingFor', "What you're looking for"]] }
];

function StepReview({ data, goTo }) {
  return (
    <div className="space-y-6">
      <div>
        <h2 className="text-xl font-bold text-ink">Final check</h2>
        <p className="text-sm text-muted mt-1">Review everything, then publish. Tap "Edit" on any section to jump back.</p>
      </div>

      {REVIEW_SECTIONS_WITH_STORY.map(section => (
        <div key={section.step} className="rounded-xl border border-line/20 overflow-hidden">
          <div className="flex items-center justify-between px-4 py-2.5 bg-primary/5 border-b border-line/15">
            <h3 className="text-sm font-bold text-ink">{section.title}</h3>
            <button onClick={() => goTo(section.step, true)} className="text-xs font-semibold text-primary hover:underline">Edit</button>
          </div>
          <dl className="grid grid-cols-1 sm:grid-cols-2 gap-x-6 gap-y-1 p-4">
            {section.fields.map(([key, label]) => (
              <div key={key} className="flex items-baseline justify-between gap-3 py-1 border-b border-line/10 last:border-0">
                <dt className="text-xs text-muted flex-shrink-0">{label}</dt>
                <dd className="text-xs font-semibold text-ink text-right truncate">{fmt(key, data[key])}</dd>
              </div>
            ))}
          </dl>
        </div>
      ))}

      <div className="p-3.5 rounded-xl bg-success/5 border border-success/15 flex items-start gap-2.5">
        <Check className="w-4 h-4 text-success flex-shrink-0 mt-0.5" />
        <p className="text-xs text-muted leading-relaxed">
          By publishing you confirm your details are truthful. Profiles are reviewed for community safety — misrepresentation may result in removal. Your <strong className="text-ink">photo and contact details stay protected</strong> under the privacy settings above. How browse works: your profile appears in browse as soon as any one of your city, country, bio or family line is saved — publishing completes your profile; it is not what makes it visible.
        </p>
      </div>
    </div>
  );
}

// ── Published member's /profile home (2026-12-16) ───────────────────────────
// What a member whose profile is already live sees instead of the wizard:
// the server's own verdict (visible in browse, completeness %, what's
// missing), their profile sections exactly as stored, and per-section Edit
// actions that enter the wizard at that section in edit mode. "View my
// profile" opens the public detail page — the profile as members see it.
function ProfileLiveHome({ data, profile, recovery, completeness, onEdit, onView, onDashboard,
  emailVerified, onResendVerification, verifySending, verifyMsg, verifyUrl, onChangeEmail,
  showPublish, onPublish, livePublishing, livePublishError, justPublished }) {
  const visible = recovery ? recovery.visible === true : (profile && profile.visibility !== 'private');
  const missingAll = recovery && Array.isArray(recovery.checklist) ? recovery.checklist.filter(i => !i.done) : [];
  const unverified = emailVerified === false;
  // Round-4: for an unverified member the "Verify your email" checklist
  // item is NOT an inert chip on this view — it becomes the actionable
  // verify block below, carrying the resend control. (The entry gate
  // routes here on row completeness alone, so before this fix an
  // unverified member's return visit was a dead end: the one step that
  // gates publishing and messaging could not be acted on anywhere on
  // the page.)
  const missing = unverified ? missingAll.filter(i => i.key !== 'email') : missingAll;
  return (
    <Layout>
      <main className="max-w-5xl mx-auto px-4 sm:px-6 py-8 sm:py-12">
        <div className="mb-8 sm:mb-10">
          <div className="flex items-center gap-2 text-xs font-bold uppercase tracking-widest text-primary mb-2">
            <Check className="w-3.5 h-3.5" /> My profile
          </div>
          <div className="flex flex-wrap items-end justify-between gap-4">
            <div>
              <h1 className="text-2xl sm:text-3xl font-bold text-ink">
                {visible ? 'Your profile is live' : 'Your profile is published'}
              </h1>
              <p className="text-sm text-muted mt-1">
                {recovery?.visibleReason || (visible ? 'Members can find you in browse.' : 'Only you can see it right now.')}
              </p>
            </div>
            <CompletenessRing value={completeness} />
          </div>
          {missing.length > 0 && (
            <div className="mt-5 rounded-xl border border-line/20 bg-elevated px-4 py-3">
              <p className="text-sm text-ink"><strong>{typeof completeness === 'number' ? `${completeness}% complete.` : 'Still to add:'}</strong> {typeof completeness === 'number' && <span className="text-muted">Still to add:</span>}</p>
              <div className="flex flex-wrap gap-2 mt-2">
                {missing.map(i => (
                  <span key={i.key} className="text-xs font-semibold px-2.5 py-1 rounded-full bg-primary/10 text-primary">{i.label}</span>
                ))}
              </div>
            </div>
          )}
          {unverified && (
            <div className="mt-5 rounded-xl border border-amber-500/40 bg-amber-500/10 px-4 py-3.5">
              <p className="text-sm font-bold text-ink">Verify your email</p>
              <p className="text-sm text-muted mt-1">
                Verify your email to publish your profile and message a match. Check your inbox for the verification link — it may be in spam.
                {verifyMsg && <span className="block mt-1 text-xs opacity-80">{verifyMsg}</span>}
                {verifyUrl && (
                  <a href={verifyUrl} className="block mt-1 text-xs font-semibold underline break-all" style={{ color: 'var(--color-primary)' }}>
                    {verifyUrl}
                  </a>
                )}
              </p>
              <div className="flex flex-wrap gap-2 mt-3">
                <button
                  onClick={onResendVerification}
                  disabled={verifySending}
                  className="px-4 py-2 rounded-lg text-sm font-semibold text-white disabled:opacity-60"
                  style={{ background: 'var(--color-primary)' }}
                >
                  {verifySending ? 'Sending…' : 'Resend email'}
                </button>
                <button
                  onClick={onChangeEmail}
                  className="px-4 py-2 rounded-lg text-sm font-semibold"
                  style={{ background: 'var(--color-elevated)', border: '1px solid var(--color-border)', color: 'var(--color-ink)' }}
                >
                  Change email
                </button>
              </div>
            </div>
          )}
          {!unverified && justPublished && (
            <div className="mt-5 p-3.5 rounded-xl bg-success/5 border border-success/15 flex items-start gap-2.5">
              <Check className="w-4 h-4 text-success flex-shrink-0 mt-0.5" />
              <p className="text-xs text-muted leading-relaxed">
                <strong className="text-ink">Your profile is published.</strong> You can keep editing any section below — your profile stays live while you edit.
              </p>
            </div>
          )}
          {!unverified && !justPublished && showPublish && (
            <div className="mt-5 rounded-xl border border-line/20 bg-elevated px-4 py-3.5">
              <p className="text-sm text-ink">
                <strong>One last step:</strong>{' '}
                <span className="text-muted">your details are saved — publish to complete your profile.</span>
              </p>
              {livePublishError && (
                <p className="mt-2 text-xs text-danger flex items-center gap-1" role="alert">
                  <AlertCircle className="w-3.5 h-3.5" /> {livePublishError}
                </p>
              )}
              <button onClick={onPublish} disabled={livePublishing} className="button primary px-6 py-3 font-semibold mt-3 disabled:opacity-60">
                {livePublishing ? 'Publishing…' : 'Publish my profile'}
              </button>
            </div>
          )}
          <div className="flex flex-wrap gap-3 mt-6">
            <button onClick={onView} className="button primary px-6 py-3 font-semibold">View my profile</button>
            <button onClick={onDashboard} className="px-6 py-3 rounded-xl text-sm font-semibold" style={{ background: 'var(--color-elevated)', border: '1px solid var(--color-border)', color: 'var(--color-ink)' }}>
              Open dashboard
            </button>
          </div>
        </div>

        <div className="space-y-6">
          {REVIEW_SECTIONS.map(section => (
            <div key={section.step} className="rounded-xl border border-line/20 overflow-hidden bg-elevated">
              <div className="flex items-center justify-between px-4 py-2.5 bg-primary/5 border-b border-line/15">
                <h3 className="text-sm font-bold text-ink">{section.title}</h3>
                <button onClick={() => onEdit(section.step)} className="text-xs font-semibold text-primary hover:underline">Edit</button>
              </div>
              <dl className="grid grid-cols-1 sm:grid-cols-2 gap-x-6 gap-y-1 p-4">
                {section.fields.map(([key, label]) => (
                  <div key={key} className="flex items-baseline justify-between gap-3 py-1 border-b border-line/10 last:border-0">
                    <dt className="text-xs text-muted flex-shrink-0">{label}</dt>
                    <dd className="text-xs font-semibold text-ink text-right truncate">{fmt(key, data[key])}</dd>
                  </div>
                ))}
              </dl>
            </div>
          ))}

          <div className="rounded-xl border border-line/20 overflow-hidden bg-elevated">
            <div className="flex items-center justify-between px-4 py-2.5 bg-primary/5 border-b border-line/15">
              <h3 className="text-sm font-bold text-ink">Your story</h3>
              <button onClick={() => onEdit(7)} className="text-xs font-semibold text-primary hover:underline">Edit</button>
            </div>
            <div className="p-4 space-y-4">
              <div>
                <p className="text-xs text-muted mb-1">About you</p>
                <p className="text-sm text-ink whitespace-pre-line">{data.bio || '—'}</p>
              </div>
              <div>
                <p className="text-xs text-muted mb-1">What you&rsquo;re looking for</p>
                <p className="text-sm text-ink whitespace-pre-line">{data.lookingFor || '—'}</p>
              </div>
            </div>
          </div>
        </div>
      </main>
    </Layout>
  );
}









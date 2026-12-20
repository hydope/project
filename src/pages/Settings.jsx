import { usePageTitle } from '../lib/usePageTitle';
import { PHOTO_PRIVACY_SENTENCE } from '../lib/photoPrivacy';
import { useState, useEffect, useRef } from 'react';
import { useSearchParams } from 'react-router-dom';
import { readIsDark, writeIsDark, applyIsDark } from '../lib/theme';
import Layout from '../layouts/MainLayout';
import { useAuth } from '../lib/auth/AuthContext';
import GetVerified from '../components/GetVerified';
import PhotoUpload from '../components/PhotoUpload';
import VideoUpload from '../components/VideoUpload';
import { cmToHeightParts, heightPartsToCm } from '../lib/height';
import HeightChooser from '../components/HeightChooser';
import { PREF_EDUCATION_OPTIONS } from '../lib/onboardingData';
import WaliLinks from '../components/WaliLinks';
import PhotoControlCentre from '../components/PhotoControlCentre';
import ConfirmDialog from '../components/ConfirmDialog';
import { DELETION_REASONS } from '../lib/api/safety';
import {
  Shield, Bell, User, Lock, Moon, Sun, AlertTriangle, X
} from 'lucide-react';

// Hide-any-field (2026-11-09): every user-provided profile detail, grouped
// by onboarding section. Keys are the payload keys visibleProfile() returns
// ('heightCm' for height, 'children' for children status, 'expectations'
// for "what I'm looking for"). Shown by default; a field in `hiddenFields`
// is omitted from the card and detail page for other viewers — but the
// stored value is still used for matching and filters. Not hideable:
// display name, verification badges, the guardian badge, the photo (it has
// its own visibility tiers). Marja is never displayed at all, so it has no
// toggle.
const HIDEABLE_FIELDS = [
  { section: 'Basics', fields: [
    { key: 'age', label: 'Age' },
    { key: 'gender', label: 'Gender' },
    { key: 'seekingGender', label: "Who I'm seeking" },
    { key: 'heightCm', label: 'Height' },
    { key: 'city', label: 'City' },
    { key: 'country', label: 'Country' },
    { key: 'maritalStatus', label: 'Marital status' },
  ] },
  { section: 'Faith', fields: [
    { key: 'sect', label: 'Sect' },
    { key: 'religiosity', label: 'Religiosity' },
    { key: 'prayer', label: 'Prayer' },
    { key: 'modesty', label: 'Modesty' },
    { key: 'diet', label: 'Diet' },
  ] },
  { section: 'Background', fields: [
    { key: 'syedStatus', label: 'Syed / Sadat status' },
    { key: 'ethnicity', label: 'Ethnicity' },
    { key: 'subEthnicity', label: 'Sub-ethnicity' },
    { key: 'languages', label: 'Languages' },
    { key: 'citizenships', label: 'Citizenship' },
    // Profile depth (2026-11-10).
    { key: 'residencyStatus', label: 'Residency status' },
    { key: 'build', label: 'Build' },
    { key: 'hobbies', label: 'Hobbies' },
    { key: 'convertStatus', label: 'Muslim background' },
  ] },
  { section: 'Career', fields: [
    { key: 'educationLevel', label: 'Education' },
    // Profile depth (2026-11-10).
    { key: 'educationField', label: 'Field of study' },
    { key: 'educationInstitution', label: 'Institution' },
    { key: 'profession', label: 'Profession' },
    { key: 'employer', label: 'Employer' },
    { key: 'incomeRange', label: 'Income range' },
  ] },
  { section: 'Intentions', fields: [
    { key: 'timeline', label: 'Nikah timeline' },
    { key: 'relocation', label: 'Willing to relocate' },
    { key: 'familyInvolvement', label: 'Family involvement' },
    { key: 'children', label: 'Children' },
    { key: 'childrenPlans', label: 'Plans for children' },
  ] },
  // Partner preferences (2026-11-10): the viewer's own criteria, shown on
  // their profile — hideable like any other detail.
  { section: 'Partner preferences', fields: [
    { key: 'prefAgeMin', label: 'Preferred age — from' },
    { key: 'prefAgeMax', label: 'Preferred age — to' },
    { key: 'prefHeightMinCm', label: 'Preferred height — from' },
    { key: 'prefHeightMaxCm', label: 'Preferred height — to' },
    { key: 'prefEducation', label: 'Preferred education' },
    { key: 'prefLocation', label: 'Preferred location' },
    { key: 'prefMustHaves', label: 'Must-haves' },
  ] },
  { section: 'Story', fields: [
    { key: 'bio', label: 'About me (bio)' },
    { key: 'expectations', label: "What I'm looking for" },
    { key: 'aboutFamily', label: 'About my family' },
  ] },
];

// Settings are per-member: the key follows the signed-in account
// (sh_session.uid), never the bare browser. Two accounts on one browser must
// never read each other's privacy choices. Same-device preferences only —
// nothing here claims server enforcement.
const SETTINGS_BASE = 'shiarishta_settings';
// Profile visibility has only two tiers: Public and Private. A legacy
// stored value of 'members' behaved exactly like Public server-side
// (profiles are browsable by guests), so it is normalized to 'public'
// wherever it is loaded — the control then displays Public, and saving
// writes 'public' or 'private', never 'members'. Photo visibility keeps
// all three tiers and is NOT normalized by this helper.
function normalizeProfileVisibility(v) {
  return v === 'private' ? 'private' : 'public';
}

function settingsKey() {
  try {
    const raw = localStorage.getItem('sh_session');
    const uid = raw ? JSON.parse(raw)?.uid : null;
    return uid ? `${SETTINGS_BASE}::${uid}` : SETTINGS_BASE;
  } catch {
    return SETTINGS_BASE;
  }
}

// Profile-form draft (2026-12-16): the Profile tab's fields used to live
// only in React state until a save — a chunk-heal hard reload (or any
// refresh) mid-edit wiped everything typed since the last save, which is
// exactly what happened to Syed filling in his own profile. The draft
// autosaves the editable profile fields to localStorage and restores
// them on the next visit. Keyed per signed-in member exactly like
// settingsKey() — and unlike settingsKey() there is NO bare-key fallback:
// without a uid there is no draft, so one account's unsaved edits can
// never surface in another account's form on a shared browser.
const PROFILE_DRAFT_BASE = 'sr_profile_draft';
function profileDraftKey() {
  try {
    const raw = localStorage.getItem('sh_session');
    const uid = raw ? JSON.parse(raw)?.uid : null;
    return uid ? `${PROFILE_DRAFT_BASE}_${uid}` : null;
  } catch {
    return null;
  }
}

// Draft scope: exactly the Profile tab's `profile` form state (display
// name, email, bio, "What I'm looking for", city, country, phone,
// partner preferences) plus the
// username field — the fields that form edits. Passwords, sessions,
// delete-account, privacy toggles and notification prefs are NOT in the
// draft: they live in separate state with their own save flows, and are
// excluded by construction.
const PROFILE_DRAFT_FIELDS = [
  'displayName', 'email', 'phone', 'city', 'country', 'bio', 'expectations',
  'prefAgeMin', 'prefAgeMax', 'prefHeightMinParts', 'prefHeightMaxParts',
  'prefEducation', 'prefLocation', 'prefMustHaves',
];
// Fixed-shape picker so a draft and the server snapshot compare by value
// (JSON.stringify over a stable key order, scalars coerced to strings).
function pickProfileDraftFields(profile) {
  const out = {};
  for (const k of PROFILE_DRAFT_FIELDS) {
    if (k === 'prefHeightMinParts' || k === 'prefHeightMaxParts') {
      const parts = profile?.[k];
      out[k] = { feet: String(parts?.feet ?? ''), inches: String(parts?.inches ?? '') };
    } else {
      out[k] = String(profile?.[k] ?? '');
    }
  }
  return out;
}

export default function Settings() {
  usePageTitle('Settings');
  const { user, logout } = useAuth();
  // Deep-link a tab: /settings?tab=privacy (used by the Dashboard photo
  // nudge). Unknown values fall back to 'profile'.
  const [searchParams] = useSearchParams();
  const [activeTab, setActiveTab] = useState(() => {
    const t = searchParams.get('tab');
    return ['profile', 'privacy', 'notifications', 'appearance', 'security', 'account'].includes(t) ? t : 'profile';
  });
  const [saved, setSaved] = useState(false);
  const [saveError, setSaveError] = useState('');
  const [bioSaving, setBioSaving] = useState(false);
  const [theme, setTheme] = useState(readIsDark() ? 'dark' : 'light');

  // Public handle — the member-chosen username (e.g. "zainab.h") they can be
  // addressed by. Optional; enforced unique server-side.
  const [username, setUsername] = useState('');
  const [usernameNote, setUsernameNote] = useState('');
  const [usernameSaving, setUsernameSaving] = useState(false);

  // State used by the load-on-mount effect below is declared BEFORE it
  // (2026-11-24, Phase 5 lint fix): a hook dependency array — and any
  // render-time read — is evaluated during render, so reading a const
  // above its declaration is a TDZ crash on every render. Handlers and
  // effects only run after the whole component body has executed,
  // which is why this ever worked; the order is now honest.
  const [profile, setProfile] = useState({
    displayName: user?.displayName || '',
    email: user?.email || '',
    phone: '', city: '', country: '', bio: '', expectations: '',
    // Partner preferences (2026-11-10): editable here, saved by the same
    // "Save account changes" button. The other new detail fields follow the
    // existing pattern — collected in onboarding, editable by re-running it
    // (which pre-fills from the server profile).
    prefAgeMin: '', prefAgeMax: '', prefHeightMinParts: { feet: '', inches: '' }, prefHeightMaxParts: { feet: '', inches: '' },
    prefEducation: '', prefLocation: '', prefMustHaves: '',
  });
  // True once the owner profile has loaded from the server. The Save button
  // stays disabled until then: the fields start blank, and sending blanks
  // would wipe the stored city/country/phone before they ever load.
  const [profileLoaded, setProfileLoaded] = useState(false);

  // Profile-form draft (2026-12-16): see profileDraftKey() above. The
  // restore decision waits for BOTH server loads (profile + bio), then
  // freezes the server snapshot the draft is compared against.
  const [bioLoaded, setBioLoaded] = useState(false);
  const [draftRestored, setDraftRestored] = useState(false);
  const [draftNoteVisible, setDraftNoteVisible] = useState(false);
  const serverSnapshotRef = useRef(null); // { profile, username } — last-known server values of the drafted fields
  const expectationsLoadedRef = useRef(null); // server value of "What I'm looking for" at load — the save pre-check compares against it
  const draftGateRef = useRef(false); // true once the restore decision has been made
  const pccSyncedRef = useRef(null); // { photoVisibility, profileVisibility } — the values this form and the server last agreed on; the Photo Control Centre sync below may only move the form when it still shows these (a member's unsaved edit is never stomped, 2026-12-20)
  const profileRef = useRef(profile);
  const usernameRef = useRef(username);

  const [privacy, setPrivacy] = useState({
    profileVisibility: 'public', photoVisibility: 'members',
    contactVisibility: 'members',
    // "Show online status" was removed (2026-11-09, P0 batch): no online
    // status is displayed anywhere in the product, so the toggle promised
    // a feature that did not exist. The two toggles below are enforced by
    // the server — blockUnverified hides your profile from unverified
    // members and blocks their interest; allowFamilyView gates wali links.
    allowFamilyView: true, blockUnverified: false,
    // First Connections (2026-11-11): opt-in to be suggested to new
    // members. Default off — nobody is put forward until they choose it.
    openToIntroductions: false,
    // Marja opt-in (2026-12-14): hidden by default, as promised.
    marjaVisible: false
  });
  const [privacySaved, setPrivacySaved] = useState('');

  // Hide-any-field (2026-11-09): payload keys the member wants hidden from
  // other viewers. Empty = everything shown (the default).
  const [hiddenFields, setHiddenFields] = useState([]);
  const toggleHiddenField = (key) => {
    setHiddenFields(prev => prev.includes(key) ? prev.filter(k => k !== key) : [...prev, key]);
  };

  const [blocks, setBlocks] = useState([]);
  const [mutes, setMutes] = useState([]);

  const [myReports, setMyReports] = useState([]);

  const [notifications, setNotifications] = useState({
    emailInterests: true, emailMessages: true, emailMatches: true, emailWeeklyDigest: true,
    // Phase 6.3: the push* keys are gone from state and UI — push is not
    // live, and a saved-but-never-sent toggle is a dead control. Stored
    // prefs from before keep their push keys server-side, simply unread.
  });
  const [notifNote, setNotifNote] = useState('');

  // Draft helpers (2026-12-16). They read refs only, so the save handlers
  // below can call them regardless of declaration order. reconcileDraft
  // keeps localStorage in step with the form: it writes the draft while
  // the form differs from the server snapshot, and removes it the moment
  // the form matches the server again (saved, or manually reverted).
  const currentDraftValues = () => ({
    profile: pickProfileDraftFields(profileRef.current),
    username: usernameRef.current || '',
  });
  const reconcileDraft = () => {
    const key = profileDraftKey();
    const snapshot = serverSnapshotRef.current;
    if (!key || !snapshot || !draftGateRef.current) return;
    try {
      if (JSON.stringify(currentDraftValues()) === JSON.stringify(snapshot)) {
        localStorage.removeItem(key);
      } else {
        localStorage.setItem(key, JSON.stringify({ ...currentDraftValues(), savedAt: Date.now() }));
      }
    } catch { /* storage full — non-fatal */ }
  };
  const discardDraft = () => {
    const snapshot = serverSnapshotRef.current;
    if (snapshot) {
      setProfile(pp => ({ ...pp, ...snapshot.profile }));
      setUsername(snapshot.username);
    }
    const key = profileDraftKey();
    if (key) { try { localStorage.removeItem(key); } catch { /* ignore */ } }
    setDraftRestored(false);
    setDraftNoteVisible(false);
  };

  // Load the current handle once so the field is not blank for members who
  // already set one. The same owner payload carries the server truth for the
  // privacy toggles, the location/phone fields and the blocked list — Settings
  // used to show localStorage defaults for all of them (2026-11-09, P0 batch).
  useEffect(() => {
    let cancelled = false;
    (async () => {
      try {
        const { api } = await import('../lib/api/client');
        const me = await api.getProfile(user?.uid);
        if (cancelled || !me) return;
        setProfileLoaded(true);
        if (me?.username) setUsername(me.username);
        // Hidden profile details (2026-11-09): the owner payload carries
        // `hiddenFields` — the list this member chose to hide.
        if (Array.isArray(me?.hiddenFields)) setHiddenFields(me.hiddenFields);
        setProfile((pp) => ({
          ...pp,
          city: typeof me.city === 'string' ? me.city : pp.city,
          country: typeof me.country === 'string' ? me.country : pp.country,
          phone: typeof me.contactPhone === 'string' ? me.contactPhone : pp.phone,
          // Partner preferences (2026-11-10): heights come back as cm and
          // become chooser parts (2026-11-14 — picked, never typed).
          prefAgeMin: me.prefAgeMin != null ? String(me.prefAgeMin) : pp.prefAgeMin,
          prefAgeMax: me.prefAgeMax != null ? String(me.prefAgeMax) : pp.prefAgeMax,
          prefHeightMinParts: me.prefHeightMinCm != null ? cmToHeightParts(me.prefHeightMinCm) : pp.prefHeightMinParts,
          prefHeightMaxParts: me.prefHeightMaxCm != null ? cmToHeightParts(me.prefHeightMaxCm) : pp.prefHeightMaxParts,
          prefEducation: typeof me.prefEducation === 'string' ? me.prefEducation : pp.prefEducation,
          prefLocation: typeof me.prefLocation === 'string' ? me.prefLocation : pp.prefLocation,
          prefMustHaves: typeof me.prefMustHaves === 'string' ? me.prefMustHaves : pp.prefMustHaves,
          // "What I'm looking for" (Round-3, item 1): the wizard's story
          // text lives on the same profile row (the `expectations`
          // column) and is editable here — until now this page had no
          // field for it at all, so the text could only ever be changed
          // by re-running the wizard.
          expectations: typeof me.expectations === 'string' ? me.expectations : pp.expectations,
        }));
        if (typeof me.expectations === 'string') expectationsLoadedRef.current = me.expectations;
        setPrivacy((p) => ({
          ...p,
          profileVisibility: normalizeProfileVisibility(me.visibility || p.profileVisibility),
          photoVisibility: me.photosVisibility || p.photoVisibility,
          contactVisibility: me.contactVisibility || p.contactVisibility,
          blockUnverified: typeof me.blockUnverified === 'boolean' ? me.blockUnverified : p.blockUnverified,
          allowFamilyView: typeof me.allowFamilyView === 'boolean' ? me.allowFamilyView : p.allowFamilyView,
          openToIntroductions: typeof me.openToIntroductions === 'boolean' ? me.openToIntroductions : p.openToIntroductions,
          marjaVisible: typeof me.marjaVisible === 'boolean' ? me.marjaVisible : p.marjaVisible,
        }));
        pccSyncedRef.current = {
          photoVisibility: me.photosVisibility || 'members',
          profileVisibility: normalizeProfileVisibility(me.visibility || 'public'),
        };
        // Notification prefs (2026-11-09): the server copy is the source of
        // truth — the server can only respect what it stores. Merge over the
        // localStorage defaults; a failed fetch keeps the local values.
        if (me?.notificationPrefs && typeof me.notificationPrefs === 'object') {
          setNotifications((n) => ({ ...n, ...me.notificationPrefs }));
        }
      } catch { /* leave blank — a missing handle is not an error */ }
      try {
        const { listBlocks, listMyReports, listMutes } = await import('../lib/api/safety');
        const list = await listBlocks().catch(() => []);
        if (!cancelled && Array.isArray(list)) setBlocks(list);
        const muteList = await listMutes().catch(() => []);
        if (!cancelled && Array.isArray(muteList)) setMutes(muteList);
        const reports = await listMyReports().catch(() => []);
        if (!cancelled && Array.isArray(reports)) setMyReports(reports);
      } catch { /* blocked list is best-effort on load */ }
    })();
    return () => { cancelled = true; };
  }, [user?.uid]);

  const saveUsername = async () => {
    const value = username.trim();
    // Mirror the server rule so the member gets an answer before a round-trip.
    if (value && !/^[a-z0-9][a-z0-9._-]{2,31}$/i.test(value)) {
      setUsernameNote('Use 3–32 characters: letters, numbers, dots, dashes or underscores, starting with a letter or number.');
      return;
    }
    setUsernameSaving(true);
    setUsernameNote('');
    try {
      const { api } = await import('../lib/api/client');
      await api.updateProfile(user?.uid, { username: value });
      // Draft bookkeeping: the saved handle is server truth now.
      if (serverSnapshotRef.current) {
        serverSnapshotRef.current = { ...serverSnapshotRef.current, username: value };
      }
      reconcileDraft();
      setUsernameNote(value ? `Saved — other members can now use @${value}.` : 'Handle removed.');
    } catch (e) {
      setUsernameNote(e?.message || 'Could not save your username.');
    } finally {
      setUsernameSaving(false);
    }
  };

  // Account identity (display name / email) — PUT /api/users/me, defensive 404.
  const [accountSaved, setAccountSaved] = useState('');
  const [accountSaving, setAccountSaving] = useState(false);

  // Security — active sessions list, defensive 404.
  const [sessions, setSessions] = useState(null); // null = not loaded yet
  const [sessionsLoading, setSessionsLoading] = useState(false);
  const [sessionsNote, setSessionsNote] = useState('');

  // Security — change password while signed in (2026-11-11: previously the
  // forgot-email flow was the only way). The server requires the current
  // password and signs out every other session.
  const [pwCurrent, setPwCurrent] = useState('');
  const [pwNew, setPwNew] = useState('');
  const [pwConfirm, setPwConfirm] = useState('');
  const [pwNote, setPwNote] = useState('');
  const [pwSaving, setPwSaving] = useState(false);

  // Data export
  const [exporting, setExporting] = useState(false);

  const saveAccountIdentity = async () => {
    setAccountSaved('');
    setAccountSaving(true);
    try {
      const { http } = await import('../lib/api/transport');
      const payload = {};
      if (profile.displayName.trim()) payload.displayName = profile.displayName.trim();
      if (profile.email.trim() && profile.email.trim() !== (user?.email || '')) {
        payload.email = profile.email.trim();
      }
      if (!payload.displayName && !payload.email) {
        setAccountSaved('Nothing to change.');
        return;
      }
      await http.put('/api/users/me', payload);
      // Draft bookkeeping: a saved display name becomes server truth. A
      // changed email does NOT — the address only becomes the account
      // email after the verification link is clicked — so the snapshot
      // keeps the old email and the draft keeps holding the new one.
      if (serverSnapshotRef.current && payload.displayName) {
        serverSnapshotRef.current = {
          ...serverSnapshotRef.current,
          profile: { ...serverSnapshotRef.current.profile, displayName: payload.displayName },
        };
      }
      reconcileDraft();
      // Sync the cached session — otherwise the old displayName overwrites the
      // input on reload (the backend is correct; the localStorage copy was stale).
      if (payload.displayName) {
        try {
          const { auth } = await import('../lib/api/authService');
          const { write } = await import('../lib/api/storage');
          const sess = auth.current();
          if (sess) {
            sess.displayName = payload.displayName;
            write('session', sess);
          }
        } catch {
          // A failed cache write must not fail the save itself — the profile
          // already persisted server-side. The header simply shows the old
          // name until the next load.
        }
      }
      if (payload.email) {
        setAccountSaved('Saved. Verification required — check your inbox to confirm the new email address.');
      } else {
        setAccountSaved('Saved.');
      }
    } catch (e) {
      const msg = String(e?.message || '');
      if (/404/.test(msg)) {
        setAccountSaved('Account changes are not available yet — the server endpoint is still being deployed.');
      } else {
        setAccountSaved(msg || 'Could not save your changes.');
      }
    } finally {
      setAccountSaving(false);
    }
  };

  const loadSessions = async () => {
    setSessionsLoading(true);
    setSessionsNote('');
    try {
      const { http } = await import('../lib/api/transport');
      const data = await http.get('/api/auth/sessions');
      setSessions(Array.isArray(data?.sessions) ? data.sessions : (Array.isArray(data) ? data : []));
    } catch (e) {
      const msg = String(e?.message || '');
      if (/404/.test(msg)) {
        setSessionsNote('Session listing is not available yet — the server endpoint is still being deployed. This session remains signed in on this device.');
      } else {
        setSessionsNote(msg || 'Could not load sessions.');
      }
      setSessions([]);
    } finally {
      setSessionsLoading(false);
    }
  };

  const changePassword = async () => {
    setPwNote('');
    if (pwNew.length < 8) { setPwNote('New password must be at least 8 characters.'); return; }
    if (pwNew !== pwConfirm) { setPwNote('The new passwords do not match.'); return; }
    setPwSaving(true);
    try {
      const { http } = await import('../lib/api/transport');
      const res = await http.post('/api/auth/change-password', { currentPassword: pwCurrent, newPassword: pwNew });
      setPwCurrent('');
      setPwNew('');
      setPwConfirm('');
      const n = Number(res?.otherSessionsRevoked || 0);
      setPwNote(n > 0
        ? `Password changed. ${n} other ${n === 1 ? 'session was' : 'sessions were'} signed out.`
        : 'Password changed.');
      // Other sessions are gone server-side; refresh the list if it is open.
      if (sessions !== null) loadSessions();
    } catch (e) {
      setPwNote(String(e?.message || '') || 'Could not change your password.');
    } finally {
      setPwSaving(false);
    }
  };

  const exportData = async () => {
    setExporting(true);
    try {
      const { http } = await import('../lib/api/transport');
      const collected = { exported_at: new Date().toISOString(), sources: {} };
      const endpoints = {
        profile: '/api/profiles/me',
        interests_received: '/api/profiles/interests/received',
        conversations: '/api/messages',
        drafts: '/api/drafts/mine',
        sessions: '/api/auth/sessions',
      };
      await Promise.all(Object.entries(endpoints).map(async ([key, path]) => {
        try {
          collected.sources[key] = await http.get(path);
        } catch (e) {
          collected.sources[key] = { unavailable: String(e?.message || 'error') };
        }
      }));
      collected.sources.local_settings = (() => {
        try {
          const raw = localStorage.getItem(settingsKey());
          return raw ? JSON.parse(raw) : {};
        } catch { return {}; }
      })();
      // Human-readable: 2-space indentation, one line per field.
      const blob = new Blob([JSON.stringify(collected, null, 2)], { type: 'application/json' });
      const url = URL.createObjectURL(blob);
      const a = document.createElement('a');
      a.href = url;
      a.download = `shiarishta-data-export-${new Date().toISOString().slice(0, 10)}.json`;
      document.body.appendChild(a);
      a.click();
      a.remove();
      URL.revokeObjectURL(url);
    } finally {
      setExporting(false);
    }
  };


  const [blocking, setBlocking] = useState('');
  const [blockError, setBlockError] = useState('');
  const [blockSuccess, setBlockSuccess] = useState('');
  const [confirmBlockId, setConfirmBlockId] = useState(null);
  const [appealBusy, setAppealBusy] = useState(null);
  const [appealNote, setAppealNote] = useState('');
  const [deleteConfirm, setDeleteConfirm] = useState('');
  const [deleteBusy, setDeleteBusy] = useState(false);
  const [deleteError, setDeleteError] = useState('');
  const [confirmDeleteOpen, setConfirmDeleteOpen] = useState(false);
  // Exit survey — optional, one tap to skip (confirm without answering).
  // Sent with the delete request so the reason is recorded before the
  // account is wiped; the admin "Deleted profiles" page reads it back.
  const [deleteReason, setDeleteReason] = useState('');
  const [deleteDetail, setDeleteDetail] = useState('');


  // Notification prefs (2026-11-09): persisted server-side so the server
  // can respect them when an event fires. The tab has no save button, so a
  // flip saves immediately and reverts if the request fails. localStorage
  // keeps a copy for the brief moment before the server responds on reload.
  const saveNotificationPrefs = async (next) => {
    const prev = notifications;
    setNotifications(next);
    try { localStorage.setItem(settingsKey(), JSON.stringify({ privacy, notifications: next, profile })); } catch { /* storage full */ }
    try {
      const { api } = await import('../lib/api/client');
      await api.updateProfile('me', { notificationPrefs: next });
      setNotifNote('');
    } catch {
      setNotifications(prev);
      setNotifNote('Could not save that preference — please try again.');
    }
  };

  // Restore locally saved settings on load (server values merge over these
  // in the profile-load effect above). No two-factor setting exists — there
  // is no 2FA on the platform — so nothing 2FA-shaped is read or written.
  useEffect(() => {
    const savedSettings = localStorage.getItem(settingsKey());
    if (savedSettings) {
      try {
        const parsed = JSON.parse(savedSettings);
        if (parsed.privacy) setPrivacy(prev => ({ ...prev, ...parsed.privacy, profileVisibility: normalizeProfileVisibility(parsed.privacy.profileVisibility || prev.profileVisibility) }));
        if (parsed.notifications) setNotifications(prev => ({ ...prev, ...parsed.notifications }));
        if (parsed.profile) setProfile(prev => ({ ...prev, ...parsed.profile, email: user?.email || '', displayName: prev.displayName || user?.displayName || '' }));
      } catch { /* corrupted — ignore */ }
    }
  }, [user?.email]);

  const handleSave = async () => {
    localStorage.setItem(settingsKey(), JSON.stringify({ privacy, notifications, profile }));
    // Appearance is global to this browser, not per member: every layout reads
    // the same versioned key through lib/theme.
    writeIsDark(theme === 'dark');
    applyIsDark(theme === 'dark');
    // The bio textarea used to be decorative (uncontrolled, never sent
    // anywhere). Persist it to the server profile so Save actually saves —
    // along with the city, country and phone, which used to be written to
    // localStorage only (2026-11-09, P0 batch).
    setSaveError('');
    if (!profileLoaded) {
      setSaveError('Still loading your profile — try again in a moment.');
      return;
    }
    // "What I'm looking for" minimum (server rule, mirrored): a NEW
    // non-empty value under 20 characters is rejected server-side, and
    // the rejection would sink this whole form's save with it. Answer
    // here first, in the server's own words, before anything is sent.
    // An unchanged value (this form resubmitting what is stored) and
    // clearing the field entirely both pass, exactly as server-side.
    const expTrimmed = profile.expectations.trim();
    if (expTrimmed !== '' && expTrimmed.length < 20 && profile.expectations !== expectationsLoadedRef.current) {
      setSaveError('Please write at least 20 characters about what you are looking for.');
      return;
    }
    setBioSaving(true);
    try {
      const { api } = await import('../lib/api/client');
      await api.updateProfile('me', {
        bio: profile.bio,
        expectations: profile.expectations,
        city: profile.city,
        country: profile.country,
        contactPhone: profile.phone,
        // Partner preferences (2026-11-10): ranges as numbers/cm, 'Any'
        // education means no preference. An empty field sends null, which
        // clears the stored value — same as an emptied bio.
        prefAgeMin: profile.prefAgeMin === '' ? null : parseInt(profile.prefAgeMin, 10),
        prefAgeMax: profile.prefAgeMax === '' ? null : parseInt(profile.prefAgeMax, 10),
        prefHeightMinCm: heightPartsToCm(profile.prefHeightMinParts),
        prefHeightMaxCm: heightPartsToCm(profile.prefHeightMaxParts),
        prefEducation: profile.prefEducation === 'Any' ? null : profile.prefEducation,
        prefLocation: profile.prefLocation,
        prefMustHaves: profile.prefMustHaves,
      });
      // Draft bookkeeping: the fields this save just persisted become the
      // new server truth. Name/email/username have their own save buttons
      // and are deliberately NOT advanced here — if they still differ from
      // the server, reconcileDraft keeps them in the draft.
      if (serverSnapshotRef.current) {
        const cur = pickProfileDraftFields(profileRef.current);
        serverSnapshotRef.current = {
          ...serverSnapshotRef.current,
          profile: {
            ...serverSnapshotRef.current.profile,
            bio: cur.bio, expectations: cur.expectations, city: cur.city, country: cur.country, phone: cur.phone,
            prefAgeMin: cur.prefAgeMin, prefAgeMax: cur.prefAgeMax,
            prefHeightMinParts: cur.prefHeightMinParts, prefHeightMaxParts: cur.prefHeightMaxParts,
            prefEducation: cur.prefEducation, prefLocation: cur.prefLocation, prefMustHaves: cur.prefMustHaves,
          },
        };
      }
      reconcileDraft();
      setSaved(true);
    } catch (e) {
      setSaveError(e.message || 'Could not save your profile.');
      setSaved(false);
    } finally {
      setBioSaving(false);
      setTimeout(() => { setSaved(false); setSaveError(''); }, 4000);
    }
  };

  // Populate the bio from the server profile on mount, so the field shows the
  // real saved value instead of a blank box.
  useEffect(() => {
    let cancelled = false;
    (async () => {
      try {
        const { api } = await import('../lib/api/client');
        const me = await api.getProfile('me');
        if (!cancelled && me && typeof me.bio === 'string') {
          setProfile((pp) => ({ ...pp, bio: me.bio }));
        }
      } catch { /* profile may not exist yet — non-fatal */ }
      // The draft restore gate waits for this flag as well as
      // profileLoaded: until the server bio has landed, the form does
      // not yet show the server truth the draft must be compared to.
      if (!cancelled) setBioLoaded(true);
    })();
    return () => { cancelled = true; };
  }, []);

  // State mirrors for the draft machinery (declared before the gate
  // effect so, within any commit, the mirrors update first).
  useEffect(() => { profileRef.current = profile; }, [profile]);
  useEffect(() => { usernameRef.current = username; }, [username]);

  // Draft restore gate (2026-12-16): once BOTH server loads have landed,
  // freeze the server snapshot from the form as loaded, then compare any
  // stored draft against it. A differing draft is the member's unsaved
  // work — put it back and say so. A matching draft is stale (its save
  // landed before the last unload) and is dropped silently.
  useEffect(() => {
    if (!profileLoaded || !bioLoaded || draftGateRef.current) return;
    draftGateRef.current = true;
    serverSnapshotRef.current = currentDraftValues();
    const key = profileDraftKey();
    if (!key) return;
    try {
      const raw = localStorage.getItem(key);
      if (!raw) return;
      const draft = JSON.parse(raw);
      if (!draft || typeof draft !== 'object' || typeof draft.profile !== 'object' || !draft.profile) {
        localStorage.removeItem(key);
        return;
      }
      const draftValues = {
        profile: pickProfileDraftFields(draft.profile),
        username: typeof draft.username === 'string' ? draft.username : '',
      };
      if (JSON.stringify(draftValues) !== JSON.stringify(serverSnapshotRef.current)) {
        setProfile(pp => ({ ...pp, ...draftValues.profile }));
        if (draftValues.username) setUsername(draftValues.username);
        setDraftRestored(true);
        setDraftNoteVisible(true);
      } else {
        localStorage.removeItem(key);
      }
    } catch { /* corrupted draft — start fresh */ }
  }, [profileLoaded, bioLoaded]);

  // Draft autosave (2026-12-16): 600ms after the last change to the
  // drafted fields, persist them — or drop the draft when the form
  // matches the server again. Gated on the restore decision so the
  // stored draft is never clobbered by the initial server load itself.
  useEffect(() => {
    if (!draftGateRef.current) return;
    const t = setTimeout(reconcileDraft, 600);
    return () => clearTimeout(t);
  }, [profile, username]);

  const tabs = [
    { id: 'profile', label: 'Profile', icon: User, desc: 'Personal information' },
    { id: 'privacy', label: 'Privacy & Safety', icon: Shield, desc: 'Control who sees what' },
    { id: 'notifications', label: 'Notifications', icon: Bell, desc: 'How you stay informed' },
    { id: 'appearance', label: 'Appearance', icon: Moon, desc: 'Theme and display' },
    { id: 'security', label: 'Security', icon: Lock, desc: 'Password and sessions' },
    { id: 'account', label: 'Account', icon: AlertTriangle, desc: 'Data and deletion' }
  ];

  const inputCls = 'w-full px-4 py-3 rounded-xl border border-line/30 bg-elevated text-sm text-ink placeholder:text-muted focus:outline-none focus:ring-2 focus:ring-primary/25 focus:border-primary transition-all';
  void inputCls;

  return (
    <Layout>
      <main className="max-w-5xl mx-auto px-6 py-10">
        <div className="mb-8">
          <h1 className="text-3xl font-bold text-ink">Settings</h1>
          <p className="text-muted mt-1">Manage your account and preferences.</p>
        </div>

        <div className="flex flex-col md:flex-row gap-8">
          {/* Sidebar */}
          <nav className="md:w-56 flex-shrink-0">
            <div className="bg-elevated rounded-xl border border-line/20 p-2 space-y-1">
              {tabs.map(tab => {
                const TabIcon = tab.icon;
                return (
                <button key={tab.id} onClick={() => setActiveTab(tab.id)} className={`w-full flex items-center gap-3 px-4 py-2.5 rounded-lg transition-all ${activeTab === tab.id ? 'btn btn-primary' : 'btn btn-ghost'}`}>
                  <TabIcon className="w-4 h-4" /> {tab.label}
                </button>
                );
              })}
            </div>
          </nav>

          {/* Content */}
          <div className="flex-1 bg-elevated rounded-xl border border-line/20 shadow-sm p-8">
            {/* Draft restored note (2026-12-16): the member's unsaved
                profile edits survived a refresh/reload and are back in
                the form. Discard reverts to the server values. */}
            {draftRestored && draftNoteVisible && (
              <div className="mb-6 flex flex-wrap items-center gap-3 rounded-xl border border-primary/30 bg-primary/5 px-4 py-3">
                <p className="text-sm text-ink flex-1 min-w-[220px]">Draft restored — your unsaved changes from before are back.</p>
                <button onClick={discardDraft} className="btn btn-ghost px-3 py-1.5 text-sm font-semibold">Discard draft</button>
                <button onClick={() => setDraftNoteVisible(false)} aria-label="Dismiss" className="btn btn-ghost px-2 py-1.5">
                  <X className="w-4 h-4" />
                </button>
              </div>
            )}
            {activeTab === 'profile' && (
              <div className="space-y-6">
                <h2 className="text-xl font-semibold text-ink">Profile Information</h2>
                <div className="grid grid-cols-1 sm:grid-cols-2 gap-4">
                   <div><label htmlFor="displayName" className="text-sm font-medium text-muted mb-1.5 block">Display Name</label>
                     <input id="displayName" type="text" value={profile.displayName} onChange={e => setProfile(pp => ({ ...pp, displayName: e.target.value }))} className="input w-full" aria-label="Display name" />
                   </div>
                   <div><label htmlFor="settings-email" className="text-sm font-medium text-muted mb-1.5 block">Email</label>
                     <input id="settings-email" type="email" value={profile.email} onChange={e => setProfile(pp => ({ ...pp, email: e.target.value }))} className="input w-full" aria-label="Email" />
                   </div>
                </div>
                <p className="text-xs text-muted">Changing your email requires verification — a confirmation link will be sent to the new address.</p>
                <div>
                  <button
                    onClick={saveAccountIdentity}
                    disabled={accountSaving}
                    className="button primary px-5 py-2 font-semibold text-sm"
                  >
                    {accountSaving ? 'Saving…' : 'Save name & email'}
                  </button>
                  {accountSaved && <p className="text-sm mt-2" style={{ color: 'var(--color-ink-secondary)' }}>{accountSaved}</p>}
                </div>

                {/* Public handle. Optional — a member can be addressed by their
                    display name alone. Kept separate from Display Name because
                    it is the part meant to be published and shared. */}
                <div>
                  <label htmlFor="settings-username" className="text-sm font-medium text-muted mb-1.5 block">
                    Username
                  </label>
                  <div className="flex flex-wrap items-center gap-2">
                    <input
                      id="settings-username"
                      type="text"
                      value={username}
                      onChange={(e) => setUsername(e.target.value)}
                      placeholder="e.g. zainab.h"
                      className="input flex-1 min-w-[180px]"
                      aria-label="Username"
                      aria-describedby="settings-username-help"
                    />
                    <button
                      onClick={saveUsername}
                      disabled={usernameSaving}
                      className="button px-5 py-2 font-semibold text-sm"
                    >
                      {usernameSaving ? 'Saving…' : 'Save username'}
                    </button>
                  </div>
                  <p id="settings-username-help" className="text-xs text-muted mt-1.5">
                    Optional. 3–32 characters — letters, numbers, dots, dashes or underscores.
                    Must be unique across the platform.
                  </p>
                  {usernameNote && (
                    <p className="text-sm mt-2" style={{ color: 'var(--color-ink-secondary)' }}>{usernameNote}</p>
                  )}
                </div>
                <div><label htmlFor="settings-bio" className="text-sm font-medium text-muted mb-1.5 block">About you (bio)</label>
                  <textarea id="settings-bio" rows={4} value={profile.bio} onChange={e => setProfile(pp => ({ ...pp, bio: e.target.value }))} placeholder="Tell others about yourself..." className="input w-full resize-none" aria-label="Bio" />
                </div>
                {/* "What I'm looking for" (Round-3, item 1): the same
                    `expectations` text the wizard's story step collects,
                    editable here so it never again requires re-running
                    the wizard. Saved by the same button, under the same
                    20-character rule the server enforces. */}
                <div><label htmlFor="settings-expectations" className="text-sm font-medium text-muted mb-1.5 block">What I&rsquo;m looking for</label>
                  <textarea id="settings-expectations" rows={3} value={profile.expectations} onChange={e => setProfile(pp => ({ ...pp, expectations: e.target.value }))} placeholder="Describe the person you hope to marry..." className="input w-full resize-none" aria-label="What I'm looking for" maxLength={800} />
                  <p className="text-xs text-muted mt-1">The paragraph on your profile where you describe who you are looking for. At least 20 characters.</p>
                </div>
                {/* Location and phone (2026-11-09, P0 batch): these fields
                    existed in state but had no inputs and never reached the
                    server — "Save account changes" saved only the bio. */}
                <div className="grid grid-cols-1 sm:grid-cols-2 gap-4">
                  {[
                    { key: 'city', label: 'City', type: 'text', placeholder: 'e.g. Baltimore' },
                    { key: 'country', label: 'Country', type: 'text', placeholder: 'e.g. United States' },
                    { key: 'phone', label: 'Phone', type: 'tel', placeholder: 'Optional', hint: 'Shown only to members your contact visibility allows.' },
                  ].map((f) => (
                    <div key={f.key}><label htmlFor={`settings-${f.key}`} className="text-sm font-medium text-muted mb-1.5 block">{f.label}</label>
                      <input id={`settings-${f.key}`} type={f.type} value={profile[f.key]} onChange={e => setProfile(pp => ({ ...pp, [f.key]: e.target.value }))} className="input w-full" aria-label={f.label} placeholder={f.placeholder} />
                      {f.hint && <p className="text-xs text-muted mt-1">{f.hint}</p>}
                    </div>
                  ))}
                </div>
                {/* Partner preferences (2026-11-10): your own criteria — they
                    power the match sort and are shown on your profile. Saved
                    by the same "Save account changes" button below. The other
                    new detail fields are edited by re-running onboarding. */}
                <div className="pt-4 border-t border-line/10">
                  <h3 className="text-base font-semibold text-ink mb-1">What you are looking for</h3>
                  <p className="text-sm text-muted mb-3">Optional — your preferences help us rank better matches for you.</p>
                  <div className="grid grid-cols-1 sm:grid-cols-2 gap-4">
                    <div><label htmlFor="settings-prefAgeMin" className="text-sm font-medium text-muted mb-1.5 block">Preferred age — from</label>
                      <input id="settings-prefAgeMin" type="number" min="18" max="100" value={profile.prefAgeMin} onChange={e => setProfile(pp => ({ ...pp, prefAgeMin: e.target.value }))} className="input w-full" aria-label="Preferred minimum age" placeholder="e.g. 22" />
                    </div>
                    <div><label htmlFor="settings-prefAgeMax" className="text-sm font-medium text-muted mb-1.5 block">Preferred age — to</label>
                      <input id="settings-prefAgeMax" type="number" min="18" max="100" value={profile.prefAgeMax} onChange={e => setProfile(pp => ({ ...pp, prefAgeMax: e.target.value }))} className="input w-full" aria-label="Preferred maximum age" placeholder="e.g. 30" />
                    </div>
                    <div><label className="text-sm font-medium text-muted mb-1.5 block">Preferred height — from</label>
                      <HeightChooser parts={profile.prefHeightMinParts} onChange={p => setProfile(pp => ({ ...pp, prefHeightMinParts: p }))} ariaLabel="Preferred minimum height" />
                    </div>
                    <div><label className="text-sm font-medium text-muted mb-1.5 block">Preferred height — to</label>
                      <HeightChooser parts={profile.prefHeightMaxParts} onChange={p => setProfile(pp => ({ ...pp, prefHeightMaxParts: p }))} ariaLabel="Preferred maximum height" />
                    </div>
                    <div><label htmlFor="settings-prefEducation" className="text-sm font-medium text-muted mb-1.5 block">Preferred education</label>
                      <select id="settings-prefEducation" value={profile.prefEducation} onChange={e => setProfile(pp => ({ ...pp, prefEducation: e.target.value }))} className="input w-full" aria-label="Preferred education">
                        {PREF_EDUCATION_OPTIONS.map(o => <option key={o} value={o}>{o}</option>)}
                      </select>
                    </div>
                    <div><label htmlFor="settings-prefLocation" className="text-sm font-medium text-muted mb-1.5 block">Preferred location</label>
                      <input id="settings-prefLocation" type="text" value={profile.prefLocation} onChange={e => setProfile(pp => ({ ...pp, prefLocation: e.target.value }))} className="input w-full" aria-label="Preferred location" placeholder="e.g. USA" maxLength={120} />
                    </div>
                  </div>
                  <div className="mt-4"><label htmlFor="settings-prefMustHaves" className="text-sm font-medium text-muted mb-1.5 block">Must-haves</label>
                    <input id="settings-prefMustHaves" type="text" value={profile.prefMustHaves} onChange={e => setProfile(pp => ({ ...pp, prefMustHaves: e.target.value }))} className="input w-full" aria-label="Must-haves" placeholder="e.g. Prays daily, family-oriented, non-smoker" maxLength={1000} />
                  </div>
                </div>
              </div>
            )}

            {activeTab === 'privacy' && (
              <div className="space-y-6">
                <h2 className="text-xl font-semibold text-ink">Privacy & Safety</h2>
                <p className="text-sm text-muted">Enforced by the server on Save — not just hidden in your browser. {PHOTO_PRIVACY_SENTENCE}</p>
                {[
                  { key: 'profileVisibility', label: 'Who can see my profile', hint: 'Your profile is visible to everyone — guests and signed-in members alike — once it has any one of your city, country, bio or family line saved; until then it is not in browse yet. Only Private hides it completely. Your photos are controlled separately below.', type: 'select', options: [{ v: 'public', l: 'Public — anyone' }, { v: 'private', l: 'Private — only me' }] },
                  { key: 'photoVisibility', label: 'Who can see my photos', hint: 'Profiles with photos get more matches.', type: 'select', options: [{ v: 'public', l: 'Public — anyone' }, { v: 'members', l: 'Members only' }, { v: 'private', l: 'Private — blurred until you approve or match' }] },
                  { key: 'contactVisibility', label: 'Who can see my contact details', hint: 'Your phone number and email shown on your profile', type: 'select', options: [{ v: 'public', l: 'Public — anyone' }, { v: 'members', l: 'Members only' }, { v: 'private', l: 'Private — only me' }] },
                  { key: 'allowFamilyView', label: 'Allow family members to view profile', hint: 'Wali view links stop working while this is off', type: 'toggle' },
                  { key: 'blockUnverified', label: 'Block unverified members', hint: 'Members whose email is not verified cannot see your profile or send interest', type: 'toggle' },
                  { key: 'openToIntroductions', label: 'Open to introductions', hint: 'New members will see you among their first suggested connections', type: 'toggle' },
                  { key: 'marjaVisible', label: "Show my Marja'", hint: "Off by default. On: other members see your Marja' and can filter by it", type: 'toggle' }
                ].map(item => (
                  <div key={item.key} className="flex items-center justify-between py-3 border-b border-line/10 last:border-0">
                    <span className="text-sm font-medium text-ink">
                      {item.label}
                      {item.hint && <span className="block text-xs font-normal text-muted mt-0.5">{item.hint}</span>}
                    </span>
                    {item.type === 'toggle' ? (
                      <button onClick={() => setPrivacy(p => ({ ...p, [item.key]: !p[item.key] }))} className={`relative h-6 w-11 flex items-center transition-all duration-200 ${privacy[item.key] ? 'btn btn-primary' : 'btn btn-ghost'} `}>
                        <span className={`absolute top-0.5 h-5 w-5 rounded-full bg-white shadow transition-transform duration-200 ${privacy[item.key] ? 'translate-x-5' : 'translate-x-0.5'}`} />
                      </button>
                    ) : (
                      <select value={privacy[item.key]} onChange={e => setPrivacy(p => ({ ...p, [item.key]: e.target.value }))} className="input w-full">
                        {item.options.map(o => <option key={o.v} value={o.v}>{o.l}</option>)}
                      </select>
                    )}
                  </div>
                ))}
                {/* Hide-any-field (2026-11-09): every profile detail can be
                    hidden from other members. Toggle on = shown (the
                    default); toggle off = hidden from the card and detail
                    page for everyone but you. The stored value is still
                    used for matching and filters. Saved by the same button
                    below, alongside the other privacy settings. */}
                <div className="pt-4 border-t border-line/10">
                  <h3 className="text-base font-semibold text-ink mb-1">Choose what to show</h3>
                  <p className="text-sm text-muted mb-3">
                    Everything is shown by default. Turn a detail off and other members will not see it on your card or profile — it is still used for matching and filters, and you always see your own full profile.
                  </p>
                  {HIDEABLE_FIELDS.map(group => (
                    <div key={group.section} className="mb-4">
                      <p className="text-xs uppercase tracking-wider font-bold text-muted mb-1">{group.section}</p>
                      {group.fields.map(f => {
                        const hidden = hiddenFields.includes(f.key);
                        return (
                          <div key={f.key} className="flex items-center justify-between py-2.5 border-b border-line/10 last:border-0">
                            <span className="text-sm font-medium text-ink">
                              {f.label}
                              <span className="block text-xs font-normal text-muted mt-0.5">
                                {hidden ? 'Hidden from other members' : 'Shown to other members'}
                                {f.hint ? ` — ${f.hint}` : ''}
                              </span>
                            </span>
                            <button onClick={() => toggleHiddenField(f.key)} aria-pressed={!hidden} aria-label={`${hidden ? 'Show' : 'Hide'} ${f.label}`} className={`relative h-6 w-11 flex items-center transition-all duration-200 ${!hidden ? 'btn btn-primary' : 'btn btn-ghost'} `}>
                              <span className={`absolute top-0.5 h-5 w-5 rounded-full bg-white shadow transition-transform duration-200 ${!hidden ? 'translate-x-5' : 'translate-x-0.5'}`} />
                            </button>
                          </div>
                        );
                      })}
                    </div>
                  ))}
                </div>
                <button
                  onClick={async () => {
                    setPrivacySaved('');
                    try {
                      const { api } = await import('../lib/api/client');
                      await api.updateProfile(user?.uid || 'me', {
                        visibility: normalizeProfileVisibility(privacy.profileVisibility),
                        photos_visibility: privacy.photoVisibility,
                        // Server normalizes these through the same visibility
                        // vocabulary as profile/photos (public/members/private).
                        contact_visibility: privacy.contactVisibility,
                        contactVisibility: privacy.contactVisibility,
                        // Privacy toggles (2026-11-09, P0 batch): enforced by
                        // the server — blockUnverified hides the profile from
                        // unverified members, allowFamilyView gates wali links.
                        blockUnverified: privacy.blockUnverified,
                        allowFamilyView: privacy.allowFamilyView,
                        // First Connections (2026-11-11): the opt-in that
                        // puts this member in new members' first suggested
                        // connections, with the badge on their card.
                        openToIntroductions: privacy.openToIntroductions,
                        marjaVisible: privacy.marjaVisible,
                        // Hide-any-field (2026-11-09): the list of payload
                        // keys to omit for other viewers.
                        hiddenFields,
                      });
                      pccSyncedRef.current = { photoVisibility: privacy.photoVisibility, profileVisibility: privacy.profileVisibility };
                      setPrivacySaved('Privacy saved — enforced for every other member.');
                    } catch (e) {
                      setPrivacySaved(e.message || 'Could not save privacy.');
                    }
                  }}
                  className="button primary px-5 py-2 font-semibold text-sm"
                >
                  Save privacy settings
                </button>
                {privacySaved && <p className="text-sm text-success font-medium">{privacySaved}</p>}

                <div className="pt-4 border-t border-line/10">
                  <h3 className="text-base font-semibold text-ink mb-1">Your photo</h3>
                  <p className="text-sm text-muted mb-3">
                    JPEG, PNG or WebP, up to 5&nbsp;MB. Location data embedded in the
                    file (EXIF/GPS) is stripped before it is stored.
                  </p>
                  <PhotoUpload />
                  <label className="flex items-center gap-3 mt-3 text-sm">
                    <span className="font-medium text-ink">Who can see this photo</span>
                    <select
                      value={privacy.photoVisibility}
                      onChange={e => setPrivacy(p => ({ ...p, photoVisibility: e.target.value }))}
                      aria-label="Who can see your photo"
                      className="px-3 py-2 rounded-lg border border-line/30 bg-base text-sm text-ink">
                      <option value="public">Public — anyone</option>
                      <option value="members">Members only</option>
                      <option value="private">Private — blurred until you approve or match</option>
                    </select>
                  </label>
                  <p className="text-xs text-muted mt-1.5">Profiles with photos get more matches.</p>
                  <p className="text-xs text-muted mt-1.5">Applies when you press “Save privacy settings” above.</p>
                </div>

                {/* Photo Control Centre (2026-12-14): tier, per-person
                    expiring reveals, access log, one-tap hide. Changes
                    apply immediately; sync the selects above so a later
                    "Save privacy settings" cannot undo them. */}
                <PhotoControlCentre onChange={(d) => setPrivacy(p => {
                  // Sync only while the form still shows the last agreed
                  // server values. If the member has unsaved edits here,
                  // their edit wins — never stomp it (2026-12-20: this sync
                  // used to revert a photo-visibility change seconds after
                  // the member made it, so "Save privacy settings" saved
                  // the old value while reporting success).
                  const last = pccSyncedRef.current;
                  if (last && (p.photoVisibility !== last.photoVisibility || p.profileVisibility !== last.profileVisibility)) return p;
                  const photoVisibility = ['public', 'members', 'private'].includes(d.tier) ? d.tier : p.photoVisibility;
                  const profileVisibility = d.visibility || p.profileVisibility;
                  pccSyncedRef.current = { photoVisibility, profileVisibility };
                  return { ...p, photoVisibility, profileVisibility };
                })} />

                {/* Profile video (2026-11-10): one short introduction, up to
                    30 seconds, MP4/WebM, 25 MB. Same tier as the photo — it
                    follows the photo visibility above. */}
                <div className="pt-4 border-t border-line/10">
                  <h3 className="text-base font-semibold text-ink mb-1">Your video</h3>
                  <p className="text-sm text-muted mb-3">
                    Up to 30 seconds, MP4 or WebM, up to 25&nbsp;MB. A short hello
                    helps families know you — optional, and it follows the same
                    visibility as your photo.
                  </p>
                  <VideoUpload />
                </div>

                <div className="pt-2 border-t border-line/10 mt-6">
                  <GetVerified />
                </div>
                <div className="pt-2">
                  <h3 className="font-semibold text-ink mb-2">Blocked members</h3>
                  <p className="text-sm text-muted mb-3">Blocking hides you from each other and disables messaging both ways — immediately, on every device.</p>
                  <div className="flex gap-2 mb-3">
                    <input
                      value={blocking}
                      onChange={e => setBlocking(e.target.value)}
                      placeholder="Paste a member ID to block"
                      className="input flex-1"
                      aria-label="Member ID to block"
                    />
                    <button
                      onClick={() => {
                        setBlockError('');
                        setBlockSuccess('');
                        if (!blocking.trim()) {
                          setBlockError('Enter a member ID to block.');
                          return;
                        }
                        setConfirmBlockId(blocking.trim());
                      }}
                      className="button px-4 py-2 text-sm font-semibold"
                      style={{ background: 'var(--color-elevated)', border: '1px solid var(--color-border)' }}
                    >
                      Block
                    </button>
                  </div>
                  {blockError && (
                    <div className="text-sm p-2 rounded-lg mb-3" role="alert" style={{ background: 'var(--color-danger-subtle)', color: 'var(--color-danger)' }}>
                      {blockError}
                    </div>
                  )}
                  {blockSuccess && (
                    <div className="text-sm p-2 rounded-lg mb-3" role="status" style={{ background: 'var(--color-success-subtle)', color: 'var(--color-success)' }}>
                      {blockSuccess}
                    </div>
                  )}
                  <ConfirmDialog
                    open={!!confirmBlockId}
                    title="Block this member?"
                    message="Blocking hides you from each other and disables messaging both ways — immediately, on every device. This can be undone later."
                    confirmLabel="Block member"
                    onCancel={() => setConfirmBlockId(null)}
                    onConfirm={async () => {
                      const id = confirmBlockId;
                      setConfirmBlockId(null);
                      try {
                        const { blockMember, listBlocks } = await import('../lib/api/safety');
                        await blockMember(id);
                        setBlocks(await listBlocks().catch(() => []));
                        setBlocking('');
                        setBlockSuccess('Member blocked.');
                      } catch (e) {
                        setBlockError((e && e.message) || 'Could not block this member. Please try again.');
                      }
                    }}
                  />
                  {blocks.length > 0 && (
                    <ul className="space-y-2">
                      {blocks.map(b => {
                        const bid = b.id || b;
                        const bname = b.displayName || 'Member';
                        return (
                          <li key={bid} className="flex items-center justify-between text-sm p-2 rounded-lg" style={{ background: 'var(--color-surface)', border: '1px solid var(--color-border)' }}>
                            <span style={{ color: 'var(--color-ink-secondary)' }}>{bname}</span>
                            <button
                              onClick={async () => {
                                const { unblockMember, listBlocks } = await import('../lib/api/safety');
                                await unblockMember(bid);
                                setBlocks(await listBlocks().catch(() => []));
                              }}
                              className="text-xs hover:underline"
                              style={{ color: 'var(--color-primary)' }}
                            >
                              Unblock
                            </button>
                          </li>
                        );
                      })}
                    </ul>
                  )}
                </div>

                <div className="pt-2">
                  <h3 className="font-semibold text-ink mb-2">Muted members</h3>
                  <p className="text-sm text-muted mb-3">Muting is one-way and silent: they leave your browse and stop notifying you, and they are never told. Unmute to see them again.</p>
                  {mutes.length === 0 ? (
                    <p className="text-sm text-muted">You have not muted anyone. Mute from a member's profile page.</p>
                  ) : (
                    <ul className="space-y-2">
                      {mutes.map(m => (
                        <li key={m.id} className="flex items-center justify-between text-sm p-2 rounded-lg" style={{ background: 'var(--color-surface)', border: '1px solid var(--color-border)' }}>
                          <span style={{ color: 'var(--color-ink-secondary)' }}>{m.displayName || 'Member'}{m.city ? ` · ${m.city}` : ''}</span>
                          <button
                            onClick={async () => {
                              const { unmuteMember, listMutes } = await import('../lib/api/safety');
                              await unmuteMember(m.id);
                              setMutes(await listMutes().catch(() => []));
                            }}
                            className="text-xs hover:underline"
                            style={{ color: 'var(--color-primary)' }}
                          >
                            Unmute
                          </button>
                        </li>
                      ))}
                    </ul>
                  )}
                </div>

                <div className="pt-2">
                  <h3 className="font-semibold text-ink mb-2">My reports</h3>
                  <p className="text-sm text-muted mb-3">Reports you have filed, with their status. Our team reviews every report within 48 hours. A closed report can be appealed — appealing reopens it for review.</p>
                  {appealNote && (
                    <div className="text-sm p-2 rounded-lg mb-3" role="status" style={{ background: 'var(--color-success-subtle)', color: 'var(--color-success)' }}>
                      {appealNote}
                    </div>
                  )}
                  {myReports.length === 0 ? (
                    <p className="text-sm text-muted">You have not filed any reports.</p>
                  ) : (
                    <ul className="space-y-2">
                      {myReports.map(r => {
                        const closed = r.status === 'actioned' || r.status === 'dismissed';
                        const statusLabel = r.status === 'open' ? 'Under review' : r.status === 'actioned' ? 'Action taken' : r.status === 'dismissed' ? 'No action taken' : r.status;
                        return (
                          <li key={r.id} className="text-sm p-3 rounded-lg" style={{ background: 'var(--color-surface)', border: '1px solid var(--color-border)' }}>
                            <div className="flex items-center justify-between gap-2">
                              <span style={{ color: 'var(--color-ink-secondary)' }}>{r.reason || `${r.targetType} report`}</span>
                              <span className="text-xs font-semibold" style={{ color: r.status === 'open' ? 'var(--color-primary)' : 'var(--color-ink-faint)' }}>{statusLabel}</span>
                            </div>
                            <p className="text-xs mt-1" style={{ color: 'var(--color-ink-faint)' }}>
                              Filed {r.createdAt ? new Date(r.createdAt).toLocaleDateString() : 'recently'}
                              {r.actionedAt ? ` · Decided ${new Date(r.actionedAt).toLocaleDateString()}` : ''}
                              {r.appealAt ? ` · Appealed ${new Date(r.appealAt).toLocaleDateString()}` : ''}
                            </p>
                            {closed && (
                              <button
                                disabled={appealBusy === r.id}
                                onClick={async () => {
                                  setAppealBusy(r.id);
                                  setAppealNote('');
                                  try {
                                    const { appealReport, listMyReports } = await import('../lib/api/safety');
                                    await appealReport(r.id, 'Appealed from Settings — please review again.');
                                    setMyReports(await listMyReports().catch(() => []));
                                    setAppealNote('Appeal sent — your report is under review again.');
                                  } catch (e) {
                                    setAppealNote((e && e.message) || 'Could not appeal this report. Please try again.');
                                  } finally {
                                    setAppealBusy(null);
                                  }
                                }}
                                className="text-xs font-semibold hover:underline mt-2"
                                style={{ color: 'var(--color-primary)', opacity: appealBusy === r.id ? 0.6 : 1 }}
                              >
                                {appealBusy === r.id ? 'Sending…' : 'Appeal this decision'}
                              </button>
                            )}
                          </li>
                        );
                      })}
                    </ul>
                  )}
                </div>

                <WaliLinks />
              </div>
            )}

            {activeTab === 'notifications' && (
              <div className="space-y-6">
                <h2 className="text-xl font-semibold text-ink">Notifications</h2>
                <p className="text-sm text-muted">Email notifications are sent from the server when the event happens; turning one off stops the email. Push notifications are not available yet — when they launch, their controls will appear here.</p>
                {notifNote && <p className="text-sm text-red-600">{notifNote}</p>}
                {[
                  { key: 'emailInterests', label: 'New interest (email)' },
                  { key: 'emailMatches', label: 'New matches (email)' },
                  { key: 'emailMessages', label: 'New messages (email)' },
                  { key: 'emailWeeklyDigest', label: 'Weekly activity digest', hint: 'Sent on Sundays, only when you have new activity.' }
                ].map(item => (
                  <div key={item.key} className="flex items-center justify-between py-3 border-b border-line/10 last:border-0">
                    <span className="text-sm font-medium text-ink">{item.label}{item.hint ? <span className="block text-xs font-normal text-muted">{item.hint}</span> : null}</span>
                    <button onClick={() => saveNotificationPrefs({ ...notifications, [item.key]: !notifications[item.key] })} className={`relative h-6 w-11 flex items-center transition-all duration-200 ${notifications[item.key] ? 'btn btn-primary' : 'btn btn-ghost'} `}>
                      <span className={`absolute top-0.5 h-5 w-5 rounded-full bg-white shadow transition-transform duration-200 ${notifications[item.key] ? 'translate-x-5' : 'translate-x-0.5'}`} />
                    </button>
                  </div>
                ))}
              </div>
            )}

            {activeTab === 'appearance' && (
              <div className="space-y-6">
                <h2 className="text-xl font-semibold text-ink">Appearance</h2>
                <p className="text-sm text-muted">Applies to this browser immediately.</p>
                <div className="grid grid-cols-2 gap-4">
                  {[{ v: 'light', l: 'Light', icon: Sun }, { v: 'dark', l: 'Dark', icon: Moon }].map(opt => {
                    const OptIcon = opt.icon;
                    return (
                    <button key={opt.v} onClick={() => { setTheme(opt.v); writeIsDark(opt.v === 'dark'); applyIsDark(opt.v === 'dark'); }} className={`flex flex-col items-center gap-2 p-4 rounded-xl transition-all ${theme === opt.v ? 'btn btn-primary' : 'btn btn-ghost'} `}>
                      <OptIcon className={`w-6 h-6 ${theme === opt.v ? 'text-primary' : 'text-muted'}`} />
                      <span className={`text-sm font-medium ${theme === opt.v ? 'text-primary' : 'text-muted'}`}>{opt.l}</span>
                    </button>
                    );
                  })}
                </div>
              </div>
            )}

            {activeTab === 'security' && (
              <div className="space-y-6">
                <h2 className="text-xl font-semibold text-ink">Security</h2>

                <div>
                  <h3 className="text-base font-semibold text-ink mb-2">Change password</h3>
                  <p className="text-sm text-muted mb-3">Enter your current password and choose a new one. Changing it signs out your other devices; this device stays signed in.</p>
                  <div className="space-y-2 max-w-sm">
                    <input type="password" value={pwCurrent} onChange={e => setPwCurrent(e.target.value)} placeholder="Current password" autoComplete="current-password" className="input w-full" aria-label="Current password" />
                    <input type="password" value={pwNew} onChange={e => setPwNew(e.target.value)} placeholder="New password (8+ characters)" autoComplete="new-password" className="input w-full" aria-label="New password" />
                    <input type="password" value={pwConfirm} onChange={e => setPwConfirm(e.target.value)} placeholder="Repeat new password" autoComplete="new-password" className="input w-full" aria-label="Repeat new password" />
                  </div>
                  {pwNote && <p className="text-sm text-muted mt-2">{pwNote}</p>}
                  <button onClick={changePassword} disabled={pwSaving || !pwCurrent || !pwNew || !pwConfirm} className="button secondary px-4 py-2 text-sm font-semibold mt-3 disabled:opacity-50">
                    {pwSaving ? 'Changing…' : 'Change password'}
                  </button>
                  <p className="text-xs text-muted mt-3">
                    Forgot your current password? <a href="/auth/forgot" className="underline">Reset it by email</a>.
                  </p>
                </div>

                <div className="pt-4 border-t border-line/10">
                  <h3 className="text-base font-semibold text-ink mb-2">Active sessions</h3>
                  <p className="text-sm text-muted mb-3">
                    Every device signed in to <span className="font-medium text-ink">{user?.email}</span>.
                    If you don't recognize one, sign it out by changing your password.
                  </p>
                  {sessionsLoading ? (
                    <p className="text-sm text-muted">Loading sessions…</p>
                  ) : sessions === null ? (
                    <button onClick={loadSessions} className="button secondary px-4 py-2 text-sm font-semibold">
                      Load active sessions
                    </button>
                  ) : (
                    <ul className="space-y-2 mb-3">
                      {sessions.length === 0 ? (
                        <li className="text-sm text-muted">No sessions found.</li>
                      ) : sessions.map((s) => (
                        <li key={s.id || s.ip} className="flex items-center justify-between gap-3 p-3 rounded-xl border border-line/20" style={{ background: 'var(--color-surface)' }}>
                          <div className="min-w-0">
                            <p className="text-sm font-medium text-ink truncate">
                              {(s.userAgent || 'Unknown device').slice(0, 80)}
                              {s.current && (
                                <span className="ml-2 text-[10px] font-bold px-2 py-0.5 rounded-full" style={{ background: 'var(--color-primary-subtle)', color: 'var(--color-primary)' }}>
                                  THIS DEVICE
                                </span>
                              )}
                            </p>
                            <p className="text-xs text-muted">
                              {[s.ip, s.lastSeen ? `Last seen ${new Date(s.lastSeen).toLocaleString()}` : (s.createdAt ? `Signed in ${new Date(s.createdAt).toLocaleString()}` : null)].filter(Boolean).join(' · ')}
                            </p>
                          </div>
                        </li>
                      ))}
                    </ul>
                  )}
                  {sessionsNote && <p className="text-sm text-muted mb-3">{sessionsNote}</p>}
                  <button
                    onClick={() => { logout(); window.location.href = '/'; }}
                    className="button secondary px-4 py-2 text-sm font-semibold"
                  >
                    Sign out everywhere on this device
                  </button>
                </div>

                <div className="pt-4 border-t border-line/10">
                  <h3 className="text-base font-semibold text-ink mb-2">Protection</h3>
                  <ul className="text-sm text-muted space-y-1 list-disc list-inside">
                    <li>Accounts lock after 5 failed sign-in attempts.</li>
                    <li>Sessions expire and must be renewed by signing in again.</li>
                    <li>We never ask for your password by email or message.</li>
                  </ul>
                </div>
              </div>
            )}

            {activeTab === 'account' && (
              <div className="space-y-6">
                <h2 className="text-xl font-semibold text-ink">Account</h2>
                <div className="p-4 rounded-xl border border-line/20">
                  <h3 className="font-semibold text-ink">Export your data</h3>
                  <p className="text-sm text-muted mt-1 mb-3">
                    Download everything your account holds — account, profile, interests, conversations, and drafts — as human-readable JSON.
                  </p>
                  <button
                    onClick={exportData}
                    disabled={exporting}
                    className="button secondary px-4 py-2 text-sm font-semibold"
                  >
                    {exporting ? 'Preparing…' : 'Download my data (JSON)'}
                  </button>
                </div>
                <div className="p-4 rounded-xl bg-danger/5 border border-danger/20">
                  <h3 className="font-semibold text-danger">Danger Zone</h3>
                  <p className="text-sm text-muted mt-1 mb-3">
                    Deleting your account permanently removes your profile, messages, interests, and all data. This cannot be undone.
                  </p>
                  <label htmlFor="delete-confirm" className="text-sm font-medium text-ink block mb-1.5">
                    Type <code className="px-1.5 py-0.5 rounded font-mono text-xs" style={{ background: 'var(--color-surface)', border: '1px solid var(--color-border)' }}>DELETE</code> to confirm
                  </label>
                  <input
                    id="delete-confirm"
                    value={deleteConfirm}
                    onChange={e => { setDeleteConfirm(e.target.value); setDeleteError(''); }}
                    placeholder="DELETE"
                    autoComplete="off"
                    className="input w-full max-w-xs mb-3"
                    aria-label="Type DELETE to confirm account deletion"
                  />
                  {deleteError && <p className="text-sm mb-3" role="alert" style={{ color: 'var(--color-danger)' }}>{deleteError}</p>}
                  <button
                    disabled={deleteConfirm !== 'DELETE' || deleteBusy}
                    onClick={() => setConfirmDeleteOpen(true)}
                    className="px-4 py-2 text-sm font-semibold rounded-lg text-white disabled:opacity-40"
                    style={{ background: 'var(--color-danger)' }}
                  >
                    {deleteBusy ? 'Deleting…' : 'Delete my account'}
                  </button>
                  <ConfirmDialog
                    open={confirmDeleteOpen}
                    title="Permanently delete your account?"
                    message="This removes your profile, messages, interests, and all data. This cannot be undone."
                    confirmLabel="Yes, delete everything"
                    danger
                    busy={deleteBusy}
                    onCancel={() => setConfirmDeleteOpen(false)}
                    onConfirm={async () => {
                      setDeleteBusy(true);
                      setDeleteError('');
                      try {
                        const { deleteAccount } = await import('../lib/api/safety');
                        await deleteAccount({
                          reason: deleteReason || undefined,
                          detail: deleteDetail.trim() || undefined,
                        });
                        logout();
                        window.location.href = '/';
                      } catch (e) {
                        setDeleteError(e.message || 'Could not delete account.');
                      } finally {
                        setDeleteBusy(false);
                        setConfirmDeleteOpen(false);
                      }
                    }}
                  >
                    <p className="text-sm font-medium text-ink mb-2">
                      Before you go — mind telling us why? <span className="font-normal text-muted">(optional)</span>
                    </p>
                    <div role="radiogroup" aria-label="Why are you leaving?" className="space-y-1.5 mb-3">
                      {DELETION_REASONS.map((r) => (
                        <label key={r.key} className="flex items-center gap-2 text-sm text-ink cursor-pointer">
                          <input
                            type="radio"
                            name="delete-reason"
                            value={r.key}
                            checked={deleteReason === r.key}
                            onChange={() => setDeleteReason(r.key)}
                            disabled={deleteBusy}
                          />
                          {r.label}
                        </label>
                      ))}
                    </div>
                    <textarea
                      value={deleteDetail}
                      onChange={(e) => setDeleteDetail(e.target.value)}
                      placeholder="Anything else you'd like us to know? (optional)"
                      rows={2}
                      maxLength={1000}
                      disabled={deleteBusy}
                      className="input w-full text-sm"
                      aria-label="Anything else you'd like us to know? (optional)"
                    />
                    <p className="text-xs text-muted mt-2">You can delete without answering — just press &ldquo;Yes, delete everything&rdquo;.</p>
                    {/* Pause instead (2026-12-14): hiding the profile is
                        reversible and keeps messages/interests; the
                        reason is recorded as a pause, not a deletion. */}
                    <div className="mt-4 rounded-lg border border-line/20 p-3">
                      <p className="text-sm font-medium text-ink">Not sure? Pause instead.</p>
                      <p className="text-xs text-muted mt-1 mb-2">
                        Your profile becomes private (only you can see it) and everything else stays.
                        You can make it visible again any time in Privacy &amp; Safety.
                      </p>
                      <button
                        type="button"
                        disabled={deleteBusy}
                        className="button secondary px-4 py-2 text-sm font-semibold disabled:opacity-40"
                        onClick={async () => {
                          setDeleteBusy(true);
                          setDeleteError('');
                          try {
                            const { http } = await import('../lib/api/transport');
                            await http.post('/api/users/me/pause', {
                              reason: deleteReason || undefined,
                              detail: deleteDetail.trim() || undefined,
                            });
                            setConfirmDeleteOpen(false);
                            window.location.href = '/dashboard';
                          } catch (e) {
                            setDeleteError(e.message || 'Could not pause your account.');
                          } finally {
                            setDeleteBusy(false);
                          }
                        }}
                      >
                        Pause my profile instead
                      </button>
                    </div>
                  </ConfirmDialog>
                </div>
              </div>
            )}

            <div className="flex items-center justify-end gap-3 mt-8 pt-6 border-t border-line/10">
              {saved && <span className="text-sm text-success font-medium">Saved!</span>}
              {saveError && <span className="text-sm text-danger font-medium">{saveError}</span>}
              <button onClick={handleSave} disabled={bioSaving || !profileLoaded} className="button primary px-6 py-2.5 font-semibold disabled:opacity-50">{bioSaving ? 'Saving…' : 'Save account changes'}</button>
            </div>
          </div>
        </div>
      </main>
    </Layout>
  );
}
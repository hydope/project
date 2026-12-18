import { useState, useRef, useEffect, forwardRef } from 'react';
import { Link } from 'react-router-dom';
import Layout from '../layouts/LandingLayout';
import { useAuth } from '../lib/auth/AuthContext';
import { Download, ImagePlus, Save, Sparkles, ZoomIn, ZoomOut, Maximize2, Upload, MessageCircle } from 'lucide-react';
import { http } from '../lib/api/transport';
import { logSubmit } from '../lib/eventLog';
import LeadCapture from '../components/LeadCapture.jsx';
import { parseHeightToCm } from '../lib/height.js';
import { downloadCanvasPdf } from '../lib/miniPdf.js';

const TEMPLATES = [
  {
    id: 'essential', name: 'Essential', desc: 'Clean, minimal — just the details',
    bg: '#ffffff', ink: '#1a1a1a', accent: '#4a4a4a', muted: '#888888',
  },
  {
    id: 'noor', name: 'Noor', desc: 'Ivory & emerald with geometric grace',
    bg: '#fdfbf7', ink: '#1c2b23', accent: '#0e5c3f', muted: '#8a9a90',
  },
  {
    id: 'sahara', name: 'Sahara', desc: 'Warm sand & bronze, editorial layout',
    bg: '#faf6f0', ink: '#2c2419', accent: '#9a6b2f', muted: '#a89880',
  },
  {
    id: 'wilayat', name: 'Wilayat', desc: 'Ya Ali & Ya Fatima — light Shia elegance',
    bg: '#f8faf9', ink: '#1e2b26', accent: '#0e6b4f', muted: '#8aa39a',
  },
];

const LANGUAGES = [
  { code: 'en', name: 'English', rtl: false },
  { code: 'ur', name: 'Urdu (اردو)', rtl: true },
  { code: 'ar', name: 'Arabic (العربية)', rtl: true },
  { code: 'hi', name: 'Hindi (हिन्दी)', rtl: false },
  { code: 'fr', name: 'French (Français)', rtl: false },
  { code: 'es', name: 'Spanish (Español)', rtl: false },
];

// UI translations for the biodata document itself.
const I18N = {
  en: {
    biodata: 'Biodata',
    sections: { personal: 'Personal Details', family: 'Family Details', contact: 'Contact Details', partner: 'Partner Preference' },
    fields: {
      name: 'Name', dob: 'Date of Birth', age: 'Age', height: 'Height', complexion: 'Complexion',
      education: 'Education', profession: 'Profession', religion: 'Religion / Sect', marital: 'Marital Status',
      marja: "Marja' Followed", syed: 'Syed / Sadat', practice: 'Religious Practice', hijab: 'Hijab / Modesty',
      father: "Father's Name", fatherOcc: "Father's Occupation", mother: "Mother's Name",
      motherOcc: "Mother's Occupation", siblings: 'Siblings',
      contactPerson: 'Contact Person', phone: 'Phone', email: 'Email', address: 'Address',
      preference: 'Looking for',
    },
  },
  ur: {
    biodata: 'بائیو ڈیٹا',
    sections: { personal: 'ذاتی معلومات', family: 'خاندانی معلومات', contact: 'رابطے کی تفصیلات', partner: 'شریک حیات کی ترجیح' },
    fields: {
      name: 'نام', dob: 'تاریخ پیدائش', age: 'عمر', height: 'قد', complexion: 'رنگت',
      education: 'تعلیم', profession: 'پیشہ', religion: 'مذہب / مسلک', marital: 'ازدواجی حیثیت',
      marja: 'مرجع تقلید', syed: 'سید / سادات', practice: 'دینداری', hijab: 'حجاب',
      father: 'والد کا نام', fatherOcc: 'والد کا پیشہ', mother: 'والدہ کا نام',
      motherOcc: 'والدہ کا پیشہ', siblings: 'بہن بھائی',
      contactPerson: 'رابطہ شخص', phone: 'فون', email: 'ای میل', address: 'پتہ',
      preference: 'تلاش',
    },
  },
  ar: {
    biodata: 'السيرة الذاتية للزواج',
    sections: { personal: 'البيانات الشخصية', family: 'بيانات العائلة', contact: 'بيانات الاتصال', partner: 'مواصفات شريك الحياة' },
    fields: {
      name: 'الاسم', dob: 'تاريخ الميلاد', age: 'العمر', height: 'الطول', complexion: 'البشرة',
      education: 'التعليم', profession: 'المهنة', religion: 'الدين / المذهب', marital: 'الحالة الاجتماعية',
      marja: 'المرجع المتبع', syed: 'سيد / سادات', practice: 'مستوى التدين', hijab: 'الحجاب',
      father: 'اسم الأب', fatherOcc: 'مهنة الأب', mother: 'اسم الأم',
      motherOcc: 'مهنة الأم', siblings: 'الإخوة والأخوات',
      contactPerson: 'جهة الاتصال', phone: 'الهاتف', email: 'البريد الإلكتروني', address: 'العنوان',
      preference: 'أبحث عن',
    },
  },
  hi: {
    biodata: 'बायोडाटा',
    sections: { personal: 'व्यक्तिगत विवरण', family: 'पारिवारिक विवरण', contact: 'संपर्क विवरण', partner: 'जीवनसाथी की प्राथमिकता' },
    fields: {
      name: 'नाम', dob: 'जन्म तिथि', age: 'आयु', height: 'ऊंचाई', complexion: 'रंग',
      education: 'शिक्षा', profession: 'पेशा', religion: 'धर्म / संप्रदाय', marital: 'वैवाहिक स्थिति',
      marja: 'मरजा', syed: 'सैयद / सादात', practice: 'धार्मिकता', hijab: 'हिजाब',
      father: 'पिता का नाम', fatherOcc: 'पिता का पेशा', mother: 'माता का नाम',
      motherOcc: 'माता का पेशा', siblings: 'भाई-बहन',
      contactPerson: 'संपर्क व्यक्ति', phone: 'फोन', email: 'ईमेल', address: 'पता',
      preference: 'तलाश',
    },
  },
  fr: {
    biodata: 'Biodata de mariage',
    sections: { personal: 'Informations personnelles', family: 'Informations familiales', contact: 'Coordonnées', partner: 'Préférences du partenaire' },
    fields: {
      name: 'Nom', dob: 'Date de naissance', age: 'Âge', height: 'Taille', complexion: 'Teint',
      education: 'Éducation', profession: 'Profession', religion: 'Religion / Confession', marital: 'État civil',
      marja: 'Marja suivi', syed: 'Syed / Sadat', practice: 'Pratique religieuse', hijab: 'Port du hijab',
      father: 'Nom du père', fatherOcc: 'Profession du père', mother: 'Nom de la mère',
      motherOcc: 'Profession de la mère', siblings: 'Frères et sœurs',
      contactPerson: 'Personne à contacter', phone: 'Téléphone', email: 'Adresse e-mail', address: 'Adresse',
      preference: 'Recherche',
    },
  },
  es: {
    biodata: 'Biodata matrimonial',
    sections: { personal: 'Datos personales', family: 'Datos familiares', contact: 'Datos de contacto', partner: 'Preferencia de pareja' },
    fields: {
      name: 'Nombre', dob: 'Fecha de nacimiento', age: 'Edad', height: 'Altura', complexion: 'Tez',
      education: 'Educación', profession: 'Profesión', religion: 'Religión / Secta', marital: 'Estado civil',
      marja: 'Marja seguido', syed: 'Syed / Sadat', practice: 'Práctica religiosa', hijab: 'Hiyab',
      father: 'Nombre del padre', fatherOcc: 'Ocupación del padre', mother: 'Nombre de la madre',
      motherOcc: 'Ocupación de la madre', siblings: 'Hermanos',
      contactPerson: 'Persona de contacto', phone: 'Teléfono', email: 'Correo electrónico', address: 'Dirección',
      preference: 'Busco',
    },
  },
};

const SECTIONS = [
  {
    key: 'personal',
    fields: [
      { key: 'name' }, { key: 'dob' }, { key: 'age' }, { key: 'height' },
      { key: 'education' }, { key: 'profession' },
      { key: 'religion' }, { key: 'marital' },
      { key: 'marja' }, { key: 'syed' }, { key: 'practice' }, { key: 'hijab' },
    ],
  },
  {
    key: 'family',
    fields: [
      { key: 'father' }, { key: 'fatherOcc' }, { key: 'mother' },
      { key: 'motherOcc' }, { key: 'siblings' },
    ],
  },
  {
    key: 'contact',
    fields: [
      { key: 'contactPerson' }, { key: 'phone' }, { key: 'email' }, { key: 'address' },
    ],
  },
  {
    key: 'partner',
    fields: [{ key: 'preference', type: 'textarea' }],
  },
];

// Example placeholders for the biodata form (2026-11-29, Syed's live
// audit): the fields used to open blank — or worse, holding a restored
// draft's sample text the visitor had to delete first. A placeholder
// shows the shape of a good answer and is never part of the document.
const PLACEHOLDERS = {
  name: 'e.g. Fatima Zahra',
  dob: 'e.g. 12 Mar 1999',
  height: 'e.g. 5 ft 4 in',
  education: 'e.g. B.Com, University of Karachi',
  profession: 'e.g. School teacher',
  father: "e.g. Father's full name",
  fatherOcc: 'e.g. Retired bank officer',
  mother: "e.g. Mother's full name",
  motherOcc: 'e.g. Homemaker',
  siblings: 'e.g. One elder brother (married), one younger sister',
  contactPerson: 'e.g. Father / Wali',
  phone: 'e.g. +92 300 1234567',
  email: 'e.g. family@example.com',
  address: 'e.g. Gulshan-e-Iqbal, Karachi',
  preference: 'e.g. Practising Shia groom, educated, settled in…',
};

const DRAFT_KEY = 'shiarishta_biodata_draft_v1';

// Script webfonts for the non-Latin biodata languages. The preview and
// its PNG/PDF export previously relied on whatever fonts the visitor's
// OS happened to ship — on systems without Urdu/Arabic/Devanagari
// fonts the text rendered as tofu boxes (external audit, 2026-11-20).
// Loaded only on this page so the rest of the site pays nothing.
const SCRIPT_FONT_HREF = 'https://fonts.googleapis.com/css2?family=Noto+Naskh+Arabic:wght@400;600&family=Noto+Nastaliq+Urdu:wght@400;600&family=Noto+Sans+Devanagari:wght@400;600&display=swap';
const SCRIPT_FONT_STACK = "'Noto Nastaliq Urdu', 'Noto Naskh Arabic', 'Noto Sans Devanagari', sans-serif";

function scriptFontFor(lang) {
  if (lang === 'ur') return "'Noto Nastaliq Urdu'";
  if (lang === 'ar') return "'Noto Naskh Arabic'";
  if (lang === 'hi') return "'Noto Sans Devanagari'";
  return null;
}

export default function BiodataMaker() {
  const { isLoggedIn } = useAuth();
  const [template, setTemplate] = useState('essential');
  const [lang, setLang] = useState('en');
  const [data, setData] = useState({ religion: 'Shia Muslim' });
  const [photo, setPhoto] = useState(null);
  const [saved, setSaved] = useState(false);
  const [saving, setSaving] = useState(false);
  // Honest save state (2026-11-09, P0 batch): the server draft used to 401
  // for every logged-in member (biodata.php read $user['id'] while the JWT
  // carries uid) and the catch swallowed it, then setSaved(true) anyway.
  // A failed server save must say so — never "Draft saved ✓".
  const [saveError, setSaveError] = useState('');
  // Export button feedback states: 'idle' | 'working' | 'done'. exportError
  // surfaces failures inline — a silent button is worse than an error.
  const [pdfState, setPdfState] = useState('idle');
  const [imgState, setImgState] = useState('idle');
  const [exportError, setExportError] = useState('');
  // Set when the visitor arrived from a shared biodata (the WhatsApp
  // loop): they see a "make yours" banner instead of a cold tool page.
  const [fromShare, setFromShare] = useState(false);
  useEffect(() => {
    try {
      const p = new URLSearchParams(window.location.search);
      if (p.get('utm_source') === 'whatsapp' || p.get('ref') === 'whatsapp') setFromShare(true);
    } catch { /* ignore */ }
  }, []);
  const previewRef = useRef(null);
  const fileRef = useRef(null);

  // ── Zoomable preview ──────────────────────────────────────────────
  // The biodata is a fixed 794px-wide document. On small screens it is
  // scaled to fit; the user can zoom in/out with controls. transform: scale
  // doesn't affect layout, so the wrapper gets explicit scaled dimensions.
  const PREVIEW_W = 794;
  const [zoomMode, setZoomMode] = useState('fit'); // 'fit' | 'custom'
  const [customZoom, setCustomZoom] = useState(1);
  const [wrapWidth, setWrapWidth] = useState(0);
  const [previewH, setPreviewH] = useState(1123);
  const wrapRef = useRef(null);
  // Set once the initial draft load has finished; the autosave effect
  // below must not write before then, or the mount-time empty state
  // would overwrite a stored draft before load() reads it.
  const draftLoadedRef = useRef(false);

  useEffect(() => {
    const el = wrapRef.current;
    if (!el) return;
    const ro = new ResizeObserver(es => setWrapWidth(es[0].contentRect.width));
    ro.observe(el);
    return () => ro.disconnect();
  }, []);

  // Load the script webfonts once (see SCRIPT_FONT_HREF above).
  useEffect(() => {
    if (document.getElementById('biodata-script-fonts')) return;
    const link = document.createElement('link');
    link.id = 'biodata-script-fonts';
    link.rel = 'stylesheet';
    link.href = SCRIPT_FONT_HREF;
    document.head.appendChild(link);
  }, []);

  // Measure the actual rendered preview height for the scaled wrapper.
  useEffect(() => {
    const node = previewRef.current;
    if (!node) return;
    const ro = new ResizeObserver(() => setPreviewH(node.offsetHeight || 1123));
    ro.observe(node);
    setPreviewH(node.offsetHeight || 1123);
    return () => ro.disconnect();
  }, [template, data, photo, lang]);

  const fitScale = wrapWidth > 0 ? Math.min(1, wrapWidth / PREVIEW_W) : 1;
  const scale = zoomMode === 'fit' ? fitScale : customZoom;
  const zoomPct = Math.round(scale * 100);

  const zoomIn = () => { setZoomMode('custom'); setCustomZoom(z => Math.min(2, +(z + 0.25).toFixed(2))); };
  const zoomOut = () => { setZoomMode('custom'); setCustomZoom(z => Math.max(0.25, +(z - 0.25).toFixed(2))); };
  const zoomFit = () => setZoomMode('fit');
  // The expand button used to only re-apply "fit" zoom — which is the
  // default mode, so clicking it visibly did nothing and read as broken
  // (Syed's live audit, 2026-11-29). It now toggles the browser's real
  // fullscreen on the preview pane, falling back to fit where the
  // Fullscreen API is unavailable.
  const toggleFullscreen = () => {
    if (document.fullscreenElement) { document.exitFullscreen?.(); return; }
    const el = wrapRef.current;
    if (el?.requestFullscreen) el.requestFullscreen().catch(() => zoomFit());
    else zoomFit();
  };

  useEffect(() => {
    const load = async () => {
      // Server draft wins for logged-in users; guests use localStorage.
      if (isLoggedIn) {
        try {
          const r = await http.get('/api/biodata/draft');
          if (r && r.draft) {
            setData(r.draft.data || {});
            setTemplate(r.draft.template || 'essential');
            setPhoto(r.draft.photo || null);
            setLang(r.draft.lang || 'en');
            draftLoadedRef.current = true;
            return;
          }
        } catch { /* fall through to local */ }
      }
      try {
        const d = JSON.parse(localStorage.getItem(DRAFT_KEY) || 'null');
        if (d) { setData(d.data || {}); setTemplate(d.template || 'essential'); setPhoto(d.photo || null); setLang(d.lang || 'en'); }
      } catch { /* ignore */ }
      draftLoadedRef.current = true;
    };
    load();
  }, [isLoggedIn]);

  // Autosave the local copy on every change (debounced). Until
  // 2026-12-15 the ONLY write to localStorage was the manual "Save
  // draft" button, so a guest who filled the form and reloaded lost
  // everything even though the page promises the draft stays on this
  // device (Phase 0 retest, reproduced clean). The server copy for
  // logged-in members still syncs on the Save button, exactly as
  // saveDraft() documents; this effect keeps the on-device copy —
  // the copy the guest flow depends on — continuously current.
  useEffect(() => {
    if (!draftLoadedRef.current) return;
    const t = setTimeout(() => {
      try {
        localStorage.setItem(DRAFT_KEY, JSON.stringify({ data, template, photo, lang }));
        if (!isLoggedIn) setSaved(true);
      } catch { /* storage full */ }
    }, 600);
    return () => clearTimeout(t);
  }, [data, template, photo, lang, isLoggedIn]);

  const set = (k, v) => { setData(d => ({ ...d, [k]: v })); setSaved(false); };

  const onPhoto = (e) => {
    const f = e.target.files?.[0];
    if (!f) return;
    const reader = new FileReader();
    reader.onload = () => { setPhoto(reader.result); setSaved(false); };
    reader.readAsDataURL(f);
  };

  const saveDraft = async () => {
    const payload = { data, template, photo, lang };
    // Always keep a local copy; logged-in users also get an encrypted
    // server copy so the draft follows them across devices.
    try {
      localStorage.setItem(DRAFT_KEY, JSON.stringify(payload));
    } catch { /* storage full */ }
    setSaveError('');
    if (isLoggedIn) {
      setSaving(true);
      try {
        await http.post('/api/biodata/draft', payload);
        setSaved(true);
      } catch (err) {
        // The local copy is safe on this device, but the server copy failed
        // — say so plainly instead of claiming the draft was saved.
        setSaved(false);
        setSaveError((err && err.message) || 'Could not save your draft to your account. It is saved on this device only — try again.');
      } finally {
        setSaving(false);
      }
      return;
    }
    // Signed-out: localStorage is the only copy, and the button says so.
    setSaved(true);
  };

  // Expiring share link (2026-12-14): a snapshot families open without an
  // account, expiring and revocable, with a view log. Photo and contact
  // details are excluded unless explicitly opted in. Member-only creation
  // so every link has an owner who can kill it.
  const [shareDays, setShareDays] = useState(7);
  const [shareIncludePhoto, setShareIncludePhoto] = useState(false);
  const [shareIncludeContact, setShareIncludeContact] = useState(false);
  const [shares, setShares] = useState([]);
  const [shareBusy, setShareBusy] = useState(false);
  const [shareMsg, setShareMsg] = useState('');
  const [copiedToken, setCopiedToken] = useState('');
  useEffect(() => {
    if (!isLoggedIn) return;
    http.get('/api/biodata/share')
      .then((d) => setShares(d.shares || []))
      .catch(() => setShares([]));
  }, [isLoggedIn]);
  const createShareLink = async () => {
    setShareBusy(true);
    setShareMsg('');
    try {
      const created = await http.post('/api/biodata/share', {
        data, photo, template, lang, days: shareDays,
        includePhoto: shareIncludePhoto, includeContact: shareIncludeContact,
      });
      const list = await http.get('/api/biodata/share').catch(() => null);
      if (list) setShares(list.shares || []);
      setShareMsg(`Share link created — it expires in ${shareDays} day${shareDays === 1 ? '' : 's'} and you can revoke it below at any time.`);
      try { logSubmit('biodata_share_link', true); } catch { /* ignore */ }
      return created;
    } catch (err) {
      setShareMsg((err && err.message) || 'Could not create the share link. Please try again.');
      return null;
    } finally {
      setShareBusy(false);
    }
  };
  const revokeShareLink = async (token) => {
    setShareBusy(true);
    try {
      const list = await http.del(`/api/biodata/share/${encodeURIComponent(token)}`);
      setShares(list.shares || []);
      setShareMsg('Link revoked — it no longer opens for anyone.');
    } catch (err) {
      setShareMsg((err && err.message) || 'Could not revoke that link.');
    } finally {
      setShareBusy(false);
    }
  };
  const copyShareLink = async (share) => {
    try {
      await navigator.clipboard.writeText(share.url);
      setCopiedToken(share.token);
      setTimeout(() => setCopiedToken(''), 2500);
    } catch {
      setShareMsg('Copy failed — long-press the link to copy it manually.');
    }
  };

  // One-click biodata -> profile import (2026-11-15, Batch C wedge):
  // the maker brings visitors in; until now the biodata was a dead end
  // and the member retyped everything into onboarding. Only fields with
  // an honest profile equivalent are mapped — the free-text address is
  // NOT parsed into city/country (that would be a guess); onboarding
  // still asks for location, gender and sect.
  const [importState, setImportState] = useState('idle');
  const [importMsg, setImportMsg] = useState('');
  const importAsProfile = async () => {
    setImportState('working');
    setImportMsg('');
    try {
      const payload = {};
      if (data.name) payload.displayName = String(data.name).slice(0, 60);
      const age = parseInt(data.age, 10);
      if (Number.isFinite(age) && age >= 18 && age <= 100) payload.age = age;
      if (data.profession) payload.profession = String(data.profession).slice(0, 160);
      if (data.education) payload.educationField = String(data.education).slice(0, 120);
      if (data.marital) payload.maritalStatus = String(data.marital).slice(0, 60);
      if (data.preference) payload.expectations = String(data.preference).slice(0, 2000);
      if (data.phone) payload.contactPhone = String(data.phone).slice(0, 40);
      const heightCm = data.height ? parseHeightToCm(String(data.height)) : null;
      if (heightCm) payload.heightCm = heightCm;
      const family = [
        data.father ? `Father: ${data.father}${data.fatherOcc ? ` (${data.fatherOcc})` : ''}` : null,
        data.mother ? `Mother: ${data.mother}${data.motherOcc ? ` (${data.motherOcc})` : ''}` : null,
        data.siblings ? `Siblings: ${data.siblings}` : null,
      ].filter(Boolean);
      if (family.length) payload.aboutFamily = family.join('\n').slice(0, 2000);
      if (Object.keys(payload).length === 0) {
        setImportState('error');
        setImportMsg('Fill in at least your name, age or profession first — there is nothing to import yet.');
        return;
      }
      await http.put('/api/profiles/me', payload);
      logSubmit('biodata_import', true);
      setImportState('done');
      setImportMsg('Your biodata is now your Shia Rishta profile. Add your city, country and a photo in onboarding to start appearing in browse.');
    } catch (err) {
      logSubmit('biodata_import', false, err?.message);
      setImportState('error');
      setImportMsg((err && err.message) || 'Could not create your profile from this biodata. Your biodata draft is safe — try again.');
    }
  };

  // Filesystem-safe download name from the biodata name (was missing entirely
  // — every export button threw a ReferenceError on click).
  const fileSlug = () => {
    const base = (data.name || 'biodata').toLowerCase().replace(/[^a-z0-9]+/g, '-').replace(/^-+|-+$/g, '') || 'biodata';
    return `${base}-biodata`;
  };

  // Render the biodata preview to a high-res canvas. Shared by image + PDF.
  const renderCanvas = async () => {    const node = previewRef.current;
    if (!node) return null;
    const w = 794, h = 1123; // A4-ish at 96dpi
    const clone = node.cloneNode(true);
    clone.style.width = w + 'px';
    clone.style.minHeight = h + 'px';
    const html = new XMLSerializer().serializeToString(clone);
    const svg = `<svg xmlns="http://www.w3.org/2000/svg" width="${w}" height="${h}"><foreignObject width="100%" height="100%">${html.replace(/&/g, '&amp;')}</foreignObject></svg>`;
    const img = new Image();
    const url = 'data:image/svg+xml;charset=utf-8,' + encodeURIComponent(svg);
    await new Promise((res, rej) => { img.onload = res; img.onerror = rej; img.src = url; });
    const canvas = document.createElement('canvas');
    canvas.width = w * 2; canvas.height = h * 2;
    const ctx = canvas.getContext('2d');
    ctx.fillStyle = '#ffffff'; ctx.fillRect(0, 0, canvas.width, canvas.height);
    ctx.drawImage(img, 0, 0, canvas.width, canvas.height);
    return canvas;
  };

  const logCreation = async () => {
    // Log the creation to the admin audit trail (count + submitted details).
    // Fire-and-forget: the download must never wait on it. A downscaled
    // thumbnail of the photo is included so admins can see it in the logs.
    try {
      let photoThumb = null;
      if (photo) {
        photoThumb = await new Promise((resolve) => {
          const img = new Image();
          img.onload = () => {
            try {
              const maxSide = 600;
              const r = Math.min(1, maxSide / Math.max(img.width, img.height));
              const c = document.createElement('canvas');
              c.width = Math.round(img.width * r);
              c.height = Math.round(img.height * r);
              c.getContext('2d').drawImage(img, 0, 0, c.width, c.height);
              resolve(c.toDataURL('image/jpeg', 0.8));
            } catch { resolve(null); }
          };
          img.onerror = () => resolve(null);
          img.src = photo;
        });
      }
      http.post('/api/biodata/log', {
        data, template, lang, has_photo: !!photo, photo_thumb: photoThumb,
      }).catch(() => {});
      // User Logs (2026-11-15): biodata creations also land in the client
      // event log, so they show in the admin User Logs page next to every
      // other form submit — not only in the audit trail.
      logSubmit('biodata', true);
    } catch { /* ignore */ }
  };

  // WhatsApp sharing push (2026-11-24): rishtas move through family
  // WhatsApp groups, so every shared biodata carries a tracked link back
  // to this maker — a forwarded biodata brings its readers here to make
  // their own. The link is the loop; the footer credit alone was not
  // tappable, so shares converted nobody.
  const SHARE_LINK = 'https://shiarishta.com/biodata-maker?utm_source=whatsapp&utm_medium=biodata_share&utm_campaign=biodata_push';
  const shareMessage = () => {
    const who = (data.name || '').trim();
    const head = who
      ? `Assalamu alaikum! Sharing ${who}'s marriage biodata (attached).`
      : 'Assalamu alaikum! Sharing a marriage biodata (attached).';
    return `${head}\nPlease forward it to suitable families. JazakAllah khair.\n\nThis biodata was made free at Shia Rishta — make yours here: ${SHARE_LINK}`;
  };

  const shareBiodata = async () => {
    // Mobile: native share sheet (WhatsApp is the top target, file +
    // message together). Desktop: download the image + WhatsApp Web.
    const canvas = await renderCanvas();
    if (!canvas) return;
    const fileName = `${fileSlug()}.png`;
    try {
      const blob = await new Promise((res) => canvas.toBlob(res, 'image/png'));
      const file = new File([blob], fileName, { type: 'image/png' });
      if (navigator.canShare && navigator.canShare({ files: [file] })) {
        await navigator.share({
          files: [file],
          title: 'Marriage Biodata',
          text: shareMessage(),
        });
        try { logSubmit('biodata_share', true); } catch { /* ignore */ }
        return;
      }
    } catch {
      // User cancelled or share failed — fall through to WhatsApp Web.
    }
    // Fallback: download the image and open WhatsApp with the full note.
    const a = document.createElement('a');
    a.download = fileName;
    a.href = canvas.toDataURL('image/png');
    a.click();
    try { logSubmit('biodata_share', true); } catch { /* ignore */ }
    const text = encodeURIComponent(shareMessage());
    window.open(`https://wa.me/?text=${text}`, '_blank', 'noopener');
  };

  const downloadImage = async () => {
    setImgState('working');
    setExportError('');
    try {
      logCreation();
      const canvas = await renderCanvas();
      if (!canvas) throw new Error('preview');
      const a = document.createElement('a');
      a.download = `${fileSlug()}.png`;
      a.href = canvas.toDataURL('image/png');
      a.click();
      setImgState('done');
      setTimeout(() => setImgState('idle'), 3000);
    } catch {
      setImgState('idle');
      setExportError('Could not create the image. Please try again.');
    }
  };

  const downloadPdf = async () => {
    // Real PDF download: render the preview to a high-res canvas, embed it
    // in an A4 PDF (lib/miniPdf.js), and trigger a download. The old window.print()
    // approach opened a print dialog (or nothing at all in headless/in-app
    // browsers) — a button labeled "Save as PDF" must save a PDF.
    setPdfState('working');
    setExportError('');
    try {
      logCreation();
      const canvas = await renderCanvas();
      if (!canvas) throw new Error('preview');
      // Minimal in-house PDF writer (lib/miniPdf.js): jsPDF cost ~180 KB
      // gzip of bundle (with its html2canvas/canvg/dompurify satellites)
      // for this one addImage call — the diet the bundle budget owed
      // since 2026-11-10, done 2026-11-15. Same canvas, same A4 page,
      // same filename; the biodata preview (watermark included) is
      // rendered into the canvas before this point, unchanged.
      downloadCanvasPdf(canvas, `${fileSlug()}.pdf`);
      setPdfState('done');
      setTimeout(() => setPdfState('idle'), 3000);
    } catch {
      setPdfState('idle');
      setExportError('Could not create the PDF. Please try "Save as Image" instead.');
    }
  };

  const t = TEMPLATES.find(x => x.id === template) || TEMPLATES[0];

  return (
    <Layout>
      <style>{`
        @media print {
          body.printing-biodata * { visibility: hidden; }
          body.printing-biodata .biodata-print-area,
          body.printing-biodata .biodata-print-area * { visibility: visible; }
          body.printing-biodata .biodata-print-area {
            position: absolute; top: 0; left: 0; width: 100%;
            transform: none !important; margin: 0 !important;
          }
          @page { size: A4 portrait; margin: 0; }
        }
      `}</style>
      <main className="max-w-6xl mx-auto px-4 py-8">
        <div className="text-center mb-8">
          <h1 className="text-3xl font-bold mb-2" style={{ color: 'var(--color-ink)' }}>
            Marriage Biodata Maker
          </h1>
          <p className="text-sm max-w-xl mx-auto" style={{ color: 'var(--color-ink-secondary)' }}>
            {isLoggedIn
              ? 'Create a beautiful Shia marriage biodata in minutes — your draft saves to your account.'
              : 'Create a beautiful Shia marriage biodata in minutes — no account needed, your draft stays on this device.'}
            {' '}Add a photo and details, pick a design, and download a polished biodata — free, with a discreet Shia Rishta credit.
          </p>
        </div>

        {fromShare && (
          <div className="max-w-xl mx-auto mb-6 px-4 py-3 rounded-xl text-center text-sm" style={{ background: 'var(--color-surface)', border: '1px solid var(--color-primary)', color: 'var(--color-ink)' }}>
            You received a biodata made here — free. <strong>Make yours in minutes</strong>, then share it with your family groups the same way.
          </div>
        )}

        {/* Templates — grid on mobile (no truncation), row on desktop */}
        <div className="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-3 mb-6 max-w-4xl mx-auto">
          {TEMPLATES.map(x => (
            <button key={x.id} onClick={() => { setTemplate(x.id); setSaved(false); }}
              aria-pressed={template === x.id}
              className="px-4 py-3 rounded-xl text-left transition-all w-full"
              style={{
                border: template === x.id ? '2px solid var(--color-primary)' : '1px solid var(--color-border)',
                background: template === x.id ? 'var(--color-surface)' : 'var(--color-background)',
                boxShadow: template === x.id ? '0 2px 12px rgba(0,0,0,0.08)' : 'none',
              }}>
              <p className="text-sm font-bold" style={{ color: 'var(--color-ink)' }}>{x.name}</p>
              <p className="text-[11px] leading-snug mt-0.5" style={{ color: 'var(--color-ink-tertiary)' }}>{x.desc}</p>
            </button>
          ))}
        </div>

        {/* Language — stacked on mobile, inline on desktop */}
        <div className="flex flex-col sm:flex-row items-center justify-center gap-2 sm:gap-3 mb-8">
          <label htmlFor="biodata-lang" className="text-sm font-semibold" style={{ color: 'var(--color-ink-secondary)' }}>
            Biodata language:
          </label>
          <select
            id="biodata-lang"
            value={lang}
            onChange={e => { setLang(e.target.value); setSaved(false); }}
            className="input px-4 py-2.5 rounded-xl text-sm w-full sm:w-auto"
            style={{ backgroundColor: 'var(--color-surface)', borderColor: 'var(--color-border)', minWidth: 180, fontFamily: SCRIPT_FONT_STACK }}
          >
            {LANGUAGES.map(l => (
              <option key={l.code} value={l.code}>{l.name}</option>
            ))}
          </select>
        </div>

        <div className="grid lg:grid-cols-2 gap-8">
          {/* Form */}
          <div className="space-y-6">
            <div className="card p-5">
              <h2 className="font-bold mb-3 flex items-center gap-2" style={{ color: 'var(--color-ink)' }}>
                <ImagePlus className="w-4 h-4" /> Photo <span className="text-xs font-normal" style={{ color: 'var(--color-ink-tertiary)' }}>(optional)</span>
              </h2>
              <div className="flex items-center gap-4">
                {photo ? (
                  <img src={photo} alt="Biodata" className="w-20 h-24 object-cover rounded-lg" style={{ border: '1px solid var(--color-border)' }} />
                ) : (
                  <div className="w-20 h-24 rounded-lg flex items-center justify-center text-xs text-center px-1"
                    style={{ background: 'var(--color-canvas)', color: 'var(--color-ink-tertiary)', border: '1px dashed var(--color-border)' }}>
                    No photo
                  </div>
                )}
                <div className="flex-1">
                  <button onClick={() => fileRef.current?.click()}
                    className="btn btn-primary btn-sm flex items-center gap-2">
                    <Upload className="w-4 h-4" /> {photo ? 'Change photo' : 'Upload photo'}
                  </button>
                  <input ref={fileRef} type="file" accept="image/*" className="sr-file-input" onChange={onPhoto} />
                  <p className="text-[11px] mt-1.5 leading-relaxed" style={{ color: 'var(--color-ink-tertiary)' }}>
                    Optional. Fits automatically into your biodata design.
                    {isLoggedIn ? ' Saved securely to your account.' : ' Stored only in this browser.'}
                  </p>
                  {photo && (
                    <button onClick={() => { setPhoto(null); setSaved(false); }}
                      className="text-[11px] mt-1 underline" style={{ color: 'var(--color-danger)' }}>
                      Remove photo
                    </button>
                  )}
                </div>
              </div>
            </div>

            {SECTIONS.map(s => (
              <div key={s.key} className="card p-5">
                <h2 className="font-bold mb-3" style={{ color: 'var(--color-ink)' }}>{I18N[lang].sections[s.key]}</h2>
                <div className="space-y-3">
                  {s.fields.map(f => (
                    <div key={f.key}>
                      <label htmlFor={`biodata-${f.key}`} className="text-xs font-semibold block mb-1" style={{ color: 'var(--color-ink-secondary)' }}>{I18N[lang].fields[f.key]}</label>
                      {f.type === 'textarea' ? (
                        <textarea id={`biodata-${f.key}`} value={data[f.key] || ''} onChange={e => set(f.key, e.target.value)} rows={2} className="input w-full text-sm" placeholder={PLACEHOLDERS[f.key] || ''} />
                      ) : (
                        <input id={`biodata-${f.key}`} value={data[f.key] || ''} onChange={e => set(f.key, e.target.value)} className="input w-full text-sm" placeholder={PLACEHOLDERS[f.key] || ''} />
                      )}
                    </div>
                  ))}
                </div>
              </div>
            ))}

            <div className="flex gap-3 flex-wrap">
              <button onClick={saveDraft} disabled={saving} className="btn btn-ghost flex items-center gap-2">
                <Save className="w-4 h-4" /> {saving ? 'Saving…' : saved ? (isLoggedIn ? 'Draft saved ✓' : 'Saved on this device ✓') : 'Save draft'}
              </button>
              {saveError && (
                <p className="text-xs mt-2" role="alert" style={{ color: 'var(--color-danger, #c0392b)' }}>{saveError}</p>
              )}
              {isLoggedIn && (
                <button onClick={importAsProfile} disabled={importState === 'working'} className="btn btn-primary flex items-center gap-2">
                  <Sparkles className="w-4 h-4" /> {importState === 'working' ? 'Creating profile…' : importState === 'done' ? 'Profile created ✓' : 'Use as my Shia Rishta profile'}
                </button>
              )}
              <button onClick={downloadImage} disabled={imgState === 'working'} className="btn btn-secondary flex items-center gap-2">
                <Download className="w-4 h-4" /> {imgState === 'working' ? 'Preparing…' : imgState === 'done' ? 'Image saved ✓' : 'Save as Image'}
              </button>
              <button onClick={downloadPdf} disabled={pdfState === 'working'} className="btn btn-primary flex items-center gap-2">
                <Download className="w-4 h-4" /> {pdfState === 'working' ? 'Preparing…' : pdfState === 'done' ? 'PDF saved ✓' : 'Save as PDF'}
              </button>
              <button onClick={shareBiodata} className="btn flex items-center gap-2" style={{ background: '#128C7E', color: '#fff', fontWeight: 700 }}>
                <MessageCircle className="w-4 h-4" /> Share on WhatsApp
              </button>
            </div>
            <p className="text-xs mt-2" style={{ color: 'var(--color-ink-tertiary)' }}>
              Tip: send your biodata to your family WhatsApp groups — every share carries a link back here, so relatives can make their own, free.
            </p>
            {exportError && (
              <p role="alert" className="text-sm mt-2" style={{ color: '#b3261e' }}>{exportError}</p>
            )}
            {importMsg && (
              <p role={importState === 'error' ? 'alert' : 'status'} className="text-sm mt-2" style={{ color: importState === 'error' ? '#b3261e' : 'var(--color-primary)' }}>
                {importMsg}{' '}
                {importState === 'done' && <Link to="/onboard" className="font-semibold underline">Finish your profile →</Link>}
              </p>
            )}
            {isLoggedIn && (
              <p className="text-[11px] mt-2" style={{ color: 'var(--color-ink-tertiary)' }}>
                Drafts save securely to your account (encrypted) and sync across your devices.
              </p>
            )}

            {/* Expiring share link (2026-12-14) */}
            <div className="card p-5 mt-5">
              <h2 className="font-bold mb-1" style={{ color: 'var(--color-ink)' }}>Share with a private link</h2>
              <p className="text-xs mb-3" style={{ color: 'var(--color-ink-secondary)' }}>
                Send families a link they can open without an account. It is a snapshot of this
                biodata, it expires, you can revoke it instantly, and you can see when it was opened.
                Your photo and contact details stay out unless you tick them in.
              </p>
              {isLoggedIn ? (
                <>
                  <div className="flex flex-wrap items-center gap-3 mb-3">
                    <label className="flex items-center gap-2 text-sm" style={{ color: 'var(--color-ink)' }}>
                      Expires in
                      <select value={shareDays} onChange={(e) => setShareDays(Number(e.target.value))}
                        aria-label="Share link expiry"
                        className="px-2 py-1.5 rounded-lg border text-sm" style={{ borderColor: 'var(--color-border)', background: 'var(--color-surface)' }}>
                        {[1, 7, 14, 30].map((d) => <option key={d} value={d}>{d} day{d === 1 ? '' : 's'}</option>)}
                      </select>
                    </label>
                    <label className="flex items-center gap-1.5 text-sm" style={{ color: 'var(--color-ink)' }}>
                      <input type="checkbox" checked={shareIncludePhoto} onChange={(e) => setShareIncludePhoto(e.target.checked)} />
                      Include photo
                    </label>
                    <label className="flex items-center gap-1.5 text-sm" style={{ color: 'var(--color-ink)' }}>
                      <input type="checkbox" checked={shareIncludeContact} onChange={(e) => setShareIncludeContact(e.target.checked)} />
                      Include contact details
                    </label>
                  </div>
                  <button onClick={createShareLink} disabled={shareBusy} className="btn btn-primary flex items-center gap-2">
                    {shareBusy ? 'Creating…' : 'Create private share link'}
                  </button>
                  {shareMsg && <p className="text-xs mt-2" role="status" style={{ color: 'var(--color-primary)' }}>{shareMsg}</p>}
                  {shares.length > 0 && (
                    <ul className="mt-4 space-y-3">
                      {shares.map((s) => (
                        <li key={s.token} className="text-sm rounded-xl p-3" style={{ background: 'var(--color-canvas)', border: '1px solid var(--color-border)' }}>
                          <p className="break-all text-xs" style={{ color: 'var(--color-ink-secondary)' }}>{s.url}</p>
                          <p className="text-xs mt-1" style={{ color: 'var(--color-ink-tertiary)' }}>
                            {s.active
                              ? `Active · expires ${new Date(String(s.expiresAt).replace(' ', 'T') + 'Z').toLocaleDateString()}`
                              : (s.revokedAt ? 'Revoked' : 'Expired')}
                            {' · '}{s.viewCount} view{s.viewCount === 1 ? '' : 's'}
                            {s.lastViewedAt ? ` · last opened ${new Date(String(s.lastViewedAt).replace(' ', 'T') + 'Z').toLocaleString()}` : ''}
                          </p>
                          {s.views && s.views.length > 0 && (
                            <p className="text-[11px] mt-1" style={{ color: 'var(--color-ink-tertiary)' }}>
                              Opened: {s.views.slice(0, 5).map((v) => new Date(String(v).replace(' ', 'T') + 'Z').toLocaleString()).join(' · ')}
                            </p>
                          )}
                          {s.active && (
                            <div className="flex gap-3 mt-2">
                              <button onClick={() => copyShareLink(s)} className="text-xs font-semibold hover:underline" style={{ color: 'var(--color-primary)' }}>
                                {copiedToken === s.token ? 'Copied ✓' : 'Copy link'}
                              </button>
                              <a href={`https://wa.me/?text=${encodeURIComponent(`Assalamu alaikum! Sharing a marriage biodata privately: ${s.url}${s.url.includes('?') ? '&' : '?'}utm_source=whatsapp&utm_medium=biodata_share`)}`}
                                target="_blank" rel="noopener noreferrer"
                                className="text-xs font-semibold hover:underline" style={{ color: 'var(--color-primary)' }}>
                                Send on WhatsApp
                              </a>
                              <button onClick={() => revokeShareLink(s.token)} disabled={shareBusy}
                                className="text-xs font-semibold hover:underline" style={{ color: 'var(--color-danger, #b3261e)' }}>
                                Revoke now
                              </button>
                            </div>
                          )}
                        </li>
                      ))}
                    </ul>
                  )}
                </>
              ) : (
                <p className="text-sm" style={{ color: 'var(--color-ink-secondary)' }}>
                  <Link to="/auth/register" className="font-semibold underline" style={{ color: 'var(--color-primary)' }}>Create a free account</Link>
                  {' '}to share with an expiring, revocable link — downloads above stay free without one.
                </p>
              )}
            </div>
            {!isLoggedIn && (
              <div className="mt-5">
                <LeadCapture
                  source="biodata"
                  heading="Looking for a match? Get new Shia profiles by email"
                  blurb="You made a biodata — now let matches come to you. One email each Sunday with new profiles, only in weeks when new members join."
                />
              </div>
            )}
          </div>

          {/* Preview */}
          <div className="lg:sticky lg:top-4 self-start w-full min-w-0">
            <div className="flex items-center justify-between mb-2 gap-2 flex-wrap">
              <p className="text-xs font-bold flex items-center gap-1.5" style={{ color: 'var(--color-ink-tertiary)' }}>
                <Sparkles className="w-3.5 h-3.5" /> LIVE PREVIEW
              </p>
              <div className="flex items-center gap-1" role="toolbar" aria-label="Preview zoom">
                <button onClick={zoomOut} disabled={scale <= 0.25} aria-label="Zoom out"
                  className="btn btn-ghost btn-xs p-1.5">
                  <ZoomOut className="w-3.5 h-3.5" />
                </button>
                <span className="text-[11px] font-semibold min-w-[44px] text-center" style={{ color: 'var(--color-ink-secondary)' }}>
                  {zoomPct}%
                </span>
                <button onClick={zoomIn} disabled={scale >= 2} aria-label="Zoom in"
                  className="btn btn-ghost btn-xs p-1.5">
                  <ZoomIn className="w-3.5 h-3.5" />
                </button>
                <button onClick={toggleFullscreen} aria-label="Toggle fullscreen preview"
                  className="btn btn-ghost btn-xs p-1.5"
                  title="Expand preview to fullscreen">
                  <Maximize2 className="w-3.5 h-3.5" />
                </button>
              </div>
            </div>
            <div ref={wrapRef} className="biodata-preview-scroll overflow-auto rounded-xl bg-white"
              style={{ border: '1px solid var(--color-border)', maxHeight: '82vh', touchAction: 'pan-x pan-y pinch-zoom' }}>
              <div style={{ width: Math.max(wrapWidth, PREVIEW_W * scale), display: 'flex', justifyContent: 'center' }}>
                <div style={{ width: PREVIEW_W * scale, height: previewH * scale, position: 'relative', flexShrink: 0 }}>
                  <div style={{ width: PREVIEW_W, transform: `scale(${scale})`, transformOrigin: 'top left', position: 'absolute', top: 0, left: 0 }} className="biodata-print-area">
                    <BiodataPreview ref={previewRef} template={t} data={data} photo={photo} lang={lang} />
                  </div>
                </div>
              </div>
            </div>
            <p className="text-[11px] mt-2 text-center" style={{ color: 'var(--color-ink-tertiary)' }}>
              Pinch or use the controls to zoom · preview fits your screen automatically
            </p>
          </div>
        </div>

        <p className="text-center text-xs mt-8" style={{ color: 'var(--color-ink-tertiary)' }}>
          Want this on a real matchmaking profile? <Link to="/auth/register" className="link-primary font-semibold">Create a free account</Link>
        </p>
      </main>
    </Layout>
  );
}

function DetailRow({ label, value, ink, muted }) {
  if (!value) return null;
  return (
    <div style={{ display: 'flex', gap: 12, marginBottom: 7, fontSize: 13.5, lineHeight: 1.55 }}>
      <span style={{ width: 148, flexShrink: 0, color: muted, fontWeight: 500 }}>{label}</span>
      {/* Bidi fix: in RTL (Urdu/Arabic) previews, Latin/number values such
          as "12 Mar 1999" or "5 ft 4 in" were reordered by the bidi
          algorithm ("Mar 1999 12"). <bdi dir="ltr"> isolates the value and
          pins its direction, so it always reads left-to-right. Harmless in
          LTR previews. */}
      <span style={{ color: ink, fontWeight: 500 }}><bdi dir="ltr">{value}</bdi></span>
    </div>
  );
}

function SectionTitle({ children, accent, muted }) {
  return (
    <div style={{ display: 'flex', alignItems: 'center', gap: 12, marginBottom: 14, marginTop: 4 }}>
      <h2 style={{ fontSize: 12, fontWeight: 700, textTransform: 'uppercase', letterSpacing: 3, color: accent, margin: 0, whiteSpace: 'nowrap' }}>
        {children}
      </h2>
      <div style={{ flex: 1, height: 1, background: muted, opacity: 0.4 }} />
    </div>
  );
}

function Watermark({ dark }) {
  const gold = 'rgba(212,175,106,';
  return (
    <>
      {/* Single whisper-quiet footer credit — the only brand mark. No tiled
          pattern: a biodata is HER document, not our billboard. */}
      <div style={{
        position: 'absolute', bottom: 0, left: 0, right: 0, padding: '12px 48px 10px',
        display: 'flex', alignItems: 'center', justifyContent: 'center', gap: 10,
        pointerEvents: 'none', userSelect: 'none',
      }}>
        <span style={{
          fontSize: 9, letterSpacing: 2.5,
          color: dark ? `${gold}0.45)` : 'rgba(0,0,0,0.28)',
          fontFamily: 'Georgia, serif', fontStyle: 'italic', whiteSpace: 'nowrap',
        }}>
          Made with shiarishta.com
        </span>
      </div>
    </>
  );
}

// Forwarded ref so the download button can serialize this exact DOM.
const BiodataPreview = forwardRef(function BiodataPreview({ template: t, data, photo, lang = 'en' }, ref) {
  const hasName = !!data.name;
  const tr = I18N[lang] || I18N.en;
  const rtl = (LANGUAGES.find(l => l.code === lang)?.rtl) || false;
  const dir = rtl ? 'rtl' : 'ltr';

  const sections = SECTIONS.map(s => ({
    ...s,
    title: tr.sections[s.key],
    rows: s.fields.filter(f => data[f.key]).map(f => ({ ...f, label: tr.fields[f.key] })),
  })).filter(s => s.rows.length > 0);

  const scriptFont = scriptFontFor(lang);
  const withScript = (base) => (scriptFont ? `${scriptFont}, ${base}` : base);

  const bismillah = (
    <p style={{ fontSize: 20, margin: '0 0 6px', color: t.accent, fontFamily: "'Noto Naskh Arabic', Georgia, serif" }}>
      بِسْمِ اللَّهِ الرَّحْمَٰنِ الرَّحِيمِ
    </p>
  );

  // ── ESSENTIAL: ultra-clean, minimal ──────────────────────────────
  // The simple template — refined, not restyled: a hairline double rule
  // under the title, a thin frame on the photo, and a touch more air.
  if (t.id === 'essential') {
    return (
      <div ref={ref} dir={dir} style={{ width: 794, minHeight: 1123, background: t.bg, color: t.ink, padding: '64px 72px 90px', position: 'relative', fontFamily: withScript('-apple-system, "Segoe UI", sans-serif') }}>
        <div style={{ textAlign: 'center', marginBottom: 36 }}>
          {bismillah}
          <p style={{ fontSize: 28, fontWeight: 300, letterSpacing: 8, textTransform: 'uppercase', margin: '8px 0 0', color: t.ink }}>{tr.biodata}</p>
          <div style={{ width: 40, height: 2, background: t.accent, margin: '16px auto 0' }} />
          <div style={{ width: 40, height: 1, background: t.accent, margin: '4px auto 0', opacity: 0.45 }} />
        </div>
        {hasName && (
          <p style={{ textAlign: 'center', fontSize: 24, fontWeight: 600, letterSpacing: 0.5, margin: '0 0 32px' }}><bdi dir="ltr">{data.name}</bdi></p>
        )}
        {photo && (
          <div style={{ textAlign: 'center', marginBottom: 32 }}>
            <img src={photo} alt="" style={{ width: 140, height: 168, objectFit: 'cover', borderRadius: 6, border: '1px solid rgba(0,0,0,0.12)' }} />
          </div>
        )}
        {sections.map(s => (
          <div key={s.title} style={{ marginBottom: 30 }}>
            <SectionTitle accent={t.accent} muted={t.muted}>{s.title}</SectionTitle>
            {s.rows.map(f => <DetailRow key={f.key} label={f.label} value={data[f.key]} ink={t.ink} muted={t.muted} />)}
          </div>
        ))}
        <Watermark dark={false} />
      </div>
    );
  }

  // ── NOOR: ivory & emerald ────────────────────────────────────────
  // Arched photo, a geometric eight-point star divider under the title,
  // and a refined emerald — no more boxed header or plain rectangle photo.
  if (t.id === 'noor') {
    return (
      <div ref={ref} dir={dir} style={{ width: 794, minHeight: 1123, background: t.bg, color: t.ink, position: 'relative', fontFamily: withScript('Georgia, serif') }}>
        <div style={{ height: 10, background: `linear-gradient(90deg, ${t.accent}, #1a7a52, ${t.accent})` }} />
        <div style={{ padding: '48px 64px 90px' }}>
          <div style={{ textAlign: 'center', marginBottom: 30 }}>
            {bismillah}
            <p style={{ fontSize: 26, fontWeight: 400, letterSpacing: 6, margin: '8px 0 0', color: t.accent }}>{tr.biodata}</p>
            {/* Eight-point star: two squares, one rotated 45°, over hairlines. */}
            <div style={{ display: 'flex', alignItems: 'center', gap: 12, margin: '18px auto 0', maxWidth: 320 }}>
              <div style={{ flex: 1, height: 1, background: t.accent, opacity: 0.35 }} />
              <div style={{ position: 'relative', width: 12, height: 12, flexShrink: 0 }}>
                <div style={{ position: 'absolute', inset: 0, background: t.accent }} />
                <div style={{ position: 'absolute', inset: 0, background: t.accent, transform: 'rotate(45deg)' }} />
              </div>
              <div style={{ flex: 1, height: 1, background: t.accent, opacity: 0.35 }} />
            </div>
          </div>
          <div style={{ display: 'flex', gap: 32, alignItems: 'flex-start' }}>
            <div style={{ flex: 1 }}>
              {hasName && <p style={{ fontSize: 24, fontWeight: 600, margin: '0 0 4px', color: t.ink }}><bdi dir="ltr">{data.name}</bdi></p>}
              {data.religion && <p style={{ fontSize: 13, color: t.muted, margin: '0 0 20px', letterSpacing: 1 }}><bdi dir="ltr">{data.religion}</bdi></p>}
              {sections.map(s => (
                <div key={s.title} style={{ marginBottom: 24 }}>
                  <SectionTitle accent={t.accent} muted={t.muted}>{s.title}</SectionTitle>
                  {s.rows.filter(f => f.key !== 'name' && f.key !== 'religion').map(f =>
                    <DetailRow key={f.key} label={f.label} value={data[f.key]} ink={t.ink} muted={t.muted} />
                  )}
                </div>
              ))}
            </div>
            {photo && (
              <img src={photo} alt="" style={{ width: 168, height: 200, objectFit: 'cover', borderRadius: '84px 84px 10px 10px', border: `1px solid ${t.accent}`, flexShrink: 0 }} />
            )}
          </div>
        </div>
        <Watermark dark={false} />
      </div>
    );
  }

  // ── SAHARA: warm editorial ───────────────────────────────────────
  // Oversized serif name, arched photo, and bronze hairlines — the thick
  // rule and circle photo are gone; the label-over-value grid stays, refined.
  if (t.id === 'sahara') {
    return (
      <div ref={ref} dir={dir} style={{ width: 794, minHeight: 1123, background: t.bg, color: t.ink, position: 'relative', fontFamily: withScript('Georgia, serif') }}>
        <div style={{ padding: '56px 64px 90px' }}>
          <p style={{ fontSize: 11, letterSpacing: 4, textTransform: 'uppercase', color: t.muted, margin: '0 0 8px' }}>Marriage Biodata</p>
          <div style={{ display: 'flex', alignItems: 'flex-end', justifyContent: 'space-between', marginBottom: 8 }}>
            <div>
              {bismillah}
              {hasName && <p style={{ fontSize: 44, fontWeight: 400, margin: '6px 0 0', lineHeight: 1.1, letterSpacing: 0.5 }}><bdi dir="ltr">{data.name}</bdi></p>}
            </div>
            {photo && <img src={photo} alt="" style={{ width: 130, height: 156, objectFit: 'cover', borderRadius: '65px 65px 10px 10px', border: `2px solid ${t.accent}` }} />}
          </div>
          <div style={{ height: 1, background: t.accent, margin: '20px 0 4px', opacity: 0.6 }} />
          <div style={{ height: 1, background: t.accent, margin: '0 0 28px', opacity: 0.3 }} />
          {sections.map(s => (
            <div key={s.title} style={{ marginBottom: 26 }}>
              <h2 style={{ fontSize: 13, fontWeight: 700, letterSpacing: 2.5, textTransform: 'uppercase', color: t.accent, margin: '0 0 12px' }}>{s.title}</h2>
              <div style={{ display: 'grid', gridTemplateColumns: '1fr 1fr', gap: '4px 32px' }}>
                {s.rows.filter(f => f.key !== 'name').map(f => (
                  <div key={f.key} style={{ marginBottom: 6 }}>
                    <p style={{ fontSize: 10.5, textTransform: 'uppercase', letterSpacing: 1.5, color: t.muted, margin: '0 0 2px' }}>{f.label}</p>
                    <p style={{ fontSize: 14, margin: 0, fontWeight: 500 }}><bdi dir="ltr">{data[f.key]}</bdi></p>
                  </div>
                ))}
              </div>
            </div>
          ))}
        </div>
        <Watermark dark={false} />
      </div>
    );
  }

  // ── WILAYAT: light Shia elegance — Ya Ali & Ya Fatima ──────────────────
  // Corners and double frame kept. The white section cards are gone —
  // sections are divided by hairlines now, so the page breathes — and the
  // photo is arched to match Noor and Sahara.
  return (
    <div ref={ref} dir={dir} style={{ width: 794, minHeight: 1123, background: t.bg, color: t.ink, position: 'relative', fontFamily: withScript('Georgia, serif') }}>
      {/* Corner invocations */}
      <div style={{ position: 'absolute', top: 28, left: 36, textAlign: 'center', pointerEvents: 'none' }}>
        <p style={{ fontSize: 19, color: t.accent, margin: 0, fontWeight: 600 }}>یَا عَلِي</p>
        <p style={{ fontSize: 10, color: '#46685c', margin: '2px 0 0', letterSpacing: 1 }}>Ya Ali (a.s.)</p>
      </div>
      <div style={{ position: 'absolute', top: 28, right: 36, textAlign: 'center', pointerEvents: 'none' }}>
        <p style={{ fontSize: 19, color: t.accent, margin: 0, fontWeight: 600 }}>یَا فَاطِمَة</p>
        <p style={{ fontSize: 10, color: '#46685c', margin: '2px 0 0', letterSpacing: 1 }}>Ya Fatima (s.a.)</p>
      </div>
      {/* Soft double frame */}
      <div style={{ position: 'absolute', inset: 16, border: `1px solid ${t.accent}`, opacity: 0.35, pointerEvents: 'none' }} />
      <div style={{ position: 'absolute', inset: 22, border: `1px solid ${t.accent}`, opacity: 0.18, pointerEvents: 'none' }} />

      <div style={{ padding: '72px 72px 90px' }}>
        <div style={{ textAlign: 'center', marginBottom: 30 }}>
          <p style={{ fontSize: 21, color: t.accent, margin: '0 0 8px' }}>بِسْمِ اللَّهِ الرَّحْمَٰنِ الرَّحِيمِ</p>
          <div style={{ display: 'inline-flex', alignItems: 'center', gap: 14, marginTop: 6 }}>
            <div style={{ width: 44, height: 1, background: t.accent, opacity: 0.5 }} />
            <p style={{ fontSize: 27, fontWeight: 400, letterSpacing: 7, color: t.ink, margin: 0 }}>{tr.biodata}</p>
            <div style={{ width: 44, height: 1, background: t.accent, opacity: 0.5 }} />
          </div>
          <p style={{ fontSize: 11, letterSpacing: 3, color: t.muted, margin: '10px 0 0', textTransform: 'uppercase' }}>
            In the name of Allah, the Most Gracious, the Most Merciful
          </p>
        </div>

        {photo && (
          <div style={{ textAlign: 'center', marginBottom: 26 }}>
            <img src={photo} alt="" style={{ width: 148, height: 178, objectFit: 'cover', borderRadius: '74px 74px 10px 10px', border: `2px solid ${t.accent}` }} />
          </div>
        )}
        {hasName && (
          <p style={{ textAlign: 'center', fontSize: 25, fontWeight: 600, margin: '0 0 6px', color: t.ink }}><bdi dir="ltr">{data.name}</bdi></p>
        )}
        {data.religion && (
          <p style={{ textAlign: 'center', fontSize: 12.5, letterSpacing: 2, color: t.muted, margin: '0 0 26px', textTransform: 'uppercase' }}><bdi dir="ltr">{data.religion}</bdi></p>
        )}

        {sections.map((s, si) => (
          <div key={s.title} style={{ marginBottom: 24, paddingBottom: si < sections.length - 1 ? 24 : 0, borderBottom: si < sections.length - 1 ? `1px solid ${t.accent}2e` : 'none' }}>
            <h2 style={{ fontSize: 12, fontWeight: 700, letterSpacing: 2.5, textTransform: 'uppercase', color: t.accent, margin: '0 0 12px' }}>{s.title}</h2>
            {s.rows.filter(f => f.key !== 'name' && f.key !== 'religion').map(f => (
              <div key={f.key} style={{ display: 'flex', gap: 14, padding: '5px 0', fontSize: 13.5 }}>
                <span style={{ width: 150, flexShrink: 0, color: t.muted }}>{f.label}</span>
                <span style={{ fontWeight: 500 }}><bdi dir="ltr">{data[f.key]}</bdi></span>
              </div>
            ))}
          </div>
        ))}
      </div>
      <Watermark dark={false} />
    </div>
  );
});

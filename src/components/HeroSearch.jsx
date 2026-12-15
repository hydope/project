import { useState } from 'react';
import { useNavigate } from 'react-router-dom';
import { Search } from 'lucide-react';
import { COUNTRIES } from '../lib/onboardingData';
import { logEvent } from '../lib/eventLog';

// Sect values must match Profiles.jsx SECT_FILTERS / API exact match.
const SECT_OPTIONS = ['Ithna Ashari (Twelver)', 'Ismaili', 'Bohra', 'Zaydi'];

// Search-first entry (conversion batch, 2026-11-29): a guest states what
// they are looking for and lands on browse already filtered to it,
// instead of facing a generic directory and a signup wall. The values
// ride the URL (/profiles/?gender=…&country=…&minAge=…&maxAge=…) —
// Profiles.jsx reads them as its initial filters, so the same link is
// shareable and the back button keeps the search. Shown on the homepage
// hero and the landing pages; Admin → Settings can switch it off
// (hero_search_enabled) with no deploy.
const AGE_OPTIONS = [];
for (let a = 18; a <= 65; a++) AGE_OPTIONS.push(a);

const selectStyle = {
  backgroundColor: 'var(--color-surface)',
  borderColor: 'var(--color-border)',
  color: 'var(--color-ink)',
};

export default function HeroSearch() {
  const navigate = useNavigate();
  const [gender, setGender] = useState('');
  const [sect, setSect] = useState('');
  const [country, setCountry] = useState('');
  const [minAge, setMinAge] = useState('');
  const [maxAge, setMaxAge] = useState('');

  const submit = (e) => {
    e.preventDefault();
    const params = new URLSearchParams();
    if (gender) params.set('gender', gender);
    if (country) params.set('country', country);
    if (sect) params.set('sect', sect);
    if (minAge) params.set('minAge', minAge);
    if (maxAge) params.set('maxAge', maxAge);
    logEvent('search', 'hero_search', { form: 'hero_search' });
    navigate(`/profiles/?${params.toString()}`);
  };

  return (
    <form
      onSubmit={submit}
      className="rounded-2xl p-4 mt-6"
      style={{ background: 'var(--color-elevated)', border: '1px solid var(--color-border)', boxShadow: 'var(--shadow-lg)' }}
      aria-label="Search members"
    >
      <p className="text-sm font-bold mb-3" style={{ color: 'var(--color-ink)' }}>
        Start with who you are looking for
      </p>
      <div className="grid grid-cols-2 lg:grid-cols-[1fr_1.2fr_1.2fr_0.7fr_0.7fr_auto] gap-2">
        <label className="block min-w-0">
          <span className="block text-xs font-semibold mb-1" style={{ color: 'var(--color-ink-secondary)' }}>Looking for</span>
          <select value={gender} onChange={(e) => setGender(e.target.value)} className="input w-full min-w-[7.5rem]" style={selectStyle}>
            <option value="">Any</option>
            <option value="Female">Female</option>
            <option value="Male">Male</option>
          </select>
        </label>
        <label className="block min-w-0">
          <span className="block text-xs font-semibold mb-1" style={{ color: 'var(--color-ink-secondary)' }}>Country</span>
          <select value={country} onChange={(e) => setCountry(e.target.value)} className="input w-full min-w-[8rem]" style={selectStyle}>
            <option value="">Anywhere</option>
            {COUNTRIES.map((c) => <option key={c} value={c}>{c}</option>)}
          </select>
        </label>
        <label className="block min-w-0">
          <span className="block text-xs font-semibold mb-1" style={{ color: 'var(--color-ink-secondary)' }}>Sect</span>
          <select value={sect} onChange={(e) => setSect(e.target.value)} className="input w-full min-w-[8rem]" style={selectStyle}>
            <option value="">Any sect</option>
            {SECT_OPTIONS.map((s) => <option key={s} value={s}>{s}</option>)}
          </select>
        </label>
        <label className="block min-w-0">
          <span className="block text-xs font-semibold mb-1" style={{ color: 'var(--color-ink-secondary)' }}>Age from</span>
          <select value={minAge} onChange={(e) => setMinAge(e.target.value)} className="input w-full min-w-[4.5rem]" style={selectStyle}>
            <option value="">Any</option>
            {AGE_OPTIONS.map((a) => <option key={a} value={a}>{a}</option>)}
          </select>
        </label>
        <label className="block min-w-0">
          <span className="block text-xs font-semibold mb-1" style={{ color: 'var(--color-ink-secondary)' }}>Age to</span>
          <select value={maxAge} onChange={(e) => setMaxAge(e.target.value)} className="input w-full min-w-[4.5rem]" style={selectStyle}>
            <option value="">Any</option>
            {AGE_OPTIONS.map((a) => <option key={a} value={a}>{a}</option>)}
          </select>
        </label>
        <button type="submit" className="btn btn-primary px-5 py-3 inline-flex items-center justify-center gap-2 col-span-2 lg:col-span-1 lg:self-end">
          <Search className="w-4 h-4" aria-hidden="true" /> Search
        </button>
      </div>
      <p className="text-xs mt-3" style={{ color: 'var(--color-ink-faint)' }}>
        Browsing is free and open — you only need an account to contact a member.
      </p>
    </form>
  );
}

import { useEffect, useState } from 'react';
import { Link, useParams } from 'react-router-dom';
import Layout from '../layouts/LandingLayout';
import { http } from '../lib/api/transport';

// Guest biodata view (2026-12-14): a family member opens the owner's
// expiring share link without an account. The page is noindex (seoResolve
// prefix + the meta set here + X-Robots-Tag on the API response), renders
// only the snapshot the owner chose to share, and says plainly when the
// link has expired or been revoked.
const SECTIONS = [
  { title: 'Personal Details', fields: [
    ['name', 'Name'], ['dob', 'Date of Birth'], ['age', 'Age'], ['height', 'Height'],
    ['complexion', 'Complexion'], ['education', 'Education'], ['profession', 'Profession'],
    ['religion', 'Religion / Sect'], ['marital', 'Marital Status'], ['marja', "Marja' Followed"],
    ['syed', 'Syed / Sadat'], ['practice', 'Religious Practice'], ['hijab', 'Hijab / Modesty'],
  ] },
  { title: 'Family Details', fields: [
    ['father', "Father's Name"], ['fatherOcc', "Father's Occupation"],
    ['mother', "Mother's Name"], ['motherOcc', "Mother's Occupation"], ['siblings', 'Siblings'],
  ] },
  { title: 'Contact Details', fields: [
    ['contactPerson', 'Contact Person'], ['phone', 'Phone'], ['email', 'Email'], ['address', 'Address'],
  ] },
  { title: 'Partner Preference', fields: [['preference', 'Looking for']] },
];

export default function BiodataSharedView() {
  const { token } = useParams();
  const [state, setState] = useState({ loading: true, data: null, error: '' });

  useEffect(() => {
    // Belt-and-braces noindex: the resolver already marks /biodata/shared
    // private, but a shared biodata must never be indexed even if that
    // list changes.
    let meta = document.head.querySelector('meta[name="robots"]');
    if (!meta) {
      meta = document.createElement('meta');
      meta.setAttribute('name', 'robots');
      document.head.appendChild(meta);
    }
    meta.setAttribute('content', 'noindex, nofollow');
    document.title = 'Shared Biodata | Shia Rishta';
  }, []);

  useEffect(() => {
    http.get(`/api/biodata/shared/${encodeURIComponent(token)}`)
      .then((data) => setState({ loading: false, data, error: '' }))
      .catch((e) => setState({ loading: false, data: null, error: e.message || 'Link unavailable.' }));
  }, [token]);

  const d = state.data?.data || {};
  const knownKeys = new Set(SECTIONS.flatMap((s) => s.fields.map(([k]) => k)));
  const extra = Object.entries(d).filter(([k, v]) => !knownKeys.has(k) && v);

  return (
    <Layout>
      <main className="max-w-2xl mx-auto px-4 sm:px-6 py-10">
        {state.loading && (
          <div className="rounded-2xl p-8 text-center" style={{ background: 'var(--color-elevated)', border: '1px solid var(--color-border)' }}>
            <p style={{ color: 'var(--color-ink-secondary)' }}>Loading biodata…</p>
          </div>
        )}

        {!state.loading && state.error && (
          <div className="rounded-2xl p-8 text-center" style={{ background: 'var(--color-elevated)', border: '1px solid var(--color-border)' }}>
            <h1 className="text-2xl font-bold mb-2" style={{ color: 'var(--color-ink)' }}>Link unavailable</h1>
            <p className="mb-4" style={{ color: 'var(--color-ink-secondary)' }}>
              {state.error} The owner controls this link and can send a fresh one at any time.
            </p>
            <Link to="/biodata-maker" className="button primary inline-flex px-5 py-2.5 font-semibold">
              Make your own biodata — free
            </Link>
          </div>
        )}

        {!state.loading && state.data && (
          <div className="space-y-4">
            <div className="p-6 rounded-2xl" style={{ background: 'var(--color-elevated)', border: '1px solid var(--color-border)' }}>
              <div className="flex items-start gap-4 flex-wrap">
                {state.data.photo && (
                  <img src={state.data.photo} alt="Biodata photo" className="w-28 h-36 object-cover rounded-xl" style={{ border: '1px solid var(--color-border)' }} />
                )}
                <div className="flex-1 min-w-[200px]">
                  <p className="text-xs uppercase tracking-wider font-bold" style={{ color: 'var(--color-primary)' }}>Marriage Biodata</p>
                  <h1 className="text-2xl font-bold" style={{ color: 'var(--color-ink)' }}>{d.name || 'Biodata'}</h1>
                  <p className="text-xs mt-1" style={{ color: 'var(--color-ink-secondary)' }}>
                    Shared privately by its owner via Shia Rishta. This link expires
                    {state.data.expiresAt ? ` on ${new Date(String(state.data.expiresAt).replace(' ', 'T') + 'Z').toLocaleDateString()}` : ' soon'}
                    {' '}and can be revoked at any time — please do not forward it beyond suitable families.
                  </p>
                </div>
              </div>

              {SECTIONS.map((section) => {
                const rows = section.fields.filter(([k]) => d[k]);
                if (rows.length === 0) return null;
                return (
                  <div key={section.title} className="mt-6">
                    <h2 className="text-sm font-bold uppercase tracking-wide mb-2" style={{ color: 'var(--color-primary)' }}>{section.title}</h2>
                    <dl className="space-y-1.5">
                      {rows.map(([k, label]) => (
                        <div key={k} className="flex gap-3 text-sm">
                          <dt className="w-40 flex-shrink-0 font-medium" style={{ color: 'var(--color-ink-secondary)' }}>{label}</dt>
                          <dd style={{ color: 'var(--color-ink)' }}>{d[k]}</dd>
                        </div>
                      ))}
                    </dl>
                  </div>
                );
              })}
              {extra.length > 0 && (
                <div className="mt-6">
                  <dl className="space-y-1.5">
                    {extra.map(([k, v]) => (
                      <div key={k} className="flex gap-3 text-sm">
                        <dt className="w-40 flex-shrink-0 font-medium capitalize" style={{ color: 'var(--color-ink-secondary)' }}>{k}</dt>
                        <dd style={{ color: 'var(--color-ink)' }}>{v}</dd>
                      </div>
                    ))}
                  </dl>
                </div>
              )}
            </div>

            <div className="p-4 rounded-xl text-center" style={{ background: 'var(--color-primary-subtle)', border: '1px solid var(--color-border)' }}>
              <p className="text-sm mb-2" style={{ color: 'var(--color-ink)' }}>
                Looking for a rishta with family involvement and privacy you control?
              </p>
              <div className="flex gap-2 justify-center flex-wrap">
                <Link to="/auth/register" className="button primary inline-flex px-5 py-2.5 font-semibold">Create a free account</Link>
                <Link to="/biodata-maker" className="button inline-flex px-5 py-2.5 font-semibold" style={{ background: 'var(--color-elevated)', border: '1px solid var(--color-border)' }}>
                  Make your biodata
                </Link>
              </div>
            </div>
          </div>
        )}
      </main>
    </Layout>
  );
}

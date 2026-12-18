import { useState, useEffect, useCallback } from 'react';
import Layout from '@/layouts/AdminLayout';
import { http } from '@/lib/api/transport';
import { Trash2, RefreshCw } from 'lucide-react';

/**
 * Junk Profiles — Phase 5.2 (2026-12-17) data-hygiene tooling.
 *
 * Lists candidate junk profiles from GET /api/admin/junk-profiles
 * (placeholder names, non-place/misspelled cities, age outliers), each
 * with the reasons it was flagged. The ONLY action is "Mark as test",
 * which goes through the audited POST /api/admin/users/:id/test
 * endpoint (an audit-trail entry is written for every mark). Nothing
 * here deletes a member — ever. Marking is a human admin decision,
 * made one row at a time after looking at it.
 */
const REASON_LABELS = {
  placeholder_name: 'Placeholder name',
  city_not_a_place: 'City is not a place',
  city_misspelled: 'City looks misspelled',
  age_outlier: 'Age outlier',
};

export default function AdminJunkProfiles() {
  const [rows, setRows] = useState([]);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState('');
  const [busyId, setBusyId] = useState('');
  const [doneIds, setDoneIds] = useState(() => new Set());

  const load = useCallback(async () => {
    setLoading(true);
    setError('');
    try {
      const result = await http.get('/api/admin/junk-profiles');
      setRows(result.candidates || []);
    } catch (e) {
      setError(e?.message || 'Could not load junk candidates.');
    } finally {
      setLoading(false);
    }
  }, []);

  useEffect(() => { load(); }, [load]);

  const markTest = async (row) => {
    setBusyId(row.id);
    setError('');
    try {
      await http.post(`/api/admin/users/${row.id}/test`, { isTest: true });
      setDoneIds((prev) => new Set(prev).add(row.id));
    } catch (e) {
      setError(e?.message || 'Could not mark that profile as test.');
    } finally {
      setBusyId('');
    }
  };

  return (
    <Layout>
      <div className="p-6 max-w-5xl mx-auto">
        <div className="flex items-center justify-between mb-2">
          <h1 className="text-xl font-bold flex items-center gap-2">
            <Trash2 className="w-5 h-5" /> Junk Profiles
          </h1>
          <button type="button" onClick={load} className="inline-flex items-center gap-1.5 text-sm px-3 py-1.5 rounded-lg border" disabled={loading}>
            <RefreshCw className="w-4 h-4" /> Refresh
          </button>
        </div>
        <p className="text-sm opacity-70 mb-6">
          Candidates only — nothing here is automatic. Review each profile, then mark it as a test
          account to hide it from browse, counts and recommendations. Marking is recorded in the
          audit trail and can be undone from the member's row in Members. Members are never deleted from this page.
        </p>
        {error && <p role="alert" className="text-sm mb-4" style={{ color: 'var(--color-danger)' }}>{error}</p>}
        {loading ? (
          <p className="text-sm opacity-70">Loading candidates…</p>
        ) : rows.length === 0 ? (
          <p className="text-sm opacity-70">No junk candidates right now — every live profile passes the name, city and age checks.</p>
        ) : (
          <div className="space-y-3">
            {rows.map((r) => {
              const done = doneIds.has(r.id);
              return (
                <div key={r.id} className="rounded-xl p-4 flex flex-wrap items-center gap-3" style={{ border: '1px solid var(--color-border)', opacity: done ? 0.55 : 1 }}>
                  <div className="min-w-[220px] flex-1">
                    <p className="font-semibold text-sm">{r.displayName || '(no name)'} {r.isSeeded && <span className="text-xs opacity-60">· seeded</span>}</p>
                    <p className="text-xs opacity-70">{r.email} · {[r.city, r.country].filter(Boolean).join(', ') || 'no location'} · age {r.age ?? '—'}</p>
                  </div>
                  <div className="flex flex-wrap gap-1.5">
                    {(r.reasons || []).map((reason) => (
                      <span key={reason} className="text-xs px-2 py-1 rounded-full" style={{ background: 'var(--color-primary-subtle)' }}>
                        {REASON_LABELS[reason] || reason}
                      </span>
                    ))}
                  </div>
                  <button
                    type="button"
                    disabled={done || busyId === r.id}
                    onClick={() => markTest(r)}
                    className="text-sm px-3 py-1.5 rounded-lg font-semibold text-white disabled:opacity-60"
                    style={{ background: 'var(--color-primary)' }}
                  >
                    {done ? 'Marked as test' : busyId === r.id ? 'Marking…' : 'Mark as test'}
                  </button>
                </div>
              );
            })}
          </div>
        )}
      </div>
    </Layout>
  );
}

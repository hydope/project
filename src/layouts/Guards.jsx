import { Navigate, Outlet, useLocation } from 'react-router-dom';
import { lazy, Suspense } from 'react';
import { useAuth } from '../lib/auth/AuthContext';

// Lazy: MainLayout is the member-app shell. It isn't needed until a guarded
// route actually renders, so keep it out of the entry chunk's static graph.
const MainLayout = lazy(() => import('./MainLayout'));

function LoadingGate() {
  return (
    <Suspense fallback={<div className="empty-state"><p>Loading…</p></div>}>
      <MainLayout>
        <main>
          <div className="empty-state">
            <p>Loading…</p>
          </div>
        </main>
      </MainLayout>
    </Suspense>
  );
}

/**
 * /guardians redirect (2026-12-17, fix-plan Phase 0.3): the old page
 * rendered two invented people as the visitor's own guardians and its
 * Add Guardian flow never reached the server. The page is deleted.
 * The real guardian system is the wali links in Settings → Privacy &
 * Safety, so members land there; guests land on login. No replacement
 * page, and nothing fabricated is rendered in its place.
 */
export function GuardiansRedirect() {
  const { isLoggedIn, loading } = useAuth();
  if (loading) return <LoadingGate />;
  return isLoggedIn
    ? <Navigate to="/settings?tab=privacy" replace />
    : <Navigate to="/auth/login" replace />;
}

/** Blocks logged-out visitors. Preserves the target so login can redirect back. */
export function RequireAuth() {
  const { isLoggedIn, isAdmin, loading, user } = useAuth();
  const location = useLocation();
  if (loading) return <LoadingGate />;
  if (!isLoggedIn) return <Navigate to="/auth/login" replace state={{ from: location.pathname }} />;
  // 18+ gate (2026-11-16): a social account created before its DOB step
  // (needsDob) is locked to /auth/dob until the date is on file. The
  // server refuses profile saves in the same state (profileUpdate).
  // Admins are exempt (2026-12-14): the admin account must never be
  // locked out of the console by its own missing DOB, and submitting
  // an under-18 date there could delete the account. isAdmin comes
  // from the session payload (user.isAdmin, set by the server at
  // login/register/social exchange) via AuthContext.
  //
  // Setup-route exception (2026-12-16): the exemption must NOT extend
  // to the profile-setup surfaces (/onboard, /profile, /settings). The
  // server gate has no admin exemption, so a needsDob admin waved into
  // the wizard by this guard hit a 403 on every save for two hours
  // (Syed's own session, 2026-12-16) with only a generic error shown.
  // On setup routes a needsDob member — admin included — goes to
  // /auth/dob FIRST and is returned to setup afterwards (state.from;
  // AuthDob honours it). Everywhere else the admin exemption stands.
  const SETUP_PATHS = ['/onboard', '/profile', '/settings'];
  if (user?.needsDob && location.pathname !== '/auth/dob'
    && (!isAdmin || SETUP_PATHS.includes(location.pathname))) {
    return <Navigate to="/auth/dob" replace state={{ from: location.pathname }} />;
  }
  return <Outlet />;
}

/** Blocks non-admins. Relies on session.isAdmin set at register/login. */
export function RequireAdmin() {
  const { isLoggedIn, isAdmin, loading } = useAuth();
  const location = useLocation();
  if (loading) return <LoadingGate />;
  if (!isLoggedIn) return <Navigate to="/auth/login" replace state={{ from: location.pathname }} />;
  if (!isAdmin) return <Navigate to="/" replace />;
  return <Outlet />;
}

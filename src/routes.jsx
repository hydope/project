import { createBrowserRouter, Navigate, useLocation, useNavigationType } from 'react-router-dom';
import { Suspense, useLayoutEffect } from 'react';
import { lazyRetry } from './lib/lazyRetry';
import { RequireAuth, RequireAdmin, GuardiansRedirect } from './layouts/Guards';
import Seo from './components/Seo';
import { watchNavigation } from './lib/routeWatchdog.js';
import { tagLandingSlugs } from './data/tagLandingPages.js';

// Route-based code splitting — each page loads only when visited,
// keeping the first paint tiny and the app fast on every device.
const Home = lazyRetry(() => import('./pages/Home'));
const CityPage = lazyRetry(() => import('./pages/CityPage'));
const Locations = lazyRetry(() => import('./pages/Locations'));
const Profiles = lazyRetry(() => import('./pages/Profiles').then((m) => ({ default: m.BrowseProfiles })));
const Favourites = lazyRetry(() => import('./pages/Profiles').then((m) => ({ default: m.Favourites })));
const Profile = lazyRetry(() => import('./pages/Profile'));
const Blog = lazyRetry(() => import('./pages/Blog'));
const BlogPost = lazyRetry(() => import('./pages/BlogPost'));
const LandingPage = lazyRetry(() => import('./pages/landing/LandingPage'));
const Community = lazyRetry(() => import('./pages/Community'));
const CommunityPost = lazyRetry(() => import('./pages/CommunityPost'));
const Contact = lazyRetry(() => import('./pages/Contact'));
const Dashboard = lazyRetry(() => import('./pages/Dashboard'));
const Messages = lazyRetry(() => import('./pages/Messages'));
const Support = lazyRetry(() => import('./pages/Support'));
const Login = lazyRetry(() => import('./pages/auth/Login'));
const Register = lazyRetry(() => import('./pages/auth/Register'));
const VerifyEmail = lazyRetry(() => import('./pages/auth/VerifyEmail'));
const VerifyToken = lazyRetry(() => import('./pages/auth/VerifyToken'));
const VerifyPending = lazyRetry(() => import('./pages/auth/VerifyPending'));
const AuthDob = lazyRetry(() => import('./pages/auth/AuthDob'));
const ForgotPassword = lazyRetry(() => import('./pages/auth/ForgotPassword'));
const ResetPassword = lazyRetry(() => import('./pages/auth/ResetPassword'));
const WaliView = lazyRetry(() => import('./pages/WaliView'));
const ClaimDraft = lazyRetry(() => import('./pages/ClaimDraft'));
const Drafts = lazyRetry(() => import('./pages/Drafts'));
const Agents = lazyRetry(() => import('./pages/Agents'));
// Onboarding is pages/Onboard.jsx — the live wizard. (The TSX rebuild
// under features/onboarding/ was never wired in and was deleted in
// Phase 7.2, 2026-12-17; an earlier comment here claimed the opposite
// migration was pending. It wasn't — this file is the real thing.)
const Onboard = lazyRetry(() => import('./pages/Onboard'));
const Settings = lazyRetry(() => import('./pages/Settings'));
const Privacy = lazyRetry(() => import('./pages/Privacy'));
const Terms = lazyRetry(() => import('./pages/Terms'));
const SuccessStories = lazyRetry(() => import('./pages/SuccessStories'));
const About = lazyRetry(() => import('./pages/About'));
// Teaches members how to write a strong profile. Doubles as the honest answer to
// "the browse page looks empty" — a good example beats invented people.
const ProfileGuide = lazyRetry(() => import('./pages/ProfileGuide'));
const Safety = lazyRetry(() => import('./pages/Safety'));
// Admin subpages
const AdminLogin = lazyRetry(() => import('./pages/admin/AdminLogin'));
const AdminDashboard = lazyRetry(() => import('./pages/admin/AdminDashboard'));
const AdminSupport = lazyRetry(() => import('./pages/admin/AdminSupport'));
const AdminQueue = lazyRetry(() => import('./pages/admin/AdminQueue'));
const AdminMembers = lazyRetry(() => import('./pages/admin/AdminMembers'));
const AdminDeletedProfiles = lazyRetry(() => import('./pages/admin/AdminDeletedProfiles'));
const AdminJunkProfiles = lazyRetry(() => import('./pages/admin/AdminJunkProfiles'));
const AdminLeads = lazyRetry(() => import('./pages/admin/AdminLeads'));
const AdminAudit = lazyRetry(() => import('./pages/admin/AdminAudit'));
const AdminEvents = lazyRetry(() => import('./pages/admin/AdminEvents'));
const AdminMail = lazyRetry(() => import('./pages/admin/AdminMail'));
const AdminSettings = lazyRetry(() => import('./pages/admin/AdminSettings'));
const AdminVerifyAccounts = lazyRetry(() => import('./pages/admin/AdminVerifyAccounts'));
const AdminContent = lazyRetry(() => import('./pages/admin/AdminContent'));
const AdminBiodata = lazyRetry(() => import('./pages/admin/AdminBiodata'));
const AdminVerifications = lazyRetry(() => import('./pages/admin/AdminVerifications'));
const AdminRoles = lazyRetry(() => import('./pages/admin/AdminRoles'));
const AdminGuardians = lazyRetry(() => import('./pages/admin/AdminGuardians'));
const AdminAnalytics = lazyRetry(() => import('./pages/admin/AdminAnalytics'));
const AdminMatchmaker = lazyRetry(() => import('./pages/admin/AdminMatchmaker'));
const AdminSocialScheduler = lazyRetry(() => import('./pages/admin/AdminSocialScheduler'));
const Matchmaker = lazyRetry(() => import('./pages/Matchmaker'));
const MatchmakerConfirm = lazyRetry(() => import('./pages/MatchmakerConfirm'));
const BiodataMaker = lazyRetry(() => import('./pages/BiodataMaker'));
const BiodataSharedView = lazyRetry(() => import('./pages/BiodataSharedView'));
const NotFound = lazyRetry(() => import('./pages/NotFound'));

function PageSkeleton({ dark = false }) {
  // Admin routes get a dark full-screen skeleton: the transparent
  // fallback over the cream body flashed light before the dark console
  // chunk arrived.
  return (
    <div className="min-h-[70vh] flex items-center justify-center" style={dark ? { background: '#0d1117', minHeight: '100vh' } : undefined}>
      <div className="text-center">
        <div className="skeleton rounded-xl" style={{ width: 64, height: 8, margin: '0 auto 0.9rem' }} />
        <div className="skeleton rounded-xl" style={{ width: 180, height: 10, margin: '0 auto' }} />
      </div>
    </div>
  );
}

import { Component } from 'react';
import { healChunkLoadError, hardReload } from './lib/chunkHeal.js';
import { logEvent } from './lib/eventLog.js';

// Catches chunk-load failures (e.g. stale bundle after a deploy) and
// self-heals with one guarded hard reload before showing a recoverable
// error instead of a white-screen crash. Every lazy route renders inside
// this boundary (via LazyRoute), so it is the retry layer for all route
// chunk imports.
class ChunkErrorBoundary extends Component {
  constructor(props) {
    super(props);
    this.state = { failed: false, retrying: false };
  }
  static getDerivedStateFromError() {
    return { failed: true };
  }
  componentDidCatch(error) {
    // Event log (2026-11-15): every crash-screen hit is recorded with
    // its message before any self-heal reload — sendBeacon survives the
    // navigation. This is the trace that did not exist on 2026-11-14.
    logEvent('error', 'error_boundary', { message: String(error?.message || error || '').slice(0, 300) });
    // Chunk-load failure only: the shared helper reloads at most once per
    // 30s window (timestamped sessionStorage guard, cleared after a
    // successful boot), so a stale HTML/JS mix heals itself while a chunk
    // that is genuinely gone shows the screen below instead of looping —
    // and a later deploy can heal again, which the old never-cleared
    // per-path flag made impossible for the life of the tab session.
    // A genuine render error is not fixed by a reload, so it falls
    // straight through to the manual screen.
    if (healChunkLoadError(error)) {
      this.setState({ retrying: true });
    }
  }
  render() {
    if (this.state.failed && !this.state.retrying) {
      return (
        <main className="max-w-xl mx-auto px-4 py-20 text-center">
          <h1 className="text-xl font-bold mb-2">Something went wrong loading this page</h1>
          <p className="text-sm opacity-70 mb-6">Please try again — your data is safe.</p>
          <button
            className="btn btn-primary"
            onClick={() => hardReload()}
          >
            Reload page
          </button>
        </main>
      );
    }
    return this.props.children;
  }
}

function LazyRoute({ component: Component, dark = false }) {
  const { pathname } = useLocation();
  return (
    <ChunkErrorBoundary>
      <Seo />
      <ScrollToTop />
      {/* Keyed by pathname (Round-3, item 2): this Suspense boundary sits
          at the SAME tree position for every route, so React reconciles
          it as one persistent boundary whose content is already revealed.
          Router navigations run as React transitions, and a transition
          that suspends (a lazy route chunk still loading) keeps the
          boundary's PREVIOUS content on screen instead of showing the
          fallback — the old page stayed fully rendered and tappable
          under the new URL for as long as the chunk took (~1.4s in the
          local harness with a 1.5s chunk delay; ~2s in the live replay).
          The PageSkeleton below never appeared. Keying the boundary by
          pathname makes every navigation mount a FRESH boundary with
          nothing revealed yet, so the transition commits immediately
          with the neutral skeleton and the previous page can never be
          presented as the new one. */}
      <Suspense key={pathname} fallback={<PageSkeleton dark={dark} />}>
        <Component />
      </Suspense>
    </ChunkErrorBoundary>
  );
}

// Reset scroll to top on every navigation (PUSH/REPLACE), so a link never
// lands the user at the bottom of the new page. Back/forward (POP) keeps the
// browser's natural scroll restoration. Hash-only changes are left alone.
function ScrollToTop() {
  const { pathname } = useLocation();
  const navType = useNavigationType();
  useLayoutEffect(() => {
    if (navType !== 'POP') {
      window.scrollTo(0, 0);
    }
  }, [pathname, navType]);
  return null;
}

// Each page renders its own layout (MainLayout/LandingLayout), so public routes
// stay flat to avoid double-wrapping. Member + admin routes nest under guards.
const router = createBrowserRouter([
  { path: '/', element: <LazyRoute component={Home} /> },
  { path: '/profiles', element: <LazyRoute component={Profiles} /> },
  { path: '/favorites', element: <LazyRoute component={Favourites} /> },
  { path: '/profiles/:id', element: <LazyRoute component={Profile} /> },
  { path: '/blog', element: <LazyRoute component={Blog} /> },
  { path: '/blog/:slug', element: <LazyRoute component={BlogPost} /> },
  // SEO landing pages (hand-written, unique copy) — one route each so every
  // page has a crawlable URL, unique meta, and FAQ schema.
  { path: '/shia-matrimony-usa', element: <LazyRoute component={LandingPage} /> },
  { path: '/shia-brides', element: <LazyRoute component={LandingPage} /> },
  { path: '/shia-grooms', element: <LazyRoute component={LandingPage} /> },
  { path: '/syed-rishta', element: <LazyRoute component={LandingPage} /> },
  { path: '/shia-matrimony-chicago', element: <LazyRoute component={LandingPage} /> },
  { path: '/shia-matrimony-houston', element: <LazyRoute component={LandingPage} /> },
  { path: '/shia-matrimony-new-york', element: <LazyRoute component={LandingPage} /> },
  { path: '/shia-matrimony-london', element: <LazyRoute component={LandingPage} /> },
  { path: '/shia-matrimonial', element: <LazyRoute component={LandingPage} /> },
  { path: '/shia-marriage', element: <LazyRoute component={LandingPage} /> },
  { path: '/shia-nikah', element: <LazyRoute component={LandingPage} /> },
  { path: '/shia-nikah-guide', element: <LazyRoute component={LandingPage} /> },
  { path: '/nikah-checklist', element: <LazyRoute component={LandingPage} /> },
  { path: '/duas-for-marriage', element: <LazyRoute component={LandingPage} /> },
  { path: '/shia-matrimony-toronto', element: <LazyRoute component={LandingPage} /> },
  { path: '/shia-matrimony-dearborn', element: <LazyRoute component={LandingPage} /> },
  { path: '/shia-matrimony-dallas', element: <LazyRoute component={LandingPage} /> },
  { path: '/shia-matrimony-los-angeles', element: <LazyRoute component={LandingPage} /> },
  { path: '/shia-matrimony-bay-area', element: <LazyRoute component={LandingPage} /> },
  { path: '/shia-matrimony-atlanta', element: <LazyRoute component={LandingPage} /> },
  { path: '/shia-matrimony-seattle', element: <LazyRoute component={LandingPage} /> },
  { path: '/shia-rishta-chicago', element: <LazyRoute component={LandingPage} /> },
  { path: '/shia-rishta-houston', element: <LazyRoute component={LandingPage} /> },
  { path: '/shia-rishta-new-york', element: <LazyRoute component={LandingPage} /> },
  { path: '/shia-rishta-london', element: <LazyRoute component={LandingPage} /> },
  { path: '/shia-rishta-toronto', element: <LazyRoute component={LandingPage} /> },
  { path: '/shia-rishta-dearborn', element: <LazyRoute component={LandingPage} /> },
  { path: '/shia-rishta-dallas', element: <LazyRoute component={LandingPage} /> },
  { path: '/shia-rishta-los-angeles', element: <LazyRoute component={LandingPage} /> },
  { path: '/shia-rishta-bay-area', element: <LazyRoute component={LandingPage} /> },
  { path: '/shia-rishta-atlanta', element: <LazyRoute component={LandingPage} /> },
  { path: '/shia-rishta-seattle', element: <LazyRoute component={LandingPage} /> },
  { path: '/shia-rishtay', element: <LazyRoute component={LandingPage} /> },
  { path: '/shia-rishta-online', element: <LazyRoute component={LandingPage} /> },
  { path: '/shiamatch-alternative', element: <LazyRoute component={LandingPage} /> },
  // Programmatic tag landing pages (11 tags × profile cities/countries).
  // Generated at build time; hand-written pages above take precedence on
  // slug conflicts (LandingPage merges with hand-written winning).
  ...tagLandingSlugs().map((slug) => ({
    path: `/${slug}`,
    element: <LazyRoute component={LandingPage} />,
  })),
  { path: '/city/:slug', element: <LazyRoute component={CityPage} /> },
  { path: '/country/:slug', element: <LazyRoute component={CityPage} /> },
  { path: '/locations', element: <LazyRoute component={Locations} /> },
    { path: '/community', element: <LazyRoute component={Community} /> },
    { path: '/matchmaker', element: <LazyRoute component={Matchmaker} /> },
    { path: '/matchmaker/confirm/:token', element: <LazyRoute component={MatchmakerConfirm} /> },
    { path: '/biodata-maker', element: <LazyRoute component={BiodataMaker} /> },
    { path: '/biodata/shared/:token', element: <LazyRoute component={BiodataSharedView} /> },
  { path: '/community/:slug', element: <LazyRoute component={Community} /> },
  { path: '/community/:slug/post/:postId', element: <LazyRoute component={CommunityPost} /> },
  { path: '/contact', element: <LazyRoute component={Contact} /> },
  { path: '/agents', element: <LazyRoute component={Agents} /> },
  { path: '/privacy', element: <LazyRoute component={Privacy} /> },
  { path: '/terms', element: <LazyRoute component={Terms} /> },
  // Renamed 2026-11-10 (external-audit fixes): the page IS "How Shia Rishta
  // works" (H1 + title) and explicitly says it invents no testimonials,
  // so /success-stories was the lie, not the label. /success-stories 301s
  // to /how-it-works in .htaccess. The SPA redirect entry was removed
  // 2026-11-15 (G5): the route and its references are gone; the server 301
  // is the single handler for the old URL.
  { path: '/how-it-works', element: <LazyRoute component={SuccessStories} /> },
  { path: '/about', element: <LazyRoute component={About} /> },
  { path: '/profile-guide', element: <LazyRoute component={ProfileGuide} /> },
  { path: '/safety', element: <LazyRoute component={Safety} /> },
  { path: '/support', element: <LazyRoute component={Support} /> },
  // /guardians: the fake page (invented guardians, dead add flow) was
  // deleted 2026-12-17 (Phase 0.3). Redirect to the real wali system.
  { path: '/guardians', element: <GuardiansRedirect /> },
  { path: '/auth/login', element: <LazyRoute component={Login} /> },
  { path: '/auth/register', element: <LazyRoute component={Register} /> },
  { path: '/login', element: <Navigate to="/auth/login" replace /> },
  { path: '/signup', element: <Navigate to="/auth/register" replace /> },
  { path: '/signin', element: <Navigate to="/auth/login" replace /> },
  // Stale auth paths (2026-11-09, P0 batch): /register was linked from the
  // LoginGate modal and 404'd; /auth/sign-in and /auth/sign-up never existed
  // but were reported from the mobile menu. Redirect defensively so a stale
  // bookmark or old link can never land on a dead page.
  { path: '/register', element: <Navigate to="/auth/register" replace /> },
  { path: '/auth/sign-in', element: <Navigate to="/auth/login" replace /> },
  { path: '/auth/sign-up', element: <Navigate to="/auth/register" replace /> },
  { path: '/auth/forgot', element: <LazyRoute component={ForgotPassword} /> },
  { path: '/auth/reset', element: <LazyRoute component={ResetPassword} /> },
  { path: '/verify-email', element: <LazyRoute component={VerifyEmail} /> },
  { path: '/verify/:token', element: <LazyRoute component={VerifyToken} /> },
  { path: '/wali/:token', element: <LazyRoute component={WaliView} /> },
  { path: '/claim/:token', element: <LazyRoute component={ClaimDraft} /> },
  {
    element: <RequireAuth />,
    children: [
      { path: '/dashboard', element: <LazyRoute component={Dashboard} /> },
      { path: '/messages', element: <LazyRoute component={Messages} /> },
      { path: '/onboard', element: <LazyRoute component={Onboard} /> },
      // 2026-11-01 stuck-signup fix: shown right after registration so the
      // verify step is visible before onboarding. Inside RequireAuth — the
      // fresh session from Register exists by the time we land here.
      { path: '/verify-pending', element: <LazyRoute component={VerifyPending} /> },
      // Post-social-sign-in DOB step (2026-11-16): RequireAuth redirects
      // needsDob members here and lets nothing else render until it is done.
      { path: '/auth/dob', element: <LazyRoute component={AuthDob} /> },
      { path: '/profile', element: <LazyRoute component={Onboard} /> },
      { path: '/settings', element: <LazyRoute component={Settings} /> },
      { path: '/drafts', element: <LazyRoute component={Drafts} /> },
      { path: '/introductions', element: <Navigate to="/drafts" replace /> },
    ],
  },
  {
    path: '/admin',
    children: [
      { index: true, element: <LazyRoute component={AdminLogin} dark /> },
      { path: 'login', element: <LazyRoute component={AdminLogin} dark /> },
      {
        element: <RequireAdmin />,
        children: [
          { path: 'dashboard', element: <LazyRoute component={AdminDashboard} dark /> },
          // The queue is the admin landing surface: reports and pending
          // verifications ranked together instead of split across two tabs.
          { path: 'queue', element: <LazyRoute component={AdminQueue} dark /> },
          { path: 'verify-accounts', element: <LazyRoute component={AdminVerifyAccounts} dark /> },
          { path: 'members', element: <LazyRoute component={AdminMembers} dark /> },
          { path: 'deleted-profiles', element: <LazyRoute component={AdminDeletedProfiles} dark /> },
          { path: 'junk-profiles', element: <LazyRoute component={AdminJunkProfiles} dark /> },
          { path: 'leads', element: <LazyRoute component={AdminLeads} dark /> },
          { path: 'audit', element: <LazyRoute component={AdminAudit} dark /> },
          { path: 'events', element: <LazyRoute component={AdminEvents} dark /> },
          { path: 'mail', element: <LazyRoute component={AdminMail} dark /> },
          { path: 'settings', element: <LazyRoute component={AdminSettings} dark /> },
          { path: 'content', element: <LazyRoute component={AdminContent} dark /> },
          { path: 'biodata', element: <LazyRoute component={AdminBiodata} dark /> },
          { path: 'support', element: <LazyRoute component={AdminSupport} dark /> },
          { path: 'verifications', element: <LazyRoute component={AdminVerifications} dark /> },
          { path: 'roles', element: <LazyRoute component={AdminRoles} dark /> },
          { path: 'guardians', element: <LazyRoute component={AdminGuardians} dark /> },
          { path: 'analytics', element: <LazyRoute component={AdminAnalytics} dark /> },
          { path: 'matchmaker', element: <LazyRoute component={AdminMatchmaker} dark /> },
          { path: 'social-scheduler', element: <LazyRoute component={AdminSocialScheduler} dark /> },
        ],
      },
    ],
  },
  { path: '*', element: <LazyRoute component={NotFound} /> },
]);

export default router;

// Route-transition watchdog (Round-3, item 2): observes navigations
// from OUTSIDE the React tree — a component inside the tree cannot see
// a transition that is still retaining the previous page, because the
// new tree has not mounted yet. See lib/routeWatchdog.js.
watchNavigation(router);

// Top progress bar for client-side navigations (2026-11-29, Syed's live
// audit): on this host a lazy route chunk can take a moment, and the old
// page used to sit on screen with no sign of life while the URL had
// already changed. The bar is driven by the router's own navigation
// state and painted directly on a fixed div — no React state — so it
// appears the instant a navigation starts. The same subscription is
// scroll insurance: ScrollToTop handles the common path, but when a
// slow chunk kept the old page mounted past the pathname change, a
// completed PUSH/REPLACE to a new path also lands at the top here.
// POP (back/forward) is left to the browser's scroll restoration.
if (typeof document !== 'undefined' && document.body && !document.getElementById('route-progress')) {
  const bar = document.createElement('div');
  bar.id = 'route-progress';
  bar.setAttribute('aria-hidden', 'true');
  bar.style.cssText = 'position:fixed;top:0;left:0;height:3px;width:0;background:linear-gradient(90deg,#416b5b,#b98334);z-index:400;opacity:0;transition:width .25s ease,opacity .3s ease;pointer-events:none;';
  document.body.appendChild(bar);
  let lastPath = window.location.pathname;
  router.subscribe((state) => {
    if (state.navigation.state === 'loading') {
      bar.style.opacity = '1';
      bar.style.width = '72%';
      return;
    }
    bar.style.width = '100%';
    window.setTimeout(() => { bar.style.opacity = '0'; bar.style.width = '0'; }, 180);
    const path = state.location.pathname;
    if (path !== lastPath && state.historyAction !== 'POP') window.scrollTo(0, 0);
    lastPath = path;
  });
}

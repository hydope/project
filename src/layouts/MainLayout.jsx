import { useEffect, useState, useCallback, useMemo, useRef, lazy, Suspense } from 'react';
import { useLocation, Link, useNavigate } from 'react-router-dom';
import { useAuth } from '../lib/auth/AuthContext';
import { readIsDark, writeIsDark, applyIsDark } from '../lib/theme';
import { motion, AnimatePresence } from '../lib/motion';
import {
  Moon, Search, Command, X, LayoutDashboard, Users, MessageCircle,
  BookOpen, LifeBuoy, Settings, LogOut, Home, Menu,
  Shield, ShieldAlert, BarChart3, History, HandHeart, BadgeCheck, KeyRound, UserCheck, Bookmark,
  HeartHandshake, FileText, ListChecks, ScrollText, Mail, MailPlus
} from 'lucide-react';
import { http } from '../lib/api/transport';
// Lazy: the assistant widget + brain load on demand, not in the entry chunk.
const AIAssistant = lazy(() => import('../components/AIAssistant'));
const FeedbackWidget = lazy(() => import('../components/FeedbackWidget'));
import BrandLockup from '../components/BrandLockup';
import VerifyEmailBanner from '../components/VerifyEmailBanner';
import { useDisplaySettings } from '../lib/displaySettings';
import NotificationsMenu from '../components/NotificationsMenu';

// ── Command Palette — Full-text search across navigation + actions ───────────
function CommandPalette({ open, onClose, toggleTheme, isAdmin }) {
  const navigate = useNavigate();
  const [query, setQuery] = useState('');
  const [selectedIndex, setSelectedIndex] = useState(0);
  const inputRef = useRef(null);
  const listRef = useRef(null);

  const commands = useMemo(() => [
    { label: 'Go to Home', icon: Home, path: '/', section: 'Navigate' },
    { label: 'Go to Profiles', icon: Users, path: '/profiles/', section: 'Navigate' },
    { label: 'Go to Dashboard', icon: LayoutDashboard, path: '/dashboard', section: 'Navigate' },
    { label: 'Go to Messages', icon: MessageCircle, path: '/messages', section: 'Navigate' },
    { label: 'Go to Saved Profiles', icon: Bookmark, path: '/favorites', section: 'Navigate' },
    { label: 'Go to Blog', icon: BookOpen, path: '/blog', section: 'Navigate' },
    { label: 'Go to Community', icon: Users, path: '/community', section: 'Navigate' },
    { label: 'Go to Support', icon: LifeBuoy, path: '/support', section: 'Navigate' },
    { label: 'Go to Settings', icon: Settings, path: '/settings', section: 'Navigate' },
    ...(isAdmin ? [
      { label: 'Go to Admin Panel', icon: Shield, path: '/admin/dashboard', section: 'Admin' },
      { label: 'Go to Moderation Queue', icon: ShieldAlert, path: '/admin/queue', section: 'Admin' },
      { label: 'Go to Verify Accounts', icon: UserCheck, path: '/admin/verify-accounts', section: 'Admin' },
      { label: 'Go to Admin Members', icon: Users, path: '/admin/members', section: 'Admin' },
      { label: 'Go to Admin Analytics', icon: BarChart3, path: '/admin/analytics', section: 'Admin' },
    ] : []),
    { label: 'Toggle Dark Mode', icon: Moon, action: 'theme', section: 'Actions' },
  ], [isAdmin]);

  const filtered = useMemo(() => {
    const q = query.toLowerCase().trim();
    if (!q) return commands;
    return commands.filter(c =>
      c.label.toLowerCase().includes(q) ||
      c.section.toLowerCase().includes(q)
    );
  }, [query, commands]);

  // Group by section
  const grouped = useMemo(() => {
    const groups = {};
    filtered.forEach(cmd => {
      if (!groups[cmd.section]) groups[cmd.section] = [];
      groups[cmd.section].push(cmd);
    });
    return groups;
  }, [filtered]);

  // Reset selection when query changes
  useEffect(() => { setSelectedIndex(0); }, [query]);

  // Focus input on open
  useEffect(() => {
    if (open && inputRef.current) {
      inputRef.current.focus();
    }
  }, [open]);

  // Keyboard navigation
  const handleKeyDown = useCallback((e) => {
    if (e.key === 'ArrowDown') {
      e.preventDefault();
      setSelectedIndex(i => Math.min(i + 1, filtered.length - 1));
    } else if (e.key === 'ArrowUp') {
      e.preventDefault();
      setSelectedIndex(i => Math.max(i - 1, 0));
    } else if (e.key === 'Enter') {
      e.preventDefault();
      const selected = filtered[selectedIndex];
      if (selected) {
        if (selected.action === 'theme') toggleTheme();
        else if (selected.path) navigate(selected.path);
        onClose();
      }
    } else if (e.key === 'Escape') {
      onClose();
    }
  }, [filtered, selectedIndex, onClose, toggleTheme, navigate]);

  // Scroll selected item into view
  useEffect(() => {
    if (listRef.current) {
      const selected = listRef.current.children[selectedIndex];
      if (selected) selected.scrollIntoView({ block: 'nearest' });
    }
  }, [selectedIndex]);

  if (!open) return null;

  let flatIndex = -1;

  return (
    <motion.div
      initial={{ opacity: 0 }}
      animate={{ opacity: 1 }}
      exit={{ opacity: 0 }}
      transition={{ duration: 0.1 }}
      className="fixed inset-0 z-[100] flex items-start justify-center pt-[12vh]"
      onClick={onClose}
      role="dialog"
      aria-modal="true"
      aria-label="Command palette"
    >
      <div className="fixed inset-0 bg-black/60 backdrop-blur-sm" />
      <motion.div
        initial={{ opacity: 0, scale: 0.96, y: -8 }}
        animate={{ opacity: 1, scale: 1, y: 0 }}
        exit={{ opacity: 0, scale: 0.96, y: -8 }}
        transition={{ duration: 0.12, ease: [0.16, 1, 0.3, 1] }}
        className="relative w-full max-w-lg glass overflow-hidden"
        onClick={e => e.stopPropagation()}
        onKeyDown={handleKeyDown}
      >
        <div className="flex items-center gap-3 px-4 py-3 border-b" style={{ borderColor: 'var(--color-border)' }}>
          <Command className="w-4 h-4" style={{ color: 'var(--color-ink-tertiary)' }} />
          <input
            ref={inputRef}
            value={query}
            onChange={e => setQuery(e.target.value)}
            placeholder="Search pages and actions..."
            className="flex-1 bg-transparent border-0 p-0 text-sm"
            style={{ color: 'var(--color-ink)' }}
            aria-label="Search commands"
          />
          <kbd className="text-[10px] px-1.5 py-0.5 rounded border" style={{ borderColor: 'var(--color-border)', color: 'var(--color-ink-tertiary)' }}>
            ESC
          </kbd>
        </div>
        <div ref={listRef} className="p-2 max-h-80 overflow-y-auto" role="listbox">
          {filtered.length === 0 && (
            <p className="text-sm px-3 py-6 text-center" style={{ color: 'var(--color-ink-tertiary)' }}>
              No results for "{query}"
            </p>
          )}
          {Object.entries(grouped).map(([section, items]) => (
            <div key={section}>
              <div className="px-3 py-1.5 text-micro" style={{ color: 'var(--color-ink-faint)' }}>
                {section}
              </div>
              {items.map((item) => {
                flatIndex++;
                const ItemIcon = item.icon;
                const isSelected = flatIndex === selectedIndex;
                return (
                  <Link
                    key={item.label}
                    to={item.path || '#'}
                    role="option"
                    aria-selected={isSelected}
                    onClick={() => {
                      if (item.action === 'theme') toggleTheme();
                      else if (item.path) navigate(item.path);
                      onClose();
                    }}
                    className="flex items-center gap-3 px-3 py-2.5 rounded-lg text-sm transition-colors"
                    style={{
                      backgroundColor: isSelected ? 'var(--color-primary-subtle)' : 'transparent',
                      color: isSelected ? 'var(--color-primary)' : 'var(--color-ink)',
                    }}
                  >
                    <ItemIcon className="w-4 h-4" style={{ color: isSelected ? 'var(--color-primary)' : 'var(--color-ink-tertiary)' }} />
                    <span className="flex-1">{item.label}</span>
                    {item.path && (
                      <kbd className="text-[10px] px-1.5 py-0.5 rounded border" style={{ borderColor: 'var(--color-border)', color: 'var(--color-ink-faint)' }}>
                        ↵
                      </kbd>
                    )}
                  </Link>
                );
              })}
            </div>
          ))}
        </div>
      </motion.div>
    </motion.div>
  );
}

// ── Sidebar Brand ────────────────────────────────────────────────────────────
function BrandMark() {
  return (
    <div className="flex items-center px-2 mb-6">
      <BrandLockup iconSize={32} tagline={false} />
    </div>
  );
}

// ── Navigation ───────────────────────────────────────────────────────────────
const NAV_ITEMS = [
  { path: '/dashboard', label: 'Dashboard', icon: LayoutDashboard, section: 'Overview' },
  { path: '/profiles/', label: 'Browse Profiles', icon: Users, section: 'Overview' },
  { path: '/biodata-maker', label: 'Biodata Maker', icon: FileText, section: 'Overview' },
  { path: '/favorites', label: 'Saved Profiles', icon: Bookmark, section: 'Overview' },
  { path: '/messages', label: 'Messages', icon: MessageCircle, section: 'Connect' },
  { path: '/drafts', label: 'Introductions', icon: HandHeart, section: 'Connect' },
  { path: '/matchmaker', label: 'Matchmaker', icon: HeartHandshake, section: 'Tools' },
  { path: '/blog', label: 'Guidance', icon: BookOpen, section: 'Learn' },
  { path: '/community', label: 'Community', icon: Users, section: 'Learn' },
  { path: '/settings', label: 'Settings', icon: Settings, section: 'Account' },
  { path: '/support', label: 'Support', icon: LifeBuoy, section: 'Account' },
];

// Elevated controls render for admins/moderators only — never for members.
const ADMIN_NAV_ITEMS = [
  { path: '/admin/dashboard', label: 'Admin Panel', icon: Shield, section: 'Admin' },
  { path: '/admin/queue', label: 'Moderation Queue', icon: ShieldAlert, section: 'Admin' },
  { path: '/admin/verify-accounts', label: 'Verify Accounts', icon: UserCheck, section: 'Admin' },
  { path: '/admin/members', label: 'Members', icon: Users, section: 'Admin' },
  { path: '/admin/leads', label: 'Guest Leads', icon: MailPlus, section: 'Admin' },
  { path: '/admin/support', label: 'Support Queue', icon: LifeBuoy, section: 'Admin' },
  { path: '/admin/verifications', label: 'Verifications', icon: BadgeCheck, section: 'Admin' },
  { path: '/admin/guardians', label: 'Guardians', icon: Users, section: 'Admin' },
  { path: '/admin/roles', label: 'Roles', icon: KeyRound, section: 'Admin' },
  { path: '/admin/audit', label: 'Audit Trail', icon: History, section: 'Admin' },
  { path: '/admin/events', label: 'User Logs', icon: ScrollText, section: 'Admin' },
  { path: '/admin/mail', label: 'Mail', icon: Mail, section: 'Admin' },
  { path: '/admin/settings', label: 'Site Settings', icon: Settings, section: 'Admin' },
  { path: '/admin/content', label: 'Content', icon: BookOpen, section: 'Admin' },
  { path: '/admin/analytics', label: 'Analytics', icon: BarChart3, section: 'Admin' },
];

function Nav({ isLoggedIn, isAdmin, isMatchmaker, pendingSubmissions, isActive, onNavigate, inAdmin }) {
  if (!isLoggedIn) return null;
  const location = useLocation();

  // Inside the admin console an admin sees the admin tree, not the member one.
  // Showing "Messages / Introductions / Browse Profiles" alongside moderation
  // controls made the console feel like a member site with an extra panel, and
  // gave an operator one stray click to leave the queue mid-review. One escape
  // hatch back to the member side is deliberate; a second nav is not.
  let items;
  if (isAdmin) {
    items = inAdmin
      ? [...ADMIN_NAV_ITEMS, { path: '/dashboard', label: 'Member dashboard', icon: LayoutDashboard, section: 'Admin', divider: true }]
      : [...NAV_ITEMS, ...ADMIN_NAV_ITEMS];
  } else if (isMatchmaker) {
    // Matchmakers get their own section, right after Overview. The generic
    // "Matchmaker" link under Tools is dropped here — the section replaces it.
    // "Introductions" under Connect stays: it deliberately appears in BOTH
    // places for matchmakers (Connect and the Matchmaker section), per Syed.
    const rest = NAV_ITEMS.filter((i) => i.path !== '/matchmaker');
    const overviewCount = rest.filter((i) => i.section === 'Overview').length;
    items = [
      ...rest.slice(0, overviewCount),
      ...getMatchmakerNavItems(pendingSubmissions),
      ...rest.slice(overviewCount),
    ];
  } else {
    items = NAV_ITEMS;
  }

  // Group by section
  const sections = {};
  items.forEach(item => {
    if (!sections[item.section]) sections[item.section] = [];
    sections[item.section].push(item);
  });

  return (
    <nav className="sidebar-nav">
      {Object.entries(sections).map(([section, sectionItems]) => (
        <div key={section}>
          <div className="sidebar-section">{section}</div>
          {sectionItems.map(item => {
            // Hash links (My submissions) are active only when the hash matches;
            // everything else uses the shared pathname check.
            const itemActive = item.hash
              ? location.pathname === (item.activePath || item.path) && location.hash === item.hash
              : isActive(item.activePath || item.path);
            return (
              <Link
                key={item.path}
                to={item.path}
                onClick={onNavigate}
                className={itemActive ? 'active' : ''}
                aria-current={itemActive ? 'page' : undefined}
                aria-label={item.badge > 0 ? `${item.label}, ${item.badge} pending review` : undefined}
              >
                <item.icon />
                <span>{item.label}</span>
                {item.badge > 0 && (
                  <span
                    aria-hidden="true"
                    style={{
                      marginLeft: 'auto', flexShrink: 0, minWidth: 20, height: 20,
                      padding: '0 6px', borderRadius: 999, display: 'inline-flex',
                      alignItems: 'center', justifyContent: 'center',
                      background: 'var(--color-primary-subtle)', color: 'var(--color-primary)',
                      fontSize: 11, fontWeight: 700, lineHeight: 1,
                    }}
                  >
                    {item.badge}
                  </span>
                )}
              </Link>
            );
          })}
        </div>
      ))}
    </nav>
  );
}

// Matchmaker workspace — shown to matchmaker-role users only. The badge is
// the count of submissions still under review (hidden when 0).
function getMatchmakerNavItems(pendingCount) {
  return [
    { path: '/matchmaker', label: 'Submit a profile', icon: HeartHandshake, section: 'Matchmaker' },
    { path: '/matchmaker#my-submissions', label: 'My submissions', icon: ListChecks, section: 'Matchmaker', hash: '#my-submissions', activePath: '/matchmaker', badge: pendingCount },
    { path: '/drafts', label: 'Introductions', icon: HandHeart, section: 'Matchmaker' },
  ];
}

// ── Main Layout ──────────────────────────────────────────────────────────────
// Floating assistant/feedback buttons stay off auth and onboarding
// gates, where they cover form actions and read as part of the gate.
const FAB_HIDDEN_PATHS = [/^\/auth\//, /^\/onboard\/?$/, /^\/verify-pending\/?$/, /^\/verify-email\/?$/, /^\/verify\//, /^\/messages\/?$/];
const hideFabs = (pathname) => FAB_HIDDEN_PATHS.some((re) => re.test(pathname));

export default function MainLayout({ children }) {
  const { isLoggedIn, isAdmin, user, logout } = useAuth();
  const display = useDisplaySettings();
  const location = useLocation();
  // /admin/login and /admin are public entry points, not the console itself.
  // Everything else under /admin swaps the sidebar to the admin tree.
  const inAdmin = location.pathname.startsWith('/admin')
    && location.pathname !== '/admin'
    && location.pathname !== '/admin/login';
  // Single source of truth: lib/theme.js (versioned key, shared with
  // LandingLayout and the Settings Appearance tab). No per-layout overrides —
  // a stored "dark" must actually render dark.
  const [dark, setDark] = useState(() => readIsDark());
  const [cmdOpen, setCmdOpen] = useState(false);
  const [mobileNavOpen, setMobileNavOpen] = useState(false);
  const mobilePanelRef = useRef(null);
  const mobileToggleRef = useRef(null);

  useEffect(() => {
    setMobileNavOpen(false);
  }, [location.pathname]);

  // Browse routes: globals.css lifts the AI assistant FAB clear of the
  // profile grid's bottom-right corner while this class is on <body>
  // (Syed's live audit, 2026-11-29).
  useEffect(() => {
    const onBrowse = location.pathname === '/profiles' || location.pathname.startsWith('/profiles/');
    document.body.classList.toggle('route-profiles', onBrowse);
    return () => document.body.classList.remove('route-profiles');
  }, [location.pathname]);

  // Mobile drawer a11y (2026-11-09, P0 batch — copied from LandingLayout):
  // Escape closes, Tab cycles inside the panel, the body cannot scroll
  // behind it, focus returns to the hamburger on close, and the floating
  // AI FAB + feedback button hide while the drawer is open (the FAB's
  // z-200 used to sit on top of the drawer).
  useEffect(() => {
    if (!mobileNavOpen) return;
    const previousOverflow = document.body.style.overflow;
    document.body.style.overflow = 'hidden';
    document.body.classList.add('nav-open');
    mobilePanelRef.current?.querySelector('button')?.focus();
    const handleKeyDown = (event) => {
      if (event.key === 'Escape') setMobileNavOpen(false);
      if (event.key !== 'Tab') return;
      const controls = mobilePanelRef.current?.querySelectorAll('a[href], button:not([disabled])');
      if (!controls?.length) return;
      const first = controls[0];
      const last = controls[controls.length - 1];
      if (event.shiftKey && document.activeElement === first) {
        event.preventDefault();
        last.focus();
      } else if (!event.shiftKey && document.activeElement === last) {
        event.preventDefault();
        first.focus();
      }
    };
    const desktop = window.matchMedia('(min-width: 1024px)');
    const closeOnDesktop = () => { if (desktop.matches) setMobileNavOpen(false); };
    desktop.addEventListener('change', closeOnDesktop);
    document.addEventListener('keydown', handleKeyDown);
    return () => {
      document.body.style.overflow = previousOverflow;
      document.body.classList.remove('nav-open');
      document.removeEventListener('keydown', handleKeyDown);
      desktop.removeEventListener('change', closeOnDesktop);
      mobileToggleRef.current?.focus();
    };
  }, [mobileNavOpen]);

  useEffect(() => {
    writeIsDark(dark);
    applyIsDark(dark);
  }, [dark]);

  const isActive = useCallback(
    (path) => {
      // Trailing-slash hard loads (/profiles/) must still highlight.
      const here = location.pathname.replace(/\/+$/, '') || '/';
      const target = String(path).replace(/\/+$/, '') || '/';
      return here === target || here.startsWith(target + '/');
    },
    [location.pathname]
  );

  // Matchmaker workspace: the sidebar gets a dedicated section for
  // matchmaker-role users, with a badge counting submissions still under
  // review. Refetched on navigation so the count stays accurate after a
  // submission; a failed fetch simply hides the badge — it must never
  // break the nav.
  const isMatchmaker = user?.role === 'matchmaker';
  const [pendingSubmissions, setPendingSubmissions] = useState(0);
  useEffect(() => {
    if (!isLoggedIn || !isMatchmaker) {
      setPendingSubmissions(0);
      return;
    }
    let cancelled = false;
    http.get('/api/matchmaker/mine')
      .then((r) => {
        if (cancelled) return;
        const list = Array.isArray(r?.submissions) ? r.submissions : [];
        setPendingSubmissions(list.filter((s) => s.status === 'pending').length);
      })
      .catch(() => { /* badge stays hidden */ });
    return () => { cancelled = true; };
  }, [isLoggedIn, isMatchmaker, location.pathname]);

  // Global ⌘K / Ctrl+K listener
  useEffect(() => {
    const handler = (e) => {
      if ((e.metaKey || e.ctrlKey) && e.key === 'k') {
        e.preventDefault();
        setCmdOpen(open => !open);
      }
    };
    window.addEventListener('keydown', handler);
    return () => window.removeEventListener('keydown', handler);
  }, []);

  return (
    <div className="app-shell">
      {/* Mobile sidebar overlay */}
      {/* mode="wait": rapid taps during the exit animation wait for it to
          finish instead of rendering exiting + entering drawers at once,
          which caused the hamburger button to visibly flicker ("trip"). */}
      <AnimatePresence mode="wait">
        {mobileNavOpen && (
          <>
            <motion.div
              initial={{ opacity: 0 }}
              animate={{ opacity: 1 }}
              exit={{ opacity: 0 }}
              transition={{ duration: 0.15 }}
              className="fixed inset-0 z-40 lg:hidden"
              style={{ backgroundColor: 'rgba(0,0,0,0.5)' }}
              onClick={() => setMobileNavOpen(false)}
            />
            <motion.aside
              ref={mobilePanelRef}
              role="dialog"
              aria-modal="true"
              aria-label="Navigation menu"
              initial={{ x: -280 }}
              animate={{ x: 0 }}
              exit={{ x: -280 }}
              transition={{ duration: 0.2, ease: [0.16, 1, 0.3, 1] }}
              className="fixed inset-y-0 left-0 z-50 w-[280px] p-4 lg:hidden flex flex-col overflow-hidden"
              style={{
                backgroundColor: 'var(--color-surface)',
                borderRight: '1px solid var(--color-border)',
                boxShadow: 'var(--shadow-lg)',
              }}
            >
              <div className="flex items-center justify-between pr-1">
                <BrandMark />
                <button className="mobile-menu-btn" onClick={() => setMobileNavOpen(false)} aria-label="Close menu">
                  <X className="w-5 h-5" />
                </button>
              </div>
              {/* Phase 6.2: the nav scrolls inside the drawer. It used to
                  render in the drawer's flex column with no overflow, so on
                  phone-height viewports the middle sections (Connect →
                  Messages) were pushed past the visible area and read as
                  hidden behind the drawer footer. */}
              <div className="flex-1 min-h-0 overflow-y-auto">
                <Nav isLoggedIn={isLoggedIn} isAdmin={isAdmin} isMatchmaker={isMatchmaker} pendingSubmissions={pendingSubmissions} isActive={isActive} onNavigate={() => setMobileNavOpen(false)} inAdmin={inAdmin} />
              </div>
              <div className="sidebar-footer">
                <button onClick={() => { setCmdOpen(true); setMobileNavOpen(false); }} className="sidebar-nav-btn">
                  <Search className="w-4 h-4" /> Search
                  <kbd className="sidebar-kbd">⌘K</kbd>
                </button>
              </div>
            </motion.aside>
          </>
        )}
      </AnimatePresence>

      {/* Desktop sidebar */}
      <aside className="app-sidebar">
        <BrandMark />
        <Nav isLoggedIn={isLoggedIn} isAdmin={isAdmin} isMatchmaker={isMatchmaker} pendingSubmissions={pendingSubmissions} isActive={isActive} inAdmin={inAdmin} />
        <div className="sidebar-footer">
          <div className="flex items-center gap-1.5">
            <button onClick={() => setCmdOpen(true)} className="sidebar-nav-btn flex-1 min-w-0">
              <Search className="w-4 h-4 flex-shrink-0" /> Search
              <kbd className="sidebar-kbd">⌘K</kbd>
            </button>
          </div>
          {isLoggedIn && user && (
            <div className="flex items-center gap-2.5 px-2 pt-2 mt-1 border-t" style={{ borderColor: 'var(--color-border)' }}>
              <div
                className="w-8 h-8 rounded-full flex items-center justify-center text-xs font-bold flex-shrink-0"
                style={{ background: 'var(--color-primary-subtle)', color: 'var(--color-primary)' }}
              >
                {(user.displayName || user.email || 'U')[0].toUpperCase()}
              </div>
              <div className="min-w-0 flex-1">
                <p className="text-xs font-semibold flex items-center gap-1.5" style={{ color: 'var(--color-ink)' }}>
                  {/* The name must be the truncating element: as a bare
                      flex child it refused to shrink and pushed the
                      ADMIN badge out of the sidebar (external audit,
                      2026-11-20). */}
                  <span className="truncate min-w-0">{user.displayName || user.email}</span>
                  {isAdmin && (
                    <span
                      className="flex-shrink-0 text-[9px] font-bold px-1.5 py-0.5 rounded-full"
                      style={{ background: 'var(--color-accent-subtle)', color: 'var(--color-accent)', letterSpacing: '0.04em' }}
                    >
                      ADMIN
                    </span>
                  )}
                </p>
                <p className="text-[10px] truncate" style={{ color: 'var(--color-ink-tertiary)' }}>{user.email}</p>
              </div>
              <button
                onClick={logout}
                aria-label="Log out"
                className="w-8 h-8 flex items-center justify-center rounded-lg transition-colors"
                style={{ color: 'var(--color-ink-tertiary)' }}
              >
                <LogOut className="w-4 h-4" />
              </button>
              <NotificationsMenu className="w-8 h-8 flex items-center justify-center rounded-lg transition-colors" />
            </div>
          )}
        </div>
      </aside>

      {/* Mobile top bar */}
      <div className="mobile-topbar">
        <button ref={mobileToggleRef} className="mobile-menu-btn" onClick={() => setMobileNavOpen(true)} aria-label="Open menu" aria-expanded={mobileNavOpen}>
          <Menu className="w-5 h-5" />
        </button>
        <BrandMark />
        <div className="ml-auto flex items-center gap-1">
          <NotificationsMenu className="mobile-menu-btn" />
          <button onClick={() => setCmdOpen(true)} className="mobile-menu-btn" aria-label="Search">
            <Search className="w-5 h-5" />
          </button>
        </div>
      </div>

      {/* Global verify banner (2026-11-15, Batch C): every member page
          except the ones with their own richer banner (Dashboard,
          Onboard), the verify flow itself, and admin screens. */}
      {isLoggedIn && user && user.emailVerified === false
        && display.verifyBanner
        && !inAdmin
        && location.pathname !== '/dashboard'
        && location.pathname !== '/onboard'
        && location.pathname !== '/messages'
        && location.pathname !== '/verify-pending' && (
        <VerifyEmailBanner />
      )}

      {/* Main content. The messages route gets a definite-height flex
          wrapper (.chat-route, globals.css): the chat shell must be exactly
          one screen — a min-height wrapper let the page outgrow the screen
          and the composer fell off the bottom (2026-12-18/19). */}
      <div className={location.pathname === '/messages' ? 'app-content app-content--chat' : 'app-content'}>
        <AnimatePresence mode="wait">
          <motion.div
            key={location.pathname}
            initial={{ opacity: 0, y: 6 }}
            animate={{ opacity: 1, y: 0 }}
            exit={{ opacity: 0, y: -6 }}
            transition={{ duration: 0.12, ease: [0.16, 1, 0.3, 1] }}
            className={location.pathname === '/messages' ? 'chat-route' : 'min-h-screen'}
          >
            {children}
          </motion.div>
        </AnimatePresence>
      </div>

      <AnimatePresence>
        <CommandPalette open={cmdOpen} onClose={() => setCmdOpen(false)} toggleTheme={() => setDark(d => !d)} isAdmin={isAdmin} />
      </AnimatePresence>

      {!hideFabs(location.pathname) && (
        <>
          {/* AI Assistant FAB + drawer — member pages get it too, not just landing */}
          <Suspense fallback={null}>
            <AIAssistant />
          </Suspense>

          {/* Feedback widget — bottom-left, clear of the AI assistant FAB */}
          <Suspense fallback={null}>
            <FeedbackWidget />
          </Suspense>
        </>
      )}
    </div>
  );
}

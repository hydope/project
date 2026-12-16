import { useEffect, useRef, useState } from 'react';
import { http } from '../lib/api/transport';
import { logEvent } from '../lib/eventLog';
import { signupAttribution } from '../lib/analytics';

// Social sign-in: Google + Facebook (Meta). Instagram sign-in is handled
// through the Facebook button — Meta consolidated Instagram login into
// Facebook Login, so there is no separate Instagram OAuth for websites.
//
// Setup (one-time, by the site owner):
//   Google:   Google Cloud Console → APIs & Services → Credentials → OAuth client ID
//             (Web application). Authorized origin: https://shiarishta.com
//             → put the client ID in the VITE_GOOGLE_CLIENT_ID env var.
//   Facebook: developers.facebook.com → create app → Facebook Login →
//             Valid OAuth redirect: https://shiarishta.com/auth/social-callback
//             → put the App ID in VITE_FACEBOOK_APP_ID.
//
// Flow notes (2026-11-16):
//   - Google uses the OFFICIAL rendered GIS button (renderButton). The
//     earlier custom button called accounts.id.prompt() (One Tap), which
//     browsers suppress silently — no popup, no error, a dead click for
//     real visitors (proven in the 2026-11-16 end-to-end test).
//   - No DOB form in front of the buttons. Sign-in completes first; a new
//     account lands on /auth/dob for the one mandatory 18+ step before
//     anything else unlocks (Syed's call). The server creates social
//     accounts with date_of_birth NULL + needsDob until that step is done.

const GOOGLE_CLIENT_ID = import.meta.env.VITE_GOOGLE_CLIENT_ID || '';
const FACEBOOK_APP_ID = import.meta.env.VITE_FACEBOOK_APP_ID || '';

function loadScript(src, id) {
  return new Promise((resolve, reject) => {
    if (document.getElementById(id)) return resolve();
    const s = document.createElement('script');
    s.id = id;
    s.src = src;
    s.async = true;
    s.defer = true;
    s.onload = resolve;
    s.onerror = reject;
    document.head.appendChild(s);
  });
}

export default function SocialLogin({ mode = 'signin', placement = 'bottom', onRegisterStart }) {
  const [error, setError] = useState('');
  const [busy, setBusy] = useState(false);
  // A configured provider whose SDK/button failed to load or render.
  // Failed providers are hidden (with a fallback message) instead of
  // leaving an empty slot and an orphan "or" divider on the form.
  const [googleFailed, setGoogleFailed] = useState(false);
  const [googleRendered, setGoogleRendered] = useState(false);
  const [fbFailed, setFbFailed] = useState(false);
  const googleBtnRef = useRef(null);
  const registerStartedRef = useRef(false);

  // Facebook is rendered only when an App ID is configured (and its SDK
  // actually loaded); Google likewise only with a client ID.
  const googleReady = !!GOOGLE_CLIENT_ID;
  const fbReady = !!FACEBOOK_APP_ID;

  // Funnel integrity (2026-12-14): register_start used to fire only from
  // the email form's first field touch, so social signups counted as
  // registrations with no start and the funnel ran over 100%. Fire the
  // same event for social signup initiation, once. Register passes its
  // own markStart as onRegisterStart so email-touch + social-click in
  // one visit still counts a single start; standalone use beacons
  // directly. Sign-in mode never fires it (no register_view there).
  const markRegisterStart = (provider) => {
    if (mode !== 'signup' || registerStartedRef.current) return;
    registerStartedRef.current = true;
    if (onRegisterStart) onRegisterStart(provider);
    else logEvent('onboarding', 'register_start', { form: 'register', provider });
  };

  const exchange = async (provider, token) => {
    // Backstop: every completed social signup passes through here, so a
    // start is always recorded before the account can exist.
    markRegisterStart(provider);
    setBusy(true);
    setError('');
    try {
      // NOTE: the api facade (lib/api/client) has no generic .post — this
      // call must go through the transport, like authService does. The
      // original code called api.post here; it never executed while the
      // One Tap button was dead, and threw "api.post is not a function"
      // the first time the fixed button actually returned a credential
      // (proven in the 2026-11-16 end-to-end test).
      const res = await http.post('/api/auth/social', { provider, token, ...signupAttribution() });
      // Store the session exactly like a normal login does.
      if (res.token) http.setToken(res.token);
      if (res.user) localStorage.setItem('session', JSON.stringify(res.user));
      // DOB gate (see RequireAuth): a needsDob member goes to /auth/dob
      // before any profile surface. Admins are exempt on ordinary
      // routes, but a NEW account's next step is profile setup — and
      // setup refuses every save without a DOB, admins included
      // (2026-12-16) — so a new needsDob account always lands here.
      if (res.user?.needsDob && (res.user?.isAdmin !== true || res.isNew)) {
        window.location.href = '/auth/dob';
      } else {
        window.location.href = res.isNew ? '/onboard' : '/dashboard';
      }
    } catch (e) {
      setError(e.message || 'Social sign-in failed. Please try again.');
    } finally {
      setBusy(false);
    }
  };

  // Google: load GIS, initialize once, render the official button. The
  // credential callback fires only after the visitor picks an account in
  // Google's own chooser — the account is created at exchange time, so
  // nothing exists before that click.
  useEffect(() => {
    if (!googleReady || !googleBtnRef.current) return;
    let cancelled = false;
    let renderCheck = null;
    const failGoogle = (err) => {
      if (cancelled) return;
      // Never swallow this: a silently missing Google button reads as a
      // broken form. Log it and tell the visitor to use email instead.
      console.error('Google sign-in unavailable:', err);
      setGoogleFailed(true);
      setError('Google sign-in isn’t available right now. Please use email or another sign-in option instead.');
    };
    loadScript('https://accounts.google.com/gsi/client', 'google-gsi')
      .then(() => {
        if (cancelled || !googleBtnRef.current) return;
        if (!window.google?.accounts?.id) {
          failGoogle(new Error('Google Identity Services did not initialise'));
          return;
        }
        window.google.accounts.id.initialize({
          client_id: GOOGLE_CLIENT_ID,
          callback: (resp) => {
            // The official button is a cross-origin iframe, so its click
            // is not observable here; the credential callback is the
            // earliest reliable signup-initiation signal.
            if (resp?.credential) {
              markRegisterStart('google');
              exchange('google', resp.credential);
            } else setError('Google sign-in was cancelled.');
          },
        });
        window.google.accounts.id.renderButton(googleBtnRef.current, {
          theme: 'outline',
          size: 'large',
          text: mode === 'signup' ? 'signup_with' : 'continue_with',
          shape: 'rectangular',
          // At the top of the auth forms the button spans the form's
          // full width like the submit button does (Syed's live audit,
          // 2026-11-29); below the form it keeps its compact width.
          width: placement === 'top'
            ? Math.min(400, Math.max(240, googleBtnRef.current.clientWidth || 320))
            : 320,
        });
        if (googleBtnRef.current.childElementCount > 0) {
          setGoogleRendered(true);
        } else {
          // renderButton normally populates the container synchronously;
          // give it a grace period, then treat an empty slot as failure
          // rather than leaving a blank gap above the divider.
          renderCheck = setTimeout(() => {
            if (cancelled) return;
            if (googleBtnRef.current?.childElementCount > 0) setGoogleRendered(true);
            else failGoogle(new Error('Google button did not render'));
          }, 1500);
        }
      })
      .catch(failGoogle);
    return () => { cancelled = true; if (renderCheck) clearTimeout(renderCheck); };
    // exchange/markRegisterStart are stable enough for this one-shot
    // render; mode changes remount the component on the auth pages.
  }, [googleReady, mode]);

  useEffect(() => {
    if (!fbReady) return;
    let cancelled = false;
    loadScript('https://connect.facebook.net/en_US/sdk.js', 'facebook-jssdk')
      .then(() => {
        if (cancelled) return;
        if (!window.FB) throw new Error('Facebook SDK did not initialise');
        window.fbAsyncInit = window.fbAsyncInit || function () {};
        window.FB.init({ appId: FACEBOOK_APP_ID, cookie: true, xfbml: false, version: 'v21.0' });
      })
      .catch((err) => {
        if (cancelled) return;
        console.error('Facebook sign-in unavailable:', err);
        setFbFailed(true);
        setError('Facebook sign-in isn’t available right now. Please use email or another sign-in option instead.');
      });
    return () => { cancelled = true; };
  }, [fbReady]);

  const signInWithFacebook = () => {
    markRegisterStart('facebook');
    if (!window.FB) {
      setError('Facebook sign-in is still loading. Please wait a moment and try again.');
      return;
    }
    window.FB.login((resp) => {
      if (resp?.authResponse?.accessToken) {
        exchange('facebook', resp.authResponse.accessToken);
      } else {
        setError('Facebook sign-in was cancelled.');
      }
    }, { scope: 'public_profile,email' });
  };

  if (!googleReady && !fbReady) return null;

  const label = mode === 'signup' ? 'Sign up' : 'Continue';
  const top = placement === 'top';
  const showGoogle = googleReady && !googleFailed;
  const showFacebook = fbReady && !fbFailed;
  // The "or" divider separates social from the email form, so it only
  // renders when a social button is actually on screen: Google counts
  // once its button has rendered (not while the slot is still empty or
  // after it failed), Facebook while configured and not failed.
  const showDivider = (showGoogle && googleRendered) || showFacebook;
  const divider = (
    <div className="flex items-center gap-3">
      <div className="flex-1 h-px" style={{ background: 'var(--color-border)' }} />
      <span className="text-xs" style={{ color: 'var(--color-ink-faint)' }}>or</span>
      <div className="flex-1 h-px" style={{ background: 'var(--color-border)' }} />
    </div>
  );

  return (
    <div className="space-y-3">
      {!top && showDivider && divider}

      {showGoogle && (
        <div className={top ? 'w-full' : 'flex justify-center'} aria-busy={busy}>
          <div ref={googleBtnRef} style={top ? { width: '100%' } : undefined} />
        </div>
      )}

      {showFacebook && (
        <button
          type="button"
          onClick={signInWithFacebook}
          disabled={busy}
          className="btn w-full flex items-center justify-center gap-3"
          style={{ background: '#1877F2', color: '#fff', border: '1px solid #1877F2' }}
        >
          <svg className="w-5 h-5" viewBox="0 0 24 24" fill="currentColor" aria-hidden="true">
            <path d="M24 12.07C24 5.4 18.63 0 12 0S0 5.4 0 12.07C0 18.1 4.39 23.09 10.13 24v-8.44H7.08v-3.49h3.04V9.41c0-3.02 1.8-4.7 4.54-4.7 1.31 0 2.68.24 2.68.24v2.97h-1.5c-1.5 0-1.96.93-1.96 1.89v2.26h3.32l-.53 3.49h-2.8V24C19.62 23.1 24 18.1 24 12.07z" />
          </svg>
          {label} with Facebook
        </button>
      )}

      {error && (
        <p role="alert" className="text-sm text-center" style={{ color: 'var(--color-danger)' }}>{error}</p>
      )}

      {showFacebook && (
        <p className="text-[11px] text-center" style={{ color: 'var(--color-ink-faint)' }}>
          Facebook login also works with your Instagram-linked Meta account.
        </p>
      )}

      {top && showDivider && divider}
    </div>
  );
}

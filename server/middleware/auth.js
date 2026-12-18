import jwt from 'jsonwebtoken';

// ARCHIVED SERVER — DO NOT RUN (see server/README.md). The JWT secret has
// NO fallback: it used to default to the repo-published literal
// 'dev-only-secret-change-me', which let anyone holding this repo mint an
// admin token against any non-production instance of this server. The
// fallback was deleted in Phase 7.2 (2026-12-17); an unset JWT_SECRET is
// now a hard fail at import time, here and in every route that verifies
// tokens (they all import JWT_SECRET from this module).
export const JWT_SECRET = process.env.JWT_SECRET;
if (!JWT_SECRET) {
  throw new Error('JWT_SECRET is not set — refusing to run without one (no fallback secret exists).');
}
const SECRET = JWT_SECRET;
const TTL = process.env.JWT_TTL || '7d';

export function signSession(user) {
  return jwt.sign(
    { uid: user.id, email: user.email, displayName: user.display_name, isAdmin: user.is_admin },
    SECRET,
    { expiresIn: TTL },
  );
}

export function authRequired(req, res, next) {
  const header = req.headers.authorization || '';
  const token = header.startsWith('Bearer ') ? header.slice(7) : null;
  if (!token) return res.status(401).json({ error: 'Authentication required' });
  try {
    req.user = jwt.verify(token, SECRET);
    next();
  } catch {
    return res.status(401).json({ error: 'Session expired. Please log in again.' });
  }
}

export function adminRequired(req, res, next) {
  if (!req.user?.isAdmin) return res.status(403).json({ error: 'Admin access required' });
  next();
}

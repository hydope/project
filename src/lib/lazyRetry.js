// lazyRetry — React.lazy with import retries and a self-heal last resort.
//
// Why this exists (2026-12-18): a route chunk import used to get exactly
// ONE attempt. Any single failure — a weak-signal drop on a phone, an
// edge cache serving the HTML fallback for a chunk URL, a deploy landing
// mid-navigation — threw straight into the error boundary's dead-end
// "Something went wrong loading this page" screen, and members hit it
// again and again (Syed, 2026-12-18: two screenshots in two minutes,
// homepage and /profiles). The chunk self-heal existed, but the boundary
// only reached it after the single attempt had already failed, and its
// 30-second guard then refused further heals while the member kept
// tapping into the same screen.
//
// The ladder now: retry the import itself up to 3 times with backoff
// (a transient network drop almost always succeeds on the next attempt),
// then hand the final error to the chunk self-heal (one guarded,
// cache-busting hard reload — the cure for a stale or poisoned bundle),
// and only if the heal declines (not a chunk error, or a heal already
// happened inside its window) let the error reach the boundary.
import { lazy } from 'react';
import { healChunkLoadError } from './chunkHeal';

const ATTEMPTS = 3;

function backoff(attempt) {
  return new Promise((resolve) => {
    setTimeout(resolve, 400 * (attempt + 1));
  });
}

export function lazyRetry(factory) {
  return lazy(async () => {
    let lastError;
    for (let attempt = 0; attempt < ATTEMPTS; attempt += 1) {
      try {
        return await factory();
      } catch (error) {
        lastError = error;
        if (attempt < ATTEMPTS - 1) await backoff(attempt);
      }
    }
    // If this is a stale/poisoned-bundle failure, healChunkLoadError
    // starts the hard reload and the throw below never surfaces — the
    // page is already navigating away. If it declines, the boundary
    // shows its screen as before.
    healChunkLoadError(lastError);
    throw lastError;
  });
}

export default lazyRetry;

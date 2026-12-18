#!/usr/bin/env node
// ─── Localhost API-base guard (Phase 7.2, 2026-12-17) ─────────────────────
// Fails the build if the emitted bundle contains 127.0.0.1 anywhere.
//
// Why: src/lib/api/transport.js falls back to http://127.0.0.1:8888 when
// VITE_API_URL is unset at build time. A bundle built that way looks like
// a successful deploy but every API call goes to the visitor's own
// machine (frontend audit D7 — a localhost dist/ was once checked in
// exactly like this). When VITE_API_URL IS set (deploy.yml and ci.yml
// both set it), the fallback is constant-folded out and the string never
// reaches the bundle, so a plain scan is a reliable tripwire: any hit
// means the build ran without a real API base.
//
// Run after `vite build`: node scripts/check-no-localhost-api.mjs
import { readdirSync, statSync, readFileSync } from 'fs';
import { join } from 'path';

const DIST = new URL('../dist/assets/', import.meta.url).pathname;

function* walk(dir) {
  for (const entry of readdirSync(dir)) {
    const path = join(dir, entry);
    if (statSync(path).isDirectory()) yield* walk(path);
    else yield { file: entry, path };
  }
}

const hits = [];
for (const { file, path } of walk(DIST)) {
  if (!file.endsWith('.js')) continue;
  if (readFileSync(path, 'utf8').includes('127.0.0.1')) hits.push(file);
}

if (hits.length) {
  console.error('❌ LOCALHOST API BASE IN BUNDLE: ' + hits.join(', '));
  console.error('   The bundle was built without VITE_API_URL, so the API base fell back to http://127.0.0.1:8888 (src/lib/api/transport.js). Rebuild with VITE_API_URL set to the production origin.');
  process.exit(1);
}
console.log('✅ No 127.0.0.1 in the emitted bundle — API base is not localhost.');

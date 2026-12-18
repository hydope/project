# ARCHIVED — DO NOT RUN

This is the **legacy Node/Express API** for ShiaRishta. It is **not deployed**
and has not served production traffic since the PHP API (`php-api/`) replaced
it. Deploy mirrors only `dist/` and `php-api/`; nothing in the pipeline
references this directory.

It is kept in the repo **only** as a historical contract reference (route
shapes and payload shapes from the original port). Do not start it, do not
point a client at it, and do not copy its auth code into anything new:

- Its send paths predate the PHP API's gates (no verify-email check on
  message send, no mutual-interest re-check after an unmatch).
- `middleware/auth.js` trusts the `isAdmin` JWT claim without a DB re-check.
- As of Phase 7.2 (2026-12-17) it also refuses to boot without an explicit
  `JWT_SECRET`: the old repo-published fallback secret
  (`'dev-only-secret-change-me'`) was deleted from every sign/verify site.

The `server` script was removed from `package.json` in the same pass so the
next person who finds this directory doesn't start it by accident.

**The live API is `php-api/`.** Anything you need from here should be
re-implemented there, not revived here.

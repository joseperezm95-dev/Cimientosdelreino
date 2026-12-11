# Security Review

## Summary

- No high-confidence exploitable vulnerabilities were identified in `src/app.html` or `src/seed.js`.
- User-controlled values are largely escaped before HTML rendering.
- Server-side REST routes use WordPress nonce and role/campaign ownership checks.
- One medium-severity campaign authorization issue was identified in `cimientos-del-reino.php`.
- One defense-in-depth issue remains in the Content Security Policy.

## Findings

| # | Severity | File | Lines | Vulnerability | Confidence |
|---|----------|------|-------|---------------|------------|
| 1 | ⚪ LOW | cimientos-del-reino.php; src/app.html | PHP 476; HTML 302, 318-1230 | CSP uses `script-src 'unsafe-inline'`, which weakly mitigates script injection and allows inline scripts without nonce or hash validation. | 8/10 |
| 2 | 🟡 MEDIUM | cimientos-del-reino.php | 133-138, 223-232, 273-275 | Broken campaign assignment fallback: deleting a campaign without cleaning affected users' `cdr_camps` metadata can assign those users to the default campaign and expose shared items. | 8/10 |

## Recommendations

1. Move inline scripts out of `app.html` into `app.js` and remove `script-src 'unsafe-inline'` from the CSP.
2. Prefer a strict CSP with per-response nonce or script hashes for the small bootstrap script, if an inline bootstrap script is unavoidable.
3. Keep server-side authorization as the final security boundary: continue validating ownership, campaigns, and DM permissions in WordPress REST callbacks.
4. When deleting a campaign, remove that campaign ID from every player's `cdr_camps` metadata.
5. Restrict the default-campaign fallback in `cdr_user_camps()` so it only applies to users who have never had an explicit campaign assignment.
6. Before reading campaign-scoped items, verify the player's current assignment directly against the active campaign collection and never fall back to the default campaign for stale assignments.

## Positive observations

- HTML output uses an `esc()` helper before placing user-controlled values in template HTML.
- Markdown rendering escapes input before adding generated formatting tags.
- REST mutations use WordPress REST nonce validation and permission callbacks.
- OAuth uses a state token and a matching HTTP-only cookie.
- Logout and access-sensitive PHP output use WordPress escaping and nonce helpers.

# Security Review

## Summary

- No high-confidence exploitable vulnerabilities were identified in `src/app.html`.
- User-controlled values are largely escaped before HTML rendering.
- Server-side REST routes use WordPress nonce and role/campaign ownership checks.
- One defense-in-depth issue remains in the Content Security Policy.

## Findings

| # | Severity | File | Lines | Vulnerability | Confidence |
|---|----------|------|-------|---------------|------------|
| 1 | ⚪ LOW | cimientos-del-reino.php; src/app.html | PHP 476; HTML 302, 318-1230 | CSP uses `script-src 'unsafe-inline'`, which weakly mitigates script injection and allows inline scripts without nonce or hash validation. | 8/10 |

## Recommendations

1. Move inline scripts out of `app.html` into `app.js` and remove `script-src 'unsafe-inline'` from the CSP.
2. Prefer a strict CSP with per-response nonce or script hashes for the small bootstrap script, if an inline bootstrap script is unavoidable.
3. Keep server-side authorization as the final security boundary: continue validating ownership, campaigns, and DM permissions in WordPress REST callbacks.

## Positive observations

- HTML output uses an `esc()` helper before placing user-controlled values in template HTML.
- Markdown rendering escapes input before adding generated formatting tags.
- REST mutations use WordPress REST nonce validation and permission callbacks.
- OAuth uses a state token and a matching HTTP-only cookie.
- Logout and access-sensitive PHP output use WordPress escaping and nonce helpers.

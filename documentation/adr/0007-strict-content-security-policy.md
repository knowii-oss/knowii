# 0007. Strict Content Security Policy

- Status: Accepted
- Date: 2026-11-09
- Issue: #1183
- Pull request: #1171, #1190

## Context

Members will write posts, comments and messages and upload images. If HTML ever slips through, the Content Security Policy is the last line of defense. The old policy allowed `'unsafe-inline'` styles and whole schemes (`https:`).

## Decision

1. Scripts: per-request nonce and `'strict-dynamic'`. Third-party scripts are added by our own code.
2. Styles: `'self'` and the per-request nonce. No `'unsafe-inline'`. (Until #1341 the policy also allowed Google Fonts; Knowii now serves its font itself, so no visitor address goes to a font service.) Styles set through the CSSOM (React `style` props) are allowed by browsers; `<style>` elements need the nonce from `<meta property="csp-nonce">`.
3. No directive accepts a whole scheme (`http:`, `https:`, `ws:`, `wss:`) or `*`. Every origin is listed in `config/secure-headers.php`, from configuration values (Reverb, uploads host, `CSP_*_SRC`).
4. A feature test fails when a directive accepts a whole scheme.
5. The policy names where a form may send its data (2026-12-18): `form-action 'self'`, plus the origin of the OpenID Connect provider when the instance has one (`OIDC_ISSUER`): a browser applies `form-action` to the redirects after a form too. `form-action` has no fallback to `default-src`, so it is always written. `object-src 'none'` (no page uses plugin content) and `base-uri 'none'` (no page has a `<base>` element). `ContentSecurityPolicyTest` checks the three on a page, on an error page and on the API documentation.
6. `img-src` keeps `data:` for one own image: the QR code of the setup of the second factor, which the page builds. A text of a member never shows a `data:` image ([ADR 0013](0013-markdown-rendered-on-the-server.md), point 6). `blob:` is for the previews of the images that the editor uploads.

## Consequences

1. Embeds that inject inline styles cannot be used (the EmailOctopus form was replaced by our own form).
2. A new external origin (video host, storage bucket) is a configuration value and a reviewed change.
3. Each screen is checked in the browser for CSP violations.

## Alternatives considered

1. `'unsafe-inline'` for styles: weakens the policy against injected HTML.
2. Hashes for each inline style: brittle with a build tool.

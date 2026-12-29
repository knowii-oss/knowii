<?php

use App\Support\ContentSecurityPolicySources as Sources;
use App\Support\VideoEmbed;

/*
 * Origins that the Content Security Policy allows next to 'self'. The policy never accepts a whole scheme
 * (`http:`, `https:`, `ws:`, `wss:`): each origin is listed, and comes from the environment so that acceptance,
 * production and self-hosted instances set their own (#1183).
 */
$cspReverb = Sources::reverbOrigin(env('REVERB_HOST'), env('REVERB_PORT'), env('REVERB_SCHEME'));
// Vite dev server (local environment only): styles, fonts and images in hot mode, and the HMR WebSocket
$cspViteDevServer = Sources::viteDevServerOrigins(env('APP_ENV'), env('VITE_DEV_SERVER_URL'), env('VITE_PORT'));
// One more origin for images. The images of the instance are on the instance itself (/files/..., ADR 0098)
$cspStorage = Sources::origin(env('UPLOADS_PUBLIC_URL'));
// Plausible through a proxy (#1316): only when both values are set, like the prop of the page view (App\Support\Analytics).
// The pages post their page views to the proxy and load no script of it (ADR 0064)
$cspAnalytics = filled(env('PLAUSIBLE_DOMAIN')) ? Sources::origin(env('PLAUSIBLE_PROXY_URL')) : null;
// The OpenID Connect provider of the instance (#1385), when it has one: the browser follows the redirect of a form to it
$cspSignInProvider = Sources::origin(env('OIDC_ISSUER'));
// The media server of the live rooms (#1933), when the instance has one: the page of a room connects to it
$cspRooms = Sources::roomsOrigins(env('ROOMS_URL'));

return [

    /*
     * Server
     *
     * Reference: https://developer.mozilla.org/en-US/docs/Web/HTTP/Headers/Server
     *
     * Note: when server is empty string, it will not add to response header
     */

    'server' => '',

    /*
     * X-Content-Type-Options
     *
     * Reference: https://developer.mozilla.org/en-US/docs/Web/HTTP/Headers/X-Content-Type-Options
     *
     * Available Value: 'nosniff'
     */

    'x-content-type-options' => 'nosniff',

    /*
     * X-DNS-Prefetch-Control
     *
     * Reference: https://developer.mozilla.org/en-US/docs/Web/HTTP/Headers/X-DNS-Prefetch-Control
     *
     * Available Value: 'on', 'off'
     *
     * Note: when value is empty string, it will not add to response header
     */

    'x-dns-prefetch-control' => '',

    /*
     * X-Download-Options
     *
     * Reference: https://msdn.microsoft.com/en-us/library/jj542450(v=vs.85).aspx
     *
     * Available Value: 'noopen'
     */

    'x-download-options' => 'noopen',

    /*
     * X-Frame-Options
     *
     * Reference: https://developer.mozilla.org/en-US/docs/Web/HTTP/Headers/X-Frame-Options
     *
     * Available Value: 'deny', 'sameorigin', 'allow-from <uri>'
     */

    'x-frame-options' => 'sameorigin',

    /*
     * X-Permitted-Cross-Domain-Policies
     *
     * Reference: https://www.adobe.com/devnet/adobe-media-server/articles/cross-domain-xml-for-streaming.html
     *
     * Available Value: 'all', 'none', 'master-only', 'by-content-type', 'by-ftp-filename'
     */

    'x-permitted-cross-domain-policies' => 'none',

    /*
     * X-Powered-By
     *
     * Note: it will not add to response header if the value is empty string.
     *
     * Also, verify that expose_php is turned Off in php.ini.
     * Otherwise the header will still be included in the response.
     *
     * Reference: https://github.com/bepsvpt/secure-headers/issues/58#issuecomment-782332442
     */

    'x-powered-by' => '',

    /*
     * X-XSS-Protection
     *
     * Reference: https://developer.mozilla.org/en-US/docs/Web/HTTP/Headers/X-XSS-Protection
     *
     * Available Value: '1', '0', '1; mode=block'
     *
     * Disabled: https://cheatsheetseries.owasp.org/cheatsheets/HTTP_Headers_Cheat_Sheet.html#x-xss-protection
     */

    'x-xss-protection' => '',

    /*
     * Referrer-Policy
     *
     * Reference: https://developer.mozilla.org/en-US/docs/Web/HTTP/Headers/Referrer-Policy
     *
     * Available Value: 'no-referrer', 'no-referrer-when-downgrade', 'origin', 'origin-when-cross-origin',
     *                  'same-origin', 'strict-origin', 'strict-origin-when-cross-origin', 'unsafe-url'
     */

    // WARNING: Setting this to 'no-referrer' breaks Laravel redirects after validation errors
    // Reference: https://www.sentinelstand.com/article/laravel-redirects-break-when-using-origin-referrer-policy
    'referrer-policy' => 'origin-when-cross-origin',

    /*
     * Cross-Origin-Embedder-Policy
     *
     * Reference: https://developer.mozilla.org/en-US/docs/Web/HTTP/Headers/Cross-Origin-Embedder-Policy
     *
     * Available Value: 'unsafe-none', 'require-corp', 'credentialless'
     */
    'cross-origin-embedder-policy' => 'unsafe-none',

    /*
     * Cross-Origin-Opener-Policy
     *
     * Reference: https://developer.mozilla.org/en-US/docs/Web/HTTP/Headers/Cross-Origin-Opener-Policy
     *
     * Available Value: 'unsafe-none', 'same-origin-allow-popups', 'same-origin'
     */
    'cross-origin-opener-policy' => 'unsafe-none',

    /*
     * Cross-Origin-Resource-Policy
     *
     * Reference: https://developer.mozilla.org/en-US/docs/Web/HTTP/Headers/Cross-Origin-Resource-Policy
     *
     * Available Value: 'same-site', 'same-origin', 'cross-origin'
     */
    'cross-origin-resource-policy' => 'cross-origin',

    /*
     * Clear-Site-Data
     *
     * Reference: https://developer.mozilla.org/en-US/docs/Web/HTTP/Headers/Clear-Site-Data
     */

    'clear-site-data' => [
        'enable' => false,
        'all' => false,
        'cache' => true,
        'clientHints' => true,
        'cookies' => true,
        'storage' => true,
        'executionContexts' => true,
    ],

    /*
     * HTTP Strict Transport Security
     *
     * Reference: https://developer.mozilla.org/en-US/docs/Web/Security/HTTP_strict_transport_security
     *
     * Please ensure your website had set up ssl/tls before enable hsts.
     */

    'hsts' => [
        'enable' => true,
        'max-age' => 31536000,
        'include-sub-domains' => true,
        'preload' => true,
    ],

    /*
     * Reporting Endpoints
     *
     * Reference: https://developer.mozilla.org/en-US/docs/Web/HTTP/Headers/Reporting-Endpoints
     *
     * Note: The array key is the endpoint name, and the value is the URL.
     */

    'reporting' => [
        // 'csp' => 'https://example.com/csp-reports',
        // 'nel' => 'https://example.com/nel-reports',
    ],

    /*
     * Network Error Logging
     *
     * Reference: https://developer.mozilla.org/en-US/docs/Web/HTTP/Network_Error_Logging
     */

    'nel' => [
        'enable' => false,

        // The name of reporting API, not the endpoint URL.
        'report-to' => '',

        'max-age' => 86400,

        'include-subdomains' => false,

        'success-fraction' => 0.0,

        'failure-fraction' => 1.0,
    ],

    /*
     * Expect-CT
     *
     * Reference: https://developer.mozilla.org/en-US/docs/Web/HTTP/Headers/Expect-CT
     */

    'expect-ct' => [
        'enable' => false,
        'max-age' => 2147483648,
        'enforce' => false,
        // report uri must be absolute-URI
        'report-uri' => null,
    ],

    /*
     * Permissions Policy
     *
     * Reference: https://w3c.github.io/webappsec-permissions-policy/
     *
     * Note: Knowii intentionally locks down every feature (=()) by default and
     * only allows `self` for the handful of features the app actually needs.
     * New features introduced by the package default to locked-down (self => false).
     */

    'permissions-policy' => [
        'enable' => true,

        'accelerometer' => [
            'none' => false,
            '*' => false,
            'self' => false,
            'origins' => [],
        ],

        'ambient-light-sensor' => [
            'none' => false,
            '*' => false,
            'self' => false,
            'origins' => [],
        ],

        'attribution-reporting' => [
            'none' => false,
            '*' => false,
            'self' => false,
            'origins' => [],
        ],

        'autoplay' => [
            'none' => false,
            '*' => false,
            'self' => true,
            // The video players of course lessons need it in their frame (#1188)
            'origins' => VideoEmbed::PLAYER_HOSTS,
        ],

        'bluetooth' => [
            'none' => false,
            '*' => false,
            'self' => false,
            'origins' => [],
        ],

        'browsing-topics' => [
            'none' => false,
            '*' => false,
            'self' => false,
            'origins' => [],
        ],

        'camera' => [
            'none' => false,
            '*' => false,
            'self' => true,
            'origins' => [],
        ],

        'compute-pressure' => [
            'none' => false,
            '*' => false,
            'self' => false,
            'origins' => [],
        ],

        'cross-origin-isolated' => [
            'none' => false,
            '*' => false,
            'self' => false,
            'origins' => [],
        ],

        // A shared screen in a live room (#1934)
        'display-capture' => [
            'none' => false,
            '*' => false,
            'self' => $cspRooms !== [],
            'origins' => [],
        ],

        'document-domain' => [
            'none' => false,
            '*' => false,
            'self' => false,
            'origins' => [],
        ],

        'encrypted-media' => [
            'none' => false,
            '*' => false,
            'self' => false,
            // The video players of course lessons need it in their frame (#1188)
            'origins' => VideoEmbed::PLAYER_HOSTS,
        ],

        'fullscreen' => [
            'none' => false,
            '*' => false,
            'self' => true,
            // The video players of course lessons need it in their frame (#1188)
            'origins' => VideoEmbed::PLAYER_HOSTS,
        ],

        'gamepad' => [
            'none' => false,
            '*' => false,
            'self' => false,
            'origins' => [],
        ],

        'geolocation' => [
            'none' => false,
            '*' => false,
            'self' => false,
            'origins' => [],
        ],

        'gyroscope' => [
            'none' => false,
            '*' => false,
            'self' => false,
            'origins' => [],
        ],

        'hid' => [
            'none' => false,
            '*' => false,
            'self' => false,
            'origins' => [],
        ],

        'identity-credentials-get' => [
            'none' => false,
            '*' => false,
            'self' => false,
            'origins' => [],
        ],

        'idle-detection' => [
            'none' => false,
            '*' => false,
            'self' => false,
            'origins' => [],
        ],

        'local-fonts' => [
            'none' => false,
            '*' => false,
            'self' => false,
            'origins' => [],
        ],

        'magnetometer' => [
            'none' => false,
            '*' => false,
            'self' => false,
            'origins' => [],
        ],

        'microphone' => [
            'none' => false,
            '*' => false,
            'self' => true,
            'origins' => [],
        ],

        'midi' => [
            'none' => false,
            '*' => false,
            'self' => false,
            'origins' => [],
        ],

        'otp-credentials' => [
            'none' => false,
            '*' => false,
            'self' => false,
            'origins' => [],
        ],

        'payment' => [
            'none' => false,
            '*' => false,
            'self' => true,
            'origins' => [],
        ],

        'picture-in-picture' => [
            'none' => false,
            '*' => false,
            'self' => true,
            // The video players of course lessons need it in their frame (#1188)
            'origins' => VideoEmbed::PLAYER_HOSTS,
        ],

        'publickey-credentials-create' => [
            'none' => false,
            '*' => false,
            'self' => false,
            'origins' => [],
        ],

        'publickey-credentials-get' => [
            'none' => false,
            '*' => false,
            'self' => false,
            'origins' => [],
        ],

        // The screen of a phone stays on in a live room (#1933)
        'screen-wake-lock' => [
            'none' => false,
            '*' => false,
            'self' => $cspRooms !== [],
            'origins' => [],
        ],

        'serial' => [
            'none' => false,
            '*' => false,
            'self' => false,
            'origins' => [],
        ],

        'speaker-selection' => [
            'none' => false,
            '*' => false,
            'self' => false,
            'origins' => [],
        ],

        'storage-access' => [
            'none' => false,
            '*' => false,
            'self' => false,
            'origins' => [],
        ],

        'usb' => [
            'none' => false,
            '*' => false,
            'self' => false,
            'origins' => [],
        ],

        'web-share' => [
            'none' => false,
            '*' => false,
            'self' => true,
            'origins' => [],
        ],

        'window-management' => [
            'none' => false,
            '*' => false,
            'self' => false,
            'origins' => [],
        ],

        'xr-spatial-tracking' => [
            'none' => false,
            '*' => false,
            'self' => false,
            'origins' => [],
        ],
    ],

    /*
     * Content Security Policy
     *
     * Reference: https://developer.mozilla.org/en-US/docs/Web/HTTP/CSP
     */

    'csp' => [
        'enable' => true,

        // https://developer.mozilla.org/en-US/docs/Web/HTTP/Headers/Content-Security-Policy-Report-Only
        'report-only' => false,

        // https://developer.mozilla.org/en-US/docs/Web/HTTP/Headers/Content-Security-Policy/report-to
        'report-to' => '',

        // https://developer.mozilla.org/en-US/docs/Web/HTTP/Headers/Content-Security-Policy/report-uri
        'report-uri' => [
            // uri
        ],

        // https://developer.mozilla.org/en-US/docs/Web/HTTP/Headers/Content-Security-Policy/block-all-mixed-content
        'block-all-mixed-content' => false,

        // https://developer.mozilla.org/en-US/docs/Web/HTTP/Headers/Content-Security-Policy/upgrade-insecure-requests
        'upgrade-insecure-requests' => false,

        // https://developer.mozilla.org/en-US/docs/Web/HTTP/Headers/Content-Security-Policy/base-uri
        // No page has a <base> element: no address of the page can be read against another base (ADR 0007)
        'base-uri' => [
            'none' => true,
        ],

        // https://developer.mozilla.org/en-US/docs/Web/HTTP/Headers/Content-Security-Policy/child-src
        'child-src' => [
            'self' => true,
            'schemes' => [
                'blob:',
                'data:',
            ],
        ],

        // https://developer.mozilla.org/en-US/docs/Web/HTTP/Headers/Content-Security-Policy/connect-src
        'connect-src' => [
            'self' => true,
            'schemes' => [
                'blob:',
                'data:',
            ],
            'allow' => Sources::unique([
                $cspReverb,
                $cspAnalytics !== null ? $cspAnalytics.'/api/v1/event' : null,
                ...$cspRooms,
                ...array_slice($cspViteDevServer, 1),
                ...Sources::list(env('CSP_CONNECT_SRC')),
            ]),
        ],

        // https://developer.mozilla.org/en-US/docs/Web/HTTP/Headers/Content-Security-Policy/default-src
        'default-src' => [
            'self' => true,
        ],

        // https://developer.mozilla.org/en-US/docs/Web/HTTP/Headers/Content-Security-Policy/fenced-frame-src
        'fenced-frame-src' => [
            //
        ],

        // https://developer.mozilla.org/en-US/docs/Web/HTTP/Headers/Content-Security-Policy/font-src
        'font-src' => [
            'self' => true,
            // The fonts come from the Knowii origin (#1341): no font service
            'allow' => Sources::unique([
                ...array_slice($cspViteDevServer, 0, 1),
            ]),
            'schemes' => [
                'data:',
            ],
        ],

        // https://developer.mozilla.org/en-US/docs/Web/HTTP/Headers/Content-Security-Policy/form-action
        // A form sends its data to the application only, and to the sign-in provider of the instance, to which the browser
        // follows the redirect of a form (ADR 0007). The directive has no fallback to default-src, so it is always written
        'form-action' => [
            'self' => true,
            'allow' => Sources::unique([
                $cspSignInProvider,
            ]),
        ],

        // https://developer.mozilla.org/en-US/docs/Web/HTTP/Headers/Content-Security-Policy/frame-ancestors
        'frame-ancestors' => [
            'self' => true,
        ],

        // https://developer.mozilla.org/en-US/docs/Web/HTTP/Headers/Content-Security-Policy/frame-src
        'frame-src' => [
            'self' => true,
            'allow' => Sources::unique([
                // Cloudflare Turnstile (bot check of the sign-up and newsletter forms)
                'https://challenges.cloudflare.com',
                // Video players of course lessons (#1188, App\Support\VideoEmbed::PLAYER_HOSTS)
                'https://www.youtube-nocookie.com',
                'https://player.vimeo.com',
                ...Sources::list(env('CSP_FRAME_SRC')),
            ]),
        ],

        // https://developer.mozilla.org/en-US/docs/Web/HTTP/Headers/Content-Security-Policy/img-src
        'img-src' => [
            'self' => true,
            'schemes' => [
                // The QR code of the setup of the second factor is a data: image that the page builds. A text of a member never
                // shows a data: image: the renderer shows an image of http, https or a path only (ADR 0013)
                'data:',
                // The previews of the images that the editor uploads
                'blob:',
            ],
            'allow' => Sources::unique([
                $cspStorage,
                ...array_slice($cspViteDevServer, 0, 1),
                ...Sources::list(env('CSP_IMG_SRC')),
            ]),
        ],

        // https://developer.mozilla.org/en-US/docs/Web/HTTP/Headers/Content-Security-Policy/manifest-src
        'manifest-src' => [
            'self' => true,
        ],

        // https://developer.mozilla.org/en-US/docs/Web/HTTP/Headers/Content-Security-Policy/media-src
        'media-src' => [
            'self' => true,
            'allow' => Sources::unique([
                $cspStorage,
                ...Sources::list(env('CSP_MEDIA_SRC')),
            ]),
        ],

        // https://developer.mozilla.org/en-US/docs/Web/HTTP/Headers/Content-Security-Policy/object-src
        // No plugin content (<object>, <embed>): the pages use none (ADR 0007)
        'object-src' => [
            'none' => true,
        ],

        // https://developer.mozilla.org/en-US/docs/Web/HTTP/Headers/Content-Security-Policy/prefetch-src
        'prefetch-src' => [
            //
        ],

        // https://w3c.github.io/webappsec-trusted-types/dist/spec/#integration-with-content-security-policy
        'require-trusted-types-for' => [
            'script' => false,
        ],

        // https://developer.mozilla.org/en-US/docs/Web/HTTP/Headers/Content-Security-Policy/sandbox
        'sandbox' => [
            'enable' => false,
            'allow-downloads' => false,
            'allow-forms' => false,
            'allow-modals' => false,
            'allow-orientation-lock' => false,
            'allow-pointer-lock' => false,
            'allow-popups' => false,
            'allow-popups-to-escape-sandbox' => false,
            'allow-presentation' => false,
            'allow-same-origin' => false,
            'allow-scripts' => false,
            'allow-storage-access-by-user-activation' => false,
            'allow-top-navigation' => false,
            'allow-top-navigation-by-user-activation' => false,
            'allow-top-navigation-to-custom-protocols' => false,
        ],

        // https://developer.mozilla.org/en-US/docs/Web/HTTP/Headers/Content-Security-Policy/script-src
        'script-src' => [
            'none' => false,
            'report-sample' => false,

            // Fallback for older browsers
            'allow' => Sources::unique([
                'https://challenges.cloudflare.com',
            ]),

            'unsafe-inline' => false,
            'unsafe-eval' => false,

            // https://www.w3.org/TR/CSP3/#unsafe-hashes-usage
            'unsafe-hashes' => false,

            // Enable `strict-dynamic` will *ignore* `self`, `unsafe-inline`,
            // `allow` and `schemes`. You can find more information from:
            // https://www.w3.org/TR/CSP3/#strict-dynamic-usage
            'strict-dynamic' => true,

            // Nonces are generated per request (csp_nonce('script')): values listed here are replaced by the package.
            // Scripts added by a trusted script (for example the bot check of the newsletter form) are allowed by 'strict-dynamic'.
            'nonces' => [],

            'hashes' => [
                'sha256' => [
                    // 'sha256-hash-value-with-base64-encode',
                ],

                'sha384' => [
                    // 'sha384-hash-value-with-base64-encode',
                ],

                'sha512' => [
                    // 'sha512-hash-value-with-base64-encode',
                ],
            ],
        ],

        // https://developer.mozilla.org/en-US/docs/Web/HTTP/Headers/Content-Security-Policy/script-src-attr
        'script-src-attr' => [
            //
        ],

        // https://developer.mozilla.org/en-US/docs/Web/HTTP/Headers/Content-Security-Policy/script-src-elem
        'script-src-elem' => [
            //
        ],

        // https://developer.mozilla.org/en-US/docs/Web/HTTP/Headers/Content-Security-Policy/style-src
        // Inline styles are not allowed: injected <style> elements need the per-request nonce
        // (csp_nonce('style'), exposed in app.blade.php through <meta property="csp-nonce">).
        // Styles set from JavaScript through the CSSOM (React style props, Headless UI positioning) are not affected.
        'style-src' => [
            'self' => true,
            'unsafe-inline' => false,
            'allow' => Sources::unique([
                ...array_slice($cspViteDevServer, 0, 1),
            ]),
        ],

        // https://developer.mozilla.org/en-US/docs/Web/HTTP/Headers/Content-Security-Policy/style-src-attr
        'style-src-attr' => [
            //
        ],

        // https://developer.mozilla.org/en-US/docs/Web/HTTP/Headers/Content-Security-Policy/style-src-elem
        'style-src-elem' => [
            //
        ],

        // https://developer.mozilla.org/en-US/docs/Web/HTTP/Headers/Content-Security-Policy/trusted-types
        'trusted-types' => [
            'enable' => false,
            'none' => false,
            'allow-duplicates' => false,
            'policies' => [
                //
            ],
        ],

        // https://developer.mozilla.org/en-US/docs/Web/HTTP/Headers/Content-Security-Policy/worker-src
        'worker-src' => [
            //
        ],
    ],
];

<?php

/**
 * Security Plugin Configuration
 *
 * This file controls all detection behavior.
 * Publish to your project config directory and customize as needed.
 */

/** @var Closure(mixed): list<non-empty-string> $securityEnvList */
$securityEnvList = static function (mixed $value): array {
    if (! is_string($value) || trim($value) === '') {
        return [];
    }

    $items = [];
    foreach (explode(',', $value) as $item) {
        $item = trim($item);
        if ($item !== '') {
            $items[] = $item;
        }
    }

    return $items;
};

$securityPath = static function (mixed $value, string $default): string {
    $path = is_string($value) ? trim($value) : '';
    $path = $path !== '' ? $path : $default;

    return str_starts_with($path, '/') ? $path : base_path($path);
};

$securityStoragePath = $securityPath(env('SECURITY_STORAGE_PATH'), storage_path('framework/security/storage.json'));
$securityLogPath = $securityPath(env('SECURITY_LOG_PATH'), storage_path('logs/security.log'));

return [
    /*
     * Master switch
     * Set to false to temporarily disable all security detection features
     * Recommended to set false when debugging or in specific internal environments
     */
    'enabled' => true,

    /*
     * Detector configuration
     * Each detector independently controls its enabled state and handling mode
     *
     * enabled: true=enabled, false=skipped
     * mode:
     *   'block'  — block the request when an attack is detected, return 403
     *   'log'    — log only, do not block, suitable for monitoring mode
     */
    'detectors' => [
        // XSS (cross-site scripting) attack detection
        // Detects injection patterns such as <script>, onerror=, javascript:
        'xss' => [
            'enabled' => true,
            'mode' => 'block',
        ],

        // SQL injection detection
        // Detects injection patterns such as union select, sleep(, -- comments, or 1=1
        'sql_injection' => [
            'enabled' => true,
            'mode' => 'block',
        ],

        // Command injection detection
        // Detects command execution patterns such as backticks, $(), pipes, /dev/tcp
        'command_injection' => [
            'enabled' => true,
            'mode' => 'block',
        ],

        // Path traversal detection
        // Detects file inclusion patterns such as ../, ..\\, /etc/passwd, php://filter
        'path_traversal' => [
            'enabled' => true,
            'mode' => 'block',
        ],

        // Malicious file upload detection
        // Checks whether the file extension is in the allowed whitelist, and PHP tag headers
        'upload' => [
            'enabled' => true,
            'mode' => 'block',
        ],

        // SSRF (server-side request forgery) detection
        // Detects internal IPs (127.x, 10.x, 172.16-31.x, 192.168.x), cloud metadata, dangerous protocols
        'ssrf' => [
            'enabled' => true,
            'mode' => 'block',
        ],

        // XXE (XML external entity) injection detection
        // Detects <!ENTITY, SYSTEM/PUBLIC identifiers, DOCTYPE declarations, etc.
        'xxe' => [
            'enabled' => true,
            'mode' => 'block',
        ],

        // HTTP response header injection detection
        // Detects CRLF newline injection (%0d%0a, \r\n), Set-Cookie, Location and other response header injections
        // Note: defaults to log mode because \r\n\r\n matches multi-paragraph text (e.g. form textarea)
        'header_injection' => [
            'enabled' => true,
            'mode' => 'log',
        ],

        // Deserialization attack detection
        // Detects PHP serialized object formats (O:digits:, C:digits:), magic methods, etc.
        'deserialization' => [
            'enabled' => true,
            'mode' => 'block',
        ],

        // LDAP injection detection
        // Detects LDAP filter syntax (&, |, !, *), attribute enumeration, etc.
        'ldap_injection' => [
            'enabled' => true,
            'mode' => 'block',
        ],

        // Mail header injection detection
        // Detects Bcc, Cc, From, To and other mail header injections to prevent mail hijacking and forwarding
        'mail_header' => [
            'enabled' => true,
            'mode' => 'block',
        ],

        // SSTI (server-side template injection) detection
        // Detects template syntax such as Jinja2/Twig ({{}}, {%%}), FreeMarker (${}), ERB (<%%>)
        // Note: defaults to log mode because {{ }} matches Vue/Angular/Handlebars front-end templates
        'ssti' => [
            'enabled' => true,
            'mode' => 'log',
        ],

        // NoSQL injection detection
        // Detects MongoDB operator injections ($ne/$gt/$regex/$where, etc.) and auth bypass
        // Note: defaults to log mode because $ne/$gt matches shell variables, LaTeX, price strings
        'nosql_injection' => [
            'enabled' => true,
            'mode' => 'log',
        ],

        // Open Redirect detection
        // Detects //evil.com protocol-relative URLs, javascript: pseudo-protocol, external domain redirects
        'open_redirect' => [
            'enabled' => true,
            'mode' => 'block',
        ],

        // JWT attack detection
        // Detects alg:none signature bypass, kid parameter injection, empty signatures and other JWT issues
        'jwt_attack' => [
            'enabled' => true,
            'mode' => 'block',
        ],

        // Host header attack detection
        // Detects Host header injection, X-Forwarded-Host poisoning, X-Original-URL, etc.
        'host_header' => [
            'enabled' => true,
            'mode' => 'block',
        ],

        // HTTP Request Smuggling detection
        // Detects Transfer-Encoding/Content-Length mismatches, TE.CL/CL.TE attacks
        'request_smuggling' => [
            'enabled' => true,
            'mode' => 'block',
        ],

        // GraphQL injection detection
        // Detects __schema/__type introspection queries, deeply nested queries, batch query attacks
        // Note: defaults to log mode because deeply nested patterns may match legitimate front-end JSON/JS brace structures
        'graphql_injection' => [
            'enabled' => true,
            'mode' => 'log',
        ],

        // XPATH injection detection
        // Detects or 1=1 boolean bypass, | union operator, count/string/substring function injection
        'xpath_injection' => [
            'enabled' => true,
            'mode' => 'block',
        ],

        // JNDI / Log4Shell injection detection
        // Detects Log4j exploits such as ${jndi:ldap://, ${lower:j, ${env:, ${::-j}
        'jndi_injection' => [
            'enabled' => true,
            'mode' => 'block',
        ],

        // SSI (server-side includes) injection detection
        // Detects SSI directives such as <!--#exec cmd=, <!--#include file=, <!--#echo var=
        'ssi_injection' => [
            'enabled' => true,
            'mode' => 'block',
        ],

        // CSV formula injection detection
        // Detects Excel formula attacks such as =cmd|, =powershell, HYPERLINK()
        'csv_injection' => [
            'enabled' => true,
            'mode' => 'block',
        ],

        // Sensitive data leak detection
        // Detects credit card numbers, AWS keys, private key headers, database connection strings, API tokens, JWT secrets
        'data_leak' => [
            'enabled' => true,
            'mode' => 'block',
        ],

        // Prototype Pollution detection
        // Detects JS prototype pollution such as __proto__, constructor.prototype, __defineSetter__
        'prototype_pollution' => [
            'enabled' => true,
            'mode' => 'block',
        ],

        // WebSocket hijacking detection
        // Detects Upgrade:websocket header injection, null Origin bypass, WS URL injection
        // Note: defaults to log mode because the Upgrade header check may match legitimate WebSocket handshake requests
        'websocket' => [
            'enabled' => true,
            'mode' => 'log',
        ],

        // CORS bypass detection
        // Detects Origin header injection, Access-Control-* header injection, preflight request poisoning
        'cors' => [
            'enabled' => true,
            'mode' => 'block',
        ],

        // DNS Rebinding detection
        // Detects internal IPs in the Host header (127/10/172/192/0.0.0.0), localhost, short hostnames without a TLD
        // Note: local/self-hosted deployments and test requests often use localhost or short hostnames as Host, causing false positives;
        // keep log mode; in production, restrict Host to a whitelist at the gateway and observe logs before switching to block
        'dns_rebinding' => [
            'enabled' => true,
            'mode' => 'log',
        ],

        // HTTP method validation
        // Checks whether the request method is in the allowed list, otherwise returns 405 Method Not Allowed
        'http_method' => [
            'enabled' => true,
            'mode' => 'block',
            'allowed_methods' => ['GET', 'POST', 'PUT', 'DELETE', 'HEAD', 'OPTIONS', 'PATCH'],
        ],

        // Request body size limit
        // Checks whether the request body exceeds the maximum allowed size, otherwise returns 413 Payload Too Large
        // max_size is in bytes, default 10MB
        'body_size' => [
            'enabled' => true,
            'mode' => 'block',
            'max_size' => 10485760, // 10 MB
            // Total byte cap for text scanned by regexes; when body_size is block, anything larger is
            // rejected directly by body_size to avoid CPU exhaustion on very long text. Uploaded file contents are not counted. 0 = unlimited.
            'max_scan_bytes' => 2097152, // 2 MB
        ],

        // Content-Type validation
        // Checks whether Content-Type is in the allowed list, otherwise returns 415 Unsupported Media Type
        'content_type' => [
            'enabled' => true,
            'mode' => 'block',
            'allowed_types' => [
                'application/x-www-form-urlencoded',
                'multipart/form-data',
                'application/json',
                'text/plain',
                'application/xml',
                'text/xml',
            ],
        ],

        // CSRF Origin check
        // Checks whether the Origin header matches Host; a mismatch may indicate a CSRF attack
        // allowed_origins optional: additional allowed cross-origin sources
        'csrf_origin' => [
            'enabled' => true,
            'mode' => 'block',
            'allowed_origins' => [],
        ],

        // Session hijacking detection (works for both Cookie and Token logins)
        // Records a fingerprint baseline (User-Agent + IP subnet) on first sight of a session; alerts when it later differs.
        // Session ID is taken from the Cookie first, then headers such as Authorization: Bearer / X-Token,
        // so token logins from APIs / mini-programs / apps are covered too.
        // Note: defaults to log mode because mobile network cell switches and browser upgrades change fingerprints;
        // observe the false-positive rate before switching to block. On hit returns 401 (session untrusted, re-authentication required)
        'session_hijack' => [
            'enabled' => true,
            'mode' => 'log',
        ],

        // Unusual login detection
        // The app must call SecurityGuard::recordLogin($userId) after a successful login / token issuance.
        // If not called, this detector produces no results (no false positives).
        // Note: defaults to log mode; the first login location is the baseline, see README for limitations
        'unusual_login' => [
            'enabled' => true,
            'mode' => 'log',
        ],

        // Data tampering detection
        // Verifies HMAC signatures of protected fields (issued by SecurityGuard::signFields()).
        // Only takes effect when signing_key is configured and identity.tamper.protected_fields is non-empty,
        // otherwise completely silent — existing apps will not fail after upgrading
        'data_tamper' => [
            'enabled' => true,
            'mode' => 'log',
        ],

        // Login brute-force lockout
        // The app must call SecurityGuard::recordFailedLogin($userId, $ip) in the login failure branch,
        // and block early before authentication with SecurityGuard::isLockedOut($userId, $ip).
        // If not called, this detector produces no results (no false positives).
        // Note: defaults to log mode; locks are per account, so an attacker can deliberately lock out a victim's account,
        // hence lock_seconds defaults to a short duration, see README
        'login_lockout' => [
            'enabled' => true,
            'mode' => 'log',
        ],
    ],

    /*
     * IP attack escalation blacklist
     * After the same IP triggers max_attempts attack detections within window_seconds seconds,
     * it is banned automatically for ban_duration_seconds seconds.
     * Records whose counting window has expired and that have not reached the threshold are deleted,
     * so storage does not grow with the number of attacking IPs;
     * active bans are not reset by a new window.
     * Data is persisted to storage_path (defaults to the system temp directory).
     */
    'ip_blacklist' => [
        'enabled' => true,
        'max_attempts' => 5,
        'window_seconds' => 60,
        'ban_duration_seconds' => 900, // 15 minutes
    ],

    /*
     * Identity-dimension detection (session hijacking / unusual login / data tampering)
     * These three need cross-request state; baseline data is stored in the storage below.
     * Storage keys are always sha256 digests; raw session ids / tokens are never stored in plaintext.
     */
    'identity' => [
        'enabled' => true,

        // Session hijacking: session identifier -> fingerprint baseline
        'session' => [
            // Session cookie name. Change to the name actually used by the framework; leave empty to only check token headers
            // Session cookie name: Laravel defaults to laravel_session, Yii2 and native PHP use PHPSESSID
            // (if changed via session_name(), put that name here). A wrong value causes no error, it just stops working.
            'cookie' => (string) env('SESSION_COOKIE', 'ai-industry-session'),
            // When no Cookie is present, check these headers in order (case-insensitive, Bearer prefix stripped automatically)
            'headers' => ['authorization', 'x-token', 'x-auth-token'],
            // Binding factors: ua = User-Agent, ip = IP subnet
            'bind' => ['ua', 'ip'],
            // Number of bits used for IP subnet comparison, to avoid alerts when mobile networks switch cells (IPv6 fixed at /64)
            // IPv4-mapped addresses like ::ffff:1.2.3.4 are treated as IPv4; otherwise all mapped clients
            // would crowd into the same ::/64 subnet and the IP factor would lose all discriminative power
            'ip_bits' => 24,
            // Sessions inactive longer than this are treated as new sessions and re-baselined (seconds)
            // Records are refreshed only every ttl/2 (to avoid rewriting the whole store on every request),
            // so the actual idle window is ttl ~ 1.5×ttl
            'ttl' => 7200,
            // Lazy garbage collection: expire cleanup runs once every N requests, 0 = disabled
            // StorageInterface has no TTL; when switching to a Redis backend these two can be turned off
            'gc_probability' => 100,
            'gc_batch' => 20,
        ],

        // Unusual login: user_id -> frequent locations
        'login' => [
            // Forget a location if it does not reappear within this time (seconds); also bounds storage growth
            'ttl' => 86400,
            // Maximum number of locations remembered per account; evicts least-recently-used when exceeded
            'max_points' => 10,
            // When no $location is given, falls back to the IP subnet; number of bits to compare
            'ip_bits' => 24,

            // Brute-force lockout: number of failures within a sliding window
            'lockout' => [
                // Account lockout is handled uniformly by AuthService + sys_user.locked_until to avoid double locking
                'enabled' => false,
                // Lock once cumulative failures within the window reach this count
                'max_failures' => 5,
                // Validity period of failure counts (seconds)
                'window_seconds' => 900,
                // Lock duration (seconds). Kept short: locks are per account, which an attacker could use to lock out a victim
                'lock_seconds' => 900,
                // When true, counts per user_id + IP separately, narrowing lockouts to the attacker's origin,
                // but the same account can reset the count by switching IP
                'include_ip' => false,
            ],
        ],

        // Data tampering: HMAC signatures of protected fields
        'tamper' => [
            // Field name the client sends the signature in
            'token_field' => '_security_sig',
            // Fields to sign, flattened dot paths (e.g. 'order.price', 'user.id')
            // Leave empty and this feature is completely inactive — you must explicitly declare which fields to protect
            'protected_fields' => [],
            // Signature validity period (seconds)
            'ttl' => 1800,
        ],
    ],

    /*
     * Encoding/obfuscation normalization
     * For request values carrying encoding signals, also scans their decoded form to prevent regex-only bypasses:
     *   URL encoding (%3Cscript%3E), double encoding (%2527), full-width characters (Ｓｅｌｅｃｔ),
     *   HTML entities (&#60;script&#62;).
     * The original value is still scanned as-is, so both sides can match; decoded matches are tagged [decoded:xxx] in the log detail.
     * Each variant first runs a cheap signal pre-check (if the value contains no %, urldecode is never called),
     * so unencoded requests incur no extra overhead.
     * Note: legitimate text containing % (forms with URLs, search terms) may produce new matches after decoding,
     * so keep high-false-positive detectors in log mode; do not switch the whole group to block.
     */
    'normalization' => [
        'enabled' => true,
        'urldecode' => true, // Decodes when the value contains % (including double encoding)
        'fullwidth' => true, // Converts full-width ASCII to half-width
        'entities' => true, // Decodes HTML entities when the value contains & (including named entities like &lt;)
    ],

    /*
     * Field signing key (for data tampering detection)
     * Leave empty to silently disable signing without affecting any existing behavior.
     * Always inject via an environment variable; never commit it:
     *   export SECURITY_SIGNING_KEY="$(php -r 'echo bin2hex(random_bytes(32));')"
     * Must be identical across multiple hosts, otherwise nodes will consider each other's signatures invalid.
     */
    'signing_key' => (string) env('SECURITY_SIGNING_KEY', ''),

    /*
     * Storage configuration
     * Controls the storage backend for security persistent data
     *
     * type: storage type
     *   'file'  — local JSON file (default, zero dependencies)
     *   'redis' — Redis (distributed / high-availability setups; pass a \Redis instance via redis_instance)
     *   'cache' — file cache (one file per key, suitable for high-concurrency reads/writes)
     *
     * Write failures (unwritable directory, disk full, encoding failure) are reported once via error_log:
     * once per path per process, so logs are not flooded, but silent failure means
     * bans, lockouts and session binding all stop working — check this log first when troubleshooting.
     */
    'storage' => [
        'type' => 'file',

        // File storage configuration (effective when type=file)
        // Reads and writes are not bare: writes take an exclusive lock and truncate in place, reads take a shared lock — otherwise
        // reading an empty file mid-truncation would be treated as "no state yet" (new session baseline, zeroed failure count, missing ban).
        // Note: on shared hosts with multiple apps, the default path sys_get_temp_dir() is shared across apps,
        // which may overwrite each other's data. Configure an explicit path or switch to type=redis.
        'file' => [
            'path' => $securityStoragePath,
        ],

        // Redis storage configuration (effective when type=redis)
        // Connection parameters (host/port/timeout/password) are not managed by this config file;
        // create a \Redis instance externally and pass it via redis_instance.
        'redis' => [
            'prefix' => 'security:',
        ],

        // Cache storage configuration (effective when type=cache)
        // Note: on shared hosts with multiple apps, the default path sys_get_temp_dir() is shared across apps,
        // which may overwrite each other's data. Configure an explicit path or switch to type=redis.
        'cache' => [
            'path' => '', // Leave empty to use sys_get_temp_dir() . '/security_cache'
            'prefix' => 'security_',
        ],
    ],

    /*
     * Block response configuration
     * Effective when a detector's mode is 'block'
     */
    // HTTP status code, usually 403 (Forbidden) or 406 (Not Acceptable)
    'block_status_code' => 403,

    // Plain text returned to the client (API / curl clients receive exactly this line)
    'block_message' => 'Request blocked by security policy',

    /*
     * HTML block page (project mascot "Xiaodun")
     * When enabled=true, browser requests (Accept contains text/html) that are blocked get an HTML page:
     * Xiaodun + status code + name of the matched detector. API / curl / fetch clients still receive the
     * plain-text block_message above, unaffected by this switch.
     * The page only shows detector names; payloads and regex details still go only to the log.
     */
    'block_page' => [
        'enabled' => true,
    ],

    /*
     * Security response headers
     * Middleware appends these headers to both blocked and allowed responses.
     * An empty string means do not send — CSP/HSTS depend on the site's actual setup; leave empty to keep disabled.
     * Note: Strict-Transport-Security should only be sent over HTTPS; decide accordingly before setting a value.
     */
    'security_headers' => [
        'enabled' => true,
        'headers' => [
            // Prevent browser MIME type sniffing (stops uploaded HTML from being executed as a web page)
            'X-Content-Type-Options' => 'nosniff',
            // Anti-clickjacking: SAMEORIGIN = embeddable by same origin only; DENY = completely disallowed
            'X-Frame-Options' => 'SAMEORIGIN',
            // Controls how much referrer information is leaked on cross-site requests
            'Referrer-Policy' => 'strict-origin-when-cross-origin',
            // Example: geolocation=(), camera=(), microphone=()
            'Permissions-Policy' => '',
            // Example: default-src 'self'; script-src 'self'
            'Content-Security-Policy' => '',
            // Example: max-age=31536000; includeSubDomains
            'Strict-Transport-Security' => '',
        ],
    ],

    /*
     * Log configuration
     *
     * enabled: whether to record attack logs
     * path: log file path; leave empty to use sys_get_temp_dir() . '/security.log'
     *   Note: on shared hosts with multiple apps, the default path is shared by all apps as the same log file; configure an explicit path
     * max_size: maximum size of a single log file in MB, rotated automatically when exceeded. Set to 0 to disable rotation
     * dedup_seconds: dedup window (seconds). Within one request, the same IP+type+field is not logged again within this time. Set to 0 to disable
     *   Note: under short-lived modes like PHP-FPM, dedup is only effective within a single request, not across requests
     */
    'log' => [
        'enabled' => true,
        'path' => $securityLogPath,
        'max_size' => 10,
        'dedup_seconds' => 5,
    ],

    /*
     * IP whitelist
     * IP addresses in the whitelist skip security detection
     * Format: supports single IPs and CIDR ranges
     * Examples:
     *   '127.0.0.1',         — single IP
     *   '10.0.0.0/8',        — CIDR range
     *   '192.168.1.0/24',    — /24 subnet
     */
    'whitelist_ips' => $securityEnvList(env('SECURITY_WHITELIST_IPS')),

    /*
     * Trusted reverse proxies
     * When the client IP (REMOTE_ADDR) matches this list, the real IP is parsed from X-Forwarded-For
     * for whitelist/blacklist decisions, avoiding banning the proxy IP by mistake.
     * Examples: '127.0.0.1', '10.0.0.0/8'. Only trust your own proxy layer; never allow public IPs.
     */
    'trusted_proxies' => $securityEnvList(env('SECURITY_TRUSTED_PROXIES')),

    /*
     * Field whitelist
     * Values of these field names skip detection and are not reported as threats
     * Built-in framework token fields, form helper fields, etc. should be added
     *
     * For example, Laravel's _token (CSRF token) may contain random strings;
     * adding it to the whitelist avoids false positives
     */
    'whitelist_fields' => [
        'password',
        'old_password',
        'new_password',
        'password_confirmation',
        '_token',
        '_method',
        'csrf_token',
    ],
];

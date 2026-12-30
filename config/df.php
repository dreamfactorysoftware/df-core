<?php

return [
    // General API version number, 1.x was earlier product and may be supported by some services
    'api_version'                  => '2.0',
    // By default, API calls take the form of http://<server_name>/<api_route_prefix>/v<version_number>
    'api_route_prefix'             => env('DF_API_ROUTE_PREFIX', 'api'),
    // By default, API calls take the form of http://<server_name>/<status_route_prefix>
    'status_route_prefix'          => env('DF_STATUS_ROUTE_PREFIX', 'status'),
    // XML root tag for http responses.
    'xml_root'                     => env('DF_XML_ROOT', 'dfapi'),
    // Most API calls return a resource array or a single resource, if array, do we wrap it?
    'always_wrap_resources'        => env('DF_ALWAYS_WRAP_RESOURCES', true),
    'resources_wrapper'            => env('DF_RESOURCE_WRAPPER', 'resource'),
    // Default content-type of response when accepts header is missing or empty.
    'default_response_type'        => env('DF_CONTENT_TYPE', 'application/json'),
    // Local File Storage setup, see also local config/filesystems.php
    'storage_path'                 => env('DF_MANAGED_STORAGE_PATH', storage_path()),
    // Path to package file/folder/url to import during instance launch.
    'package_path'                 => env('DF_PACKAGE_PATH'),
    // File chunk size for downloadable files in Byte. Default is 10MB
    'file_chunk_size'              => env('DF_FILE_CHUNK_SIZE', 10000000),
    // Same value as scripting.disable from df-script ('all' or a list of script engines to turn off). Packages read
    // it through DreamFactory\Core\Utility\ScriptingSetting, also when df-script is not installed.
    'scripting_disable'            => env('DF_SCRIPTING_DISABLE'),
    // User attribute to use for authentication (email or username).
    'login_attribute'              => env('DF_LOGIN_ATTRIBUTE', 'email'),
    // Allows you to use an alternate means (not using DF user table) of authentication.
    'alternate_auth'               => env('DF_ENABLE_ALTERNATE_AUTH', false),
    // Set true to enable windows authentication.
    'enable_windows_auth'          => env('DF_ENABLE_WINDOWS_AUTH', false),
    // Characters limit for script to run inline. When limit exceeds script will be written in file and executed.
    // This applies to NodeJS and Python scripting only. NOTE: This is number of characters in script.
    'script_inline_char_limit'            => env('DF_SCRIPT_INLINE_CHAR_LIMIT', 25000),
    // DB configs
    'db'                           => [
        //-------------------------------------------------------------------------
        //	Date and Time Format Options
        //  The default date and time formats used for in and out requests for
        //  all database services, including stored procedures and system service resources.
        //  Default values of null means no formatting is performed on date and time field values.
        //  For options see http://wiki.dreamfactory.com/DreamFactory/Features/Database/Records
        //  Examples: 'm/d/y h:i:s A' or 'c' or DATE_COOKIE
        //-------------------------------------------------------------------------
        'time_format'          => null,
        'date_format'          => null,
        'datetime_format'      => null,
        'timestamp_format'     => null,
        // Default location to store SQLite3 database files
        'sqlite_storage'       => env('DF_SQLITE_STORAGE',
            rtrim(env('DF_MANAGED_STORAGE_PATH', storage_path()), '/') . '/databases/'),
        // FreeTDS configuration (Linux and OS X only)
        'freetds'              => [
            // DB connection types, these dictate the TDS version and other config
            // Location of SQL Server conf file, defaults to server/config/freetds/sqlsrv.conf
            'sqlsrv'      => env('DF_FREETDS_SQLSRV', base_path('server/config/freetds/sqlsrv.conf')),
            // Location of SAP/Sybase conf file, defaults to server/config/freetds/sqlanywhere.conf
            'sqlanywhere' => env('DF_FREETDS_SQLANYWHERE', base_path('server/config/freetds/sqlanywhere.conf')),
            // Location of old Sybase conf file, defaults to server/config/freetds/sybase.conf
            'sybase'      => env('DF_FREETDS_SYBASE', base_path('server/config/freetds/sybase.conf')),
            // Enabling and location of dump file, defaults to disabled or default freetds.conf setting
            'dump'        => env('DF_FREETDS_DUMP'),
            // Location of connection dump file, defaults to disabled
            'dumpconfig'  => env('DF_FREETDS_DUMPCONFIG'),
        ],
        'query_log_enabled' => env('DB_QUERY_LOG_ENABLED', false),
    ],
    // Cache config, in seconds
    'default_cache_ttl'            => env('CACHE_DEFAULT_TTL', env('DF_CACHE_TTL', 18000)),
    // A user calling through an app gets the role assigned to them for that app, otherwise the app's
    // default role. Set true to let a user who has neither use the role from their earliest role
    // assignment in another app, as in 7.x releases (the app's default role still comes first).
    // Prefer assigning roles for the apps users call (see `php artisan df:app-role-report`) and use
    // this setting only during a transition. For users who sign in through an OAuth, OpenID Connect,
    // Azure AD, LDAP or SAML service, add the app to that service's Role per App list.
    // A call refused because the user has no role for the app answers 403 with a message naming the
    // user and the app; for users who have roles for other apps a warning is also logged, at most
    // once an hour for each user and app.
    'app_role_fallback'            => env('DF_APP_ROLE_FALLBACK', false),
    // Status codes of calls that are refused. classic: as in earlier releases, 400 without a key or with one the
    // server does not know, 401 when the role of a key does not cover the call, 403 for a person and for what is
    // switched off. standard: 401 as long as the server does not know who is calling (with a WWW-Authenticate header),
    // 403 once it does. The messages are the same. With df-system, administrators can override this at runtime with
    // system/server_setting/access_status_codes.
    'access_status_codes'          => env('DF_ACCESS_STATUS_CODES', 'classic'),
    // Address at which this server reaches itself, e.g. "http://web". Only needed where neither http://127.0.0.1 nor
    // APP_URL leads to it from the machine it runs on. See DreamFactory\Core\Utility\OwnAddress.
    'internal_url'                 => env('DF_INTERNAL_URL'),
    // Session config
    'allow_forever_sessions'       => env('DF_ALLOW_FOREVER_SESSIONS', false),
    // Login attempt limits. Failed credential checks (login, HTTP Basic auth, current password checks,
    // directory logins) are counted per account and client address and per client address across all
    // accounts. Once a limit is reached, further attempts are answered with 429 and Retry-After, without
    // checking the credential, until the window ends. Successful logins are not counted. 0 turns a limit off.
    // The counters are kept in the application cache (CACHE_STORE); with several web nodes use a shared
    // store such as Redis, otherwise each node counts on its own. HTTP Basic auth counts by email, while
    // the login counts by user name when DF_LOGIN_ATTRIBUTE=username.
    'login_attempts'               => [
        // Failed attempts allowed per account and client address within the window.
        'max_attempts'        => env('DF_LOGIN_MAX_ATTEMPTS', 5),
        // Failed attempts allowed per client address, all accounts together, within the window.
        'max_attempts_per_ip' => env('DF_LOGIN_MAX_ATTEMPTS_PER_IP', 100),
        // Window length in seconds, counted from the first failed attempt.
        'decay_seconds'       => env('DF_LOGIN_DECAY_SECONDS', 60),
        // Comma separated addresses or CIDR ranges of reverse proxies or load balancers in front of
        // DreamFactory. When a request comes from one of them, the client address is taken from
        // X-Forwarded-For (right-most address that is not listed here). '*' (or '**') trusts whatever
        // address a request comes from, as in Laravel's TrustProxies; use it only when clients can reach
        // DreamFactory through the proxy alone. Host names are not resolved: entries that are not an IP
        // address or CIDR range are ignored, with a warning in the log. Leave empty when clients connect
        // directly; X-Forwarded-For is then ignored for these limits. Behind a load balancer, reverse proxy
        // or NAT without this setting, all clients share the per client address limit. df-aauth reads its
        // own DF_AAUTH_TRUSTED_PROXIES (addresses and CIDR ranges only); set both to the same proxies.
        // IPv6 clients are counted per /64 network.
        'trusted_proxies'     => env('DF_LOGIN_TRUSTED_PROXIES', ''),
    ],
    // System URLs
    'confirm_reset_url'            => env('DF_CONFIRM_RESET_URL', '/dreamfactory/dist/#/auth/reset-password'),
    'confirm_invite_url'           => env('DF_CONFIRM_INVITE_URL', '/dreamfactory/dist/#/auth/user-invite'),
    'confirm_register_url'         => env('DF_CONFIRM_REGISTER_URL', '/dreamfactory/dist/#/auth/register-confirm'),
    'confirm_code_length'          => env('DF_CONFIRM_CODE_LENGTH', 32),
    'confirm_code_ttl'             => env('DF_CONFIRM_CODE_TTL', 86400), // 86400 seconds (24 hours).
    'landing_page'                 => env('DF_LANDING_PAGE', '/dreamfactory/dist/index.html'),
    // Enable/disable detailed CORS logging
    'log_cors_info'                => false,
    // Default CORS setting
    'cors'                         => [
        'defaults' => [
            'supportsCredentials' => false,
            'allowedOrigins'      => [],
            'allowedHeaders'      => [],
            'allowedMethods'      => [],
            'exposedHeaders'      => [],
            'maxAge'              => 0,
            'hosts'               => [],
        ],
    ],
    'lookup'                       => [
        // list of allowed lookup modifying functions like urlencode, trim, etc.
        'allowed_modifiers' => explode(',', env('DF_LOOKUP_MODIFIERS',
            'strtoupper,strtolower,ucfirst,lcfirst,ucwords,urlencode,urldecode,rawurlencode,rawurldecode,base64_encode,base64_decode,trim')),
    ],
    // Request statistics for administrators and licence reports. They are always recorded; a licence report is sent to
    // DreamFactory after each day closes, and an interim report with the running totals of the open days every few
    // hours (4 h by default, set by DreamFactory between 1 and 24 h). Every value here has the same literal default in
    // DreamFactory\Core\Statistics\Config, so a configuration cached before these keys existed behaves the same.
    'stats'                        => [
        // Declared environment of this instance: production, non-production or unspecified.
        'environment'       => env('DF_STATS_ENVIRONMENT', 'unspecified'),
        // Buffer directory for recorded requests. Empty means storage/framework/stats. Relative values resolve
        // against the install root.
        'path'              => env('DF_STATS_PATH', ''),
        // Keep a second copy of the closed daily records in a journal directory.
        'journal'           => env('DF_STATS_JOURNAL', true),
        // Journal directory. Empty means storage/framework/stats-journal. Keep it outside every file service root.
        'journal_path'      => env('DF_STATS_JOURNAL_PATH', ''),
        // When buffered records are moved into the database by the web request that starts a new buffer file: auto
        // (after the response on php-fpm, else by a short request to the server itself, the tick), always (in that
        // request on every server API) or never (always by the tick). The scheduler (df:stats rollup --scheduled), an
        // administrator's statistics read and df:stats commands store them too. Installs that cache routes need
        // route:cache (or route:clear) after an upgrade for the tick route to exist.
        'inline_flush'      => env('DF_STATS_INLINE_FLUSH', 'auto'),
        // Origin (scheme://host[:port]) DreamFactory uses to call itself, for example http://127.0.0.1.
        'internal_base_url' => env('DF_STATS_INTERNAL_BASE_URL', ''),
        // Per-node limit of buffered, not yet stored records, in MB.
        'segment_cap_mb'    => env('DF_STATS_SEGMENT_CAP_MB', 64),
        // Days the daily records are kept (minimum 400).
        'retention_days'    => env('DF_STATS_RETENTION_DAYS', 400),
        // Outbound proxy for the reports to DreamFactory (scheme://host:port). Empty: the HTTPS_PROXY (or ALL_PROXY)
        // and NO_PROXY environment variables apply, as for other HTTPS clients.
        'proxy'             => env('DF_STATS_PROXY', ''),
        // Send the registration reference (a hash of the instance id) with the reports and the install
        // notification. false sends them without it; the reports are sent either way.
        'link'              => env('DF_STATS_LINK', true),
    ],
];

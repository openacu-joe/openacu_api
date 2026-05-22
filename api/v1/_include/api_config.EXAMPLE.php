<?php
// ============================================================
// Open ACU API — Config File
// Deploy the real copy to: /etc/openacu/api_config.php
// (outside the webroot — never inside api/)
// ============================================================

define('OA_SANDBOX', true); // set false in production

if (OA_SANDBOX) {
    // Local / sandbox credentials
    define('OA_DB_HOST',   'localhost');
    define('OA_DB_PORT',    8889);
    define('OA_DB_MASTER', 'oasand');
    define('OA_DB_USER',   'artdudebiz');
    define('OA_DB_PASS',   'artdudebizmysql');
} else {
    // Production credentials
    define('OA_DB_HOST',   'localhost');
    define('OA_DB_PORT',    3306);
    define('OA_DB_MASTER', 'openacu');
    define('OA_DB_USER',   'oasand');
    define('OA_DB_PASS',   'b5BDbacfa5de');
}

// Encryption keys — must match the existing app's FIRSTKEY / SECONDKEY in config.php
define('OA_FIRST_KEY',  base64_decode('VtQFFbzvRUFoi/9z5hjCU97mggab2GBDUu5hC23AjYc='));
define('OA_SECOND_KEY', base64_decode('TzXhIW9C/ErZTSI5f3gzBgD8sbySZwW5I5bSy86NiLGK6GA7Zl+VF4DTEz76kdGqjQAJX+A0kGAJu2s7IhZCVQ=='));

// APNs settings (used by apns.php — Phase 5)
define('OA_APNS_KEY_PATH', '/etc/openacu/AuthKey_XXXXXXXXXX.p8');
define('OA_APNS_KEY_ID',   'XXXXXXXXXX');     // 10-char Key ID from Apple Developer portal
define('OA_APNS_TEAM_ID',  'XXXXXXXXXX');     // 10-char Team ID
define('OA_APNS_BUNDLE',   'com.openacu.practitioner');

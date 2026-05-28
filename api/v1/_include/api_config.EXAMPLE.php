<?php
// ============================================================
// Open ACU API — Config File
// Deploy the real copy to: /etc/openacu/api_config.php
// (outside the webroot — never inside api/)
// ============================================================

// true on dev mac (MAMP port, rate-limit bypass); false on fred
define('OA_DEV_ENV', true);

define('OA_DB_HOST', 'localhost');
define('OA_DB_PORT', OA_DEV_ENV ? 8889 : 3306);

// Sandbox DB set — oasand master, sa_* account DBs
define('OA_SBX_MASTER', 'oasand');
define('OA_SBX_USER',   'DB_USER_HERE');
define('OA_SBX_PASS',   'DB_PASS_HERE');
define('OA_SBX_PREFIX', 'sa_');

// Production DB set — openacu master, oa_* account DBs
define('OA_PRD_MASTER', 'openacu');
define('OA_PRD_USER',   'DB_USER_HERE');
define('OA_PRD_PASS',   'DB_PASS_HERE');
define('OA_PRD_PREFIX', 'oa_');

// Encryption keys — must match the existing app's FIRSTKEY / SECONDKEY in config.php
define('OA_FIRST_KEY',  base64_decode('VtQFFbzvRUFoi/9z5hjCU97mggab2GBDUu5hC23AjYc='));
define('OA_SECOND_KEY', base64_decode('TzXhIW9C/ErZTSI5f3gzBgD8sbySZwW5I5bSy86NiLGK6GA7Zl+VF4DTEz76kdGqjQAJX+A0kGAJu2s7IhZCVQ=='));

// APNs settings (used by apns.php — Phase 5)
define('OA_APNS_KEY_PATH', '/etc/openacu/AuthKey_XXXXXXXXXX.p8');
define('OA_APNS_KEY_ID',   'XXXXXXXXXX');     // 10-char Key ID from Apple Developer portal
define('OA_APNS_TEAM_ID',  'XXXXXXXXXX');     // 10-char Team ID
define('OA_APNS_BUNDLE',   'com.openacu.practitioner');

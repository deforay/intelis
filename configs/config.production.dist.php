<?php

$systemConfig = [];

// System Locale
$systemConfig['locale'] = 'en_US';

// STS URL
$systemConfig['remoteURL'] = '';

// Enable/Disable Modules
// true => Enabled
// false => Disabled
$systemConfig['modules']['vl'] = true;
$systemConfig['modules']['eid'] = true;
$systemConfig['modules']['covid19'] = true;
$systemConfig['modules']['hepatitis'] = false;
$systemConfig['modules']['tb'] = false;
$systemConfig['modules']['cd4'] = false;
$systemConfig['modules']['generic-tests'] = false;

$systemConfig['instance-name'] = '';

// Is this the system that a lab works on?
// true => Production. The scheduled tasks run every minute.
// false => Training or test copy. They run every 5 minutes, after those of a
// production system on the same server.
$systemConfig['production'] = true;

// Database Settings
$systemConfig['database']['host']       = '';
$systemConfig['database']['username']   = '';
$systemConfig['database']['password']   = '';
$systemConfig['database']['db']         = 'vlsm';
$systemConfig['database']['port']       = 3306;
$systemConfig['database']['charset']    = 'utf8mb4';

$systemConfig['tryCrypt'] = 'PUT-A-RANDOM-STRING-HERE';

// Mail server for result emails (bin/send-email.php)
// Encryption: 'ssl' (implicit TLS, usually port 465), 'tls' (STARTTLS, usually
// 587) or '' (none, for a local test server such as Mailpit on port 1025).
// Leave the user name empty for a server that needs no login.
$systemConfig['adminEmailHost'] = 'smtp.gmail.com';
$systemConfig['adminEmailPort'] = 465;
$systemConfig['adminEmailEncryption'] = 'ssl';
$systemConfig['adminEmailUserName'] = '';
$systemConfig['adminEmailPassword'] = '';


$systemConfig['interfacing'] = [];

// Enable/Disable Interfacing
// true => Enabled
// false => Disabled
$systemConfig['interfacing']['enabled'] = false;

// Interfacing Database Details (not needed if above feature set to false)
$systemConfig['interfacing']['database']['host'] = '';
$systemConfig['interfacing']['database']['username'] = '';
$systemConfig['interfacing']['database']['password'] = '';
$systemConfig['interfacing']['database']['db'] = 'interfacing';
$systemConfig['interfacing']['database']['port'] = 3306;
$systemConfig['interfacing']['database']['charset'] = 'utf8mb4';

$systemConfig['interfacing']['sqlite3Path'] = '';


$systemConfig['recency'] = [];

// One sign-in for InteLIS and Recency. Skip this part if you do not use Recency.
// 1. Here: set crosslogin to true, url to the address of Recency, and authKey to a new key.
// 2. In Recency, in config/autoload/custom.local.php under 'vlsm': set crosslogin to true,
//    domain to the https address of InteLIS, and auth-key to the same key.
// 3. Use the same login ID for a user in both apps.

// true => on, false => off
$systemConfig['recency']['crosslogin'] = false;

// Domain URL of the Recency Web Application
$systemConfig['recency']['url'] = '';


// Enable/Disable Recency Viral Load tests sync
// true => Enabled
// false => Disabled
$systemConfig['recency']['vlsync'] = false;


// Only for the old link, which sent the password. Leave it empty in a new install.
$systemConfig['recency']['crossloginSalt'] = '';

// The key Recency sends to check its users' InteLIS logins at
// /api/v2/user/verify-login, so both apps take the same login and password.
// The Recency link in the header also needs it, to sign the user in there.
// Empty (or under 32 characters) keeps that endpoint off. Set the same key in
// Recency. Generate one with: openssl rand -hex 32
$systemConfig['recency']['authKey'] = '';


$systemConfig['system'] = [
    'debug_mode' => false, // set to true to enable debug mode
    'cache_di' => true, // set to true to enable DI Container caching
    // Request/response bodies kept under var/track-api for tracked API calls.
    // 'data' => only for calls that moved data (default)
    // 'all'  => every call, including empty sync polls; for debugging one server
    // 'off'  => never; the track_api_requests rows are still kept
    'api_tracking_bodies' => 'data',
];


// Security settings
$systemConfig['security'] = [
    // Enforce CSRF token validation on state-changing requests (POST/PUT/PATCH/DELETE).
    // true  => reject requests that do not carry a valid CSRF token (recommended)
    // false => legacy mode: only reject requests that send an *incorrect* token;
    //          requests with no token are allowed through. Use this to roll back
    //          quickly if a token-less form is discovered in production.
    'csrf_enforce' => true,

    // How long a logged-in user can sit idle before being sent back to the login
    // page, in seconds. The window slides: every request the user makes resets it,
    // so this only ever fires on a genuinely unattended screen.
    // Capped at session.gc_maxlifetime (php.ini, 28800 on a scripted install)
    // because PHP deletes the session file at that age regardless.
    'session_idle_timeout' => 14400, // 4 hours

    // Proxies whose X-Forwarded-For header names the real client, as IPs or CIDR
    // ranges. Only needed for a proxy on another machine, such as a load balancer.
    // This machine and Cloudflare are trusted without being listed. The address
    // is only recorded (audit trail, login history, logs); it never decides access.
    // Example: ['10.0.0.5', '192.168.10.0/24']
    'trusted_proxies' => [],
];

return $systemConfig;

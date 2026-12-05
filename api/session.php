<?php
declare(strict_types=1);
require_once __DIR__ . '/bootstrap.php';

$clientPath = __DIR__ . '/../client.json';
$config = is_file($clientPath) ? json_decode((string)file_get_contents($clientPath), true) : [];
$web = is_array($config['web'] ?? null) ? $config['web'] : [];
$clientId = (string)($web['client_id'] ?? '');
$clientSecret = (string)($web['client_secret'] ?? '');
$redirectUri = (string)($web['redirect_uris'][0] ?? 'https://notycaptiongen.free.nf/callback.html');
$scopes = 'https://www.googleapis.com/auth/drive.file https://www.googleapis.com/auth/userinfo.profile https://www.googleapis.com/auth/userinfo.email';

function oauth_get_json(string $url, string $accessToken): array {
    $raw = false;
    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $accessToken, 'Accept: application/json'],
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_TIMEOUT => 20,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2
        ]);
        $raw = curl_exec($ch);
        $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        if ($raw === false || $status < 200 || $status >= 300) $raw = false;
    }
    if ($raw === false) {
        $ctx = stream_context_create(['http' => [
            'method' => 'GET',
            'header' => "Authorization: Bearer {$accessToken}\r\nAccept: application/json\r\n",
            'timeout' => 20,
            'ignore_errors' => true
        ]]);
        $raw = @file_get_contents($url, false, $ctx);
    }
    $data = json_decode($raw ?: '', true);
    return is_array($data) ? $data : [];
}

if ($_SERVER['REQUEST_METHOD'] === 'GET' && ($_GET['action'] ?? '') === 'start') {
    if ($clientId === '') json_response(['ok' => false, 'error' => 'Google OAuth client ID is not configured'], 503);
    $state = bin2hex(random_bytes(32));
    setcookie('notycaption_oauth_state', $state, [
        'expires' => time() + 600, 'path' => '/', 'secure' => true,
        'httponly' => true, 'samesite' => 'Lax'
    ]);
    $query = http_build_query([
        'client_id' => $clientId,
        'redirect_uri' => $redirectUri,
        'response_type' => 'code',
        'scope' => $scopes,
        'access_type' => 'offline',
        'prompt' => 'consent',
        'include_granted_scopes' => 'true',
        'state' => $state
    ]);
    json_response(['ok' => true, 'auth_url' => 'https://accounts.google.com/o/oauth2/v2/auth?' . $query]);
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $data = request_json();
    $code = trim((string)($data['code'] ?? ''));
    $state = trim((string)($data['state'] ?? ''));
    $expectedState = (string)($_COOKIE['notycaption_oauth_state'] ?? '');
    setcookie('notycaption_oauth_state', '', ['expires' => 1, 'path' => '/', 'secure' => true, 'httponly' => true, 'samesite' => 'Lax']);
    if ($clientId === '' || $clientSecret === '') json_response(['ok' => false, 'error' => 'OAuth client credentials are not configured on the server'], 503);
    if ($code === '' || $state === '' || $expectedState === '' || !hash_equals($expectedState, $state)) {
        json_response(['ok' => false, 'error' => 'Login verification failed. Please try signing in again.'], 400);
    }

    $tokens = post_form('https://oauth2.googleapis.com/token', [
        'code' => $code,
        'client_id' => $clientId,
        'client_secret' => $clientSecret,
        'redirect_uri' => $redirectUri,
        'grant_type' => 'authorization_code'
    ]);
    if (empty($tokens['access_token'])) json_response(['ok' => false, 'error' => 'Google token exchange failed. Check OAuth redirect URI and server connectivity.'], 401);

    $user = oauth_get_json('https://www.googleapis.com/oauth2/v2/userinfo', (string)$tokens['access_token']);
    if (empty($user['id']) || empty($user['email'])) json_response(['ok' => false, 'error' => 'Google did not return a valid user profile'], 401);

    $sid = bin2hex(random_bytes(32));
    $record = [
        'user' => [
            'id' => (string)$user['id'],
            'email' => strtolower(trim((string)$user['email'])),
            'name' => trim((string)($user['name'] ?? 'User'))
        ],
        'refresh_token' => (string)($tokens['refresh_token'] ?? ''),
        'access_token' => (string)$tokens['access_token'],
        'expires_at' => time() + max(60, (int)($tokens['expires_in'] ?? 3600)),
        'created_at' => time()
    ];
    if ($record['refresh_token'] === '') {
        json_response(['ok' => false, 'error' => 'Google did not issue a refresh token. Remove this app from your Google Account permissions, then sign in again to grant offline access.'], 401);
    }
    $path = session_file_path($sid);
    if ($path === '') json_response(['ok' => false, 'error' => 'Could not create login session'], 500);
    if (@file_put_contents($path, json_encode($record, JSON_UNESCAPED_SLASHES), LOCK_EX) === false) {
        json_response(['ok' => false, 'error' => 'Server could not save the login session'], 503);
    }
    @chmod($path, 0600);
    setcookie('notycaption_session', $sid, [
        'expires' => time() + 315360000, 'path' => '/', 'secure' => true,
        'httponly' => true, 'samesite' => 'Lax'
    ]);
    json_response(['ok' => true, 'user' => $record['user']]);
}

if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    // Keep the app session independent from Google's short-lived access token.
    // A temporary refresh failure must not sign the user out of the app.
    $sid = (string)($_COOKIE['notycaption_session'] ?? '');
    $path = session_file_path($sid);
    $record = $path !== '' && is_file($path) && !is_link($path)
        ? json_decode((string)@file_get_contents($path), true)
        : null;
    if (!is_array($record) || empty($record['user']) || empty($record['refresh_token'])) {
        json_response(['ok' => false, 'authenticated' => false], 401);
    }
    $token = session_access_token();
    // Renew the persistent cookie whenever an active session is checked.
    // Browsers may cap persistent-cookie lifetimes, so this sliding renewal
    // keeps active users signed in without imposing an app-side timeout.
    setcookie('notycaption_session', $sid, [
        'expires' => time() + 315360000, 'path' => '/', 'secure' => true,
        'httponly' => true, 'samesite' => 'Lax'
    ]);
    json_response(['ok' => true, 'authenticated' => true, 'access_token' => $token ?: null, 'user' => $record['user']]);
}

if ($_SERVER['REQUEST_METHOD'] === 'DELETE') {
    $sid = (string)($_COOKIE['notycaption_session'] ?? '');
    $path = session_file_path($sid);
    if ($path !== '' && is_file($path) && !is_link($path)) @unlink($path);
    setcookie('notycaption_session', '', ['expires' => 1, 'path' => '/', 'secure' => true, 'httponly' => true, 'samesite' => 'Lax']);
    json_response(['ok' => true]);
}

header('Allow: GET, POST, DELETE');
json_response(['ok' => false, 'error' => 'Method not allowed'], 405);
?>
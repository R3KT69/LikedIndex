<?php
session_start();

define('DB_PATH', __DIR__ . '/likes.sqlite');

$credFile = __DIR__ . '/credentials.txt';
if (!file_exists($credFile)) {
    http_response_code(500);
    if (basename($_SERVER['SCRIPT_NAME'] ?? '') === 'sync.php') {
        header('Content-Type: application/json');
        echo json_encode(['ok' => false, 'error' => 'Missing credentials.txt in project folder.']);
    } else {
        echo '<body style="background:#121212;color:#e5e5e5;font-family:sans-serif;padding:40px;">'
           . '<h3>Missing credentials.txt</h3>'
           . '<p>Create <code>credentials.txt</code> in this folder with your Google Client ID and Client Secret.</p>'
           . '</body>';
    }
    exit;
}

$lines = file($credFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [];
$kv = [];
$plain = [];

foreach ($lines as $line) {
    $line = trim($line);
    if ($line === '' || $line[0] === '#' || $line[0] === ';') {
        continue;
    }
    if (strpos($line, '=') !== false) {
        [$k, $v] = explode('=', $line, 2);
        $kv[strtoupper(trim($k))] = trim($v, " \t\n\r\0\x0B\"'");
    } else {
        $plain[] = trim($line, " \t\n\r\0\x0B\"'");
    }
}

$clientId = $kv['CLIENT_ID'] ?? $kv['GOOGLE_CLIENT_ID'] ?? $plain[0] ?? '';
$clientSecret = $kv['CLIENT_SECRET'] ?? $kv['GOOGLE_CLIENT_SECRET'] ?? $plain[1] ?? '';
$redirectUri = $kv['REDIRECT_URI'] ?? $kv['GOOGLE_REDIRECT_URI'] ?? $plain[2] ?? 'http://localhost/yt-likes/index.php';

if ($clientId === '' || $clientSecret === '') {
    http_response_code(500);
    if (basename($_SERVER['SCRIPT_NAME'] ?? '') === 'sync.php') {
        header('Content-Type: application/json');
        echo json_encode(['ok' => false, 'error' => 'Invalid credentials.txt: CLIENT_ID or CLIENT_SECRET is empty.']);
    } else {
        echo '<body style="background:#121212;color:#e5e5e5;font-family:sans-serif;padding:40px;">'
           . '<h3>Invalid credentials.txt</h3>'
           . '<p>Make sure both CLIENT_ID and CLIENT_SECRET are filled in inside <code>credentials.txt</code>.</p>'
           . '</body>';
    }
    exit;
}

define('GOOGLE_CLIENT_ID', $clientId);
define('GOOGLE_CLIENT_SECRET', $clientSecret);
define('GOOGLE_REDIRECT_URI', $redirectUri);

function getDB(): PDO {
    static $pdo = null;
    if ($pdo !== null) {
        return $pdo;
    }

    $pdo = new PDO('sqlite:' . DB_PATH, null, null, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);

    $pdo->exec('PRAGMA journal_mode = WAL;');

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS users (
            user_id TEXT PRIMARY KEY,
            channel_title TEXT NOT NULL,
            last_synced_at TEXT DEFAULT NULL,
            profile_picture_url TEXT DEFAULT NULL
        );

        CREATE TABLE IF NOT EXISTS videos (
            user_id TEXT NOT NULL,
            video_id TEXT NOT NULL,
            title TEXT NOT NULL,
            channel_title TEXT NOT NULL,
            description TEXT DEFAULT '',
            thumbnail_url TEXT DEFAULT '',
            liked_at TEXT NOT NULL,
            published_at TEXT DEFAULT '',
            is_unavailable INTEGER DEFAULT 0,
            synced_at TEXT NOT NULL,
            PRIMARY KEY (user_id, video_id)
        );

        CREATE INDEX IF NOT EXISTS idx_videos_user_liked ON videos(user_id, liked_at DESC);
        CREATE INDEX IF NOT EXISTS idx_videos_user_title ON videos(user_id, title);
        CREATE INDEX IF NOT EXISTS idx_videos_user_channel ON videos(user_id, channel_title);
    ");

    $userColumns = $pdo->query('PRAGMA table_info(users)')->fetchAll(PDO::FETCH_COLUMN, 1);
    if (!in_array('profile_picture_url', $userColumns, true)) {
        $pdo->exec('ALTER TABLE users ADD COLUMN profile_picture_url TEXT DEFAULT NULL');
    }

    return $pdo;
}

function httpRequest(string $url, string $method = 'GET', ?array $postFields = null, ?string $bearerToken = null): array {
    $ch = curl_init($url);
    $headers = [];

    if ($bearerToken) {
        $headers[] = 'Authorization: Bearer ' . $bearerToken;
    }

    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_TIMEOUT, 20);

    if ($method === 'POST') {
        curl_setopt($ch, CURLOPT_POST, true);
        if ($postFields !== null) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($postFields));
        }
    }

    if (!empty($headers)) {
        curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
    }

    $body = curl_exec($ch);
    $errno = curl_errno($ch);
    $error = curl_error($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    if ($errno !== 0) {
        return ['status' => 0, 'error' => "cURL error ($errno): $error", 'data' => null];
    }

    return [
        'status' => $status,
        'error' => null,
        'data' => json_decode($body, true),
        'raw' => $body
    ];
}

function getValidAccessToken(): ?string {
    if (empty($_SESSION['access_token'])) {
        return null;
    }

    if (!empty($_SESSION['expires_at']) && time() < ($_SESSION['expires_at'] - 60)) {
        return $_SESSION['access_token'];
    }

    if (empty($_SESSION['refresh_token'])) {
        return null;
    }

    $res = httpRequest('https://oauth2.googleapis.com/token', 'POST', [
        'client_id' => GOOGLE_CLIENT_ID,
        'client_secret' => GOOGLE_CLIENT_SECRET,
        'refresh_token' => $_SESSION['refresh_token'],
        'grant_type' => 'refresh_token',
    ]);

    if ($res['status'] === 200 && !empty($res['data']['access_token'])) {
        $_SESSION['access_token'] = $res['data']['access_token'];
        $_SESSION['expires_at'] = time() + (int) ($res['data']['expires_in'] ?? 3600);
        return $_SESSION['access_token'];
    }

    return null;
}
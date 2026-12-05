<?php
require_once __DIR__ . '/config.php';

header('Content-Type: application/json');

$userId = $_SESSION['user_id'] ?? null;
$token = getValidAccessToken();

if (!$userId || !$token) {
    http_response_code(401);
    echo json_encode(['ok' => false, 'authRequired' => true, 'error' => 'Google session expired. Click Reconnect Google.']);
    exit;
}

$mode = ($_GET['mode'] ?? 'quick') === 'full' ? 'full' : 'quick';
$pageToken = $_GET['pageToken'] ?? '';
$syncStart = $_GET['syncStart'] ?? gmdate('Y-m-d\TH:i:s\Z');

$url = 'https://www.googleapis.com/youtube/v3/playlistItems?' . http_build_query([
    'part' => 'snippet,contentDetails',
    'playlistId' => 'LL',
    'maxResults' => 50,
    'pageToken' => $pageToken,
]);

$res = httpRequest($url, 'GET', null, $token);

if ($res['error']) {
    http_response_code(500);
    echo json_encode(['ok' => false, 'error' => $res['error']]);
    exit;
}

if ($res['status'] === 401) {
    unset($_SESSION['access_token']);
    http_response_code(401);
    echo json_encode(['ok' => false, 'authRequired' => true, 'error' => 'OAuth token rejected. Please reconnect Google.']);
    exit;
}

if ($res['status'] !== 200 || empty($res['data'])) {
    $msg = $res['data']['error']['message'] ?? ('YouTube API error HTTP ' . $res['status']);
    http_response_code(500);
    echo json_encode(['ok' => false, 'error' => $msg]);
    exit;
}

$data = $res['data'];
$items = $data['items'] ?? [];
$nextPageToken = $data['nextPageToken'] ?? null;
$totalResults = (int) ($data['pageInfo']['totalResults'] ?? 0);

$db = getDB();
$checkStmt = $db->prepare('SELECT 1 FROM videos WHERE user_id = ? AND video_id = ?');
$upsertStmt = $db->prepare('
    INSERT OR REPLACE INTO videos
    (user_id, video_id, title, channel_title, description, thumbnail_url, liked_at, published_at, is_unavailable, synced_at)
    VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
');

$inserted = 0;
$stoppedEarly = false;

$db->beginTransaction();
try {
    foreach ($items as $item) {
        $snippet = $item['snippet'] ?? [];
        $content = $item['contentDetails'] ?? [];
        $videoId = $snippet['resourceId']['videoId'] ?? ($content['videoId'] ?? '');

        if ($videoId === '') {
            continue;
        }

        if ($mode === 'quick') {
            $checkStmt->execute([$userId, $videoId]);
            if ($checkStmt->fetchColumn()) {
                $stoppedEarly = true;
                break;
            }
        }

        $title = $snippet['title'] ?? 'Untitled';
        $channelTitle = $snippet['videoOwnerChannelTitle'] ?? '';
        $thumbs = $snippet['thumbnails'] ?? [];
        $thumbUrl = $thumbs['medium']['url'] ?? ($thumbs['default']['url'] ?? '');
        $isUnavailable = ($channelTitle === '' && ($title === 'Deleted video' || $title === 'Private video')) ? 1 : 0;

        if ($channelTitle === '') {
            $channelTitle = $isUnavailable ? 'Unavailable' : 'Unknown';
        }

        $upsertStmt->execute([
            $userId,
            $videoId,
            $title,
            $channelTitle,
            $snippet['description'] ?? '',
            $thumbUrl,
            $snippet['publishedAt'] ?? '',
            $content['videoPublishedAt'] ?? '',
            $isUnavailable,
            $syncStart,
        ]);

        $inserted++;
    }

    $done = ($stoppedEarly || !$nextPageToken);

    if ($done && $mode === 'full') {
        $del = $db->prepare('DELETE FROM videos WHERE user_id = ? AND synced_at < ?');
        $del->execute([$userId, $syncStart]);
    }

    if ($done) {
        $upd = $db->prepare('UPDATE users SET last_synced_at = ? WHERE user_id = ?');
        $upd->execute([gmdate('Y-m-d H:i:s'), $userId]);
    }

    $db->commit();
} catch (Throwable $e) {
    $db->rollBack();
    http_response_code(500);
    echo json_encode(['ok' => false, 'error' => 'DB error: ' . $e->getMessage()]);
    exit;
}

$countStmt = $db->prepare('SELECT COUNT(*) FROM videos WHERE user_id = ?');
$countStmt->execute([$userId]);
$totalInDb = (int) $countStmt->fetchColumn();

echo json_encode([
    'ok' => true,
    'inserted' => $inserted,
    'totalResults' => $totalResults,
    'nextPageToken' => $stoppedEarly ? null : $nextPageToken,
    'done' => $done,
    'stoppedEarly' => $stoppedEarly,
    'totalInDb' => $totalInDb,
]);
<?php
require_once __DIR__ . '/config.php';

$db = getDB();
$authError = null;

// Handle Logout / Disconnect
if (isset($_GET['logout'])) {
    session_destroy();
    setcookie('yt_likes_uid', '', time() - 3600, '/');
    header('Location: index.php');
    exit;
}

// Start OAuth Login
if (isset($_GET['login'])) {
    $state = bin2hex(random_bytes(16));
    $_SESSION['oauth_state'] = $state;
    $authUrl = 'https://accounts.google.com/o/oauth2/v2/auth?' . http_build_query([
        'client_id' => GOOGLE_CLIENT_ID,
        'redirect_uri' => GOOGLE_REDIRECT_URI,
        'response_type' => 'code',
        'scope' => 'openid profile https://www.googleapis.com/auth/youtube.readonly',
        'access_type' => 'offline',
        'prompt' => 'consent',
        'state' => $state,
    ]);
    header('Location: ' . $authUrl);
    exit;
}

// Handle OAuth Callback
if (isset($_GET['code'])) {
    if (empty($_GET['state']) || $_GET['state'] !== ($_SESSION['oauth_state'] ?? '')) {
        $authError = 'Invalid OAuth state. Please try connecting again.';
    } else {
        $tokenRes = httpRequest('https://oauth2.googleapis.com/token', 'POST', [
            'code' => $_GET['code'],
            'client_id' => GOOGLE_CLIENT_ID,
            'client_secret' => GOOGLE_CLIENT_SECRET,
            'redirect_uri' => GOOGLE_REDIRECT_URI,
            'grant_type' => 'authorization_code',
        ]);

        if ($tokenRes['error']) {
            $authError = $tokenRes['error'];
        } elseif ($tokenRes['status'] !== 200 || empty($tokenRes['data']['access_token'])) {
            $authError = $tokenRes['data']['error_description'] ?? 'Failed to exchange OAuth code.';
        } else {
            $accessToken = $tokenRes['data']['access_token'];
            $_SESSION['access_token'] = $accessToken;
            $_SESSION['expires_at'] = time() + (int) ($tokenRes['data']['expires_in'] ?? 3600);
            if (!empty($tokenRes['data']['refresh_token'])) {
                $_SESSION['refresh_token'] = $tokenRes['data']['refresh_token'];
            }

            // Identify YouTube channel for this account
            $chanRes = httpRequest('https://www.googleapis.com/youtube/v3/channels?part=snippet&mine=true', 'GET', null, $accessToken);
            if ($chanRes['status'] === 200 && !empty($chanRes['data']['items'][0])) {
                $ch = $chanRes['data']['items'][0];
                $uid = $ch['id'];
                $chTitle = $ch['snippet']['title'] ?? 'YouTube User';
            } else {
                $uid = 'default_user';
                $chTitle = 'YouTube User';
            }

            $profileRes = httpRequest('https://openidconnect.googleapis.com/v1/userinfo', 'GET', null, $accessToken);
            $profilePictureUrl = null;
            if ($profileRes['error'] || $profileRes['status'] !== 200 || !is_array($profileRes['data'])) {
                $_SESSION['profile_warning'] = 'Unable to load your Google profile picture. Reconnect Google to try again.';
            } else {
                $picture = $profileRes['data']['picture'] ?? '';
                $profilePictureUrl = is_string($picture)
                    && filter_var($picture, FILTER_VALIDATE_URL)
                    && parse_url($picture, PHP_URL_SCHEME) === 'https'
                    ? $picture
                    : '';
            }

            $stmt = $db->prepare('
                INSERT INTO users (user_id, channel_title, profile_picture_url) VALUES (?, ?, ?)
                ON CONFLICT(user_id) DO UPDATE SET
                    channel_title = excluded.channel_title,
                    profile_picture_url = COALESCE(excluded.profile_picture_url, users.profile_picture_url)
            ');
            $stmt->execute([$uid, $chTitle, $profilePictureUrl]);

            $_SESSION['user_id'] = $uid;
            setcookie('yt_likes_uid', $uid, time() + (86400 * 30), '/');
            header('Location: index.php');
            exit;
        }
    }
}

// Resolve active user (allows offline searching of local SQLite DB even after session closes)
$userId = $_SESSION['user_id'] ?? ($_COOKIE['yt_likes_uid'] ?? null);
$currentUser = null;
if ($userId) {
    $stmt = $db->prepare('SELECT * FROM users WHERE user_id = ?');
    $stmt->execute([$userId]);
    $currentUser = $stmt->fetch() ?: null;
}
$hasActiveToken = (getValidAccessToken() !== null) && !empty($_SESSION['user_id']);

// Query function shared by AJAX endpoint and initial render
function queryVideos(PDO $db, string $userId, array $params): array {
    $q = trim($params['q'] ?? '');
    $scope = $params['scope'] ?? 'title';
    $channel = trim($params['channel'] ?? '');
    $likedFrom = trim($params['liked_from'] ?? '');
    $likedTo = trim($params['liked_to'] ?? '');
    $pubFrom = trim($params['pub_from'] ?? '');
    $pubTo = trim($params['pub_to'] ?? '');
    $hideUnavailable = ($params['hide_unavailable'] ?? '1') === '1';
    $sort = $params['sort'] ?? 'liked_desc';
    $page = max(1, (int) ($params['page'] ?? 1));
    $perPage = 100;

    $where = ['user_id = ?'];
    $bindings = [$userId];

    if ($hideUnavailable) {
        $where[] = 'is_unavailable = 0';
    }

    if ($q !== '') {
        $terms = preg_split('/\s+/', $q, -1, PREG_SPLIT_NO_EMPTY);
        foreach ($terms as $term) {
            $like = '%' . $term . '%';
            if ($scope === 'all') {
                $where[] = '(title LIKE ? OR channel_title LIKE ? OR description LIKE ?)';
                $bindings[] = $like;
                $bindings[] = $like;
                $bindings[] = $like;
            } elseif ($scope === 'title_channel') {
                $where[] = '(title LIKE ? OR channel_title LIKE ?)';
                $bindings[] = $like;
                $bindings[] = $like;
            } else {
                $where[] = 'title LIKE ?';
                $bindings[] = $like;
            }
        }
    }

    if ($channel !== '') {
        $where[] = 'channel_title LIKE ?';
        $bindings[] = '%' . $channel . '%';
    }

    if ($likedFrom !== '') {
        $where[] = 'substr(liked_at, 1, 10) >= ?';
        $bindings[] = $likedFrom;
    }
    if ($likedTo !== '') {
        $where[] = 'substr(liked_at, 1, 10) <= ?';
        $bindings[] = $likedTo;
    }
    if ($pubFrom !== '') {
        $where[] = "published_at != '' AND substr(published_at, 1, 10) >= ?";
        $bindings[] = $pubFrom;
    }
    if ($pubTo !== '') {
        $where[] = "published_at != '' AND substr(published_at, 1, 10) <= ?";
        $bindings[] = $pubTo;
    }

    $orderMap = [
        'liked_desc' => 'liked_at DESC',
        'liked_asc'  => 'liked_at ASC',
        'pub_desc'   => 'published_at DESC, liked_at DESC',
        'pub_asc'    => 'published_at ASC, liked_at DESC',
        'title_asc'  => 'title COLLATE NOCASE ASC',
    ];
    $orderBy = $orderMap[$sort] ?? 'liked_at DESC';
    $whereSql = implode(' AND ', $where);

    $countStmt = $db->prepare("SELECT COUNT(*) FROM videos WHERE $whereSql");
    $countStmt->execute($bindings);
    $total = (int) $countStmt->fetchColumn();

    $totalAllStmt = $db->prepare('SELECT COUNT(*) FROM videos WHERE user_id = ?');
    $totalAllStmt->execute([$userId]);
    $totalAll = (int) $totalAllStmt->fetchColumn();

    $totalPages = max(1, (int) ceil($total / $perPage));
    $page = min($page, $totalPages);
    $offset = ($page - 1) * $perPage;

    $sql = "SELECT video_id, title, channel_title, thumbnail_url, liked_at, published_at, is_unavailable
            FROM videos WHERE $whereSql ORDER BY $orderBy LIMIT $perPage OFFSET $offset";
    $stmt = $db->prepare($sql);
    $stmt->execute($bindings);

    return [
        'videos' => $stmt->fetchAll(),
        'total' => $total,
        'totalAll' => $totalAll,
        'page' => $page,
        'totalPages' => $totalPages,
    ];
}

// AJAX Search Endpoint
if (isset($_GET['ajax']) && $currentUser) {
    header('Content-Type: application/json');
    echo json_encode(queryVideos($db, $currentUser['user_id'], $_GET));
    exit;
}

$initialData = $currentUser
    ? queryVideos($db, $currentUser['user_id'], $_GET)
    : ['videos' => [], 'total' => 0, 'totalAll' => 0, 'page' => 1, 'totalPages' => 1];

$channels = [];
if ($currentUser) {
    $chStmt = $db->prepare('SELECT DISTINCT channel_title FROM videos WHERE user_id = ? AND is_unavailable = 0 ORDER BY channel_title COLLATE NOCASE ASC');
    $chStmt->execute([$currentUser['user_id']]);
    $channels = $chStmt->fetchAll(PDO::FETCH_COLUMN);
}
$profileWarning = $_SESSION['profile_warning'] ?? null;
unset($_SESSION['profile_warning']);
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>LikedIndex</title>
<style>
  *, *::before, *::after { box-sizing: border-box; }
  body {
    margin: 0;
    background: #121212;
    color: #e5e5e5;
    font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, Inter, sans-serif;
    font-size: 14px;
    line-height: 1.45;
  }
  a { color: inherit; text-decoration: none; }
  .wrap {
    max-width: 1120px;
    margin: 0 auto;
    padding: 28px 20px 60px;
  }

  /* Header */
  .topbar {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 12px;
    padding-bottom: 18px;
    border-bottom: 1px solid #262626;
    margin-bottom: 20px;
    flex-wrap: wrap;
  }
  .brand {
    font-family: monospace;
    font-size: 22.4px;
    font-weight: 700;
    letter-spacing: -0.02em;
    color: #c50000;
  }
  .top-actions {
    display: flex;
    align-items: center;
    gap: 8px;
    flex-wrap: wrap;
  }

  /* Badges & Buttons */
  .badge {
    display: inline-flex;
    align-items: center;
    padding: 4px 10px;
    border-radius: 5px;
    font-size: 12px;
    font-weight: 500;
    border: 1px solid transparent;
  }
  .badge-purple { background: #261b3a; color: #c4b5fd; border-color: #4c1d95; }
  .badge-blue { background: #17253b; color: #93c5fd; border-color: #1e3a8a; }
  .badge-gray { background: #1f1f1f; color: #a3a3a3; border-color: #333; }
  .account-badge { gap: 6px; }
  .profile-icon { width: 16px; height: 16px; flex: 0 0 16px; }

  .btn {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    padding: 7px 13px;
    border-radius: 6px;
    font-size: 13px;
    font-weight: 500;
    cursor: pointer;
    border: 1px solid #333;
    background: #222;
    color: #e5e5e5;
    transition: background 0.12s, border-color 0.12s;
  }
  .btn:hover:not(:disabled) { background: #2a2a2a; border-color: #444; }
  .btn:disabled { opacity: 0.45; cursor: not-allowed; }
  .btn-primary { background: #2563eb; border-color: #2563eb; color: #fff; }
  .btn-primary:hover:not(:disabled) { background: #1d4ed8; border-color: #1d4ed8; }
  .btn-danger { background: #2a1618; border-color: #5b2226; color: #fca5a5; }
  .btn-danger:hover:not(:disabled) { background: #3b1d20; }
  .btn-sm { padding: 5px 11px; font-size: 12px; }

  /* Sync Panel */
  .sync-box {
    border: 1px dashed #333;
    background: #171717;
    border-radius: 8px;
    padding: 16px 18px;
    margin-bottom: 16px;
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 14px;
    flex-wrap: wrap;
  }
  .sync-info {
    font-size: 13px;
    color: #a3a3a3;
  }
  .sync-info strong { color: #e5e5e5; }
  .sync-controls { display: flex; gap: 8px; align-items: center; flex-wrap: wrap; }
  .progress-wrap {
    width: 100%;
    margin-top: 8px;
    display: none;
  }
  .progress-track {
    width: 100%;
    height: 6px;
    background: #262626;
    border-radius: 99px;
    overflow: hidden;
    margin-top: 6px;
  }
  .progress-fill {
    height: 100%;
    width: 0%;
    background: #2563eb;
    transition: width 0.15s;
  }

  /* Filter Controls */
  .filters {
    display: flex;
    flex-direction: column;
    gap: 10px;
    margin-bottom: 16px;
  }
  .input, select {
    background: #181818;
    border: 1px solid #2e2e2e;
    color: #e5e5e5;
    border-radius: 6px;
    padding: 9px 12px;
    font-size: 13px;
    font-family: inherit;
    outline: none;
  }
  .input:focus, select:focus { border-color: #3b82f6; }
  .search-main { width: 100%; font-size: 14px; padding: 10px 14px; }
  .filter-row {
    display: flex;
    gap: 8px;
    flex-wrap: wrap;
    align-items: center;
  }
  .filter-row .input, .filter-row select { padding: 7px 10px; font-size: 12px; }
  .filter-label { font-size: 11px; color: #737373; text-transform: uppercase; letter-spacing: 0.04em; }
  .check-label {
    display: inline-flex;
    align-items: center;
    gap: 6px;
    font-size: 12px;
    color: #a3a3a3;
    cursor: pointer;
    user-select: none;
    margin-left: 4px;
  }

  /* Table */
  .card {
    background: #181818;
    border: 1px solid #2a2a2a;
    border-radius: 8px;
    overflow: hidden;
  }
  .table-head, .row {
    display: grid;
    grid-template-columns: 1fr 110px 110px 148px;
    align-items: center;
    gap: 12px;
    padding: 11px 16px;
  }
  .table-head {
    background: #1f1f1f;
    border-bottom: 1px solid #2a2a2a;
    font-size: 11px;
    font-weight: 600;
    color: #737373;
    text-transform: uppercase;
    letter-spacing: 0.05em;
  }
  .row {
    border-bottom: 1px solid #242424;
    transition: background 0.1s;
  }
  .row:last-child { border-bottom: none; }
  .row:hover { background: #1e1e1e; }

  .vid-cell {
    display: flex;
    align-items: center;
    gap: 12px;
    min-width: 0;
  }
  .thumb {
    width: 80px;
    height: 45px;
    border-radius: 4px;
    object-fit: cover;
    background: #262626;
    flex-shrink: 0;
    border: 1px solid #2e2e2e;
  }
  .vid-meta { min-width: 0; }
  .vid-title {
    display: block;
    font-weight: 600;
    color: #f3f4f6;
    white-space: nowrap;
    overflow: hidden;
    text-overflow: ellipsis;
    margin-bottom: 4px;
  }
  .vid-title:hover { color: #60a5fa; }
  .vid-tags {
    display: flex;
    align-items: center;
    gap: 6px;
    flex-wrap: wrap;
  }
  .tag {
    font-size: 11px;
    font-weight: bold;
    padding: 2px 7px;
    border-radius: 4px;
    background: #b60000;
    border: 1px solid #333;
    color: #ffefef;
    cursor: pointer;
  }
  .tag:hover { border-color: #525252; color: #e5e5e5; }
  .tag-warn { background: #2b1d12; border-color: #5c3a1e; color: #fdba74; cursor: default; }

  .date-col {
    font-size: 12px;
    color: #9ca3af;
    font-variant-numeric: tabular-nums;
  }
  .act-col {
    display: flex;
    gap: 6px;
    justify-content: flex-end;
  }

  .empty {
    padding: 44px 20px;
    text-align: center;
    color: #737373;
  }
  .error-banner {
    background: #2a1618;
    border: 1px solid #5b2226;
    color: #fca5a5;
    padding: 10px 14px;
    border-radius: 6px;
    margin-bottom: 16px;
    font-size: 13px;
  }

  .pager {
    display: flex;
    align-items: center;
    justify-content: space-between;
    margin-top: 14px;
    font-size: 12px;
    color: #888;
  }
  .pager-btns { display: flex; gap: 6px; }

  @media (max-width: 760px) {
    .table-head { display: none; }
    .row {
      grid-template-columns: 1fr;
      gap: 8px;
    }
    .act-col { justify-content: flex-start; }
  }
</style>
</head>
<body>
<div class="wrap">
  <div class="topbar">
    <div class="brand">▶ LikedIndex</div>
    <div class="top-actions">
      <?php if ($currentUser): ?>
        <span class="badge badge-purple" id="dbCountBadge">Saved: <?= number_format($initialData['totalAll']) ?></span>
        <span class="badge badge-blue account-badge">
          <?php if (!empty($currentUser['profile_picture_url'])): ?>
            <img class="profile-icon" src="<?= htmlspecialchars($currentUser['profile_picture_url'], ENT_QUOTES, 'UTF-8') ?>" alt="" referrerpolicy="no-referrer">
          <?php else: ?>
          <svg class="profile-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
            <circle cx="12" cy="8" r="4"></circle>
            <path d="M4.5 20a7.5 7.5 0 0 1 15 0"></path>
          </svg>
          <?php endif; ?>
          <span>Channel: <?= htmlspecialchars($currentUser['channel_title']) ?></span>
        </span>
        <?php if (!$hasActiveToken): ?>
          <a href="?login=1" class="btn btn-primary btn-sm">Reconnect Google</a>
        <?php endif; ?>
        <a href="?logout=1" class="btn btn-sm">Disconnect</a>
      <?php else: ?>
        <a href="?login=1" class="btn btn-primary btn-sm">Connect Google Account</a>
      <?php endif; ?>
    </div>
  </div>

  <?php if ($profileWarning): ?>
    <div class="error-banner"><?= htmlspecialchars($profileWarning) ?></div>
  <?php endif; ?>

  <?php if ($authError): ?>
    <div class="error-banner"><?= htmlspecialchars($authError) ?></div>
  <?php endif; ?>

  <?php if (!$currentUser): ?>
    <div class="card">
      <div class="empty">
        <p style="margin:0 0 14px;color:#d4d4d4;">Connect your YouTube account to sync your Liked Videos into a fast local database.</p>
        <a href="?login=1" class="btn btn-primary">Connect Google Account</a>
      </div>
    </div>
  <?php else: ?>

    <div class="sync-box">
      <div class="sync-info">
        <strong>YouTube Sync</strong> &middot;
        Last synced: <span id="lastSyncedText"><?= $currentUser['last_synced_at'] ? htmlspecialchars($currentUser['last_synced_at']) . ' UTC' : 'Never' ?></span>
      </div>
      <div class="sync-controls">
        <?php if ($hasActiveToken): ?>
          <button class="btn btn-primary btn-sm" id="btnQuickSync" onclick="startSync('quick')">Sync New</button>
          <button class="btn btn-sm" id="btnFullSync" onclick="startSync('full')">Full Sync (All)</button>
        <?php else: ?>
          <a href="?login=1" class="btn btn-primary btn-sm">Reconnect Google to Sync</a>
        <?php endif; ?>
      </div>
      <div class="progress-wrap" id="progressWrap">
        <div style="display:flex;justify-content:space-between;font-size:12px;color:#a3a3a3;">
          <span id="progressText">Starting sync...</span>
          <span id="progressPct">0%</span>
        </div>
        <div class="progress-track"><div class="progress-fill" id="progressFill"></div></div>
      </div>
    </div>

    <div class="filters">
      <input
        type="text"
        id="qInput"
        class="input search-main"
        placeholder="Filter videos by title (e.g. dexter)..."
        value="<?= htmlspecialchars($_GET['q'] ?? '') ?>"
        autocomplete="off"
      >
      <div class="filter-row">
        <select id="scopeSelect" title="Search scope">
          <option value="title">Title only</option>
          <option value="title_channel">Title + Channel</option>
          <option value="all">Title + Desc</option>
        </select>

        <input type="text" id="channelInput" class="input" list="channelList" placeholder="Channel name..." style="width:170px;">
        <datalist id="channelList">
          <?php foreach ($channels as $ch): ?>
            <option value="<?= htmlspecialchars($ch) ?>">
          <?php endforeach; ?>
        </datalist>

        <span class="filter-label">Liked:</span>
        <input type="date" id="likedFrom" class="input" title="Liked from">
        <input type="date" id="likedTo" class="input" title="Liked to">

        <span class="filter-label">Uploaded:</span>
        <input type="date" id="pubFrom" class="input" title="Uploaded from">
        <input type="date" id="pubTo" class="input" title="Uploaded to">

        <select id="sortSelect">
          <option value="liked_desc">Newest Liked</option>
          <option value="liked_asc">Oldest Liked</option>
          <option value="pub_desc">Newest Uploaded</option>
          <option value="pub_asc">Oldest Uploaded</option>
          <option value="title_asc">Title A–Z</option>
        </select>

        <label class="check-label">
          <input type="checkbox" id="hideUnavailable" checked> Hide deleted/private
        </label>

        <button class="btn btn-sm" type="button" onclick="resetFilters()" style="margin-left:auto;">Reset</button>
      </div>
    </div>

    <div class="card">
      <div class="table-head">
        <div>Video / Channel</div>
        <div>Liked</div>
        <div>Uploaded</div>
        <div style="text-align:right;">Action</div>
      </div>
      <div id="videoRows">
        <?php if (empty($initialData['videos'])): ?>
          <div class="empty">No videos found. Click <strong>Sync New</strong> or <strong>Full Sync (All)</strong> above to fetch your liked videos.</div>
        <?php else: ?>
          <?php foreach ($initialData['videos'] as $v): ?>
            <?php
              $ytUrl = 'https://www.youtube.com/watch?v=' . rawurlencode($v['video_id']);
              $likedDate = substr($v['liked_at'], 0, 10);
              $pubDate = $v['published_at'] ? substr($v['published_at'], 0, 10) : '—';
            ?>
            <div class="row">
              <div class="vid-cell">
                <?php if ($v['thumbnail_url']): ?>
                  <img class="thumb" src="<?= htmlspecialchars($v['thumbnail_url']) ?>" loading="lazy" alt="">
                <?php else: ?>
                  <div class="thumb"></div>
                <?php endif; ?>
                <div class="vid-meta">
                  <a class="vid-title" href="<?= htmlspecialchars($ytUrl) ?>" target="_blank" rel="noopener"><?= htmlspecialchars($v['title']) ?></a>
                  <div class="vid-tags">
                    <span class="tag" onclick="filterByChannel(this.dataset.ch)" data-ch="<?= htmlspecialchars($v['channel_title']) ?>"><?= htmlspecialchars($v['channel_title']) ?></span>
                    <?php if ($v['is_unavailable']): ?>
                      <span class="tag tag-warn">Unavailable</span>
                    <?php endif; ?>
                  </div>
                </div>
              </div>
              <div class="date-col"><?= htmlspecialchars($likedDate) ?></div>
              <div class="date-col"><?= htmlspecialchars($pubDate) ?></div>
              <div class="act-col">
                <a class="btn btn-primary btn-sm" href="<?= htmlspecialchars($ytUrl) ?>" target="_blank" rel="noopener">Watch</a>
                <button class="btn btn-sm" type="button" onclick="copyUrl(this, '<?= htmlspecialchars($ytUrl, ENT_QUOTES) ?>')">Copy</button>
              </div>
            </div>
          <?php endforeach; ?>
        <?php endif; ?>
      </div>
    </div>

    <div class="pager">
      <div id="resultSummary">Showing <?= count($initialData['videos']) ?> of <?= number_format($initialData['total']) ?> matching videos</div>
      <div class="pager-btns">
        <button class="btn btn-sm" id="btnPrev" onclick="changePage(-1)" <?= $initialData['page'] <= 1 ? 'disabled' : '' ?>>Prev</button>
        <span id="pageLabel" style="padding:5px 8px;">Page <?= $initialData['page'] ?> / <?= $initialData['totalPages'] ?></span>
        <button class="btn btn-sm" id="btnNext" onclick="changePage(1)" <?= $initialData['page'] >= $initialData['totalPages'] ? 'disabled' : '' ?>>Next</button>
      </div>
    </div>

  <?php endif; ?>
</div>

<?php if ($currentUser): ?>
<script>
let currentPage = <?= (int) $initialData['page'] ?>;
let totalPages = <?= (int) $initialData['totalPages'] ?>;
let debounceTimer = null;
let syncing = false;

const els = {
  q: document.getElementById('qInput'),
  scope: document.getElementById('scopeSelect'),
  channel: document.getElementById('channelInput'),
  likedFrom: document.getElementById('likedFrom'),
  likedTo: document.getElementById('likedTo'),
  pubFrom: document.getElementById('pubFrom'),
  pubTo: document.getElementById('pubTo'),
  sort: document.getElementById('sortSelect'),
  hideUnavail: document.getElementById('hideUnavailable'),
  rows: document.getElementById('videoRows'),
  summary: document.getElementById('resultSummary'),
  pageLabel: document.getElementById('pageLabel'),
  btnPrev: document.getElementById('btnPrev'),
  btnNext: document.getElementById('btnNext'),
};

function esc(str) {
  const d = document.createElement('div');
  d.textContent = str ?? '';
  return d.innerHTML;
}

async function fetchResults(page = 1) {
  currentPage = page;
  const params = new URLSearchParams({
    ajax: '1',
    q: els.q.value.trim(),
    scope: els.scope.value,
    channel: els.channel.value.trim(),
    liked_from: els.likedFrom.value,
    liked_to: els.likedTo.value,
    pub_from: els.pubFrom.value,
    pub_to: els.pubTo.value,
    sort: els.sort.value,
    hide_unavailable: els.hideUnavail.checked ? '1' : '0',
    page: String(currentPage),
  });

  const res = await fetch('index.php?' + params.toString());
  const data = await res.json();
  renderVideos(data);
}

function renderVideos(data) {
  totalPages = data.totalPages || 1;
  currentPage = data.page || 1;
  document.getElementById('dbCountBadge').textContent = 'Saved: ' + Number(data.totalAll).toLocaleString();
  els.summary.textContent = `Showing ${data.videos.length} of ${Number(data.total).toLocaleString()} matching videos`;
  els.pageLabel.textContent = `Page ${currentPage} / ${totalPages}`;
  els.btnPrev.disabled = currentPage <= 1;
  els.btnNext.disabled = currentPage >= totalPages;

  if (!data.videos.length) {
    els.rows.innerHTML = '<div class="empty">No videos match your current filters.</div>';
    return;
  }

  els.rows.innerHTML = data.videos.map(v => {
    const ytUrl = 'https://www.youtube.com/watch?v=' + encodeURIComponent(v.video_id);
    const likedDate = (v.liked_at || '').slice(0, 10) || '—';
    const pubDate = (v.published_at || '').slice(0, 10) || '—';
    const thumb = v.thumbnail_url
      ? `<img class="thumb" src="${esc(v.thumbnail_url)}" loading="lazy" alt="">`
      : `<div class="thumb"></div>`;
    const warn = Number(v.is_unavailable) === 1 ? '<span class="tag tag-warn">Unavailable</span>' : '';

    return `
      <div class="row">
        <div class="vid-cell">
          ${thumb}
          <div class="vid-meta">
            <a class="vid-title" href="${ytUrl}" target="_blank" rel="noopener">${esc(v.title)}</a>
            <div class="vid-tags">
              <span class="tag" onclick="filterByChannel(this.dataset.ch)" data-ch="${esc(v.channel_title)}">${esc(v.channel_title)}</span>
              ${warn}
            </div>
          </div>
        </div>
        <div class="date-col">${esc(likedDate)}</div>
        <div class="date-col">${esc(pubDate)}</div>
        <div class="act-col">
          <a class="btn btn-primary btn-sm" href="${ytUrl}" target="_blank" rel="noopener">Watch</a>
          <button class="btn btn-sm" type="button" onclick="copyUrl(this, '${ytUrl}')">Copy</button>
        </div>
      </div>
    `;
  }).join('');
}

function scheduleSearch() {
  clearTimeout(debounceTimer);
  debounceTimer = setTimeout(() => fetchResults(1), 150);
}

[els.q, els.channel].forEach(el => el.addEventListener('input', scheduleSearch));
[els.scope, els.likedFrom, els.likedTo, els.pubFrom, els.pubTo, els.sort, els.hideUnavail]
  .forEach(el => el.addEventListener('change', () => fetchResults(1)));

function filterByChannel(name) {
  els.channel.value = name;
  fetchResults(1);
}

function resetFilters() {
  els.q.value = '';
  els.scope.value = 'title';
  els.channel.value = '';
  els.likedFrom.value = '';
  els.likedTo.value = '';
  els.pubFrom.value = '';
  els.pubTo.value = '';
  els.sort.value = 'liked_desc';
  els.hideUnavail.checked = true;
  fetchResults(1);
}

function changePage(delta) {
  const next = currentPage + delta;
  if (next >= 1 && next <= totalPages) {
    fetchResults(next);
    window.scrollTo({ top: 0, behavior: 'smooth' });
  }
}

function copyUrl(btn, url) {
  navigator.clipboard.writeText(url).then(() => {
    const prev = btn.textContent;
    btn.textContent = 'Copied';
    setTimeout(() => { btn.textContent = prev; }, 1000);
  });
}

async function startSync(mode) {
  if (syncing) return;
  syncing = true;

  const btnQuick = document.getElementById('btnQuickSync');
  const btnFull = document.getElementById('btnFullSync');
  const pWrap = document.getElementById('progressWrap');
  const pText = document.getElementById('progressText');
  const pPct = document.getElementById('progressPct');
  const pFill = document.getElementById('progressFill');

  if (btnQuick) btnQuick.disabled = true;
  if (btnFull) btnFull.disabled = true;
  pWrap.style.display = 'block';
  pFill.style.width = '2%';

  let pageToken = '';
  let fetchedSoFar = 0;
  const syncStart = new Date().toISOString().slice(0, 19) + 'Z';

  try {
    while (true) {
      const qs = new URLSearchParams({ mode, pageToken, syncStart });
      const res = await fetch('sync.php?' + qs.toString());
      const data = await res.json();

      if (!res.ok || !data.ok) {
        pText.textContent = 'Error: ' + (data.error || 'Sync failed');
        if (data.authRequired) {
          setTimeout(() => location.reload(), 1200);
        }
        break;
      }

      fetchedSoFar += data.inserted;
      const totalEst = data.totalResults || fetchedSoFar || 1;
      const pct = data.done ? 100 : Math.min(99, Math.round((fetchedSoFar / totalEst) * 100));
      pFill.style.width = pct + '%';
      pPct.textContent = pct + '%';
      pText.textContent = data.done
        ? `Done. ${Number(data.totalInDb).toLocaleString()} videos saved locally.`
        : `Syncing... ${fetchedSoFar.toLocaleString()} / ~${totalEst.toLocaleString()} fetched`;

      document.getElementById('dbCountBadge').textContent = 'Saved: ' + Number(data.totalInDb).toLocaleString();

      if (data.done || !data.nextPageToken) {
        document.getElementById('lastSyncedText').textContent = 'Just now';
        await fetchResults(1);
        break;
      }

      pageToken = data.nextPageToken;
    }
  } catch (err) {
    pText.textContent = 'Network error: ' + err.message;
  } finally {
    syncing = false;
    if (btnQuick) btnQuick.disabled = false;
    if (btnFull) btnFull.disabled = false;
  }
}
</script>
<?php endif; ?>
</body>
</html>
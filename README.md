<div align="center">

# LikedIndex

**A PHP + SQLite YouTube Liked Videos indexer and instant search utility for XAMPP / localhost.**

![PHP](https://img.shields.io/badge/PHP-8.x-777BB4?style=flat-square&logo=php&logoColor=white)
![SQLite](https://img.shields.io/badge/Database-SQLite-003B57?style=flat-square&logo=sqlite&logoColor=white)
![YouTube API](https://img.shields.io/badge/API-YouTube%20Data%20v3-FF0000?style=flat-square&logo=youtube&logoColor=white)
![Apache](https://img.shields.io/badge/Server-Apache%20%2F%20XAMPP-D22128?style=flat-square&logo=apache&logoColor=white)
![License](https://img.shields.io/badge/License-MIT-success?style=flat-square)

<br>

<img width="1183" height="755" alt="image" src="https://github.com/user-attachments/assets/b12e35ad-a02e-466a-a25e-58c7060eaa15" />


</div>

---

## // Features

* **Local Cache, Instant Search:** Syncs up to 5,000 liked videos from YouTube into a local `likes.sqlite` database. Searching and filtering run locally in milliseconds with zero API quota usage.

* **Multi-Filter Querying:** Search by title, channel, or description; filter by channel tag, liked date range, or original upload date; sort and hide deleted/private placeholders.


---

## // Directory Setup

Create `C:\xampp\htdocs\yt-likes\` and place the project files inside:

```text
C:\xampp\htdocs\yt-likes\
├── index.php          # OAuth flow, search/filter UI, and AJAX query endpoint
├── sync.php           # Chunked YouTube playlistItems sync endpoint
├── config.php         # Database schema, cURL helper, and credentials loader
├── credentials.txt    # Your Google OAuth Client ID & Secret
└── likes.sqlite       # Auto-generated on first run
```

---

## // Setup Guide

### 1. Enable PHP Extensions (XAMPP)
Open **XAMPP Control Panel → Apache → Config → PHP (`php.ini`)** and make sure these two lines are uncommented (no leading `;`):

```ini
extension=curl
extension=pdo_sqlite
```

Restart Apache if you made changes.

### 2. Create Google OAuth Credentials
Because a user's Liked Videos playlist is private, you need your own free Google Cloud OAuth credentials:

1. Open the [Google Cloud Console](https://console.cloud.google.com/) and create a new project.
2. Go to **APIs & Services → Library**, search for **YouTube Data API v3**, and click **Enable**.
3. Go to **APIs & Services → OAuth consent screen**:
   * Select **External** and fill in the required app name/email fields.
   * Leave the app in **Testing** mode and add your Gmail address under **Test users**.
<img width="594" height="483" alt="image" src="https://github.com/user-attachments/assets/b790b6cf-f50a-4d2e-8c16-cc57e545c56a" />
<br>
4. Go to **APIs & Services → Credentials → + Create Credentials → OAuth client ID**:
   * Application type: **Web application**
   * Authorized redirect URIs:
     ```text
     http://localhost/yt-likes/index.php
     ```
5. Copy your **Client ID** and **Client Secret**.

### 3. Configure `credentials.txt`
Modify `credentials.txt` in the project root and paste your keys:

```ini
CLIENT_ID=your-client-id.apps.googleusercontent.com
CLIENT_SECRET=your-client-secret
REDIRECT_URI=http://localhost/yt-likes/index.php
```

> **Note:** rename `credentials_SETUP.txt` to `credentials.txt`.

---

## // Usage

1. Start **Apache** in XAMPP and visit `http://localhost/yt-likes/index.php`.
2. Click **Connect Google Account** and authorize read-only YouTube access.
3. Click **Full Sync (All)** to pull your liked video history into `likes.sqlite`.
4. Use **Sync New** later to pull only recent likes. Once synced, searching works locally even if your Google OAuth session expires.

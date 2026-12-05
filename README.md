# Azenta

Azenta is a PHP and MySQL work management application with a signed Android client. Both clients use the same HTTPS application, accounts, authorization checks, files and database. Manrope is bundled from a single licensed font source for web screens and native Android controls. The Android client parses server-rendered workspace forms and records, then constructs Android views for navigation, text, lists, progress, input and actions. It uses native HTTP, private session storage, document selection, notification channels and APK updates.

## Visibility

| View | Available work |
| --- | --- |
| Employee | Owned objectives, objectives containing an assigned task, progress and version history for those objectives |
| Team lead through general manager | The same view expanded recursively to direct and indirect reports. Managers can assign work and review objectives they oversee |
| Organization admin | Organization objectives, directory, invitations, roles, reporting lines and membership controls |
| Platform administrator | License, expiry and seat administration across organizations. Workspace access continues to follow the account's own organization |
| Workspace conversation and meetings | Visible to the whole organization |
| Direct conversation | Visible to its two participants |

Objective pages explain their audience. All participants on an objective can read its tasks and submit documents. The accountable owner and reporting managers record numeric results and make review decisions. Membership changes apply on the next request. All dates and meetings use UTC.

## Run on a workstation

With Docker Compose, create a private `.env` with random `DB_PASSWORD` and `DB_ROOT_PASSWORD` values and `COOKIE_SECURE=0` for local HTTP. Run `docker compose up --build -d` and open `http://localhost:8080`. MySQL initializes the numbered migrations on the first empty volume. Keep the database volume and the private document volume together when backing up. Set secure cookies on HTTPS installations.

Registration creates a 14-day, 15-seat trial. The administrator copies invitations to colleagues. Account recovery uses a single-use recovery code shown at registration. Licenses are manually issued by the platform administrator. Billing collection, email delivery and hosted video bridges require separate integrations.

## MilesWeb deployment

1. In Cloudflare, create the A record for `azenta.ashki.in` using the address assigned by MilesWeb. Confirm that HTTPS for that hostname validates at the origin. If proxying through Cloudflare, configure Full (strict).
2. Create a dedicated MySQL database and database user. The migration account needs table, index, foreign key and trigger permissions. Use MySQL 8.4 or a compatible server supporting `CREATE TRIGGER IF NOT EXISTS`. The web runtime requires PHP 8.2+ with PDO MySQL and sessions. Set upload and POST limits to at least 8 MB and 9 MB respectively.
3. In the hosting account, create `~/azenta/shared/documents` and `~/azenta/releases`. Place a private copy of `config.example.php` at `~/azenta/shared/config.php`, set the actual database details, and make the documents directory writable by the PHP process. Keep these outside the document root. Restrict private files and directories to the hosting account and its PHP process.
4. Configure the MilesWeb subdomain to serve **only** `~/azenta/current/public`. The release workflow creates the current symlink. When the hosting panel requires an existing directory, stage the first release in its own private directory and create the current symlink first. Preserve any pre-existing site until its owner confirms the document root. The job uses SSH, GNU mv, tar, symlinks and PHP CLI on the host.
5. Install bin/receive-release.sh at ~/azenta/shared/receive-release.sh and make it executable. Add a dedicated SSH deployment public key with restrict and a forced command pointing to that absolute script path. In GitHub's production environment, set `AZENTA_SSH_KEY` to the corresponding private key and `AZENTA_KNOWN_HOSTS` to the pinned SSH known-hosts entry. Repository signing secrets are listed below.
6. Push to `main`. The workflow tests using an isolated MySQL 8.4 service, builds Android, runs forward migrations in the staged release, activates it with a symlink swap, then requests the public health endpoint. Verify the new APK manifest and sign in on a device. A health-check failure after activation requires inspection or rollback. Restore the previous symlink only when the migrated schema remains compatible. Back up and restore-test MySQL, documents, configuration and the signing key before onboarding real organizations.
7. After verifying the first platform operator's identity, run `php bin/platform-admin.php USER_ID` in the active release. New workspace registrations have organization-level access.

When MilesWeb keeps a fixed subdomain directory, copy `bin/milesweb-entry.php` into that directory as `index.php`. Keep the release tree under `~/azenta`. Enable rewriting in the subdomain's `.htaccess` and direct the public asset paths to that entry point:

```apache
RewriteEngine On
RewriteRule ^(mark\.svg|live\.js|workspace\.css|fonts/Manrope\.ttf|android/(release\.json|azenta-[0-9]+\.apk))$ index.php [L]
```

## Chat and Android notifications

The foreground chat uses incremental authenticated requests, retries with a per-message idempotency key, and fetches older history on demand. Optional Pusher Channels credentials in the private config enable private WebSocket signals. Chat text stays in MySQL. An interrupted WebSocket connection falls back to five-second checks.

Native notifications cover assigned objectives, tasks, workspace chat, direct messages and new meetings. Tapping a notification opens its destination. Periodic Android jobs synchronize activity with the user's signed-in session. Android controls when periodic jobs run. An optional Firebase build adds background wake-up signals.

To enable Firebase, register the package `in.ashki.azenta`. Provide a Firebase Android resource XML with `google_app_id`, `google_api_key`, `gcm_defaultSenderId` and `project_id` from that project. Supply it as `android/firebase-config.xml` for a local build or as base64 in the repository secret `AZENTA_FIREBASE_XML_B64`. Use a restricted Android API key for the package and signing certificate. Enable the FCM HTTP v1 API, store the server service-account JSON outside the web root, and reference it in the private config. Schedule `php ~/azenta/current/bin/push.php` every minute. The worker sends a wake-up signal and retains pending delivery work on transient errors. Delivery latency depends on the scheduler, network and Android power management.

## Android OTA releases

Use Java 17, Android SDK 35 and Gradle 8.9. `gradle -p android assembleDebug` builds a separate test package. Production builds use the long-lived Azenta signing key. Supply `AZENTA_KEYSTORE_B64` and `AZENTA_STORE_PASSWORD` as GitHub repository secrets. The keystore alias is `azenta`. Keep a recoverable private backup of the key and password. Never commit these files.

The workflow increments the version code, publishes a signed APK and its SHA-256 manifest under `/android/`. On launch, the release client checks for a newer version, verifies the digest, package name, version code and signing certificate, and opens the Android installer. The device owner approves installation. Changes to server-rendered screens are available on the next navigation or reload. Release counters must always exceed every previously distributed code, including after moving the workflow to another repository.

## Verification

The workflow runs `tests/workspace.py` through the real HTTP endpoints on a disposable database. It covers two organizations, manager/employee visibility, private chat isolation, idempotent sending, progress permissions and native alert records. The test writes synthetic accounts and work items. Run it only on a disposable instance listening on port 8890. Device delivery testing requires a working HTTPS origin, a signed-in Android device and the notification permission.


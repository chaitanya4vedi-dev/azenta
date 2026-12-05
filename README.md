# Azenta

Azenta is a PHP and MySQL work management application with a signed native Android client. Both clients use the same HTTPS application, accounts, authorization checks, files and database. Manrope is bundled from a single font source for web screens and native Android controls. The Android app uses native Java views and HTTP JSON endpoints; it does not embed a browser. It keeps only the signed-in session, notification cursor and UI preferences on the device.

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

Foreground chat uses incremental authenticated requests, retries with a per-message idempotency key, and fetches older history on demand. Optional Pusher Channels credentials enable private WebSocket signals on the web. Android uses FCM to accelerate incoming chat and inbox refreshes. Open conversations check for updates every 2.5 seconds when a signal is delayed or unavailable.

The MilesWeb PHP application and MySQL-compatible database store accounts, objectives, tasks, messages, documents, meetings and activity. The server sends a high-priority, data-only FCM signal with a generic alert type and routing metadata. Android posts the native alert immediately on receipt for the matching signed-in account. It then fetches missed events from Azenta’s authenticated inbox. Chat content stays in MySQL. On Android 13+, Azenta asks for notification permission after sign-in. Android manages separate work, chat and meeting channels.

To enable FCM, register package `in.ashki.azenta` in Firebase and set the release secrets `AZENTA_FIREBASE_XML_B64` and `AZENTA_FIREBASE_SERVICE_ACCOUNT_JSON` for the same project. Grant the service account Firebase Cloud Messaging send permission. In MilesWeb's scheduler, run the following command every minute to retry pending pushes after transient failures. New web and Android actions dispatch as soon as the changes are saved.

```cron
* * * * * php "$HOME/azenta/current/bin/push.php"
```

Verify with two signed-in Android devices. Send a direct message from one device while the other app is open, then repeat with the recipient app in the background and the screen locked. Confirm that each alert opens the expected conversation and that the inbox catches up after a network interruption.

## Android releases

Azenta calls use LiveKit for audio and video. Set `AZENTA_LIVEKIT_URL`, `AZENTA_LIVEKIT_KEY` and `AZENTA_LIVEKIT_SECRET` as GitHub Actions secrets in the repository's `production` environment and dispatch the release workflow. Copy the secure WebSocket project URL from LiveKit Project Settings, and create a project API key and secret. The deployment writes the settings to a private file outside the web root. A host administrator can instead set the `conference` values in the private MilesWeb configuration. Azenta issues each signed-in workspace member a short-lived grant for a single meeting. Web and Android connect to the same room with the microphone and camera off until the participant enables them. An existing external meeting link remains available alongside Azenta calling.

Use Java 17, Android SDK 35 and Gradle 8.9. `gradle -p android assembleDebug` builds a separate test package. Production builds use the long-lived Azenta signing key. Supply `AZENTA_KEYSTORE_B64` and `AZENTA_STORE_PASSWORD` as GitHub repository secrets. The keystore alias is `azenta`. Keep a recoverable private backup of the key and password. Never commit these files.

The workflow increments the version code and verifies the signed APK before publishing it under `/android/`. The web download displays a review notice while the reported Play Protect block is being investigated. After Google clears the affected package and a phone accepts the reviewed APK, set the production variable `AZENTA_ANDROID_DELIVERY` to `direct` and dispatch the release workflow to enable in-app update offers. The native app downloads the update on request, checks its digest, package name, version and signing certificates, and opens Android's installer for approval. Release counters must exceed every previously distributed version code.

Use [Google's app verification appeal](https://support.google.com/googleplay/android-developer/answer/2992033) for a suspected false positive. Identify the affected package (`in.ashki.azenta`), exact version and APK hash, and include the affected device's warning. The Actions release also contains the signer fingerprint and APK permission list.

See [FEATURES.md](FEATURES.md) for the concrete web and native Android feature catalog. It distinguishes currently available client features and calls out integrations that require external providers.

## Verification

The workflow runs `tests/workspace.py` through the real HTTP endpoints on a disposable database. It covers two organizations, manager/employee visibility, private chat isolation, idempotent sending, progress permissions and native alert records. The test writes synthetic accounts and work items. Run it only on a disposable instance listening on port 8890. Device delivery testing requires a working HTTPS origin, a signed-in Android device and the notification permission.


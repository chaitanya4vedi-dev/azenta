# Azenta

Azenta is a PHP and MySQL work management application with a signed Android client. Both clients use the same HTTPS application, accounts, authorization checks, files and database. Manrope is bundled from a single font source for web screens and native Android controls. Android uses native workspace screens and displays business forms and quotations in an authenticated WebView. Quotation exports are cached privately for Android's save and share flows.

## Visibility

| View | Available work |
| --- | --- |
| Employee | Owned objectives, objectives containing an assigned task, progress and version history for those objectives |
| Team lead through general manager | The same view expanded recursively to direct and indirect reports. Managers can assign work and review objectives they oversee |
| Workspace admin | Organization objectives, directory, team invitations and reporting lines, accounting imports and quotation branding |
| Workspace owner | Workspace admin access plus the ability to invite, appoint and manage other admins |
| Platform super admin | License, expiry, seats, platform operations and grievance cases. Business assignments follow the account's role in its own workspace |
| Workspace conversation and meetings | Visible to the whole organization |
| Direct conversation | Visible to its two participants |

Objective pages explain their audience. All participants on an objective can read its tasks and submit documents. The accountable owner and reporting managers record numeric results and make review decisions. Membership changes apply on the next request. All dates and meetings use UTC.

## Run on a workstation

With Docker Compose, create a private `.env` with random `DB_PASSWORD` and `DB_ROOT_PASSWORD` values and `COOKIE_SECURE=0` for local HTTP. Run `docker compose up --build -d` and open `http://localhost:8080`. MySQL initializes the numbered migrations on the first empty volume. Keep the database volume and the private document volume together when backing up. Set secure cookies on HTTPS installations.

Registration creates a 14-day, 15-seat trial with the registrant as workspace owner. Existing workspaces designate their oldest active admin without a manager, or their oldest active admin if every admin reports to someone. Sign in with your Azenta email and password on either client. In **People → Invite a colleague**, the owner can choose **Admin**. Workspace admins can invite team leads and employees. On Android, open **People directory → Manage people and roles**. Share the invitation link privately, or give the recipient the token to enter under **Accept invitation** on Android. Each invitation lasts seven days and is tied to the recipient's email. Account recovery uses a single-use recovery code shown at registration.

## MilesWeb deployment

1. In Cloudflare, create the A record for `azenta.ashki.in` using the address assigned by MilesWeb. Confirm that HTTPS for that hostname validates at the origin. If proxying through Cloudflare, configure Full (strict).
2. Create a dedicated MySQL database and database user. The migration account needs table, index, foreign key and trigger permissions. Use MySQL 8.4 or a compatible server supporting `CREATE TRIGGER IF NOT EXISTS`. The web runtime requires PHP 8.2+ with PDO MySQL and sessions. Set upload and POST limits to at least 8 MB and 9 MB respectively.
3. In the hosting account, create `~/azenta/shared/documents` and `~/azenta/releases`. Place a private copy of `config.example.php` at `~/azenta/shared/config.php`, set the actual database details, and make the documents directory writable by the PHP process. Keep these outside the document root. Restrict private files and directories to the hosting account and its PHP process.
4. Configure the MilesWeb subdomain to serve **only** `~/azenta/current/public`. The release workflow creates the current symlink. When the hosting panel requires an existing directory, stage the first release in its own private directory and create the current symlink first. Preserve any pre-existing site until its owner confirms the document root. The job uses SSH, GNU mv, tar, symlinks and PHP CLI on the host.
5. Install bin/receive-release.sh at ~/azenta/shared/receive-release.sh and make it executable. Add a dedicated SSH deployment public key with restrict and a forced command pointing to that absolute script path. In GitHub's production environment, set `AZENTA_SSH_KEY` to the corresponding private key and `AZENTA_KNOWN_HOSTS` to the pinned SSH known-hosts entry. Repository signing secrets are listed below.
6. Push to `main`. The workflow tests using an isolated MySQL 8.4 service, builds Android, runs forward migrations in the staged release, activates it with a symlink swap, then requests the public health endpoint. Verify the new APK manifest and sign in on a device. A health-check failure after activation requires inspection or rollback. Restore the previous symlink only when the migrated schema remains compatible. Back up and restore-test MySQL, documents, configuration and the signing key before onboarding real organizations.
7. The designated platform super admin signs in with `chaitanya4vedi.dev@gmail.com`. Check activation with `php bin/platform-admin.php --status`. If activation is pending, have the host operator verify ownership of the active Azenta account and run `php bin/platform-admin.php VERIFIED_USER_ID` in the active release. **Platform admin** appears in the signed-in menu when the account is active.

When MilesWeb keeps a fixed subdomain directory, copy `bin/milesweb-entry.php` into that directory as `index.php`. Keep the release tree under `~/azenta`. Enable rewriting in the subdomain's `.htaccess` and direct the public asset paths to that entry point:

```apache
RewriteEngine On
RewriteRule ^(mark\.svg|live\.js|workspace\.css|fonts/Manrope\.ttf|android/(release\.json|azenta-[0-9]+\.apk))$ index.php [L]
```

## Accounting, collections and quotations

Workspace admins can open **Business → Accounting imports** and upload a CSV, tab-separated, or Excel XLSX file. Pick the source and sheet, then inspect the detected record type, sample values and column mapping before committing. Common Tally, Odoo and Zoho headers are recognized. The selection labelled **Keep as additional source detail** stores extra columns with the record. The downloadable template supports combined exports. For separate exports, import parties first so invoices can match their source ID or name. Imports use workspace, source, record type and external ID to refresh existing records. Keep those IDs consistent across recurring imports. A preview expires after an hour. Import up to 10,000 records per file or connector run.

Tally XML also supports Ledger and Stock Item exports, standard Sales/Purchase voucher details, and bill-wise Bills Receivable/Payable data. An invoice voucher supplies original amounts and details. Import the matching bill-wise outstanding export to add its current balance. Include the same party, voucher or bill reference, and bill date in both exports. A voucher without an outstanding record appears in **All invoices** as **Balance unknown**. A balance of zero, when explicitly supplied by the accounting source, closes the invoice. Tally reports can omit fully settled or out-of-scope invoices. Absence from a report leaves the previous balance in place for reconciliation.

Enable PHP SimpleXML and DOM for XML and PHP Zip for XLSX. Keep uploads in the existing private documents directory. Preserve leading zeroes in IDs, SKUs and phone numbers by exporting these columns as text.

Export an individual voucher as a PDF in TallyPrime and attach it from **Invoice documents** on the corresponding Azenta bill. The attachment stays with that invoice when records are refreshed. Assigned staff can prepare or revoke a 24-hour customer link, draft a message with the link, record **Invoice copy sent**, and discuss the bill in its team notes. Invoice dates show the bill, due, and additional dates supplied by Tally alongside the latest successful receipt in Azenta.

For scheduled PDF delivery, set `invoice_pdf_directory` in a company-scoped private workstation configuration. Put original Tally exports in that directory under their XML voucher GUID followed by `.pdf`. Matching applies to any invoice date. Each automatic run sends up to 20 new or changed PDFs, each up to 12 MB. It retains the original files and records acknowledgements beside the private configuration. Azenta attaches a PDF only when the GUID matches exactly one invoice in that company. Missing or ambiguous vouchers remain deferred; use the structured backfill before submitting the corresponding PDFs. The XML connector imports voucher data; Tally or an operator must produce the source PDF.

The workspace scheduler prepares up to 12 invoice copies per run for synced Tally vouchers with no PDF. A managed workstation sync with a complete outstanding report also runs a batch for that company when the web server supports background work after responding. This covers historical and new invoices once the full voucher is available. Originals sort first on each invoice. Accounting imports shows PDF coverage and how many invoices have an original Tally PDF. Generating a copy does not send a message or create a customer link.

Use **Search workspace** on the web or the magnifier on Android to find matching products and SKUs, company names, visible teammates and business records. Pricing and collection forms let you search their existing customer, vendor or product fields before selecting a record. A Tally connection reads supported fields from the selected company. It does not create Azenta login accounts from payroll data.

### Set up and import for two companies

1. An administrator opens **Business → Companies**. Rename the primary company to **Tech Vista Info Solutions Private Limited** if it owns the existing Azenta records. Otherwise create both companies and leave the existing records with their current company. Add **Agile Innotech** as a separate company.
2. Open **Quotation branding** for each company. Set its legal name, address and GSTIN, and upload a transparent PNG logo. Quote requests and issued quotations use the selected company's stationery. Existing issued quotes retain the saved branding and totals.
3. Choose the company on **Accounting imports** before uploading. In TallyPrime, use **Go To → Bills Receivable** or **Bills Payable**, open the bill-wise report, then choose **Alt+E → Current** and export to Excel or XML. Use a separate file for receivables and payables and select the matching direction in Azenta. Export ledger masters and stock items separately for more complete customer, vendor and product records.
4. In Odoo, export the relevant company’s invoices and bills from **Accounting**, and export Contacts and Products from their list views. In Zoho Books, use **Export** in the relevant organisation’s Sales, Purchases, Contacts and Items modules. Include stable record IDs, party names or IDs, dates, currency, totals and outstanding balances.
5. In Azenta, choose the source and file, review the suggested field mapping, and click **Commit accounting import**. An administrator can do this on the website or from **More → Accounting imports** in the Android app. Both surfaces use the central MySQL records. Open lists refresh within a few seconds while connected.

To automate Tally, open **Business → Companies**, select the Azenta company, and create its workstation key. Save the displayed PHP configuration in a private folder on the Tally computer. Copy the exact Tally company name into the `company` field. Download and extract the workstation connector on that computer. Open the corresponding Tally company and enable its local HTTP listener, typically on port 9000. Run `.\bin\Test-AzentaTally.ps1` from the extracted folder to check HTTP connectivity without requesting company records. With PHP 8.2 or newer and SimpleXML, DOM and OpenSSL available, run `php bin/tally-workstation.php --preview "C:\path\private-tally-config.php"` to read the selected company locally and see counts without uploading. Remove `--preview` to send the records, then use Task Scheduler for repeat syncs while Tally and the company are open. Repeat with a separate configuration for each company. The key is shown once and can be revoked. Azenta matches repeats within the company and retains collection follow-ups.

For quotation branding, keep the Azenta and Tally company names aligned. Tally fills available blank profile fields. If the Tally invoice uses a logo file, set `company_logo_file` to that company's PNG or JPEG path in the private connector configuration. The file can be up to 1 MB and 2400 pixels on each side. Azenta retains the saved quotation logo when one is already present.

The workstation setup can install a Windows task with `bin\Install-AzentaTallyTask.ps1 -ConfigPath "C:\path\private-tally-config.php"`. It previews the selected company before scheduling every 5 minutes, with an optional `-IntervalMinutes`. Run it as the Windows user who keeps Tally open. The connector retries temporary upload failures using the same batch receipt. Use a separate configuration file per company and confirm the first upload for Tekvista before configuring Agile Innotech.

Regular syncs read a rolling 90-day Day Book window by default. Set `voucher_days` to change the window, or use `voucher_from` and `voucher_to` in `YYYY-MM-DD` form for a dated export. Set `voucher_days` to zero for a connector that only syncs master data and outstanding reports. Start with a short preview. The connector follows Tally's ledger and voucher-type hierarchies, reads stock items and sales or purchase vouchers (including inventory lines), then applies bill-wise outstanding balances. Workspaces receive one activity alert per changed batch and one when a teammate joins. A repeat with identical effective records creates no accounting alert.

For older invoices, copy the private connector configuration, set `'history_only' => true`, and set both voucher dates. Preview each period, then upload with `-Upload`. Split long histories into smaller periods as needed to stay within the row and upload limits. History-only imports enrich invoices and retain their outstanding balances, assignments, and activity. Schedule the regular rolling configuration for future changes. Company and party PAN, GST registrations, stock costing fields, and voucher tax and dispatch details appear when the configured Tally export supplies them. The preview reports populated counts without printing field values. In Azenta, **Business → Accounting imports** shows recent regular batches and the last complete outstanding report. Historical uploads are excluded from that status.

### Issue and share a quotation

When a platform admin activates a workspace license, the owner receives a setup notice. Open **Business → Companies** and save the selected company's legal name, address, and business email or phone. Add GST details and a logo where applicable. The company admin can also upload a stamp image and name an authorised signatory.

Each quote issuer completes **Account → Employee profile** with a name and designation. Use **Add line** for up to 20 items. The PDF uses the company and issuer details saved at the time of issue. Updates to profiles apply to new quotations. Customer-facing quote output uses Manrope, Indian GST breakdowns where selected, and a separate A4 layout for PDF and printing. Android offers **Share PDF** and **Save PDF** from the quotation. Sharing opens Android's sheet for WhatsApp, email and other installed apps.

The PDF endpoint requires Composer dependencies and PHP DOM, GD and iconv. The production release packages dependencies with the application. For local PHP setup, run `composer install` before opening a quotation PDF.

### Scheduled provider connections

Add a connection in the private `shared/config.php` under `accounting_companies[AZENTA_WORKSPACE_ID][COMPANY_ID]`. Existing `accounting[AZENTA_WORKSPACE_ID]` connections keep using company 0. Match each Azenta company to one source company per provider. Repeat the connection settings for each company that shares the workspace. Credentials should belong to a read-only integration identity with permissions limited to that company. Run `php ~/azenta/current/bin/sync-accounting.php` in the host scheduler at an interval appropriate for your accounting volume. Last success is visible in **Accounting imports** and failures create incidents for the platform operator. Each run validates and commits its data in one transaction. Verify IDs, currency, invoice balances and contacts with a small source export before relying on a new connection.

- **TallyPrime.** Enable the Tally XML integration where Tally is running, with the configured company open. For a local Tally workstation, set a random 32-byte or longer `ingress_key` in the server connection and in a private PHP config file on the workstation. In the workstation file set `workspace` to the Azenta workspace ID, `azenta_url` to the HTTPS Azenta origin, `url` to the local Tally listener (typically `http://127.0.0.1:9000`), and include `company` and `currency`. Schedule `php bin/tally-workstation.php /path/to/private-tally-config.php` on that workstation. It sends signed uploads over HTTPS. You can also configure `url`, `company` and `currency` on the Azenta host to pull from an operator-managed HTTPS bridge. The connector requests Ledger and Stock Item collections and Bills Receivable/Payable reports. For a different Tally version or customized report, set `requests` to an array of private XML request file paths keyed by `Ledgers`, `Stock Items`, `Bills Receivable` and `Bills Payable`.
- **Odoo.** Configure the base URL, database, company ID and a read-only API key. Odoo 19 uses JSON-2. For a server that supports legacy JSON-RPC, set `api` to `jsonrpc` and include the integration user's `login`. The connector reads partners, products and posted customer invoices and vendor bills. External API availability depends on the Odoo deployment and plan.
- **Zoho Books.** Configure the Zoho API and OAuth host for the organization's region and supply its organization ID. Provision OAuth read access for contacts, items, customer invoices and vendor bills. Configure a refresh token, OAuth client ID and client secret for scheduling. Enable `contact_people` to fetch each company's additional contacts. The optional access-token-only mode is suitable for short verification runs.

Web and Android use the same data and access rules. Open **Business work** on the web or **Workspace menu → Business work queue** on Android, choose a company, then open unassigned invoices or pricing requests. Team leads and higher workspace roles can assign multiple active members. Employees see their assigned records under **My business work**. Invoice follow-ups track the actor, contact method, outcome and payment commitment in IST. Timestamps are stored in UTC.

Assigned members can contact suppliers from the offer form and record pricing. Leads can issue quotations or enable **Allow assigned members to issue customer quotations** on an individual pricing request. Use the optional shared SKU/configuration key to compare offers with differing vendor descriptions. Issued quotations keep a snapshot of branding, recipient details, line items, selling prices, taxes and terms. Open that document to print or save a PDF, or create a customer link for email, WhatsApp or Android sharing. The link expires after seven days or at the end of the quotation validity date in IST, whichever comes first. Revoke the link from the issued document when access should end.

Record freight and other costs per unit alongside the supplier's price. Azenta compares the total unit cost within each configuration and uses the selected total as the markup basis. Supplier outreach shows the latest recorded contact for each recently contacted vendor and whether it has a current offer. On **Bills**, use **Follow-ups due** to see scheduled callbacks for open balances in due order. The team work queue links to the same list.

Use **Catalog → Import contacts or a spreadsheet** to upload Excel, CSV, or a phone vCard (.vcf). Choose **Google Contacts**, **Phone contacts**, or **Spreadsheet** and classify the rows as vendors, customers, or contacts. Use a consistent external ID for repeated imports, or let Azenta match within the same source using the primary email or phone. The files feed the same catalog search and pricing pickers, with their own source labels. Use **Start pricing request** on a product or customer record to fill it in automatically, then search for the teammate you want to assign.

### Reminders, privacy and operations

Run `php ~/azenta/current/bin/workspace-jobs.php` every minute in the host scheduler for meeting start reminders, overdue invoices, payment promises, direct Android release announcements, expired import cleanup and FCM push retry. Existing `bin/push.php` schedules also run these jobs. The release retry workflow also queues reminders for meetings starting within 15 minutes.

The privacy notice is available before sign-in and requires acknowledgment on new web and current Android account registration. The privacy center lets employees and workspace admins submit cases and see the grievance officer's replies. Platform admins can reply, update the case status and optionally share a direct number from the private config with that case's requester. Before public rollout, verify the operator's legal identity, actual hosting and backup locations, provider agreements and transfers, retention periods, and procedures for data-subject rights. The application records and routes rights requests for review by the grievance officer.

## Chat and Android notifications

Foreground chat uses incremental authenticated requests, retries with a per-message idempotency key, and fetches older history on demand. Optional Pusher Channels credentials enable private WebSocket signals on the web. Android uses FCM to accelerate incoming chat and inbox refreshes. Open conversations check for updates every 2.5 seconds when a signal is delayed or unavailable.

Workspace members can attach files in workspace chat or a direct conversation. In Android, open **Conversation files**. Azenta accepts one attachment per message with limits of 24 MB for PDF, modern Office and text files, 12 MB for supported photos, and 48 MB for supported videos. Files are stored in private document storage, and access follows the message’s conversation. For the full limits on hosted installations, enable PHP Fileinfo and Zip, set `upload_max_filesize` to at least `48M`, and set `post_max_size` and the web server request limit to at least `50M`.

If Play Protect blocks an Android build, record the exact warning, Android version, install source, package version and APK SHA-256. Compare the affected APK with the signed CI artifact, review its permissions and dependencies, and use Google's Play Protect appeal when a classification appears incorrect. Verify installation on the affected device with Play Protect enabled before approving a candidate. A successful signature or emulator check does not establish Play Protect approval.

The MilesWeb PHP application and MySQL-compatible database store accounts, objectives, tasks, messages, documents, meetings and activity. The server sends a high-priority, data-only FCM signal with a generic alert type and routing metadata. Android posts the native alert immediately on receipt for the matching signed-in account. It then fetches missed events from Azenta’s authenticated inbox. Chat content stays in MySQL. On Android 13+, Azenta asks for notification permission after sign-in. Android manages separate work, chat and meeting channels.

To enable FCM, register package `in.ashki.azenta` in Firebase and set the release secrets `AZENTA_FIREBASE_XML_B64` and `AZENTA_FIREBASE_SERVICE_ACCOUNT_JSON` for the same project. Grant the service account Firebase Cloud Messaging send permission. In MilesWeb's scheduler, run the following command every minute to retry pending pushes after transient failures. New web and Android actions dispatch as soon as the changes are saved.

```cron
* * * * * php "$HOME/azenta/current/bin/push.php"
```

Verify with two signed-in Android devices. Send a direct message from one device while the other app is open, then repeat with the recipient app in the background and the screen locked. Confirm that each alert opens the expected conversation and that the inbox catches up after a network interruption.

## Android releases

Azenta calls use LiveKit for audio and video. Set `AZENTA_LIVEKIT_URL`, `AZENTA_LIVEKIT_KEY` and `AZENTA_LIVEKIT_SECRET` as GitHub Actions secrets in the repository's `production` environment and dispatch the release workflow. Copy the secure WebSocket project URL from LiveKit Project Settings, and create a project API key and secret. The deployment writes the settings to a private file outside the web root. A host administrator can instead set the `conference` values in the private MilesWeb configuration. Azenta issues each signed-in workspace member a short-lived grant for a single meeting. Web and Android connect to the same room with the microphone and camera off until the participant enables them. An existing external meeting link remains available alongside Azenta calling.

Use Java 17, Android SDK 35 and Gradle 8.9. `gradle -p android assembleDebug` builds a separate test package. Production builds use the long-lived Azenta signing key. Supply `AZENTA_KEYSTORE_B64` and `AZENTA_STORE_PASSWORD` as GitHub repository secrets. The keystore alias is `azenta`. Keep a recoverable private backup of the key and password. Never commit these files.

The workflow builds a signed APK for `in.ashki.azenta` and verifies the existing production signer. The `android-update-candidate` artifact contains the APK, SHA-256, and permissions. Register the package and signing key in the [Android Developer Console](https://developer.android.com/developer-verification/guides/android-developer-console) for distribution outside Google Play.

Before approving a candidate, verify a fresh install and an in-place update from the existing release on representative Android hardware with Play Protect enabled. Verify the installed version and confirm existing app data survive the update. Publish that exact APK as `azenta-<version>.apk` on the GitHub release tagged `android-<version>`. Set `AZENTA_ANDROID_APPROVED_VERSION` and `AZENTA_ANDROID_APPROVED_SHA256` in the production environment and run the release workflow. It checks the approved digest before offering the APK and notifying users. Clearing either setting pauses APK distribution while browser access continues.

Existing users start updates inside Azenta. It downloads to app-private storage, checks the hash, package, version and signing certificate, and hands the update to Android's installer. Users confirm the installation in Android. Only a first-time installation needs to start from the website.

Production Android updates are offered inside the installed Azenta app. The app checks the signed package and hands it to the normal Android installer for confirmation; a separate browser download is for new installations. If Android blocks an install, do not override the warning.

After deployment, GitHub calls Azenta's authenticated release endpoint to announce each published version once. The same endpoint retries pending pushes on the GitHub Actions schedule. Configure the random 32-byte hex key as the production secret `AZENTA_RELEASE_DISPATCH_KEY`; MilesWeb receives only its hash. Android release notifications use their own category and respect the workspace and device notification settings.

Use [Google's app verification appeal](https://support.google.com/googleplay/android-developer/answer/2992033) for a suspected false positive. Identify the affected package (`in.ashki.azenta`), exact version and APK hash, and include the affected device's warning. The Actions release also contains the signer fingerprint and APK permission list.

See [FEATURES.md](FEATURES.md) for the concrete web and native Android feature catalog. It distinguishes currently available client features and calls out integrations that require external providers.

## Verification

The workflow runs `tests/workspace.py` through the real HTTP endpoints on a disposable database. It covers two organizations, manager/employee visibility, private chat isolation, idempotent sending, progress permissions and native alert records. The test writes synthetic accounts and work items. Run it only on a disposable instance listening on port 8890. Device delivery testing requires a working HTTPS origin, a signed-in Android device and the notification permission.


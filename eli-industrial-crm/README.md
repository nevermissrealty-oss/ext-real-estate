# Eli Industrial CRM · Phase 1

An installable EspoCRM companion for private industrial brokerage demos. Dry-run is always on, SMS is off, and fixtures are synthetic. This is not a production deployment profile.

The bundled Bussel Realty mark is from [Bussel Realty’s website](https://bussel.com/images/br-logo.png). The installation sets the company logo, browser title, and icon; EspoCRM attribution is retained.

## Build and install

1. Use a disposable local install with PHP 8.4, Composer, Node.js and MariaDB 10.6+. `versions.json` requires an exact EspoCRM core revision and a Real Estate checkout whose HEAD contains the pinned base commit. The ZIPs use the current checkout files. To reproduce a build, use clean checkouts and record the exact Real Estate HEAD used. To build the core, copy the pinned `espocrm/` checkout to a disposable directory and install its locked Composer/npm dependencies. Run `npx grunt offline` on Unix. On native Windows, run `npx grunt clean:start mkdir:tmp internal copy:frontend copy:backend replace clean:beforeFinal copy:final clean:final` to omit the Unix-only permission commands. Use `build/EspoCRM-10.1.5/` as the instance directory. Do not use Real Estate's default upstream `stable` fetch.
2. From this directory run `php build.php` with PHP extensions `zip` and `gd`. It produces `build/RealEstate-1.8.6-eli.zip` and `build/EliIndustrialCRM-0.1.0.zip`. The first packages the Real Estate fork's Eli-specific compatibility changes.
3. Run a dedicated MariaDB instance on `127.0.0.1:33579` with an **empty** `eli_fixture` database (or `eli_fixture_<suffix>` via `ELI_FIXTURE_DATABASE`). The bootstrap script is for this private, local passwordless-root database only. Set `ELI_PRIVATE_FIXTURE=1` and a random `ELI_FIXTURE_PASSWORD` of at least 16 characters. Run `php tools/install-fixture.php /absolute/path/to/instance`. Keep other Espo installations and databases separate.
4. With workers stopped and outbound networking denied, run these commands from the instance directory:

   ```text
   php command.php extension --file=/absolute/path/RealEstate-1.8.6-eli.zip
   php command.php extension --file=/absolute/path/EliIndustrialCRM-0.1.0.zip
   ```

5. Set distinct random `ELI_APPROVER_PASSWORD` and `ELI_BROKER_PASSWORD` values. From this source directory run `php tools/provision-fixture.php /absolute/path/to/instance`. The synthetic accounts are `eli.fixture` and `broker.fixture`; the fixture administrator is `admin`. Use the approver account to review drafts.
6. For a desktop demo, run `php -S 127.0.0.1:8315 /absolute/path/to/tools/private-router.php` from the instance directory. Use a dedicated PHP configuration that disables `mail`, outbound socket/HTTP functions and subprocess execution; omit the `sockets` extension and provider credentials. Apply environment-level egress restrictions before any private network/HTTPS hosting. The development router is loopback-only and intentionally blocks access to private files. Do not start a scheduler for the desktop demo.

For the iPhone checkpoint use an existing private HTTPS endpoint with authentication and no outbound transport. Open **Eli CRM** in Safari before using Add to Home Screen. The manifest does not enable offline record storage.

## Verify and demo

### Read-only connector scopes

Outlook Mail and Calendar share an auth config. For Outlook, Sheets, Calendar, and Drive, the
server checks the Composio auth config's returned `credentials.scopes` before allowing a connection
or read. Pin the reviewed full set with `COMPOSIO_OUTLOOK_AUTH_CONFIG_READ_SCOPES`,
`COMPOSIO_SHEETS_AUTH_CONFIG_READ_SCOPES`, `COMPOSIO_CALENDAR_AUTH_CONFIG_READ_SCOPES`, or
`COMPOSIO_DRIVE_AUTH_CONFIG_READ_SCOPES`, respectively. Each pin accepts a comma- or
space-separated list. A missing pin, redacted scope list, mismatch, or scope outside that
connector's catalog allowlist fails closed. Gmail keeps its existing custom configuration.
LinkedIn uses `COMPOSIO_LINKEDIN_AUTH_CONFIG` and `COMPOSIO_LINKEDIN_AUTH_CONFIG_READ_SCOPES`
for profile-only access (`openid`, `profile`, optional `email`). The QuickBooks card recognizes
`COMPOSIO_QUICKBOOKS_AUTH_CONFIG`, but accounting authorization is blocked: Intuit's accounting
scope includes writes and the identity-only scopes don't provide accounting access.

**Bussel Assist inbox search** uses the signed-in user's verified private Gmail
connection, or Outlook with its exact managed scope pin. Ask about a named CRM
contact and building, optionally specifying the inbox and a date window (30 days
by default, up to 90). Unresolved or ambiguous records prompt for clarification.
Assist verifies sender, building evidence, and the reply header before reporting
a reply. A bounded or incomplete scan does not imply a negative result. Inbox
metadata stays out of Gemini; normal Hydrogen usage limits apply to interpreting
the question.

On the **Properties** map, draw a circle with a center and edge, a rectangle with
two opposite corners, or a polygon by tapping its corners and choosing **Finish
polygon**. The list and pins use the same area and existing filters. **Clear map
area** removes only the shape filter. Properties without a pin stay out of a drawn
area until it is cleared.
### Email intake

The Outlook intake job is disabled by default. When separately approved, it requires the
existing verified read-only Outlook connection for the configured approver, the `EliEmailIntake`
scheduled job, `ELI_EMAIL_INTAKE_ENABLED=1`, and at least one stored sender.
An empty allowlist reads nothing on scheduled runs. The installation imports valid exact
addresses from `ELI_INTAKE_COSTAR_SENDERS` once, including recording an empty import; the
setting in **Connectors → Email intake** is authoritative thereafter.
Parsing also requires the approved paid Gemini tier and configured Hydrogen rates; it uses
the same usage caps as Assist. The job copies allowlisted messages from the Inbox without
changing mailbox state. It stores the returned body and attachment metadata, not attachment bytes.

The settings page shows sender changes and the share of approved decisions out of approved
and rejected items. Its separate test-parse reads the newest matching sample in the signed-in
user’s verified Outlook or Gmail Inbox, with no paid model call or stored mail. It previews
clearly labeled fields only. For a forwarded sample, verify the original `From` address
independently before adding it; the envelope sender is only the address used to find the sample.

Open **Email intake** from Home to review pending specs, the source email, and duplicate flags.
The configured Eli approver and the designated Joseph administrator can open the tray. The
administrator username uses `ELI_GOOGLE_JOSEPH_USERNAME` first and falls back to `ELI_IMPORT_ADMIN_USERNAME`.
Save edits before approving. Exact dedupe uses the Property's stored `eliIntakeListingId` and
normalized address; approval checks again and links an exact match. For a Property that lacks
the intake ID, explicitly select it by address. Resolve conflicting identities before approval.

Approval records the Property link and creates a confirm-rent/availability task for Eli.
Contact and requirement choices are optional: skip uncertain contacts, and choose a requirement
only when verified. Explicitly linking a requirement adds a shortlist task for Eli. Approval
does not send email. Pending items are private to the tray and expire after 14 days.

The fetcher skips malformed allowlisted messages and records a continuation when it reaches its
page budget, so parsing can proceed between scans. Oversized cleaned bodies are recorded with a
terminal skip reason and never sent to Gemini.

Run `php tests/email-intake-fixture.php /absolute/path/to/disposable/fixture` with
`ELI_PRIVATE_FIXTURE=1` after syncing and rebuilding the extension. The harness intercepts
all connector and Gemini cURL requests and uses fake email content only. It covers the Bill
Bloom review flow and asserts zero native Email rows and zero Sent drafts.

### Property PDF and selected packet

On a Property record, **PDF spec sheet** downloads a client-facing one-page PDF. Reports offers the
same property PDF after **Preview report**, as well as Print / save PDF and CSV for the preview.
The property picker includes the address and town to distinguish similarly named records.

Run a Requirement matcher, check one to ten eligible matches, then choose **Download selected packet**.
The packet has a cover and one sheet for each selected property. The server rechecks matching and
read permissions before creating it. Unknown values are omitted; prices without a recorded basis are
not presented. An attached, readable JPEG or PNG photo is included when available. The broker block
uses the configured approver's contact details when the current user may read them.

PDF generation makes no network requests for maps. When coordinates are present the sheet shows
them and offers an **Open location map** link; opening that link separately contacts OpenStreetMap.
An embedded street-map image is not supplied by this offline implementation.

PDF regression checks (disposable synthetic fixture only): set `ELI_PRIVATE_FIXTURE=1`,
`ELI_FIXTURE_PORT`, and `ELI_APPROVER_PASSWORD`, then run `node tests/pdf-packet.mjs`.
Run `php tests/pdf-render.php /absolute/path/to/fixture` for full-photo/long-text pagination.
Unusually long text is abbreviated with an explicit notice to preserve a one-page sheet.

Run `php tests/matcher.php` and `php tests/no-send.php /absolute/path/to/instance`. `tests/http-smoke.ps1` runs the authenticated workflow against the local router; use `-KeepFixtures` to leave the example behind. With a second instance of the router on port `8316` serving the same disposable instance, run `tests/inquiry-transaction.ps1 -Maria <mariadb-client> -Database <fixture-database>` to exercise parallel submissions and a database-injected failure. `tests/mobile.mjs` runs a 390px Chromium check against a disposable Edge/Chromium profile with remote debugging bound to loopback port `9339`. The Chromium check does not replace real iPhone testing.

In **Eli CRM → Overview**, load the FAKE fixtures as admin. Sign in as the synthetic approver and:

1. Enter a listing inquiry for `FAKE Listing 1` using an `@example.invalid` recipient. Repeat the same submission to see the replay response.
2. Match `FAKE Requirement 1`. Compare the explanation for a passing warehouse against cheap `FAKE Warehouse 2` and `FAKE Warehouse 3`, which has unknown height.
3. Edit the draft, save the revision, and choose **Approve dry run**. Reload to verify the saved decision.
4. Record a showing and follow-up task. Return to the matcher and explicitly confirm **Create opportunity**. Inspect blank commission and preview the reports.
5. As admin, confirm **Delete all FAKE data**. The action refuses cleanup when an unrelated record still references a fixture.

## Lease follow-up

Record the property, tenant name, contact name and email, and expiry date under **Properties > Leases**. The daily Espo scheduled job **Lease expiry drafts** checks unexpired leases through eight calendar months ahead (using UTC dates). It catches up if a prior check was missed and keeps one draft per lease even after a review decision. The job only creates drafts for synthetic @example.invalid recipients. Use **Workspace > Lease follow-up** to find leases in the window that need a valid synthetic contact. The demo keeps the scheduler stopped. Run just this job from the disposable site with `php command.php run-job EliLeaseExpiry`.

The same panel accepts a UTF-8 CSV spreadsheet export (up to 500 rows). Use YYYY-MM-DD dates. The preview reports inferred column mappings, flags missing fields, and identifies repeated property addresses within the file. It has no apply action and creates no records.

## Connectors

Open **Settings menu > Connectors**. Gmail, Google Sheets, and Google Calendar show **Not connected** on the private fixture. The fixture never contacts Composio.

A future approved HTTPS setup needs the server environment variable `COMPOSIO_API_KEY` and custom OAuth configuration IDs in `COMPOSIO_GMAIL_AUTH_CONFIG`, `COMPOSIO_SHEETS_AUTH_CONFIG`, and `COMPOSIO_CALENDAR_AUTH_CONFIG`. The server checks that each enabled configuration uses its Google read-only scope before requesting an authorization link. If Composio cannot disclose the exact scopes for verification, Connect stays unavailable. Each CRM user authorizes their own account. Refresh the screen after returning from authorization, or use Disconnect to revoke that user's connection.

Gmail drafts stay in Espo's Approval Queue because Google's Gmail draft-write scopes also permit sending. This connector layer does not execute toolkit actions, move records, or deliver messages.

## Upgrade and rollback

Stop requests and workers and snapshot the database, `data/` (including attachments), `custom/`, and client custom assets. Use the pinned Real Estate package and install the companion before restarting any process. The companion deactivates legacy matching jobs and marks pending legacy send items non-runnable; the scoped Real Estate guards also block stale jobs. Verify existing records still load with unknown industrial fields left blank. To roll back, restore the matching files, database, and attachment snapshot together while still isolated; do not simply uninstall against the only copy of a database.

## Phase 2 boundary

The admin **Eli CRM → Overview → Migration import** wizard accepts multiple synthetic UTF-8 CSVs (2 MB total, 500 rows per file) from GoHighLevel or Salesforce. Select the record type for each CSV and use the same source account/org key for repeat batches. Preview counts, mappings, unresolved links, duplicates and ambiguous pricing before applying. It creates eligible records atomically, skips previously imported source IDs, and flags duplicate contact emails. It does not automatically merge or update existing records. Tasks and notes can retain a Property link; broader Salesforce polymorphic Notes/Tasks/attachments and arbitrary export layouts need explicit mappings before live migration. Each applied synthetic batch appears in **Synthetic import history**. **Undo this batch** removes only its created records and source links, and refuses to proceed if a retained record still references the batch. The preview also offers a downloadable error report.

### Import spreadsheet

Before enabling this feature on the hosted CRM, apply the companion schema upgrade and take the regular installation and database backup. Set `ELI_SPREADSHEET_IMPORT_ENABLED=1` in the CRM server environment. Access uses the existing `eliApproverId` for Eli and a single named administrator for Joseph. Set `ELI_IMPORT_ADMIN_USERNAME` to Joseph’s existing administrator username, or leave it unset if `ELI_GOOGLE_JOSEPH_USERNAME` already identifies him. Each importing user needs an assigned default team plus normal read and create rights for the record type. Updates require write access to the target record and fields. Keep this feature disabled until those settings and the deployment are approved.

1. Open the upper-right menu and choose **Import spreadsheet**. Choose a record type, then select an Excel (.xlsx) or UTF-8 CSV file. For an Excel workbook, enter the worksheet name to use a sheet other than the first. Use one type of record per file, a header in row 1, up to 100 columns, 500 data rows and 1 MB. Replace Excel formulas with their values. Use ISO dates such as `2026-12-21` to avoid ambiguous numeric dates.
2. Select **Preview spreadsheet**. Review the detected columns. Change any mapping and select **Review mapped rows**. Optional link columns use the exact name of an existing accessible CRM record. Import linked Companies, Contacts, or Properties first if they are missing. Unresolved or ambiguous links are row errors.
3. Read the duplicate and error review. Likely duplicates (email, phone, street and town, or exact names on applicable record types) default to **Skip**. To keep a separate copy, choose **Import as new**. **Update existing record** is offered for one editable match with visible changes. Review the before and after values. Updates preserve blank fields, shared email and phone records, and links. If you change a choice, select **Review row choices**.
4. Select **Confirm import**. The result shows counts, row numbers and reasons. Valid rows still import when other rows have errors. Separate re-uploads have separate reviews. Correct error rows in the workbook and preview again.
5. Open **Recent imports** to see the file, actor, UTC time, counts and row issues. Select **Undo this import** and confirm to remove only the records created by that import and restore the original values of its approved updates. Undo stops if a record was edited, removed, or referenced by retained CRM data.

Apply records encrypted before-images of approved updates before writing CRM records. The batch and undo journal commit in the same local database transaction as accepted rows. The journal protects against import mistakes and complements regular database backups. Preview signs the file, mapping, decisions and target revisions for the current user. New imports require a fresh review after 30 minutes. Repeating a completed confirmation returns its existing result. Imports and their undo actions serialize through a database lock. Ordinary CRM edits use their own write path, so avoid parallel manual entry for the same records during a batch. If an imported or updated address needs map coordinates, review it separately in Properties. This import performs no address lookups or outbound sends.

Run the synthetic end-to-end suite with `ELI_DISPOSABLE_IMPORT_FIXTURE=1 ELI_FIXTURE_PORT=8460 node tests/spreadsheet-import.mjs` against a disposable instance with the import enabled, the synthetic administrator configured, and the standard fixture credentials. Do not run this write test on the hosted CRM.


For optional private AI suggestions, install Ollama and pull `qwen2.5:7b` separately. Download the **header schema** from the wizard and run:

```powershell
.\tools\suggest-import-mapping.ps1 -Headers .\eli-import-headers.json -Output .\mapping-suggestions.json
```

The import helper sends only field names, CSV headers, and existing mapping choices to loopback Ollama. No CSV row data is sent. Load its JSON in the wizard, review each suggestion, and preview again. There is no paid API dependency.

**Ask AI** retrieves CRM evidence through server-side read tools. The deterministic matcher determines eligibility. **Let AI Do It** can prepare an editable shortlist or follow-up email. The model chooses vetted wording, and the server inserts approved matcher facts. A failed or unavailable model leaves a CRM template. After editing, choose **Review edited draft**, then **Confirm and create**. Approval records a dry-run decision. It never delivers email or SMS.

### Bussel Assist server settings

| Environment variable | Default and behavior |
| --- | --- |
| `ELI_AI_ENABLED` | Disabled unless exactly `1` |
| `ELI_AI_PROVIDER` | Set to `gemini` explicitly on a hosted CRM. A loopback fixture defaults to Gemini. |
| `ELI_AI_MODEL` | Legacy model setting, validated if present. Routing selects `gemini-3.1-flash-lite` for simple requests and `gemini-4-hydrogen` for complex reviews. |
| `GEMINI_API_KEY` | Set only in the PHP worker environment via the operator's secret manager. |
| `ELI_AI_DATA_TIER` | `free`. Set to `paid` only after confirming the project tier and obtaining approval. |
| `ELI_AI_STUB` | Off. `1` works only with `ELI_PRIVATE_FIXTURE=1`, loopback requests, the PHP CLI development server, and an `eli_fixture` database. |
| `ELI_AI_DAILY_REQUEST_CAP`, `ELI_AI_MONTHLY_REQUEST_CAP` | 50 and 500 |
| `ELI_AI_USER_DAILY_REQUEST_CAP` | 25 per CRM user |
| `ELI_AI_DAILY_SPEND_CAP`, `ELI_AI_MONTHLY_SPEND_CAP` | Combined estimated limits of $0.50/day and $2/month (UTC). Lower configured limits are honored. |
| `ELI_AI_HYDROGEN_INPUT_PER_MILLION`, `ELI_AI_HYDROGEN_OUTPUT_PER_MILLION` | Verified USD rates per million input and output tokens (including thinking). Without positive rates, live Hydrogen review is unavailable. |
| `ELI_AI_INPUT_PER_MILLION`, `ELI_AI_OUTPUT_PER_MILLION` | Estimated $0.25 and $1.50 per million tokens. Verify current rates before using a paid tier. |
| `ELI_AI_TIMEOUT_SECONDS`, `ELI_AI_RETRIES` | 9 seconds and 1 retry. Values are bounded to 2–25 seconds and 0–2 retries. Retries apply only to transient 502, 503, and 504 responses on provider calls. |

For hosted mode, configure Espo’s site URL with HTTPS, unset `ELI_PRIVATE_FIXTURE` and `ELI_AI_STUB`, and use a non-fixture database. The server checks the configured site URL and the signed-in CRM user. Forwarded headers cannot enable AI. Server settings, offline reason, limits, and aggregate usage appear in **Connectors → Bussel Assist AI status** for admins. Usage stores counters and timing, with no prompts, responses, credentials, or note bodies.

The Gemini free tier is for synthetic data. Google may use free-tier content to improve its products. Use an approved paid tier or another approved provider before processing Eli or customer data. The app cannot determine billing tier from a key. `ELI_AI_DATA_TIER` is the operator's declaration. An enabled hosted CRM configured as free shows an admin warning. Fixtures restrict draft recipients to `@example.invalid`. A hosted private HTTPS CRM can save a valid email address in a confirmed Approval Queue draft.

### Local OpenCode live production-mode smoke test

1. Check out the work branch, run `php build.php` here, and install the generated Real Estate and companion ZIPs in a disposable EspoCRM installation. Install and provision the standard loopback fixture first so synthetic users and records are available. Stop that fixture and clone its synthetic database to a separate MariaDB database named `eli_ai_smoke` (for example, `mariadb-dump eli_fixture | mariadb eli_ai_smoke` after creating the destination database, using local MariaDB credentials). Update `database.dbname` in the smoke installation’s Espo configuration to point to the clone. Configure the private Espo site URL to an HTTPS address, for example `https://crm-smoke.localhost`, and use the normal Espo web entry points through a local HTTPS web server. Keep dry-run and SMTP blocking enabled.
2. Inject `GEMINI_API_KEY` into the PHP worker using your local secret manager. Set `ELI_AI_ENABLED=1`, `ELI_AI_PROVIDER=gemini`, `ELI_AI_MODEL=gemini-3.1-flash-lite`, `ELI_AI_DATA_TIER=free`. Unset `ELI_PRIVATE_FIXTURE` and `ELI_AI_STUB`. Restart the PHP worker with cURL and HTTPS access to the Gemini API. Keep billing disabled. In **Connectors**, verify the admin status shows Available and the free-tier warning.
3. As the synthetic approver, search for available Edison warehouses with two docks, ask which properties fit FAKE Requirement 1, and ask what happened with FAKE Broker Contact. Confirm the CRM evidence, exact backend counts, and clarification.
4. In **Let AI Do It**, request a brief shortlist for FAKE Requirement 1. Use a future due date and `demo@example.invalid`. Verify Gemini-assisted wording, edit the text, review it again, and confirm once. Reload the saved shortlist and inspect the single follow-up Task and Pending review email draft.

For automated synthetic coverage, run `tests/bussel-ai.mjs` with enabled stub, disabled, and global-cap loopback profiles. `tests/bussel-ai-production.mjs` uses ports 8338–8347 specified in the test. Use a separate synthetic database for the hosted profile and bind `AssistProvider` to `FixtureAssistProvider` in the disposable test installation only. That verifies production gates without enabling `ELI_AI_STUB` in production or allowing outbound requests. The hosted test profiles cover the HTTPS gate, rejected stub, missing key, unsupported provider, invalid model, and per-user cap.



Run `tests/assistant.ps1` with the synthetic users and FAKE seed data to verify the assistant workflows without the model.

Future Composio adapters can submit source-linked intake suggestions through an authenticated, idempotent Espo endpoint. They do not own matching or approval, and cannot send directly. A future GHL migration needs a fresh export, preview/deduplication, exact count and relationship reconciliation, and rollback. Keep GHL live until Eli has used Espo daily for about two weeks and explicitly approves the switch.

### Phase 1 connector plumbing

Open **Connectors** from settings. Connection state follows the signed-in CRM user.
With no server key all cards show **Not connected**. Excel ZIP-based XLSX previews
run independently of the connector state. Select a worksheet and optionally a range
with its header row first. Each preview supports up to 100 columns and 500 data rows
from a workbook up to 1 MB. Property previews use the existing matcher and show
missing data explicitly. The preview does not import records.

| Connector | Phase 1 authorization and reads |
| --- | --- |
| Excel | Graph workbook ranges require write-capable permissions for the relevant calls. Live authorization is disabled. Preview a local exported workbook instead. |
| Outlook | The managed configuration must match its exact read-only pin. The supported bundle is `Calendars.Read`, `Mail.Read`, `MailboxSettings.Read`, `offline_access`, and `User.Read`. CRM operations remain limited to reading mail and calendar events. |
| Google Drive / Docs | The managed configuration must match its exact read-only pin and include `https://www.googleapis.com/auth/drive.readonly`. The supported bundle pairs it with `https://www.googleapis.com/auth/userinfo.email`. The CRM lists file metadata and can draft a reference. |
| Mailchimp | Live authorization is disabled until a read-only configuration can be verified. Audience and campaign views are available in the synthetic stub. |
| DocuSign | Live authorization is disabled because the signature permission also allows sending. Envelope status is available in the synthetic stub. |

All proposed updates, replies, calendar changes, file references, campaigns and
signature requests go to the CRM Approval Queue. The requester can view the draft.
The designated team approver can edit, reject, or approve in dry run. Decisions have
no provider execution path.

For private loopback fixture verification, set `ELI_CONNECTOR_FIXTURE=1` alongside
`ELI_PRIVATE_FIXTURE=1` on the PHP development server using an `eli_fixture` database.
The stub records per-user synthetic connection state locally. It uses no API key
and makes no provider calls.

### Properties → Lease Expiration

The Lease Expiration tab opens the live schedule for Properties whose status is
Leased. A Property with multiple Lease records contributes one row per Lease.
A Property awaiting its first Lease appears as a missing-expiry row. The tenant
email bucket can overlap any date bucket. The date buckets use the same
calendar-month cutoff as the installed daily expiry job. Property SF and Leased
SF are shown separately.

The configured approver or an administrator can run the existing expiry check
from this tab. Only a lease linked to a currently Leased Property is eligible.
The check still creates dry-run Approval Queue drafts for synthetic recipients
only. The tab shows each visible draft's current status and links to its review.

Administrators can preview a synthetic CSV or XLSX in a disposable private
fixture. The preview shows the recognized columns and counts rows as new,
updated, duplicate, or error. Address and tenant uniquely identify a candidate.
Ambiguous matches and Properties outside Leased require manual review. Confirming
applies eligible rows atomically and preserves existing Property master values.
Undo restores updated lease fields and removes batch-created records. It refuses
to undo a lease edited since the batch or a batch with dependent retained
records. No CoStar connection is used. A real export and hosted import have not
been verified.
### Opportunity pipelines

Open **Opportunities** for the Tenant & Buyer Representation and Landlord & Seller
Representation boards. New opportunities offer every stage for their selected
pipeline. Any opportunity can move between stages in its pipeline until it
reaches **Closed/Won**. **Lost** can be reopened. Leads retain their sequential
stage rules and native conversion lifecycle.

The landlord board runs **New lead → Qualified → Listing pitch → Listing agreement
→ Marketing → Offers → Negotiation → Closed/Won → Lost**. Tenant stages retain
their existing keys and order. A separate journaled SQL migration under
`tools/migrations` maps historical landlord stages. Run it under a write freeze
after verifying the backup. Review any rows reported after the forward migration
and preserve the journal for exact rollback.

Run `php tests/saturday-stages-fixture.php /path/to/disposable/fixture` with
`ELI_PRIVATE_FIXTURE=1` to verify stage moves and preservation of existing
records. `node tests/opportunity-pipelines.mjs` also exercises the loopback API
when given the disposable fixture settings and synthetic approver credential.

### Meetings

Meetings can be General, Canvass, or Site Tour. Filter by type in the Meetings list
or Calendar. In a meeting, the configured approver can search for and link several
properties. Existing property parents are retained and also linked into the
meeting's property list.

Choose **Start canvass** or **Start site tour** inside Meetings. Provide a date
and time, an area for a canvass, and an optional partner. In the saved meeting,
add property-specific notes by tapping an outcome. Each note can include
observations, dictation, and up to three JPEG or PNG photos. Removing a
property link keeps its notes. Editing a note updates its property history
entry; deleting the note does not delete an existing follow-up task. The
field workflow creates one follow-up for Eli per meeting and property.

Quick Log's **Record meeting at multiple properties** form requires an explicit
selection of matching properties and opens the saved Meeting to enter notes.
For an unlisted site GPS fills coordinates. A unique exact CRM pin can supply
its recorded address for review; otherwise enter and confirm the street address.
Creating an unlisted site does not infer its availability or deal type.

Run `tests/meeting-properties-fixture.php` and `tests/meeting-field-fixture.php`
with PHP and `ELI_PRIVATE_FIXTURE=1`, passing the disposable installation directory.

### Matcher locations

Enter specific towns or New Jersey counties on the Requirement. Lists separated by commas, slashes, dashes, or conjunctions count as alternatives. A regional label such as “Central New Jersey” can introduce concrete locations. A region alone, a blank location, and ambiguous combinations require review before anything can match. Use an explicit suffix for shared names such as “Middlesex County” or “Middlesex Borough.” A list made entirely of county names, such as “Middlesex / Somerset,” refers to counties.

A single town followed by a comma and an explicit New Jersey county, optionally followed by NJ, is treated as that town with an address qualifier: “Edison, Middlesex County, NJ” does not match every town in Middlesex County. A county by itself remains a county requirement, and NJ alone is not a town.

For county matching, the Property’s recorded county is the primary source. If it is blank and the Property’s state is New Jersey, the matcher can use its built-in table of common cities with an unambiguous county. When the table has no safe match, fill in the Property’s verified county. Town and county checks appear in the matcher evidence. Size, docks, clear height and other required specs remain hard gates, and blank divisibility still means the whole offered space.

### Property map coordinates

Saving a Property with a US street address, city and state attempts the keyless US
Census address geocoder. The optional ZIP is included if supplied. Only a Census
`Match` with precision `Exact` saves coordinates. Census can interpolate its
coordinates along a street segment, even for an exact address match. Source and
timestamp appear in the Property’s **Map location** section. No-match and outage
outcomes leave the Property list-only and explain the missing coordinates.

A complete manually entered coordinate pair is retained on unrelated edits. An
address change replaces the previous pair with a new exact match or clears it.
**Properties → Geocode missing** retries editable Properties in batches. It reports
located, no exact match, lookup errors, incomplete addresses, and records that
changed while the lookup ran. Already located records are skipped.

The private synthetic fixture prevents live Census calls. Run
`php tests/geocode-parser.php` for the Census response contract. For the loopback
integration test, copy `tests/FixtureAddressGeocoder.php` into the disposable
installation’s module `Tools` directory, bind `AddressGeocoder` to
`FixtureAddressGeocoder` in that installation only, and clear Espo’s cache. Serve
the same fixture on ports 8351 and 8352 with `ELI_GEOCODE_TEST_BACKFILL=1` on 8352
only. Run `node tests/property-geocode.mjs` with `ELI_APPROVER_PASSWORD` set for
the synthetic user.

## Google sign-in

Eli uses EspoCRM 10.1.5's native OIDC login, signed ID-token validation, PKCE, sessions, and logout. The companion adds a verified Google email allowlist and maps each email to an existing active Espo username. Joseph must map to an existing CRM administrator and Eli to an existing regular user. Espo's super-admin, portal, system, and API accounts are excluded. There is no user creation, profile sync, team sync, or role sync. Google sign-in requests only `openid email profile`, independently of the Connectors page.

### Joseph's Google Cloud Console checklist

1. Sign in to [Google Cloud Console](https://console.cloud.google.com/) yourself. Select or create the project you control for the CRM. Identity sign-in does not need Gmail, Drive, or Calendar APIs. Leave billing and unrelated APIs alone.
2. Open **Google Auth Platform → Branding → Get started**. Enter the app name **Eli CRM**, your support email, and your developer contact email. Use contact details from your own Google account.
3. Open **Audience**. Choose **Internal** only if both accounts belong to that Google Workspace organization. Otherwise choose **External**, keep it in **Testing** initially, and add only Joseph and Eli under **Test users**. The CRM allowlist remains required regardless of audience.
4. Open **Data Access → Add or remove scopes**. Use only the basic OpenID Connect identity scopes `openid`, `.../auth/userinfo.email`, and `.../auth/userinfo.profile`. Save.
5. Open **Clients → Create client → Web application**. Name it **Eli CRM**. Under **Authorized redirect URIs**, enter exactly `https://eli-crm.duckdns.org/oauth-callback.php`. If you register a separate localhost client for Google Console testing, its corresponding URI is `http://127.0.0.1:8405/oauth-callback.php`. The checked-in CRM localhost mode deliberately uses its synthetic provider instead of sending requests to Google. No JavaScript origins are required for this server-side exchange.
6. Select **Create**. Put the client ID and secret into the CRM web process's private environment. Keep the secret out of Espo Settings, config files in source control, chat, and screenshots. The native authorization request sends the public client ID to the browser, as required by Google, and keeps the client secret on the server.
7. Set Espo `siteUrl` to `https://eli-crm.duckdns.org`, enable HTTPS on the web server, and serve Espo's native `/oauth-callback.php`. Ensure proxy access logs omit the callback query string and do not log Authorization headers. Keep PHP cURL and outbound HTTPS to Google's OIDC endpoints available. Turn the feature on after confirming both existing users and a working administrator password.

| Server environment variable | Value |
| --- | --- |
| `ELI_GOOGLE_SIGNIN_ENABLED` | `1` to enable. Unset or `0` leaves password sign-in available. |
| `ELI_GOOGLE_CLIENT_ID` | Google web client ID. |
| `ELI_GOOGLE_CLIENT_SECRET` | Google web client secret. |
| `ELI_GOOGLE_JOSEPH_EMAIL` | Joseph's Google email, e.g. `joseph@example.invalid`. |
| `ELI_GOOGLE_JOSEPH_USERNAME` | His existing ordinary Espo administrator username. |
| `ELI_GOOGLE_ELI_EMAIL` | Eli's Google email, e.g. `eli@example.invalid`. |
| `ELI_GOOGLE_ELI_USERNAME` | His existing Espo regular username. |
| `ELI_GOOGLE_LOCAL_TEST` | Unset in production. `1` works only in the explicit PHP CLI loopback synthetic fixture and points OIDC to the local mock. |

The web process must read these variables, including when PHP-FPM clears its environment by default. Plain HTTP disables Google sign-in outside the explicit fixture. The HTTPS gate uses Espo's configured site URL and does not trust forwarded headers. Keep the public HTTP listener restricted to an HTTPS redirect. While Google is enabled, administrator password login remains available as break-glass. If recovery is needed when Google is unavailable, the operator can disable the feature in the server environment and reload PHP workers. Verify status under **Connectors → Google sign-in** as a CRM admin. CRM logout ends the Espo session and leaves the user's Google session alone.

### Local OIDC verification

Install and provision an isolated synthetic fixture at `http://127.0.0.1:8405` using the steps above, with a dedicated `eli_fixture_*` database. Run `node tests/google-oidc-mock.mjs`. Launch the fixture router on port 8405 with PHP cURL enabled and the Google vars set to the synthetic values above: client ID `fixture-client.example.invalid`, client secret `synthetic-placeholder`, Eli username `eli.fixture`, Joseph username `admin`, enable `1`, and local test `1`. Restrict outbound access to the local database and the mock at port 8409. Run the same fixture on 8406 with local test unset and on 8407 with all Google vars unset. With the usual synthetic fixture test passwords in your shell, run `node tests/google-signin.mjs`. The mock generates a throwaway signing key at runtime and uses the native code exchange and verification; it never contacts Google.

## Account requests and password sign-in

Password sign-in remains the default in the current configuration. Google settings and the existing admin break-glass behavior are preserved. The login links visitors to Joseph for password recovery. This screen does not initiate password-reset mail.

Access requests start disabled. The public form accepts a name, email, company or role, optional username and note, and a password. The email is used as the username when it meets the Espo username rules and fits the existing field. Passwords are hashed immediately with Espo's password hasher after applying the native strength rules. There is no CRM user to authenticate until an administrator creates one through **Account requests** in the settings menu. The administrator must select an existing role and team.

Verification links are single-use and expire after 30 minutes. The link opens an explicit confirmation button. A verified request places a native CRM notification in the configured administrator's notifications. The notification opens the account request queue. Review actions require an authenticated administrator, are bound to that administrator and request, and expire after seven days. Review actions cannot be replayed. The queue retains verification and decision timestamps, reviewer, and assigned user, role, and team. Expired and rejected requests are ineligible for access. Their password hashes are cleared on expiry processing or rejection. The service processes expiry when receiving a request or when an administrator opens the queue.

### Joseph's setup checklist

1. Keep the feature disabled until a private, HTTPS CRM website and an approved transactional mail path exist. Set the CRM's canonical `siteUrl` to its HTTPS address. The runtime ignores forwarded scheme and IP headers for access-request gates.
2. Set `ELI_ACCESS_REVIEWER_USERNAME` to Joseph's existing active administrator username. Review notifications go to that CRM user, so there is no separate approval mailbox setting. Confirm the desired regular-user role and team exist.
3. Set the authorized system SMTP sender and transport through Espo's mail settings. Verification uses a native background job and sender and creates no Email record. Run the existing Espo job worker for verification delivery so mail transport latency cannot reveal whether an email is already registered. Phase 1's global dry-run transport still blocks SMTP. SMTP settings alone do not enable delivery. Obtain explicit authorization for a narrowly scoped verification-mail transport before enabling public requests. Keep sales emails and approval delivery disabled.
4. Enable `ELI_ACCESS_REQUESTS_ENABLED=1` only after verifying that mail path. Leave `ELI_ACCESS_FIXTURE_CAPTURE` unset outside the local fixture. Test verification and approval with synthetic data. Treat every activation as an explicit administrative action.
5. The form uses a short-lived, single-use browser proof of work plus per-IP and site-wide request limits. No CAPTCHA account or key is required. If an HTTPS reverse proxy makes visitors share an IP, the app applies the limit to that shared peer address. The web server should also cap request sizes and rate-limit the public endpoints.

For local tests, use the isolated private CLI fixture database `eli_fixture_accountaccess`, with the site URL and router on `http://127.0.0.1:8430`. Enable `ELI_ACCESS_REQUESTS_ENABLED=1`, set `ELI_ACCESS_REVIEWER_USERNAME=admin`, and set `ELI_ACCESS_FIXTURE_CAPTURE` to an absolute path to a pre-created owner-only file outside the web root. The fixture accepts only `@example.invalid` recipients and captures verification links in that file. Never share it or serve it. Set `ELI_ACCESS_TEST_CAPTURE` to the same file and `ELI_ACCESS_TEST_PHP` to the isolated fixture PHP launcher, then run `node tests/account-access.mjs` with the existing synthetic admin and approver credentials. Use a fresh fixture per run, since the test deliberately consumes the IP submission quota and directly expires synthetic records in this dedicated database.

## Dec 15 QA follow-up

The Quick Log relates a single activity to the selected Contact, Property, Opportunity, and Requirement. Related records are selected from CRM relationships. When several are possible, choose one or select **None**. Use **Search other Requirements** to link a Requirement explicitly when it is absent from the suggested links. A follow-up date on the manual form creates one Task. The save confirmation and the most recent entry on return offer **Undo** for work recorded with this version. Undo removes this activity and its generated Stream notes, and refuses to remove or restore a follow-up or other related record if it has changed since save. Activities and History show the same linked Quick Log entries alongside Espo’s native records. Existing Quick Log entries retain their original associations.

### Time zone

Synthetic provisioning sets the CRM and all three fixture users to `America/New_York`. For a live installation, set **Administration → Settings → Time Zone** to **America/New_York**, then have Joseph and Eli each set **Preferences → Time Zone** to **America/New_York** (or inherit the system setting). Reload Calendar and Home as each user to verify the effective setting. Stored date-times remain UTC. Home groups tasks by the signed-in user's CRM time zone. The admin-only **Team overdue tasks** section uses the administrator's team memberships.

The Reports **Missing data** preview has a **Refresh report** button that reloads the current Property and Requirement data. Home shows the signed-in user's open tasks due today or overdue; completed, canceled, deferred and future tasks are excluded. The existing lease follow-up check uses the eight-calendar-month window described above and creates approval drafts only; neither display sends a message. There is no separately specified lease/task alerts engine or additional alert threshold.

In a disposable fixture, run `ELI_FIXTURE_PORT=8440 node tests/qa-dec15-crossref.mjs` with the usual synthetic passwords. It checks all four relationships and native Streams, follow-up creation and Undo, signed-in and team overdue tasks, and zero Email and Sent draft records.

Reports and alerts are available to CRM administrators and the configured Eli approver. To give the Ai reviewer access, set `eliOperationsReviewerRoleId` in the server-side Espo configuration to the ID of the role assigned directly to that reviewer. Use a dedicated role. Its existing scope, record and field permissions still apply. If the setting is absent, reviewer access is denied. This setting does not grant import, approval, or manual lease-check permissions. The lease board retains its Property and Lease scope checks, and the older lease preview and missing-recipient links retain their existing approver/admin restrictions.

Home task alerts and leases inside the existing eight-month window can be acknowledged by a user who can see the alert. The acknowledgement stores the actor and UTC time. It is shared with other authorized viewers of the same alert and is tied to the current due or expiry date. Changing that date creates a new alert occurrence. Acknowledging leaves the task, lease and approval drafts intact and delivers no messages.

Native list and global search queries hide registered fixtures and explicit example, test and fixture labels from regular users. Admins can still inspect the records. The private fixture mode keeps test records visible for synthetic workflows. To verify the production query policy, run the same disposable fixture through a second loopback test router which validates the private-fixture guard before unsetting fixture mode for the request. Only run read requests through that second router.

Quick Log opens with **Dictate or type** and **Here’s what I’ll do**. Review the
activity, choose the person contacted and the client separately, and check any
property updates you want to apply. Search, create, or explicitly leave an
unresolved reference unlinked. The review shows where the saved activity will
appear. Pros and cons become separate dated sections of the saved note.
Follow-up tasks can be removed or edited before saving. Changing the source
text invalidates the review. Cancel preserves the source and saves no activity.

Common broker calls with an explicit address and client can be reviewed locally.
Other wording uses the existing metered AI fallback. The client link adds a
nullable field to Logged Activity. Install the updated metadata and rebuild the
schema before using this branch.

Quick Log reports why a dictated review could not start or finish. If the status points to configuration, check the server-side `ELI_AI_ENABLED=1`, `ELI_AI_PROVIDER=gemini`, HTTPS site URL, model configuration, and presence of the existing `GEMINI_API_KEY` in the CRM server process. Never print the key. If the status points to a cap, wait for the reported daily or monthly window to reset. Provider timeout, credential rejection and rate limiting are reported separately when the provider supplies those signals. Search the Espo server log for `Quick Log review failed`; the log records the reason category without logging the activity text, key, or provider response.

The default Calendar combines the personal activity feed with meetings assigned to the signed-in user's teams that the user can read. Explicit calendars for another user or team and the Meeting visibility toggle still control what appears. Review past meetings by navigating to the relevant date in Month, Week or Day.

Import actions on supported lists and the Properties toolbar pass the current record type to the same spreadsheet importer. The general Import spreadsheet menu also uses the current module when it is an importable type. Existing import authorization applies.

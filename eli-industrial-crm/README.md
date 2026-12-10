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

For optional private AI suggestions, install Ollama and pull `qwen2.5:7b` separately. Download the **header schema** from the wizard and run:

```powershell
.\tools\suggest-import-mapping.ps1 -Headers .\eli-import-headers.json -Output .\mapping-suggestions.json
```

The import helper sends only field names, CSV headers, and existing mapping choices to loopback Ollama. No CSV row data is sent. Load its JSON in the wizard, review each suggestion, and preview again. There is no paid API dependency.

**Ask AI** shows matcher results (including why a selected property passed or failed) and the signed-in user's open follow-ups. **Let AI Do It** previews a task or a shortlist draft and requires a separate confirmation. The shortlist goes to the existing Approval Queue; it never sends. Deal creation and import remain separate workflows.

For natural-language responses on any device, run Ollama with `qwen2.5:7b` on the **CRM server**, listening only on `127.0.0.1:11434`. Set `ELI_LOCAL_AI=1` for the Espo PHP worker and enable PHP cURL in a server profile whose network policy permits loopback Ollama and otherwise retains the required egress restrictions. The outbound-blocked Phase 1 fixture profile intentionally disables cURL. Serve Espo over private HTTPS for laptops and phones. Browsers call the authenticated, same-origin Espo endpoint, so devices don't need Ollama installed and no `OLLAMA_ORIGINS` override is needed. Model requests stay on that server. The model cannot create or approve changes, and direct CRM results still work if it is offline.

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
| Outlook | A custom OAuth configuration must report exactly `Mail.Read` and `Calendars.Read`. The CRM allows only the contracted list operations. |
| Google Drive / Docs | A custom OAuth configuration must report exactly Drive metadata read-only. The CRM lists and filters file metadata. A reference proposal stores the URL and CRM record reference in a draft. |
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

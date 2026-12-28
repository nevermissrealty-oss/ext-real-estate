# Property Enrichment

## Eli's install and use

Install the approved extension (or have your administrator install it for you), sign in to the CRM, and open **Connectors → Property Enrichment → Allow**. Eli does not enter an ID or handle a ZIP. **Allow** verifies the installed extension in this browser and remembers consent for the signed-in CRM user. **Connected** confirms pairing only; it does not mean any provider is reachable.

Open **Fill missing info** near the top of a property or in Properties. If a queue was already paused, click **Resume**. Review staged values and check only the blanks you want to fill. The extension does not create properties or write their fields; CRM approval is required to apply a proposal.

For a published release, the release administrator sets `ELI_ENRICH_EXTENSION_ID` to its Chrome Web Store ID. Connectors then shows the corresponding **Install extension** link. This branch does not publish or install a store release. The administrator needs an approved distribution channel before Eli can install it that way.

For a private unpacked test by an administrator with a supported Chromium browser (Chrome 116 or newer):

1. From this directory run `node configure.mjs https://YOUR-CRM-HOST /path/to/new/enrichment-extension`. Use the approved exact origin. A loopback `http://127.0.0.1:PORT` origin also works for fixtures.
2. In `chrome://extensions`, enable **Developer mode**, click **Load unpacked**, and choose the generated directory. The manifest includes a stable public key, so the CRM finds this build when no store ID is configured. Rebuild and load the new package if the browser still has an older, unkeyed build.
3. Click **Allow**. The handshake checks the installed extension without visiting a listing site. The extension accepts messages only from its configured CRM origin. **Disconnect** clears pairing for the signed-in browser user. No lookup quota is reserved while pairing fails.
4. Open **Fill missing info**, choose properties and run the lookup. Review the pending proposal and click **Approve checked fields** when ready.

Joseph remains the default enrichment operator. To authorize Eli, the CRM administrator sets `ELI_LOOPNET_ALLOW_REGULAR=1` and `ELI_ENRICH_APPROVER_USERNAME` to Eli’s exact CRM username, and grants Eli the necessary property and field permissions. The lookup debug report is admin-only.

## Lookup and review

- Start with an address query for each provider. Broker sources precede CREXi, CommercialSearch, and LoopNet. Follow public result links and pagination, up to 12 pages per provider. An explicit access challenge stops the lookup and pauses the queue, including when encountered fetching a photo. Unverified redirects are not followed. The first exact and eligible property page ends discovery. A provider may ignore a query parameter or require client rendering.
- Match street, town, state, and the CRM ZIP when present. The CRM revalidates the exact address. Off-market proposals require a date less than three years old and keep an asterisk, date, and source URL. Off-market rent and available SF are held.
- Only explicit building/available SF, separately reported docks and drive-ins, single clear heights, and explicit lease dollars per SF per year can be proposed. Contradictions within the source and differences from existing CRM values are shown in the review. There is no later-source comparison after the first exact hit. All approval checkboxes begin unchecked, including sanity warnings. CRM checks blanks again under lock before saving.
- The maximum is five properties per run. The server operator can lower `ELI_ENRICH_RUN_LIMIT`. A run reserves its selected properties against the 20-per-user daily cap before fetching. Unfinished reservations still count. The quota resets at midnight America/New_York. The extension waits a randomized 8–15 seconds before each sequential provider request.
- **Lookup debug report** shows the latest 30 reserved property lookups and their URL outcomes. A reserved lookup with no result is shown as such. Existing listing refresh reviews are historical and read-only. The extension ships without alarms or device refresh credentials and requires a CRM click to start a lookup.

## Verification

Run `node tests/loopnet-extension.mjs` and `php tests/enrich-dec26.php` from the module directory. **MOCKED:** Five exact-address samples, including the two reported addresses, exercise fixture pages only. **NATIVE LOOPBACK:** `tests/enrich-pairing-browser.mjs` tests the actual installed browser extension against a synthetic CRM without running a provider lookup. **LIVE:** Current public source coverage for the two addresses and store installation require a separate approved test.

# Property Enrichment

## Eli's install and use

For an approved Chrome Web Store release, install the extension, sign in to the CRM, and open **Connectors → Property Enrichment → Allow**. Then open **Fill missing info** on a property or in Properties, select the records, and start the lookup. Check only the values you want to apply in the staged review. A release administrator sets `ELI_ENRICH_EXTENSION_ID` to the Chrome Web Store ID. The CRM uses that ID automatically when Eli clicks **Allow**. This branch has no store listing.

For a private unpacked test with Chrome 116 or newer:

1. From this directory run `node configure.mjs https://YOUR-CRM-HOST /path/to/new/enrichment-extension`. Use the approved exact origin. A loopback `http://127.0.0.1:PORT` origin also works for fixtures.
2. In `chrome://extensions`, enable **Developer mode**, click **Load unpacked**, and choose the generated directory. Use the generated extension ID in **Connectors → Property Enrichment** if the administrator has not configured it.
3. Click **Allow**. The handshake checks the installed extension without visiting a listing site. The extension accepts messages only from its configured CRM origin. **Disconnect** clears pairing for the signed-in browser user.
4. Open **Fill missing info**, choose properties and run the lookup. Review the pending proposal and click **Approve checked fields** when ready.

Joseph remains the default enrichment operator. To authorize Eli, the CRM administrator must explicitly set `ELI_LOOPNET_ALLOW_REGULAR=1` and grant the necessary property and field permissions. That setting affects regular users with those permissions. The lookup debug report is admin-only.

## Lookup and review

- Start with an address query for each provider. Broker sources precede CREXi, CommercialSearch, and LoopNet. Follow public result links and pagination, up to 12 pages per provider. A blocked provider ends that provider's scan. The first exact and eligible property page ends discovery. This is bounded public discovery, and a provider may ignore a query parameter or require client rendering.
- Match street, town, state, and the CRM ZIP when present. The CRM revalidates the exact address. Off-market proposals require a date less than three years old and keep an asterisk, date, and source URL. Off-market rent and available SF are held.
- Only explicit building/available SF, separately reported docks and drive-ins, single clear heights, and explicit lease dollars per SF per year can be proposed. Contradictions within the source and differences from existing CRM values are shown in the review. There is no later-source comparison after the first exact hit. All approval checkboxes begin unchecked, including sanity warnings. CRM checks blanks again under lock before saving.
- The default limit is five properties per run. The server operator can adjust `ELI_ENRICH_RUN_LIMIT` within the hard one-to-ten range. A run reserves its selected properties against the 20-per-user daily cap before fetching. Unfinished reservations still count. The quota resets at midnight America/New_York. The extension waits a randomized 8–15 seconds before each sequential provider request.
- **Lookup debug report** shows the latest 30 reserved property lookups and their URL outcomes. A reserved lookup with no result is shown as such. Existing listing refresh reviews are historical and read-only. The extension ships without alarms or device refresh credentials and requires a CRM click to start a lookup.

## Verification

Run `node tests/loopnet-extension.mjs` and `php tests/enrich-dec26.php` from the module directory. The extension fixture uses five mocked exact lookups, including the two requested addresses. It makes no requests to public providers. The CRM integration fixture is `ELI_PRIVATE_FIXTURE=1 php tests/loopnet-fixture.php /path/to/disposable-espo` and requires the isolated `eli_fixture_loopnet21` database and synthetic accounts. Current public source coverage and Web Store installation require a separate approved test.

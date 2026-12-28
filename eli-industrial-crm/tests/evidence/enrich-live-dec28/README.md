# Property Enrichment pairing

**NATIVE LOOPBACK — actual Chromium extension, synthetic CRM, no provider fetch.**

| Check | Evidence |
| --- | --- |
| Connectors before consent, without an extension ID field | [Desktop](connectors-before-allow.png) |
| Connectors after **Allow** confirms the native extension | [Desktop](connectors-native-paired.png) |
| **Fill missing info** visible without scrolling | [Desktop](property-action-desktop.png) · [390 px](property-action-390px.png) |

The [browser test](../../enrich-pairing-browser.mjs) also verifies that an unpaired queue survives the trip to Connectors and does not reserve quota.

**MOCKED —** `tests/loopnet-extension.mjs` runs five exact-address fixture cases, including samples labeled 699 Kapkowski and 60 Kingsbridge. These results do not establish provider access or listing availability.

**LIVE —** The reported Chrome session and these properties’ current public listings were not tested. See the [install and retest steps](../../../loopnet-extension/README.md).

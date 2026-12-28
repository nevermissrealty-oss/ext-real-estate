# Quick Log: Add new / Link existing

These captures use the synthetic `eli.fixture` account signed in directly to a loopback CRM. Desktop is 1440 px; the mobile browser emulates a 390 px viewport.

| Screen | Desktop | 390 px |
| --- | --- | --- |
| Box 2: four missing records | [Desktop](box-2-desktop.png) | [390 px](box-2-390px.png) |
| Opportunity: Properties | [Desktop](opportunity-properties-desktop.png) | [390 px](opportunity-properties-390px.png) |

The [two-box browser test](../../quick-log-two-box.mjs) has an `--add-new` mode that covers these actions without running the older Undo cases. Cancel compares record counts before and after opening all four inline forms.

The synthetic checks cover exact matches, a unique partial address, two properties sharing a partial address, ambiguous names with nothing selected, all four missing-record actions, and saving a new Property through the Opportunity panel. The separate microphone, matcher, and inventory-filter suites cover existing behavior.

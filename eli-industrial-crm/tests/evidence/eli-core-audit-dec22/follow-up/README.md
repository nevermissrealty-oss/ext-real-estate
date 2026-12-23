# Dec 22 audit follow-up evidence

Branch: `fix/eli-core-audit-dec22`, started clean at `8d9d2c5` (base `eli-phase1` at `dcdde32`). All verification used synthetic loopback fixtures.

| Item | Checkpoints | Main files and verification |
| --- | --- | --- |
| 1. Quick Log quota | `52f1495`, `591ecdd` | `AssistUsage.php`, `QuickLogLanguage.php`, `quick-log-quota-fixture.php`: 150 consecutive approver logs, 150/200 vs. 25/50 request limits, and the shared spend gate. [Production settings](../quick-log-production-settings.md). |
| 2. Notes on both records | `2f4930f`, `01dc83d`, `b9cbb25`, `fa2dd71`, `05ff756` | `linked-note-stream.js`, `RelatedStreams.php`, `Showings.php`, `Fixtures.php`, `create-context-fixture.php`: relink, delete, unreadable property ACL, and note-linked Contact Properties. The same Contact-composed body is visible on [Contact](../02-proof-contact-created-working-note.png) and [Property](../02-proof-property-working-note-stream.png). |
| 3. Intentional unlinked Quick Log | `8d9d2c5` | `NaturalQuickLog.php`, `quick-log-language.js`, `quick-log.js`: `quick-log-language.mjs` passed against local enabled, disabled, and quota-capped PHP servers, including the intentional unlinked and manual one-link cases. |
| 4. Duplicate warnings | `868443b`, `b5a7994`, `997573b` | `Records.php`, `CreateContext.php`, `QuickLog.php`, `NaturalQuickLog.php`, `SpreadsheetImport.php`, `EmailIntakeApproval.php`, `EmailIntakeDedupe.php`, `ContactIdentity.php`, `PropertyAddress.php`, `duplicate-warning.js`: 60 contextual checks (including separate email and phone matches), 75 intake checks, Quick Log HTTP regression, and 254 Spreadsheet Import checks. Create-anyway retains the original. |
| 5. Smart Logistics | `b4d557e` | `requirement-contact.js`, `create-context-rest.mjs`: actual approver REST create, reload of Requirement and Contact, Company Contacts data, and Company defaults with zero, one, and multiple Contacts. The form labels global Contact search. |
| 6. Matcher and Opportunity creation | `4b7d436` | `CreateContext.php`, `Matching.php`, `OpportunityPair.php`, `workspace.js`, `create-context-fixture.php`: unreadable link replacement or other-type link. Browser testing found Wayne from the requirement title and saved a separate Opportunity after acknowledging the same-pair warning. |
| 7. Lost | `45a830d`, `0a9dddd` | `DealStage.php`, `IndustrialRecords.php`, `OpportunityPipelines.php`, `pipeline-stage.js`, generated Lead and Opportunity client metadata, `saturday-stages-fixture.php`: 52 checks; browser drag and detail edit each moved a separate Lost Opportunity to Property matching. Reload retained the stage, links, prior note and Stream history. Closed/Won and Lead moves are unchanged. |
| 8. Evidence and cleanup | This checkpoint | Screenshots below and the two Working Note screenshots above. |

## Browser captures

- [Contact Showings](08-contact-held-showing.png)
- Lost [board](07-lost-opportunities-board.png), [Company Opportunities panel](07-lost-company-opportunities-panel.png), and [Opportunity detail](07-lost-opportunity-detail.png)
- Lost to Property matching: [board drag result](07-lost-to-property-matching-board-drag.png), [detail selector](07-lost-to-property-matching-detail-selector.png), and [reloaded Stream history](07-reopened-detail-history.png)
- [Contact duplicate warning](08-contact-duplicate-warning.png) and [matcher inline duplicate warning](04-matcher-inline-contact-duplicate-warning.png)
- [Company Create Opportunity](08-company-create-opportunity.png), [Requirement Create Opportunity](08-requirement-create-opportunity.png), [Requirement Opportunity pair warning](06-requirement-opportunity-pair-warning.png), and [Company Create Requirement with multiple Contacts](08-company-multiple-contacts-requirement.png)
- [Matcher lookup from “Wayne Wang 15-18k Edison”](06-matcher-wayne-wang-prefill.png)

## Cleanup and regression checks

The audit fixture returned to baseline across all 192 tables: 0 Email rows, 0 Sent drafts, and 0 active intake polling jobs. Additional verification passed 9 Meeting/Showing checks, 29 intake allowlist and preview checks, 63 LoopNet CRM checks, the mocked extension suite, and PHP, JavaScript, and JSON syntax checks. No merge, deployment, live CRM edits, sends, or spend.

## Round 1: stock duplicate modal links

The Contact, Property, and same-pair Opportunity names were already clickable in the stock warnings. The approver browser test opened all three existing records with pointer clicks. The Contact Properties panel also loaded the linked Property. No application change was needed.

`tests/duplicate-modal-browser.mjs` checks that the existing name is an anchor to the precise record, clicks it, handles the standard discard prompt if shown, and verifies the destination record detail. It also waits for the Contact Properties panel to show the linked Property before taking the updated Showings capture.

- [Contact opened from the manual duplicate warning](contact-opened-from-duplicate.png)
- [Property opened from the manual duplicate warning](property-opened-from-duplicate.png)
- [Opportunity opened from the same-pair warning](opportunity-opened-from-duplicate.png)
- [Contact with Properties and Showings loaded](08-contact-held-showing.png)

After the browser run, all 192 fixture table counts matched baseline: 0 Email rows, 0 Sent drafts, and 0 active intake polling jobs.

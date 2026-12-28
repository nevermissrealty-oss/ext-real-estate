# Automations planning page

This branch is a disconnected admin surface. There is no engine adapter, scheduler,
credential field, outbound client, or route that runs a workflow. An **On for
planning** state records Joseph's acknowledgement of the proposed workflow.

## Install in a private CRM

1. Confirm the existing `ELI_GOOGLE_JOSEPH_USERNAME` server setting exactly matches
   Joseph's active local CRM admin username. An absent setting denies access.
2. Apply `automations-ledger-up.sql` to the CRM database. It creates one new table.
   Existing CRM tables, intake settings, and automation-engine state are unaffected.
3. Install the companion module and rebuild Espo metadata and cache through the
   normal deployment process. **Connectors → Automations** is available only
   after the server confirms access.
4. Validate that the engine reads **stubbed / not connected**, all three plans are
   off on a fresh ledger, and Eli receives HTTP 403 from the page data and API.
   The browser's hash route has an app shell and displays the server's denial.

The ledger is append-only through the application. It has no ordinary Espo
entity, editing, deletion, or reset route. It records planning changes and
refused commands from Joseph. The kill switch appends a permanent stop for
this build, regardless of server restarts. Turning off needs no confirmation.
Turning on confirms the exact version of the displayed plan. The last run is
always **Never** in this stub. Database operators can archive the ledger under
the normal retention policy. For rollback, first remove this code, archive
the ledger, then run `automations-ledger-down.sql`.

## Before any future engine integration

Use a separate reviewed change. Establish the exact Activepieces version and
private server-side API. Require verified immutable versions of the three
draft/tray-only plans and prohibit sends, paid actions, and public ingress at
the engine boundary. Add runtime resource tests, production run audit, and
remote OFF/kill enforcement. Prove those controls with Joseph and Eli on an
isolated engine before any production release. A planning toggle persisted by
this branch must never automatically enable a later installed runtime.

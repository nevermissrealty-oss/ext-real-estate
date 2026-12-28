# Record email handoff

## What the branch does

Only the active regular CRM account configured as Eli's approver can compose or
open record email. The record's standard access checks still apply. Eli can open
a composer from a Contact, Opportunity, or Property, select Gmail or Outlook,
apply a template, and attach up to two text or PDF files of 512 KiB each.
Attachments are stored separately from the Approval Queue listing and served as
downloads after the CRM checks access to the draft and its record.

Submit makes a pending Approval Queue draft. Review can edit the subject and
body, reject, or approve the exact revision as a dry run. Recipient, mailbox,
and attachments are fixed at submission. To change those, reject the old draft
and submit a replacement. The timeline shows dry-run decisions, local reply
threads, and approved allowlisted Outlook intake associated with a Contact or
Property. Opportunities can also see approved intake from their readable
linked Property. A pending item remains in the intake tray. Intake capture
settings and ACLs are unchanged.

The page takes its From label from the optional server-side
`ELI_CRM_MAIL_FROM`. That label alone does not verify a provider mailbox.
Approval never dispatches mail. A separate simulation button exists only for
an explicitly enabled loopback disposable fixture with synthetic addresses.
It records a local result labelled **Simulated delivery**. It makes no provider
requests and does not create a native Sent item.

## Install the branch

Install the module and rebuild metadata/schema. This adds the nullable
`connectorMailKey` and `connectorMailAt` fields plus the internal attachment
storage table. Existing draft revisions and intake rows remain unchanged.
Keep intake off unless its existing allowlist review and enablement are already
approved. This branch needs no Composio credentials or send scope.

## Joseph and Eli's OAuth steps, for a future reviewed sender

1. **Joseph** chooses the approved Composio project and the exact Gmail and
   Outlook addresses or aliases Eli may use. Keep the existing read-only
   auth configs separate. In Composio, create separate custom OAuth2 auth
   configs for Gmail sending and Outlook sending. Register their exact
   Composio-provided redirect URIs in the corresponding Google Cloud and
   Microsoft Entra web OAuth clients. The CRM's Google sign-in callback is
   separate from these connector redirects.
2. **Joseph** configures the provider grants. For Gmail, use the narrow
   `https://www.googleapis.com/auth/gmail.send` grant and the approved identity
   grant needed to verify Eli's mailbox. For Outlook, use delegated
   `Mail.Send` and the identity permissions needed for mailbox verification,
   typically `User.Read` for Graph `/me`. Use tenant consent controls where
   required. Keep inbox read grants on their separate read-only connections.
   Store OAuth client secrets in Composio and the Composio API key in the
   server secret store. Review the exact return scopes from each auth config.
3. **Muse** wires a separately reviewed server-only sender. It must issue
   private Composio Connect links under Eli's existing CRM connector identity.
   It must verify the connected account is active and belongs to that identity,
   toolkit, and approved auth config. Getting an active account is insufficient
   to prove From. Verify the actual mailbox or authorized alias and compare it
   with Joseph's approved address. Expose no key, connected account ID, or
   arbitrary tool invocation to the browser.
4. **Eli** signs into the CRM as Eli and opens each new, dedicated sender
   connection. On Google's or Microsoft's consent screen, select the exact
   approved mailbox, review the grants, and complete OAuth. If the tenant
   blocks consent, stop for Joseph or the tenant administrator. The current
   stock Connectors cards authorize read-only accounts only. Send-authorizing
   Connect links are a future integration, so the stub has no such buttons.
5. **Muse and Joseph** validate the pinned Composio action contracts, attachment
   encoding, provider thread IDs, explicit post-approval send and retry
   behavior in an authorized test environment. Bind each attempt to the exact
   approved revision, mailbox, recipient and attachment digests; require a
   separate explicit Send action. Log an actual sent event only after a
   provider-backed receipt. An ambiguous result requires reconciliation
   before any retry. Keep production sending disabled until that review passes.

The branch establishes only local thread links, including replies to approved
Outlook intake. It does not sync provider threads, import Gmail Inbox messages
into intake, upload attachments externally, or prove a live OAuth grant.

## Live sender wiring (Dec 27, 2026)

Dedicated Composio-managed sender auth configs created: Gmail
`eli-crm-gmail-send` (gmail.send + userinfo.email, tool-restricted to
GMAIL_SEND_EMAIL) and Outlook `eli-crm-outlook-send` (Mail.Send + User.Read +
offline_access, tool-restricted to OUTLOOK_SEND_EMAIL). IDs live only in
server env `COMPOSIO_GMAIL_SEND_AUTH_CONFIG` /
`COMPOSIO_OUTLOOK_SEND_AUTH_CONFIG`. Read-only configs unchanged.
Eli connects each sender from Record email ("Connect Gmail/Outlook sender"),
selecting his exact mailbox on the provider consent screen. Send requires:
approved exact revision + explicit "Send now" + exactly one ACTIVE sender
account + verified sender config scopes. Attachments block live send until
provider encoding is proven. Receipt logged in the draft envelope; ambiguous
provider result must be reconciled before retry.

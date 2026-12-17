# PDF packet verification

Branch: `fix/pdf-packet`; base: `2b730e77a17ba6d62dfc545766a00d5d4ab38342`.

## Scope

Existing: Reports preview, CSV, Print / save PDF, and Download PDF controls; generic PDF renderer.

Added: property detail PDF action, specs-first branded property sheet, optional readable attached
photo, omission of unknown values and prices without basis, coordinate/map link, broker block,
EspoCRM footer, address/town picker labels and duplicate disambiguation, selected-match packet
with cover and server-side revalidation of matching/read access. One to ten properties per packet.

## Recorded checks

All runtime checks used the disposable `eli_fixture_pdfpacket` database and loopback port 8385.
No live data, live server, provider requests, email/SMS sending, deployment, or spend.

- `tests/pdf-packet.mjs`: 23 checks passed (single page, two-property packet, ten-property
  packet, empty/duplicate/invalid/oversized selections, invalid property, preview omission).
- `tests/pdf-render.php`: passed full-photo/22-long-spec one-page case and ten-long-sheet
  eleven-page packet. The first stress run revealed overflow; compact spec typography and
  explicit text abbreviation fixed it before the passing rerun.
- `tests/matcher.php`: passed.
- `tests/geocode-parser.php`: passed.
- `tests/no-send.php`: passed; core SMTP transport denied and legacy workers disabled.
- `tests/bussel-ai-offline-ui.mjs`: passed.
- `tests/http-smoke.ps1 -Port 8385 -KeepFixtures`: passed.
- PHP lint: five new/changed PHP files passed; Node syntax: two changed views and PDF API test passed.
- Synthetic database query: total email rows = 0; approval drafts with status Sent = 0.

UI checks: property action visible at desktop and 390px (no property-page horizontal overflow);
property, Reports, and selected packet downloads completed. Reports Print / save PDF invoked
`window.print` (stubbed to avoid opening a modal). A print-media PDF was also generated.
Reports/matcher desktop/mobile screenshots were captured. Duplicate synthetic property names
showed distinct unit/address/town labels. Full/photo, sparse/no-photo, missing-spec, coordinates,
two-property packet and generic pipeline PDFs were generated.

Local evidence (not committed; synthetic only): sibling folder `../pdf-packet-evidence/`,
including `sample-full.pdf`, `sample-missing.pdf`, `sample-packet-final.pdf`,
`sample-pipeline-final.pdf`, `ui-downloads/`, and screenshots.

## Limitations / not independently verified

- Coordinates and an OpenStreetMap link are provided, **not an embedded street map**.
  PDF generation does not fetch remote map tiles; clicking the link is a separate external action.
- PDF signatures/page counts and browser download completion were checked. Independent PDF text
  extraction and rendered-page visual correctness remain unverified; successful file attachment
  reads are not a substitute for those checks.
- No live installation, physical iPhone, native print-dialog interaction, deployment, or full
  repository-wide regression run. Broker phone/email appear only when configured and readable.

## Eli's clicks (after installing the branch in an approved test environment)

1. Properties → open property → **PDF spec sheet**.
2. Reports → **Client property spec sheet** → select property by unit/address/town →
   **Preview report** → **Download PDF** or **Print / save PDF**.
3. Requirements → open requirement → **Run matcher** → **Find matching properties** →
   check **Include in packet** on one to ten matches → **Download selected packet**.

Nothing is sent by these actions.

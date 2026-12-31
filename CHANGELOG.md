# Changelog — Ambrosia Dosage Calculator

## 2.27.3 — 2026-12-30

- Hide QR short codes in public search results, selected products and duplicate submission messages. Search by name or edible brand. Staff can still use codes in WordPress admin.
- Distinguish identical catalog labels within a group by batch and potency. Keep QR links, saved selections and sharing compatible.

## 2.27.2 — 2026-12-30

- Publish one verified ZIP per GitHub release. Remove the signing key requirement from publishing, manual verification and WordPress updates.
- Check the ZIP against GitHub’s SHA-256 digest on every installation through the updater. Existing installations with updates blocked need one direct upgrade.

## 2.27.1 — 2026-12-30

- Preserve literal percent sequences such as `%20` in product names through catalog registration, duplicate checks and admin edits. Keep punctuation, emoji and literal entity text intact.
- Keep emoji searchable in both product pickers when WordPress replaces emoji with images elsewhere on a page.

## 2.27.0 — 2026-12-30

- Use psilocybin plus 1.4 times psilocin for calculator results and conversions. Expose equivalent values separately in the REST catalog and preserve raw totals and potency filters.
- Display grams to hundredths and keep edible quantities in reduced eighths. The converter now recalculates from the last edited field.
- Add a PHP service for exact decimal conversions, read-only product matching and locked registration with active record verification. Reject short codes longer than the catalog’s 20-character limit.

## 2.26.7 — 2026-12-19

- Search **Edible Product** by name, brand or printed code in a scrollable list that highlights the current choice.
- Select edibles across searches in **Generate QR Codes** and combine them with strains in one print batch. Cancel or Escape restores the previous selection for that tab.

## 2.26.6 — 2026-12-19

- Search strains by name or printed code in a scrollable popup on the calculator and in **Generate QR Codes**. The calculator highlights the current choice. The QR generator keeps selections across searches for batch printing.

## 2.26.5 — 2026-12-19

- Redact submission storage failures, limit intake size, keep personal details out of new catalog notes and send reviewers a private queue link.
- Separate spreadsheet exports from JSON backups. Restore editorial notes and sort order and reject incomplete Sheets downloads.
- Introduced release signing, restricted workflow permissions and added vendor inventory checks. Version 2.27.2 replaces signing with GitHub asset checksum verification.

## 2.26.4 — 2026-12-18

- Show successful short code opens in Strains and Edibles and sort by most
  opens. Totals include repeat visits and reloads from installation onward.
  (IMP-008)
- Keep the Edibles `mcg/piece` heading aligned with its values on tablets.

## 2.26.3 — 2026-12-18

### Catalog and submissions
- Prevent exact duplicates across admin saves, imports and approvals,
  including inactive products and imports that allow matching names.
  Check submissions before queueing and again at approval. Show the
  original matching code when available. Visitors only see active codes.
  Existing duplicates and the database schema remain unchanged. (BUG-027)
- Limit public calculator presets and short links to active products, even
  for administrators. Users with `manage_options` can inspect inactive rows
  in REST and wp-admin. Public catalog responses require revalidation. (BUG-028)
- Use only the URL path ID for REST updates and deletes of strains and
  edibles. (BUG-029)
- Prevent duplicate pending submissions across sources. Repeat legacy QR
  scans count toward the original pending QR submission without replacing
  personal details or sending another email. (BUG-031)
- Filter submissions by source and status in wp-admin, page through
  older records, and see each QR product's scan count, batch and brand
  where available. Search now filters mobile cards and excludes hidden
  entries from bulk actions. (IMP-007)

### QR codes
- Keep catalog selections separate from saved local products with matching
  IDs. When two active catalogs share a legacy code, print a link with the
  product type for each. Existing code values stay unchanged. (BUG-030)
- Add an administrator-only **QR failures** submenu showing counts and last
  seen by reason and code, without raw payloads or visitor data. (IMP-006)
- Fix generated links on plain permalinks, keep older printed links working
  and exclude invalid QR payloads from automatic submissions.

### Google Sheets
- All three modes acquire the same site-wide database lock as other catalog
  writes after fetching the sheet. A busy or unavailable lock stops the
  import before any writes.
- Fix duplicate imports in **Update** and **Add New** when product names
  contain extra spaces. Match by short code or a unique name and batch,
  including products saved earlier in the sync. Keep existing codes and
  retain saved batches for blank cells. Preserve visibility when the status
  column is omitted.
- Report ambiguous matches, code and batch conflicts, and failed saves by
  row. Require the matching code when a strain label differs only by the
  `mcg` unit on its final quantity. Stop before writing if catalog lookup
  fails. (BUG-026)

## 2.26.2 — 2026-12-17

### Calculator and maker
- Show guidance for unknown short codes and hide previous results until
  a valid selection. Skip submission and email for these redirects.
- Keep partial sensitivity edits separate from committed values and validate
  weight on blur and restore. Require valid active amounts and package counts
  for custom results. Reject unsupported fractional QR values.
- Disable sharing for unsupported drafts and preserve supported saved product
  details in shared links. Keep maker payloads intact on plain permalinks.
  Bind maker actions to the displayed QR record.
- Keep the sole enabled picker visible, associate inline labels with inputs
  and restore focus when closing the nested submission dialog.
- Retain calculator storage opt-out across reset and handle malformed or
  unavailable browser storage.
- Guard duplicate calculator and maker renders, load fonts for the selected
  template and reuse equivalent asset lookups. Include standalone maker
  sources in debug builds of the release archive.

### Catalog and administration
- Limit approval and rejection to pending submissions and flag stale decisions.
  Use the submission ID in the REST route even if other parameters disagree.
  Commit each catalog insert and approval together, including in bulk actions.
  Approval requires InnoDB for the queue and selected catalog.
- Preserve per-piece values and package counts during approval. Block
  ambiguous approvals. Validate Sheets replacements inside a transaction.
  In Replace mode, omitted and blank compound amounts become zero.
- Enforce the manual submission setting and separate manual and QR quotas.
  Skip persistent caching for filtered lists. Return HTTP 400 for catalog
  validation errors and preserve server errors for failed writes.
- Verify upgrade steps before advancing the database version and refresh
  site state on blog switches.
- Preview JSON settings restores with separate sync approval. Add explicit
  CSV restore by short code with visibility preservation.
- Update developer guidance for local builds, shortcodes, WordPress hooks,
  headers and combined potency filters in mcg/g and mcg/piece.

## 2.26.1 — 2026-07-19

### Changed
- Shortcode naming cleaned up. The maker QR page shortcode is now
  `[dosage_calculator_qr_maker]` (was `[adc_maker_qr]`, which still works as a
  deprecated alias so existing pages do not break). The redundant
  `[adc_calculator]` alias was removed; use `[dosage_calculator]`.
- Admin dashboard Usage section documents the maker QR shortcode.

## 2.26.0 — 2026-07-19

Large release: the maker QR feature plus a full remediation pass across security,
dosage correctness, WordPress integration, accessibility, and the build/release chain.

### Added
- New `[adc_maker_qr]` shortcode: a public page where edible and powdered-mushroom makers generate a QR code from their own product data, save it in browser localStorage, and optionally submit it to the church. Generate-QR buttons also added inside the Add Custom Strain and Add Custom Edible modals.
- Compact maker-QR URL format `?d=t_s~n_Name~pb_10000~...` to keep codes small without a URL shortener; strain and edible records, with optional `brand`, `batch`, `lab`. Legacy `?data=...` and `?type=edible&pname=...` URLs still parse for back-compat.
- Product-specific edible unit names: doses read "5 gummies", "6 capsules", drink mix in packets, granola in bars, tea in cups, tincture in droppers — instead of "pieces" everywhere. Editable per type in the Product Types admin page.
- Continuous integration (GitHub Actions) running PHPUnit, PHPCS, PHPStan, ESLint, a build-drift check, and a tagged-release workflow that publishes the updater-compatible zip. JS test suite (Vitest) covering the dosage math, URL builders, validation, and submit flow.

### Fixed — dosage & data correctness
- CSV edible export now emits package totals, matching what the importer expects; previously an export → re-import silently divided every compound by the piece count (a 10-piece product lost 90% of stated potency per round trip, and the calculator then recommended ~10x too many pieces).
- Importers no longer truncate potency values containing thousands separators (`6,200` had parsed as `6`), and the Google Sheets importer now converts percent columns correctly (`0.62%` had imported as zero potency).
- Dry-weight doses between 1 g and 10 g now show two decimals (1.12 g, not 1.1 g). Piece quantities of one or less read singular ("½ gummy", not "½ gummies").
- Scanned maker-QR products display their brand and lab in the strain/edible list ("Brand: Name (Lab)").

### Fixed — reliability & platform
- The public dialog system (confirm/prompt/error/success) was completely broken in shipped code — a formatter had mangled its HTML template — leaving delete actions, validation messages, and submission feedback dead. Restored.
- The automatic database migration on plugin update never ran (its hook was registered too late to fire) and the schema defeated `dbDelta` on every table. Both fixed; this release carries a DB migration (2.1.0) that seeds product-type unit names and backfills missing types.
- Frontend assets now load when the shortcode is placed in a widget, block, or template — not only in post content — so the calculator is no longer silently inert in those placements. Rewrite-rule flushing on activation and short-URL-path changes fixed so QR short URLs resolve immediately.

### Fixed — security
- `short_code` is now format-validated server-side and escaped in the calculator, closing a stored-XSS path reachable through the public submission queue.
- The legacy QR GET path is rate-limited (its own counter, so it cannot exhaust members' submission budget from a shared IP), and REST list responses cache only the bare listing so the transient keyspace cannot be inflated by anonymous requests.
- The GitHub self-updater verifies the download is served over HTTPS from this exact repository and refuses source-zipball fallbacks, and installs with a backup-and-restore instead of deleting the live plugin first.

### Fixed — accessibility
- Modals are announced to screen readers (they were hidden inside an `aria-hidden` ancestor); dose recalculation announces a concise summary instead of re-reading every card; dialogs trap focus and restore it on close; toasts are announced.

### Notes
- The DB migration is idempotent and never overwrites a unit name an admin has customized.
- Compact `?d=` maker QRs never auto-submit on scan regardless of the `auto_submit_unknown_qr` setting; submissions from maker QRs happen only through the explicit Submit to Church button.

## 2.25.4 — 2026-04-28

### Bug Fixes
- Fixed cron auto-sync rate limiter blocking edible imports. The strains import called `record_sync_time()` which triggered the 5-second cooldown, causing the immediately-following edibles import to fail with "Rate limited" on every cron run. Batch cron syncs now skip per-type rate limiting so both strains and edibles import in a single run. Manual imports still rate-limited as before.
- Removed duplicate `record_sync_time()` call inside `import_type()` (already called once in `run_scheduled_sync()` after both types complete).

## 2.25.3 — 2026-03-25

### Bug Fixes
- Fixed GitHub updater not registering the plugin in WordPress's update system when already up to date. Without a `no_update` entry, WordPress treated the plugin as unchecked and "Check for updates" showed nothing. Now correctly populates `$transient->no_update` when the installed version matches or exceeds the GitHub release.

## 2.25.2 — 2026-03-25

### Bug Fixes
- Fixed admin edibles form: compound fields were labeled "mcg per package" but the database stores and the calculator expects mcg per piece. Updated all labels, headers, and descriptions to "mcg per piece" and fixed the Package Total display (now shows mcg/piece × pieces instead of raw field value). This was causing newly entered edibles with multi-piece packages to show fractional doses instead of correct piece counts.
- Fixed admin edibles list view: renamed "Psilocybin" column to "mcg/piece" and "mcg/pkg" column to "Pkg Total" (now correctly computed as mcg/piece × pieces).
- Fixed CSV importer documentation to clarify compound values are mcg per piece.

## 2.25.1 — 2026-03-25

### Reverted
- Reverted erroneous division in `format_for_api()` that assumed DB values were per-package. The DB stores per-piece values; the real bug was in the admin form labels.

## 2.25.0 — 2026-03-25

### Features
- GitHub self-updater: the plugin now checks GitHub Releases for new versions and can update itself through the standard WordPress updates screen

## 2.24.9 — 2026-03-24

### Bug Fixes
- Fixed `esc_html()` on disclaimer text replaced with `wp_kses_post()` so HTML renders correctly in the front-end calculator
- Added `wp_unslash()` at read time for all four content settings (`calculator_title`, `calculator_subtitle`, `safety_items`, `disclaimer_text`) in both the shortcode and admin settings page, preventing stored backslash-escapes from rendering as literal characters
- Added `calculator_title`, `calculator_subtitle`, and `safety_items` to `set_default_options()` so all content defaults are written cleanly to the database on fresh install/activation rather than living only as PHP fallback strings

## 2.23.0 — 2026-03-21

### Security
- Self-hosted Pickr color picker library (was loading from cdn.jsdelivr.net without SRI)
- Added server-side honeypot validation to `/adc/v1/submit` endpoint
- Hardened CSS value sanitizer to block `@import` and IE `behavior:` injection vectors
- Added `wp_unslash()` to `$_SERVER['HTTP_USER_AGENT']` in submission handler

### Accessibility
- Fixed WCAG 2.4.3 violation: replaced positive tabindex values (1, 2, 3...) with 0/-1 in `updateTabStops()`

### Bug Fixes
- Fixed optional chaining syntax (`? .` with space) in `adc-init.js` that caused terser to fail silently
- Wired up `defaultStrain` / `defaultEdible` admin settings: now applied on init when no saved preference exists
- Added JSON.parse error boundary with object structure validation in `checkForSharedDose()`
- Improved share button error handling: notifies user on invalid share data instead of silently falling back
- Replaced `esc_sql()` ORDER BY pattern with column whitelist in `ADC_Submissions::get_all()`

### Performance
- Rebuilt all stale minified assets (calculator.js, calculator.min.js, adc-dialogs.min.js, adc-dialogs.min.css)
- Set `adc_settings` option to autoload=true (saves one DB query per calculator page load)

### Build
- Added PHP syntax lint check to `build-zip.sh` and `build-min.sh` (prevents shipping broken PHP)
- Updated terser to support optional chaining (`?.`) syntax

---

## 2.22.0 — 2026-03-21

### Security
- Fixed all output escaping across admin templates (218 violations resolved)
- Added `wp_unslash()` before all input sanitization functions
- Added `isset()` checks before all superglobal access
- Converted `wp_redirect()` to `wp_safe_redirect()` for all admin redirects
- Added nonce verification annotations for read-only display filters
- Added strict comparison (`true`) to all `in_array()` calls

### Performance
- Added composite database indexes: `idx_ip_created` on submissions, `idx_active_category` on strains, `idx_active_product_type` on edibles
- Removed 4 duplicate database indexes on strains and edibles short_code columns
- Assets already optimized: JS 49% compression, CSS 34% compression

### Code Quality
- Fixed all PHPStan level 5 errors (0 remaining)
- Auto-fixed 12,884 PHPCS violations via PHPCBF (whitespace, alignment, formatting)
- Fixed all Yoda condition violations (WordPress coding standards)
- Fixed `str_pad()` type safety in ADC_DB::generate_short_code()
- Fixed Content-Length header type casting in REST API export endpoints
- Fixed `esc_attr()` float-to-string casting in template builder
- Created `phpcs.xml.dist` with project-specific ruleset configuration
- Created `phpstan.neon` with project-specific analysis configuration
- Updated test files for modern PHPUnit (set_up/tear_down with void return types)

### Added
- Frontend security headers: X-Content-Type-Options, X-Frame-Options, Referrer-Policy
- New PHPUnit tests: potency filter, search filter, API format output, empty name validation, get_by_code lookup, update nonexistent strain error handling
- PHPCompatibilityWP installed for broader compatibility checking

### Infrastructure
- Installed PHPCompatibilityWP 2.1 for PHP version compatibility scanning

---

## 2.21.0 — 2026-03-20

### Added
- Template Builder: visual theme editor for calculator styles
- QR code generator for strains and edibles
- Google Sheets integration for data import/sync

---

## 2.12.24 — 2026-03-14

### Fixed
- Dose level collapse button on wide display: increased card `padding-right` from 36px to 48px, giving a clean 10px gap between the button and Share/Details buttons
- Dose level tooltip (collapsed state): text now ends with "Click to expand." (period added)

## 2.12.22 — 2026-03-14

### Improved
- Mobile UX pass: improved touch targets, tap areas, font sizing, layout stacking, and overflow handling for small screens (375px+). Audited with Lighthouse and UX tools.

## 2.12.21 — 2026-03-14

### Changed
- Recommended Dosages: replaced section-level collapse with per-card collapse. Each dose level (Microdose, Perceivable, Intense, Profound, Breakthrough) now has its own toggle. Collapsed levels stay collapsed across re-renders. State persists in localStorage when "Remember my settings" is enabled.

## 2.12.20 — 2026-03-14

### Added
- Strain and edible product boxes are now collapsible. When collapsed, only the dropdown select is shown. Collapse state persists with "Remember my settings".

## 2.12.19 — 2026-03-14

### Added
- Collapsible sections: each calculator box now has a toggle in the top-right corner. Collapsed state persists in localStorage when "Remember my settings" is enabled.

## 2.12.18 — 2026-03-14

### Fixed
- `GET /compounds` returned empty array: SQL query referenced non-existent column names. Corrected to use actual schema columns. All 6 compounds now return correctly.

## 2.12.17 — 2026-03-13

### Security
- Fixed admin REST API permission check from `edit_posts` to `manage_options`
- Fixed blacklist table schema: `is_active` column was missing from activator
- Added REST API argument validation to all public endpoints
- Fixed rate-limiting IP detection and sanitization

### Added
- `uninstall.php` for proper cleanup on plugin deletion
- Export endpoints: CSV and JSON for strains and edibles
- Search and potency filter params on public endpoints
- HTTP caching: Cache-Control and ETag headers on public GET endpoints

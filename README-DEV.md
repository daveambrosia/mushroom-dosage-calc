# Ambrosia Dosage Calculator - Developer Documentation

See [security and recovery](docs/SECURITY.md) before building or installing a release.
The updater verifies the ZIP against the GitHub release asset digest. Run
`python3 tests/packaging/security.py` alongside the archive and bootstrap checks.

## Setup

This guide covers plugin 2.27.3 and database schema 2.1.0.

The plugin requires WordPress 6.0+ and PHP 8.0+. For development, use
PHP 8.3, Node.js 22.12 or later in the 22.x line, Composer 2 and npm.
Run from the plugin directory.

```bash
composer install
npm ci
export PATH="$PWD/node_modules/.bin:$PATH"
bash build-min.sh
```

Edit calculator modules in `public/js/modules/`. After JS or CSS changes,
rebuild and include the generated files. The build concatenates modules in
`public/js/build-js.sh` order and uses the locked local Terser and CSSO CLI.
Production loads minified files. With `WP_DEBUG` on, check the unminified
bundle and standalone maker scripts too.

Reserve `bash build-zip.sh [version]` for packaging. It can stamp versions.
Packaging needs Python 3.9+ and its standard library. Local builds default
to a new private temporary directory and print the ZIP path. Set `OUTPUT_DIR`
to choose a different destination outside the web root. CI uses the runner's
temporary directory.

List each runtime file in `bin/release-files.txt`, sorted in byte order.
Keep both debug and production variants and required licenses. The builder
rejects symlinks and missing or empty files. It sets ZIP file modes to
`0644` and validates the archive before replacing an existing ZIP.
Run `python3 -B tests/packaging/archive.py` and
`python3 tests/packaging/bootstrap.py` to exercise the file and HTTP guards.

To inspect a package without stamping or rebuilding, use a private output
directory after a local build. Run the smoke check against a disposable
WordPress site as shown in the CI workflow.

```bash
out=$(mktemp -d)
OUTPUT_DIR="$out" bash build-zip.sh --no-stamp
python3 bin/release.py --verify "$out"/*.zip
unzip -q "$out"/*.zip -d "$out"
bash tests/packaging/manifest.sh "$out/ambrosia-dosage-calculator"
```

## Architecture

### Directory Structure
```
ambrosia-dosage-calculator/
├── admin/                  # Admin UI controllers
│   ├── class-adc-admin.php              # Main admin menu
│   ├── class-adc-admin-strains.php      # Strains CRUD UI
│   ├── class-adc-admin-edibles.php      # Edibles CRUD UI
│   ├── class-adc-admin-submissions.php  # User submissions review
│   ├── class-adc-admin-settings.php     # Plugin settings
│   ├── class-adc-admin-tools.php        # Import/Export tools
│   └── css/                             # Admin stylesheets
├── includes/               # Core classes (models)
│   ├── class-adc-db.php                 # Database abstraction
│   ├── class-adc-strains.php            # Strains model
│   ├── class-adc-edibles.php            # Edibles model
│   ├── class-adc-submissions.php        # Submissions model
│   ├── class-adc-rest-api.php           # REST API endpoints
│   ├── class-adc-shortcode.php          # [dosage_calculator] shortcode
│   ├── class-adc-qr-handler.php         # QR code URL routing
│   └── class-adc-http-cache.php         # HTTP caching headers
├── public/                 # Frontend assets
│   ├── js/
│   │   ├── modules/                     # JS source modules
│   │   ├── calculator.js                # Built/concatenated JS
│   │   └── calculator.min.js            # Minified production JS
│   └── css/
│       ├── calculator.css               # Source CSS
│       └── calculator.min.css           # Minified production CSS
├── tests/                  # PHPUnit tests
│   ├── bootstrap.php
│   ├── test-adc-strains.php
│   ├── test-adc-submissions.php
│   └── test-adc-rest-api.php
└── ambrosia-dosage-calculator.php      # Main plugin file
```

### Database Schema
```
wp_adc_strains           # Mushroom strains with compound data
wp_adc_edibles           # Edible products
wp_adc_submissions       # User-submitted data (moderation queue)
wp_adc_categories        # Strain categories
wp_adc_product_types     # Edible product types
wp_adc_compounds         # Tryptamine compound definitions
wp_adc_blacklist         # Blocked IPs/emails
```

Use `ADC_DB::table( 'strains' )` and `ADC_DB::table( 'edibles' )` to resolve
the catalog names with the current site's prefix. On multisite,
`switch_blog` runs `ADC_DB::init` when switching or restoring sites.

## Development checks

```bash
npm test
npm run lint
composer lint
composer analyse
composer test
```

Use the project PHPCS rules in `phpcs.xml.dist`. Passing
`--standard=WordPress` bypasses those rules. PHPUnit requires an isolated
WordPress test database. See `bin/install-wp-tests.sh` and the CI workflow
for setup. Never point the installer or PHPUnit at a shared site database.
Set `WP_TESTS_DIR` to the isolated library after verifying its
`wp-tests-config.php` database and `ABSPATH`. To cover site switching, run
`WP_MULTISITE=1 composer test -- --group ms-required` with a disposable
multisite configuration. See the regression workflow below for focused
tests and browser checks.

## Shortcodes and WordPress integration

Use one `[dosage_calculator]` and one optional `[dosage_calculator_qr_maker]`
per page. The deprecated `[adc_maker_qr]` alias shares the maker's render
guard. Replace removed `[adc_calculator]` tags with `[dosage_calculator]`.

The bootstrap registers callbacks on WordPress actions including `init`,
`rest_api_init`, `wp_enqueue_scripts` and `template_redirect`. It uses
the WordPress filters `query_vars` for previews and `cron_schedules`
for Sheets schedules. See `ambrosia-dosage-calculator.php` for registration.

At `template_redirect` priority 5, the frontend header check looks for
`adc_code`, `adc_preview` or a supported shortcode in post content.
When headers are still available it sends `X-Content-Type-Options: nosniff`,
`X-Frame-Options: SAMEORIGIN` and `Referrer-Policy: strict-origin-when-cross-origin`.
A shortcode injected later by a page builder can miss this check.

## REST API

Routes below use the `adc/v1` namespace. See `includes/class-adc-rest-api.php`.

| Public list | Group filter | Potency unit |
| --- | --- | --- |
| GET `/strains` | `category` | mcg/g |
| GET `/edibles` | `product_type` | mcg/piece |

Both accept `search` and inclusive integer bounds
`min_potency` and `max_potency`. Each bound compares **psilocybin plus
psilocin**. A row with 4000 and 709 matches both bounds set to 4709.

GET `/strains/{code}`, `/edibles/{code}` and `/lookup/{code}` return 404 for
inactive products unless the caller has `manage_options`. Lookup checks
strains first and returns `type` and `data`. Only callers with that capability
can include inactive rows in lists with `include_inactive=true`. Administrators
can also inspect inactive rows in wp-admin. Public calculator presets and
short links resolve only active products, even for logged-in administrators.
Short link redirects are uncached.

Public catalog GET responses require revalidation before reuse. Admin
responses use `private, no-store`. Unfiltered active lists can reuse
five-minute REST transients keyed by the model cache version. Filters
bypass persistent list caching in both the REST and model layers.

### Equivalent amounts and product service

Catalog responses add numeric `equivalentMcgPerG` on strains and
`equivalentMcgPerPiece` on edibles. Each uses the calculator rule
`psilocybin + 1.4 × psilocin`. The strain fields `activeMcgPerG` and
`totalMcgPerG` retain the raw active sum and the all-compound sum respectively.
The edible model’s legacy `total_mg` remains the all-compound sum per piece.
These changes require no data migration. Existing QR payloads retain raw values.

`ADC_Product_Service` exposes static PHP methods for trusted callers.
Every method can return a `WP_Error`. Callers are responsible for authorization
and for binding approval to the entire input and plan. No HTTP writer is added.

- `equivalent($psilocybin, $psilocin)` returns a plain decimal string. Supply
  nonnegative integers or decimal strings on the same basis. A single empty
  string or null contributes zero. A missing pair fails.
- `estimate($reading, $target, $equivalent)` returns
  `reading × target / equivalent` with up to 24 places after the decimal
  point. The divisor must be positive. Both decimal methods require BCMath.
  The regular calculator and catalog API work without this extension.
- `preflight($type, $data, $code = '')` reads the catalog and checks that the
  published calculator page enables the requested panel. Use `strain` or
  `edible`, a name, optional batch_number, and whole compound amounts per gram
  or per piece. Strains accept a category slug. Edibles require a positive
  whole pieces_per_package and accept a brand and product_type slug.
  Supply an existing code only to check its identity. A new plan has
  `action=create`, with empty `code` and `url`. A unique active match has
  `action=reuse`, the stored code and its public URL. Inactive-only and
  ambiguous matches fail.
- `register($type, $data, $expected)` requires the exact plan. It repeats
  preflight under the catalog lock, calls the model to create any new
  product, then checks the active record after unlocking. Successful calls
  return a reuse plan. If verification fails, run preflight again to find
  any saved product before retrying. Neither method opens links or records
  visits. New catalog codes must fit the 20-character storage limit.

The common fixtures in `tests/fixtures/equivalents.json` cover the two raw
readings, the exact equivalent and the ceiling in whole micrograms.

### QR failures

The **QR failures** submenu requires `manage_options` and has no public API.
The site option `adc_qr_failure_log` groups missing codes, inactive products
and wrong product types by reason and case-insensitive code, preserving the
first spelling. Malformed links and invalid compact or legacy links group
by reason alone. Each group tracks count and last seen. The log stores no
raw payloads or visitor data. Invalid QR payloads never enter the submission queue.

Counts include repeat opens. Only front-end GET requests reaching the plugin
count, so page caches and database contention can leave gaps. The log keeps
the 500 most recently seen groups. Reads, writes and WordPress’s daily
`wp_scheduled_delete` hook prune groups 90 days after their last occurrence.

The generator preserves plain permalink queries. Older printed links such
as `?page_id=123?code=ABC&type=trains` still work. A typed link resolves
only in the requested catalog and uses the stored spelling of the code.
When an old code belongs to both an active strain and an active edible,
the generator includes the product type for both, even in short mode.
An existing untyped short link still opens the active strain first.

The picker uses a `catalog:` prefix internally for catalog codes named
`custom` or starting with `user-`, `scan-` or `shared-`. This keeps QR
selections, defaults and shares separate from saved local products.
Printed codes and the keys for existing local records stay unchanged.

`adc-product-picker.js` builds a separate dialog for each enabled product
select. `adc-events.js` supplies labels and loading checks. `adc-render.js`
refreshes the trigger when options or product details change. Each opening
reads the grouped options again, including local and scanned products.
Catalog codes stay in option values for selection, QR links and saved preferences.
Search filters the visible text only. Edible labels include the brand when
available. Identical catalog labels within a group include batch details when
available and the same equivalent potency used in the results. The trigger,
dialog and native fallback share the same text. Only choosing a row dispatches
the select’s change event.

Keep potency conversion out of the picker. The REST catalog and saved edibles
already contain micrograms per piece. The editor and inline inputs take
package totals and a piece count. In browser tests, use `productPicker` for
visibility and `chooseProduct` for clicks, then check the underlying select
and results.

In the admin QR generator, `initBatchPicker` filters the original checkboxes
in each tab. Opening snapshots that tab’s checked items. Done updates the
summary, while Cancel and Escape restore the snapshot. Generation still reads
both tabs and uses the server-rendered short and direct URLs.

### Catalog writes and duplicates

REST updates and deletes for strains and edibles use only the ID in the URL
path. IDs in the query or request body cannot change the target.

`ADC_Catalog_Guard::with_lock()` uses one named database lock per site for
both catalogs. Creates, edits, imports, submission checks and approvals hold
it across validation and saving. CSV restore and Sheets Replace also check
for duplicates among staged rows under the lock.

Compare active and inactive products by normalized name, batch and all
compound amounts, plus strain category or edible brand, product type and
pieces per package. Ignore case and extra spacing in labels and treat final
strain quantities such as `(1,000)` and `(1,000 mcg)` as equivalent. A new
code or a different visibility setting cannot bypass the check, even in
CSV and JSON modes that import all rows. Existing duplicates remain in
place. No schema migration is required.

Check public submissions before queueing and again at approval. The public
form supplies no admin category or product type, so omit that field from
the comparison. Staff duplicate messages identify the existing code. Visitor
messages suggest looking up the product by name or brand. Unambiguous active
matches retain `short_code` in the API data. An inactive-only match gives
visitors a generic message. An edible sharing a code with an active strain
omits `short_code` to avoid suggesting a link to the strain.

### Short code opens

In wp-admin, **Strains** and **Edibles** show totals by short code. Choose
**Sort by most opens** to rank products. Counts start when the feature is
installed, with no historical backfill. Repeat visits and reloads count,
so totals cannot identify unique visitors or physical QR scans.

A front-end GET counts when the calculator renders an active product in
an enabled panel, either after a 302 or via a direct typed code link.
The redirect itself, catalog lookups, unknown or inactive codes, compact
and legacy payloads, previews, feeds, 404s, marked prefetches and prerenders
are excluded. Requests from wp-admin, REST, AJAX, cron and WP-CLI are excluded too.
Typed links on detected calculator pages get no-cache headers. Full-page
caches that bypass WordPress can still cause undercounts.

Each site stores only an integer in a non-autoloaded option named
`adc_code_opens_{strain|edible}_{lowercase_code}`. Reusing a code in the
same catalog carries its total forward regardless of case. The counter
stores no raw URLs or personal data and is independent of legacy submission
counts and the QR failure log.

### Pending submissions

Under the catalog lock, `ADC_Submissions::create()` checks the catalog first,
then pending rows of the same kind (strain or edible) across all sources.
Both checks and the catalog check at approval use the same product fields
described above, ignoring strain category and edible product type even if
an administrator supplies them. Older rows that cannot be normalized still
need manual review.

A manual submission that matches any pending row returns a generic
HTTP 409 (`duplicate_pending`) without revealing submitter details.
When a qualifying legacy QR link matches a pending QR product, increment
`data._adc_qr_scans` on the oldest matching QR row, even if an older
manual match exists. The count defaults to one. Repeat scans keep the
original row's visitor fields, store no further visitor details and send
no additional email. A manual-only match stays unchanged.

Legacy QR requests can wait up to one second for the catalog lock.
Check for an existing catalog name under that lock before charging the
scan quota. Only eligible legacy opens reaching the queue count. Rate
limits, lock timeouts and disabled collection can exclude visits.
Successful short-code opens and compact links are outside this counter.

In wp-admin, combine a status filter with **All sources**, **Manual
submissions** or **QR scans**. Filter counts represent rows. Each QR row
shows its own scan count. **All sources** includes older unknown sources.
The queue shows up to 100 rows per page. Search filters the current page
in both layouts. Hidden rows are excluded from bulk actions.

### Manual submissions

POST `/submit` accepts JSON. For example, this payload represents ten
pieces with 1000 mcg/piece of psilocybin.

```json
{
  "type": "edible",
  "data": {
    "name": "Example",
    "psilocybin": 1000,
    "psilocin": 0,
    "piecesPerPackage": 10
  }
}
```

Approval accepts `piecesPerPackage` or `pieces_per_package`. Counts must
agree if both are present. Keep per-piece values intact. Exported package
amounts derive from per-piece values times the count, so rounding may affect
the total. Resolve ambiguous pending records before approval.

Only pending submissions can be approved or rejected. The admin REST routes
use the submission ID in the URL path and ignore IDs in the query or body.
A stale decision returns HTTP 409. Approval requires InnoDB for the queue
and the selected catalog so the insert and status update commit together. Bulk
approval uses one transaction per submission. If the database cannot confirm
a commit, check both the queue and the catalog before retrying. Code that
wraps approval in its own transaction must clear the affected model's cache
after committing.

The site setting `allow_submit` controls manual submissions from calculator
and maker. Page controls can hide the UI. The `auto_submit_unknown_qr` setting
controls automatic collection of qualifying legacy URL payloads.
Manual requests and legacy URL payloads each have a per-IP burst limit
of 10 attempts over 15 minutes and an hourly limit of five records.
Unknown historical sources count toward both hourly limits. Compact
`d` scans stay local. A bare unknown short code creates no submission and
sends no email. The redirect shows an error with guidance and hides
previous results until the user makes a valid selection.

Manual submissions can return 400 for invalid input, 403 when disabled,
409 for duplicates, 413 for oversized data and 429 for rate limiting. Admin catalog writes
map model validation errors to 400. Storage failures remain server errors.

## Import and recovery

- Preview JSON settings changes before applying them. Confirm calculator
  replacement and Google Sheets settings and scheduling independently.
  Generate a fresh preview if the saved configuration has changed.
- Use **Backup JSON** for new backups. Spreadsheet CSV can contain literal
  apostrophes to protect text and is intended for viewing.
- For historical CSV backups choose **Restore exported rows by short code** explicitly to preserve
  codes and visibility. Both catalog tables must use InnoDB. Resolve code
  conflicts before retrying. Use ordinary import modes for older files
  lacking restore fields.
- All three Sheets modes acquire the shared catalog lock after fetching
  the sheet. A busy or unavailable lock stops the import before any writes.
- Sheets **Update** edits matching products and **Add New** skips them.
  Both insert new products and include earlier successful rows in later
  matches. Without a short code, the importer looks for a unique match by
  normalized name and batch. Distinct known batches stay separate. A blank
  batch preserves the saved batch. Omitting the status column preserves
  visibility on update.
- Supply the existing short code to select among namesakes or confirm a
  rename. This includes strain labels whose final quantity differs only
  by the unit, such as `(1,000)` and `(1,000 mcg)`. Updates keep saved codes.
  Generated codes avoid both catalogs and codes supplied in the sheet.
- In these partial modes, a failed catalog lookup stops writes. Ambiguous
  matches, repeated or conflicting codes, batch conflicts and failed saves
  produce row errors. Successful rows remain saved.
- Sheets **Replace** stages one catalog per transaction and locks both
  InnoDB catalogs to check short codes. Include at least one active row,
  positive active amounts for active products and a count for each edible.
  Replace sets omitted and blank compound amounts to zero, including
  previously nonzero values. Update retains values for omitted columns.
  Use a single column per quantity. Existing psilocybin and psilocin
  headers using the micro sign or Greek mu are also recognized for mcg/g.
  If rollback cannot be confirmed, verify the catalog before retrying.

## Regression workflow

1. Turn a report into the shortest sequence that demonstrates the wrong outcome.
   Search existing tests first. Extend a nearby test or add a named case describing
   the expected behavior. Include the issue ID when available.
2. Use Vitest for pure logic, PHPUnit for WordPress behavior, and Playwright for
   interactions, layout, persistence, and integration with the shipped bundle.
   Run just the new case first. Verify it fails for the reported reason. If it
   cannot be reproduced, record the missing conditions and avoid guessing.
3. Fix the cause, rebuild changed assets, rerun the same case, then run the affected
   suite. Keep the regression in CI. Explain what the earlier tests missed in a
   short test comment when the setup is surprising. Add a neighboring boundary
   case if it catches a distinct failure.
4. Report the coverage gap, before/after result and totals. Read failure excerpts
   first. Open a screenshot or trace only if needed. Avoid full DOM dumps.

### Browser checks

Run `npm ci` with Chrome installed. The default page is the local WP-CLI home
plus `/calculator/`. Set `ADC_TEST_URL` for another local calculator page.
CI creates its own disposable WordPress site and discovers all browser specs.

The full suite needs synthetic pages and products. On an empty disposable
site, disable cron, install `tests/browser/offline.php` as a must-use plugin
and activate the calculator. The fixture setup writes to the site's database
and should run once per clean installation. Set `site` to that installation
and `url` to its loopback origin. The CI job shows the complete setup.

```bash
id=$(wp --path="${site:?}" eval-file "$PWD/tests/browser/setup.php")
export ADC_TEST_URL="${url:?}/?page_id=$id"
npm run test:shared
```

To include the short code admin checks, set `ADC_TEST_ADMIN_PASSWORD` to
the disposable site's generated password and `ADC_TEST_ADMIN_USER` to
its synthetic administrator (default `runner`). These cases require a
loopback URL and run the visitor and administrator in separate contexts.
CI supplies the temporary login. Never use a real account for this check.

- `npm run test:browser` runs installed Chrome headlessly.
- `npm run test:shared -- --project=desktop -g "weight"` runs one case via
  shared Chrome on loopback port 19222. Use `ADC_CDP` with `test:browser`
  for a different endpoint. Each test gets a fresh context without user cookies.
- `npm run test:regression` runs Vitest and both browser layouts. Run
  `composer test` separately with an isolated WordPress test database.
- For focused logic checks use `npm test -- -t "case name"` or
  `composer test -- --filter test_name`.

Use the fixture in tests/browser for new specs. Prefer accessible selectors,
real interactions and assertions on visible results over sleeps. Keep shared
site checks free of server-side mutations. Failure artifacts live under
`$TMPDIR/adc-playwright-<uid>` (normally /tmp) until the next browser run.
Treat traces as private since they may contain page data.

## Troubleshooting

- If a picker is missing, verify the shortcode and its enabled panels.
  Check the console and the REST requests for strains and edibles. The
  browser fetches these lists after the initial page render.
- To check an asset mismatch, rebuild from the source modules and inspect
  the network requests with `WP_DEBUG` on and off in a disposable site.
  The production page requests the minified bundle.
- If stored calculator data has an unrecognized version, edits stay in
  the current tab. Reset removes calculator records. It preserves the
  opt-out marker and the separate maker list.
- For HTTP 429, check the source and both time windows before retrying.
  A transient alone does not account for the hourly database count.
- If a list appears stale, compare a fresh REST response with the
  browser cache. `ADC_HTTP_Cache` sets ETag and Cache-Control on selected
  GET routes. For catalog writes, use the model methods that invalidate
  list caches.
- If a database update fails, inspect Database Status and the activation
  errors. Automatic retries wait an hour. An already-current version
  marker bypasses the automatic upgrade gate.

## Contributing

### Before submitting a pull request

1. Run the development checks and `npx eslint .` to match the CI lint scope.
2. Rebuild the assets and check the diff for unexpected changes. The
   release packager handles version stamping.
3. Run the browser regressions and include new test files in the change.
4. Use conventional commit prefixes such as `fix:` or `test:` and reference
   related issue numbers.

### Code review checklist

- [ ] Check capabilities and nonces on privileged requests.
- [ ] Validate input, prepare SQL parameters and escape output for its context.
- [ ] Check query counts and cache invalidation on changed read paths.
- [ ] Review compatibility with WordPress 6.0+ and PHP 8.0+.
- [ ] Include focused tests and update developer and release notes.

## License

GPL v2 or later

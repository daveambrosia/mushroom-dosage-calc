# Security and recovery

## Release gate

This checkout deliberately contains an empty `TRUSTED_KEYS` list. It offers no updates and refuses upgrades for this plugin through the active verifier. Before the first signed release, the release owner must authenticate the public key independently, add it to `includes/class-adc-github-updater.php`, review the change and rehearse installation. Never use a fixture key for a release.

### Release owner

1. Protect the release branch, version tags and the GitHub `release` environment. Require review of workflow changes and approval by an independent maintainer. Restrict the environment to reviewed release tags. Check these settings on GitHub before granting access to signing material.
2. Generate an Ed25519 key on an isolated signing system with OpenSSL 3. Keep the private PEM in restricted custody and an encrypted recovery copy under separate control. Provision only the protected environment secret `ADC_ED25519_PEM`. Never put it in the repository, ordinary CI, artifacts, tickets or chat.
3. Distribute the public PEM and fingerprint through an authenticated channel independent of the release. Compare fingerprints before pinning. Derive the raw 32-byte Ed25519 key in base64 from the verified PEM as shown below. Add it as a quoted string in `TRUSTED_KEYS` and set the environment variable in GitHub's configuration variables as `ADC_ED25519_PUBLIC`.
4. Review the tag against the plugin version and tested commit. Read-only CI tests the checkout and transfers the verified ZIP by artifact ID with its SHA-256. The separate publication job checks the GitHub tag target, digest, archive, version and signing identity. The detached signature covers four UTF-8 lines, each ending in LF, containing repository, tag, exact ZIP basename and lowercase SHA-256, in that order.
5. For planned rotation, ship both keys under the old signature. Confirm clients have that verifier before switching signers. Remove the old key in a subsequent reviewed release. For compromise, suspend releases, revoke environment access and remove the compromised key through independently authenticated recovery. Do not trust a transition signed only by a compromised key.

```bash
openssl pkey -pubin -in trusted-public.pem -outform DER | openssl dgst -sha256
openssl pkey -pubin -in trusted-public.pem -outform DER | tail -c 32 | base64 -w0
```

### First installation, recovery and deployment-owned sites

Use a separate trusted checkout of the matching release to get the verifier and file manifest. Obtain the expected tag and authenticated public PEM independently of the download. Older installations cannot authenticate an update that introduces the verifier. Inactive plugins cannot run WordPress filters, so use this procedure for them too. On multisite, network activate the verifier if updates run from network admin.

Place only the expected ZIP and its sibling `.zip.sig` in a private directory. Run on a trusted machine with Python 3.9+ and OpenSSL 3. Use the independently confirmed tag.

```bash
python3 -B bin/verify-release.py "$private_dir" "$tag" "$trusted_public_pem"
```

Stop on any failure. Review the reported digest and ensure the verified bytes remain unchanged. Save a private, restore-tested snapshot with restricted access. Stage the verified archive outside the document root, check the plugin header and key list, run the manifest and smoke checks, then have the deployment owner replace the code and activate it in the correct site or network scope. Check status, public assets and admin access. For recovery, stage a separately verified known-good build with a current key list. Restore only approved data and replay any applicable erasures. Never restore the legacy unsigned updater as a workaround.

WordPress 6.0+ passes the target plugin in the upgrader download hook. The active verifier uses PHP 8.0+, Sodium and ZipArchive. Missing prerequisites prevent an offer and fail installation closed. A manual ZIP upload, filesystem copy or an inactive plugin is outside this filter. Keep these operations with the deployment owner. Signature verification establishes the publisher of the bytes. The latest-release lookup and newer-version check still depend on GitHub for freshness.

## Submission privacy

Suggested site notice, to adapt with the data owner's contact and retention policy before publication:

> We use the product details you submit to review possible catalog entries. Product details may become public. Keep personal information out of product names, brands and batch fields. Contact details and review notes stay in the moderation queue. We may record your IP address and browser information to control duplicate submissions and abuse. When automatic collection is enabled, opening an eligible legacy QR link may submit an unknown product for review. Administrators can block an address or email. A notification directs reviewers to the private queue. Failed QR lookups are grouped for up to 90 days. Contact the site administrator to request a copy or deletion of personal information.
>
> This browser can remember weight, units, sensitivity, time since last use, previous selections and custom or scanned products. Turn off Remember settings and use Clear All Data, then Clear Everything. After the reload, verify Remember is still off. The QR maker keeps its own list. Delete those records separately or clear the site's browser data. Clearing browser data also removes the opt-out marker, so check Remember again on a shared device. Browser cleanup does not delete server submissions.

| Location and purpose | Access and retention | Erasure process |
| --- | --- | --- |
| Site moderation queue, contact fields, private notes, IP and user agent | Site administrators with `manage_options`. No automatic expiry. Manual and eligible QR quotas use separate 15-minute burst and hourly counters. | Verify the requester and site. Review pending decisions and active limits before deleting selected queue rows. |
| Blacklist and reasons for abuse prevention | Authorized moderators. Entries persist until removed. | Review the need for each block individually. Remove the matching entry separately when authorized. |
| QR failure diagnostics | Administrators. Up to 500 groups containing reason, constrained code, count and last seen. Groups expire at 90 days on refresh or pruning. | Review a reported code without collecting an entire QR payload. Check that scheduled pruning runs. |
| Reviewer inboxes, downloaded exports and backups | Restrict to named recipients and custodians. Existing mail may contain identifiers. Settings backups can contain addresses and sheet configuration. | Locate retained copies, delete authorized copies and apply the approved backup rotation. Reapply erasures after a restore. |
| Browser preferences and maker records | Anyone with access to the browser profile. Persist until cleared. | Use the separate reset steps in the notice. |

For access requests verify identity proportionately, search each relevant site separately, and review matches manually. Shared addresses alone do not identify a person. Deliver only the requester's approved records through a private channel, excluding other people's details and moderation secrets. Track the decision, scope and completion without copying identifiers into logs. The data owner must approve periods, exceptions and any scheduled deletion before expiry is enabled. Existing quotas, blacklist decisions and editorial content must survive cleanup.

For historical review count matching prefixes per site and catalog internally. Exporters quarantine notes beginning with `User submitted by `. This heuristic can miss edited notes and withhold legitimate editorial text. Review ambiguous rows manually before sharing or restoring exports. Do not automatically strip or rewrite stored text. A future approved cleanup requires a restore-tested private snapshot, small restartable batches, a zero-change second pass and a restricted restore rehearsal.

## Catalog exchange and remote reads

Use **Backup JSON** for catalog recovery. It preserves editorial fields, batch, code, sort order, visibility and per-piece edible values. Restore by matching short code on a disposable site first. Inspect conflicts before using Update. Settings need a separate preview and confirmation. A catalog backup excludes the moderation queue and quarantined notes. Keep a restricted database snapshot for complete recovery.

**Spreadsheet CSV** prefixes formula-like text with an apostrophe, which some readers display. Import as UTF-8 with text columns and formula evaluation disabled. Use the original JSON for re-import. Do not strip apostrophes automatically. For older CSV-only backups, use the existing explicit Restore by short code flow on a disposable site, check names, notes, codes, visibility and package totals, then export JSON. Numeric mushrooms use mcg/g. Edible CSV and Sheets use mcg/package, JSON uses mcg/piece.

| Resource | Ceiling | Handling |
| --- | ---: | --- |
| Manual body and legacy QR query | 65,536 bytes each | The plugin bounds intake. Configure request limits at the web server too. Only REMOTE_ADDR is used. Configure trusted proxies at the host and check shared-address effects. |
| Google Sheets CSV | 1 MiB, 5,000 data rows, 64 columns | 30 seconds per request. Start at docs.google.com and allow Google Sheets document download hosts. |
| GitHub release JSON | 128 KiB | 10 seconds per request to api.github.com. Cache only validated metadata for 12 hours. Installation always refetches. |
| Release ZIP and detached signature | 8 MiB and 64 bytes | 30 seconds per request. Use the canonical GitHub URL and authorized GitHub asset redirects. Unpacked size is limited to 32 MiB. |

Each fetch allows at most three redirects and reads one extra byte to detect clipping. Responses must be uncompressed and complete when a length is advertised. Without a length or source digest a cleanly terminated, shorter sheet ending on a valid row is indistinguishable from an intentional smaller export. Review replacement previews and keep recoverable backups. The limits leave headroom over synthetic catalogs, release metadata and the roughly 403 KiB development ZIP. Check representative real catalog sizes before rollout.

## Access checks

| Surface | Methods and operations | Required authority |
| --- | --- | --- |
| Public catalog and intake | GET public reference and active catalog data, POST submit | Public. Submission switch, input checks, blacklist and quotas apply. Private catalog reads bypass public caching. |
| REST admin catalogs | POST create, PUT/PATCH edit, DELETE remove, GET export | `manage_options` and WordPress authentication. Cookie requests require a REST nonce. |
| REST moderation and Sheets | GET submissions, POST approve/reject, POST preview/import | Same permission and cookie checks. |
| Authenticated AJAX | POST delete strain/edible or activate template, GET export | `manage_options` and action nonce. |
| Admin screens | Catalog edits, taxonomy, settings, imports, template management, queue, blacklist and QR diagnostics | Admin menu capability and action-specific nonce for changes, including individual moderation links. |

## Bundled assets

Review the version, archive member, license, notices and SHA-256 together in `bin/components.json` and `public/js/vendor/LICENSE`. Compare each upstream member byte for byte before updating. Run `python3 bin/components.py --audit` and `python3 tests/packaging/security.py`. Any registry failure leaves the audit incomplete. The Pickr source map identifies NanoPop 2.4.2. The QR source declares ranges for dijkstrajs and encode-utf8. Resolving those ranges for npm audit cannot identify the exact embedded revisions. Repeat the QR and color-picker browser checks after vendor changes.

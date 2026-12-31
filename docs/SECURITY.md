# Security and recovery

## Release verification

### Publishing

The release owner reviews the commit, workflow and version before pushing a new
`vX.Y.Z` tag. A tag push starts publication. Protect the release branch, version
tags, GitHub account and access to the `release` environment. The build runs
with read-only repository access. The publishing job retrieves that build by
artifact ID and checks the repository, tag target, ZIP digest, archive integrity
and version before uploading `ambrosia-dosage-calculator-vX.Y.Z.zip`. The
workflow uses GitHub’s job token. No signing keys or sidecar files are required.

### WordPress updates

The updater trusts GitHub to serve both release metadata and the matching ZIP.
It accepts one canonical ZIP for the latest stable release and requires a
[GitHub asset digest](https://docs.github.com/en/rest/releases/assets) in
`sha256:` format. Installation refetches metadata, requires a newer version,
checks downloaded and temporary file bytes, then validates paths, file types,
unpacked size and the plugin version. Missing digests or ZipArchive block the
update. WordPress update preferences remain in effect.

A checksum detects a damaged or mismatched download. Someone who controls
the GitHub release could replace both the file and its checksum. Investigate
unexpected releases or tag changes before installing. If GitHub access is
compromised, suspend updates and recover from a separately retained good build.

### First installation, direct upgrades and recovery

Sites running 2.27.1 with an empty trusted key list cannot use that updater to
install the new one. Deploy the verified 2.27.2 or later package directly once.
Manual installs and inactive plugins also need explicit verification.

Use the matching reviewed checkout with Python 3.9+ and the expected tag.
Place the versioned ZIP in a private directory. Use the lowercase SHA-256
of the plugin ZIP recorded by the build, or read the asset digest from the
official GitHub release. The Actions artifact wrapper has a different hash.
For a published release, run the following from the plugin checkout with
`private_dir` set to the directory containing the ZIP.

```bash
tag=v2.27.2
zip="ambrosia-dosage-calculator-$tag.zip"
digest=$(gh api "repos/daveambrosia/mushroom-dosage-calc/releases/tags/$tag" \
  --jq ".assets[] | select(.name == \"$zip\") | .digest")
python3 -B bin/verify-release.py "$private_dir" "$tag" "${digest#sha256:}"
```

Stop if verification fails. Keep a private, restore-tested snapshot of the
previous installation. Stage the verified files on the content filesystem,
check permissions on all directories and files, then replace the plugin
directory. Check the active version, public assets, catalog and settings.
If the new installation fails, restore the verified previous build and
recheck the site. Preserve approved data changes during recovery.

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
| Release ZIP | 8 MiB | 30 seconds per request. Use the canonical GitHub URL and authorized GitHub asset redirects. Unpacked size is limited to 32 MiB. |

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

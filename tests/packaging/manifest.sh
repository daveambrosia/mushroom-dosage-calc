#!/usr/bin/env bash
# BUG-022: checkout tests missed the release filter. Compare the exact standalone
# modules WordPress needs in WP_DEBUG and production against a staged plugin.
set -euo pipefail

plugin=${1:?Pass the staged or extracted plugin directory}
diff -u "$(dirname "$0")/../../bin/release-files.txt" <(cd "$plugin" && find . -type f -print | sed "s|^./||" | LC_ALL=C sort)
modules="$plugin/public/js/modules"
expected=(adc-maker-qr{,-modal,-page}{,.min}.js)
missing=0
for file in "${expected[@]}"; do
    if [[ ! -s "$modules/$file" ]]; then
        echo "BUG-022: missing or empty public/js/modules/$file" >&2
        missing=1
    fi
done
diff -u <(printf '%s\n' "${expected[@]}" | LC_ALL=C sort) \
        <(cd "$modules" && printf '%s\n' *.js | LC_ALL=C sort)
exit "$missing"

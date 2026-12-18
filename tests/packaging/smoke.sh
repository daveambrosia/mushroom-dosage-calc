#!/usr/bin/env bash
# BUG-022: exercise the extracted ZIP through a disposable WordPress server.
# Usage: bash tests/packaging/smoke.sh http://127.0.0.1:8080 calculator_id maker_id true|false
set -euo pipefail

url=${1%/}
[[ $url =~ ^http://(127\.0\.0\.1|localhost):[0-9]+$ ]] || exit 2
case "$4" in
    true) suffix='' ;;
    false) suffix='.min' ;;
    *) exit 2 ;;
esac

for page in calculator maker; do
    id=$2
    assets=(js/adc-dialogs js/calculator js/modules/adc-maker-qr js/modules/adc-maker-qr-modal)
    if [[ $page == maker ]]; then
        id=$3
        assets+=(js/modules/adc-maker-qr-page)
    fi
    html=$(curl -fsS --retry 3 --retry-connrefused "$url/?page_id=$id")
    for asset in "${assets[@]}"; do
        src="$url/wp-content/plugins/ambrosia-dosage-calculator/public/$asset$suffix.js"
        if [[ $html != *"src='$src?"* && $html != *"src=\"$src?"* ]]; then
            echo "WP_DEBUG=$4: $page missing script $src" >&2
            exit 1
        fi
        curl -fsS "$src" -o /dev/null
    done
    echo "WP_DEBUG=$4: $page loaded ${#assets[@]} expected script paths"
done

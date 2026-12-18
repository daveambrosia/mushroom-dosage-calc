#!/bin/bash
# Release packaging for Ambrosia Dosage Calculator.
# Usage: ./build-zip.sh [version|--no-stamp]
# --no-stamp packages existing assets at the current version without rebuilding,
# running suites or editing version carriers. Set OUTPUT_DIR to a private directory.
# With no argument, increments the patch version.
#
# Builds assets first (build-min.sh, which rebuilds calculator.js from the
# modules and minifies everything), stamps the version into every file that
# carries one, stages production files into a clean directory, verifies that
# every asset the plugin enqueues actually exists in the package, and zips.
#
# The zip is named ambrosia-dosage-calculator-v<version>.zip — the GitHub
# updater looks for exactly this asset name on a release and refuses to fall
# back to the source zipball, so a release without this file simply does not
# update anyone.

set -euo pipefail

PLUGIN_DIR="$(cd "$(dirname "$0")" && pwd)"
PLUGIN_FILE="$PLUGIN_DIR/ambrosia-dosage-calculator.php"
OUTPUT_DIR="${OUTPUT_DIR:-$PLUGIN_DIR/build}"
SLUG="ambrosia-dosage-calculator"

CURRENT_VERSION=$(grep "define.*ADC_VERSION" "$PLUGIN_FILE" | sed "s/.*'\([0-9.]*\)'.*/\1/")

if [[ ${1:-} == --no-stamp ]]; then
    NEW_VERSION="$CURRENT_VERSION"
else
    if [ -n "${1:-}" ]; then
        NEW_VERSION="$1"
    else
        MAJOR=$(echo "$CURRENT_VERSION" | cut -d. -f1)
        MINOR=$(echo "$CURRENT_VERSION" | cut -d. -f2)
        PATCH=$(echo "$CURRENT_VERSION" | cut -d. -f3)
        PATCH=$((PATCH + 1))
        NEW_VERSION="$MAJOR.$MINOR.$PATCH"
    fi

    echo "Building Ambrosia Dosage Calculator v$NEW_VERSION"
    echo "================================================"

    # Rebuild all assets from source. build-min.sh also runs the PHP syntax
    # check; a build that fails aborts the release (set -e).
    bash "$PLUGIN_DIR/build-min.sh"

    # Run the JS test suite when the toolchain is present.
    if [ -d "$PLUGIN_DIR/node_modules" ]; then
        echo "Running JS tests..."
        ( cd "$PLUGIN_DIR" && npx vitest run --reporter=dot )
    else
        echo "WARNING: node_modules missing — JS tests skipped (npm ci to enable)."
    fi

    # Run the PHP test suite when the WordPress test library is available.
    if [ -n "${WP_TESTS_DIR:-}" ] && [ -f "$PLUGIN_DIR/vendor/bin/phpunit" ]; then
        echo "Running PHP tests..."
        ( cd "$PLUGIN_DIR" && WP_TESTS_DIR="$WP_TESTS_DIR" ./vendor/bin/phpunit )
    else
        echo "WARNING: WP_TESTS_DIR not set or phpunit missing — PHP tests skipped."
    fi

    # ---- Version stamping (portable sed: -i.bak then remove) ----
    sed -i.bak "s/Version: [0-9.]*/Version: $NEW_VERSION/" "$PLUGIN_FILE"
    sed -i.bak "s/define( 'ADC_VERSION', '[0-9.]*' );/define( 'ADC_VERSION', '$NEW_VERSION' );/" "$PLUGIN_FILE"
    rm -f "$PLUGIN_FILE.bak"

    sed -i.bak "s/\"version\": \"[0-9.]*\"/\"version\": \"$NEW_VERSION\"/" "$PLUGIN_DIR/package.json"
    rm -f "$PLUGIN_DIR/package.json.bak"
fi

# Verify every version carrier agrees before packaging. Three carriers since
# readme.txt was dropped in favor of README.md (which is not versioned).
HEADER_VER=$(grep "Version:" "$PLUGIN_FILE" | head -1 | sed 's/.*Version: //' | tr -d ' *')
CONST_VER=$(grep "define.*ADC_VERSION" "$PLUGIN_FILE" | sed "s/.*'\([0-9.]*\)'.*/\1/")
PKG_VER=$(grep '"version"' "$PLUGIN_DIR/package.json" | head -1 | sed 's/.*"version": "\([0-9.]*\)".*/\1/')

echo "Header: $HEADER_VER | Constant: $CONST_VER | package.json: $PKG_VER"
if [ "$HEADER_VER" != "$NEW_VERSION" ] || [ "$CONST_VER" != "$NEW_VERSION" ] || \
   [ "$PKG_VER" != "$NEW_VERSION" ]; then
    echo "ERROR: version mismatch across files — aborting." >&2
    exit 1
fi

# ---- Stage production files ----
TEMP_DIR="$(mktemp -d)"
trap 'rm -rf "$TEMP_DIR"' EXIT
STAGING="$TEMP_DIR/$SLUG"
mkdir -p "$STAGING"
rsync -a "$PLUGIN_DIR/" "$STAGING/" \
    --exclude ".git" \
    --exclude ".github" \
    --exclude ".claude" \
    --exclude "/node_modules" \
    --exclude "/vendor" \
    --exclude "/tests" \
    --exclude "/bin" \
    --exclude "/docs" \
    --exclude "/build" \
    --exclude "build-min.sh" \
    --exclude "build-zip.sh" \
    --exclude "*.zip" \
    --exclude "*.bak" \
    --exclude "*~" \
    --exclude ".DS_Store" \
    --exclude "phpcs.xml" \
    --exclude "phpcs.xml.dist" \
    --exclude "phpstan.neon" \
    --exclude "phpunit.xml.dist" \
    --exclude ".phpunit.result.cache" \
    --exclude ".phpunit.cache" \
    --exclude "eslint.config.mjs" \
    --exclude "vitest.config.mjs" \
    --exclude "package.json" \
    --exclude "package-lock.json" \
    --exclude "composer.json" \
    --exclude "composer.lock" \
    --exclude "README-DEV.md" \
    --exclude "README.md" \
    --exclude "CHANGELOG.md" \
    --exclude "REMEDIATION-PLAN.md" \
    --exclude "public/js/build-js.sh" \
    --exclude "public/js/modules/*.js"

# Unlike the concatenated calculator modules, these scripts are enqueued
# directly. WP_DEBUG requires each unsuffixed file at its original path.
mkdir -p "$STAGING/public/js/modules"
cp "$PLUGIN_DIR"/public/js/modules/adc-maker-qr{,-modal,-page}{,.min}.js "$STAGING/public/js/modules/"

# PHP constructs these URLs with a runtime suffix, invisible to literal grep.
# Require both variants separately, including conditional styles.
for asset in public/js/{calculator,adc-dialogs}.js \
             public/js/modules/adc-maker-qr{,-modal,-page}.js \
             public/css/{calculator,calculator-themes,adc-fonts,adc-dialogs,adc-maker-qr}.css; do
    for suffix in '' .min; do
        path="${asset%.*}$suffix.${asset##*.}"
        if [[ ! -s "$STAGING/$path" ]]; then
            echo "ERROR: enqueued asset missing from package: $path" >&2
            exit 1
        fi
    done
done
# Static URLs such as the QR vendor library have only one exact spelling.
while IFS= read -r asset; do
    if [[ ! -s "$STAGING/$asset" ]]; then
        echo "ERROR: enqueued asset missing from package: $asset" >&2
        exit 1
    fi
done < <(grep -rhoE "'public/[A-Za-z0-9/._-]+\.(js|css)'" "$PLUGIN_DIR"/*.php "$PLUGIN_DIR"/includes "$PLUGIN_DIR"/admin | tr -d "'" | sort -u)

# ---- Zip ----
mkdir -p "$OUTPUT_DIR"
OUTPUT_DIR="$(cd "$OUTPUT_DIR" && pwd)"
ZIP_NAME="$SLUG-v$NEW_VERSION.zip"
rm -f "$OUTPUT_DIR/$ZIP_NAME"
( cd "$(dirname "$STAGING")" && zip -rq "$OUTPUT_DIR/$ZIP_NAME" "$SLUG" )

echo ""
echo "Built: $OUTPUT_DIR/$ZIP_NAME ($(du -h "$OUTPUT_DIR/$ZIP_NAME" | cut -f1))"
echo "Upload this file as a release asset named exactly $ZIP_NAME"

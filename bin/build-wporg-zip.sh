#!/usr/bin/env bash
#
# Builds the zip to submit to WordPress.org: the plugin files only, without
# the QA/production switch (.env, mu-plugins/), dev files or docs listed in
# .distignore. Output: dist/payplug-for-funnelkit-one-click-upsell-<version>.zip
#
set -euo pipefail

cd "$(dirname "$0")/.."

# The slug is the one WordPress.org derives from the plugin name; the main file keeps its name.
SLUG="payplug-for-funnelkit-one-click-upsell"
MAIN="payplug-funnelkit-connector"
HEADER_VERSION=$(grep -oE "^ \* Version:[[:space:]]+[0-9][^[:space:]]*" "$MAIN.php" | grep -oE "[0-9][^[:space:]]*")
CONST_VERSION=$(grep -oE "define\('PAYPLUG_FK_VERSION',[[:space:]]*'[^']+'" "$MAIN.php" | grep -oE "'[^']+'$" | tr -d "'")
STABLE_TAG=$(grep -E "^Stable tag:" readme.txt | sed 's/^Stable tag:[[:space:]]*//')

if [ "$HEADER_VERSION" != "$CONST_VERSION" ] || [ "$HEADER_VERSION" != "$STABLE_TAG" ]; then
  echo "Version mismatch: header=$HEADER_VERSION constant=$CONST_VERSION readme.txt Stable tag=$STABLE_TAG" >&2
  exit 1
fi

STAGING=$(mktemp -d)
trap 'rm -rf "$STAGING"' EXIT
mkdir -p "$STAGING/$SLUG" dist

EXCLUDES=(--exclude=.env --exclude='.env.*' --exclude=mu-plugins)
while IFS= read -r line || [[ -n "$line" ]]; do
  [[ "$line" =~ ^#.*$ || -z "$line" ]] && continue
  EXCLUDES+=("--exclude=${line}")
done < .distignore

rsync -a "${EXCLUDES[@]}" ./ "$STAGING/$SLUG/"

OUT="$PWD/dist/$SLUG-$HEADER_VERSION.zip"
rm -f "$OUT"
(cd "$STAGING" && zip -qr "$OUT" "$SLUG")

echo "Built $OUT"
unzip -l "$OUT"

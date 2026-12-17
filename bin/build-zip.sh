#!/usr/bin/env bash
# Build woo-marketplace-mcp.zip from the last commit. Usage: npm run build:zip
set -euo pipefail
cd "$(dirname "$0")/.."

SLUG=woo-marketplace-mcp
# Only these are shipped. A new top-level file or folder must be added here.
FILES=("$SLUG.php" uninstall.php LICENSE src assets)

header=$(git show "HEAD:$SLUG.php" | sed -n 's/^ \* Version: *//p')
constant=$(git show "HEAD:$SLUG.php" | sed -n "s/.*WOO_MARKETPLACE_MCP_VERSION', '\(.*\)'.*/\1/p")
package=$(git show HEAD:package.json | sed -n 's/^.*"version": "\(.*\)".*/\1/p')
if [ -z "$header" ] || [ "$header" != "$constant" ] || [ "$header" != "$package" ]; then
	echo "Versions differ: plugin header '$header', constant '$constant', package.json '$package'." >&2
	exit 1
fi

if [ -n "$(git status --porcelain -- "${FILES[@]}")" ]; then
	echo "Warning: uncommitted changes are not in the zip." >&2
fi

rm -f "$SLUG.zip"
git archive --format=zip --prefix="$SLUG/" -o "$SLUG.zip" HEAD "${FILES[@]}"
echo "Built $SLUG.zip, version $header, from commit $(git rev-parse --short HEAD)."

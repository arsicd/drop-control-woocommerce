#!/usr/bin/env bash
set -euo pipefail

here="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
cd "$here/.."
root="$(cd "$here/.." && pwd)"
slug="drop-control-woocommerce"
dist="$root/dist"
main="$root/$slug.php"

version="$(sed -n 's/^ \* Version:[[:space:]]*\([^[:space:]]*\).*/\1/p' "$main" | head -1)"
constant="$(sed -n "s/.*define('DC_WOO_VERSION',[[:space:]]*'\([^']*\)').*/\1/p" "$main" | head -1)"

if [[ -z "$version" || -z "$constant" ]]; then
  echo "package: could not read the plugin version" >&2
  exit 1
fi

if [[ "$version" != "$constant" ]]; then
  echo "package: header version $version disagrees with DC_WOO_VERSION $constant" >&2
  exit 1
fi

lint_php() {
  local php
  php="$(command -v php || true)"

  if [[ -z "$php" ]]; then
    if ! docker image inspect drop-control-woo-php >/dev/null 2>&1; then
      docker build -q -t drop-control-woo-php -f "$root/docker/php.Dockerfile" "$root/docker" >/dev/null
    fi

    docker run --rm -v "$1":/lint -w /lint drop-control-woo-php \
      bash -lc 'for f in $(find . -name "*.php"); do php -l "$f" || exit 1; done' >/dev/null
    return 0
  fi

  local failed=0
  while IFS= read -r -d '' file; do
    "$php" -l "$file" >/dev/null || failed=1
  done < <(find "$1" -name '*.php' -print0)

  return "$failed"
}

stage="$(mktemp -d)"
trap 'rm -rf "$stage"' EXIT

mkdir -p "$stage/$slug/src" "$dist"

cp "$main" "$stage/$slug/$slug.php"
cp "$root/uninstall.php" "$stage/$slug/uninstall.php"
cp "$root/LICENSE" "$stage/$slug/LICENSE"
cp "$root/README.md" "$stage/$slug/README.md"
cp "$root/CHANGELOG.md" "$stage/$slug/CHANGELOG.md"
cp -R "$root/src/." "$stage/$slug/src/"

find "$stage/$slug" -type f \
  \( -name '.DS_Store' -o -name '*.sim' -o -name '.sim*' \) -delete
find "$stage/$slug" -type d -name '.DS_Store' -delete

lint_php "$stage/$slug"

epoch="${SOURCE_DATE_EPOCH:-}"
released="$(sed -n "s/^## \[$version\] - \([0-9-]*\)$/\1/p" "$root/CHANGELOG.md" | head -1)"

if [[ -z "$epoch" ]]; then
  if [[ -z "$released" ]]; then
    echo "package: CHANGELOG.md has no dated [$version] section and SOURCE_DATE_EPOCH is not set" >&2
    exit 1
  fi

  if ! epoch="$(date -u -d "$released 00:00:00" +%s 2>/dev/null || date -j -u -f '%Y-%m-%d %H:%M:%S' "$released 00:00:00" +%s)"; then
    echo "package: could not parse the [$version] release date $released" >&2
    exit 1
  fi
fi

stamp="$(date -u -r "$epoch" +%Y%m%d%H%M.%S 2>/dev/null || date -u -d "@$epoch" +%Y%m%d%H%M.%S)"

find "$stage/$slug" -exec touch -h -t "$stamp" {} +

rm -f "$dist/$slug-$version.zip" "$dist/$slug.zip"

(
  cd "$stage"
  find "$slug" -print0 | LC_ALL=C sort -z | TZ=UTC zip -Xqr "$dist/$slug-$version.zip" -@
  find "$slug" -print0 | LC_ALL=C sort -z | TZ=UTC zip -Xqr "$dist/$slug.zip" -@
)

echo "package: $dist/$slug-$version.zip"
echo "package: $dist/$slug.zip"

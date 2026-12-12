#!/usr/bin/env bash
# Builds wallet-upload.zip: extract it in the cPanel HOME folder (the one that contains public_html).
# It creates public_html/wallet (public part) and wallet-private (secrets, outside the web root).
# Usage: tools/make-upload-zip.sh <output-dir>
set -euo pipefail
HERE="$(cd "$(dirname "$0")/.." && pwd)"; OUT="$(cd "${1:?usage: make-upload-zip.sh <output-dir>}" && pwd)"
T="$(mktemp -d)"; trap 'rm -rf "$T"' EXIT
mkdir -p "$T/public_html/wallet" "$T/wallet-private/certs" "$T/wallet-private/storage"
cp -r "$HERE/public/." "$T/public_html/wallet/"
[ "${WITH_CHECK:-0}" = 1 ] && cp "$HERE/../wallet-console/hosting-check.php" "$T/public_html/wallet/hosting-check.php"
cp -r "$HERE/private/src" "$T/wallet-private/src"
cp "$HERE/private/admin.html" "$HERE/private/.htaccess" "$HERE/private/config.sample.php" "$T/wallet-private/"
touch "$T/wallet-private/certs/.keep" "$T/wallet-private/storage/.keep"
# config.php ready for this clinic; only 3 values to fill (marked CHANGE-ME / FILL-ME)
sed -e "s#'enabled'       => false,#'enabled'       => true,#" \
    -e "s#'team_id'       => '',  #'team_id'       => '${TEAM_ID:-FILL-ME}',  #" \
    -e "s#'pass_type_id'  => 'pass.com.example.clinic',#'pass_type_id'  => 'pass.com.sdentalcenter.card',#" \
    "$HERE/private/config.sample.php" > "$T/wallet-private/config.php"
grep -q "'team_id'       => '${TEAM_ID:-FILL-ME}'" "$T/wallet-private/config.php"
grep -q "'pass_type_id'  => 'pass.com.sdentalcenter.card'" "$T/wallet-private/config.php"
rm -f "$OUT/wallet-upload.zip"
(cd "$T" && zip -qr "$OUT/wallet-upload.zip" public_html wallet-private)
echo "$OUT/wallet-upload.zip"

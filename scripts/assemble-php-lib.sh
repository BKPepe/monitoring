#!/usr/bin/env bash
# Puts PHPMailer, the library that sends e-mail, into DEST/lib in the version
# scripts/php-lib/composer.lock pins, and refuses a copy that is not whole.
#
#   scripts/assemble-php-lib.sh DEST
#   scripts/assemble-php-lib.sh --check DEST   (only looks, needs no composer)
#
# The library is not in the repository. Dependabot raises composer.lock, the
# suites send an e-mail through the new version, and nobody copies files by
# hand. deploy-status.yml and quality.yml run this on apps/status, release.yml
# on the package's status/, and so does whoever runs the server from the source.
#
# The two files of composer have a folder of their own: Psalm refuses to run in
# a root with a composer.json and no vendor/, and apps/status goes up whole.
#
# A server without the library sends through PHP's mail(), which confirms
# nothing, and only its list of sent messages names the reason. So every caller
# fails here instead.
set -euo pipefail

only_check=false
if [ "${1:-}" = --check ]; then
  only_check=true
  shift
fi
if [ "$#" -ne 1 ] || [ ! -d "$1" ]; then
  echo "usage: $0 [--check] DEST (an existing directory)" >&2
  exit 2
fi
dest=${1%/}
pins="$(cd "$(dirname "$0")" && pwd)/php-lib"

if [ "$only_check" = false ]; then
  command -v composer > /dev/null || { echo "::error::composer is needed to fetch PHPMailer (https://getcomposer.org)"; exit 1; }
  # In a folder of its own: no vendor/ is left in what gets uploaded, and no
  # code of the package runs here.
  work=$(mktemp -d)
  trap 'rm -rf "$work"' EXIT
  cp "$pins/composer.json" "$pins/composer.lock" "$work/"
  composer install --working-dir="$work" --no-dev --no-scripts --no-plugins --no-autoloader \
    --prefer-dist --no-interaction --no-progress
  from="$work/vendor/phpmailer/phpmailer"
  mkdir -p "$dest/lib"
  # LGPL-2.1 asks for its text with every copy.
  cp "$from/src/PHPMailer.php" "$from/src/SMTP.php" "$from/src/Exception.php" "$from/LICENSE" "$dest/lib/"
fi

# The files as the server loads them, and their version against the lock.
php -d display_errors=stderr -- "$dest/lib" "$pins/composer.lock" << 'PHPEOF'
<?php
[, $lib, $lock] = $argv;
foreach (['Exception.php', 'PHPMailer.php', 'SMTP.php', 'LICENSE'] as $file) {
    if (!is_file("$lib/$file") || filesize("$lib/$file") === 0) {
        echo "::error::$lib/$file is missing or empty, run scripts/assemble-php-lib.sh\n";
        exit(1);
    }
}
require "$lib/Exception.php";
require "$lib/PHPMailer.php";
require "$lib/SMTP.php";
$packages = json_decode((string)file_get_contents($lock), true)['packages'] ?? [];
$want = ltrim(array_column($packages, 'version', 'name')['phpmailer/phpmailer'] ?? '', 'v');
$have = [PHPMailer\PHPMailer\PHPMailer::VERSION, PHPMailer\PHPMailer\SMTP::VERSION];
if ($have !== [$want, $want]) {
    echo '::error::PHPMailer in ' . $lib . ' is ' . implode(' and ', array_unique($have)) . ", composer.lock wants $want\n";
    exit(1);
}
echo "PHPMailer $want\n";
PHPEOF

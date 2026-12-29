#!/usr/bin/env bash
# Uploads the new public_html/.htaccess and takes it back when the site answers
# differently after it. A step of deploy-root.yml, in a file of its own so that
# put-htaccess.test.mjs can run it against a pretend server.
#
# Usage: put-htaccess.sh ORIGINAL NEW STATUSES
#   ORIGINAL  the live file as this run downloaded it
#   NEW       the same file with our block
#   STATUSES  what the pages answered before (deploy.mjs statuses)
#
# The hosting allows only a few FTP logins at a time, and right after an upload
# they are not free yet. So a transfer gets three tries, 20 seconds apart. Only
# NEW gets one: when it breaks off, half a file stands over the whole domain,
# and the original goes back at once.
set -uo pipefail
original=$1
new=$2
statuses=$3
here=$(cd "$(dirname "$0")" && pwd)
live=$(mktemp)
trap 'rm -f "$live"' EXIT

ftp() {
  curl --silent --show-error --ssl-reqd --ftp-pasv --connect-timeout 20 --max-time 120 \
    --user "$FTP_USERNAME:$FTP_PASSWORD" "$@" "ftp://$FTP_SERVER/public_html/.htaccess"
}

three_times() {
  "$@" || { sleep 20 && "$@"; } || { sleep 20 && "$@"; }
}

restore() {
  echo "::error::$1 - restoring the original public_html/.htaccess"
  if three_times ftp -T "$original"; then
    echo "The original is back."
  elif three_times ftp -o "$live" && cmp -s "$live" "$original"; then
    echo "The upload of the original failed too, but it is still the live file."
  else
    echo "::error::RESTORE FAILED - put the portal's .htaccess back by hand now, its copy is htaccess.before-deploy next to public_html"
  fi
  exit 1
}

# The portal's own deploy or cPanel may have written the file since this run
# downloaded it, and NEW does not have what they wrote.
if ! three_times ftp -o "$live"; then
  echo "::error::public_html/.htaccess could not be read again, nothing was uploaded"
  exit 1
fi
if ! cmp -s "$live" "$original"; then
  echo "::error::public_html/.htaccess changed since this run read it, nothing was uploaded. Run the workflow again with parts = root."
  exit 1
fi

ftp -T "$new"
rc=$?
case $rc in
  0) ;;
  # No address, no connection, no TLS or no login: the file was not touched.
  6 | 7 | 35 | 60 | 64 | 67)
    echo "::error::.htaccess was not uploaded (curl $rc), the live file is the original. Run the workflow again with parts = root."
    exit 1
    ;;
  *) restore "the upload of .htaccess broke off (curl $rc)" ;;
esac

sleep 5
node "$here/deploy.mjs" same-statuses "$statuses" || restore "the site answers differently after the .htaccess change"

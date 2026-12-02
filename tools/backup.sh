#!/usr/bin/env bash
# Run on the authorized plant server. Credentials remain in a protected MySQL
# option file; only the encrypted stream is written to the destination.
set -euo pipefail
umask 077
if [[ $# != 4 ]]; then
  echo 'Usage: tools/backup.sh /secure/mysql-client.cnf database age-recipient /backup/ppms.sql.age' >&2
  exit 2
fi
credential_file=$1
database_name=$2
recipient=$3
destination=$4
[[ -f "$credential_file" && "$database_name" =~ ^[A-Za-z0-9_]+$ ]] || { echo 'Invalid credential file or database name.' >&2; exit 2; }
[[ ! -e "$destination" ]] || { echo 'Choose a new backup filename; existing backups are never overwritten.' >&2; exit 2; }
command -v mysqldump >/dev/null
command -v age >/dev/null
partial_file="${destination}.partial"
[[ ! -e "$partial_file" ]] || { echo 'A partial backup exists. Inspect it before retrying.' >&2; exit 2; }
trap 'rm -f -- "$partial_file"' EXIT
mysqldump --defaults-extra-file="$credential_file" --single-transaction --routines --triggers --hex-blob --set-gtid-purged=OFF --no-tablespaces "$database_name" | age --recipient "$recipient" --output "$partial_file"
[[ -s "$partial_file" ]] || { echo 'Backup is empty.' >&2; exit 1; }
mv -- "$partial_file" "$destination"
trap - EXIT
echo 'Encrypted database backup created.'

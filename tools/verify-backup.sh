#!/usr/bin/env bash
# The target must be an existing, empty disposable verification database.
# This deliberately never restores over a production database.
set -euo pipefail
if [[ $# != 4 ]]; then
  echo 'Usage: tools/verify-backup.sh /secure/mysql-client.cnf ppms_restore_test_name /secure/age-identity backup.sql.age' >&2
  exit 2
fi
credential_file=$1
database_name=$2
identity_file=$3
backup_file=$4
[[ "$database_name" =~ ^ppms_restore_test_[A-Za-z0-9_]+$ && -f "$credential_file" && -f "$identity_file" && -f "$backup_file" ]] || { echo 'Provide a disposable restore-test database and valid files.' >&2; exit 2; }
command -v mysql >/dev/null
command -v age >/dev/null
table_count=$(mysql --defaults-extra-file="$credential_file" --batch --skip-column-names -e "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema='${database_name}'")
[[ "$table_count" == 0 ]] || { echo 'The restore-test database must be empty.' >&2; exit 2; }
age --decrypt --identity "$identity_file" "$backup_file" | mysql --defaults-extra-file="$credential_file" "$database_name"
mysql --defaults-extra-file="$credential_file" --batch "$database_name" <<'SQL'
SELECT COUNT(*) AS restored_production_records FROM form_records;
SELECT COUNT(*) AS restored_material_lots FROM material_lots;
SELECT COUNT(*) AS balance_mismatches FROM (
 SELECT b.lot_id FROM inventory_balances b LEFT JOIN location_balances l ON l.lot_id=b.lot_id
 GROUP BY b.lot_id,b.quantity HAVING b.quantity<>COALESCE(SUM(l.quantity),0)
) AS differences;
SQL
mismatch_count=$(mysql --defaults-extra-file="$credential_file" --batch --skip-column-names "$database_name" -e 'SELECT COUNT(*) FROM (SELECT b.lot_id FROM inventory_balances b LEFT JOIN location_balances l ON l.lot_id=b.lot_id GROUP BY b.lot_id,b.quantity HAVING b.quantity<>COALESCE(SUM(l.quantity),0)) AS differences')
[[ "$mismatch_count" == 0 ]] || { echo 'Restored inventory failed reconciliation.' >&2; exit 1; }
echo 'Restore verification completed; inventory balances reconciled.'

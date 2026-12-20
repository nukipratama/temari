#!/bin/sh
# Creates or converges the migrate account, as root, inside the mysql container.
# Only the deploy's migrate steps connect as it (compose.prod.yaml's `migrator`);
# the app's own DB_USERNAME holds DML only. Safe to run on every deploy:
#
#   DB_MIGRATE_PASSWORD=... docker compose -f compose.prod.yaml exec -T -e DB_MIGRATE_PASSWORD mysql sh -s < scripts/deploy/ensure-migrate-user.sh
set -eu

if [ -z "${DB_MIGRATE_PASSWORD:-}" ]; then
  echo "DB_MIGRATE_PASSWORD is empty; set it in /opt/temari/.env (key listed in .env.example)." >&2
  exit 1
fi

main_db="${DB_DATABASE:?DB_DATABASE is not set in the mysql container}"
analytics_db="${DB_ANALYTICS_DATABASE:-temari_analytics}"
password=$(printf '%s' "$DB_MIGRATE_PASSWORD" | sed -e 's/\\/\\\\/g' -e "s/'/\\\\'/g")
account="'temari_migrate'@'%'"

export MYSQL_PWD="$MYSQL_ROOT_PASSWORD"
mysql -h 127.0.0.1 -uroot <<SQL
CREATE USER IF NOT EXISTS $account IDENTIFIED BY '$password';
ALTER USER $account IDENTIFIED BY '$password';
REVOKE ALL PRIVILEGES, GRANT OPTION FROM $account;
GRANT ALL PRIVILEGES ON \`$main_db\`.* TO $account;
GRANT ALL PRIVILEGES ON \`$analytics_db\`.* TO $account;
SQL

echo "temari_migrate ready on '$main_db' and '$analytics_db'"

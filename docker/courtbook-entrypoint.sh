#!/bin/sh
set -e

PORT="${PORT:-8080}"

echo "Using PORT=$PORT"

sed -i "s/Listen 80/Listen ${PORT}/" /etc/apache2/ports.conf
sed -i "s/:80/:${PORT}/" /etc/apache2/sites-enabled/000-default.conf

cat /etc/apache2/ports.conf
cat /etc/apache2/sites-enabled/000-default.conf

DB_HOST_VALUE="${CB_DB_HOST:-${MYSQLHOST:-}}"
DB_PORT_VALUE="${CB_DB_PORT:-${MYSQLPORT:-3306}}"
DB_NAME_VALUE="${CB_DB_NAME:-${MYSQLDATABASE:-}}"
DB_USER_VALUE="${CB_DB_USER:-${MYSQLUSER:-}}"
DB_PASS_VALUE="${CB_DB_PASS:-${MYSQLPASSWORD:-}}"

if [ -n "$DB_HOST_VALUE" ] && [ -n "$DB_NAME_VALUE" ] && [ -n "$DB_USER_VALUE" ]; then
  for _ in $(seq 1 30); do
    if mysql --protocol=TCP --host="$DB_HOST_VALUE" --port="$DB_PORT_VALUE" \
      --user="$DB_USER_VALUE" --password="$DB_PASS_VALUE" \
      --database="$DB_NAME_VALUE" -e "SELECT 1 FROM users LIMIT 1" >/dev/null 2>&1; then
      break
    fi

    if mysql --protocol=TCP --host="$DB_HOST_VALUE" --port="$DB_PORT_VALUE" \
      --user="$DB_USER_VALUE" --password="$DB_PASS_VALUE" \
      --database="$DB_NAME_VALUE" -e "SELECT 1" >/dev/null 2>&1; then
      echo "Initializing CourtBook database..."
      mysql --protocol=TCP --host="$DB_HOST_VALUE" --port="$DB_PORT_VALUE" \
        --user="$DB_USER_VALUE" --password="$DB_PASS_VALUE" \
        --database="$DB_NAME_VALUE" < /var/www/html/database/courtbook_db.sql
      break
    fi

    echo "Waiting for MySQL..."
    sleep 2
  done
fi

if [ -z "$PORT" ]; then
  PORT=8080
fi

echo "Using PORT=$PORT"

exec apache2-foreground

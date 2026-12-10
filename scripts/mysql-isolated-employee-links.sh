#!/usr/bin/env bash
# Arranca un MySQL 8.4 desechable (sin red, solo socket, datadir temporal),
# ejecuta tests/Feature/Portal/EmployeeUserLinkMySqlTest.php y lo destruye.
# No se conecta a ninguna base existente.
set -euo pipefail

MYSQLD="${MYSQLD:-/opt/homebrew/opt/mysql@8.4/bin/mysqld}"
MYSQL="${MYSQL:-/opt/homebrew/opt/mysql@8.4/bin/mysql}"
ROOT_DIR="$(cd "$(dirname "$0")/.." && pwd)"

"$MYSQLD" --version | grep -q ' 8\.4\.' || { echo "Se necesita mysqld 8.4" >&2; exit 1; }

WORK="$(mktemp -d /tmp/fintrax-mysql-isolated.XXXXXX)"
SOCKET="$WORK/mysql.sock"
DATABASE="fintrax_isolated_links"
PID=""

cleanup() {
  if [[ -n "$PID" ]] && kill -0 "$PID" 2>/dev/null; then
    "$MYSQL" --socket="$SOCKET" -uroot -e 'shutdown' 2>/dev/null || kill "$PID" 2>/dev/null || true
    wait "$PID" 2>/dev/null || true
  fi
  rm -rf "$WORK"
}
trap cleanup EXIT

"$MYSQLD" --no-defaults --initialize-insecure --datadir="$WORK/data" --log-error="$WORK/init.log"
"$MYSQLD" --no-defaults --datadir="$WORK/data" --socket="$SOCKET" --skip-networking \
  --mysqlx=OFF --pid-file="$WORK/mysqld.pid" --log-error="$WORK/mysqld.log" &
PID=$!

for _ in $(seq 1 60); do
  "$MYSQL" --socket="$SOCKET" -uroot -e 'select 1' >/dev/null 2>&1 && break
  sleep 0.5
done
"$MYSQL" --socket="$SOCKET" -uroot -e "create database $DATABASE character set utf8mb4 collate utf8mb4_unicode_ci"

cd "$ROOT_DIR"
FINTRAX_ISOLATED_MYSQL_SOCKET="$SOCKET" FINTRAX_ISOLATED_MYSQL_DATABASE="$DATABASE" \
  php -d memory_limit=768M vendor/bin/phpunit tests/Feature/Portal/EmployeeUserLinkMySqlTest.php "$@"

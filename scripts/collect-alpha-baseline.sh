#!/usr/bin/env bash
# Collect release evidence and local backup files without changing the installation.
set -euo pipefail
umask 077

read -r -p 'مسیر پوشه نصب YASB [پوشه فعلی]: ' yasb_dir </dev/tty
cd -- "${yasb_dir:-.}"
root=$(pwd -P)
[[ -f table.php && -f panel/login.php ]] || { echo 'این مسیر پوشه نصب YASB نیست.' >&2; exit 1; }
base=$(cd -- "${YASB_EVIDENCE_PARENT:-$HOME}" && pwd -P)
out=$(mktemp -d "$base/yasb-alpha.XXXXXXXX")
case "$out/" in "$root/"*) rmdir -- "$out"; echo 'پوشه خروجی باید بیرون از نصب وب باشد.' >&2; exit 1;; esac
trap 'rm -f -- "$out/db.sql.gz.part" "$out/code-private.tar.gz.part"; unset native_pass' EXIT
printf 'Private output: %s\n' "$out"

services=$(docker compose ps --status running --services 2>/dev/null || true)
mode=native
if grep -qx app <<<"$services" && grep -qx db <<<"$services" &&
   [[ $(docker compose exec -T app sh -c 'printf %s "${DB_HOST:-db}"') == db ]]; then
  mode=compose
  db_name=$(docker compose exec -T app sh -c 'printf %s "${DB_NAME:-}"')
else
  read -r -p 'نام دیتابیس YASB: ' db_name </dev/tty
  read -r -p 'میزبان دیتابیس [localhost]: ' db_host </dev/tty
  read -r -p 'پورت دیتابیس [پیش‌فرض]: ' db_port </dev/tty
  read -r -p 'کاربر مجاز بکاپ: ' db_user </dev/tty
  read -r -s -p 'رمز دیتابیس [ورودی پنهان]: ' native_pass </dev/tty; printf '\n'
  read -r -p 'نسخه PHP وبِ دامنه YASB [اگر معلوم نیست Enter]: ' web_php </dev/tty
  [[ -n "$db_name" && -n "$db_user" ]]
fi

db_worker='set -eu
mode=$1; action=$2; schema=$3; user=$4; shift 4
if [ "$mode" = compose ]; then
  schema=${schema:-${MYSQL_DATABASE:-${MARIADB_DATABASE:-}}}
  user=root
  MYSQL_PWD=${MYSQL_ROOT_PASSWORD:-${MARIADB_ROOT_PASSWORD:-}}
  secret_file=${MYSQL_ROOT_PASSWORD_FILE:-${MARIADB_ROOT_PASSWORD_FILE:-}}
  if [ -z "$MYSQL_PWD" ] && [ -n "$secret_file" ]; then MYSQL_PWD=$(cat "$secret_file"); fi
  export MYSQL_PWD
fi
[ -n "$schema" ] || { echo "No database selected." >&2; exit 1; }
host=${YASB_DB_HOST:-localhost}
port=${YASB_DB_PORT:-}
if [ "$action" = sql ]; then
  client=$(command -v mariadb || command -v mysql)
  if [ -n "$port" ]; then set -- --protocol=tcp --port="$port" "$@"; fi
  exec "$client" --host="$host" --user="$user" --database="$schema" --batch --skip-column-names "$@"
fi
dump=$(command -v mariadb-dump || command -v mysqldump)
help=$("$dump" --help 2>&1)
set -- --single-transaction --quick --hex-blob --skip-lock-tables --skip-add-drop-table --triggers --routines --events
case "$help" in *--no-tablespaces*) set -- "$@" --no-tablespaces;; esac
case "$help" in *--set-gtid-purged*) set -- "$@" --set-gtid-purged=OFF;; esac
case "$help" in *--column-statistics*) set -- "$@" --column-statistics=0;; esac
if [ -n "$port" ]; then set -- --protocol=tcp --port="$port" "$@"; fi
exec "$dump" --host="$host" --user="$user" "$@" -- "$schema"'

db() {
  local action=$1; shift
  if [[ "$mode" == compose ]]; then
    docker compose exec -T db sh -c "$db_worker" sh compose "$action" "$db_name" root "$@"
  else
    YASB_DB_HOST="${db_host:-localhost}" YASB_DB_PORT="$db_port" MYSQL_PWD="$native_pass" \
      sh -c "$db_worker" sh native "$action" "$db_name" "$db_user" "$@"
  fi
}

code_stamp() {
  for file in version table.php panel/login.php scripts/manual-sales.php composer.lock; do
    if [[ -f "$file" ]]; then sha256sum -- "$file"; fi
  done
}
before=$(code_stamp)
{
  printf 'capture_start_utc=%s\ninstall_mode=%s\n' "$(date -u +%FT%TZ)" "$mode"
  printf 'kernel_arch=%s\n' "$(uname -sm)"
  if [[ -r /etc/os-release ]]; then grep -E '^(ID|VERSION_ID)=' /etc/os-release || true; fi
  if git_top=$(git rev-parse --show-toplevel 2>/dev/null) && [[ "$git_top" == "$root" ]]; then
    git log -1 --format='git_sha=%H%ngit_commit_time=%cI'
    state=$(git status --porcelain --untracked-files=no)
    if [[ -n "$state" ]]; then echo 'tracked_files_modified=yes'; else echo 'tracked_files_modified=no'; fi
  else
    echo 'git_sha=unavailable'
  fi
  if [[ -r version ]]; then printf 'installed_label='; head -n 1 version; fi
  printf '\n[Installed file hashes]\n%s\n' "$before"
  printf '\n[PHP runtime]\n'
  if [[ "$mode" == compose ]]; then
    docker compose exec -T app php -v | sed -n '1p'
    docker compose exec -T app php-fpm -v | sed -n '1p' || echo 'web_php=unverified'
    docker compose exec -T app php -m
    for service in app db; do
      printf '%s_image=' "$service"
      docker inspect --format '{{.Image}}' "$(docker compose ps -q "$service")"
    done
    if grep -qx nginx <<<"$services"; then docker compose exec -T nginx nginx -v 2>&1 || true; fi
  else
    printf 'web_php_reported=%s\n' "${web_php:-unverified}"
    if command -v php >/dev/null; then php -v | sed -n '1p'; php -m; else echo 'php_cli=unavailable'; fi
  fi
} > "$out/report.txt"

# Keep the installed source together with the dump, omitting standard credentials and local backups.
if tar --one-file-system --exclude='./.git' --exclude='.env*' --exclude='./config.php' \
    --exclude='./logs' --exclude='./backups' --exclude='./cronbot/.runtime' --exclude='*.log' \
    --exclude='*.sql.gz' --exclude='*.sql.zst' \
    --exclude='dump*.sql' --exclude='backup*.sql' --exclude='*.pem' --exclude='*.key' \
    -czf "$out/code-private.tar.gz.part" . 2>"$out/code-private.log"; then
  mv -- "$out/code-private.tar.gz.part" "$out/code-private.tar.gz"
  echo 'code_archive=exported' >> "$out/report.txt"
else
  echo 'code_archive=incomplete' >> "$out/report.txt"
fi

printf '\n[Database metadata]\n' >> "$out/report.txt"
db sql -e "SELECT CONCAT('database_version=',VERSION()), CONCAT('vendor=',@@version_comment), CONCAT('lower_case_table_names=',@@lower_case_table_names);
SELECT DEFAULT_CHARACTER_SET_NAME, DEFAULT_COLLATION_NAME FROM information_schema.SCHEMATA WHERE SCHEMA_NAME=DATABASE();
SELECT COALESCE(ENGINE,'n/a'), COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_TYPE='BASE TABLE' GROUP BY ENGINE;" >> "$out/report.txt"
base_tables=$(db sql -e "SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_TYPE='BASE TABLE'")
anchors=$(db sql -e "SELECT COUNT(DISTINCT LOWER(TABLE_NAME)) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND LOWER(TABLE_NAME) IN ('user','invoice','payment_report','admin')")
other_engines=$(db sql -e "SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_TYPE='BASE TABLE' AND COALESCE(ENGINE,'') <> 'InnoDB'")
if [[ "$anchors" != 4 || "$other_engines" != 0 ]]; then
  printf 'snapshot_status=not_exported tables=%s yasb_tables=%s non_innodb=%s\n' "$base_tables" "$anchors" "$other_engines" >> "$out/report.txt"
  cat "$out/report.txt"; exit 2
fi

printf '\nsnapshot_start_utc=%s\n' "$(date -u +%FT%TZ)" >> "$out/report.txt"
if ! db dump 2>"$out/backup-private.log" | gzip -c > "$out/db.sql.gz.part"; then
  echo 'snapshot_status=failed' >> "$out/report.txt"
  cat "$out/report.txt"; exit 1
fi
gzip -t "$out/db.sql.gz.part"
mv -- "$out/db.sql.gz.part" "$out/db.sql.gz"
printf 'snapshot_end_utc=%s\nsnapshot_status=exported\n' "$(date -u +%FT%TZ)" >> "$out/report.txt"

if [[ "$(code_stamp)" == "$before" ]]; then echo 'sampled_code_fingerprint_stable=yes'; else echo 'sampled_code_fingerprint_stable=no'; fi >> "$out/report.txt"
(cd "$out"; sha256sum db.sql.gz; if [[ -f code-private.tar.gz ]]; then sha256sum code-private.tar.gz; fi) >> "$out/report.txt"
cat "$out/report.txt"
printf '\nSend only report.txt. Keep the archives and private logs at %s\n' "$out"

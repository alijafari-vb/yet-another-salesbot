#!/usr/bin/env bash
# Collect release evidence and local backup files without changing the installation.
set -euo pipefail
umask 077

set +x
base=$(cd -- "${YASB_EVIDENCE_PARENT:-$HOME}" && pwd -P)
out=$(mktemp -d "$base/yasb-alpha.XXXXXXXX")
trap 'rm -f -- "$out/db.sql.gz.part" "$out/code-private.tar.gz.part"; unset native_pass config_db' EXIT
report="$out/report.txt"
printf 'capture_start_utc=%s\n' "$(date -u +%FT%TZ)" > "$report"
printf 'Private output: %s\n' "$out"

fail() {
  printf 'snapshot_status=not_exported\nreason=%s\n' "$1" >> "$report"
  cat "$report"
  exit 2
}

is_yasb() {
  [[ -f "$1/config.php" && -f "$1/table.php" && -f "$1/panel/login.php" && -f "$1/botapi.php" ]] &&
    grep -Eq 'Payment_report|Faoxima' "$1/table.php"
}

requested_root=${YASB_ROOT:-}
if [[ -n "$requested_root" ]]; then
  requested_root=$(cd -- "$requested_root" && pwd -P) || fail requested_root_unavailable
  is_yasb "$requested_root" || fail requested_root_not_yasb
fi

declare -A compose_apps=() native_roots=()
while IFS= read -r container; do
  [[ -n "$container" ]] || continue
  mount=$(docker inspect --format '{{range .Mounts}}{{if eq .Destination "/var/www/faoxima"}}{{.Source}}{{end}}{{end}}' "$container" 2>/dev/null) || continue
  [[ -n "$mount" ]] && is_yasb "$mount" || continue
  mount=$(cd -- "$mount" && pwd -P)
  [[ -z "$requested_root" || "$mount" == "$requested_root" ]] || continue
  compose_apps[$container]=$mount
done < <(docker ps --filter label=com.docker.compose.service=app --format '{{.ID}}' 2>/dev/null || true)

mode=native
if (( ${#compose_apps[@]} > 1 )); then
  fail multiple_running_yasb_compose_apps
elif (( ${#compose_apps[@]} == 1 )); then
  mode=compose
  for app_container in "${!compose_apps[@]}"; do root=${compose_apps[$app_container]}; done
elif [[ -n "$requested_root" ]]; then
  root=$requested_root
else
  candidate=$(pwd -P)
  while [[ "$candidate" != / ]] && ! is_yasb "$candidate"; do candidate=$(dirname -- "$candidate"); done
  if [[ "$candidate" != / ]]; then
    native_roots[$candidate]=1
  fi
  # Look only in the standard installer path and common application/web roots.
  while IFS= read -r -d '' config; do
    candidate=${config%/config.php}
    is_yasb "$candidate" || continue
    candidate=$(cd -- "$candidate" && pwd -P)
    native_roots[$candidate]=1
  done < <(find /opt /var/www /srv/www /www/wwwroot /usr/share/nginx/html /home \
    -maxdepth 6 -type f -name config.php -print0 2>/dev/null || true)
  if (( ${#native_roots[@]} == 0 )); then fail yasb_installation_not_found; fi
  if (( ${#native_roots[@]} > 1 )); then fail multiple_yasb_installations; fi
  for root in "${!native_roots[@]}"; do :; done
fi
case "$out/" in "$root/"*) rm -f -- "$report"; rmdir -- "$out"; echo 'Output directory is inside the web installation.' >&2; exit 2;; esac
cd -- "$root"
printf 'install_mode=%s\n' "$mode" >> "$report"

# Read literal PHP assignments only. Never load the installed application or print credentials.
php_config_reader=$(cat <<'PHP'
$names = array_flip(array_slice($argv, 2));
$source = file_get_contents($argv[1]);
if ($source === false) exit(2);
$tokens = array_values(array_filter(token_get_all($source), static fn ($token) =>
    !is_array($token) || !in_array($token[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)));
$values = [];
foreach ($tokens as $i => $token) {
    if (!is_array($token) || $token[0] !== T_VARIABLE || !isset($names[substr($token[1], 1)])) continue;
    $literal = $tokens[$i + 2] ?? null;
    if (($tokens[$i + 1] ?? null) !== '=' || ($tokens[$i + 3] ?? null) !== ';' ||
        !is_array($literal) || $literal[0] !== T_CONSTANT_ENCAPSED_STRING) continue;
    $value = substr($literal[1], 1, -1);
    if ($literal[1][0] === "'") {
        $value = strtr($value, ["\\'" => "'", "\\\\" => "\\"]);
    } elseif (preg_match('/\\\\[^\\\\"$]/', $value)) {
        exit(2);
    } else {
        $value = strtr($value, ['\\"' => '"', '\\$' => '$', '\\\\' => '\\']);
    }
    $key = substr($token[1], 1);
    if (isset($values[$key]) && $values[$key] !== $value) exit(2);
    $values[$key] = $value;
}
foreach ($names as $key => $_) {
    if (!array_key_exists($key, $values) || preg_match('/[\r\n\x00]/', $values[$key])) exit(2);
    echo $values[$key], "\n";
}
PHP
)

db_reason=''
if [[ "$mode" == compose ]]; then
  project=$(docker inspect --format '{{index .Config.Labels "com.docker.compose.project"}}' "$app_container") || fail compose_project_unavailable
  [[ -n "$project" && "$project" != '<no value>' ]] || fail compose_project_unavailable
  db_container=$(docker ps --filter "label=com.docker.compose.project=$project" --filter label=com.docker.compose.service=db --format '{{.ID}}') || fail compose_db_unavailable
  [[ -n "$db_container" && "$db_container" != *$'\n'* ]] || fail compose_db_ambiguous_or_unavailable
  app_config=$(docker exec "$app_container" php -r "$php_config_reader" /var/www/faoxima/config.php dbname dbhost 2>/dev/null) || fail compose_app_config_is_not_literal
  mapfile -t app_db <<< "$app_config"
  db_name=${app_db[0]:-}
  db_host=${app_db[1]:-}
  if [[ -z "$db_name" || -z "$db_host" ]]; then
    app_config=$(docker exec "$app_container" sh -c 'printf "%s\n%s\n" "${DB_NAME:-}" "${DB_HOST:-db}"' 2>/dev/null) || fail compose_app_settings_unavailable
    mapfile -t app_env <<< "$app_config"
    db_name=${db_name:-${app_env[0]:-}}
    db_host=${db_host:-${app_env[1]:-}}
  fi
  [[ -n "$db_name" ]] || fail compose_database_name_unavailable
  [[ "$db_host" == db ]] || fail compose_database_is_not_the_local_db_service
else
  if ! command -v php >/dev/null; then
    db_reason=native_php_cli_unavailable
  elif ! config_db=$(php -r "$php_config_reader" config.php dbname usernamedb dbhost passworddb 2>/dev/null); then
    db_reason=native_db_config_is_not_literal
  else
    mapfile -t native_db <<< "$config_db"
    db_name=${native_db[0]:-}
    db_user=${native_db[1]:-}
    db_host=${native_db[2]:-localhost}
    native_pass=${native_db[3]:-}
    unset native_db config_db
    if [[ -z "$db_name" || -z "$db_user" ]]; then db_reason=native_database_name_or_user_unavailable; fi
    db_port=''
    if [[ "$db_host" =~ ^([^:]+):([0-9]+)$ ]]; then
      db_host=${BASH_REMATCH[1]}
      db_port=${BASH_REMATCH[2]}
    fi
  fi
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
    docker exec "$db_container" sh -c "$db_worker" sh compose "$action" "$db_name" root "$@"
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
    docker exec "$app_container" php -v | sed -n '1p' || echo 'php_cli=unverified'
    docker exec "$app_container" php-fpm -v | sed -n '1p' || echo 'web_php=unverified'
    docker exec "$app_container" php -m || true
    printf 'app_image='; docker inspect --format '{{.Image}}' "$app_container"
    printf 'db_image='; docker inspect --format '{{.Image}}' "$db_container"
    nginx_container=$(docker ps --filter "label=com.docker.compose.project=$project" --filter label=com.docker.compose.service=nginx --format '{{.ID}}' 2>/dev/null) || nginx_container=''
    if [[ -n "$nginx_container" && "$nginx_container" != *$'\n'* ]]; then docker exec "$nginx_container" nginx -v 2>&1 || true; fi
  else
    versions=$(ps -eo comm= | sed -nE 's/^php-fpm([0-9]+\.[0-9]+)$/\1/p' | sort -u | paste -sd, -)
    printf 'observed_php_fpm_versions=%s\nweb_php_routing=unverified\n' "${versions:-unverified}"
    if command -v php >/dev/null; then php -v | sed -n '1p'; php -m; else echo 'php_cli=unavailable'; fi
  fi
} >> "$report"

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

if [[ -n "$db_reason" ]]; then fail "$db_reason"; fi
printf '\n[Database metadata]\n' >> "$out/report.txt"
db sql -e "SELECT CONCAT('database_version=',VERSION()), CONCAT('vendor=',@@version_comment), CONCAT('lower_case_table_names=',@@lower_case_table_names);
SELECT DEFAULT_CHARACTER_SET_NAME, DEFAULT_COLLATION_NAME FROM information_schema.SCHEMATA WHERE SCHEMA_NAME=DATABASE();
SELECT COALESCE(ENGINE,'n/a'), COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_TYPE='BASE TABLE' GROUP BY ENGINE;" >> "$report" 2>"$out/backup-private.log" || fail database_metadata_unavailable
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

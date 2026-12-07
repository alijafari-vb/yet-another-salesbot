#!/usr/bin/env bash
# Install the admin workflow release over a supported Faoxima working copy.
set -Eeuo pipefail
umask 077
target=${1:?Pass the full release commit}
src=${SRC:-/source}
app=${APP:-/var/lib/rebecca/external-apps/apps/dcf6a4bf6086}
app_user=${APP_USER:-rbphp_dcf6a4bf6086}
php=${PHP_BIN:-/usr/bin/php8.3}
service=${FPM_SERVICE:-php8.3-fpm}
oldest=ce8f7737b01357bd3c67efffeb9170a16c83aeea
workspace_base=5ff56945eb69201e94ec97a9c97a7cc9e8e4b40c
bases=(
    13f06030ed4666227799152e8a7d370b8b1ec07e
    6cecd6b8e60c5a12f003f546a961cd4f3e88d308
    904af614c005f6ec07d5f57647bbb81035d237ee
    f791110b867461ca8245f06321f91ae5188c27b2
    96b2b2f3f4c43611f447de231954b63f3c1100f6
    380ddb6561f3cd106e3d3de255cfb027cf6d96d0
    8cf3c20909fbc903797f295af858206e3775a9a3
    927d0df73c7479b82934e597ba55275cd2c87a77
    f7b7303553ae3ed04cdd5dc14ac85d5b951c0618
    331fedc46246b4088be47482967a9aa66e639ecd
    a0bc635796e802e61e2c5bad9e61adf5f26cb8c1
    de4a10f2320c61dabbb13184890f4d0d446cf25a
    ac049aa6a5bccab6e6bbe199ec8da8cf62922859
    11a9b6bfae91832656d1fa3704d132b52655b47d
    "$oldest"
)
[[ $target =~ ^[0-9a-f]{40}$ ]]
git -C "$src" merge-base --is-ancestor "${bases[0]}" "$target"
exec 9>"${LOCK_DIR:-/run/lock}/faoxima-$(basename "$app")-upgrade.lock"
flock -n 9 || { echo 'Another upgrade holds the application lock.' >&2; exit 1; }
as_app() (umask 022; runuser -u "$app_user" -- "$@")
systemctl is-active --quiet "$service"
backup=$(mktemp -d "${BACKUP_PARENT:-/root}/faoxima-admin-workflows.XXXXXX")
patch=$backup/update.patch
: > "$patch"
cd "$app"
# Existing installations can have a local table.php. Apply schema changes below.
git -C "$src" diff --name-only -z --no-renames "$oldest" "$target" -- panel src > "$backup/paths"
if git -C "$src" cat-file -e "$workspace_base^{commit}" 2>/dev/null; then
    bases+=("$workspace_base")
    # Include files shipped only by the alternative workspace release.
    git -C "$src" diff --name-only -z --no-renames --diff-filter=D "$workspace_base" "$target" -- panel src >> "$backup/paths"
    LC_ALL=C sort -zu -o "$backup/paths" "$backup/paths"
fi
test -s "$backup/paths"
: > "$backup/originals"
: > "$backup/added"
: > "$backup/expected"

while IFS= read -r -d '' path; do
    dest=$(git -C "$src" rev-parse --verify "$target:$path" 2>/dev/null) || dest=missing
    parent=$(realpath -m -- "$(dirname "$path")")
    [[ "$parent" = "$PWD" || "$parent" = "$PWD/"* ]] && [[ ! -L "$path" ]] || { echo "Unsafe path: $path" >&2; exit 1; }
    current=missing
    if [[ -e "$path" ]]; then
        [[ -f "$path" ]]
        current=$(git hash-object --no-filters "$path")
    fi
    printf '%s\t%s\n' "$dest" "$path" >> "$backup/expected"
    [[ $current != "$dest" ]] || continue
    matched=''
    for base in "${bases[@]}"; do
        original=$(git -C "$src" rev-parse --verify "$base:$path" 2>/dev/null) || original=missing
        if [[ $current = "$original" ]]; then matched=$base; break; fi
    done
    [[ -n $matched ]] || { echo "Local file needs review: $path" >&2; exit 1; }
    git -C "$src" diff --binary --full-index --no-ext-diff --no-renames "$matched" "$target" -- "$path" >> "$patch"
    if [[ $current = missing ]]; then
        printf '%s\0' "$path" >> "$backup/added"
    else
        printf '%s\0' "$path" >> "$backup/originals"
    fi
    if [[ $path = *.php && $dest != missing ]]; then git -C "$src" show "$target:$path" | as_app "$php" -l >/dev/null; fi
done < "$backup/paths"

if [[ -s $patch ]]; then
    as_app git apply --check < "$patch"
    tar --acls --xattrs -cpf "$backup/originals.tar" --null -T "$backup/originals"
    tar -tf "$backup/originals.tar" >/dev/null
    printf 'Backup: %s\n' "$backup"
    rollback() {
        local rc=$?
        trap - EXIT INT TERM
        if ((rc != 0)); then
            xargs -0r rm -f -- < "$backup/added"
            tar --acls --xattrs -xpf "$backup/originals.tar"
            systemctl reload "$service"
            printf 'Restored application files from %s\n' "$backup" >&2
        fi
        exit "$rc"
    }
    trap rollback EXIT
    trap 'exit 130' INT
    trap 'exit 143' TERM
    as_app git apply < "$patch"
fi

while IFS=$'\t' read -r expected path; do
    if [[ $expected = missing ]]; then
        [[ ! -e "$path" && ! -L "$path" ]] || { echo "Verification failed: $path" >&2; exit 1; }
        continue
    fi
    [[ $(git hash-object --no-filters "$path") = "$expected" ]] || { echo "Verification failed: $path" >&2; exit 1; }
done < "$backup/expected"
as_app "$php" -d display_errors=0 > "$backup/schema.log" <<'PHP'
<?php
define('RX_INSTALLER_RUNNING', true);
define('FAOXIMA_LAZY_MYSQLI', true);
require 'src/bootstrap.php';
require 'config.php';
if (!$pdo instanceof PDO) throw new RuntimeException('Database unavailable');
Faoxima\Admin\Agents\AgentRequests::ensureSchema($pdo);
Faoxima\Services\Fulfillment\SubscriptionRefunds::ensureSchema($pdo);
Faoxima\Admin\Web\Pages\SubscriptionFollowups::ensureSchema($pdo);
echo "\nADMIN_SCHEMA_READY\n";
PHP
grep -qx ADMIN_SCHEMA_READY "$backup/schema.log"
systemctl reload "$service"
systemctl is-active --quiet "$service"
trap - EXIT INT TERM
printf 'UPDATE OK %s\n' "$target"

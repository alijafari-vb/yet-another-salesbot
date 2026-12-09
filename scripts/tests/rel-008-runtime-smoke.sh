#!/usr/bin/env bash
# Usage: bash scripts/tests/rel-008-runtime-smoke.sh [git-ref]
set -euo pipefail
umask 022

if (( $# > 1 )); then
    printf 'Usage: bash %s [git-ref]\n' "$0" >&2
    exit 2
fi
root=$(git -C "$(dirname "${BASH_SOURCE[0]}")" rev-parse --show-toplevel)
revision=$(git -C "$root" rev-parse --verify --end-of-options "${1:-HEAD}^{commit}")
scratch=$(mktemp -d "${TMPDIR:-/tmp}/yasb-rel008.XXXXXXXX")
suffix=${scratch##*.}
prefix="yasb-rel008-${suffix,,}"
image="$prefix:smoke"
network="$prefix-db"
database="$prefix-mariadb"
ca_bundle=${SSL_CERT_FILE:-/etc/ssl/certs/ca-certificates.crt}

cleanup() {
    local status=$? resource removed=0
    trap - EXIT
    for resource in "$prefix-runtime" "$prefix-audit" "$prefix-restore" "$database"; do
        if docker container inspect "$resource" >/dev/null 2>&1; then
            docker rm -fv "$resource" >/dev/null || removed=1
        fi
    done
    if docker network inspect "$network" >/dev/null 2>&1; then
        docker network rm "$network" >/dev/null || removed=1
    fi
    if docker image inspect "$image" >/dev/null 2>&1; then
        docker image rm "$image" >/dev/null || removed=1
    fi
    rm -rf -- "$scratch" || removed=1
    printf 'Cleanup exit=%s\n' "$removed"
    if (( status != 0 )); then exit "$status"; fi
    exit "$removed"
}
trap cleanup EXIT
trap 'exit 130' INT
trap 'exit 143' TERM
if ! docker info --format 'Docker {{.ServerVersion}} storage={{.Driver}}' 2>/dev/null; then
    printf 'BLOCKED: Docker unavailable. Image, CLI/FPM, platform, audit, XLSX, QR and restore gates unexecuted.\n' >&2
    exit 1
fi

mkdir "$scratch/context" "$scratch/project" "$scratch/fixture"
git -C "$root" archive "$revision" docker/php/Dockerfile docker/php/conf.d/faoxima.ini docker/entrypoint.sh |
    tar -xf - -C "$scratch/context"
tests=(scripts/tests/rel-002-backup-archive.php scripts/tests/rel-005-dependency-smoke.php scripts/tests/rel-006-qr-runtime.php)
if git -C "$root" cat-file -e "$revision:scripts/tests/rel-007-digitaltron-qr.php" 2>/dev/null; then
    tests+=(scripts/tests/rel-007-digitaltron-qr.php)
fi
git -C "$root" archive "$revision" src vendor composer.json composer.lock "${tests[@]}" |
    tar -xf - -C "$scratch/project"

printf 'Source commit %s\n' "$revision"
printf 'Vendor Git tree %s\n' "$(git -C "$root" rev-parse "$revision:vendor")"
(cd "$scratch/context" && sha256sum docker/php/Dockerfile docker/php/conf.d/faoxima.ini docker/entrypoint.sh)
(cd "$scratch/project" && sha256sum composer.lock)

cat > "$scratch/fixture/platform.php" <<'PHP'
<?php
$required = ['curl', 'dom', 'gd', 'mbstring', 'mysqli', 'openssl', 'PDO', 'pdo_mysql',
    'SimpleXML', 'soap', 'sodium', 'xml', 'xmlreader', 'xmlwriter', 'zip', 'zlib'];
$missing = array_values(array_filter($required, static fn (string $extension): bool => !extension_loaded($extension)));
$ok = PHP_INT_SIZE === 8 && $missing === [];
if (!$ok) {
    http_response_code(500);
}
header('Content-Type: application/json');
echo json_encode([
    'sapi' => PHP_SAPI, 'version' => PHP_VERSION, 'integer_bits' => PHP_INT_SIZE * 8,
    'required_missing' => $missing, 'optional' => [
        'intl' => extension_loaded('intl'), 'redis' => extension_loaded('redis'), 'ssh2' => extension_loaded('ssh2'),
    ],
], JSON_THROW_ON_ERROR), "\n";
exit($ok ? 0 : 1);
PHP

cat > "$scratch/fixture/fastcgi.php" <<'PHP'
<?php
// The listener and the client share the smoke container's loopback interface.
function record(int $type, string $body): string
{
    return pack('CCnnCC', 1, $type, 1, strlen($body), 0, 0) . $body;
}

$socket = false;
for ($attempt = 0; $attempt < 50 && $socket === false; $attempt++) {
    $socket = @stream_socket_client('tcp://127.0.0.1:9000', $errno, $error, 0.1);
    if ($socket === false) {
        usleep(100000);
    }
}
if ($socket === false) {
    throw new RuntimeException('FPM listener did not start');
}
stream_set_timeout($socket, 5);
$params = '';
foreach (['REQUEST_METHOD' => 'GET', 'SCRIPT_FILENAME' => '/fixture/platform.php',
    'SCRIPT_NAME' => '/platform.php', 'REQUEST_URI' => '/platform.php', 'SERVER_PROTOCOL' => 'HTTP/1.1'] as $name => $value) {
    $params .= chr(strlen($name)) . chr(strlen($value)) . $name . $value;
}
$request = record(1, pack('nCxxxxx', 1, 0)) . record(4, $params) . record(4, '') . record(5, '');
if (fwrite($socket, $request) !== strlen($request)) {
    throw new RuntimeException('Incomplete FastCGI request');
}
$stdout = $stderr = '';
$completed = false;
while (strlen($header = stream_get_contents($socket, 8)) === 8) {
    $frame = unpack('Cversion/Ctype/nid/nlength/Cpadding/Creserved', $header);
    $length = $frame['length'] + $frame['padding'];
    $payload = $length === 0 ? '' : stream_get_contents($socket, $length);
    if (strlen($payload) !== $length) {
        break;
    }
    $body = substr($payload, 0, $frame['length']);
    if ($frame['type'] === 6) {
        $stdout .= $body;
    } elseif ($frame['type'] === 7) {
        $stderr .= $body;
    } elseif ($frame['type'] === 3) {
        $completed = unpack('Napplication/Cprotocol', $body) === ['application' => 0, 'protocol' => 0];
        break;
    }
}
fclose($socket);
$parts = explode("\r\n\r\n", $stdout, 2);
$platform = json_decode($parts[1] ?? '', true);
if (!$completed || $stderr !== '' || preg_match('/^Status: [45]/mi', $parts[0]) ||
    ($platform['sapi'] ?? null) !== 'fpm-fcgi' || ($platform['version'] ?? null) !== PHP_VERSION ||
    ($platform['integer_bits'] ?? null) !== 64 || ($platform['required_missing'] ?? null) !== []) {
    throw new RuntimeException('FPM worker did not report the expected platform: ' . $stdout . $stderr);
}
echo 'FastCGI worker ', json_encode($platform, JSON_THROW_ON_ERROR), "\n";
PHP

cat > "$scratch/fixture/fpm.sh" <<'SH'
set -eu
php-fpm -v
php-fpm -t
php-fpm -F &
pid=$!
trap 'kill "$pid" 2>/dev/null || true; wait "$pid" 2>/dev/null || true' EXIT
php /fixture/fastcgi.php
SH

cat > "$scratch/fixture/runtime.sh" <<'SH'
set -eu
ulimit -c 0
failures=0
stage() {
    label="$1"
    shift
    rc=0
    "$@" || rc=$?
    printf '%s exit=%s\n' "$label" "$rc"
    if [ "$rc" -ne 0 ]; then failures=1; fi
}
stage 'CLI version' php -v
stage 'CLI platform' php /fixture/platform.php
stage 'FPM config and worker' sh /fixture/fpm.sh
if [ -f /fixture/composer.phar ]; then
    stage 'Composer platform requirements' php /fixture/composer.phar check-platform-reqs --no-dev
else
    printf 'BLOCKED: Verified Composer unavailable; platform requirements unexecuted.\n' >&2
    failures=1
fi
stage 'Dependency/XLSX RTL smoke' php scripts/tests/rel-005-dependency-smoke.php
stage 'API/Telegram QR, default environment' env -u OMP_NUM_THREADS php scripts/tests/rel-006-qr-runtime.php
stage 'API/Telegram QR, two threads' env OMP_NUM_THREADS=2 php scripts/tests/rel-006-qr-runtime.php
if [ -f scripts/tests/rel-007-digitaltron-qr.php ]; then
    stage 'Direct DigitalTron QR, default environment' env -u OMP_NUM_THREADS php scripts/tests/rel-007-digitaltron-qr.php
    stage 'Direct DigitalTron QR, two threads' env OMP_NUM_THREADS=2 php scripts/tests/rel-007-digitaltron-qr.php
else
    printf 'UNRESOLVED: Direct DigitalTron QR regression absent at this revision; verify the combined release candidate.\n'
fi
stage 'Backup archive fixtures' php scripts/tests/rel-002-backup-archive.php
exit "$failures"
SH

cat > "$scratch/fixture/restore.php" <<'PHP'
<?php
use Faoxima\Core\Bootstrap\Autoloader;
use Faoxima\Cron\Backup\BackupRuntime;

require '/app/src/Core/Bootstrap/Autoloader.php';
Autoloader::register();
$db = new PDO('mysql:host=fixture-db;charset=utf8mb4', 'root', 'rel008-fixture-password', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
echo 'Restore server ', $db->getAttribute(PDO::ATTR_SERVER_VERSION), "\n";
$db->exec('CREATE DATABASE rel008_source CHARACTER SET utf8mb4');
$db->exec('CREATE DATABASE rel008_target CHARACTER SET utf8mb4');
$db->exec('USE rel008_source');
$db->exec('CREATE TABLE fixture (id INT PRIMARY KEY, label VARCHAR(100), note VARCHAR(100)) ENGINE=InnoDB');
$label = "آزمون ' مصنوعی";
$db->prepare('INSERT INTO fixture VALUES (?, ?, ?)')->execute([42, $label, null]);

$work = sys_get_temp_dir() . '/rel008-restore-' . bin2hex(random_bytes(6));
if (!mkdir($work, 0700)) {
    throw new RuntimeException('Unable to allocate restore fixture directory');
}
$logFilePath = $work . '/backup.log';
try {
    if (!BackupRuntime::createSqlDump($db, 'rel008_source', $work . '/backup.sql')) {
        throw new RuntimeException('PDO dump failed');
    }
    $zip = new ZipArchive();
    if ($zip->open($work . '/work.zip', ZipArchive::CREATE | ZipArchive::EXCL) !== true) {
        throw new RuntimeException('Cannot open fixture ZIP');
    }
    $entries = ['backup.sql' => BackupRuntime::addFileToZip($zip, $work . '/backup.sql', 'backup.sql')];
    if (!$zip->close()) {
        throw new RuntimeException('Cannot close fixture ZIP');
    }
    BackupRuntime::persistArchive($work . '/work.zip', $work . '/stored.zip', $entries);
    BackupRuntime::verifyArchive($work . '/stored.zip');
    if ($zip->open($work . '/stored.zip', ZipArchive::RDONLY) !== true) {
        throw new RuntimeException('Cannot reopen fixture ZIP');
    }
    $sql = $zip->getFromName('backup.sql');
    $zip->close();
    if ($sql === false) {
        throw new RuntimeException('Backup SQL missing from ZIP');
    }
    $db->exec('USE rel008_target');
    $db->exec($sql);
    $restored = $db->query('SELECT * FROM fixture')->fetch(PDO::FETCH_ASSOC);
    if ($restored !== ['id' => 42, 'label' => $label, 'note' => null]) {
        throw new RuntimeException('Restored row did not match synthetic input');
    }
    echo "PDO dump, ZIP validation and restore passed.\n";
} finally {
    foreach (glob($work . '/*') as $path) {
        unlink($path);
    }
    rmdir($work);
}
PHP

# The installed dependencies come exclusively from the reviewed Git tree.
if ! curl -fsSL --retry 2 --max-time 60 https://getcomposer.org/download/2.11.3/composer.phar -o "$scratch/fixture/composer.phar" ||
    ! (cd "$scratch/fixture" && printf '%s  composer.phar\n' '04f8b003da4e3a2459056591fbfebd02b4dc3e5adeb158616b90cf55a65113ec' | sha256sum -c -); then
    rm -f -- "$scratch/fixture/composer.phar"
fi
if ! docker build --pull --progress=plain --iidfile "$scratch/image-id" --tag "$image" \
    --file "$scratch/context/docker/php/Dockerfile" "$scratch/context"; then
    printf 'BLOCKED: Exact image build failed. CLI/FPM, platform, audit, XLSX, QR and restore gates unexecuted.\n' >&2
    exit 1
fi
printf 'Built image %s\n' "$(cat "$scratch/image-id")"
docker image inspect "$image" --format 'ImageID={{.Id}} architecture={{.Architecture}} RepoDigests={{json .RepoDigests}}'

failures=0
gate() {
    local label=$1 rc=0
    shift
    "$@" || rc=$?
    printf '%s exit=%s\n' "$label" "$rc"
    if (( rc != 0 )); then failures=1; fi
}
mounts=(--volume "$scratch/project:/app:ro" --volume "$scratch/fixture:/fixture:ro" --workdir /app)
gate 'Runtime CLI/FPM and synthetic regressions' docker run --rm --name "$prefix-runtime" --network none \
    --entrypoint /bin/sh "${mounts[@]}" "$image" /fixture/runtime.sh

# Composer audit is the only probe that needs public network access.
if [[ -f "$scratch/fixture/composer.phar" ]]; then
    gate 'Fresh audit of the reviewed lock' docker run --rm --name "$prefix-audit" --network bridge \
        --entrypoint php --env COMPOSER_HOME=/tmp/rel008-composer --env COMPOSER_CAFILE=/fixture-ca \
        --volume "$ca_bundle:/fixture-ca:ro" --volume "$scratch/fixture/composer.phar:/composer.phar:ro" \
        --volume "$scratch/project/composer.json:/audit/composer.json:ro" \
        --volume "$scratch/project/composer.lock:/audit/composer.lock:ro" --workdir /audit \
        "$image" /composer.phar audit --locked --format=json --no-interaction
else
    printf 'BLOCKED: Verified Composer unavailable; fresh advisory audit unexecuted.\n' >&2
    failures=1
fi

restore_gate() {
    local attempt
    docker image inspect mariadb:11.4 >/dev/null 2>&1 || docker pull mariadb:11.4 || return
    docker image inspect mariadb:11.4 --format 'Restore service ImageID={{.Id}} RepoDigests={{json .RepoDigests}}' || return
    docker network create --internal "$network" >/dev/null || return
    docker run -d --name "$database" --network "$network" --network-alias fixture-db --tmpfs /var/lib/mysql \
        --env MARIADB_ROOT_HOST=% --env MARIADB_ROOT_PASSWORD=rel008-fixture-password mariadb:11.4 >/dev/null || return
    for ((attempt=0; attempt<45; attempt++)); do
        if docker exec "$database" healthcheck.sh --connect --innodb_initialized >/dev/null 2>&1; then
            docker run --rm --name "$prefix-restore" --network "$network" --entrypoint php \
                "${mounts[@]}" "$image" /fixture/restore.php
            return
        fi
        sleep 1
    done
    printf 'BLOCKED: Isolated MariaDB did not become ready; SQL restore unexecuted.\n' >&2
    return 1
}
gate 'Isolated SQL/ZIP restore' restore_gate
exit "$failures"

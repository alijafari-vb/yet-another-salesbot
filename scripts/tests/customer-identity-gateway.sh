#!/usr/bin/env bash
set -euo pipefail

repo=$(git -C "$(dirname "$0")" rev-parse --show-toplevel)
fixtures="$repo/scripts/tests/fixtures/customer-identity-gateway"
candidate=$(git -C "$repo" rev-parse HEAD)
work=$(mktemp -d "${YASB_E2E_WORK_DIR:-${RUNNER_TEMP:-${TMPDIR:-/tmp}}}/yasb-identity.XXXXXXXX")
prefix="yasb-identity-${work##*.}"
private_network="$prefix-private"
gateway_network="$prefix-gateway"
db="$prefix-db"
php="$prefix-php"
gateway="$prefix-nginx"

cleanup() {
    local result=$?
    if (( result != 0 )); then
        printf 'Identity gateway fixture failed for %s.\n' "$candidate" >&2
        for container in "$gateway" "$php" "$db"; do
            docker logs --tail 35 "$container" >&2 || true
        done
    fi
    docker rm -f "$gateway" "$php" "$db" >/dev/null 2>&1 || true
    docker network rm "$private_network" "$gateway_network" >/dev/null 2>&1 || true
    rm -rf -- "$work"
}
trap cleanup EXIT
trap 'exit 130' INT
trap 'exit 143' TERM

db_password=$(openssl rand -hex 20)
db_root_password=$(openssl rand -hex 20)
web_password=$(openssl rand -hex 20)
bot_key=$(openssl rand -hex 32)
mkdir "$work/repo" "$work/nginx"
git -C "$repo" archive "$candidate" | tar -xf - -C "$work/repo"

# Only configure the disposable archive, with a database on the private fixture network.
YASB_FIXTURE_DB_PASSWORD="$db_password" YASB_FIXTURE_BOT_KEY="$bot_key" python3 - "$work/repo/config.php" <<'PY'
import os
import re
import sys
from pathlib import Path

path = Path(sys.argv[1])
config = path.read_text()
values = {
    'dbname': 'identity_fixture', 'usernamedb': 'identity_fixture', 'dbhost': 'identity-db',
    'passworddb': os.environ['YASB_FIXTURE_DB_PASSWORD'], 'APIKEY': os.environ['YASB_FIXTURE_BOT_KEY'],
}
for name, value in values.items():
    config, count = re.subn(rf"(?m)^(\${name}\s*=\s*)'';", lambda match: f"{match.group(1)}'{value}';", config, count=1)
    if count != 1:
        raise SystemExit(f'Expected an empty config.php placeholder for {name}.')
path.write_text(config)
PY
chmod -R a+rX "$work/repo"

openssl req -x509 -newkey rsa:2048 -nodes -days 1 -subj '/CN=127.0.0.1' \
    -addext 'subjectAltName=IP:127.0.0.1,IP:127.0.0.2' -keyout "$work/nginx/tls.key" -out "$work/nginx/tls.crt" 2>/dev/null
printf 'identity-customer:%s\n' "$(openssl passwd -apr1 -stdin <<< "$web_password")" > "$work/nginx/web-users"
cp "$fixtures/nginx.conf" "$work/nginx/site.conf"
chmod a+x "$work/nginx"
chmod a+r "$work/nginx/web-users"
pin=$(openssl x509 -in "$work/nginx/tls.crt" -pubkey -noout | openssl pkey -pubin -outform DER \
    | openssl dgst -sha256 -binary | openssl base64 -A)

php_image=$(docker build --quiet "$fixtures")
docker network create --internal "$private_network" >/dev/null
docker network create "$gateway_network" >/dev/null
docker run -d --name "$db" --network "$private_network" --network-alias identity-db --tmpfs /var/lib/mysql \
    -e "MARIADB_ROOT_PASSWORD=$db_root_password" -e MARIADB_DATABASE=identity_fixture \
    -e MARIADB_USER=identity_fixture -e "MARIADB_PASSWORD=$db_password" \
    mirror.gcr.io/library/mariadb@sha256:a106fece95d9c406df814614fb6c7922df0687a04b38810c794223e12758eca0 >/dev/null

docker create --name "$gateway" --network "$gateway_network" -p 127.0.0.1::8443 \
    --mount "type=bind,src=$work/nginx,dst=/etc/nginx/identity,readonly" \
    --mount "type=bind,src=$work/nginx/site.conf,dst=/etc/nginx/conf.d/default.conf,readonly" \
    --mount "type=bind,src=$work/repo,dst=/repo,readonly" \
    mirror.gcr.io/library/nginx@sha256:a8b39bd9cf0f83869a2162827a0caf6137ddf759d50a171451b335cecc87d236 >/dev/null
docker network connect "$private_network" "$gateway"
docker start "$gateway" >/dev/null
address=$(docker port "$gateway" 8443/tcp)
origin="https://$address"

docker run -d --name "$php" --network "$private_network" --network-alias identity-php \
    --mount "type=bind,src=$work/repo,dst=/repo,readonly" \
    -e FAOXIMA_CUSTOMER_IDENTITY_STAGING=1 -e FAOXIMA_TEST_LEGACY_MINIAPP=1 -e "FAOXIMA_CUSTOMER_IDENTITY_ORIGIN=$origin" \
    -e FAOXIMA_CUSTOMER_IDENTITY_ISSUER=https://identity.example.test \
    -e FAOXIMA_CUSTOMER_IDENTITY_TELEGRAM_APP=FaoximaFixtureBot/customer_fixture \
    -e FAOXIMA_CUSTOMER_IDENTITY_BROWSER_API=/protected/customer-api \
    "$php_image" >/dev/null

db_cli() {
    docker exec -i -e "MYSQL_PWD=$db_password" "$db" mariadb --protocol=tcp --host=127.0.0.1 --skip-ssl \
        --user=identity_fixture --database=identity_fixture "$@"
}
for (( attempt = 0; attempt < 60; attempt++ )); do
    if db_cli --execute='SELECT 1' >/dev/null 2>&1; then break; fi
    sleep 1
done
db_cli < "$fixtures/seed.sql"
docker exec "$php" php /repo/scripts/customer-identity.php install-v1

for (( attempt = 0; attempt < 30; attempt++ )); do
    status=$(curl --silent --noproxy '*' --cacert "$work/nginx/tls.crt" --max-time 2 \
        --user "identity-customer:$web_password" --output /dev/null --write-out '%{http_code}' \
        "$origin/customer/index.php" || true)
    if [[ "$status" == 200 ]]; then break; fi
    sleep 1
done
[[ "$status" == 200 ]]

printf 'Synthetic identity gateway candidate %s\n' "$candidate"
docker exec "$gateway" nginx -v
docker exec "$php" php -r 'echo "PHP ", PHP_VERSION, PHP_EOL;'
db_cli --batch --skip-column-names --execute='SELECT VERSION()'
YASB_IDENTITY_ORIGIN="$origin" YASB_IDENTITY_WEB_PASSWORD="$web_password" \
YASB_IDENTITY_SPKI="$pin" YASB_IDENTITY_BOT_KEY="$bot_key" \
YASB_IDENTITY_TLS_CERT="$work/nginx/tls.crt" YASB_IDENTITY_TLS_KEY="$work/nginx/tls.key" \
    node "$repo/scripts/tests/customer-identity-gateway.cjs"

counts=$(db_cli --batch --skip-column-names --execute="SELECT CONCAT_WS(',',
    (SELECT COUNT(*) FROM customer_identity_method),
    (SELECT COUNT(*) FROM customer_identity_request),
    (SELECT COUNT(*) FROM customer_web_session));")
[[ "$counts" == '1,0,0' ]]

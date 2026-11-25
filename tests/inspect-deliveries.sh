#!/bin/sh
set -eu
cd "$(dirname "$0")/.."
php -S 127.0.0.1:19876 tests/posting-fixture.php >/dev/null 2>&1 &
server=$!
trap 'kill "$server" 2>/dev/null || true' EXIT
export NOVA_SERVICE_URL=http://127.0.0.1:19876
export NOVA_SITE_ID=00000000-0000-4000-8000-000000000001
export NOVA_SITE_TOKEN=local-fixture
sleep 1
kill -0 "$server"
php bin/inspect-deliveries.php
NOVA_SITE_TOKEN=invalid php bin/inspect-deliveries.php && exit 1
exit 0

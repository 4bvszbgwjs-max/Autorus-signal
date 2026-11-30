#!/usr/bin/env bash
set -euo pipefail

cd "$(dirname "$0")/.."

image="${1:-homer-octane:local}"
# An exported deployment setting must not override the isolated test configuration.
unset APP_ENV APP_KEY APP_URL HOMER_IMAGE HOMER_HTTP_PORT HOMER_API_TOKEN HOMER_ADMIN_PASSWORD_HASH HOMER_PURGE_EXPIRED
unset POSTGRES_PASSWORD RABBITMQ_PASSWORD RMQ_CREATE_MESSAGE_EXCHANGE HOMER_PROVIDER_HTTP_HOSTS
unset HOMER_CALLBACK_API_TOKEN HOMER_PROVIDER_SMTP_RELAYS HOMER_PROVIDER_AMQP_BROKERS
unset HOMER_PROVIDER_AMQP_ALLOW_INTAKE_BROKER HOMER_METRICS_CACHE_SECONDS HOMER_METRICS_TOKEN
unset DB_HOST DB_PORT DB_SSLMODE DB_SSLROOTCERT SESSION_DRIVER CACHE_STORE HOMER_API_RATE_LIMIT HOMER_CALLBACK_RATE_LIMIT
unset HOMER_UNAUTHENTICATED_RATE_LIMIT HOMER_TRUSTED_PROXIES HOMER_API_TOKEN_RATE_LIMIT HOMER_CALLBACK_TOKEN_RATE_LIMIT
unset HOMER_ADMIN_REQUIRE_MFA
unset HOMER_READINESS_WORKERS HOMER_WORKER_HEARTBEAT_TIMEOUT HOMER_EVENTLOG_RETENTION_DAYS HOMER_ADMIN_AUDIT_RETENTION_DAYS SESSION_COOKIE HOMER_ADMIN_ALLOWED_NETWORKS
env_file="$(mktemp)"
host_fixtures="$(mktemp)"
chmod 600 "$env_file"
project="homer-smoke-$(openssl rand -hex 6)"
compose=(docker compose --env-file "$env_file" -p "$project" -f compose.yaml -f "$host_fixtures")

cleanup() {
    local result=$?
    if (( result != 0 )); then
        "${compose[@]}" ps -a >&2 || true
        "${compose[@]}" logs --tail 40 >&2 || true
    fi
    "${compose[@]}" down --volumes >&2 || true
    rm -f "$env_file" "$host_fixtures"
    return "$result"
}
trap cleanup EXIT

{
    printf 'HOMER_IMAGE=%s\n' "$image"
    printf 'HOMER_HTTP_PORT=0\nAPP_ENV=testing\n'
    printf 'APP_KEY=base64:%s\n' "$(openssl rand -base64 32)"
    printf 'POSTGRES_PASSWORD=%s\n' "$(openssl rand -hex 24)"
    printf 'RABBITMQ_PASSWORD=%s\n' "$(openssl rand -hex 24)"
    printf 'HOMER_API_TOKEN=%s\n' "$(openssl rand -hex 32)"
    printf 'HOMER_CALLBACK_API_TOKEN=%s\n' "$(openssl rand -hex 32)"
    printf 'HOMER_PROVIDER_AMQP_ALLOW_INTAKE_BROKER=true\n'
    if [[ ${HOMER_TEST_SHARED_STATE:-false} == true ]]; then
        printf 'SESSION_DRIVER=database\nCACHE_STORE=database\n'
    fi
} > "$env_file"

# Resolver fixtures for HTTP fakes. No connection is made to the public test address.
cat > "$host_fixtures" <<'YAML'
services:
  web:
    extra_hosts:
      - "public.provider.invalid.=93.184.216.34"
      - "oauth2.googleapis.com.=93.184.216.34"
      - "fcm.googleapis.com.=93.184.216.34"
      - "private.provider.invalid.=10.0.0.1"
      - "mixed.provider.invalid.=93.184.216.34"
      - "mixed.provider.invalid.=10.0.0.1"
      - "metadata.provider.invalid.=169.254.169.254"
      - "ipv6.provider.invalid.=[fd00::1]"
      - "multicast.provider.invalid.=224.0.0.1"
YAML

"${compose[@]}" up -d --wait --wait-timeout 120 web consumer
for service in web consumer; do
    test "$("${compose[@]}" exec -T "$service" id -u)" = 10001
done
ssl_mode='require "vendor/autoload.php"; echo (require "config/database.php")["connections"]["pgsql"]["sslmode"];'
test "$("${compose[@]}" exec -T web php -r "$ssl_mode")" = disable
test "$("${compose[@]}" exec -T -e DB_HOST=external-db.example.invalid web php -r "$ssl_mode")" = require
test "$("${compose[@]}" exec -T -e DB_HOST=external-db.example.invalid -e DB_SSLMODE=verify-full web php -r "$ssl_mode")" = verify-full
printf 'Bundled PostgreSQL remains available locally and external PostgreSQL defaults to required TLS.\n'
"${compose[@]}" exec -T web php tests/delivery-regression.php
"${compose[@]}" exec -T web php tests/admin-transfer-regression.php
"${compose[@]}" exec -T web php tests/admin-access-regression.php
"${compose[@]}" exec -T web php tests/delivery-concurrency-regression.php
"${compose[@]}" exec -T web php tests/operations-regression.php
# Migrations already succeeded above. Release the stopped test container before adding two workers.
"${compose[@]}" rm -f migrate
"${compose[@]}" up -d --no-deps --wait --wait-timeout 120 --scale delivery=2 scheduler delivery
test "$("${compose[@]}" ps -q delivery | wc -l)" -eq 2
for container in $("${compose[@]}" ps -q scheduler delivery); do
    test "$(docker exec "$container" id -u)" = 10001
done
"${compose[@]}" exec -T web php < tests/smoke-compose.php
"${compose[@]}" exec -T web curl -fsS --max-time 10 http://127.0.0.1:8000/ready/workers

# A broker restart must recover the existing consumer process.
consumer_id=$("${compose[@]}" ps -q consumer)
restart_count=$(docker inspect -f '{{.RestartCount}}' "$consumer_id")
"${compose[@]}" restart rabbitmq
for attempt in {1..30}; do
    if "${compose[@]}" exec -T rabbitmq rabbitmqctl -q list_consumers 2>/dev/null | grep '^homer\.message[[:space:]]' >/dev/null; then
        break
    fi
    sleep 1
done
"${compose[@]}" exec -T rabbitmq rabbitmqctl -q list_consumers | grep '^homer\.message[[:space:]]' >/dev/null
test "$(docker inspect -f '{{.RestartCount}}' "$consumer_id")" = "$restart_count"
docker logs "$consumer_id" 2>&1 | grep 'consumer reconnect scheduled' >/dev/null
printf 'The RabbitMQ consumer recovered in the same process after a broker restart.\n'

# This stack has its own database. Stopping it must affect readiness, not liveness.
"${compose[@]}" stop postgres
ready_status=$("${compose[@]}" exec -T web curl -sS --max-time 10 -o /dev/null -w '%{http_code}' http://127.0.0.1:8000/ready)
test "$ready_status" = 503
"${compose[@]}" exec -T web curl -fsS --max-time 10 -o /dev/null http://127.0.0.1:8000/ping
"${compose[@]}" up -d --wait --wait-timeout 60 postgres
"${compose[@]}" exec -T web curl -fsS --max-time 10 -o /dev/null http://127.0.0.1:8000/ready
printf 'Readiness returns 503 during a database outage and recovers after restart.\n'

# Verify rollback and re-application of the release migrations on disposable data.
"${compose[@]}" stop consumer scheduler delivery
"${compose[@]}" exec -T web php artisan migrate:rollback --step=10 --force --no-interaction
"${compose[@]}" exec -T web php artisan migrate --force --no-interaction

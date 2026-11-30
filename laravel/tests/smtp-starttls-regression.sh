#!/usr/bin/env bash
set -euo pipefail

image="${1:-homer-octane:local}"
network="signal-smtp-$(openssl rand -hex 6)"
certs="$(mktemp -d)"
cleanup() {
    local result=$?
    if (( result != 0 )); then
        docker logs "$network-reject" >&2 || true
        docker logs "$network-accept" >&2 || true
    fi
    docker rm -f "$network-reject" "$network-accept" >/dev/null 2>&1 || true
    docker network rm "$network" >/dev/null 2>&1 || true
    rm -rf "$certs"
    return "$result"
}
trap cleanup EXIT

openssl req -x509 -newkey rsa:2048 -nodes -days 1 -subj /CN=smtp.failover.invalid \
    -addext subjectAltName=DNS:smtp.failover.invalid -keyout "$certs/relay.key" -out "$certs/relay.crt" 2>/dev/null
# Use globally classified test IPs on a network without external routing.
docker network create --internal --subnet 11.254.253.0/29 "$network" >/dev/null
run=(docker run --network "$network" --user "$(id -u):$(id -g)" -v "$certs:/certs:ro" --entrypoint php)
"${run[@]}" -d --name "$network-reject" --ip 11.254.253.2 "$image" tests/smtp-starttls-regression.php reject >/dev/null
"${run[@]}" -d --name "$network-accept" --ip 11.254.253.3 "$image" tests/smtp-starttls-regression.php accept >/dev/null

for relay in "$network-reject" "$network-accept"; do
    for attempt in {1..20}; do
        if docker logs "$relay" 2>&1 | grep -qx Listening; then
            break
        fi
        sleep 0.2
    done
    docker logs "$relay" 2>&1 | grep -qx Listening
done

"${run[@]}" --rm --ip 11.254.253.4 \
    --add-host smtp.failover.invalid.:11.254.253.2 --add-host smtp.failover.invalid.:11.254.253.3 \
    "$image" -d openssl.cafile=/certs/relay.crt tests/smtp-starttls-regression.php client
test "$(docker logs "$network-reject" | grep -cx 'Rejected STARTTLS')" = 1
test "$(docker logs "$network-accept" | grep -cx 'Accepted message over TLS')" = 1
printf 'SMTP failover recovered from STARTTLS rejection and submitted the message once.\n'

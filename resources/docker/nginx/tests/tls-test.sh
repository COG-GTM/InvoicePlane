#!/usr/bin/env bash
# Builds the nginx image, serves a throwaway self-signed P-384 TLS vhost with the
# image's nginx.conf, and checks the TLS policy with the image's OpenSSL client:
# TLS 1.3 only, TLS_AES_256_GCM_SHA384 only, hybrid ML-KEM / P-384 key exchange.
set -euo pipefail

IMAGE="${IMAGE:-invoiceplane-nginx-tls-test}"
NAME="invoiceplane-nginx-tls-test-$$"
DIR="$(cd "$(dirname "$0")/.." && pwd)"
failures=0

cleanup() { docker rm -f "$NAME" >/dev/null 2>&1 || true; }
trap cleanup EXIT

docker build -q -t "$IMAGE" "$DIR" >/dev/null

docker run -d --name "$NAME" --entrypoint sh "$IMAGE" -c '
  set -e
  mkdir -p /etc/nginx/tls
  echo "upstream php-upstream { server 127.0.0.1:9000; }" > /etc/nginx/conf.d/upstream.conf
  openssl req -x509 -newkey ec -pkeyopt ec_paramgen_curve:secp384r1 -sha384 -nodes -days 1 \
    -subj "/CN=localhost" -keyout /etc/nginx/tls/key.pem -out /etc/nginx/tls/cert.pem 2>/dev/null
  cat > /etc/nginx/conf.d/tls-test.conf <<CONF
server {
    listen 8443 ssl;
    server_name localhost;
    ssl_certificate /etc/nginx/tls/cert.pem;
    ssl_certificate_key /etc/nginx/tls/key.pem;
    location / { return 200 "ok"; }
}
CONF
  nginx -t
  exec nginx
' >/dev/null

for _ in $(seq 1 30); do
  docker exec "$NAME" sh -c 'nc -z 127.0.0.1 8443' 2>/dev/null && break
  sleep 1
done

handshake() {
  docker exec "$NAME" sh -c "openssl s_client -connect 127.0.0.1:8443 -servername localhost -brief $* </dev/null 2>&1"
}

expect_ok() {
  local desc="$1" pattern="$2"; shift 2
  local out
  if out="$(handshake "$@")" && grep -q "$pattern" <<<"$out"; then
    echo "PASS: $desc"
  else
    echo "FAIL: $desc"; echo "$out" | sed 's/^/    /'; failures=$((failures + 1))
  fi
}

expect_refused() {
  local desc="$1" alert="$2"; shift 2
  local out
  out="$(handshake "$@")" || true
  if grep -q "alert $alert" <<<"$out" && ! grep -q "^Protocol version" <<<"$out"; then
    echo "PASS: $desc"
  else
    echo "FAIL: $desc (not refused by the server)"; echo "$out" | sed 's/^/    /'; failures=$((failures + 1))
  fi
}

expect_ok "TLS 1.3 negotiated by default" "Protocol version: TLSv1.3"
expect_ok "CNSA 2.0 suite TLS_AES_256_GCM_SHA384 negotiated" "Ciphersuite: TLS_AES_256_GCM_SHA384"
expect_ok "hybrid ML-KEM group negotiated by default" "group: X25519MLKEM768"
expect_ok "ML-KEM-1024 + P-384 hybrid group accepted (CNSA 2.0)" "group: SecP384r1MLKEM1024" -groups SecP384r1MLKEM1024
expect_ok "X25519MLKEM768 hybrid group accepted (browsers)" "group: X25519MLKEM768" -groups X25519MLKEM768
expect_ok "hybrid ML-KEM preferred when client sends a P-384 key share first" "group: SecP384r1MLKEM1024" -groups secp384r1:SecP384r1MLKEM1024
expect_ok "P-384 classical fallback accepted" "ECDH, secp384r1" -groups secp384r1
expect_refused "TLS 1.2 refused" "protocol version" -tls1_2
expect_refused "TLS 1.1 refused" "protocol version" -tls1_1 -cipher DEFAULT:@SECLEVEL=0
expect_refused "TLS 1.0 refused" "protocol version" -tls1 -cipher DEFAULT:@SECLEVEL=0
expect_refused "TLS_AES_128_GCM_SHA256 refused" "handshake failure" -ciphersuites TLS_AES_128_GCM_SHA256
expect_refused "TLS_CHACHA20_POLY1305_SHA256 refused" "handshake failure" -ciphersuites TLS_CHACHA20_POLY1305_SHA256
expect_refused "TLS_AES_128_CCM_SHA256 refused" "handshake failure" -ciphersuites TLS_AES_128_CCM_SHA256
expect_refused "TLS_AES_128_CCM_8_SHA256 refused" "handshake failure" -ciphersuites TLS_AES_128_CCM_8_SHA256 -cipher DEFAULT:@SECLEVEL=0
expect_refused "classical X25519 refused" "handshake failure" -groups X25519
expect_refused "classical P-256 refused" "handshake failure" -groups P-256

if [ "$failures" -ne 0 ]; then
  echo "$failures TLS check(s) failed"; exit 1
fi
echo "All TLS checks passed"

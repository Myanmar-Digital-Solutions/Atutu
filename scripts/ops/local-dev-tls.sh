#!/usr/bin/env bash
#
# Regenerate the TLS material a local XAMPP needs to serve Atutu over https.
#
# Why this exists: getUserMedia is only exposed on a secure origin, so every
# device that is not this machine needs https before a call can start. XAMPP's
# shipped cert is CN=localhost with no subjectAltName, which every current
# browser rejects, and upgrading XAMPP silently restores that cert. Android and
# iOS can only import a *root CA* as a trust anchor, so this issues a small CA
# and a leaf under it rather than one self-signed cert.
#
# Usage:
#   scripts/ops/local-dev-tls.sh                 # autodetect hostname + LAN IPs
#   scripts/ops/local-dev-tls.sh 10.0.0.5        # add extra SAN IPs
#
# After running, restart Apache and import atutu-ca.crt (see --help text at the
# bottom of this file for the certutil command).
set -euo pipefail

APACHE_ROOT="${APACHE_ROOT:-/c/xampp/apache}"
CRT_DIR="$APACHE_ROOT/conf/ssl.crt"
KEY_DIR="$APACHE_ROOT/conf/ssl.key"
OPENSSL="${OPENSSL:-$APACHE_ROOT/bin/openssl.exe}"

# 825 days is the longest lifetime Apple still accepts for a leaf under a
# locally trusted root; the CA itself can be far longer lived.
DAYS_CA="${DAYS_CA:-3650}"
DAYS_LEAF="${DAYS_LEAF:-825}"

if [ ! -x "$OPENSSL" ] && [ ! -f "$OPENSSL" ]; then
  echo "openssl not found at $OPENSSL (set OPENSSL=/path/to/openssl.exe)" >&2
  exit 1
fi

SHORT_HOST="$(hostname | tr '[:upper:]' '[:lower:]')"

# Only private-range addresses on lines that actually name an interface
# address: a gateway or DNS server in the cert would be a real footgun.
DETECTED_IPS="$(ipconfig 2>/dev/null | tr -d '\r' \
  | grep -iE 'IPv4|IP Address' \
  | grep -oE '10\.[0-9]{1,3}\.[0-9]{1,3}\.[0-9]{1,3}|192\.168\.[0-9]{1,3}\.[0-9]{1,3}|172\.(1[6-9]|2[0-9]|3[01])\.[0-9]{1,3}\.[0-9]{1,3}' \
  | sort -u || true)"

IPS="127.0.0.1
$DETECTED_IPS
$*"
IPS="$(printf '%s\n' "$IPS" | grep -E '^[0-9.]+$' | sort -u)"

SAN_DNS="DNS:localhost, DNS:${SHORT_HOST}"
for host in ${EXTRA_DNS:-}; do SAN_DNS="$SAN_DNS, DNS:$host"; done
SAN_IP=""
for ip in $IPS; do SAN_IP="$SAN_IP, IP:$ip"; done

echo "Subject alt names: $SAN_DNS$SAN_IP"

WORK="$(mktemp -d)"
trap 'rm -rf "$WORK"' EXIT

openssl_san() {
  cat > "$WORK/san.cnf" <<EOF
[req]
distinguished_name = dn
prompt = no
req_extensions = ext
x509_extensions = ext

[dn]
CN = $1

[ext]
basicConstraints = $2
keyUsage = $3
subjectAltName = $SAN_DNS$SAN_IP
EOF
}

# --- root CA -------------------------------------------------------------
openssl_san "Atutu Local Dev CA" "critical,CA:TRUE,pathlen:0" "critical,keyCertSign,cRLSign"
"$OPENSSL" req -x509 -new -nodes -sha256 -days "$DAYS_CA" \
  -keyout "$WORK/ca.key" -out "$WORK/ca.crt" \
  -config "$WORK/san.cnf" -extensions ext

# --- leaf ----------------------------------------------------------------
# RSA 2048 rather than EC: it is the combination every Android and iOS version
# in the field will still handshake with.
"$OPENSSL" genrsa -out "$WORK/server.key" 2048
openssl_san "localhost" "critical,CA:FALSE" "critical,digitalSignature,keyEncipherment"
# The subject comes from the [dn] section written by openssl_san; passing
# -subj /CN=localhost here would be mangled into a path by MSYS.
"$OPENSSL" req -new -key "$WORK/server.key" -out "$WORK/server.csr" \
  -config "$WORK/san.cnf"

cat > "$WORK/leaf.ext" <<EOF
basicConstraints = CA:FALSE
keyUsage = critical,digitalSignature,keyEncipherment
extendedKeyUsage = serverAuth,clientAuth
subjectAltName = $SAN_DNS$SAN_IP
EOF

"$OPENSSL" x509 -req -sha256 -days "$DAYS_LEAF" \
  -in "$WORK/server.csr" -CA "$WORK/ca.crt" -CAkey "$WORK/ca.key" \
  -CAcreateserial -out "$WORK/server.crt" -extfile "$WORK/leaf.ext"

stamp="$(date +%Y%m%d-%H%M%S)"
for pair in "$CRT_DIR/server.crt:server.crt" "$KEY_DIR/server.key:server.key" "$CRT_DIR/atutu-ca.crt:ca.crt"; do
  target="${pair%%:*}"
  src="${pair##*:}"
  if [ -f "$target" ] && ! cmp -s "$target" "$WORK/$src"; then
    cp -p "$target" "$target.pre-atutu-$stamp"
    echo "kept previous copy at $target.pre-atutu-$stamp"
  fi
done

cp "$WORK/server.crt" "$CRT_DIR/server.crt"
cp "$WORK/server.key" "$KEY_DIR/server.key"
cp "$WORK/ca.crt" "$CRT_DIR/atutu-ca.crt"
chmod 600 "$KEY_DIR/server.key"

echo
echo "Installed:"
echo "  leaf  $CRT_DIR/server.crt  (valid $DAYS_LEAF days)"
echo "  key   $KEY_DIR/server.key"
echo "  CA    $CRT_DIR/atutu-ca.crt  (valid $DAYS_CA days)"
echo
echo "Next steps:"
echo "  1. Point httpd-ssl.conf at the chain: SSLCertificateChainFile \"conf/ssl.crt/atutu-ca.crt\""
echo "  2. Restart Apache, then trust the CA on this machine:"
echo "       certutil -addstore -user Root \"C:\\\\xampp\\\\apache\\\\conf\\\\ssl.crt\\\\atutu-ca.crt\""
echo "  3. On a phone, copy atutu-ca.crt to the device and install it as a CA certificate,"
echo "     then set it to Always Trust. Android blocks cleartext http by default, so the"
echo "     app must be pointed at the https origin."

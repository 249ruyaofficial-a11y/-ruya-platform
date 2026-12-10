#!/bin/sh
set -eu

CERT_DIR="${PG_CERT_DIR:-/etc/postgresql/certs}"
PUBLIC_CA_DIR="${PG_PUBLIC_CA_DIR:-/etc/postgresql/ca-public}"
mkdir -p "$CERT_DIR" "$PUBLIC_CA_DIR"

# Generate a private CA and a server certificate with the Docker DNS SAN.
# The CA private key stays inside the database container's private volume;
# only ca.crt is copied to the application containers.
if [ ! -s "$CERT_DIR/ca.crt" ] || [ ! -s "$CERT_DIR/ca.key" ] \
   || [ ! -s "$CERT_DIR/server.crt" ] || [ ! -s "$CERT_DIR/server.key" ] \
   || ! openssl x509 -checkend 2592000 -noout -in "$CERT_DIR/server.crt" >/dev/null 2>&1 \
   || ! openssl x509 -checkend 2592000 -noout -in "$CERT_DIR/ca.crt" >/dev/null 2>&1; then
    rm -f "$CERT_DIR/ca.crt" "$CERT_DIR/ca.key" "$CERT_DIR/server.crt" \
          "$CERT_DIR/server.key" "$CERT_DIR/server.csr" "$CERT_DIR/ca.srl"
    umask 077
    openssl req -x509 -newkey rsa:4096 -sha256 -nodes -days 3650 \
        -keyout "$CERT_DIR/ca.key" -out "$CERT_DIR/ca.crt" \
        -subj "/CN=Ruya Internal PostgreSQL CA"
    openssl req -new -newkey rsa:3072 -sha256 -nodes \
        -keyout "$CERT_DIR/server.key" -out "$CERT_DIR/server.csr" \
        -subj "/CN=postgres"
    cat > "$CERT_DIR/server.ext" <<'EXT'
subjectAltName=DNS:postgres
basicConstraints=critical,CA:FALSE
keyUsage=critical,digitalSignature,keyEncipherment
extendedKeyUsage=serverAuth
EXT
    openssl x509 -req -in "$CERT_DIR/server.csr" \
        -CA "$CERT_DIR/ca.crt" -CAkey "$CERT_DIR/ca.key" -CAcreateserial \
        -out "$CERT_DIR/server.crt" -days 825 -sha256 \
        -extfile "$CERT_DIR/server.ext"
fi

chown postgres:postgres "$CERT_DIR" "$CERT_DIR/server.crt" "$CERT_DIR/server.key"
chmod 0750 "$CERT_DIR"
chmod 0644 "$CERT_DIR/server.crt"
chmod 0600 "$CERT_DIR/server.key"
chmod 0600 "$CERT_DIR/ca.key"
chmod 0644 "$CERT_DIR/ca.crt"
install -m 0644 "$CERT_DIR/ca.crt" "$PUBLIC_CA_DIR/ca.crt"

exec /usr/local/bin/docker-entrypoint.sh "$@"

#!/usr/bin/env bash
# Generate local TLS materials for the dev stack.
# Prefers mkcert, which creates its CA without sudo. Falls back to openssl
# when mkcert is not installed (CI). Neither path edits /etc/hosts or the
# system trust store.
# Usage: ./generate-certs.sh [SECRETS_DIR]

set -euo pipefail

SECRETS_DIR="${1:-.secrets}"
# RFC 6761 §6.3 maps *.localhost to loopback, so no /etc/hosts edit is required.
# Chrome and Safari reject a one-label *.localhost wildcard; *.dev.localhost has two.
# https://datatracker.ietf.org/doc/html/rfc6761#section-6.3
WILDCARD='*.dev.localhost'
OPENSSL_DOMAINS="www.dev.localhost,auth.dev.localhost,cas.dev.localhost"

echo "=================================================="
echo "Certificate Generation Script"
echo "=================================================="
echo "Output directory: ${SECRETS_DIR}"
echo ""

mkdir -p "${SECRETS_DIR}"

if [[ -f "${SECRETS_DIR}/ca.pem" && -f "${SECRETS_DIR}/cert.pem" && -f "${SECRETS_DIR}/key.pem" ]]; then
    echo "Certificates already exist in ${SECRETS_DIR}"
    echo "To regenerate, remove existing certificates first."
    exit 0
fi

if command -v mkcert >/dev/null 2>&1; then
    echo "Generating certificate with mkcert (no sudo)..."
    mkcert \
        -cert-file "${SECRETS_DIR}/cert.pem" \
        -key-file "${SECRETS_DIR}/key.pem" \
        "${WILDCARD}" localhost
    cp "$(mkcert -CAROOT)/rootCA.pem" "${SECRETS_DIR}/ca.pem"
    echo "✓ mkcert certificate created"
else
    echo "mkcert not found; generating a local CA with openssl..."
    openssl req -x509 -nodes -days 365 -newkey rsa:2048 \
        -keyout "${SECRETS_DIR}/ca-key.pem" \
        -out "${SECRETS_DIR}/ca.pem" \
        -subj "/CN=Local Dev CA"
    openssl req -nodes -newkey rsa:2048 \
        -keyout "${SECRETS_DIR}/key.pem" \
        -out "${SECRETS_DIR}/cert.csr" \
        -subj "/CN=dev.localhost"
    openssl x509 -req -days 365 \
        -in "${SECRETS_DIR}/cert.csr" \
        -CA "${SECRETS_DIR}/ca.pem" \
        -CAkey "${SECRETS_DIR}/ca-key.pem" \
        -CAcreateserial \
        -out "${SECRETS_DIR}/cert.pem" \
        -extfile <(printf 'subjectAltName=DNS:%s\n' "${OPENSSL_DOMAINS//,/,DNS:}")
    rm -f "${SECRETS_DIR}/cert.csr" "${SECRETS_DIR}/ca.srl"
    echo "✓ openssl certificate created"
fi

echo ""
echo "Files created:"
echo "  - ${SECRETS_DIR}/ca.pem"
echo "  - ${SECRETS_DIR}/cert.pem"
echo "  - ${SECRETS_DIR}/key.pem"
echo "Browser trust steps are in .devcontainer/README.md."
echo "No /etc/hosts entry is required for *.dev.localhost."

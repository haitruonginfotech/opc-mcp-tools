#!/usr/bin/env bash
# Writes <zip>.sig (base64 RSA-SHA256) and verifies it against the public key the module ships.
# Key: env OPCMCP_SIGNING_KEY (PEM text) or a file given as the second argument.
set -euo pipefail
zip="${1:?usage: sign-release.sh file.zip [private-key.pem]}"
pub="$(dirname "$0")/../upload/system/library/opcmcp/release-public.pem"
tmp="$(mktemp -d)"
trap 'rm -rf "$tmp"' EXIT
if [ -n "${2:-}" ]; then
  key="$2"
else
  [ -n "${OPCMCP_SIGNING_KEY:-}" ] || { echo "OPCMCP_SIGNING_KEY is empty" >&2; exit 1; }
  umask 077
  printf '%s\n' "$OPCMCP_SIGNING_KEY" > "$tmp/key.pem"
  key="$tmp/key.pem"
fi
openssl dgst -sha256 -sign "$key" -out "$tmp/sig.bin" "$zip"
openssl dgst -sha256 -verify "$pub" -signature "$tmp/sig.bin" "$zip" >/dev/null || { echo "Signature does not match release-public.pem" >&2; exit 1; }
openssl base64 -A -in "$tmp/sig.bin" > "$zip.sig"
echo "signed: $zip.sig"

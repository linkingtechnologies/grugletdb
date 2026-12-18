#!/bin/sh
# SPDX-License-Identifier: LGPL-3.0-only
set -eu
[ "${GRUGLETDB_M123_CONFIRM:-}" = disposable-synthetic-only ] || { echo 'Disposable lab confirmation required' >&2; exit 2; }
printf '%s\n' "${MINIO_IMAGE:-}" | grep -Eq '^[-a-zA-Z0-9._/:]+@sha256:[0-9a-f]{64}$' || { echo 'Pin the reviewed image by digest' >&2; exit 2; }
[ -f "${MINIO_PRIVATE_ENV:?private environment file required}" ] && [ -f "${MINIO_CERT_DIR:?certificate directory required}/public.crt" ] && [ -f "$MINIO_CERT_DIR/private.key" ] || { echo 'Missing credential/cert files' >&2; exit 2; }
cd "$(dirname "$0")"
exec docker compose -p grugletdb-m123 -f minio-compose.yaml up -d

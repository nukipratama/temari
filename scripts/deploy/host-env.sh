#!/usr/bin/env bash
set -uo pipefail

# Prints one key from /opt/temari/.env as it is now, read through a one-off app container because the long-lived mysql container keeps the env it was created with.
#   scripts/deploy/host-env.sh DB_BACKUP_PASSWORD
key="${1:?usage: $0 <KEY>}"
value=$(docker compose -f compose.prod.yaml run --rm --no-deps -T --entrypoint printenv app "$key")

if [ -z "$value" ]; then
  echo "::error::$key is missing or empty in /opt/temari/.env. Add it (the key is listed in .env.example)." >&2
  exit 1
fi

printf '%s' "$value"

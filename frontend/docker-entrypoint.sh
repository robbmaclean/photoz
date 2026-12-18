#!/bin/sh
# Installs node_modules (kept in a Docker volume) whenever package-lock.json changes,
# then runs the requested command.
set -e

if [ -f package-lock.json ]; then
  wanted=$(sha256sum package-lock.json | cut -d' ' -f1)
  installed=$(cat node_modules/.photoz-lock-hash 2>/dev/null || true)
  if [ "$wanted" != "$installed" ]; then
    echo "photoz: installing npm dependencies (npm ci)..."
    npm ci --no-audit
    echo "$wanted" > node_modules/.photoz-lock-hash
  fi
fi

exec "$@"

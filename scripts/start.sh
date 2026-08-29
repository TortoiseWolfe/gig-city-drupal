#!/bin/bash
# Start the Drupal stack with automatic restore.
# Usage: ./scripts/start.sh
#
# Handles the Wodby entrypoint overwriting bind-mounted theme files
# by restoring them from git after containers start.

set -e
cd "$(dirname "$0")/.."

# Heal step — wipe settings.php from the codebase volume before boot.
#
# The Wodby drupal-cms image's entrypoint runs sed-style template
# substitution on settings.php on every boot (injects DB_HOST,
# DB_PASSWORD, HASH_SALT, etc. from env vars). It does NOT detect
# whether the file has already been substituted, so on a second
# `make up` it re-substitutes ON TOP of its own previous output and
# produces nested splices — settings.php becomes invalid PHP and the
# site returns HTTP 500.
#
# Staging + production avoid this via their `fix-settings` service
# (idempotent sed patches that only match the unmodified template
# defaults). Local has no such service, so we just delete settings.php
# before each boot — Wodby will recreate it cleanly from template.
#
# Discovered via `make verify-rebuild` regression test (Recipe 08).
# See docs/REBUILD.md and CLAUDE.md "local settings.php re-corruption".
#
# Resolve the codebase volume name from Docker Compose itself, NOT by
# string-building "${PROJECT_NAME}_drupal_codebase". The trap (#107):
# .env sets PROJECT_NAME=gig_city_demo (underscore) but Compose's
# real project name is the directory basename "gigcity-digital"
# (hyphen) — so the built-up name pointed at a volume that never
# existed, the heal `rm` no-oped, and the corrupted settings.php
# survived to re-corrupt on every boot. `docker compose config` is
# immune to the underscore/hyphen mismatch because Compose reports its
# own resolved volume names.
VOLUME="$(docker compose config --format json 2>/dev/null \
  | python3 -c "import sys,json
try:
    d=json.load(sys.stdin)
    vols=d.get('volumes',{})
    print(next((v.get('name') for k,v in vols.items() if k.endswith('drupal_codebase') and v.get('name')), ''))
except Exception:
    print('')" 2>/dev/null)"
# Fallback: scan volumes for this project's codebase vol if config parse fails.
if [ -z "$VOLUME" ]; then
  VOLUME="$(docker volume ls --format '{{.Name}}' 2>/dev/null \
    | grep -E '^Gig City[-_]digital_drupal_codebase$' | head -1)"
fi
if [ -n "$VOLUME" ] && docker volume inspect "$VOLUME" >/dev/null 2>&1; then
  echo "Healing: removing any prior settings.php from $VOLUME so Wodby re-substitutes cleanly..."
  docker run --rm -v "$VOLUME":/code alpine rm -f /code/web/sites/default/settings.php 2>/dev/null || true
fi

echo "Starting stack..."
docker compose up -d

echo "Waiting for MariaDB healthy..."
until docker compose exec mariadb mariadb-admin ping -h localhost --silent 2>/dev/null; do sleep 2; done

echo "Waiting for Wodby provisioning to finish..."
until docker compose exec php test -f /var/www/html/web/index.php 2>/dev/null; do sleep 1; done
# Wait until the Wodby entrypoint finishes writing ALL theme files.
# It copies asynchronously even after index.php exists.
echo "Waiting for Wodby file copy to settle..."
sleep 10

# Guard (#107): fail loudly if settings.php is invalid PHP. The heal step
# above should have prevented the double-substitution corruption, but if
# it ever slips through, catch it here with a clear message instead of
# letting drush/the site die later with an opaque ParseError at line ~863.
SETTINGS_PHP=/var/www/html/web/sites/default/settings.php
if docker compose exec -T php test -f "$SETTINGS_PHP" 2>/dev/null; then
  if ! docker compose exec -T php php -l "$SETTINGS_PHP" >/dev/null 2>&1; then
    echo "ERROR: settings.php is invalid PHP (likely the #107 double-substitution corruption)." >&2
    echo "       The heal step did not clear the prior settings.php. Try:" >&2
    echo "         make destroy && ./scripts/start.sh   # wipe volumes + reprovision" >&2
    echo "       If it persists, the codebase volume name resolution in this script" >&2
    echo "       may be wrong for your environment — see #107." >&2
    exit 1
  fi
fi

echo "Restoring theme customizations (Wodby overwrites bind-mounted files)..."
git checkout -- themes/byte_theme/

# Dockerized (same as `make theme-build`) — host npm violated the
# docker-first rule, and a root-owned node_modules left by a prior
# make theme-build made the host `rm -rf` abort the whole boot under
# set -e (hit 2026-06-10). In-container, cleanup runs as root and a
# build failure is visible instead of hidden behind 2>/dev/null.
#
# Why this rebuild is NOT redundant with the `git checkout` above (#104
# finding 15): the committed build/main.min.css is tracked, but it is NOT
# byte-identical to a fresh `tailwindcss` build of src/main.css (different
# Tailwind CLI minor versions / content-scan produce different output —
# verified 2026-06-20: committed 293ada4e… vs fresh 40e2a21b…). So
# git-checkout alone would serve a different bundle than the theme source
# actually compiles to. Keeping the rebuild guarantees local serves CSS that
# matches src/main.css. Do NOT drop it on the "git already restores it"
# assumption — that assumption is false here.
echo "Rebuilding CSS (dockerized)..."
docker run --rm -v "$(pwd)/themes/byte_theme:/work" -w /work node:20-alpine \
  sh -c "npm install --silent > /tmp/npm-install.log 2>&1 || { tail -20 /tmp/npm-install.log; exit 1; }; npx tailwindcss --input ./src/main.css --minify --output ./build/main.min.css && rm -rf node_modules"

echo "Waiting for Drupal to bootstrap..."
for i in $(seq 1 30); do
  if docker compose exec php drush status --fields=bootstrap 2>/dev/null | grep -q "Successful"; then
    break
  fi
  sleep 2
done

# Second git checkout — insurance against late Wodby writes
git checkout -- themes/byte_theme/

echo "Enabling byte_menu module (Twig extension for dropdown)..."
docker compose exec php drush en byte_menu -y 2>/dev/null || true

echo "Enabling block_content module (announcements banner)..."
docker compose exec php drush en block_content -y 2>/dev/null || true

echo "Promoting the client to administrator..."
docker compose exec php drush user:role:add administrator "Demo Admin" 2>/dev/null || true

echo "Clearing Drupal cache..."
docker compose exec php drush cr

# Third git checkout — Wodby async copy may still be running after bootstrap
echo "Final theme restore (waiting 15s for Wodby to finish)..."
sleep 15
git checkout -- themes/byte_theme/
# Dockerized for the same reasons as above; the previous bare host
# `npx tailwindcss` also broke after node_modules cleanup (Tailwind
# v4's CLI lives in @tailwindcss/cli, so npx resolved the wrong
# package and failed silently behind 2>/dev/null).
docker run --rm -v "$(pwd)/themes/byte_theme:/work" -w /work node:20-alpine \
  sh -c "npm install --silent > /tmp/npm-install.log 2>&1 || { tail -20 /tmp/npm-install.log; exit 1; }; npx tailwindcss --input ./src/main.css --minify --output ./build/main.min.css && rm -rf node_modules"
docker compose exec php drush cr 2>/dev/null

echo "Ready: http://localhost:${DRUPAL_PORT:-8080}"

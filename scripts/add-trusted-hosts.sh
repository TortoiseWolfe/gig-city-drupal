#!/bin/bash
# Add trusted host patterns to settings.php after Wodby entrypoint provisions it.
# This script APPENDS to settings.php — it does NOT rewrite it.

SETTINGS="/var/www/html/web/sites/default/settings.php"

if [ ! -f "$SETTINGS" ]; then
  exit 0
fi

# Check if trusted hosts are already configured
if grep -q 'example.org' "$SETTINGS" 2>/dev/null; then
  echo "Trusted hosts already configured, skipping."
  exit 0
fi

# Unlock settings.php (Drupal locks to 444 after install). If the chmod is
# defeated -- settings.php is 444 and owned by another UID, which is the normal
# post-install state this script exists to work around -- the append below fails
# and the container boots with no trusted_host_patterns. That used to still print
# the success line and exit 0, so the failure surfaced later as a 400 on every
# request instead of here.
chmod 644 "$SETTINGS" 2>/dev/null || true

if ! cat >> "$SETTINGS" << 'EOPHP'

// Trusted host patterns (added by the init script)
$settings['trusted_host_patterns'][] = '^staging\.example\.org$';
$settings['trusted_host_patterns'][] = '\.example\.org$';
$settings['trusted_host_patterns'][] = '^(www\.)?example\.org$';

// HTML5 validation off (#248) — Drupal 12 forward-compat + accessible inline errors.
// Mirrors the staging/prod append in scripts/fix-settings/settings-php.sh.
$settings['enable_html5_validation'] = FALSE;
EOPHP
then
  echo "ERROR: could not append trusted_host_patterns to $SETTINGS" >&2
  echo "ERROR: it is probably still mode 444 and owned by another UID." >&2
  chmod 444 "$SETTINGS" 2>/dev/null || true
  exit 1
fi

# Local-only host patterns. This file ships to PRODUCTION as the `trusted_hosts`
# Swarm config (compose.production.yaml), mounted on php and crond, and it runs at
# container boot. `.local` and `.localhost` in that set would let production trust
# any Host: header ending in them, which poisons generated absolute URLs --
# one-time-login links and anything cached. So the dev patterns are opt-in and
# only compose.yaml (local) sets the flag.
#
# This comment used to claim production was unaffected. That was wrong, and it was
# wrong because it reasoned about this script instead of reading the deployed file.
# Wodby's stock settings.php seeds the SAME loose patterns before anything of ours
# runs, so production carried .localhost/.local/.loc regardless of what this script
# did. Measured on prod 2026-08-29. fix-settings/settings-php.sh now strips that
# seed; keeping this script's dev block opt-in is still right, but it was never the
# thing standing between production and those patterns.
if [ "${TRUSTED_HOSTS_ALLOW_LOCAL:-0}" = "1" ]; then
  if ! cat >> "$SETTINGS" << 'EOLOCAL'
$settings['trusted_host_patterns'][] = '^localhost$';
$settings['trusted_host_patterns'][] = '\.localhost$';
$settings['trusted_host_patterns'][] = '\.local$';
$settings['trusted_host_patterns'][] = '^drupal-local$';
EOLOCAL
  then
    echo "ERROR: could not append local host patterns to $SETTINGS" >&2
    chmod 444 "$SETTINGS" 2>/dev/null || true
    exit 1
  fi
  echo "Local host patterns added (TRUSTED_HOSTS_ALLOW_LOCAL=1)."
fi

# Re-lock settings.php
chmod 444 "$SETTINGS" 2>/dev/null || true

# Verify the append is actually in the file, not merely that the write returned 0.
if ! grep -q 'trusted_host_patterns' "$SETTINGS"; then
  echo "ERROR: append reported success but $SETTINGS has no trusted_host_patterns" >&2
  exit 1
fi

echo "Trusted host patterns appended to settings.php."

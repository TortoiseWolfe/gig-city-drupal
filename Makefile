# Source .env for GREG_PASSWORD and other vars used by test targets
-include .env
export

.PHONY: test-share-image-survives up down destroy restart logs shell status snapshot backup install build rebuild verify-rebuild test test-php test-byte-theme test-deploy-script test-prewipe-files test-webform-notify test-theme-restore test-swarm-configs test-mail-path test-share-image test-recipe-verbs test-secret-paths test-objectstore test-recipe-repair test-local test-staging test-production twitch-info twitch-schedule twitch-sync twitch-title twitch-category theme-build cr theme-refresh

# `make up` boots containers + restores theme. For a fresh build from scratch
# (no snapshot), use `make rebuild` instead.
up:
	./scripts/start.sh

# install: drush site:install on a fresh database. Run AFTER `docker compose up -d`
# but BEFORE `make build`. Uses .env credentials. URL-encodes the DB password.
# This is the canonical first-time install path — replaces the deleted
# scripts/build-homepage.php approach.
install:
	@command -v python3 >/dev/null || { echo "python3 required for URL encoding"; exit 1; }
	$(eval DB_PASS_ENC := $(shell python3 -c "import urllib.parse,os; print(urllib.parse.quote(os.environ['DB_PASSWORD'], safe=''))"))
	docker compose exec -T -u root php chmod 644 /var/www/html/web/sites/default/settings.php || true
	docker compose exec -T php drush site:install drupal_cms_installer \
		--account-name="$$DRUPAL_ADMIN_USER" \
		--account-pass="$$DRUPAL_ADMIN_PASS" \
		--account-mail="$${ADMIN_MAIL:admin@example.org}" \
		--site-name="example.org" \
		--site-mail="$${SITE_MAIL:-greg@eduity.net}" \
		--db-url="mysql://$$DB_USER:$(DB_PASS_ENC)@$$DB_HOST:$${DB_PORT:-3306}/$$DB_NAME" \
		--yes

# build: apply Byte recipe + example.org recipe on top of a fresh install.
# Idempotent — re-running re-applies config but content entities (canvas_pages,
# menu links) are upserted by UUID. Replaces the deleted 9 PHP scripts.
#
# `composer update` runs FIRST so every clean rebuild picks up the latest
# Drupal core security patches (the Wodby image ships a known version, but
# core gets patched out-of-band — without this step every fresh install is
# stuck on whatever version Wodby last rebuilt).
build:
	# DO NOT TRUST THE BIND MOUNT FOR THESE TWO FILES. compose.yaml binds
	# ./composer.json and ./composer.lock over the image's copies, and
	# `docker inspect` dutifully lists both, but on Docker Desktop + WSL2 a
	# single-FILE bind is materialised as a snapshot copy under
	# /run/desktop/mnt/host/wsl/docker-desktop-bind-mounts/, not as the host
	# inode. That makes it writable, so the wodby entrypoint's rsync of its own
	# drupal/cms codebase can and does overwrite it. Measured 2026-08-12 on a
	# from-zero build: host composer.json 7307 bytes (Aug 1) vs the container
	# serving 6335 bytes dated Mar 15, the image build date, with "name":
	# "drupal/cms" and no drupal/feeds in it at all.
	#
	# The failure is silent and looks like something else entirely: `composer
	# install` succeeds against WODBY's manifest, lands its 67 modules, and none
	# of our 14 recipe modules, so the build dies later at the #78 guard below
	# with "recipe modules not installed by composer". Whether it bites depends
	# on whether rsync wins the race, so it reproduces intermittently. On a true
	# Linux bind mount rsync fails with "Resource busy" and the mount holds,
	# which is why this never appears on staging or production.
	#
	# You cannot fix this with `docker compose cp`: when the mount IS live the
	# copy fails with "unlinkat /var/www/html/composer.json: device or resource
	# busy", because you cannot unlink a mountpoint. The only thing that
	# re-snapshots it is recreating the container (`restart` does NOT, per the
	# WSL2 gotcha in CLAUDE.md). So: verify, and recreate only when it is wrong.
	@if [ "$$(md5sum composer.json | cut -d' ' -f1)" = "$$(docker compose exec -T php md5sum /var/www/html/composer.json 2>/dev/null | cut -d' ' -f1)" ]; then \
	  echo "OK: container composer.json matches the repo's"; \
	else \
	  echo "STALE MOUNT: container composer.json != repo's — force-recreating php (#299)"; \
	  docker compose up -d --force-recreate php; \
	  waited=0; \
	  until docker compose exec -T php test -f /var/www/html/web/index.php 2>/dev/null; do \
	    sleep 2; waited=$$((waited+2)); \
	    [ $$waited -ge 300 ] && { echo "FAIL: php did not come back within 300s of --force-recreate"; exit 1; }; \
	  done; \
	  echo "  php back after $${waited}s"; \
	  git checkout -- themes/byte_theme/; \
	  [ "$$(md5sum composer.json | cut -d' ' -f1)" = "$$(docker compose exec -T php md5sum /var/www/html/composer.json 2>/dev/null | cut -d' ' -f1)" ] \
	    || { echo "FAIL: composer.json still stale after force-recreate. Try: make destroy && make up && make install && make build"; exit 1; }; \
	  echo "OK: mount refreshed"; \
	fi
	# Phase 1 (#229 re-platform): the REPO owns composer.json + composer.lock (both
	# bind-mounted over the Wodby image's copies via compose.yaml). Install the
	# EXACT locked dependency set — no more unconstrained `composer update` solve
	# on every build. The lock pins drupal/core to 11.4.4 (verify with
	# `python3 -c "import json;print(json.load(open('composer.lock'))...)"` rather
	# than trusting this comment — it said 11.3.13 for three weeks after the 11.4
	# upgrade shipped, which is the same staleness CLAUDE.md calls out about the
	# `~11.3` pin), canvas 1.9.0,
	# all our contrib (feeds, smart_date, fullcalendar_view, tfa, real_aes,
	# smtp, …), the patches config (fullcalendar_view #200 + canvas #215), and
	# drops easy_email (the #140 conflict, baked into the committed json). This is
	# reproducible: the same lock produces the same tree everywhere. Phase 2 moves
	# `composer install` into a Dockerfile so it runs at build time, not boot.
	#
	# byte_theme is pinned in the lock to its on-disk version (1.0.1) so
	# `composer install` never tries to re-extract the bind-mount (the EBUSY
	# "Could not delete .../byte_theme" that `composer update` hit) — install only
	# reconciles what's out of sync, and a satisfied pin is skipped.
	docker compose exec -T php bash -c 'set -o pipefail; cd /var/www/html && composer install --no-interaction 2>&1 | tail -8'
	# Re-apply contrib patches (composer-patches 2.x): `composer install` applies
	# from the committed patches.lock.json, but repatch guarantees the
	# fullcalendar_view #200 + canvas #215 patches are on disk even if a package
	# was re-extracted. Idempotent + non-fatal.
	docker compose exec -T php bash -c 'cd /var/www/html && composer patches-repatch --no-interaction 2>&1 | tail -4 || true'
	# Non-fatal advisory report (kept from the old flow — visibility, not blocking).
	docker compose exec -T php bash -c 'cd /var/www/html && composer audit --no-interaction 2>&1 | tail -5 || true'
	# Fail-loud guard (#78): assert every recipe-required contrib module
	# is actually on disk before applying the recipe, so a silently-
	# skipped composer step can never reach drush recipe and fail there
	# with a misleading "not a known module" error.
	docker compose exec -T php bash -c 'cd /var/www/html/web/modules/contrib && missing=""; for m in feeds feeds_ical fullcalendar_view smart_date honeypot better_exposed_filters easy_breadcrumb menu_breadcrumb twig_tweak login_security captcha advban tfa real_aes; do [ -d "$$m" ] || missing="$$missing $$m"; done; if [ -n "$$missing" ]; then echo "FAIL: recipe modules not installed by composer:$$missing (see #78)"; exit 1; fi; echo "OK: all recipe contrib modules present on disk"'
	docker compose exec -T php drush updatedb -y
	# Canvas component reconciliation (#150) — MUST run before the Byte recipe.
	# Our forked byte_theme SDCs (image_fit #87, accent fills #128, cd_safe_href
	# #146) have drifted from the image-baked Byte recipe's PINNED component
	# hashes; on a from-zero build the recipe import fails validating the section
	# component (no image_fit) then the blog.card content template (stale hash).
	# This installs byte_theme + byte_menu, regenerates component config from the
	# live SDCs (Canvas's generateComponents — it no-ops INSIDE a recipe apply,
	# so it must run here, outside), and repins the 3 Byte content templates to
	# the live hashes, so the recipe's import sees matching config and skips it.
	# The script also enables byte_theme + byte_menu (via the module-installer
	# API, not `drush en` — mid-build drush's command cache can be stale and the
	# CLI `pm` namespace disappears), so cd_safe_href resolves when the recipe
	# renders demo pages.
	#
	# Restore the bind-mounted byte_theme from the repo FIRST. The Wodby image's
	# entrypoint copies the stock upstream Byte theme over the bind-mount on boot
	# (the "Wodby entrypoint overwrites theme files" gotcha), which strips our
	# forked props (e.g. section's image_fit) from the live .component.yml — so a
	# regen would read the STOCK 12-prop section and the recipe import fails again.
	# `git checkout` on the host restores our files; the bind-mount reflects it
	# immediately. (scripts/start.sh does this at boot, but the recipe/build cycle
	# re-triggers the clobber, so we re-assert it right before regen.)
	git checkout -- themes/byte_theme/
	docker compose cp scripts/regen-canvas-components.php php:/tmp/regen-canvas-components.php
	docker compose exec -T php drush php:script /tmp/regen-canvas-components.php
	# Blocker #2 (#229 11.4): pre-create the search_index view mode BEFORE the Byte
	# recipe. On Drupal 11.4, EntityDisplay::calculateDependencies() FATALs when a
	# display depends on a view mode that isn't installed (11.3 tolerated it); the
	# Byte recipe ships node.{blog,page}.search_index displays depending on
	# core.entity_view_mode.node.search_index, which a fresh install lacks. The
	# Swarm path does this in canvas-regen.sh; the LOCAL build path (this Makefile)
	# never used canvas-regen.sh, so it must do it too, or a cold 11.4 `make build`
	# dies with "getConfigDependencyName() on null". Idempotent; source of truth is
	# the vendored CD recipe YAML.
	docker compose exec -T php drush php:eval '$$id = "core.entity_view_mode.node.search_index"; $$c = \Drupal::configFactory()->getEditable($$id); if ($$c->isNew()) { $$f = "/var/www/html/recipes/gig_city_demo/config/" . $$id . ".yml"; if (is_file($$f)) { $$c->setData(\Symfony\Component\Yaml\Yaml::parseFile($$f))->save(TRUE); print "Pre-created $$id (11.4 blocker #2).\n"; } } else { print "search_index view mode present (no-op).\n"; }'
	# Fresh-install footgun: the drupal_cms_installer profile creates
	# easy_email.settings, but a Byte-recipe dependency ships a different version →
	# "configuration easy_email.settings exists already and does not match" at
	# ConfigConfigurator, aborting the recipe. Delete it so the recipe imports its
	# own copy cleanly. Guarded so a warm rebuild (already gone) doesn't fail.
	# Local-only: staging/prod reseed from the committed DB snapshot and never
	# fresh-install, so they don't hit this.
	docker compose exec -T php sh -c 'drush config:delete easy_email.settings 2>/dev/null || true'
	# Cold-start retry (#68 incident) — the Byte recipe installs metatag/simple_sitemap
	# AND imports their config in one process; on a fresh volume the first pass can die
	# with "field_item:metatag plugin does not exist". Retry once after cr+updatedb+
	# entity:updates (idempotent recipe re-applies clean). Warm rebuilds pass first try.
	docker compose exec -T php sh -c 'drush recipe /var/www/html/recipes/byte || (echo "Byte recipe cold-start retry..."; drush cr; drush updatedb -y; drush entity:updates -y || true; drush php:script /tmp/regen-canvas-components.php; drush recipe /var/www/html/recipes/byte)'
	# Re-assert component config AFTER the Byte recipe (#150). On a WARM rebuild
	# (components already in the DB) the Byte recipe re-imports its stale pinned
	# section/card configs OVER the regenerated ones, dropping image_fit. Running
	# regen again restores the live (forked) component versions + repins the
	# content templates, so the end state is correct regardless of starting state
	# (idempotent for both fresh-volume and warm rebuilds).
	docker compose exec -T php drush php:script /tmp/regen-canvas-components.php
	docker compose exec -T php drush recipe /var/www/html/recipes/gig_city_demo
	docker compose exec -T php drush php:script /var/www/html/recipes/gig_city_demo/post_install.php
	# Second post_install pass — sweeps up Byte stock pages that get
	# created async by Byte recipe hooks AFTER the first post_install
	# run. Without this, system.site.page.front can end up pointing
	# at Byte's stock "Home" instead of our example.org home
	# (rendering generic template placeholder content at the root
	# URL). See CLAUDE.md "re-run post_install.php after fresh make
	# build" gotcha.
	docker compose exec -T php drush php:script /var/www/html/recipes/gig_city_demo/post_install.php
	# Stage recipe-shipped file binaries into public:// (#208). The recipe's
	# content/file/*.yml import file ENTITIES (DB rows) but Drupal doesn't copy
	# the adjacent binary blobs to their public:// uri — on staging/prod the init
	# container does that; locally, do it here so blog featured images resolve.
	# Walk each content/file/<uuid>.yml, find its sibling <uuid>.<ext>, read the
	# uri: value, and copy the binary to sites/default/files/<path>. Then chown
	# files/styles + the staged tree to www-data (UID 82) so image-style
	# derivative generation doesn't 500 (the documented "Failed to create style
	# directory" gotcha). Idempotent.
	docker compose exec -T -u root php bash -c 'FD=/var/www/html/recipes/gig_city_demo/content/file; DST=/var/www/html/web/sites/default/files; \
		if [ -d "$$FD" ]; then find "$$FD" -maxdepth 1 -type f -name "*.yml" | while read y; do \
			b=$$(basename "$$y" .yml); bin=""; for e in png jpg jpeg webp gif svg; do [ -f "$$FD/$$b.$$e" ] && bin="$$FD/$$b.$$e" && break; done; \
			[ -z "$$bin" ] && continue; \
			uri=$$(grep -m1 -E "^[[:space:]]*value:[[:space:]]*.public://" "$$y" | sed -E "s#.*(public://[^\"'"'"']+).*#\1#"); \
			case "$$uri" in public://*) rel="$${uri#public://}";; *) continue;; esac; \
			mkdir -p "$$DST/$$(dirname "$$rel")"; rm -f "$$DST/$$rel"; cp "$$bin" "$$DST/$$rel"; \
		done; fi'
	docker compose exec -T -u root php chown -R 82:82 /var/www/html/web/sites/default/files/styles /var/www/html/web/sites/default/files/blog-images 2>/dev/null || true
	docker compose exec -T php drush cr
	@echo ""
	@echo "Build complete. Site: http://localhost:$${DRUPAL_PORT:-8080}"
	@echo "Admin login: docker compose exec php drush uli --uri=http://localhost:$${DRUPAL_PORT:-8080}"
	@echo ""
	@echo "Note: drupal/byte_theme is bind-mounted from ./themes/byte_theme/ and"
	@echo "can't be updated by composer in this stack. To update the theme:"
	@echo "  1. Download tarball from https://www.drupal.org/project/byte_theme"
	@echo "  2. Overlay customizations (theme.css, main.css, html.html.twig, logo.svg)"
	@echo "  3. Bump version in byte_theme.info.yml"
	@echo "  4. Rebuild CSS, commit, redeploy"

# rebuild: full clean rebuild from scratch. Wipes volumes, boots fresh,
# installs Drupal, applies both recipes. Takes ~5 min on a warm Docker cache.
# This is what every new clone of the repo should run.
rebuild:
	docker compose down -v
	docker compose up -d
	@echo "Waiting for Wodby provisioning (PHP container)..."
	@for i in $$(seq 1 60); do \
		docker compose exec -T php test -f /var/www/html/web/index.php 2>/dev/null && break; \
		sleep 2; \
	done
	@echo "Waiting 15s for Wodby file copy to settle..."
	@sleep 15
	$(MAKE) install
	$(MAKE) build

down:
	docker compose down

destroy:
	docker compose down -v

restart: down up

logs:
	docker compose logs -f php

shell:
	docker compose exec php bash

status:
	docker compose ps

# Snapshot the local DB + files. INTENTIONALLY GUARDED — see docs/REBUILD.md.
# Recipes are the source of truth; snapshots are an OPTIONAL content cache for
# faster boots, NOT load-bearing for the build. Pass FORCE=1 to confirm you
# really mean to overwrite db-snapshot.sql.gz with a real DB dump (this is a
# one-way decision: subsequent staging/prod deploys will reseed from your dump
# instead of running the recipes from scratch).
snapshot:
	@if [ "$(FORCE)" != "1" ]; then \
		echo ""; \
		echo "  ⛔ make snapshot is guarded."; \
		echo ""; \
		echo "  This target overwrites db-snapshot.sql.gz with a real DB dump."; \
		echo "  staging + production compose files COPY that file into MariaDB's"; \
		echo "  /docker-entrypoint-initdb.d/ on every fresh boot — so once you"; \
		echo "  replace the placeholder, deploys reseed from your dump and the"; \
		echo "  recipes stop being the source of truth."; \
		echo ""; \
		echo "  See docs/REBUILD.md for the rebuild contract."; \
		echo ""; \
		echo "  If you're sure (e.g. you're intentionally archiving the client-authored"; \
		echo "  blog posts that don't live in any recipe), re-run with:"; \
		echo ""; \
		echo "      make snapshot FORCE=1"; \
		echo ""; \
		exit 1; \
	fi
	docker compose exec -T php drush cr
	docker compose exec -T php drush sql:dump --gzip --result-file=/tmp/db-snapshot.sql
	docker compose exec -T php cat /tmp/db-snapshot.sql.gz > db-snapshot.sql.gz
	tar czf files-snapshot.tar.gz -C files --exclude='./php' --exclude='./styles' --exclude='./css' --exclude='./js' .
	@if zcat db-snapshot.sql.gz | grep -q "AUDIT TEST"; then \
		echo "ERROR: snapshot contains AUDIT TEST string — refusing to commit"; \
		exit 1; \
	fi
	@echo "Snapshots updated (db: $$(du -h db-snapshot.sql.gz | cut -f1), files: $$(du -h files-snapshot.tar.gz | cut -f1))"

# Verify the rebuild contract — destroys local stack, rebuilds from scratch
# (recipes only, no snapshot), then asserts the cd-* SDC components are
# registered + key markers are in the rendered HTML. Takes ~5–10 min.
# Run this before any release to PROVE recipes still produce the live state.
# See docs/REBUILD.md for the full contract.
verify-rebuild:
	@PORT=$${DRUPAL_PORT:-8080}; \
	echo "── Running make rebuild (down -v + up + install + build)…"; \
	echo "    This wipes volumes, brings the stack up, runs drush site:install,"; \
	echo "    composer update, drush updatedb, both recipes (byte + gig_city_demo),"; \
	echo "    and post_install.php. Takes ~5–10 min the first time."; \
	echo ""
	@$(MAKE) rebuild
	@PORT=$${DRUPAL_PORT:-8080}; \
	echo ""; \
	echo "── Waiting for site at http://localhost:$$PORT/…"; \
	for i in $$(seq 1 90); do curl -sf -o /dev/null http://localhost:$$PORT/ && break; sleep 5; done; \
	curl -sf -o /dev/null http://localhost:$$PORT/ || (echo "FAIL: site at port $$PORT never came up"; exit 1)
	@echo ""
	@echo "── Verifying Canvas SDC component configs (8 expected)…"
	@docker compose exec -T php drush php:eval '$$want = ["cd-hero","cd-stat-billboard","cd-feature-grid","cd-calendar-river","cd-section","cd-mini-card-grid","cd-benefits-grid","cd-prejoin-form"]; $$missing = 0; foreach ($$want as $$n) { $$v = \Drupal::config("canvas.component.sdc.byte_theme.$$n")->get("active_version"); echo str_pad($$n, 28) . ($$v ?: "MISSING") . PHP_EOL; if (!$$v) $$missing++; } if ($$missing > 0) { echo "FAIL: $$missing components missing\n"; exit(1); } echo "OK: all 8 components registered\n";'
	@echo ""
	@echo "── Verifying ical_calendar feed type registered (recipe, not snapshot)…"
	@docker compose exec -T php drush php:eval 'exit(\Drupal::entityTypeManager()->getStorage("feeds_feed_type")->load("ical_calendar") ? 0 : 1);' \
		&& echo "OK: ical_calendar feed type present" \
		|| (echo "FAIL: ical_calendar feed type missing after clean rebuild"; exit 1)
	@echo ""
	@PORT=$${DRUPAL_PORT:-8080}; \
	echo "── Verifying anchors (#programs / #benefits / #contact)…"; \
	anchors=$$(curl -s http://localhost:$$PORT/ | grep -oE 'id="(programs|benefits|contact)"' | sort -u | wc -l); \
	[ "$$anchors" = "3" ] && echo "OK: all 3 anchors present" || (echo "FAIL: only $$anchors/3 anchors"; exit 1); \
	echo ""; \
	echo "── Verifying calendar river (3 events)…"; \
	events=$$(curl -s http://localhost:$$PORT/calendar | grep -c 'cd-cal__event'); \
	[ "$$events" -ge 3 ] && echo "OK: $$events calendar events rendered" || (echo "FAIL: only $$events events"; exit 1)
	@echo ""
	@echo "✓ Rebuild contract verified — recipes reproduce the current site."

backup:
	docker compose exec php mkdir -p /var/www/html/web/sites/default/files/backups
	docker compose exec php drush sql:dump --gzip --result-file=/var/www/html/web/sites/default/files/backups/db-manual-$$(date +%Y%m%d-%H%M%S).sql
	@echo "Backup saved to files/backups/"

# --- Playwright E2E Tests (via Docker) ---
# Uses mcr.microsoft.com/playwright image with bundled browsers.
# Local tests connect to nginx via Docker network.
# Staging/production tests connect directly over the internet.

PLAYWRIGHT_IMG = mcr.microsoft.com/playwright:v1.52.0-noble
PLAYWRIGHT_RUN = docker run --rm -v $$(pwd):/work -w /work
# Installed on-the-fly inside the Playwright image for every test/audit run.
# @axe-core/playwright runs axe-core 4.10+ which supports oklch() color values
# (pa11y-ci 3.x did not, which is why we migrated off it).
PLAYWRIGHT_DEPS = @playwright/test@1.52.0 @axe-core/playwright@4.10.2
# Install only when the deps aren't already present (the repo bind-mount
# persists node_modules across runs), and DON'T swallow npm errors — a real
# install failure must surface, not hide behind `2>/dev/null` (#104 finding 13).
PLAYWRIGHT_INSTALL = [ -x node_modules/.bin/playwright ] || npm install --no-save $(PLAYWRIGHT_DEPS)

test: test-deploy-script test-prewipe-files test-webform-notify test-theme-restore test-swarm-configs test-mail-path test-mail-sender test-share-image test-recipe-verbs test-secret-paths test-objectstore test-recipe-repair test-byte-theme test-local

# Pure, offline guard for the Portainer CLI's command semantics. In particular,
# ordinary `redeploy` must never dispatch the destructive stack/volume path.
test-deploy-script:
	bash tests/deploy-safety/portainer-deploy-regression.sh

# #336 B1. Offline and hermetic: lifts the real proof-marker guard out of both
# compose files and runs it against a sandbox tree. It carries its own mutation
# case — strip the guard and the suite must go red — because this repo has
# shipped three deploy assertions that could not fail (#336 B2/B3/B4).
test-prewipe-files:
	bash tests/deploy-safety/prewipe-files-proof-marker.sh

# #327. Offline property over EVERY webform in the recipe: a form that collects
# submissions must have an enabled email handler. newsletter_signup collected 107
# signups over five weeks and notified nobody, and nothing anywhere went red.
test-webform-notify:
	bash tests/deploy-safety/webforms-notify-someone.sh

# The live theme directory must never be empty while fix-settings runs, because
# php is serving. Executes the shipped cd_restore_theme() against a sandbox with
# a sampler watching a sentinel class file, and carries a mutation case running
# the old delete-first logic, which must register misses or the test proves
# nothing. This is the 2026-08-27 production outage.
test-theme-restore:
	bash tests/deploy-safety/theme-restore-never-empties.sh

# Swarm configs are immutable. Three scripts ship as configs, so editing one
# changes the config content while the compose diff stays empty, and the next
# git redeploy dies with "only updates to Labels are allowed" having applied
# nothing. Fails the build unless CFG_PREFIX was bumped alongside the edit.
test-swarm-configs:
	bash tests/deploy-safety/swarm-config-immutability.sh

# #328. Mail on production works only because someone once enabled mailsystem by
# hand. Asserts the three channels agree — composer fetches it, the recipe enables
# it on fresh installs, module-enables.sh enables it on built ones — and that the
# deploy checks what the mail plugin manager actually returns.
test-mail-path:
	bash tests/deploy-safety/mail-path-is-declared.sh

# #324/#296. mail-path-is-declared.sh proves the mail MODULES are wired; it says
# nothing about WHOSE mailbox they authenticate as, and it passes unchanged when the
# sender is reverted to a person (measured before this guard existed). Both sites sent
# as one person's Fastmail mailbox until 2026-08-28, using the same app password that
# was committed in the initial DB dump. Asserts the sending identity is a domain the
# co-op controls, the relay is env-driven, and the secret maps to the rotated one.
test-mail-sender:
	bash tests/deploy-safety/mail-sender-is-not-personal.sh

# #336. A default_share_image pointing at a deleted file must be cleared and
# reported, never swallowed. Lifts the real block out of post_install.php and runs
# it against stubbed Drupal services, because staging has the setting unset and
# cannot reach the branch that matters.
test-share-image:
	bash tests/deploy-safety/share-image-dangling-ref.sh

# #334. simpleConfigUpdate on a config entity is deprecated in 11.2 and throws in
# Drupal 12; setProperties on simple config fails immediately. Checks both
# directions, and rejects duplicate action keys, which Drupal treats as a fatal
# parse error rather than a merge.
test-recipe-verbs:
	bash tests/deploy-safety/recipe-action-verbs.sh

# #333. Every secret path is a variable, and the mount and the read move together.
# A half conversion is the danger: override the read while the mount stays put and
# the deploy fails quietly. Proves it by overriding all seven and asserting no
# literal survives anywhere in the rendered config.
test-secret-paths:
	bash tests/deploy-safety/secret-paths-are-variables.sh

# Nextcloud reads OBJECTSTORE_S3_* only at INSTALL, and the stack defaults every
# one of them to empty -- so an unset variable installs to a local volume that
# looks identical to a healthy S3 instance. Production ran that way from
# 2026-08-20 undetected. Asserts a partial set fails closed and that the storage
# actually in use is checked against intent. Needs the stack checkout; skips
# cleanly without it (override with CD_STACK_DIR).
test-objectstore:
	bash tests/deploy-safety/nextcloud-objectstore-declared.sh

# A failing recipe must not skip post_install.php, which is the repair for what a
# partial recipe leaves behind (a duplicate stock "Home" page and a repointed
# page.front). drush-recipe.sh aborted on the spot and took production's homepage
# down for five minutes on 2026-08-28. Fail the deploy, but repair first.
test-recipe-repair:
	bash tests/deploy-safety/recipe-failure-still-repairs.sh

# NOT part of `make test`: this one MUTATES STAGING. It plants a placeholder
# share image, drops system.file:temporary_maximum_age to 1 second, runs cron
# twice, and asserts the file is still there -- the six-hour wait that nobody
# ever did, compressed. PROBE_SKIP_SUBMIT=1 reproduces the pre-#336 loss.
test-share-image-survives:
	bash tests/deploy-safety/share-image-survives-cron.sh

# --- PHPUnit unit tests (custom modules and themes) ---
# The Wodby image ships no phpunit, so fetch the matching phar on demand
# (phpunit 12 == the schema in each extension's phpunit.xml) and run EVERY custom
# module/theme Unit suite inside the php container — any mounted extension with
# a phpunit.xml is picked up automatically (byte_menu, cd_smart_date_import,
# cd_feeds_ical_url, cd_event_ics, byte_theme, …). The tests are plain
# PHPUnit\Framework\TestCase units — no Drupal kernel — so they need only the
# Composer autoloader each bootstrap already loads. Cached at /tmp/phpunit.phar
# for the container's lifetime. The loop aborts on the first failing suite
# (fail=1) so a regression in any module breaks the target.
PHPUNIT_PHAR_URL = https://phar.phpunit.de/phpunit-12.phar
BYTE_THEME_TEST_IMG = wodby/drupal-cms:2-1.3.5

# Hermetic byte_theme unit suite for CI: it needs neither the local Compose
# stack nor a Drupal database. Keep the mount read-only and disable PHPUnit's
# result cache so the target leaves the worktree untouched.
test-byte-theme:
	docker run --rm --entrypoint sh \
		-v "$(PWD)/themes/byte_theme:/usr/src/drupal/web/themes/contrib/byte_theme:ro" \
		-w /usr/src/drupal/web/themes/contrib/byte_theme \
		$(BYTE_THEME_TEST_IMG) \
		-c 'curl -fsSL -o /tmp/phpunit.phar $(PHPUNIT_PHAR_URL) && php /tmp/phpunit.phar --do-not-cache-result'

test-php:
	docker compose exec -T php bash -c '\
		[ -f /tmp/phpunit.phar ] || curl -sSL -o /tmp/phpunit.phar $(PHPUNIT_PHAR_URL); \
		fail=0; \
		for cfg in /var/www/html/web/modules/custom/*/phpunit.xml /var/www/html/web/themes/contrib/*/phpunit.xml; do \
			[ -f "$$cfg" ] || continue; \
			mod=$$(basename $$(dirname "$$cfg")); \
			echo "=== phpunit: $$mod ==="; \
			( cd "$$(dirname "$$cfg")" && php /tmp/phpunit.phar ) || fail=1; \
		done; \
		exit $$fail'

test-local:
	@mkdir -p tests/results
	$(PLAYWRIGHT_RUN) \
		--network=gigcity-digital_default \
		-e TEST_TARGET=local \
		-e LOCAL_URL=http://drupal-local:80 \
		-e GREG_PASSWORD \
		-e ANNOUNCEMENTS_BANNER_TEXT \
		-e DRUPAL_ADMIN_USER \
		-e DRUPAL_ADMIN_PASS \
		--add-host=drupal-local:$$(docker inspect -f '{{range .NetworkSettings.Networks}}{{.IPAddress}}{{end}}' gigcity-digital_nginx) \
		$(PLAYWRIGHT_IMG) \
		sh -c "cd /work && { $(PLAYWRIGHT_INSTALL); } && npx playwright test"

test-staging:
	@mkdir -p tests/results
	$(PLAYWRIGHT_RUN) \
		-e TEST_TARGET=staging \
		-e STAGING_URL=$${STAGING_URL:-} \
		-e GREG_PASSWORD \
		-e ANNOUNCEMENTS_BANNER_TEXT \
		-e DRUPAL_ADMIN_USER \
		-e DRUPAL_ADMIN_PASS \
		$(PLAYWRIGHT_IMG) \
		sh -c "cd /work && { $(PLAYWRIGHT_INSTALL); } && npx playwright test"

test-production:
	@mkdir -p tests/results
	$(PLAYWRIGHT_RUN) \
		-e TEST_TARGET=production \
		-e PRODUCTION_URL=$${PRODUCTION_URL:-} \
		-e GREG_PASSWORD \
		-e ANNOUNCEMENTS_BANNER_TEXT \
		-e DRUPAL_ADMIN_USER \
		-e DRUPAL_ADMIN_PASS \
		$(PLAYWRIGHT_IMG) \
		sh -c "cd /work && { $(PLAYWRIGHT_INSTALL); } && npx playwright test"

# --- Accessibility Audit (Playwright + axe-core, WCAG 2.1 AA) ---
# Runs ONLY tests/e2e/accessibility.spec.ts inside the existing Playwright
# Docker image. axe-core 4.10+ supports oklch() color values (unlike the
# old pa11y-ci 3.x setup), so the color-contrast rule is enforced here
# instead of ignored. See tests/e2e/accessibility.spec.ts for the full
# layered checks: axe-core, keyboard nav, focus indicators, skip link,
# landmark structure, heading order, mobile menu ARIA state, form labels,
# image alt text, reduced motion, 320px reflow.

AUDIT_SPEC = tests/e2e/accessibility.spec.ts

audit-local:
	@mkdir -p tests/results
	$(PLAYWRIGHT_RUN) \
		--network=gigcity-digital_default \
		-e TEST_TARGET=local \
		-e LOCAL_URL=http://drupal-local:80 \
		--add-host=drupal-local:$$(docker inspect -f '{{range .NetworkSettings.Networks}}{{.IPAddress}}{{end}}' gigcity-digital_nginx) \
		$(PLAYWRIGHT_IMG) \
		sh -c "cd /work && { $(PLAYWRIGHT_INSTALL); } && npx playwright test $(AUDIT_SPEC)"

audit-staging:
	@mkdir -p tests/results
	$(PLAYWRIGHT_RUN) \
		-e TEST_TARGET=staging \
		-e STAGING_URL=$${STAGING_URL:-} \
		$(PLAYWRIGHT_IMG) \
		sh -c "cd /work && { $(PLAYWRIGHT_INSTALL); } && npx playwright test $(AUDIT_SPEC)"

audit-production:
	@mkdir -p tests/results
	$(PLAYWRIGHT_RUN) \
		-e TEST_TARGET=production \
		-e PRODUCTION_URL=$${PRODUCTION_URL:-} \
		$(PLAYWRIGHT_IMG) \
		sh -c "cd /work && { $(PLAYWRIGHT_INSTALL); } && npx playwright test $(AUDIT_SPEC)"

# --- Admin Status Report Probe (Playwright, authenticated) ---
# Logs into the target site as DRUPAL_ADMIN_USER / DRUPAL_ADMIN_PASS
# (sourced from .env), navigates to /admin/reports/status, scrapes
# every error + warning row, and writes JSON to
# tests/results/status-report.json + HTML to status-report.html.
#
# Defaults to staging. Override:
#   STATUS_TARGET=production make audit-status
#   STATUS_TARGET=local       make audit-status
#
# Credentials are sourced via `set -a && . ./.env && set +a` so they
# never appear on the command line or in process listings (per
# feedback_no_secrets_in_output memory).
STATUS_SPEC = tests/e2e/status-report.spec.ts

audit-status:
	@mkdir -p tests/results
	@set -a && . ./.env && set +a && \
	$(PLAYWRIGHT_RUN) \
		-e TEST_TARGET=$${STATUS_TARGET:-staging} \
		-e PRODUCTION_URL=$${PRODUCTION_URL:-} \
		-e STAGING_URL=$${STAGING_URL:-} \
		-e LOCAL_URL=$${LOCAL_URL:-} \
		-e DRUPAL_ADMIN_USER="$$DRUPAL_ADMIN_USER" \
		-e DRUPAL_ADMIN_PASS \
		$(PLAYWRIGHT_IMG) \
		sh -c "cd /work && npm install --no-save $(PLAYWRIGHT_DEPS) 2>/dev/null && npx playwright test $(STATUS_SPEC)"

# --- Twitch Channel Management (runs on host, not in Docker) ---

twitch-info:
	python3 scripts/twitch/twitch_client.py channel info

twitch-schedule:
	python3 scripts/twitch/twitch_client.py schedule get

twitch-sync:
	python3 scripts/twitch/sync_schedule.py --apply

twitch-title:
	python3 scripts/twitch/twitch_client.py channel update --title "$(TITLE)"

twitch-category:
	python3 scripts/twitch/twitch_client.py channel update --game "$(CATEGORY)"

# === example.org — recipe targets (recipe 01+) ===
# Rebuild Byte theme's compiled CSS bundle (~10s).
theme-build:
	docker run --rm -v "$(PWD)/themes/byte_theme:/work" -w /work \
		node:20-alpine sh -c "npm install --silent > /tmp/npm-install.log 2>&1 || { tail -20 /tmp/npm-install.log; exit 1; }; \
		npx tailwindcss --input ./src/main.css --minify --output ./build/main.min.css"

# Drupal cache rebuild — short form for daily use.
cr:
	docker compose exec php drush cr

# Combined: edit-rebuild-clear cycle.
theme-refresh: theme-build cr
	@echo "Refresh the browser with Ctrl+Shift+R"

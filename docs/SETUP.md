# Setup Guide — example.org

## Prerequisites

- Docker Engine 24+
- Docker Compose v2
- Git
- Python 3 (for URL-encoding the DB password in `make install`)

## Quick Start (recipe-based build)

The canonical path is `make rebuild` — wipe volumes, boot a fresh Drupal,
apply the Byte recipe, apply the example.org recipe on top. The
site structure is entirely declarative: `recipes/gig_city_demo/`
contains the config + content YAMLs that define the site. `db-snapshot.sql.gz`
and `files-snapshot.tar.gz` are only a **cache** of authored content (blog
posts, uploaded media) — they're not load-bearing for the build itself.

### 1. Clone and configure

```bash
git clone git@github.com:TortoiseWolfe/gig-city-drupal.git
cd Gig City Demo
cp .env.example .env
```

Edit `.env` and set all passwords (alphanumeric only — Portainer mangles
special characters, and Docker Compose interprets `$` as variable
substitution):

```
DB_PASSWORD=your_secure_password
DB_ROOT_PASSWORD=your_secure_root_password
DRUPAL_ADMIN_USER=yourusername
DRUPAL_ADMIN_PASS=your_secure_admin_password
GREG_PASSWORD=editor_account_password
```

`.env.example` is the authoritative list — read it rather than this excerpt. Two
that matter and are easy to miss:

- **`CIVICRM_ENABLED`** (#258) — `0` locally and on production, `1` on staging.
  `composer-update.sh` and `civicrm-install.sh` run identically in every
  environment and have no other environment awareness, so this flag is what
  gates them.
  **As of 2026-08-21 it is effectively the ONLY lock on production.** Both of the
  others named here have since gone: production's fix-settings orchestrator now
  does source `civicrm-install.sh` (13 phases, same as staging), and production
  now HAS the `civicrm_drupal_db_password` secret. Measured 2026-08-29. Treat the
  flag as the only switch, and note it is not set in the stack environment — it
  falls back to the compose default.
- **`GIT_BRANCH`** — staging only, and it exists because Portainer's stack git ref
  selects the **compose file** only while the `init` container runs its own clone.
  See `docs/PORTAINER.md`.

### 2. Clean rebuild from code

```bash
make destroy && make up && make install && make build
```

> **Do not use `make rebuild`.** It trips two known traps: Wodby re-corrupts
> `settings.php` on a second boot (its sed re-runs against its own output →
> `ParseError: unexpected token "default"`, HTTP 500), and the post-`make install`
> chmod-lock leaves the tree `dr-xr-xr-x`, which breaks composer. The four-step
> sequence above avoids both. Both `make install` **and** `make build` are required
> before the site serves — `db-snapshot.sql.gz` is a ~500-byte placeholder and the
> recipes are the source of truth.

This runs:
1. `docker compose down -v` — wipes volumes
2. `docker compose up -d` — boots fresh containers
3. Waits for Wodby PHP provisioning (~20s)
4. `make install` — `drush site:install drupal_cms_installer` on empty DB
5. `make build` — applies Byte recipe, then example.org recipe,
   then `post_install.php` cleanup (sets front page, unpublishes Byte
   stock pages, deletes Byte stock menu links)

Expect ~5 minutes end-to-end on a warm Docker cache. The result is a
fully-working example.org site at `http://localhost:${DRUPAL_PORT}`
with:
- Homepage with hero, 7 content sections, pre-join form anchor
- 7 program/workshop/hack-session pages
- Sponsors, Calendar, What is Open Source, Venturing Study Group pages
- Navbar with Programs and Workshops dropdowns + Hack Sessions, Calendar,
  Sponsors, Benefits, Blog, Contact top-level links
- Pre-join webform with 10 interest checkboxes
- Plausible analytics, example.org-branded OG/Twitter/JSON-LD

### 3. Admin login

```bash
docker compose exec php drush uli --uri=http://localhost:${DRUPAL_PORT}
```

Opens a one-time login URL that bypasses the login form. Reset your admin
password under `/user/1/edit` once logged in.

## Subsequent operations

- `make up` — start containers (uses `scripts/start.sh` which restores
  bind-mounted theme files after Wodby's entrypoint overwrites them on boot)
- `make down` — stop containers (keep data)
- `make destroy` — stop and wipe volumes
- `make build` — re-apply recipes (after editing
  `recipes/gig_city_demo/`). Idempotent — entities upsert by UUID.
- `make snapshot` — dump current DB + files to committed snapshot (for
  faster subsequent boots on the same codebase — caches content
  authored in the admin UI)
- `make logs` — tail PHP logs
- `make shell` — bash into PHP container

## How the recipe works

`recipes/gig_city_demo/` is a standard Drupal Recipe:

```
recipes/gig_city_demo/
├── recipe.yml               # recipe metadata + config actions
├── post_install.php         # one-shot cleanup after recipe runs
├── config/                  # config the recipe installs
└── content/
    ├── canvas_page/         # 17 Canvas page YAMLs (one per page)
    │   ├── home.yml         # homepage with hero + sections
    │   ├── apps.yml
    │   ├── blog.yml
    │   ├── services.yml
    │   ├── programs.yml
    │   └── …                # see `ls` for the current set
    ├── node/                # blog posts, incl. the "How We Built It" series
    ├── media/ + file/       # featured images (binary named by file-uuid)
    ├── taxonomy_term/
    └── menu_link_content/
        └── main/            # navbar menu links, numbered for weight
```

> Do not trust a file list in prose — this one named `intro-open-source.yml` and
> `calendar.yml` for months after both were gone. Run `ls` on the directory.

`recipe.yml` declares:
- **recipes**: `- byte` — runs the Byte recipe first (dark theme, Canvas
  components, blog, webform, etc.)
- **install**: `- byte_menu` — custom Twig extension for dropdown menus
- **config.actions**: `system.site:name`, `system.site:slogan`,
  `system.performance:cache.page.max_age`, metatag defaults disable,
  webform.webform.contact_form element overrides (pre-join interest
  checkboxes)
- **content/**: auto-discovered — every YAML in `content/<entity_type>/`
  gets imported as a content entity, keyed by `_meta.uuid` (stable across
  rebuilds, so re-runs upsert rather than duplicate)

### Authoring new content

To add a new Canvas page (example: `/events`):

1. Generate a stable UUID: `python3 -c "import uuid; print(uuid.uuid5(uuid.UUID('6ba7b810-9dad-11d1-80b4-00c04fd430c8'), 'cd:events'))"`
2. Copy `recipes/gig_city_demo/content/canvas_page/calendar.yml`
   → `.../events.yml`
3. Replace `_meta.uuid`, `default.title`, `default.components[].uuid` (use
   unique UUIDs via `uuid.uuid5`), `default.path.alias`
4. Replace the component tree with your page layout (see
   `themes/byte_theme/components/*/component.yml` for each component's
   available props + required fields)
5. Re-run `make build` — the new page gets imported

To add a menu link: copy a file from `content/menu_link_content/main/`,
adjust UUID + weight + link target, re-run `make build`.

To change site config: add a `config.actions` entry to `recipe.yml` (see
the Drupal Recipe docs for `simpleConfigUpdate`, `setProperties`, etc.),
re-run `make build`. **But which mechanism you use matters on the deployed
environments** — see the next section.

### Config-change discipline for persistent deployed environments

Local (`make build`) installs onto a fresh DB every time, so a plain config
**file** (a `config/install/*.yml` shipped by a module/recipe, or a recipe
that imports one) lands cleanly. **Staging and production do not work that
way.** An ordinary redeploy preserves their live DB; the default destructive
rebuild restores its just-captured exact DB/files set and conditional CiviCRM
settings/key artifact before the recipe runs.
In both cases, config that has already shipped is present in `config.active`. Drupal's
recipe config installer **compares against active config and skips the
"install" step for any entity that already exists** — so a plain config-file
edit silently never reaches the deployed DB (see the "Recipe config
installer won't overwrite existing active config" gotcha in `CLAUDE.md`).

Only **three channels** actually mutate config on a deployed (persistent)
environment:

1. **Recipe config-actions** (`recipe.yml` `config:` → `actions:`, e.g.
   `simpleConfigUpdate`, `setProperties`, `setComponents`) — these run on
   **every** `drush recipe` apply, idempotently, and (unlike a config-file
   install) they *merge into* existing active config. `simpleConfigUpdate`
   can add or overwrite a nested key inside a map that already exists.
2. **`fix-settings` `drush cset` / `drush php:eval`** — the per-deploy
   reconcilers in `compose.staging.yaml` / `compose.production.yaml` that
   patch env-dependent settings (site mail, SMTP, trusted hosts, login
   hardening, etc.).
3. **Code + `composer ... && drush updatedb`** — schema/module changes that
   ship as code and run update hooks.

**Decision rule — file vs. action:**

| Use a plain config **file** | Use a config **action** (or a fix-settings cset) |
|---|---|
| The config surface only exists on a **fresh install** (it isn't in the deployed DB or any recovery snapshot yet) — e.g. a brand-new field/view/content-type the deployed DBs have never seen. | Anything **already shipped** to a deployed environment. A file edit to existing active config is a silent no-op on staging/prod. |
| New entity keyed by a stable UUID that upserts on every apply (the `content/` directory). | Tweaking a value inside config the active deployed DB already carries (a setting on an existing view, block, webform, theme setting). |

Precedents (both calendar config changes that had to become config-actions
because the config already lived in the snapshot): the **Today button**
(#69) and the desktop **Agenda/list toggle** (#92).

**One-off / hotfix pattern (companion-cset):** if you need a value changed on
a *live* deployed site right now, run `drush cset <config.id> <key> '<value>'`
(or the Portainer exec helper for Swarm) to patch active config immediately —
**and in the same PR add the matching recipe config-action** so the change
also reproduces from an empty/seed-only rebuild or disaster recovery. An ordinary
redeploy preserves the live cset unless a reconciler intentionally overrides
it; the recipe action makes the value reproducible from zero. The recipe action
without the cset means the change doesn't appear until the next deploy. Do both.

> **Future-work note (not done):** the `fix-settings` post-recipe sanity probe
> (#45, `compose.*.yaml`) only checks that the single home Canvas page UUID
> exists after `drush recipe` returns. A silently-skipped config-action on
> some *other* entity wouldn't be caught. Extending that probe to assert a few
> representative config values (not just the home page) would catch
> config-skip drift earlier. Tracked as a hardening follow-up.

## Deployment

Staging and production deployments run on Docker Swarm via Portainer, with
bind-mounted recipe directories. See `docs/PORTAINER.md` for the staging
deploy guide and `docs/PRODUCTION_CHECKLIST.md` for production cutover.

The recipe is the source of truth for **structure** on all environments —
staging and production run the same `drush recipe gig_city_demo` that
local does. `db-snapshot.sql.gz` on staging exists only to preload content on a
separate `create` or explicit `redeploy-destructive --skip-backup`. Ordinary
`redeploy` preserves the live database and uploaded files; default
`redeploy-destructive` restores its just-captured multi-schema DB, schema
manifest, files, and conditional CiviCRM settings/key artifact. The site
**structure** remains rebuildable from the recipe.

All deployment operations assume the target Swarm is exactly
`total=1 ready=1`, because the helpers mount node-local volumes. Before
`backup`, `delete`, or `redeploy-destructive`, announce a no-write window: the
DB dump and files archive are sequential rather than transactionally atomic
(#338). Only the explicit seed-only path uses production's weekly
Release/committed fallback or staging's committed snapshot, and those DB seeds
do not restore a separate CiviCRM schema (#337). Standalone `delete` leaves its
validated local artifacts for manual recovery.

### The recipe is NOT the source of truth for content

This used to say "source of truth on all environments" without that
qualifier, and the qualifier matters enough that people have lost work to
its absence.

**Recipe content YAML creates a node once, and never touches it again.** The
importer keys on `_meta.uuid` and creates entities that do not exist; it does
not update ones that do. That is structural, not a setting we forgot: core's
importer takes an `Existing` enum with exactly two cases, `Error` and `Skip`
(`core/lib/Drupal/Core/DefaultContent/Existing.php`), and `RecipeRunner`
hardcodes `Skip`. There is no update mode to ask for.

The practical consequences:

- Editing `recipes/gig_city_demo/content/node/*.yml` changes **nothing**
  on any site that has already imported that node — no error, no warning, no
  effect. It only affects sites built from zero. Several bulk edits to blog
  bodies have been committed on this assumption and reached no existing site.
- **After a post's first publication, the editor owns it.** Admin-UI edits are
  authoritative and are not reverted by deploys. `post_install.php` publishes a
  listed node exactly once — when it has never been published — and never
  syncs title, description or body.
- If you need a YAML revision to reach an existing site, do it deliberately:
  a `drush php:script` run by a human who can inspect a diff first. Not an
  unattended step on every deploy — that silently overwrites whoever edited
  last, which is normally the client.

This is separate from **configuration**, where the recipe genuinely is
authoritative and re-applying converges the site. Don't generalise from one to
the other.

## Component schema reference

When authoring Canvas page YAMLs, every component's available props and
required fields are declared in its SDC schema:

```bash
ls themes/byte_theme/components/*/
cat themes/byte_theme/components/section/section.component.yml
cat themes/byte_theme/components/button/button.component.yml
```

Key enum constraints (from Byte 1.0.3):

- `section.padding_block_start/end`: `0 | 16 | 32 | 64`
- `section.margin_block_start/end`: `0 | 8 | 20 | 32 | 48 | 64 | 96 | 128`
- `section.width`: `100% | 90% | 80% | 75% | 50%`
- `section.columns`: `100 | 50-50 | 33-33-33 | 75-25 | 25-75 | 67-33 | 33-67 | 50-25-25 | 25-25-50 | 25-25-25-25`
- `heading.text_size`: `default | heading-responsive-{2xl,3xl,4xl,5xl,6xl}`
- `button.variant`: `primary | secondary | secondary-inverted | ...`
- `anchor.id` (NOT `anchor_id`): string, lowercase letters/numerals/hyphens
- Rich text fields use format `canvas_html_block`

If the recipe fails with "Does not have a value in the enumeration" or
"'X' is not a prop on this version of the Component", check the SDC
schema in `themes/byte_theme/components/`.

## Common tasks

### Clear cache
```bash
docker compose exec php drush cr
```

### Check logs
```bash
docker compose logs -f php
docker compose exec php drush watchdog:show
```

### Re-apply recipe after editing YAMLs
```bash
make build
```

### Inspect a Canvas page in the DB
```bash
docker compose exec php drush php:eval '
$pages = \Drupal::entityTypeManager()->getStorage("canvas_page")->loadByProperties(["uuid" => "04fb3bc8-42f3-5983-b7f8-0b64cb2c2c9d"]);
$page = reset($pages);
print "id=" . $page->id() . " url=" . $page->toUrl()->toString() . " components=" . count($page->get("components")->getValue()) . "\n";
'
```

## Image style permissions (fresh install only)

When you start a brand-new install via `make install`, the files
directory ends up owned by the host UID (1000) instead of the PHP-FPM
user (www-data, UID 82). PHP can't write image style derivatives until
you fix it:

```bash
docker compose exec -T -u root php chown -R 82:82 /var/www/html/web/sites/default/files
docker compose exec php drush cr
```

This isn't needed when restoring from `db-snapshot.sql.gz` and
`files-snapshot.tar.gz` since the snapshots already have correct
ownership. The Swarm init container in `compose.staging.yaml` and
`compose.production.yaml` does the same chown automatically. See the
`init` service in either compose file for the correct chown.

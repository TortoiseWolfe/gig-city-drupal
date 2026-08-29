# The Rebuild Contract

This is the rule the codebase guarantees:

> **From a fresh git clone + a populated `.env`, running `make rebuild`
> reproduces a working example.org site at
> `http://localhost:8090/`. No external state is required. Snapshots
> are caches, not sources of truth.**

If `make rebuild` ever produces a site that's missing something the
live site has, that's a bug in this repo — file it. The fix is
either to add the missing state to a recipe, or to explicitly mark
it as ephemeral in §3 below.

---

## §1 — Reproduce from zero

```bash
git clone git@github.com:TortoiseWolfe/gig-city-drupal.git
cd Gig City Demo
cp .env.example .env       # edit DRUPAL_ADMIN_PASS at minimum
make destroy               # if a previous stack exists
make up                    # composer install + DB init + recipes
                           # ~3–5 min the first time
```

Then visit http://localhost:8090/ — the full Gig City site should
render: hero, billboard, feature cascade, all 7 middle sections,
mountain ridgeline footer.

To confirm the contract holds end-to-end:

```bash
make verify-rebuild
```

This destroys the local stack, rebuilds from scratch, and asserts:
- All 8 `cd-*` Canvas SDC component configs are registered with
  version hashes
- Anchors `#programs`, `#benefits`, `#contact` are present (hero
  CTAs depend on them)
- `/calendar` renders 3 events via `cd-calendar-river`

Takes ~5–10 minutes. Run before any staging/prod release.

---

## §2 — What's in git (reproducible)

| State | Lives in | How it's loaded |
|---|---|---|
| Drupal core + contrib modules | `composer.json` + `composer.lock` | `composer install` during `make build` |
| Wodby PHP / MariaDB / Nginx images | `compose.yaml` (pinned tags) | `docker compose pull` |
| Theme — colors, fonts, components | `themes/byte_theme/` (bind-mounted) | git is the source; restored by `scripts/start.sh` on every boot |
| Custom Gig City icons | `themes/byte_theme/icons/cd/*.svg` | bind mount |
| Custom SDC components (`cd-*`) | `themes/byte_theme/components/cd-*/` | bind mount + Canvas auto-discovery |
| Canvas SDC component configs | `recipes/gig_city_demo/post_install.php` calls `generateComponents()` | explicit (Recipe 08) |
| Site structure (Canvas pages) | `recipes/gig_city_demo/content/canvas_page/*.yml` | `drush recipe gig_city_demo` |
| Menu links | `recipes/gig_city_demo/content/menu_link_content/main/*.yml` | recipe import |
| Webform definition (contact) | `recipes/gig_city_demo/recipe.yml` config_actions | recipe import |
| Site identity, SMTP, page cache TTL | `.env` defaults + `fix-settings` service in compose | env-driven |
| Demo Admin + admin user | `fix-settings` env vars + Swarm secrets | drush user:create + role:add |
| Theme settings (logo path) | `recipes/gig_city_demo/config/byte_theme.settings.yml` | recipe import |
| Trusted hosts, page cache 900s, SMTP config | `fix-settings` post-install steps | drush cset / sed |

---

## §3 — What's NOT in git (ephemeral)

These would be lost on `make destroy` and don't reproduce from
`make rebuild`. Each is intentional — listed here so we know what
we're agreeing to lose:

| State | Why ephemeral | If you want it persistent |
|---|---|---|
| **Announcements banner block content** | `block_content` module is enabled by `scripts/start.sh` but the banner text itself is created by hand via the Drupal admin UI. Demo content. | Mirror to `recipes/gig_city_demo/content/block_content/announcements.yml` |
| **the client-authored blog posts** | If the client writes a blog post in the admin UI (post-launch), it's only in the database | Either commit a `make snapshot FORCE=1` after each editorial round, OR migrate posts to recipe content/ entries |
| **Uploaded image files** | Images dragged into Canvas/blog go to `sites/default/files/` — bind-mounted but not committed | Committed `files-snapshot.tar.gz` is an OPTIONAL cache for fresh boots |
| **Webform submissions** | Future feature (Recipe 07d Pre-join is markup-only; no live submit yet) | Not applicable until the form is wired |
| **Drupal admin sessions, watchdog log entries, render cache** | Operational state, not content | Acceptable to lose — recreated on use |
| **One-time admin login URLs** | `drush uli` output expires | N/A |

---

## §4 — Snapshots are an OPTIONAL cache, not a source of truth

`db-snapshot.sql.gz` and `files-snapshot.tar.gz` at the repo root are
mounted into MariaDB's `/docker-entrypoint-initdb.d/` (db) and the
init container (files) on every fresh boot of staging + production
stacks. **Today they're intentionally empty** — `db-snapshot.sql.gz`
contains only a comment block (no SQL statements), so MariaDB starts
with a blank database and `fix-settings` runs the recipes from
scratch. That's the rebuild contract working as designed.

You CAN replace the placeholder with a real DB dump (e.g. to archive
the client-authored blog content that doesn't live in any recipe), but it's
guarded:

```bash
make snapshot               # refuses with FORCE=1 instructions
make snapshot FORCE=1       # actually does it
```

After running `make snapshot FORCE=1`, that committed snapshot is available to
staging's explicit seed-only path (`redeploy-destructive --skip-backup`) or a
separate `create`. Production prefers its weekly Release assets before falling
back to the committed snapshot. These seed DBs are Drupal-only and cannot
reconstruct a separate CiviCRM schema (#337).

The default `redeploy-destructive` does **not** select those seeds. It captures
the current multi-schema database, schema manifest, files, and conditional
CiviCRM settings/key artifact, then restores and
verifies that exact set. This preserves client content across a deliberate
wipe/recreate, but requires an announced no-write window because DB and files
are captured sequentially (#338).

If you need to revert to placeholder mode:

```bash
git checkout db-snapshot.sql.gz files-snapshot.tar.gz
git commit -m "revert: restore placeholder snapshots, recipes resume as source of truth"
```

---

## §5 — How to add a new piece of state to the rebuild

Whenever you add something to the live site that should survive a
`make rebuild`, ask: where does this live in git?

- **Theme/CSS/markup** → `themes/byte_theme/` (bind-mounted, git)
- **Canvas page tree (sections, components on a page)** →
  `recipes/gig_city_demo/content/canvas_page/<page>.yml`
- **Menu link** →
  `recipes/gig_city_demo/content/menu_link_content/main/*.yml`
- **Module enable** →
  `recipes/gig_city_demo/recipe.yml` `install:` array
- **Drupal config (anything `drush cget` shows)** →
  `recipes/gig_city_demo/recipe.yml` `config:actions:` block
- **One-time entity creation/cleanup** →
  `recipes/gig_city_demo/post_install.php`
- **Block content (e.g. the announcements banner if/when we want
  it permanent)** →
  `recipes/gig_city_demo/content/block_content/<name>.yml`
- **Env-driven values (passwords, hostnames, SMTP)** →
  `.env.example` + `fix-settings` defaults in `compose.staging.yaml`
  / `compose.production.yaml`

Then add a verification line to the `verify-rebuild` Makefile target
so future regressions surface fast.

---

## §6 — Where the contract is enforced

| File | What it enforces |
|---|---|
| `Makefile` `verify-rebuild` target | Asserts cd-* components register + anchors render + calendar shows 3 events on a fresh build |
| `Makefile` `snapshot` target FORCE=1 guard | Prevents accidentally bypassing the recipe by overwriting the placeholder snapshot |
| `recipes/gig_city_demo/post_install.php` `generateComponents()` call | Removes the implicit dependency on Canvas's `RecipeSubscriber` firing |
| `db-snapshot.sql.gz` documented placeholder body | Reads as documentation when uncompressed; tells future-you not to overwrite it casually |
| This file (`docs/REBUILD.md`) | Says out loud what the contract is |

---

## §7 — Why this matters

Recipes are how the client can use the site build itself as workshop
content (per techspec §1.3 — "using the website as a live example
in a workshop on building a site from scratch with Drupal CMS"). If
the recipes drift from the live site, the workshop teaches a fiction.

Recipes are also how a fresh or explicitly seed-only stack recovers. Ordinary
`redeploy` preserves the live database and files. Default
`redeploy-destructive` replaces the volumes but restores its just-captured
multi-schema DB + manifest + files + conditional Civi settings/key material, so it proves the preservation path, **not**
the from-zero recipe contract. Test that contract locally with
`make verify-rebuild`, or in a disposable recovery environment with a separate
`create` / explicit `redeploy-destructive --skip-backup`; never use a live
client stack as rebuild-proof collateral.

So the contract is: **git + .env → working site, every time.**

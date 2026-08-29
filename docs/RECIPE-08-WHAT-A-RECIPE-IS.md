# Recipe 08 — What a Drupal recipe is here, and why this repo has one

**Purpose:** Explain the build model. Recipes 01–07 teach how this site was *skinned*.
This one teaches how the site is *built*, so you can change it without guessing which
of the four mechanisms to reach for.

**Read this before Recipe 09.** Everything there assumes you know what applies when.

**Prerequisites:** none. This is the entry point.

---

## §1 — The one sentence

**The site's structural baseline is declared in `recipes/gig_city_demo/`, while
the live database and files remain authoritative for client-authored state.**

A routine deploy preserves the named database and files volumes, then reapplies the
recipe actions and other intentional convergence phases. It does not discard client
content, uploaded files, or admin-set theme settings. Deleting the database cannot
reconstruct every client edit from the recipe. When a full volume replacement is
actually required, the default `redeploy-destructive` path first captures and then
restores the exact live multi-schema database and files set, plus CiviCRM's
installation-specific settings/key material when applicable; see `docs/PORTAINER.md`.

That is the whole idea. Everything below is consequences.

---

## §2 — Why a recipe rather than a database dump

Recipes and database backups solve different problems. The recipe provides a readable,
reviewable baseline for fresh installs and deliberate convergence. Backups preserve the
runtime state that exists only in the live database and uploaded-files volume.

A dump answers "what does the site look like" but not "why". Nobody can review it, two
people cannot both change it, and a change made in the admin UI six months ago is
indistinguishable from a deliberate decision. A recipe is a set of files that a person
can read, review in a pull request, and re-apply. That makes the recipe the source for
repo-owned structure, not a substitute for preserving client-owned live state.

The cost is the create-only rule in §5, which is the single most expensive thing to not
know about this repo.

---

## §3 — The four mechanisms, and which one you need

Almost every change lands in one of four places. Picking the wrong one is the usual way
to spend an afternoon on a change that quietly does nothing.

| Mechanism | Where | Reaches an already-built site? |
|---|---|---|
| Recipe config files | `recipes/gig_city_demo/config/*.yml` | **No.** Fresh installs only |
| Recipe config actions | `recipe.yml` under `config: actions:` | **Yes** |
| Recipe content | `recipes/gig_city_demo/content/**` | **No.** Fresh installs only |
| `post_install.php` | same directory, runs last | **Yes** |

The two "No" rows are not a bug and not our doing. Drupal core enforces both, and §5
shows the two lines that do it.

Recipe 09 covers config in depth. `post_install.php` is what you use when the recipe API
cannot express something at all.

---

## §4 — What actually runs on a deploy

`fix-settings` sources **13 phase scripts**, in this order:

```
settings-php → site-install → easy-email-remove → composer-update
→ easy-email-dbscrub → drush-schema → canvas-regen → drush-recipe
→ civicrm-install → module-enables → smtp-and-identity
→ login-hardening → theme-restore
```

Four things about that list are worth knowing before you touch it.

**Order is load-bearing.** `composer-update` has to precede `drush-schema`, which has to
precede `drush-recipe`. A module that is not on disk cannot be installed by a recipe.

**Staging and production run the identical list.** They diverge only through
`environment:` variables. As of `d515c64` (2026-08-21) even the CiviCRM phase is present
in both; production simply has `CIVICRM_ENABLED=0`, so phase 9 returns immediately.

Before that commit production listed **12** phases and never sourced `civicrm-install.sh`
at all, which made its `CIVICRM_ENABLED` flag inert: a switch wired to nothing. If you
find a note claiming the two environments run different phase lists, it predates that fix.

**There is no `set -e`.** A phase that fails does not automatically stop the deploy. Each
phase decides, with an explicit `exit 1`. That is why the honest-exit-status helper in §7
matters so much.

**The phases are dot-sourced, not executed.** Shell state flows between them: `DB_PASSWORD`,
the deploy-log paths, and the `cd_step` helper defined in phase 1 are all visible to phase
13. It also means you cannot run one standalone.

---

## §5 — The create-only rule, and where core enforces it

This is the rule that costs people a day.

**A recipe installs a config file only if that config object does not already exist.**
Core builds its work list by subtracting what is already installed:

```php
// web/core/lib/Drupal/Core/Recipe/RecipeConfigInstaller.php
$list = array_diff($storage->listAll(), $this->getAlreadyInstalled());
```

Content is the same story, one enum case instead of a diff:

```php
// web/core/lib/Drupal/Core/Recipe/RecipeRunner.php
$this->importContent($content, Existing::Skip);
```

`Existing` has exactly two cases, `Error` and `Skip`. There is no "update".

So on a site that has been built once, **every file in `recipes/gig_city_demo/config/`
is skipped** — all 30 of them — and every content YAML is skipped too. Editing one changes
what a *fresh* install produces and changes nothing on staging or production.

The failure mode is nasty precisely because it is quiet. `drush recipe` exits 0 either way.
Your change is in git, the deploy is green, the site is unchanged, and nothing anywhere
says so.

**Config actions are the lever that does reach a built site.** That is Recipe 09.

---

## §6 — Drupal core is not in this repo

`find` for `RecipeRunner.php` on the host returns nothing. Wodby assembles the codebase at
runtime into the `drupal_codebase` volume, so core lives only inside the php container:

```bash
docker compose exec -T php ls /var/www/html/web/core/lib/Drupal/Core/Recipe/
```

When you want to know what Drupal actually does rather than what we believe it does, read
it there. Both quotes in §5 came from that path.

---

## §7 — Two things that will lie to you

**`drush recipe` exits 0 whether it applied the config or skipped it as already-present.**
The deploy does not trust that: after applying, `drush-recipe.sh` probes for a known page by
UUID and force-re-applies if it is missing.

**A piped command reports the pipe's exit status, not the command's.** This pattern is
always "success":

```sh
some_command 2>&1 | tail -3 && echo "done." || echo "failed."
```

`$?` after a pipeline is `tail`'s status, which is 0. The `&&` always fires and the `||`
branch has never once run. This hid a fatal in `post_install.php` for weeks while the log
said "Post-install cleanup done." Use the `cd_step` helper defined in
`scripts/fix-settings/settings-php.sh`, which keeps the real exit status. It is used at 20
call sites across six phase scripts.

---

## §8 — Local build versus deploy: not the same path

Two differences matter.

**Dependencies.** `make build` runs `composer install` from the committed lock, so local is
reproducible. `fix-settings` runs `composer update --with-all-dependencies` inside the
`~11.4.0` constraint, so the deployed patch version floats. If a version differs between
local and staging, this is why.

**The Byte recipe.** `make build` applies it unconditionally. `fix-settings` **skips it** on
an already-built site, deciding by probing for three extensions it installs. The reason is
in `drush-recipe.sh`:

> Drupal recipes are apply-once site bootstrap, not a convergence loop.

Re-applying Byte over a built site overwrites theme files, resets Canvas header config, and
creates duplicate demo pages.

**`post_install.php` runs twice per deploy**, in both paths. That is deliberate: Byte's hooks
create stock pages asynchronously, so the first pass can race them. Anything you add there
must be safe to run twice — which is what the ownership helpers exist for.

---

## §9 — File map

| Path | What it is |
|---|---|
| `recipes/gig_city_demo/recipe.yml` | Module list + config actions. Recipe 09 |
| `recipes/gig_city_demo/config/*.yml` | 30 files, fresh-install only |
| `recipes/gig_city_demo/content/**` | Canvas pages, nodes, menus, media. Fresh-install only |
| `recipes/gig_city_demo/post_install.php` | What the recipe API cannot express |
| `scripts/fix-settings/*.sh` | The 13 deploy phases |
| `Makefile` | The local build |

---

## §10 — Verify you have understood this

Make a trivial edit to any file in `recipes/gig_city_demo/config/`, deploy it to
staging, and read the value back off the running site:

```bash
drush config:get <config.object> <key> --source=active
```

It will not have changed, the deploy will be green, and nothing will have warned you. That
is §5, and once you have seen it once you will not forget it.

---

## §11 — What's next

**Recipe 09** covers config actions: the three verbs, when each is correct, and the two
traps that are live in this repo today.

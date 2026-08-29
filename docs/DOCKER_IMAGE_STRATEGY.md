# Docker image strategy — stay on Wodby (decision record for #74)

the client's ask (May 20): *"clean up the Drupal CMS docker image — fork Wodby or
layer custom on top?"* This document is the evidence-based answer, informed by
a systematic deploy-machinery review (2026-06-20).

**Verdict: stay on the Wodby base image.** The deploy complexity is *essential*
(inherent to running Drupal on Docker Swarm with secrets + named volumes), not
something a fork or a custom image would remove. The one real, low-risk
improvement is **refactoring the `fix-settings` reconciler for readability** —
an organizational change, not an architectural one.

---

## The key reframe: recipe (structure) vs runtime (reconciliation)

the client's "the image is a mess" conflates two layers that are actually separate:

| Layer | Where | Character | Is it the "mess"? |
|---|---|---|---|
| **Site structure** | `recipes/gig_city_demo/` | Declarative YAML — content types, fields, views, webforms, Canvas pages, menus, theme settings, the module install list, `post_install.php`. GitOps-native, idempotent (keyed by stable UUIDs). | **No.** This layer is clean. |
| **Runtime reconciliation** | `fix-settings` service + `scripts/start.sh` + the compose files | Imperative shell: settings.php substitution, DB-password/secret injection, file ownership, theme-file restoration, entrypoint-race handling, db-import. | **Yes — but it's essential, not accidental.** |

A fork or custom image operates on the **image**, but the "mess" lives in the
**runtime reconciliation** layer, which runs *around* Drupal bootstrap and
which the recipe (correctly) cannot touch. So "fork the image" doesn't address
the actual friction. This is the central reason the answer is "stay."

---

## Why the runtime complexity is essential

Every workaround in `fix-settings`/`start.sh`/compose traces to an inherent
property of the **Wodby image + Docker Swarm + Swarm secrets + named-volumes**
stack — none would be removed by owning the image:

- **settings.php substitution + DB-password injection (`sed`)** — Wodby's
  entrypoint templates `settings.php` from env vars on every boot; the real
  per-environment DB password comes from a Swarm secret (read-only mount, no
  file-mutate primitive). `sed` patching the template default is the only
  Swarm-compatible way. *Can't bake — credentials are per-env + secret.*
- **UID-82 file ownership** — PHP-FPM runs as `www-data` (UID 82) in the image;
  named volumes init-populate as root. The chown reconciliation happens at
  volume-mount time, not build time. *A build-time chown is overwritten on mount.*
- **Theme-file restore** — the theme is bind-mounted/volume-populated from the
  repo (git as source of truth, for hot-reload + per-redeploy freshness); the
  Wodby entrypoint overwrites it, so fix-settings restores it. *Baking the theme
  into the image would remove that feature, not fix it.*
- **crond entrypoint opt-out** (#86) — the Wodby entrypoint races itself between
  containers provisioning the shared codebase volume; crond opts out and waits
  for php. *Inherent to the shared-volume + Swarm-parallel-start model.*
- **db-import users-table completeness + retry** (#86/Eduity#76) — Swarm starts
  services in parallel with no `depends_on`; the gate-file handshake + bounded
  retry is the only ordering primitive available. *Inherent to Swarm.*
- **Byte-recipe cold-start retry** (#127) — an upstream in-process-cache race in
  `drupal_cms_seo_tools`; retried once after `cr`+`updatedb`. *Upstream, not image.*

A custom `FROM wodby/drupal-cms` layer could only safely **add read-only build
artifacts** (e.g. pre-baking the committed theme CSS, ~10s/boot saved) while
**preserving the Wodby entrypoint** — overriding the entrypoint breaks
settings.php substitution + secret sourcing and 500s the deploy. That ~10s win
is not worth a private registry, a build pipeline, version tracking, and
divergence from standard Wodby/Byte patterns.

A full **fork** additionally forfeits Wodby's pre-tuned PHP-FPM/Nginx/MariaDB,
base-image security patches, and Drupal-version compatibility testing — real
maintenance you'd then own, for no functional gain.

---

## The one real improvement: refactor `fix-settings` for readability

The legitimate criticism the review surfaced is **not** architectural — it's
that the `fix-settings` command block is ~400-500 lines of shell **duplicated**
across `compose.staging.yaml` and `compose.production.yaml`, which has already
drifted (e.g. an `updatedb`/`cr` step present in prod but missing in staging,
found in the #90 review). Structure beats comments here.

**Recommended follow-up (its own PR + a destructive staging redeploy to
verify — deploy-critical, do not rush):**

1. Extract the shared phases into sourced scripts under `scripts/fix-settings/`
   (one concern each: `settings-php`, `composer-update`, `drush-schema`,
   `drush-recipe`, `easy-email-scrub`, `config-apply`, `theme-restore`),
   mirroring how the init.d scripts are already organized. The compose
   `command:` becomes a ~30-line orchestrator that sources + calls them.
2. Reconcile the staging/prod drift the review found: add the missing
   `drush updatedb` + second `drush cr` to staging; parameterize the page-cache
   TTL (`PAGE_CACHE_TTL` env, default 60 staging / 900 prod) instead of
   hardcoding.
3. Investigate removing `scripts/add-trusted-hosts.sh` — the review flagged it
   as possibly dead (it mounts as a `30-trusted-hosts.sh` init.d script that may
   run before settings.php exists, with fix-settings doing the real trusted-host
   append). **Verify on a fresh-volume redeploy before deleting** — it's mounted
   on both php and crond and could be load-bearing on a path the review couldn't
   confirm statically.

These are behavior-preserving (or drift-fixing) and reduce ~759 lines to ~150
shared + ~100 per-env. They need a redeploy window to verify, which is why they
are a separate PR, not part of the code-review-fixes batch that produced this doc.

---

## Decision

| Option | Verdict |
|---|---|
| **(a) Stay on Wodby as-is** | Close — but the fix-settings duplication is a real maintenance hazard worth addressing. |
| **(b) Stay on Wodby + refactor fix-settings** ✅ | **Chosen.** Keeps the sound base; fixes the actual (organizational) problem; no new infra. |
| (c) Layer a custom Dockerfile | Rejected — the painful workarounds can't move to build time; only a ~10s CSS-prebake win, at the cost of a registry + pipeline. |
| (d) Fork the image | Rejected — forfeits Wodby's tuning + security patches for zero functional gain. |

The worst historical *symptoms* are already mitigated: #86 (crond race),
#127 (Byte cold-start retry), #137 (deploy-script injection + admin-pass
hardening), and `start.sh`'s settings.php heal. What remains is readability,
addressed by the (b) refactor above.

> **Status:** #74 is resolved as a decision (option b). The fix-settings
> refactor + drift reconciliation is tracked as the concrete follow-up and
> needs a deploy window to verify.

---

## Implementation (the option-b refactor)

The ~610-line inline `fix-settings` `command:` block (and its ~85%-duplicate in
`compose.production.yaml`) was extracted into **12 sourced phase scripts** under
`scripts/fix-settings/`. The compose `command:` in BOTH files is now a single
~30-line orchestrator that is **byte-identical** between staging and prod — every
environment difference is carried by `environment:` vars.

### Phase scripts (sourced in this order)

**13 phases on BOTH staging and production.** This said production ran 12 and omitted
`civicrm-install.sh` from its `for s in …` guard list; that stopped being true on
2026-08-21 and the list names it on both (verified 2026-08-29). Neither of the two locks
described here still exists — production also now holds the `civicrm_drupal_db_password`
secret — leaving `CIVICRM_ENABLED` alone. See `docs/PORTAINER.md`.

| # | Script | Responsibility |
|---|---|---|
| 1 | `settings-php.sh` | password + trusted-host + `$base_url` + private-path patch. Also defines the shared **`cd_step`** helper (see "Key design rules") |
| 2 | `site-install.sh` | fresh-DB `drush site:install` (self-guards on the `canvas_page` table → no-ops on prod's restored DB) |
| 3 | `easy-email-remove.sh` | `composer remove` easy_email + `rm -rf` dirs + Byte recipe.yml sed — **runs BEFORE composer update** (#140) |
| 4 | `composer-update.sh` | recipe-package declare + core/contrib security update; sets `DEPLOY_LOG_DIR`/`_TS` for later phases; **`drupal/smtp` folded into the single solve** (#140) |
| 5 | `easy-email-dbscrub.sh` | DB-layer easy_email scrub (core.extension + system.schema) — runs after the update where the Drupal bootstrap is against fresh code |
| 6 | `drush-schema.sh` | `drush cr` + `drush updatedb` (hard-fail) |
| 7 | `canvas-regen.sh` | pre-recipe theme restore + Canvas component regen (#150) |
| 8 | `drush-recipe.sh` | Byte recipe (+ cold-start retry #68) + post-recipe regen + CD recipe + canvas_page sanity check (#45) + `post_install.php` ×2. The Byte recipe is **skipped on warm redeploys** (#269) — recipes are apply-once bootstrap |
| 9 | `civicrm-install.sh` | **STAGING ONLY.** CiviCRM install/upgrade via a pinned+checksummed `cv` phar, asset symlinks, private-path upload dirs (#283), Stripe + `mjwshared` + `firewall` extensions (#258). Self-gates on `CIVICRM_ENABLED` and on the `civicrm_domain` table |
| 10 | `module-enables.sh` | custom-module enables + `block_content` + the client account/role (unified late placement) |
| 11 | `smtp-and-identity.sh` | SMTP→Fastmail + site identity + **page cache (`$PAGE_CACHE_TTL`)** + passwords + update-notification settings |
| 12 | `login-hardening.sh` | login_security + captcha + advban + tfa/real_aes + auto-updater disable + `error_level` (#122) |
| 13 | `theme-restore.sh` | final theme restore + cache clear |

> **Ordering hazard.** `theme-restore.sh` is last, and the theme lives on a volume only
> it refreshes. Any earlier phase that aborts means the theme volume never updates — so
> a bad theme cannot be fixed by reverting the repo and redeploying. Generally: *a phase
> that repairs state, ordered after a phase that can abort, cannot repair the state that
> caused the abort.* See `docs/THEMING.md`.

### Key design rules

- **Dot-sourced, not exec'd** — all phases run in the orchestrator's shell, so
  shared vars (`DB_PASSWORD`, `DEPLOY_LOG_DIR`, `DEPLOY_LOG_TS`, `SETTINGS`) flow
  between phases and an `exit 1` in any phase aborts the whole deploy (matching
  the old inline `exit 1` semantics).
- **No `set -e`** — phases use explicit `exit 1` on hard failures (composer,
  updatedb, recipe) and a warning for everything idempotent. `set -e` would
  abort on the first benign non-zero and break behavior.
- **NEVER `cmd | tail -N && echo ok || echo failed`** — `$?` after a pipeline is
  **tail's**, which is always 0. The `&&` branch always fires and the `||` branch is
  unreachable, so a hard failure prints the success message. This is not a style point:
  it is how #292 stayed hidden for weeks, with `post_install.php` fatalling on every
  deploy while the log said "Post-install cleanup done." Use the **`cd_step`** helper
  defined in `settings-php.sh` (phase 1, so it is in scope for every later phase, the
  same single-shell mechanism `DEPLOY_LOG_DIR` relies on):

  ```sh
  cd_step <tail-lines> "<ok msg>" "<fail msg>" <command> [args...]
  ```

  It runs the command unpiped, captures the real exit status, tails the log, reports
  honestly, and returns the status so callers can branch. For commands that genuinely
  should ignore failure, say so with `|| true` rather than a message that cannot print.
- **`$` not `$$`** — the scripts are real files, so they use normal shell. The
  Compose `$$`-escaping only remains in the orchestrator + the `TRUSTED_HOST_LINES`
  env value (both still inside compose YAML).
- **Delivery** — the init service copies `scripts/fix-settings/*.sh` into the
  `drupal_scripts` volume on every boot (the glob is explicitly non-recursive, so
  the subdir is copied separately), landing them at `/scripts-vol/fix-settings/`.
  The orchestrator guards on each phase file existing before sourcing.

### Parameterization (the two new env vars)

- **`PAGE_CACHE_TTL`** — `60` on staging, `900` on prod (replaces staging's
  `STAGING_PAGE_CACHE` and prod's hardcoded `900`).
- **`TRUSTED_HOST_LINES`** — one complete PHP statement per line, per-env
  (staging: `*.staging.example.org` + apex wildcard; prod: `www` + apex
  + wildcard). `settings-php.sh` appends them verbatim under the same
  `grep -q example.org` idempotency guard as before.

### #140 fold-in

The standalone late `composer require drupal/smtp` (a second full ~30-60s solve)
is gone. `drupal/smtp` is in the main `composer require --no-update` + `composer
update` lists. This is only safe because `easy-email-remove.sh` now runs BEFORE
the main solve — otherwise the solve would re-restore the listed-but-removed
easy_email packages onto disk (the exact bug #140 warned about). The DB-layer
easy_email scrub stays at its original post-update position (`easy-email-dbscrub.sh`).

### Still load-bearing (not removed)

`scripts/add-trusted-hosts.sh` is **kept**. It mounts as `30-trusted-hosts.sh`
init.d on the php container (which runs the Wodby entrypoint) and writes trusted
hosts EARLY — before fix-settings finishes (~minutes later). On a normal deploy
it is likely the actual writer of the live `trusted_host_patterns` (fix-settings'
append then no-ops on the `example.org` grep guard). Removing it blind
would risk an "untrusted host" 400 window on every deploy. The redeploy
verification captures which writer wins; only then is a removal follow-up safe.

### Verification

Behavior-preserving is the binding requirement. Verified locally: every phase
passes `sh -n`; the idempotent phases (`module-enables`, `smtp-and-identity`,
`login-hardening`) were dot-sourced against the live local site and ran clean
(the `drush php:eval` quoting + `drush cset` gating all fired correctly; the only
non-zero was the expected `/scripts-vol/setup-tfa.php`-absent path on local,
handled by its `|| echo` guard). Both compose files pass `docker compose config`.
Final proof is the staging fresh-volume redeploy: the deploy-log marker sequence
must match the reconciled order, `fix-settings` must exit 0, easy_email must be
absent after the single composer solve (the #140 assertion), and the live render
+ `make audit-staging` must be green.

# Known Issues — Staging Deployment

Tracked issues from the staging deployment at https://Gig City.staging.example.org.
Last updated: 2026-08-04

---

## ~~HIGH — CiviCRM upload directories were served to anyone~~ FIXED (#283)

**Status:** Fixed 2026-08-04 · staging only (production has no CiviCRM)

CiviCRM wrote attachment uploads to `files/civicrm/upload/` and custom-field file
uploads to `files/civicrm/custom/` — both under the **public** files path. nginx served
them to anyone who guessed a filename. No login, no access check. Member documents.

**Proven, not inferred.** A canary file was planted and fetched anonymously:
`files/civicrm/custom/canary-283.txt` → **HTTP 200**, body returned verbatim. After the
fix, the same fetch → 404. That before/after is the only evidence that counts here; a
config change that does not actually deny access is exactly the kind of false green
this project has produced before.

### Why upstream's mitigation was inert

CiviCRM ships an `.htaccess` in those directories precisely to block this. **This stack
serves through nginx, which ignores `.htaccess` entirely.** So the protection existed,
was present on disk, and did nothing. Worth generalising: a mitigation inherited from a
different web server is not a mitigation until you have tested it on yours.

### The fix, and a false start worth recording

Fixed in `scripts/fix-settings/civicrm-install.sh` (not the admin UI — the setting must
survive a destructive rebuild or recovery) by moving both directories under the
**private** files path.

The first attempt moved the existing files but did **not** change where CiviCRM writes,
so CiviCRM simply recreated the public directory on next use — a fix that looked done
and was not. It also tried to persist the paths through CiviCRM's settings API via
`cv ev`, which failed **silently**: no output, no DB rows, and the `|| echo WARNING`
never fired. The working version writes `uploadDir` / `customFileUploadDir` directly
into `civicrm.settings.php` and then `php -l`s the file, because a broken settings file
takes the whole CRM down.

`imageUploadDir` is deliberately **not** moved — those images are meant to be public.

---

## ~~HIGH — Drupal cron had never completed~~ FIXED (#288, #289)

**Status:** Fixed 2026-08-03 · staging **and production**

Both blockers presented as *"No available update data"* on the status report, which
reads like a trivial reporting glitch and is not.

Canvas's `HealthHooks::cron()` runs inside Drupal cron, so **anything it throws aborts
the entire run** before `system.cron_last` is written. Feed imports, the search index,
queues and update data were all silently dead. On production the calendar had not
imported an event since 1 August and nothing surfaced it.

**`system.cron_last` at epoch zero means cron has NEVER completed** — not that it is
stale. Check that first whenever anything cron-driven looks frozen.

Two distinct causes:

- **#288** — a `TypeError` on content-template `inputs`, which are a JSON **string** on
  content entities and a **mapping** on config entities. Fixed by decoding in
  `regen-canvas-components.php`, scoped strictly to `canvas.content_template.*`. An
  earlier unscoped version also decoded `page_region`s and took the announcements
  banner off every page site-wide while every page still returned 200.
- **#289** — the health check loaded revisions of **trashed** content unfiltered and
  fataled on the nulls. Carried as a local patch,
  `patches/canvas-1.9.0-health-check-skip-unloadable-entities.patch`.

> Blog **Part 7 ("Cron and Automation")** was written before any of this was known and
> has not been revisited. It describes cron as working.

---

## EXPECTED — the two status-report warnings that will never read green (#290, #291)

Both of these are permanent. They have been diagnosed from scratch more than once, which is the
cost this section exists to stop paying.

**"Canvas data health: N of M invalid" — about 95% of that count is a false positive.**
`canvas:doctor` validates content as **uid=0 anonymous**, and anonymous lacks
`use text format content_format`, so every node with a body fails an allowed-values check with
`[body.0.format] not a valid choice`. Content renders correctly for real visitors, because
*rendering* needs no such permission and *editing* does. The node-level `moderation_state`
complaints are the same artifact.

> **Never grant anonymous `use text format content_format` to shrink the number.** That is a
> real security regression traded for a cosmetic count. Only the `config` and
> `update_path_escaped_config` items in that report are genuine, roughly 11 of them.

**"Module and theme update status: Out of date"** was one item, `byte_theme 1.0.2 → 1.0.3`, and
it is now done — `themes/byte_theme/byte_theme.info.yml` reads `1.0.3` and production serves it.
Worth knowing for next time: `byte_theme` is **our fork**, so clearing that warning is a fork
merge, not a composer bump, and bumping the pin instead re-creates the #180 EBUSY white screen
because the install path is a kernel mount point that composer cannot re-extract over.

---

## HIGH — No Staging-to-Repo Snapshot Pipeline

**Status:** Open
**Affects:** Content persistence, disaster recovery

Content changes made on staging (blog edits, new pages, user accounts) live only in the MariaDB volume on the Swarm node. There is no automated way to pull updated `db-snapshot.sql.gz` or `files-snapshot.tar.gz` back into the repo.

**Status update 2026-04-08:** both halves of this are now fixed for
production. See [`docs/BACKUP_STRATEGY.md`](BACKUP_STRATEGY.md) for the
full design.

- **Weekly off-site backup (production only):** the prod `crond` service
  runs `/scripts/backup-offsite.sh` Sunday 03:00 UTC, dumping the DB and
  tarring `sites/default/files`, uploading both as assets to the
  `backups-gigcity-prod` prerelease. Filenames are
  `db-gigcity-prod-YYYYMMDD.sql.gz` and
  `files-gigcity-prod-YYYYMMDD.tar.gz`. Per-prefix retention keeps
  the 4 newest of each kind. Script uses explicit HTTP-code checking.
- **Routine and destructive deploy semantics (#336):** ordinary `redeploy`
  preserves the live DB/files and does not reseed them. The default
  `redeploy-destructive` captures every non-system application schema, a sorted
  schema manifest, public files, and the installation-specific CiviCRM
  settings/key artifact when `civicrm` is present before deletion, then restores
  and verifies that exact set. Capture, staging, import, and proof fail closed rather than
  falling through to older seed data. The workflow assumes exactly
  `total=1 ready=1` because its helpers mount node-local volumes.
- **Seed-only fallback:** only `redeploy-destructive --skip-backup` or a separate
  `create` asks production init for the newest
  `db-gigcity-prod-*.sql.gz` / `files-gigcity-prod-*.tar.gz`, then
  falls back to committed snapshots. Staging uses committed snapshots. These
  weekly/committed DB assets are Drupal-only and do not recover the separate
  CiviCRM schema (#337).
- **Consistency limitation:** the destructive gate dumps the databases before
  archiving files, so the pair is not a transactionally atomic point-in-time
  snapshot. An announced no-write window covering Drupal, CiviCRM, imports,
  cron/queues, and webhooks is mandatory during capture (#338).
- **Standalone `delete`:** takes and validates the same exact artifact set but
  stops after deletion. A later standalone `create` cannot discover the local
  backup directory, so that split workflow requires manual recovery.
- **Staging does not run the backup cron.** It's a verification target,
  not a durable environment. Its explicit seed-only path uses the committed
  snapshot.

**Lineage note:** the weekly backup wiring, seed-only fallback, and per-env filenames
were all developed and verified end-to-end on the upstream Eduity build
prior to forking this repo. The example.org fork inherits all of
this without modification — the only change is `BACKUP_ENV` and
`BACKUP_RELEASE_TAG` defaulting to `gigcity-prod` and
`backups-gigcity-prod` respectively, so the two sites' backups never
collide on the same release.

---

## HIGH — Client-set social preview reverted to the committed fallback (#336)

**Status:** Fix implemented locally; waiting for merge, deployment, and live verification
**Affects:** Sitewide Open Graph/Twitter preview image, including Messenger

Production's `byte_theme.settings:default_share_image` still names file entity
33, but that entity no longer exists. The theme settings form stored the
managed-file ID without recording file usage, so Drupal left the upload
temporary and cron later made it eligible for deletion. The page then correctly
fell back to the older committed `themes/byte_theme/img/og-image.png`, which is
the stale image the client reported.

The fix makes every selected share image permanent, maintains one idempotent
theme-settings usage, and releases only the replaced/removed file. Routine
`redeploy` now keeps the live DB/files volumes instead of wiping and reseeding
them. Because file 33 is already gone, deployment cannot reconstruct it: the client
must upload the intended image once more after the fix is live. Verify the
rendered `og:image` URL returns 200, then request a fresh scrape in Meta's
[Sharing Debugger](https://developers.facebook.com/tools/debug/) to replace any
cached card.

---

## Canvas 1.3.2 — known fork landmine

The upstream Eduity build documented a Canvas 1.3.2 update gotcha:
`composer update` without `drush updatedb -y` afterwards leaves
the `BrandKit` config entity uncreated, which breaks the navbar
banner. Canvas 1.3.2's post-update hook
(`canvas_post_update_0014_create_global_brand_kit`) creates the config
during `drush updatedb`. Always run `composer update` →
`drush updatedb -y` → `drush cr` together when bumping Canvas.

The downgrade path causes `ServiceCircularReferenceException` because
`canvas.services.yml` changes between versions. **Don't downgrade
Canvas** — pin forward, never back.

---

## ~~Canvas 1.8.0 — `view_mode` landmine blocked Header publishing~~ FIXED

**Status:** Fixed 2026-07-15 (#240), live on prod
**Affects:** Editors publishing Header/Footer region changes; any
`block_content` Canvas component

Canvas 1.8.0 tightened validation on block components. A `block_content`
component's `inputs` are now validated against core's
`block.settings.block_content:*` schema, which is **`FullyValidatable`**
and has a **required `view_mode` key** carrying a
`ConfigExists(prefix: core.entity_view_mode.block_content.)` constraint
(`core/modules/block_content/config/schema/block_content.schema.yml`;
enforced via `BlockComponent::validateComponentInput()`).

The announcements banner — the **only** `block_content` component on the
site — predated that requirement, so after the 1.7.x → 1.8.0 bump the
editor could not publish **any** Header change. the client reported it as
*"weird errors publishing header region changes"*; the UI showed
**"2 Errors — Header region: 'view_mode' is a required key."** The ×2 is
because two things are validated: the banner's **Component config**
(`default_settings`) and its **instance** in the header `component_tree`.

**The fix (all three parts are required together)** — in
`recipes/gig_city_demo/post_install.php` §10b-3 / §10d:

1. **Create the `block_content.default` view MODE config entity.** A fresh
   CD build ships **zero** `block_content` view modes, so even a correct
   `view_mode` value fails the `ConfigExists` constraint.
2. **`view_mode: 'default'` in the Component's `default_settings`**, and
   re-derive `active_version` — adding the key changes the Canvas version
   hash (`14c8958cdd4694eb` → `dbf180991ad12c44`).
3. **`view_mode: 'default'` on the header-tree instance inputs.**

**Two traps worth remembering:**

- **Use `default`, not `full`.** The block plugin's
  `defaultConfiguration()` returns `view_mode => 'full'`, but no
  `block_content.full` view mode/display exists here, so `full` fails the
  same constraint. `default` matches the `block_content.basic.default`
  view-display §10b-2 already provisions, so the body still renders.
- **Heal, don't just create.** Recipe content import is create-only, and
  the existing broken Component must be **DELETE+recreated** — an
  in-place `->set('versioned_properties', …)` silently reverts
  `view_mode` to the plugin default `full`. The guards in §10d detect the
  broken state (stored `view_mode !== 'default'`) rather than only
  checking existence.

**Scope:** only `block_content` blocks carry `view_mode`.
`system_menu_block`, `system_branding_block`, `system_breadcrumb_block`,
`views_block`, and `webform_block` schemas don't — so the footer and
Canvas pages were never affected.

**Lesson for the next Canvas bump:** a *minor* Canvas release can tighten
a config-schema contract and invalidate content that was valid before.
After any Canvas bump, publish-test the Header and Footer regions, not
just page renders — a region can render fine on the front end while being
unpublishable in the editor.

---

## ~~MEDIUM — Pending Drush Commands~~ FIXED

**Status:** Fixed — added to `fix-settings` service in `compose.staging.yaml`

The `fix-settings` service now runs `drush en byte_menu`, `drush cset system.performance cache.page.max_age 900`, site mail, metatag defaults disable, and `drush cr` automatically after patching settings.php. Takes effect on the next deploy.

---

## ~~MEDIUM — OG/Twitter Meta Tags Empty on Canvas Pages~~ FIXED

**Status:** Fixed — OG tags added to theme template, metatag defaults disabled

Drupal's metatag module tokens reference `[node:field_*]` which resolve to empty on Canvas page entities. Social media sharing showed no preview. Fixed by adding hardcoded OG/Twitter meta tags in `html.html.twig` and disabling metatag module's front/global defaults via `fix-settings` to prevent duplicate empty tags.

---

## ~~MEDIUM — No Mail Transport (Affects All User Accounts)~~ RESOLVED 2026-07-31

**Status:** Resolved. Transactional mail is **Resend**, sending from
**`get.example.org`**. See `OPERATIONS-MAP.md` → Mail.

> **This file said three different things about mail** (#307). This block said mail was
> unconfigured, the block further down said it was resolved via FastMail, and
> `OPERATIONS-MAP.md` said Resend. Resend is correct and has been since 2026-07-31. Note the
> domain is **`get.`**, not `go.` — the client's 07-29 mail said `go.example.org`, which has
> never existed and returns no HTTP response.

**Was affecting:** Password resets, user notifications, contact form delivery

Demo Admin's password is automated via `greg_password` Swarm secret — `fix-settings` sets it on every deploy. But email delivery is not yet wired up on this fork's clusters. Affects:
- Password reset emails (`/user/password`) — silently fail
- New user welcome emails — never delivered
- Contact form submissions — saved to DB but never emailed

**For future user accounts without Swarm secrets:**
1. Log in as admin at `/user/login`
2. Go to `/admin/people`
3. Click "Edit" on the user's account
4. Set a temporary password and share it directly

**the client's account:**
- Username: `Demo Admin`
- Role: `administrator`
- Password: set automatically from `greg_password` Swarm secret on deploy

**To fix permanently:** Set up SMTP module + transactional email service. See `docs/PRODUCTION_CHECKLIST.md` for service comparison (Brevo, SendGrid, Mailgun, Postmark).

---

## ~~LOW — Temporary Diagnostic Script Still Deployed~~ RESOLVED

**Status:** Fixed in repo (removed). Additionally, passwords are now Docker Swarm secrets (`/run/secrets/`), not environment variables — even if the script were still present, it could not log credentials from env vars.

`scripts/diagnose-env.sh` was removed from the repo. It will be fully cleaned up on the next
`redeploy-destructive`.

---

## ~~HIGH — No Mail Transport~~ RESOLVED

**Status:** Fully automated. **The transport is Resend, sending from
`get.example.org`, not FastMail** — that changed on 2026-07-31 and this block was
never updated (#307). SMTP is configured by the
`fix-settings` service in both `compose.staging.yaml` and
`compose.production.yaml` on every deploy. The credential is loaded
from the `smtp_password` Docker Swarm secret. No manual
post-deploy step. The contact form on the homepage at `/#contact` is
verified working on staging.

If you need to test contact form submissions: submit the form at
`https://Gig City.staging.example.org/#contact`, then check
the SITE_MAIL recipient (greg@eduity.net by default) for the email
within a minute.

The standalone `/contact` Canvas page mentioned in older docs has
been deleted (commit 78e96d5). The form lives only on the homepage
at the `#contact` anchor now.

---

## LOW — E2E test coverage gaps

**Status:** Tracked in #32 (part of #27 — code review follow-ups
2026-05-04). See the issue for the full inventory and sequencing.

### Assertions that cannot fail (read this before adding a test)

Twice now this suite has been **green throughout a live regression**. Both times the
tests existed and were watching the right feature. They just could not fail.

**2026-08-03 — the announcements banner vanished site-wide.** Every page returned 200
with a correct `<h1>`, nav and footer. Two banner tests were watching, and neither
could detect it:

- one asserted *structure* — `.region-header > div:first-child:not(.navbar)` is visible
  and has text. With the banner removed, that selector simply matched the **next**
  header child, which is also visible and also has text.
- the other asserted `toContain('example.org')`, a string that also appears in
  the logo alt text, the footer and the `<title>`.

Both ran on the **homepage only** — the worst possible page, because the hero
independently renders the same "Now accepting pilot members!" string. It was caught by
hand-diffing byte counts against a baseline that happened to exist.

While fixing that, the replacement made the same mistake: scoping the membership-link
assertion to `.region-header` rather than to the banner element, which passed with the
banner deleted because the header carries a second `/membership` link.

**2026-08-04 — the blog CTA (#292).** Nothing asserted it at all, so every blog post
served Byte's stock SaaS pitch for weeks.

Three rules, each bought the hard way:

1. **Assert the absence, not just the presence.** When a regression means "our content
   is replaced by upstream's", checking that ours is there is weak; checking that
   theirs is *not* is what fails. `tests/e2e/site-chrome.spec.ts` asserts both.
2. **Key on something that exists nowhere else.** Verify the count on a real page
   first — `community-owned digital infrastructure` occurs exactly once per page.
   Test on a page where nothing else can supply the string.
3. **Prove the test can fail before trusting it.** Break the thing deliberately,
   watch it go red, revert. A test that has never been seen red is an assumption.

---

## Reference

- **Production URL:** https://example.org
- **Production Portainer:** https://portainer.example.org
- **Staging URL:** https://Gig City.staging.example.org
- **Staging Portainer:** https://portainer.staging.example.org
- **Server admin:** `<server admin pending>`
- **Deployment guide:** `docs/PORTAINER.md`
- **Destructive redeploy procedure:** `docs/PORTAINER.md` > "Destructive Redeploy (Full Wipe)"

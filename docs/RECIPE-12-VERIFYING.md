# Recipe 12 — Verifying a change actually landed

**Purpose:** Know when you are done. Every failure in Recipes 08 to 11 shares one shape — the
change looked applied and was not — so verification is its own discipline here rather than a
step at the end.

**Prerequisites:** Recipes 08 to 11.

---

## §1 — The shape of every failure in this repo

Read the four traps together and the pattern is the same every time:

| What you did | What reported success | What was true |
|---|---|---|
| Edited a `config/*.yml` | deploy green, `drush recipe` exit 0 | skipped, create-only |
| Edited a content YAML | deploy green | skipped, `Existing::Skip` |
| Piped a command to `tail` | "done." | the command failed |
| Set honeypot config | config read back correct | two pages unprotected |
| Wrote the privacy policy live | page correct | one rebuild from a placeholder |

**Nothing failed loudly in any of these.** So the question is never "did it error". It is
"did the thing I wanted become true, on the system I care about".

---

## §2 — Four levels, weakest to strongest

**Level 1 — the file says so.** Worth nothing on its own. The repo and the running site
legitimately disagree, by design.

**Level 2 — the running site's config says so.**

```bash
drush config:get <config.object> <key> --source=active
```

Necessary, not sufficient. On 2026-08-21 the honeypot config listed every form id correctly
while two live pages carried no protection at all, because embedded webforms use a different
form id per host page. The config was right and the site was wrong.

**Level 3 — the rendered page says so.** For anything user-visible, this is the real check.
Render it and assert on the output.

**Level 4 — a from-zero rebuild says so.** The only proof that a change lives in the recipe
rather than only in the database.

Pick the weakest level that actually settles the question, and be honest that config-only
checks settle very little.

---

## §3 — Confirm which site you are talking to

Production runs **two** Drupal sites on one Swarm — example.org and Eduity. A
container picker matching `php` selects Eduity, because it sorts first.

That produced a reading that CD was missing config it actually had. A write under the same
picker would have changed the wrong client's site.

Anchor on the stack prefix, then confirm:

```bash
drush -r /var/www/html/web cget system.site name --format=string   # -> example.org
```

Nothing in a config dump distinguishes the two. They are near-identical builds from a shared
pipeline.

---

## §4 — Assert absence, not just presence

The e2e suite does this deliberately, and the comment explains why:

> Presence of our copy alone is not enough — that is the assertion shape that has already
> passed on a broken page.

So `site-chrome.spec.ts` checks that our contact link exists **and** that Byte's stock
"Get ready to transform your business" is gone. A page can carry both. Checking only for
yours goes green while a visitor sees upstream's marketing copy.

The same reasoning applies to the legal pages: assert the placeholder string is **absent**,
not merely that the page returns 200.

---

## §5 — Verify as the identity that will use it

Checking that root can do something says nothing about the web server.

The clearest case: `cv` was installed by a root process, the runnability probe ran **as
root**, passed on a `0700` phar, and every real call failed for a day because PHP-FPM runs as
`www-data` (UID 82) and could not even read it. The CLI kept reporting success because it was
root.

`mktemp` makes `0600`, so `chmod +x` yields `0700` — root-only. Use `0755` explicitly, and
run the probe as the identity that will actually use the file:

```sh
su -s /bin/sh www-data -c "HOME=/tmp /var/www/html/bin/cv --version"
```

The same applies to files: image-style 500s across the whole site trace back to a directory
owned by the host user rather than 82.

---

## §6 — A green metric can hide a worse bug

`scrollWidth === clientWidth` read PASS on a layout fix that had traded a scrollbar for a
44-pixel overlap between siblings (#306). The metric was true and the page was broken.

When you assert on a measurement, ask what the measurement permits. For layout, also assert
that siblings do not overlap. For a config map, also assert what happens to keys **not** in
the map (Recipe 09 §6).

---

## §7 — The from-zero rebuild

```bash
make verify-rebuild
```

Runs a full `down -v` and up, installs and builds from recipes with no snapshot, then asserts
the cd-* SDC components carry an `active_version` and the site reproduces.

**This is the only check that catches a change living solely as a live edit.** It found two
such things in one night: all three CiviCRM payment extensions silently failing to install
while the deploy finished green, and the real privacy policy reverting to Drupal's
placeholder.

Both had been believed working. `docs/OPERATIONS-MAP.md` recorded Stripe as "installed and
browser-verified on staging" — true of the instance sitting there, false of any rebuild of it.

**A warm instance false-passes.** For anything that must reproduce from code, an ordinary,
volume-preserving redeploy proves nothing. Neither does the default
`redeploy-destructive`: it deliberately restores the exact application DBs, schema manifest,
files, and conditional Civi settings/key material it just captured. Use `make verify-rebuild`, or test a separate `create` / explicit
`redeploy-destructive --skip-backup` only in a disposable recovery environment. The seed-only
fallback is Drupal-only and cannot prove CiviCRM recovery (#337).

---

## §8 — What CI already does for you

`tests/deploy-safety/client-work-survives-a-deploy.sh`, nightly at 07:17 UTC, seeds
client-shaped edits, runs a real deploy against staging, and fails on `DESTROYED` or
`REVERTED`.

Two details worth copying if you write anything similar:

**`cancel-in-progress: false`**, because the script mutates staging and killing it mid-run
would itself destroy the fixtures.

**A skip guard.** The workflow fails if the Playwright run skips more than a baseline of four
tests, because a green tick that means "we tested nothing" is worse than a red one.

---

## §9 — Deploying is two calls, not one

Verifying in the repo or in Portainer is not verifying on the site. Production Drupal needs
**two** API operations: a git redeploy re-reads the repo but does not re-run one-shot services,
and ordered service ForceUpdates re-run them. `scripts/portainer-deploy.sh redeploy` performs
both safely and preserves the live database and files. Use the default
`redeploy-destructive` only to verify a deliberate wipe/recreate that restores its exact
captured state, including Civi settings/key material when applicable. It requires
`total=1 ready=1` and an announced no-write window because DB and
files capture is sequential (#338). A from-zero verification instead uses local
`make verify-rebuild` or an explicit seed-only operation in a disposable environment.

---

## §10 — A checklist worth actually running

- [ ] Read the value off the **running site**, not the repo
- [ ] Confirm **which site** you are talking to
- [ ] **Render** it, if it is user-visible
- [ ] Assert the **absence** of the stock string, not just the presence of yours
- [ ] Verify as the **identity** that will use it
- [ ] Ask what your green metric **permits**
- [ ] For anything that must survive a rebuild: **rebuild from zero**

---

## §11 — What's next

That closes the build-model series. Recipes 01 to 07 cover the theme; 08 to 12 cover the
machinery.

The gaps worth filling next are a tutorial on the Canvas component model, and one on the
deploy path itself — the Portainer two-call dance, the phase scripts, and reading a deploy
log honestly.

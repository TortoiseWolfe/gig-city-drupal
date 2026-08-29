# Recipe 11 — `post_install.php`: what belongs here, and what does not

**Purpose:** Understand the largest and least legible file in the repo, and add to it without
destroying the client's work.

**Prerequisites:** Recipes 08, 09, 10.

---

## §1 — Why it exists

`post_install.php` is **2,748 lines**. Nothing explains why on first reading, so:

It is where things go that **the recipe API cannot express at all**. Recipe 09 covers config
actions; Recipe 10 covers content. When neither can say what you need, this file can, because
it is PHP with a bootstrapped Drupal.

It runs last, and it runs **twice per deploy** (Recipe 08 §8). Both facts shape everything
below.

**It is not a dumping ground.** Anything expressible as a config action belongs in
`recipe.yml`, where it is declarative and reviewable. Reach for PHP when the answer is
genuinely "there is no action for this".

---

## §2 — The rule this file is built around

Stated at the top of the helpers, and defended by the deploy-safety tests:

> **Name what you delete; never delete what you do not recognise. A deploy creates what is
> absent and repairs what it owns. It does not converge the site to a picture.**

This is the difference between a deploy and a configuration-management system. Puppet
converges a machine to a declared state and stamps on whatever it finds. A deploy on a site
someone *uses* must not, because the person using it is making decisions you did not write
down.

#301 exists because this file used to do exactly that: 23 operations that overwrote client
edits on every deploy. Eleven now carry a guard.

---

## §3 — The three ownership helpers

All three use Drupal's State API under the prefix `cd_post_install.`. There are currently
**47 such keys** on a built site.

### `$cd_owned` — update a value only while it is still ours

Returns `adopted`, `updated`, or `kept`.

**Adopt on first run.** When state has no record for a key, the helper does **not** write the
desired value. If what is there already equals what we want, it records ownership and returns
`adopted`. If it differs, the key is stamped foreign and left alone.

That is deliberately conservative, and the reason is subtle: **first sighting decides
ownership, not value.** Because the file runs twice per deploy, a naive version had pass 1
adopt the client's value and pass 2 immediately overwrite it as "ours". Recording ownership
rather than the value closes that.

**Ownership is surrendered permanently.** If the current value differs from what we last
wrote, the key is stamped `__foreign` rather than merely skipped for this run. Skipping for
one run would let the next deploy claim it back and overwrite the human's change.

The escape hatch, when you genuinely need to retake a key:

```bash
drush state:delete cd_post_install.<key>
```

### `$cd_create_once` — for existence rather than value

Returns `created`, `exists`, or `respected`. Covered in Recipe 10 §5. `respected` is the case
that matters: we made it once, a human deleted it, so it stays deleted.

### `$cd_report` — say what was decided

Prints one line per decision in a fixed shape:

```
provenance: Legal page "Privacy policy" — KEPT (client-edited, not touched)
```

The vocabulary is fixed: `KEPT`, `RESPECTED`, `adopted`, `updated`, `created`. It exists so a
deploy that left the client's work alone is **distinguishable in the log** from one that
trampled it. The deploy-safety test greps for exactly these strings.

---

## §4 — TRAP: absent is not foreign

**`$cd_owned` decides ownership by comparing current to desired. A key that does not exist
yet compares as "not ours" and is therefore never seeded — not even on a fresh install.**

Absence is not a human's decision. It is just absence. Handing a missing key to `$cd_owned`
means it never gets written at all, and the code looks completely correct.

This has been hit twice. Handle it explicitly:

```php
if ($current === null) {
  // Absent means never seeded. Handing a missing key to $cd_owned reads it as
  // foreign and it would never be written at all — the trap the blog CTA hit.
  $rss_write();
  \Drupal::state()->set(CD_STATE_PREFIX . 'blog_view.rss_footer', $rss_footer);
  $cd_report('Blog view RSS footer', 'created');
}
```

The same trap applies to config keys that are *absent* rather than set to a default.
`purge`/`purge_days` are missing entirely from two webforms, not set to `none`.

---

## §5 — TRAP: never raw-write config and re-read it in the same process

`config.storage->write()` is a raw write. It fires no `ConfigEvents::SAVE`, and ConfigFactory
caches by name for the whole request. So a later `getEditable()`, `\Drupal::config()`, or
config-entity `load()` returns the **pre-write** object, and writing that back silently
reverts you.

`EntityStorage::resetCache()` does **not** help, because `ConfigEntityStorage::doLoadMultiple()`
reads through `configFactory->loadMultiple()`.

Always use the wrapper:

```php
$cd_raw_config_write = static function (string $name, array $data): void {
  \Drupal::service('config.storage')->write($name, $data);
  \Drupal::configFactory()->reset($name);
};
```

This is not hypothetical. Section 4 raw-wrote the blog CTA; section 4b, **19 lines later**,
re-fetched the same config, got the stale object, and wrote it straight back — reverting the
change it had just made.

**A second, distinct hazard from the same call.** Raw writes do not refresh the entity query
index, so a config queried by `loadByProperties` returns **zero** results. That is how
`PageRegion::loadForTheme` returned nothing and the navbar vanished site-wide (#169/#170)
while `drush cget` cheerfully showed correct config. Re-save through the entity API after a
raw write on anything queried that way.

When a closure needs the wrapper, `use ($cd_raw_config_write)` is load-bearing — PHP closures
do not inherit enclosing scope.

---

## §6 — TRAP: a pipe hides the exit status

Covered in Recipe 08 §7 and repeated because it is the highest-cost bug in this repo's
history:

```sh
some_command 2>&1 | tail -3 && echo "done." || echo "failed."
```

`$?` after a pipeline is `tail`'s status. Always 0. The `&&` always fires, the `||` never has.
This hid a fatal in `post_install.php` for **weeks** while every deploy logged "Post-install
cleanup done." and every blog post served Byte's stock CTA.

Use `cd_step` (defined in `scripts/fix-settings/settings-php.sh`, phase 1, in scope for every
later phase). It returns the command's real exit status. 20 call sites across six scripts.

Three files carried comments *warning about this pattern* and then did it a few lines later.

---

## §7 — Adding a section

**1. Decide it belongs here.** If a config action can do it, it goes in `recipe.yml`.

**2. Make it idempotent.** It runs twice per deploy. Run it twice yourself and confirm the
second pass is a no-op.

**3. Guard anything a human can edit.** Use `$cd_owned` for values, `$cd_create_once` for
existence. Handle the absent case explicitly (§4).

**4. Report the decision** with `$cd_report`, so the log distinguishes "left alone" from
"overwrote".

**5. Prove it twice.** The test is not that it works — it is that running it again reports
`KEPT`.

---

## §8 — Verify

```bash
drush php:script recipes/gig_city_demo/post_install.php   # once
drush php:script recipes/gig_city_demo/post_install.php   # and again
```

The second run should report `KEPT` or `exists` for everything you guarded. If it reports
`updated` twice, your guard is not working.

Then the real one:

```bash
make test-staging     # tests/deploy-safety/client-work-survives-a-deploy.sh
```

It seeds a Canvas page owned by uid 2, a main-menu link and other client-shaped edits, runs a
real deploy, and fails on `DESTROYED` or `REVERTED`. CI runs it nightly at 07:17 UTC with
`cancel-in-progress: false`, because the script mutates staging and killing it mid-run would
itself destroy the fixtures.

---

## §9 — What's next

**Recipe 12** covers verification as its own discipline: why config being right does not mean
the site is right, and why the from-zero rebuild is the only proof that counts.

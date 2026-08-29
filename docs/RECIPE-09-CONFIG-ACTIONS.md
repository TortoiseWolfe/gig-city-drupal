# Recipe 09 — Config: install, actions, and the create-only rule

**Purpose:** Change configuration on a site that already exists. Recipe 08 established that
a config *file* only reaches a fresh install. This one covers the mechanism that reaches
production, which verb to use, and the two traps that are live in this repo today.

**Prerequisites:** Recipe 08, especially §5.

---

## §1 — The decision, in one table

You want to change some configuration. Where does it go?

| Situation | Where it goes |
|---|---|
| Config object does not exist yet anywhere | a file in `config/` |
| Object exists on the running site | a **config action** in `recipe.yml` |
| Both, and you want fresh installs and production to agree | **both**, carrying the same value |

That third row is not belt-and-braces, it is the normal case. This repo has **9 config
objects** targeted by both a file and an action, and in all nine the values currently match.

Which one wins depends on the site:

- **Fresh install:** the file installs first, then the action runs and overwrites it.
- **Built site:** the file is skipped entirely and the action is the only writer.

Core applies them in that fixed order, file phase then action phase, in
`RecipeRunner::processConfiguration()`.

---

## §2 — What is actually in `recipe.yml`

Measured by parsing the file with the same YAML component the site runs:

- **21** modules under `install:`
- **21** config-action entity keys
- **22** verb invocations across those keys, because one key carries two verbs
- Breakdown: **20** `simpleConfigUpdate`, **1** `setProperties`, **1** `grantPermissions`

If you count with `grep -c simpleConfigUpdate` you get 28. Eight of those are the word
appearing in comments. Count the invocations, not the mentions.

`config: strict: false` sits above the actions, and this recipe applies on top of `byte`.

---

## §3 — The three verbs

### `simpleConfigUpdate` — simple config only

Writes leaf values through dotted paths:

```yaml
field.field.node.event.field_when:
  simpleConfigUpdate:
    third_party_settings.smart_date_recur.allow_recurring: true
    third_party_settings.smart_date_recur.month_limit: 3
```

The dotted path is the whole point: you set one leaf without restating the object.

### `setProperties` — config entities

Identical dotted-path syntax, but it saves through the entity API, so entity hooks and
validation run.

### `grantPermissions` — role permissions

Additive by name, which is what you want for permissions:

```yaml
user.role.content_editor:
  grantPermissions:
    - 'create event content'
    - 'edit own event content'
```

---

## §4 — TRAP 1: `simpleConfigUpdate` on a config entity is deprecated

**This is live in this repo right now and it is silent.**

Core says so verbatim, in
`web/core/lib/Drupal/Core/Config/Action/Plugin/ConfigAction/SimpleConfigUpdate.php:47`:

> Using the simpleConfigUpdate config action on config entities is deprecated in
> drupal:11.2.0 and throws an exception in drupal:12.0.0. Use the setProperties action
> instead.

**12 of this repo's 20 `simpleConfigUpdate` call sites target config entities.** Views,
field configs, filter formats, metatag defaults, entity view displays, and all four
webforms. Production runs 11.4, so the deprecation is firing on every single apply.

You have never seen it because the `trigger_error` is `@`-suppressed. Nothing is logged,
nothing fails, and nothing will fail until Drupal 12, at which point twelve config actions
throw at once.

**The rule:**

| Target | Verb |
|---|---|
| Simple config (`system.site`, `honeypot.settings`) | `simpleConfigUpdate` |
| Config **entity** (anything with an ID: views, fields, webforms, formats) | `setProperties` |
| Role permissions | `grantPermissions` |

Migrating is a verb rename. The dotted paths are identical.

**How to tell which you have:** a config entity has an ID and a UUID and lives in an entity
type. `views.view.events` is an entity. `system.performance` is not. When unsure, ask the
site rather than guessing.

---

## §5 — TRAP 2: a duplicate action key is fatal, and your validator will not catch it

Action keys accrete per entity. If an entity already has an action and you want to add
another, you **merge into the existing key**. You do not add a second one.

```yaml
# CORRECT — one key, two verbs
webform.webform.contact_form:
  setProperties:
    elements: |-
      ...
  simpleConfigUpdate:
    handlers.email.settings.subject: 'example.org: new contact message'
```

**What a duplicate key actually does.** Measured against the site's own `symfony/yaml`:

```
Symfony\Component\Yaml\Exception\ParseException:
  Duplicate key "webform.webform.contact_form" detected at line 6.
```

The recipe fails to parse. Not one action lost quietly — the whole file is unreadable, and
`site:install` dies. That is the 2026-07-02 incident (#202, hotfixed in #203), where a
fresh-volume staging came up with an empty database serving `/core/install.php`.

**Here is the part that bites.** An earlier version of the comment in `recipe.yml` said a
duplicate key "silently wins and drops the other action". That is wrong for Drupal, and
right for **Python**: `yaml.safe_load` keeps the last key without complaint.

So the obvious way to validate this file — a quick Python script — **passes a file Drupal
cannot read**. If you write a structural checker, make it reject duplicate keys explicitly:

```python
class Dup(yaml.SafeLoader): pass
def nodup(loader, node, deep=False):
    seen = collections.Counter()
    for k, _ in node.value:
        seen[loader.construct_object(k, deep=True)] += 1
    dups = [k for k, c in seen.items() if c > 1]
    if dups: raise AssertionError(f"DUPLICATE KEYS: {dups}")
    return yaml.SafeLoader.construct_mapping(loader, node, deep)
Dup.add_constructor(yaml.resolver.BaseResolver.DEFAULT_MAPPING_TAG, nodup)
```

---

## §6 — Dotted paths set leaves; a nested map replaces a subtree

A dotted path writes one leaf. A nested map under an action key replaces **that whole
subtree**.

The honeypot action is the wholesale-replacement case: `form_settings:` followed by an
indented map of **22** form ids. Every deploy replaces the entire map. Any form id not in
that list is not merely unchanged, it is *absent* afterwards.

That is correct here and it is why the list is brittle by construction: a new Canvas page
mints a new form id that is unprotected until someone adds it. Recorded in #327.

Use a dotted path when you mean "change this one value". Use a nested map only when you
mean "this is now the entire contents of this key".

---

## §7 — Making a change, start to finish

**1. Decide the target.** Entity or simple config. That picks the verb (§4).

**2. Write the action** in `recipe.yml`, merged into the entity's existing key if it has one.

**3. Mirror the file** if a `config/*.yml` exists for that object, so fresh installs agree.

**4. Land it on the running site.** The action applies on the next deploy. For a hotfix,
this repo's companion-cset rule applies: a live `drush cset` must be paired **in the same
PR** with the matching action. The cset alone vanishes on redeploy; the action alone does
not reach the site until a deploy.

**5. Verify against the site, not the file.**

```bash
drush config:get <config.object> <key> --source=active
```

On the servers, confirm which site you are talking to first — production runs two Drupal
sites and a careless container match reaches Eduity:

```bash
drush -r /var/www/html/web cget system.site name --format=string   # -> example.org
```

---

## §8 — Verifying, and what does not count as verification

**Reading the config back is necessary and not sufficient.** Config being correct does not
mean the page renders correctly. On 2026-08-21 the honeypot config listed every form and
two pages still had no protection, because embedded webforms use a different form id per
host page. The config was right and the site was wrong.

Assert the **rendered output** when the change has any user-visible effect.

**Assert the absence of stock strings, not just the presence of yours.** The e2e suite does
this deliberately: it checks our contact link exists *and* that Byte's stock
"Get ready to transform your business" is gone. Presence alone has passed on a broken page
before.

**The real proof is a from-zero rebuild.** `make verify-rebuild` runs a full down-and-up with
no snapshot and asserts the recipes reproduce the live state. It is the only thing that
catches a change which exists solely as a live edit — the failure mode that took the real
privacy policy down to Drupal's placeholder on a rebuild.

---

## §9 — File map

| Path | What |
|---|---|
| `recipes/gig_city_demo/recipe.yml` | `install:` + `config: actions:` |
| `recipes/gig_city_demo/config/*.yml` | 30 files, fresh-install only |
| `docs/SETUP.md` §"Only three channels" | The file-versus-action decision in prose |
| `tests/deploy-safety/` | Asserts a deploy does not destroy client edits |

---

## §10 — What's next

**Recipe 10** covers content: canvas pages, nodes, menus and media, where the same
create-only rule applies and the seed-once pattern handles content an editor owns.

**Recipe 11** covers `post_install.php` and the ownership helpers.

# Recipe 10 — Content: canvas pages, nodes, menus, media

**Purpose:** Add or change the site's *content* — pages, blog posts, menu links, images —
and understand why the create-only rule bites harder here than it does for config.

**Prerequisites:** Recipe 08 (especially §5), Recipe 09.

---

## §1 — What is in `content/`

**86 files**, in six directories:

| Directory | Files | What |
|---|---|---|
| `canvas_page/` | 17 | The site's pages, as Canvas component trees |
| `file/` | 20 | Binaries, named by file UUID |
| `node/` | 16 | Blog posts and `page` nodes |
| `media/` | 10 | Media entities wrapping the files |
| `menu_link_content/main/` | 18 | The main menu, ordered `01-` … `19-` |
| `taxonomy_term/` | 2 | Terms |

A page you can click on the live site is usually a `canvas_page`. `/membership` is not —
it is a webform with `page: true`, which is Recipe 09's territory.

---

## §2 — Create-only, and why it is worse here

Recipe 08 §5 showed the config half. Content is enforced one line away:

```php
// web/core/lib/Drupal/Core/Recipe/RecipeRunner.php
$this->importContent($content, Existing::Skip);
```

The `Existing` enum has exactly two cases, `Error` and `Skip`. There is no update mode, and
no flag to ask for one.

**For config there is a lever. For content there is not.** Config actions reach a built site;
there is no content equivalent. Once a content entity exists on production, its YAML file is
inert forever.

The practical consequence, stated plainly:

> **After first publication, the editor owns the content.** Editing the YAML changes what a
> fresh install produces, and nothing else.

That is usually correct. the client edits pages in the admin UI, and a deploy that overwrote his
work every night would be a bug, not a feature.

---

## §3 — The failure this causes, and it is not hypothetical

On 2026-08-21 the site's privacy policy was replaced with real content, live on production,
because it had been serving Drupal's stock placeholder to the public:

> This content needs to be edited before publishing.

A from-empty staging rebuild that same night brought the placeholder straight back. The real
policy existed only on production, as a live edit, because these are nodes and content YAML
cannot update an existing one.

Nothing failed. The deploy was green. The page was just wrong again.

**If a content fix matters, a YAML file will not carry it.** You need §4.

---

## §4 — The seed-once pattern

The pattern that resolves this lives in `post_install.php`: write the content **only while it
is still upstream's placeholder**, and never touch it once a human has written anything real.

```php
$cd_legal_placeholder = static function (string $html): bool {
  $text = trim(strip_tags($html));
  if ($text === '') return TRUE;
  foreach (['needs to be edited', 'Put your terms of service here'] as $needle) {
    if (stripos($text, $needle) !== FALSE) return TRUE;
  }
  return mb_strlen($text) < 120;   // backstop for a variant we have not seen
};
```

Then: if it looks like a placeholder, write ours and report `created`. Otherwise report
`kept` and leave it alone.

Three things make this work.

**It is idempotent.** Run it twice and the second pass reports `KEPT (client-edited, not
touched)`. That is not optional — `post_install.php` runs twice per deploy (Recipe 08 §8).

**It matches more than one placeholder string.** Upstream ships *different* stock text for
the two legal nodes: the privacy node says "needs to be edited", the terms node says "Put
your terms of service here." A check matching only the first reports success while leaving
the second live on the public site. That is exactly what happened before the second needle
was added.

**It has a length backstop**, so a third upstream variant still reads as unedited.

---

## §5 — `$cd_create_once`, for things that should exist

For content that should exist rather than have particular contents, the helper is
`$cd_create_once` (`post_install.php:145-159`):

```
'created'   we did it and recorded it
'exists'    already there, nothing to do
'respected' we created it once, a human removed it, so it stays removed
```

That third case is the whole point. A menu link that we create, an editor deletes, and we
re-create on the next deploy is a deploy fighting its user. Recording the creation lets a
later absence read as **a decision** rather than drift.

The repo states the rule this way, and the deploy-safety tests exist to defend it:

> Name what you delete; never delete what you do not recognise. A deploy creates what is
> absent and repairs what it owns. It does not converge the site to a picture.

---

## §6 — Adding a new page

Four artefacts, in this order.

**1. The Canvas page** — `content/canvas_page/<slug>.yml`. Copy the simplest existing one
rather than writing from scratch; `discover-open-source.yml` is a single `cd-prose`
component and is the closest thing to a blank page.

**2. The menu link** — `content/menu_link_content/main/NN-<slug>.yml`. Two variants exist:
path-based (`uri: 'internal:/membership'`) and entity-reference (`target_uuid` plus a
`_meta.depends` block). Use path-based unless you need the link to follow a renamed page.

**3. A `post_install.php` fallback**, if the link matters. Recipe default-content import has
silently skipped menu-link YAML before, so the established pattern is an idempotent create
in PHP as well. After creating a menu link there, invalidate and rebuild:

```php
\Drupal::service('cache.menu')->invalidateAll();
\Drupal::service('plugin.manager.menu.link')->rebuild();
```

**4. The e2e contract** — add the path to `SITE_PAGES` in `tests/e2e/helpers.ts`.

**A caution on the menu.** The main menu is client-owned. The YAML is a seed, not a contract.
Assert that a page is reachable; do not assert the menu's shape, and do not re-impose our
ordering over the client's.

---

## §7 — Canvas specifics that will cost you an afternoon

These are not discoverable by reading the YAML.

**Component version hashes must be the exact hash from the database**, never `1.0.0`. Query
`canvas_page__components` for the real value.

**The programmatic field key is `component_version`**, singular.

**Root components need `parent_uuid => NULL`.** An empty string crashes.

**`inputs` is a JSON-encoded string**, not a PHP array.

**Rich text uses the `canvas_html_block` format**; `text` components additionally require
`text_size` and `text_color`.

**Safe HTML on `cd-*` inputs** uses the `cd_inline_html` / `cd_text_html` Twig filters, which
live in the **byte_menu module**, not the theme. SDC builds its own Twig environment from the
container, so theme-level extensions do not reach it. Getting it wrong looks like
`Unknown "cd_inline_html" filter`.

---

## §8 — Media and files

A reproducible image is three linked entities: a **file** (binary, named by its file UUID), a
**media** entity wrapping it (alt text is required), and the **node or page** that references
the media.

Two operational notes that are easy to lose a day to:

**PHP-FPM runs as UID 82**, not your host user. Files staged into the volume must end up
`chown 82:82`, or you get image-style 500s across the whole site.

**`make snapshot` deliberately excludes `styles/`, `css/` and `js/`.** Including them bakes
host ownership into the archive and reproduces that same 500 cascade on restore. Do not
remove those excludes.

---

## §9 — Verify

Content changes are visual, so verify visually. `curl | grep` will happily go green on a
footer string while the hero is wrong.

- Render the page and check the **h1**, not just that the request returned 200.
- Assert the **absence of upstream stock strings**, not only the presence of yours.
- For anything seeded by `post_install.php`, run it **twice** and confirm the second pass
  reports `KEPT`.
- The real proof is `make verify-rebuild`, which builds from zero with no snapshot. It is the
  only thing that catches content living solely as a live edit.

---

## §10 — What's next

**Recipe 11** covers `post_install.php` itself: the ownership helpers, and why first sighting
decides ownership rather than value.

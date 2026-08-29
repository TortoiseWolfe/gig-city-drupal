# Recipe 03 — Billboard "25 Gbps" stat callout

**Purpose:** Insert a single editorial-scale numerical billboard between
the hero and the first content section on the homepage. Renders the
Gig City "25 Gbps" claim at ~360px Fraunces, with three flanking
statistic columns (9,000 mi · 2010 · −55%) below.

**Time on Twitch:** ~20 minutes.

**Prerequisites:**
- Recipes 01 + 02 applied (provides Fraunces + cd-* color tokens).
- Local Docker stack running.

---

## Visual reference

Open `docs/mockups/gigcity/index.html` and scroll to the section
right after the hero. That's the target.

After this recipe applies on local, you'll see the same treatment at
`http://localhost:8090/` between the night-sky hero and "What is
example.org?".

---

## §1 — What's in the component

A new SDC component `byte_theme/components/cd-stat-billboard/`:

- `cd-stat-billboard.component.yml` — 14 props (the headline number,
  unit, eyebrow meta, claim, body, plus 3 sets of `statN_num` /
  `statN_unit` / `statN_label`). All required props have `examples`
  values — Canvas rejects components missing those (see §3 below).
- `cd-stat-billboard.twig` — markup with `<sup>` for the unit, `|raw`
  filter on the `claim` so `<em>` italics render through.
- `cd-stat-billboard.tailwind.css` — Fraunces typography rules
  (`opsz` 144, `SOFT` 30 for the big number; `SOFT` 70 for the
  italic em emphasis), `tabular-nums` everywhere a number appears,
  three-column responsive stats grid.

---

## §2 — Step by step

### Step 1 — Scaffold component files

```bash
mkdir -p themes/byte_theme/components/cd-stat-billboard
```

Drop the three files in. Source of truth is the committed copy:
- [`cd-stat-billboard.component.yml`](../themes/byte_theme/components/cd-stat-billboard/cd-stat-billboard.component.yml)
- [`cd-stat-billboard.twig`](../themes/byte_theme/components/cd-stat-billboard/cd-stat-billboard.twig)
- [`cd-stat-billboard.tailwind.css`](../themes/byte_theme/components/cd-stat-billboard/cd-stat-billboard.tailwind.css)

### Step 2 — Wire CSS import

Append to `themes/byte_theme/src/main.css` near the existing component
imports:

```css
@import "../components/cd-stat-billboard/cd-stat-billboard.tailwind.css";
```

### Step 3 — Rebuild + cache

```bash
make theme-build
make cr
```

### Step 4 — Force Canvas to discover the new SDC

Canvas auto-creates a `canvas.component.sdc.byte_theme.<id>` config
entity for every eligible SDC, but the discovery only fires on certain
events (recipe apply, install). Trigger it explicitly:

```bash
docker compose exec php drush php:eval '
  \Drupal::service(\Drupal\canvas\ComponentSource\ComponentSourceManager::class)->generateComponents();
  echo \Drupal::config("canvas.component.sdc.byte_theme.cd-stat-billboard")->get("active_version") . "\n";
'
```

The output is the 16-char component version hash. If empty, Canvas
rejected the component — check why:

```bash
docker compose exec php drush php:eval '
  $r = \Drupal::service(\Drupal\canvas\ComponentIncompatibilityReasonRepository::class)
    ->getReasons("sdc")["sdc.byte_theme.cd-stat-billboard"] ?? [];
  foreach ($r as $msg) echo "  - $msg\n";
'
```

Common rejection: a required prop without an `examples` value
(`Prop "X" is required, but does not have example value`). Add
`examples: ["…"]` to the prop in the component.yml and re-run from
Step 3.

### Step 5 — Insert the billboard into the homepage

Two ways, same effect:

1. **Recipe edit** — edit
   `recipes/gig_city_demo/content/canvas_page/home.yml` to
   include a new component entry right after the hero. See the diff in
   this commit. Reproducible via `make rebuild`.

2. **Live drush patch** — for Twitch demo, paste the inline snippet
   from §4 below into `drush php:eval` to mutate the running
   `canvas_page` entity.

### Step 6 — Cache rebuild + verify

```bash
make cr
curl -s http://localhost:8090/ | grep -c 'cd-billboard__num'
# Expect: ≥ 1
```

Open `http://localhost:8090/` — the "25 Gbps" billboard appears
between the hero and the "What is example.org?" section.

---

## §3 — Why required props need `examples` values

Canvas runs every SDC component through a strict validator before it
will create a `canvas.component.*` config entity. The rule:
**every required prop must have at least one `examples` value** so
Canvas can populate previews and content-template defaults.

Schema-level `default:` is honored at render time but does NOT satisfy
the validator. The fix is mechanical:

```yaml
properties:
  body:
    type: string
    title: Body paragraph
    default: "…"
    examples:                # ← add this
      - "…"
```

This is the most common reason a brand-new SDC silently fails to
register. Always run the rejection-reasons check (Step 4) on first
build.

---

## §4 — Live-patch snippet (for Twitch demo)

The `scripts/recipe-03-apply.php` file in this repo wraps this same
logic. To run it from Drush:

```bash
docker compose exec php drush php:eval '
  $page = reset(\Drupal::entityTypeManager()->getStorage("canvas_page")
    ->loadByProperties(["title" => "example.org — Home"]));
  $version = \Drupal::config("canvas.component.sdc.byte_theme.cd-stat-billboard")
    ->get("active_version");
  $comps = $page->get("components")->getValue();
  $bb_uuid = "c0d3b1ad-2603-5b11-9b04-2526bbf00001";
  $comps = array_values(array_filter($comps, fn($c) => ($c["uuid"] ?? "") !== $bb_uuid));
  $bb = [
    "uuid" => $bb_uuid,
    "parent_uuid" => null, "slot" => null,
    "component_id" => "sdc.byte_theme.cd-stat-billboard",
    "components_component_version" => $version,
    "inputs" => [/* … see scripts/recipe-03-apply.php for full payload */],
  ];
  $hero_uuid = "4bf4cfe2-4469-5d67-8119-ae1fa5851a81";
  $out = [];
  foreach ($comps as $c) { $out[] = $c; if (($c["uuid"] ?? "") === $hero_uuid) $out[] = $bb; }
  $page->set("components", $out)->save();
'
```

---

## §5 — File map

```
themes/byte_theme/components/cd-stat-billboard/cd-stat-billboard.component.yml  (NEW)
themes/byte_theme/components/cd-stat-billboard/cd-stat-billboard.twig           (NEW)
themes/byte_theme/components/cd-stat-billboard/cd-stat-billboard.tailwind.css   (NEW)
themes/byte_theme/src/main.css                                                  (+1 import)
themes/byte_theme/build/main.min.css                                            (rebuilt)
recipes/gig_city_demo/content/canvas_page/home.yml                        (+19 lines)
scripts/recipe-03-apply.php                                                     (NEW)
docs/RECIPE-03-BILLBOARD.md                                                     (NEW — this file)
```

---

## §6 — Verification

```bash
# SDC discovered
docker compose exec php drush php:eval '
  $d = \Drupal::service("plugin.manager.sdc");
  echo isset($d->getDefinitions()["byte_theme:cd-stat-billboard"]) ? "ok\n" : "missing\n";
'

# Component config registered
docker compose exec php drush php:eval '
  echo \Drupal::config("canvas.component.sdc.byte_theme.cd-stat-billboard")->get("active_version") . "\n";
'
# Expect: 16-char hex (e.g. 2438d72c758a38d7)

# Page renders the component
curl -s http://localhost:8090/ | grep -c 'cd-billboard__num'
# Expect: ≥ 1

# Visual check: open localhost:8090 — confirm
#   - massive Fraunces "25" with mono "Gbps" superscript
#   - copper-bracketed "Fact 01 · The Gig City" eyebrow
#   - italic claim with "first" and "fifteen years in" highlighted
#   - three stat columns separated by hairlines
```

---

## §7 — Staging propagation

Same as recipes 01 + 02: the SDC files + main.css + home.yml are all in
git. On staging redeploy, `fix-settings` rebuilds Tailwind, runs the
recipe (which re-applies home.yml), runs `drush cr` + Canvas's
`generateComponents()`, and the billboard appears.

If staging shows the billboard config as missing, manually trigger the
generator:

```bash
# from Portainer exec into the php container
drush php:eval '\Drupal::service(\Drupal\canvas\ComponentSource\ComponentSourceManager::class)->generateComponents();'
drush cr
```

---

## §8 — Rollback

```bash
git revert <recipe-03-commit-sha>
make theme-refresh
docker compose exec php drush recipe /var/www/html/recipes/gig_city_demo
make cr
```

---

## §9 — What's next

Recipe 04: the **river-timeline calendar** — replace the calendar Canvas
page with a vertical Tennessee River timeline (events as copper node-
dots on the river, cards sliding right on hover).

# Recipe 02 — Gig City hero block

**Purpose:** Replace the homepage's stock 6-component Byte hero (section
+ heading + text + group + 2 buttons) with a single custom SDC component
that renders the v4 mockup's "night sky over the Tennessee River"
treatment — animated fiber packets traveling across the Walnut Street
Bridge, Lookout Mountain silhouette behind, illuminated instrument-panel
spec card alongside.

**Time on Twitch:** ~25 minutes.

**Prerequisites:**
- Recipe 01 (`docs/RECIPE-01-BRANDING.md`) applied — provides the
  `--cd-*` color tokens and Fraunces font that this recipe references.
- Local Docker stack running, example.org recipe applied
  (homepage exists at `/`).

---

## Visual reference

What we're building: hero section of
[`docs/mockups/gigcity/index.html`](mockups/gigcity/index.html).

Result on local: open `http://localhost:8090/` after this recipe and
the entire hero is one component — dark gradient sky, animated
fiber-light dots crossing the bridge deck, fixed star field above the
mountain, glowing teal/blue spec card on the right.

---

## §1 — What an SDC component is, in one paragraph

Drupal Single Directory Components (SDC) are self-contained UI bundles:
one folder with a `.component.yml` schema (props + types), a `.twig`
template (markup), and one or more `.tailwind.css` files (styles). Byte
ships ~30 of them in `themes/byte_theme/components/`. Canvas auto-
discovers any new SDC under that path on `drush cr`. We add a new one
called `cd-hero` and reference it as `sdc.byte_theme.cd-hero` in
`recipes/gig_city_demo/content/canvas_page/home.yml`.

This pattern is recipe-friendly: the component is in git, the page
recipe references it, `make rebuild` reproduces the whole site.

---

## §2 — Step by step

### Step 1 — Scaffold the component folder

```bash
mkdir -p themes/byte_theme/components/cd-hero
```

Three files go in there:

- `cd-hero.component.yml` — props schema (eyebrow, headline, lede,
  CTAs, spec_title, spec_id) with defaults that match the v4 copy
- `cd-hero.twig` — markup with inline SVG for the bridge / mountain /
  river / fiber packets
- `cd-hero.tailwind.css` — all visual styling (gradient sky, star
  field, headline typography, spec card glassmorphic panel)

The full files live in this commit. Read them in the repo:
- [`cd-hero.component.yml`](../themes/byte_theme/components/cd-hero/cd-hero.component.yml)
- [`cd-hero.twig`](../themes/byte_theme/components/cd-hero/cd-hero.twig)
- [`cd-hero.tailwind.css`](../themes/byte_theme/components/cd-hero/cd-hero.tailwind.css)

### Step 2 — Wire the new CSS into the Tailwind bundle

Add one import to `themes/byte_theme/src/main.css` near the top:

```css
@import "../components/cd-hero/cd-hero.tailwind.css";
```

This pattern matches Byte's existing component imports
(`hero-blog.tailwind.css`, `navbar.tailwind.css`, etc.). The Tailwind
build picks it up on the next `make theme-build`.

### Step 3 — Rebuild Tailwind

```bash
make theme-build
```

### Step 4 — Cache rebuild for SDC discovery

```bash
make cr
```

After this, the new SDC plugin is registered. Verify:

```bash
docker compose exec php drush php:eval '$d = \Drupal::service("plugin.manager.sdc"); echo isset($d->getDefinitions()["byte_theme:cd-hero"]) ? "ok\n" : "missing\n";'
```

### Step 5 — Find Canvas's auto-generated component version hash

Canvas creates a `canvas.component.sdc.byte_theme.cd-hero` config entity
on cache rebuild and assigns it an `active_version` hash (16 hex
chars). You need that hash to reference the component from the page
recipe. Get it:

```bash
docker compose exec php drush php:eval 'echo \Drupal::config("canvas.component.sdc.byte_theme.cd-hero")->get("active_version") . "\n";'
```

Save the output. In this recipe it's `419d8a4db63231ca`. Yours may
differ if Canvas regenerates the schema.

### Step 6 — Update the homepage Canvas page

Two ways:

1. **Recipe edit + rebuild** (the canonical path — survives `make
   rebuild`). Edit
   `recipes/gig_city_demo/content/canvas_page/home.yml`. Replace
   the 6-component hero block (the section UUID
   `4bf4cfe2-…` plus its header_slot + group_slot children) with one
   `sdc.byte_theme.cd-hero` entry. Diff in this commit.

2. **Live page edit via drush** (faster for iterating on Twitch). Run
   the snippet in [`scripts/recipe-02-apply.php`](../scripts/recipe-02-apply.php)
   to replace the components on the running page entity:

   ```bash
   docker compose exec php drush php:script /path/to/scripts/recipe-02-apply.php
   ```

   Both result in the same on-disk state. Use option 1 for
   reproducibility, option 2 to demo the change instantly during the
   stream.

### Step 7 — Cache rebuild + verify

```bash
make cr
curl -s http://localhost:8090/ | grep -c 'cd-hero'   # expect ≥ 1
```

Open `http://localhost:8090/` and the hero is now the night-sky
treatment.

---

## §3 — How the animation works (quick tour)

The fiber packets in the bridge deck are pure SVG with `<animate>`
elements — no JS, no JS framework:

```twig
<circle cx="-100" cy="510" r="4">
  <animate attributeName="cx" from="-100" to="1540" dur="6s"
           begin="-1.5s" repeatCount="indefinite"/>
  <animate attributeName="opacity" values="0;1;1;0"
           keyTimes="0;0.1;0.9;1" dur="6s" begin="-1.5s"
           repeatCount="indefinite"/>
</circle>
```

Four packets at staggered `begin` offsets (`0s`, `-1.5s`, `-3s`,
`-4.5s`) traveling left-to-right. A second group renders blurred glow
trails behind each packet. `prefers-reduced-motion: reduce` halts the
pulse via the CSS `@media` block in `cd-hero.tailwind.css`.

The star field is a stack of `radial-gradient(1px 1px at X% Y%, …)`
backgrounds on the `::before` pseudo-element of the section — also
zero-cost.

---

## §4 — File map

```
themes/byte_theme/components/cd-hero/cd-hero.component.yml   (NEW)
themes/byte_theme/components/cd-hero/cd-hero.twig            (NEW)
themes/byte_theme/components/cd-hero/cd-hero.tailwind.css    (NEW)
themes/byte_theme/src/main.css                               (+1 import)
themes/byte_theme/build/main.min.css                         (rebuilt)
recipes/gig_city_demo/content/canvas_page/home.yml     (-77 +12 lines)
scripts/recipe-02-apply.php                                  (NEW — live patch)
docs/RECIPE-02-HERO.md                                       (NEW — this file)
```

---

## §5 — Verification

```bash
# 1. SDC plugin registered
docker compose exec php drush php:eval '
  $d = \Drupal::service("plugin.manager.sdc");
  echo isset($d->getDefinitions()["byte_theme:cd-hero"]) ? "ok\n" : "missing\n";
'
# Expect: ok

# 2. Canvas component config exists with a version hash
docker compose exec php drush php:eval '
  echo \Drupal::config("canvas.component.sdc.byte_theme.cd-hero")->get("active_version") . "\n";
'
# Expect: 16-char hex string (e.g. 419d8a4db63231ca)

# 3. Page renders the component
curl -s http://localhost:8090/ | grep -c 'cd-hero'
# Expect: ≥ 1

# 4. Visual check — open localhost:8090 and confirm:
#    - dark gradient sky background (not Limestone)
#    - "Built on the fiber that built the city." in Fraunces serif
#    - "fiber" in italic Signal Green with a glow underline
#    - Walnut Street Bridge silhouette across the lower third
#    - Animated green dots traveling left→right on the bridge deck
#    - Spec card on the right with "EPB Fiber · 25 Gbps" + 2010 badge
```

---

## §6 — Staging propagation

The SDC component files + main.css import + home.yml change all live in
git. On staging redeploy:

1. The `init` container clones the repo and copies `themes/byte_theme/`
   into the bind-mount volume.
2. `fix-settings` runs `npx tailwindcss --minify` — picks up the new
   `@import` and rebuilds `build/main.min.css`.
3. `fix-settings` also runs `drush recipe gig_city_demo`, which
   re-applies `home.yml` — now referencing `sdc.byte_theme.cd-hero`.
4. `drush cr` registers the new SDC; `canvas_post_update_*` (if any)
   creates the component config; the page renders with cd-hero.

Same flow as Recipe 01. No additional automation needed.

---

## §7 — Rollback

```bash
git revert <recipe-02-commit-sha>
make theme-refresh
docker compose exec php drush recipe /var/www/html/recipes/gig_city_demo
make cr
```

The recipe re-application restores the original 6-component hero from
the reverted `home.yml`.

---

## §8 — What's next

Recipe 03: the **billboard "25 Gbps"** stat callout — a new SDC
component `cd-stat-billboard` sandwiched between the hero and the
"What we do" section, displaying the editorial Gig City number with
three flanking stats (9,000 mi · 2010 · −55%).

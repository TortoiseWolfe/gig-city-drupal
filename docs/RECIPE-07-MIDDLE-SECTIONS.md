# Recipe 07 — Middle sections (07a / 07b / 07c / 07d)

**Purpose:** Skin the seven legacy middle sections of the homepage to
match the rest of the page (the Gig City visual language built in
Recipes 02 / 03 / 04 / 05 / 06). Replace flat text + bulleted lists
with themed SDC components that share the same eyebrow + Fraunces
heading + copper-accent vocabulary.

**Time on Twitch:** ~3 hours total, split across four sub-recipes.

**Prerequisites:** Recipes 01–06 applied.

---

## Visual reference

After all four sub-recipes apply, every section of the homepage
between the v4 hero+billboard+cascade (recipes 02/03/05) and the
mountain-ridgeline footer (recipe 06) shares the same drafting
eyebrow + Fraunces heading vocabulary. Screenshot:
`docs/mockups/gigcity/staging-screenshots/recipe-07-final-desktop.png`.

---

## §1 — Sub-recipe map

| # | Topic | New SDC | Sections affected | Anchors preserved |
|---|---|---|---|---|
| 07a | Themed text section | `cd-section` (3 variants) | What is example.org? · Hack Sessions · About | — |
| 07b | Mini-card grid + 4 new icons | `cd-mini-card-grid` | Programs · Workshops | `#programs` |
| 07c | Benefits grid | `cd-benefits-grid` | Why Join | `#benefits` |
| 07d | Pre-join CTA + master doc | `cd-prejoin-form` | Pre-join | `#contact` |

Anchor preservation matters: the hero CTA buttons in `cd-hero` link
to `#programs`, `#contact`, and `#benefits` is referenced by inbound
external links. Recipes 07b/07c/07d each write the original section's
UUID + `anchor_id` prop into the new SDC entry so existing fragment
links keep working.

---

## §2 — Component vocabulary (shared across 07a–07d)

Every middle-section SDC built in this recipe series uses the same
five visual elements:

1. **Eyebrow** — `· SECTION NN · TOPIC` in JetBrains Mono, 11px,
   `letter-spacing: 0.2em`, color Grid Teal, with a Bridge Copper
   bullet `::before`. Defined identically in `cd-section`,
   `cd-mini-card-grid`, `cd-benefits-grid`, `cd-prejoin-form`.

2. **Fraunces heading** — `clamp(32px, 3.6vw, 52px)`, weight 500,
   `font-variation-settings: "opsz" 96, "SOFT" 30`, with `<em>` italic
   in Grid Teal at SOFT 60.

3. **Copper accents** — bullets, dividers, button background, link
   underline-color all in Bridge Copper `#B87333`.

4. **Signal Green pulses** — only used for "live/now" indicators
   (the Pre-join card's onboarding pulse, hero spec card badges).

5. **`scroll-margin-top: 80px`** on every section root so anchored
   navigation under the sticky nav doesn't hide the eyebrow.

---

## §3 — Sub-recipe 07a — `cd-section`

A reusable themed text section. Three variants:
- `default` — paper background, no border
- `wide` — same but with extra vertical padding
- `accent` — subtle Grid Teal–tinted panel (`rgba(13,115,119,0.04)`)
  with a hairline border and rounded corners

Applied to:
- **What is example.org?** — `default`, eyebrow "Section 03 ·
  The co-op", heading "What is *example.org?*"
- **Hack Sessions** — `default`, eyebrow "Section 06 · Open coworking"
- **About** — `accent`, eyebrow "Section 09 · Behind the co-op",
  heading "About *example.org*"

The `body` prop accepts arbitrary HTML; `<a>` gets a Grid Teal color
and Bridge Copper underline (`text-underline-offset: 4px`). `<strong>`
gets Fiber Blue weight 600.

Sibling-divider rule (`.cd-section + .cd-section::before`) renders a
copper node-dot at the boundary between consecutive sections.

### 07a-bis — `cd-prose` (the WYSIWYG twin, #198)

the client (2026-07-01) asked for a rich-text/WYSIWYG editor instead of
raw-HTML boxes. `cd-section`'s `body` is a plain-string prop → the Canvas
editor shows a raw-HTML **textarea**. `cd-prose` is an identical component
whose `body` is a Canvas **rich-text** prop (`contentMediaType: text/html`
+ `x-formatting-context: block`) → the editor shows the **CKEditor5
toolbar**, like the stock `byte_theme.text` component.

- **Same look, zero new CSS.** `cd-prose.twig` emits the *same*
  `.cd-section` markup, so all of `cd-section.tailwind.css` (typography,
  spacing, and the `.cd-section + .cd-section` divider dots) applies to a
  `cd-prose` block unchanged. A `cd-prose` and a `cd-section` sitting next
  to each other still get the divider (adjacency matches on the shared
  class).
- **When to use which.** Rich text (`canvas_html_block`) allows only prose
  tags — `<p> <a> <em> <strong> <u> <br> <ul> <ol> <li>`. It **strips**
  `<h2>`–`<h6>`, `<div>`, `<section>` at render. So:
  - **prose → `cd-prose`** (paragraphs, links, lists — the editor-facing
    default; 25 of the 28 recipe instances).
  - **layout-in-content → `cd-section`** (its plain-HTML body is the
    deliberate escape hatch). Only 3 instances need it: the `/services`
    "Other Potential Services" `<div class="cd-services-grid">` +
    `<section>`/`<h4>` catalog and its `<h3>` support heading, and the
    `/what-is-open-source` `<h3>` FAQ. Better long term: model those two
    as first-class components (grid, FAQ) so they stop smuggling layout
    through a text field — tracked in #198.
- **Migration** (recipe YAMLs + `post_install.php` §12): a prose-bodied
  `cd-section` instance moves to `cd-prose` with its `body` reshaped from a
  bare string to `{value, format: canvas_html_block}` (the editor widget
  only rehydrates from the map) and its `component_version` repinned to
  cd-prose's active hash. Idempotent; classification is by body tag content.

---

## §4 — Sub-recipe 07b — `cd-mini-card-grid` + 4 icons

Up to 4 small icon-cards in a `grid-template-columns: repeat(auto-fit,
minmax(220px, 1fr))` grid. Each card = icon + Fraunces title + sans
subhead + copper arrow. Hover lifts the card and turns the arrow Grid
Teal.

**4 new icon SVGs** added to `themes/byte_theme/icons/cd/`:
- `penguin-circuit.svg` — Linux penguin atop circuit traces
- `drupal-drop.svg` — Druplicon water-drop silhouette
- `cloud-self-hosted.svg` — cloud tethered to a server rack
- `podium-bridge.svg` — speaker at podium atop a Walnut Street truss

Applied to:
- **Programs** (`#programs` preserved): Facilitator Bank
  (handshake-bridge), Let's Learn Linux (penguin-circuit)
- **Workshops**: Basic Drupal (drupal-drop), Nextcloud
  (cloud-self-hosted), Intro to Open Source (open-fiber), Tech for
  Leaders (podium-bridge)

---

## §5 — Sub-recipe 07c — `cd-benefits-grid`

4-column grid styled as a smaller cousin of `cd-stat-billboard`:
mono `01..04` tracking number in copper + Fraunces label in Fiber
Blue + sans tagline. Top hairline above the grid. Collapses to 2-up
at <900px and 1-up at <480px.

Applied to **Why Join** (`#benefits` preserved):
- 01 You Control · 02 Members Decide · 03 Co-op Pricing · 04 Local Talent

---

## §6 — Sub-recipe 07d — `cd-prejoin-form`

Markup-only call-to-action. Two-column grid: left side has the
eyebrow + Fraunces heading + intro; right side is an illuminated
spec-card-style panel with:
- A Signal Green pulsing "ONBOARDING MEMBERS · Q2 2026" status row
- A mono "YOUR EMAIL" label
- An email input with a Bridge Copper "Pre-join →" button (form has
  `onsubmit="event.preventDefault();"` — not wired to a live webform
  module yet)
- A fineprint reassurance line

Applied to **Pre-join** (`#contact` preserved). Future recipe will
swap the markup-only `<form>` for a Drupal webform when the contact
flow is wired.

---

## §7 — Step by step (per sub-recipe)

Same pattern across 07a–07d. Worked example using 07b:

```bash
mkdir -p themes/byte_theme/components/cd-mini-card-grid

# Drop in component.yml + twig + tailwind.css (committed)

cat >> themes/byte_theme/src/main.css <<'EOF'
@import "../components/cd-mini-card-grid/cd-mini-card-grid.tailwind.css";
EOF

make theme-build
make cr

# Trigger Canvas SDC discovery + grab version hash
docker compose exec php drush php:eval '
  \Drupal::service(\Drupal\canvas\ComponentSource\ComponentSourceManager::class)->generateComponents();
  echo \Drupal::config("canvas.component.sdc.byte_theme.cd-mini-card-grid")->get("active_version") . "\n";
'

# Apply to the running Canvas page (preserves UUID + anchor_id)
# Full snippet in scripts/recipe-07b-apply.php (or inline drush php:eval)

# Mirror the same change into recipes/gig_city_demo/content/canvas_page/home.yml

git commit -m "feat(brand): recipe 07b — cd-mini-card-grid + Programs/Workshops + 4 icons"
```

---

## §8 — Gotcha: empty `examples` arrays break Canvas

Recipe 07b's `cd-mini-card-grid` has 4 card slots, but only the first
needs to be filled. My initial schema declared the c2/c3/c4 props
with `default: ""` AND `examples: [""]`. Canvas threw:

```
Drupal\canvas\PropSource\StaticPropSource::withValue called with
invalid value for field type field_item:string.
```

The fix: for **optional** string props, omit the `examples` field
entirely and rely on the default value alone. Required props still
need an example.

This pairs with the existing CLAUDE.md gotcha "Canvas SDC components
need `examples` on every required prop" — together they cover both
edges: required props need examples; optional props with empty
defaults must NOT have empty-string examples.

---

## §9 — File map (all four sub-recipes)

```
themes/byte_theme/components/cd-section/{component.yml,twig,tailwind.css}        (07a)
themes/byte_theme/components/cd-mini-card-grid/{component.yml,twig,tailwind.css} (07b)
themes/byte_theme/components/cd-benefits-grid/{component.yml,twig,tailwind.css}  (07c)
themes/byte_theme/components/cd-prejoin-form/{component.yml,twig,tailwind.css}   (07d)

themes/byte_theme/icons/cd/penguin-circuit.svg          (07b)
themes/byte_theme/icons/cd/drupal-drop.svg              (07b)
themes/byte_theme/icons/cd/cloud-self-hosted.svg        (07b)
themes/byte_theme/icons/cd/podium-bridge.svg            (07b)

themes/byte_theme/src/main.css                          (+4 imports)
themes/byte_theme/build/main.min.css                    (rebuilt artifact)
recipes/gig_city_demo/content/canvas_page/home.yml (replaced 7 section trees)
docs/RECIPE-07-MIDDLE-SECTIONS.md                       (this file)
```

---

## §10 — Verification

```bash
# All four SDCs registered
docker compose exec php drush php:eval '
  $d = \Drupal::service("plugin.manager.sdc")->getDefinitions();
  foreach (["cd-section","cd-mini-card-grid","cd-benefits-grid","cd-prejoin-form"] as $n) {
    echo "byte_theme:$n: " . (isset($d["byte_theme:$n"]) ? "ok" : "MISSING") . "\n";
  }
'

# All four Canvas component configs have version hashes
docker compose exec php drush php:eval '
  foreach (["cd-section","cd-mini-card-grid","cd-benefits-grid","cd-prejoin-form"] as $n) {
    echo "$n: " . (\Drupal::config("canvas.component.sdc.byte_theme.$n")->get("active_version") ?: "EMPTY") . "\n";
  }
'

# Anchors preserved
curl -s http://localhost:8090/ | grep -oE 'id="(programs|benefits|contact)"' | sort -u
# Expect: 3 lines

# Programs no longer renders <ul>; renders cd-mcg__card instead
curl -s http://localhost:8090/ | grep -A2 'id="programs"' | grep -E 'cd-mcg__card|<ul' | head
# Expect: cd-mcg__card present, no <ul>

# Pre-join has the email input
curl -s http://localhost:8090/ | grep -oE 'cd-pjf__btn|name="email"' | sort -u
```

---

## §11 — Staging propagation

Same as recipes 01–06: every artifact lives in git. On staging
redeploy, `fix-settings` rebuilds Tailwind, runs the recipe (which
re-applies `home.yml`), and Canvas's `generateComponents()` registers
the four new SDCs.

---

## §12 — Rollback

```bash
git revert <recipe-07a-sha> <recipe-07b-sha> <recipe-07c-sha> <recipe-07d-sha>
make theme-refresh
docker compose exec php drush recipe /var/www/html/recipes/gig_city_demo
make cr
```

Restores the original 7 stock-Byte section trees.

---

## §13 — What's next

The homepage is now visually consistent end-to-end. Future work:

- **Pre-join wiring** — replace `cd-prejoin-form`'s markup `<form>`
  with a real Drupal webform submission. Persist submissions to a
  webform table, send confirmation email, optional Mailchimp/Buttondown
  sync.
- **Calendar live data** — replace the hand-edited `cd-calendar-river`
  props with a View block reading from a real `event` content type
  (Smart Date + Feeds module — separate plan documented in earlier
  emails).
- **Apply same vocabulary to sub-pages** — every `/programs/*` and
  `/workshops/*` Canvas page should adopt the same eyebrow + Fraunces
  heading pattern (currently they use stock Byte styling).
- **the client's brand assets** — when the final logo lands in
  `assets/branding/logo*.svg`, replace the placeholders.

# Recipe 05 — Custom Gig City icon set + 3-card cascade

**Purpose:** Replace the homepage's stock list-of-headings layout with a
purpose-built 3-card asymmetric cascade ("data flowing down the
bridge"), each card headed by a hand-drawn Gig City-specific SVG
icon — Walnut Street Bridge truss, fiber-optic cable cross-section,
Moccasin Bend river loop. Plus 5 more icons drawn for future use
(Lookout Mountain, open-source padlock with fiber strand, handshake
over bridge, signal waves from Lookout, smart-grid switch).

**Time on Twitch:** ~40 minutes (8 SVGs + 1 SDC component + 1 page edit).

**Prerequisites:** Recipes 01–04 applied.

---

## Visual reference

`docs/mockups/gigcity/index.html` "Section 02 — What we do."
After this recipe, the same treatment renders on
`http://localhost:8090/` between the "25 Gbps" billboard and the
"What is example.org?" content section.

---

## §1 — Why custom icons matter

The design doc §6 lists 8 specific icons. Each one references a real
Gig City thing — not a generic tech glyph:

| Icon | What it depicts | Used for |
|---|---|---|
| `walnut-street-truss.svg` | The 1890 Warren-truss pedestrian bridge silhouette | Programs (long-form, structural) |
| `fiber-optic-cross-section.svg` | EPB fiber cable cross-section feeding into a terminal prompt | Workshops (learning to use the network) |
| `moccasin-bend.svg` | Tennessee River U-loop visible from Lookout Mountain | Hack Sessions (community gathering at the heart of the city) |
| `lookout-mountain.svg` | Flat-topped escarpment with sandstone cliff drop | Calendar / overview |
| `open-fiber.svg` | Unlocked padlock with fiber-light strand | Open Source / sponsors |
| `handshake-bridge.svg` | Handshake clasp over Walnut Street truss span | Sponsors / partnerships |
| `signal-from-lookout.svg` | Antenna mast atop Lookout Mountain emitting waves | Contact / reach |
| `smart-grid-switch.svg` | EPB substation node that cut outages 55% | Infrastructure / member sites |

All 8 follow the same conventions:
- 64×64 viewBox
- 1.6px stroke, square joins for engineering feel
- `stroke="currentColor"` so they inherit Fiber Blue from `--font-*`
  context — re-color via CSS without touching the SVG
- Selective fills in Signal Green (`#7AB648`) for "active/lit/community"
  states and Bridge Copper (`#B87333`) for highlights
- No external deps, no scripts

Files live under `themes/byte_theme/icons/cd/`.

---

## §2 — The cd-feature-grid SDC component

`themes/byte_theme/components/cd-feature-grid/`:

- `cd-feature-grid.component.yml` — section eyebrow + heading + intro
  + 6 props × 3 cards = 18 props total. Every required prop has
  `examples` (Recipe 03 §3 gotcha avoidance).
- `cd-feature-grid.twig` — single Twig loop using
  `attribute(_context, 'cN_…')` to pull each card's props. Loads the
  icon SVG inline via `{{ source('@byte_theme/icons/cd/' ~ icon ~ '.svg') }}`
  so the SVG can inherit `currentColor` from the surrounding
  `.cd-fg__icon` style.
- `cd-feature-grid.tailwind.css` — 12-column grid with the 3 cards at
  `grid-column: 1 / span 5`, `5 / span 5`, `8 / span 5`, plus
  `transform: translateY(0 / 48 / 96px)` for the cascade. Hover
  lifts each card by 6px and adds the Grid Teal halo.

---

## §3 — Step by step

### Step 1 — Draw the 8 icons

```bash
mkdir -p themes/byte_theme/icons/cd
```

Drop each `.svg` file in. The committed copies are good references —
they all use the same viewBox + stroke conventions described in §1
above.

### Step 2 — Scaffold the SDC component

```bash
mkdir -p themes/byte_theme/components/cd-feature-grid
```

Drop `.component.yml`, `.twig`, `.tailwind.css` from this commit.

### Step 3 — Wire CSS import

Append to `themes/byte_theme/src/main.css`:

```css
@import "../components/cd-feature-grid/cd-feature-grid.tailwind.css";
```

### Step 4 — Rebuild + register

```bash
make theme-build
make cr
docker compose exec php drush php:eval '
  \Drupal::service(\Drupal\canvas\ComponentSource\ComponentSourceManager::class)->generateComponents();
  echo \Drupal::config("canvas.component.sdc.byte_theme.cd-feature-grid")->get("active_version") . "\n";
'
```

If the version comes back empty, check rejection reasons (per Recipe
03 §3).

### Step 5 — Insert on the homepage

Two ways:

1. **Recipe edit** — append a `sdc.byte_theme.cd-feature-grid` entry
   to `recipes/gig_city_demo/content/canvas_page/home.yml`
   right after the "25 Gbps" billboard. See diff in this commit.

2. **Live drush patch** — run the inline snippet from
   `scripts/recipe-05-apply.php`.

### Step 6 — Verify

```bash
make cr
curl -s http://localhost:8090/ | grep -c 'cd-fg__card--'
# Expect: 3
```

Visual check at `http://localhost:8090/`:
- Section 02 between billboard and content
- Three cards in a diagonal cascade (top-left, dropped-middle, dropped-right)
- Walnut Street truss / fiber cross-section / Moccasin Bend icons in
  Fiber Blue at 60×60
- Drafting ID at top-left of each card in mono
- Copper node-dot at top-right
- Hover: lift, Grid Teal halo, copper underline on link tightens

---

## §4 — UUID gotcha

Drupal Canvas validates component UUIDs as RFC-4122 (8-4-4-4-12 hex,
36 chars total, only `0-9a-f`). My first attempt used the literal
string `feature` in the UUID, which failed silently with a generic
"can not insert" error. Use a proper UUID like
`fea1cda4-7e1e-5acb-9d04-fea1da505501`.

Validate before saving:

```php
\Drupal\Component\Uuid\Uuid::isValid($uuid);
```

---

## §5 — File map

```
themes/byte_theme/icons/cd/walnut-street-truss.svg          (NEW)
themes/byte_theme/icons/cd/fiber-optic-cross-section.svg    (NEW)
themes/byte_theme/icons/cd/moccasin-bend.svg                (NEW)
themes/byte_theme/icons/cd/lookout-mountain.svg             (NEW)
themes/byte_theme/icons/cd/open-fiber.svg                   (NEW)
themes/byte_theme/icons/cd/handshake-bridge.svg             (NEW)
themes/byte_theme/icons/cd/signal-from-lookout.svg          (NEW)
themes/byte_theme/icons/cd/smart-grid-switch.svg            (NEW)
themes/byte_theme/components/cd-feature-grid/cd-feature-grid.component.yml  (NEW)
themes/byte_theme/components/cd-feature-grid/cd-feature-grid.twig           (NEW)
themes/byte_theme/components/cd-feature-grid/cd-feature-grid.tailwind.css   (NEW)
themes/byte_theme/src/main.css                              (+1 import)
themes/byte_theme/build/main.min.css                        (rebuilt)
recipes/gig_city_demo/content/canvas_page/home.yml    (+27 lines)
scripts/recipe-05-apply.php                                 (NEW)
docs/RECIPE-05-ICONS.md                                     (NEW — this file)
```

---

## §6 — Rollback

```bash
git revert <recipe-05-commit-sha>
make theme-refresh
docker compose exec php drush recipe /var/www/html/recipes/gig_city_demo
make cr
```

---

## §7 — What's next

Recipe 06: override the footer Twig template with the actual Lookout
Mountain ridgeline silhouette (flat plateau + sandstone cliff drop on
the east face) using the same SVG geometry that the v4 mockup uses,
plus a "Built on the Gig City ≣" stamp. That closes out v4 parity.

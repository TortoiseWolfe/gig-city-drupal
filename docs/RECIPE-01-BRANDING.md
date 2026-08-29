# Recipe 01 — Brand the Byte theme as gigcity

**Purpose:** Take the stock dark-mode Byte template and turn it into the
example.org "Gig City" brand using only the three CSS files
that Byte officially supports for customization.

**Time on Twitch:** ~15 minutes start-to-finish.

**Prerequisites:**
- Local Docker stack running (`make up`)
- Drush available (`docker compose exec php drush --version`)
- Repo cloned and `themes/byte_theme/` is bind-mounted (default)

**What we're NOT doing in this recipe:**
- No Drupal module changes
- No Canvas component edits
- No `composer require`
- No recipe YAMLs
- No staging deploy (that comes for free — `fix-settings` rebuilds CSS
  on every staging redeploy because of these same source files in git)

**What we ARE changing:** three files inside `themes/byte_theme/src/`
plus one rebuild of `build/main.min.css`. All four are bind-mounted +
committed to git, so changes are live the instant the container reads
them and Drupal's cache is rebuilt.

This is the recipe the client can follow on the Twitch stream. Run the
commands; type the file content; rebuild; refresh the browser.

---

## Visual reference

What we're building:
[`docs/mockups/gigcity/index.html`](mockups/gigcity/index.html)

What we started from: stock Byte (dark-mode SaaS template, Roboto, oklch
blue/orange palette, radius `0.5rem`).

What we're using as the source of truth: the design doc at
`the project brief (not published)` §2 (palette) +
§3 (typography). Everything in this recipe traces back to that doc.

---

## §1 — Why Byte's three-file customization model

Byte (the Drupal theme that ships with Drupal CMS v2's "Byte" template)
has a [`CUSTOMIZING.md`](../themes/byte_theme/CUSTOMIZING.md) that says:
**don't subtheme Byte**. It's tightly coupled to its template and gives
you no backwards-compat guarantees.

What it tells you to do instead:

> "To change the fonts or colors, copy the `src/theme.css` and
> `src/fonts.css` files to the web root, so that `theme.css` and
> `fonts.css` are sitting next to `index.php`."

We do something slightly different that survives Wodby's container
rebuild AND a Byte upgrade: **edit the bind-mounted source files in
`themes/byte_theme/src/` directly.** That's already where Byte reads
them from, and the bind mount + git make them durable across any deploy.

The 3 files that own all branding:

| File | Owns |
|---|---|
| `themes/byte_theme/src/theme.css` | Color tokens (shadcn/ui slots) + typography stack + radius + shadows |
| `themes/byte_theme/src/fonts.css` | Font `@font-face` / `@import` declarations |
| `themes/byte_theme/src/main.css` | Body-level overrides, headings family, grain, selection |

After editing those, **rebuild**: Byte's compiled output is
`build/main.min.css` — Tailwind processes `main.css` through
`@import "tailwindcss"` and writes the bundle there. We rebuild via:

```bash
make theme-build   # documented in §6 below
```

---

## §2 — The Gig City color palette

Source: design doc §2.1 + §2.2.

| Token | Hex | Role |
|---|---|---|
| `--cd-fiber-blue` | `#0A4D8C` | Primary — Walnut Street Bridge blue, EPB fiber |
| `--cd-grid-teal` | `#0D7377` | Secondary — links, smart-grid switches |
| `--cd-signal-green` | `#7AB648` | Highlights, success, fiber light |
| `--cd-bridge-copper` | `#B87333` | Warm accent — CTAs, urgency |
| `--cd-river-slate` | `#2C3E50` | Body text, ink |
| `--cd-mountain-fog` | `#ECF0F1` | Light card surfaces in dark sections |
| `--cd-limestone` | `#F5F1EB` | Page background — warm off-white |
| `--cd-deep-current` | `#1A252F` | Footer, dark blocks |

These map onto Byte's shadcn/ui semantic slots
(`--background`, `--foreground`, `--primary`, `--secondary`, `--accent`,
`--card`, `--border`, etc.) inside `theme.css`. The mapping is in the
file — read [`themes/byte_theme/src/theme.css`](../themes/byte_theme/src/theme.css)
to see which gigcity token feeds which Byte slot.

**Why this palette over a stock blue/orange:** Gig City is The Gig
City. The blue is *Walnut Street Bridge blue*, the green is *fiber
light*, the copper is the *patina on the bridge ironwork*. Each token
has a specific Gig City referent, not a Pantone fashion choice.

---

## §3 — Typography

Source: design doc §3.

| Stack | Use | Notes |
|---|---|---|
| `--font-sans` → **Inter** | Body, UI, buttons | Open-source, geometric, neutral |
| `--font-serif` → **Fraunces** | H1, H2 (editorial) | Variable axis: `opsz` + `SOFT` for personality |
| `--font-mono` → **JetBrains Mono** | Code, technical labels | Open-source, IDE-tested |

All three load from [Bunny Fonts](https://fonts.bunny.net) — the
privacy-respecting, GDPR-friendly Google Fonts mirror. No cookies, no
logging. Byte's `fonts.css` originally `@font-face`'d Roboto from
local `.woff2` files; we replace it with a single `@import url()` since
Bunny serves variable fonts directly with `display=swap`.

**Why Fraunces specifically for headings:** It's a contemporary serif
with optical sizing (`opsz`) and a `SOFT` axis that lets the same font
feel sharper at body size and curvier at billboard size. The h1 setting
`font-variation-settings: "opsz" 144, "SOFT" 30` is what makes the hero
headline look hand-crafted, not template-default.

Italic emphasis inside headings (`<em>` inside `<h1>` / `<h2>`) gets
`SOFT` 60 + Grid Teal — softer curves, secondary color. That's the
"editorial" gesture from the design doc.

---

## §4 — Step by step

### Step 1 — Confirm the stack is up

```bash
make up
docker compose ps
# Expect: gigcity-digital_php, _crond, _mariadb, _nginx all running
```

If `_nginx` is missing (port collision with another local Drupal),
override the port:

```bash
DRUPAL_PORT=8090 docker compose up -d nginx
# Then visit http://localhost:8090
```

### Step 2 — Edit `theme.css`

Open `themes/byte_theme/src/theme.css` in your editor. Replace
the `:root { … }` block with the Gig City tokens.

**The full final file** is committed in this repo — copy from there:
[`themes/byte_theme/src/theme.css`](../themes/byte_theme/src/theme.css)

Key blocks (in order):

1. Brand palette — 8 `--cd-*` custom properties (the named hex above)
2. Semantic mapping — assigns each `--cd-*` to a Byte slot
   (`--primary`, `--background`, etc.)
3. Typography stack — three `--font-*` properties pointing at
   Inter / Fraunces / JetBrains Mono
4. Radius + shadows — leave Byte's defaults; only `--radius` reduced
   from `0.5rem` → `0.375rem` for sharper card corners

### Step 3 — Edit `fonts.css`

Open `themes/byte_theme/src/fonts.css`. Replace the entire Roboto
`@font-face` block with one Bunny Fonts `@import`:

```css
@import url("https://fonts.bunny.net/css?family=fraunces:400,500,600,700,800,900|inter:400,500,600,700,800|jetbrains-mono:400,500,600&display=swap");
```

The full final file is in the repo:
[`themes/byte_theme/src/fonts.css`](../themes/byte_theme/src/fonts.css)

### Step 4 — Edit `main.css`

This is the trickiest of the three because we're appending into Byte's
`@layer base { … }` block, not replacing it. Three additions:

1. **Body-level**: `font-feature-settings` (ligatures, stylistic sets) +
   `position: relative` (anchor for the grain overlay)
2. **`body::before`**: a fixed-position SVG noise overlay at 5% opacity,
   `mix-blend-mode: multiply`. Inline `data:image/svg+xml` data URI so
   no extra HTTP request, no asset to ship.
3. **`::selection`**: Signal Green on Deep Current. The small detail
   that says "designed."
4. **`h1` / `h2` overrides**: keep Byte's existing `@apply text-…`
   sizing classes, **add** `font-family: var(--font-serif)`,
   `font-variation-settings`, letter-spacing, line-height. Plus an
   `h1 em, h2 em` rule for editorial italic emphasis.

The full diff is in this commit. You can see the exact lines added
inside `@layer base { … }` in the repo's
[`themes/byte_theme/src/main.css`](../themes/byte_theme/src/main.css)
under the comment marker `example.org — Gig City editorial layer`.

### Step 5 — Rebuild Tailwind CSS

The compiled bundle is `build/main.min.css`. Rebuild it:

```bash
make theme-build
```

That target is added to the Makefile in this recipe (see §6 below).
What it runs under the hood:

```bash
docker run --rm -v "$(pwd)/themes/byte_theme:/work" -w /work \
  node:20-alpine sh -c "npm install --silent && \
  npx tailwindcss --input ./src/main.css --minify --output ./build/main.min.css"
```

Why a one-off `node:20-alpine` container instead of running inside
`php`: the Wodby PHP image doesn't ship Node. `node:20-alpine` is
~50 MB, fast to pull, and writes back to the bind mount.

### Step 6 — Clear Drupal's CSS aggregation cache

```bash
make cr   # short for: docker compose exec php drush cr
```

Drupal aggregates CSS into `sites/default/files/css/css_*.css` with
hashed filenames. Until cache rebuild, the browser may keep loading
the *old* aggregated bundle even though `theme.css` and
`build/main.min.css` are already updated on disk. `drush cr` invalidates
the aggregate and writes new hashed files on the next page load.

### Step 7 — Verify in the browser

Open `http://localhost:8080` (or your override port). What you should see:

- Page background warm off-white (Limestone), not pure white
- Hero "example.org" title in Fraunces serif (curved, with
  visible terminals on the C and g)
- Section headings (Programs, Workshops, Hack Sessions, Why Join,
  About) all in Fraunces serif at large scale
- Buttons in Fiber Blue + Bridge Copper instead of generic blue/orange
- Body text in Inter
- Section dividers tinted blue at low alpha (existing Byte styling
  inheriting our `--border`)
- Subtle grain texture across the page (look closely at flat areas)

If headings still render in a sans-serif, hard-refresh the browser
(`Ctrl+Shift+R`) — your browser cached the old aggregated bundle.

---

## §5 — Verification commands

Run these to confirm everything is in place:

```bash
# theme.css contains the Gig City palette
grep -c "0A4D8C\|0D7377\|7AB648\|B87333\|F5F1EB\|1A252F" \
  themes/byte_theme/src/theme.css
# Expect: 6 or more

# fonts.css points at Bunny Fonts
grep "fonts.bunny.net" themes/byte_theme/src/fonts.css
# Expect: one @import line

# main.css has the editorial layer marker
grep -c "Gig City editorial layer" themes/byte_theme/src/main.css
# Expect: 1

# Compiled bundle was rebuilt after edits
ls -la themes/byte_theme/build/main.min.css
# Expect: mtime later than your edits to src/

# Local site is reachable + serving theme.css
curl -sI http://localhost:8080/themes/contrib/byte_theme/src/theme.css \
  | head -1
# Expect: HTTP/1.1 200 OK
```

---

## §6 — Makefile targets added by this recipe

Two new targets land in the [Makefile](../Makefile) so you and the client
don't have to remember the long Docker invocations:

```make
# Rebuild Byte theme's compiled CSS bundle.
# Runs Tailwind in a one-off node container against the bind-mounted
# theme directory. ~10 seconds.
theme-build:
	docker run --rm -v "$(PWD)/themes/byte_theme:/work" -w /work \
		node:20-alpine sh -c "npm install --silent 2>&1 | tail -1 && \
		npx tailwindcss --input ./src/main.css --minify --output ./build/main.min.css"

# Drupal cache rebuild — short form for daily use.
cr:
	docker compose exec php drush cr

# Combined: edit-rebuild-clear cycle. Use after editing theme.css,
# fonts.css, main.css, or any component .twig that affects markup.
theme-refresh: theme-build cr
	@echo "Refresh the browser with Ctrl+Shift+R"
```

After this recipe lands, the everyday flow is:

```bash
# Edit a CSS file in themes/byte_theme/src/
make theme-refresh
# Hard-refresh browser
```

---

## §7 — How this propagates to staging + production

You don't run anything extra. The bind-mount + git is all there is.

When the staging redeploy fires (`./scripts/portainer-deploy.sh
redeploy`), the `fix-settings` service in `compose.staging.yaml` runs:

```bash
cd /var/www/html/web/themes/contrib/byte_theme
npm install --silent
npx tailwindcss --input ./src/main.css --minify --output ./build/main.min.css
drush cr
```

That's the same two commands as `make theme-refresh`, just inside the
staging container. So once you `git push` your edits to `main`, the
next staging redeploy has the new theme. Same path for production via
`compose.production.yaml`.

This is by design: the brand work lives in three CSS files in git,
not in some external design tool, and the same recipe runs locally,
on staging, on production.

---

## §8 — What changed in this commit (file map)

```
themes/byte_theme/src/theme.css       # full rewrite — Gig City tokens
themes/byte_theme/src/fonts.css       # full rewrite — Bunny Fonts @import
themes/byte_theme/src/main.css        # additions in @layer base { }
themes/byte_theme/build/main.min.css  # rebuilt artifact (committed)
Makefile                              # +theme-build, +cr, +theme-refresh
docs/RECIPE-01-BRANDING.md            # this file
```

**No other files touched.** No recipe YAMLs, no Canvas changes, no
modules. This recipe is intentionally narrow so it's easy to revert
(`git revert`) if the client wants to iterate.

---

## §9 — Next recipes (not in this commit)

Sequential build-up. Each one a separate Twitch episode.

- **Recipe 02 — Gig City hero block.** Convert the homepage hero
  Canvas component to render the night-sky-over-the-bridge treatment
  (animated fiber packets + Lookout Mountain silhouette). SVG inlined
  in a new SDC component `byte_theme/components/cd-hero/`.
- **Recipe 03 — Billboard "25" block.** Add a Canvas-embeddable
  "stat callout" component for the Gig City number treatment.
- **Recipe 04 — River-timeline calendar.** Replace the calendar page
  Canvas layout with the river-timeline pattern (vertical Tennessee
  River as connector, events as nodes on it). Depends on calendar
  module recipe (separate plan).
- **Recipe 05 — Custom icon set.** Replace Phosphor icon usages in
  homepage feature cards with our 8 custom Gig City icons (Walnut
  Street truss, fiber cable cross-section, Moccasin Bend river loop,
  etc.) per design doc §6.
- **Recipe 06 — Mountain ridgeline footer.** Add the actual Lookout
  Mountain silhouette SVG to the footer template.

Each future recipe gets its own `docs/RECIPE-NN-*.md` doc following
this same structure.

---

## §10 — Rollback

If the client wants to walk it back:

```bash
git revert <commit-sha-of-recipe-01>
make theme-refresh
```

That returns `theme.css`, `fonts.css`, `main.css`, and
`build/main.min.css` to their pre-recipe state. Local site reverts
on the next `drush cr`. Staging reverts on the next redeploy after
the revert lands on `main`.

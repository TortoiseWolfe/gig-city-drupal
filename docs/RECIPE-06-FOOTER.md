# Recipe 06 — Mountain ridgeline footer

**Purpose:** Repaint the existing Byte footer in Gig City colors, stamp
the Lookout Mountain ridgeline silhouette across the top edge of the
footer region, and append a "Built on the Gig City · ≡ · EPB Fiber"
stamp at the bottom. CSS-only — no Twig overrides, no SDC
modifications.

**Time on Twitch:** ~15 minutes.

**Prerequisites:** Recipes 01–05 applied (especially 01 for the
Gig City color tokens).

---

## Visual reference

`docs/mockups/gigcity/index.html` — the `.footer` section. After
this recipe, every page on `http://localhost:8090/` ends with the
mountain-ridgeline silhouette + Gig City stamp.

---

## §1 — Why CSS-only (no SDC change)

The footer markup comes from Byte's `footer` SDC + Canvas's PageRegion
config. Modifying either would either:
- Break Byte's "don't subtheme" rule (`themes/byte_theme/CUSTOMIZING.md`)
- Affect every other Byte-using site
- Require updating the page region config in the canvas_page recipe

CSS-only is the clean alternative. Everything lives in one file:
`themes/byte_theme/src/cd-footer-skin.css`. We hook into the
`.region-footer` wrapper class Byte already emits and stamp the
ridgeline + stamp via pseudo-elements.

---

## §2 — How the ridgeline is drawn

Inline SVG as a `data:image/svg+xml` background-image on
`.region-footer`. Two layers:

1. `.region-footer { background-image: ... }` — the silhouette
   (filled with Deep Current `#1A252F`) so the mountain shape "punches"
   into the limestone page above it.
2. `.region-footer::before` — the ridgeline highlight stroke (Signal
   Green at 50% opacity) plus the cliff-face accent stroke (Bridge
   Copper) on the east face only.

Both layers use the **exact same path data** as the v4 mockup's
footer ridgeline — gentle rise on the left (Signal Mountain),
plateau, sandstone cliff drop on the right (Lookout Mountain east
face), valley.

The path data is encoded as a URI-escaped SVG, no external file. Adds
~1 KB to the compiled CSS, no extra HTTP request.

---

## §3 — How the Gig City stamp works

`.region-footer::after` — pseudo-element with hardcoded `content` text:

```
"Built on the Gig City  ·  ≡  ·  EPB Fiber  ·  35.0456° N, 85.3097° W"
```

Note **`≡` (U+2261)**, not the original `≣` (U+2263). JetBrains Mono
ships U+2261 but not U+2263, so the latter falls back to a different
font and renders inconsistently. U+2261 is "identical to" — three
stacked horizontal lines, exactly the visual we want for the fiber
stack mark.

---

## §4 — Step by step

### Step 1 — Create the stylesheet

```bash
# File: themes/byte_theme/src/cd-footer-skin.css
# (full content in this commit)
```

### Step 2 — Wire the import

Append to `themes/byte_theme/src/main.css`:

```css
@import "./cd-footer-skin.css";
```

### Step 3 — Rebuild + cache

```bash
make theme-build
make cr
```

### Step 4 — Verify

```bash
docker run --rm --network host -v $(pwd)/docs/mockups/gigcity:/work \
  -w /work mcr.microsoft.com/playwright:v1.52.0-noble \
  node -e '
    const { chromium } = require("playwright");
    (async () => {
      const b = await chromium.launch();
      const ctx = await b.newContext({ viewport: { width: 1440, height: 900 }, deviceScaleFactor: 2 });
      const p = await ctx.newPage();
      await p.goto("http://localhost:8090/?_t=" + Date.now());
      await p.waitForTimeout(2000);
      const cs = await p.evaluate(() => {
        const f = document.querySelector(".region-footer");
        return getComputedStyle(f).backgroundColor;
      });
      console.log("footer bg:", cs);
      await b.close();
    })();
  '
# Expect: rgb(26, 37, 47) — Deep Current
```

Visually: open `http://localhost:8090/`, scroll to bottom. The footer
is dark with the mountain silhouette at its top edge and the Gig City
stamp at its bottom edge.

---

## §5 — File map

```
themes/byte_theme/src/cd-footer-skin.css   (NEW)
themes/byte_theme/src/main.css             (+1 import)
themes/byte_theme/build/main.min.css       (rebuilt)
docs/RECIPE-06-FOOTER.md                   (NEW — this file)
```

**No SDC component, no Twig template, no recipe YAML, no JavaScript.**
Smallest recipe in the series.

---

## §6 — Staging propagation

Same as recipes 01–05: `themes/byte_theme/src/cd-footer-skin.css` and
`main.css` ride on the bind-mount + git path. On staging redeploy,
`fix-settings` rebuilds Tailwind and the new ridgeline appears on
every page.

---

## §7 — Rollback

```bash
git revert <recipe-06-commit-sha>
make theme-refresh
```

The footer reverts to stock Byte (light background, default styling).

---

## §8 — What's next

This is the last recipe in the v4-parity series. The local site at
`http://localhost:8090/` now matches the v4 mockup at
`docs/mockups/gigcity/index.html` end to end:

- Recipe 01 — color palette + Fraunces typography
- Recipe 02 — Gig City night-sky hero
- Recipe 03 — "25 Gbps" billboard
- Recipe 04 — river-timeline calendar (`/calendar`)
- Recipe 05 — 8 custom Gig City icons + 3-card cascade
- Recipe 06 — mountain ridgeline footer + Gig City stamp

Future work (not in this series):
- Wire the live calendar module (Smart Date + Feeds for iCal
  aggregation per the previously paused calendar plan); replace the
  hand-edited cd-calendar-river props with a live View block
- Apply the same theme to staging via `./scripts/portainer-deploy.sh --staging redeploy`
- the client's brand-asset delivery — final logo replacing
  `assets/branding/logo*.svg` placeholders

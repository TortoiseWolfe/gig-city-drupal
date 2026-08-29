# Theming & Recipes — Drupal CMS v2 Findings

Investigated 2026-03-17 against Drupal CMS 2 (Drupal 11.3.6 / Canvas 1.3.2 as of 2026-04-14).

## Site Templates

Drupal CMS v2 offers three site templates during installation:

| Template | Theme | Purpose |
|----------|-------|---------|
| **Byte** | Byte (1.0.3) — dark only | SaaS marketing site with blog, newsletter, 67 components |
| **Starter** | Mercury (1.0.2) — light/dark | Minimal foundation, bring your own design |
| **Blank** | None | Bare Drupal with foundational features only |

**This sandbox uses Byte.**

## Theme Architecture

| Layer | Name | Version | Role |
|-------|------|---------|------|
| Frontend theme | **Byte** | 1.0.3 | Dark-mode SaaS marketing theme (active). This is a **fork** (`themes/byte_theme/`, ~1,700 files), so the version here is ours to bump — see "Updating the fork" below. |
| Admin theme | **Gin** | 5.0.12 | Modern admin UI |
| Page builder | **Canvas** | 1.3.2 | Component-based page building module |
| CSS utility | **CVA** | 1.0.0 | Class Variance Authority — utility-first variant system |

### Key insight: Canvas is a module, not a theme
Canvas (`drupal:canvas`) is a **module** that enables component-based page building. Content creators compose pages from components without writing code. Byte is the frontend theme; Canvas powers the editing experience.

### Canvas uses PageRegion entities, not Drupal blocks
The navbar, header, and footer are rendered via `page_region` config entities (e.g., `byte_theme.header`, `byte_theme.footer`), NOT via Drupal's block placement system. Canvas's `CanvasPageVariant` overrides the standard block display variant entirely.

### Theme customization approach
Byte (like Mercury) uses Tailwind CSS and Single Directory Components (SDC). To customize:
1. **Colors/fonts**: Copy `src/theme.css` to the web root (next to `index.php`) and edit CSS variables
2. **Components**: Edit SDC files in `components/` directory
3. **CSS rebuild**: Run `npm run build` in the theme directory after changing Tailwind classes
4. **Logo**: Replace `logo.png` in the theme root (declared in `byte_theme.info.yml` via `logo: logo.png`). The theme also ships an upstream `byte-logo.svg` from the Byte template, but it isn't wired up — `logo.png` is the file that actually renders.

The theme is bind-mounted from `./themes/byte_theme/` — edits on the host are reflected immediately.

### Canvas submodules (available but not all enabled)
- `canvas` — core component system (enabled)
- `canvas_ai` — AI-assisted content creation (disabled, requires `ai_agents` module)
- `canvas_dev_mode` — developer tools (disabled)
- `canvas_oauth` — OAuth integration (disabled)
- `canvas_personalization` — content personalization (disabled)
- `canvas_vite` — Vite.js integration for frontend dev (disabled)

## Byte Template Features

### Pre-built Pages
| Page | URL | Content |
|------|-----|---------|
| Home | `/home` | Hero, feature cards, trust logos, testimonials, blog highlights, CTA |
| Features | `/features` | Feature showcase with alternating layouts |
| Pricing | `/pricing` | Pricing tier cards |
| Resources | `/resources` | Blog listing + resource links |
| Contact | `/contact` | Contact webform |
| About | `/about` | About page |
| Blog | `/blog` | Blog listing with infinite scroll |

### Blog
- Content type: Blog post with tags, scheduler, and SEO fields
- 3 sample posts pre-installed
- RSS feed at `/blog/rss`
- Views with infinite scroll

### Newsletter
- Webform-based signup in footer
- Ready for Mailchimp integration

### Canvas Components (67 configured)
Navbar, footer, hero, hero-side-by-side, card, card-icon, card-logo, card-testimonial, section, accordion, text, heading, CTA, badge, blockquote, anchor, image, and more.

## Recipes Applied

The Byte template chains 13 recipes:
1. Core: administrator_role, performance, maintenance
2. CMS: admin_ui, anti_spam, authentication, content_type_base, forms, media, privacy_basic, seo_basic, seo_tools, search
3. Byte-specific: blog content type, newsletter, Canvas component configuration

### Additional modules installed by Byte
| Module | Purpose |
|--------|---------|
| Better Exposed Filters | Enhanced Views filter widgets |
| Selective Better Exposed Filters | Filtered select lists |
| UI Icons Menu | Icon picker for menu items |
| Views Infinite Scroll | Scroll-based pagination |
| Search API + Database Search | Full-text search |
| Metatag + Open Graph + Twitter Cards | SEO metadata |
| SEO Checklist | SEO audit tool |
| Simple XML Sitemap | Sitemap generation |
| Webform + Webform UI | Form builder |

## Updating the fork (Byte 1.0.2 → 1.0.3, #291)

`themes/byte_theme/` is **our fork**, ~1,700 files, bind-mounted into the container
and carried in this repo. Drupal compares the `version:` in `byte_theme.info.yml`
against the upstream registry, so an out-of-date version there is what produces the
"Module and theme update status: Out of date" warning on the status report.

**Clearing that warning is a fork merge, not a composer bump.**

### Never bump the composer pin to update the theme

The theme's install path is a **kernel mount point**. Bumping the pin makes composer
try to delete-and-re-extract that path, which hits `EBUSY` ("Could not delete"), aborts
the whole update under `pipefail`, so the recipe never applies and the site 500s. That
is the #180 WSOD. `BYTE_THEME_VER` is read from `installed.json` at runtime precisely
to keep lock == disk; leave it alone.

### The merge, in practice

Measured for 1.0.2 → 1.0.3: **13 files, 36 lines**, about an hour — worth measuring
before calling it a big job.

1. Diff upstream's two tags and read every hunk. Anchor each change off the diff
   rather than guessing where it goes (one prop landed on "Citation link" rather than
   "Link" precisely because it was anchored).
2. Apply what improves the fork. Keep our version where ours is stronger — upstream's
   `{% if media.src %}` guard was weaker than the `is defined and is not empty` guard
   we already carried from #208.
3. **Skip what conflicts with a fix we solved better.** Upstream set the branding
   image's `alt` to `'Home'|t`. Our fork already labels the destination one level up on
   the anchor (`aria-label="… home"`), so taking upstream's change too would make a
   screen reader announce "Home" twice. Ours wins; document the skip.
4. Bump `version:` in `byte_theme.info.yml`. That is the field the registry compares.

### Trap: upstream can ship a schema its own content violates

Byte 1.0.3 adds `format: uri-reference` to URL-ish SDC props. Drupal then **enforces**
it against component inputs — and Byte's own bundled demo page uses `url: "#"` as a
placeholder:

```
recipes/byte/content/canvas_page/resources.yml:
  components.4..7.inputs.<uuid>.url = Invalid URL format. The provided value is: "#"
ERROR: C.D recipe failed (exit 1)
```

So adopting the annotation makes upstream's own recipe content invalid. We took
everything else from 1.0.3 and dropped only that annotation.

The site stayed up throughout — recipes are apply-once and this site is already
built — but the recipe step then failed on **every** deploy, which is the "failed
partway recipe leaves state later runs skip" trap. Not a state to leave the deploy in.

### Trap: you cannot revert your way out of a broken theme

`theme-restore.sh` is the **last** phase of `fix-settings`, and the theme lives on a
named volume that only that phase refreshes. If an earlier phase aborts — the recipe
step, say — `fix-settings` never reaches theme-restore, so the volume keeps the broken
theme and **reverting the repo cannot reach the running site.** Pushing a revert looks
like it does nothing.

Worth stating as a general rule: *a phase that repairs state, ordered after a phase
that can abort, can never repair the state that caused the abort.* Breaking the
deadlock needs an out-of-band write (a Portainer archive `PUT` into the volume), or
fixing forward so the aborting phase passes.

## Branding (pending)

Per techspec §3.1 the theme should be "simple, with digital tech
graphics, distinctly gigcity." Per §3.2 brand assets ("logos: in
progress") are explicitly deferred — co-op identity is in development.

Until brand assets land, the existing Byte theme files were renamed
in-place as neutral placeholders:
- `themes/byte_theme/logo.svg` / `logo.png` — placeholder logo
- `themes/byte_theme/favicon.svg` / `favicon.png` — placeholder favicon
- `assets/branding/BRANDING.md` — see `docs/REBRAND-DEFERRED.md` item #5

### Next steps when branding lands
1. Replace the four logo/favicon files with co-op brand assets (same
   filenames so no compose/info.yml change needed)
2. Edit `themes/byte_theme/src/theme.css` CSS variables to match the
   final color palette
3. Rebuild theme CSS:
   ```bash
   docker compose exec php bash -c "cd /var/www/html/web/themes/contrib/byte_theme && npm run build"
   ```
4. Apply `make snapshot` to commit the new state
5. Move REBRAND-DEFERRED.md items #4 and #11 to RESOLVED

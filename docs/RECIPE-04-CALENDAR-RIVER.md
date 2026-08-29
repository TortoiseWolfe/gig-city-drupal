# Recipe 04 — River-timeline calendar layout

**Purpose:** Replace the placeholder text on `/calendar` with a vertical
Tennessee River timeline rendering up to 3 upcoming events as
copper node-dots on the river. Cards slide right on hover; the node
lights up. Single Canvas-embeddable SDC component.

> **Adding/removing calendar feeds (admin):** see [docs/CALENDAR-SOURCES.md](CALENDAR-SOURCES.md).

**Time on Twitch:** ~25 minutes.

**Prerequisites:**
- Recipes 01–03 applied.
- Local Docker stack running.

---

## Visual reference

Open `docs/mockups/gigcity/index.html` and scroll to the
"On the calendar" section. After this recipe applies, the same
treatment renders at `http://localhost:8090/calendar`.

---

## §1 — Scope of recipe 04

**Original recipe 04 (shipped earlier):** the **visual treatment** —
a `cd-calendar-river` SDC with 3 hardcoded event slots in the props
(e1_*, e2_*, e3_*). This rendered the Tennessee-River calendar look
at `/calendar` with static placeholder events. §2–§9 below document
that original work.

**Recipe 04.5 (§10, shipped 2026-04-20):** the **live data layer** —
multi-source iCal aggregation via Smart Date + Feeds + feeds_ical,
with the existing `/calendar` page's visual treatment preserved via
template overrides. The `cd-calendar-river` SDC is no longer used by
the Canvas page (stays in the codebase for reference / potential
reuse); `/calendar` instead renders `views.view.events.block_upcoming`
through Twig template overrides that emit the same cd-cal__* class
structure. See §10 for the full plan, gotchas, and status.

---

## §2 — Component shape

`themes/byte_theme/components/cd-calendar-river/`:

- `cd-calendar-river.component.yml` — 1 intro string + 8 props per
  event × 3 events = 25 props total. Every required prop has an
  `examples` value (see RECIPE-03 §3 if you skip this you get
  silent rejection from Canvas).
- `cd-calendar-river.twig` — uses Twig's `attribute(_context, 'eN_…')`
  pattern to iterate the 3 event slots from a single loop. No code
  duplication.
- `cd-calendar-river.tailwind.css` — vertical river effect via two
  `::before` / `::after` pseudo-elements with vertical
  `linear-gradient` strokes. Copper node-dot per event via the
  `.cd-cal__event::before` pseudo. Hover transforms via
  `transform: translateX(6px)` + node fill swap.

---

## §3 — Step by step

### Step 1 — Scaffold

```bash
mkdir -p themes/byte_theme/components/cd-calendar-river
```

Copy the three files from this commit:
- [`cd-calendar-river.component.yml`](../themes/byte_theme/components/cd-calendar-river/cd-calendar-river.component.yml)
- [`cd-calendar-river.twig`](../themes/byte_theme/components/cd-calendar-river/cd-calendar-river.twig)
- [`cd-calendar-river.tailwind.css`](../themes/byte_theme/components/cd-calendar-river/cd-calendar-river.tailwind.css)

### Step 2 — Wire CSS

Append to `themes/byte_theme/src/main.css`:

```css
@import "../components/cd-calendar-river/cd-calendar-river.tailwind.css";
```

### Step 3 — Rebuild + register

```bash
make theme-build
make cr
docker compose exec php drush php:eval '
  \Drupal::service(\Drupal\canvas\ComponentSource\ComponentSourceManager::class)->generateComponents();
  echo \Drupal::config("canvas.component.sdc.byte_theme.cd-calendar-river")->get("active_version") . "\n";
'
```

If the version comes back empty, check rejection reasons:

```bash
docker compose exec php drush php:eval '
  $r = \Drupal::service(\Drupal\canvas\ComponentIncompatibilityReasonRepository::class)
    ->getReasons("sdc")["sdc.byte_theme.cd-calendar-river"] ?? [];
  foreach ($r as $msg) echo "  - $msg\n";
'
```

### Step 4 — Replace the calendar page placeholder

Two ways:

1. **Recipe edit** — replace the placeholder `sdc.byte_theme.text`
   component in `recipes/gig_city_demo/content/canvas_page/calendar.yml`
   with a `sdc.byte_theme.cd-calendar-river` entry. See diff in this
   commit.

2. **Live drush patch** — for Twitch demo, paste from
   `scripts/recipe-04-apply.php` (also captured inline in §4 below).

### Step 5 — Verify

```bash
make cr
curl -s http://localhost:8090/calendar | grep -c 'cd-cal__day'
# Expect: 3 (one per event)
```

Open `http://localhost:8090/calendar`. Three event cards as nodes on
the vertical Tennessee River. Hover: card slides right, node lights
copper.

---

## §4 — Live-patch snippet (for Twitch demo)

```bash
docker compose exec php drush php:eval '
  $page = reset(\Drupal::entityTypeManager()->getStorage("canvas_page")
    ->loadByProperties(["title" => "Calendar"]));
  $version = \Drupal::config("canvas.component.sdc.byte_theme.cd-calendar-river")
    ->get("active_version");
  $comps = $page->get("components")->getValue();
  // Remove placeholder text component
  $drop = "f50dc7e2-2b42-5463-b72f-2ef130a8ce97";
  $comps = array_values(array_filter($comps, fn($c) => ($c["uuid"] ?? "") !== $drop));
  // Insert river under the existing section main_slot
  $comps[] = [
    "uuid" => "ca1e0da4-7e1e-5acb-9d04-04ca1e0da4ce",
    "parent_uuid" => "19f20d3b-e01e-5875-829f-d4710b82923d",
    "slot" => "main_slot",
    "component_id" => "sdc.byte_theme.cd-calendar-river",
    "component_version" => $version,   // Note: `component_version`, NOT `components_component_version`
    "inputs" => json_encode([/* 25 inputs — see scripts/recipe-04-apply.php */],
      JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
  ];
  $page->set("components", $comps)->save();
'
```

---

## §5 — File map

```
themes/byte_theme/components/cd-calendar-river/cd-calendar-river.component.yml  (NEW)
themes/byte_theme/components/cd-calendar-river/cd-calendar-river.twig           (NEW)
themes/byte_theme/components/cd-calendar-river/cd-calendar-river.tailwind.css   (NEW)
themes/byte_theme/src/main.css                                                  (+1 import)
themes/byte_theme/build/main.min.css                                            (rebuilt)
recipes/gig_city_demo/content/canvas_page/calendar.yml                    (replaced text component with river)
scripts/recipe-04-apply.php                                                     (NEW)
docs/RECIPE-04-CALENDAR-RIVER.md                                                (NEW — this file)
```

---

## §6 — Verification

```bash
# SDC discovered
docker compose exec php drush php:eval '
  $d = \Drupal::service("plugin.manager.sdc");
  echo isset($d->getDefinitions()["byte_theme:cd-calendar-river"]) ? "ok\n" : "missing\n";
'

# Component config registered
docker compose exec php drush php:eval '
  echo \Drupal::config("canvas.component.sdc.byte_theme.cd-calendar-river")->get("active_version") . "\n";
'

# Calendar page renders
curl -s http://localhost:8090/calendar | grep -c 'cd-cal__day'
# Expect: 3
```

Visual check at `http://localhost:8090/calendar`:
- Vertical teal river stroke down the left of the events stack
- Three event cards, each connected to the river by a copper tick
  + bracketed copper dot
- Big Fraunces date number (Fiber Blue, opsz 56)
- Mono source tag in a Grid Teal box (CD, DUG)
- Mono time range right-aligned with Grid Teal place subtitle
- Hover state: card slides 6px right, node fills copper, glows

---

## §7 — Staging propagation

Same as the other recipes. The SDC files + main.css + calendar.yml
all live in git. On staging redeploy, `fix-settings` rebuilds CSS,
runs the recipe (which re-applies `calendar.yml`), and Canvas's
`generateComponents()` registers the new SDC.

---

## §8 — Rollback

```bash
git revert <recipe-04-commit-sha>
make theme-refresh
docker compose exec php drush recipe /var/www/html/recipes/gig_city_demo
make cr
```

The revert restores the placeholder text component on `/calendar`.

---

## §9 — What's next (from the original recipe 04)

At the time original recipe 04 shipped, the next-up recipe was
Recipe 05 (custom Gig City icon set). That recipe has since
shipped — see README § "Gig City Brand System" for the full recipe
ladder 01–07.

The **live-data** follow-up — wiring the calendar to a real
multi-source event aggregation pipeline — is spec'd + partially
implemented in §10 below (recipe 04.5, 2026-04-20).

---

## §10 — Live aggregation plan (Smart Date + Feeds)

**Status:** Architecture approved 2026-04-20 via the client's answers to
the pre-meeting questions (recorded in `docs/REBRAND-DEFERRED.md`
item #18). Implementation pending.

This section is the technical plan that §1 of this doc deferred —
"the live calendar module + iCal multi-source aggregation" as a
"separate plan." Once executed, the existing `cd-calendar-river` SDC
stays as the visual renderer and gets re-pointed at a Views block
returning the 3 nearest upcoming events, replacing the hardcoded
props.

### §10.1 — Requirements → implementation

| Requirement (the client) | Implementation |
|---|---|
| Subscribe to multiple calendars | Feeds module + Feeds eXtensible Parsers + iCal parser. One Feed entity per source. |
| Filter/display across sources | Source taxonomy, one term per calendar. Views filter exposed as dropdown (stretch). |
| List view preferred | Primary Views display: "List," chronological ascending, grouped by date. |
| Month-grid toggle | Secondary Views display: "Month" via `fullcalendar_view` module (same query, different renderer). |
| Event click → details page | Drupal node detail page for authored events. For imported events, local detail render + "View on [source]" link. |
| Recurring (Let's Learn Linux) | Smart Date module with RRULE. |
| Poll frequency 6–12h | Default 12h; per-feed override supported. |

### §10.2 — Module stack

**Installed via recipe (as of 2026-04-20, Recipe 04.5):**
- `smart_date` 4.2.5 + `smart_date_recur` sub-module — date field with
  RRULE support (core `datetime` lacks recurrence). The sub-module
  must be in `recipe.yml` `install:` alongside the parent, or RRULE
  UI is invisible.
- `feeds` 3.2.0 — standard Drupal aggregation pipeline
- `feeds_ical` 3.1.1 — dedicated iCal parser bundled with the
  `johngrogg/ics-parser` library via composer. Native Drupal 11
  support (July 2025 release). Chosen over `feeds_ex` + custom
  parser.
- Views (core) — unified listing + filter + detail routing (not yet
  wired; step 5 of §10.6).

**Conditional (not yet installed):**
- `fullcalendar_view` — month-grid display. Ship list first; add as
  secondary Views display.

**Alternatives considered + rejected:**
- `calendar_view` — abandoned upstream as of Drupal 10+
- `fullcalendar_api` direct integration — locks renderer to month-
  grid, breaks list-first requirement
- Bespoke iCal parser — unnecessary reinvention; `feeds_ical` already
  maintained + bundled with `johngrogg/ics-parser`
- Embedded Google Calendar iframe — can't meet multi-source + filter
  requirement; iframe styling can't match Gig City brand

### §10.3 — Data model

One `event` content type for authored + imported:

| Field | Type | Purpose |
|---|---|---|
| `title` | text | Event title |
| `body` | formatted_long_text | Description/agenda |
| `field_when` | smart_date (RRULE) | Start/end/recurrence |
| `field_place` | text | Location label |
| `field_source` | taxonomy ref → `event_source` | Which calendar |
| `field_external_url` | link | Source URL for imported; empty for authored |
| `field_import_uid` | text (indexed unique) | Upstream .ics UID (de-dup on re-poll) |

Taxonomy `event_source` seed terms: `Authored`, `Cherry St Tavern`,
`Gig City Drupal Users Group`, `example.org`.

Detail template branches on `field_external_url`:
- Empty → standard node view
- Populated → same render + "View on [source] →" link (no redirect;
  user's choice)

### §10.4 — Demo feeds at launch

Real example.org calendars come "soon" per the client — at launch
the calendar renders two demo feeds to prove multi-source works.

**Cherry St Tavern** (the client's example). The cid param in his URL
decodes to calendar ID
`96da15a762450c1ace3c7ce5a901a47165d1ba644922321e01d508b333886e19@group.calendar.google.com`.
Google's public iCal endpoint:

```
https://calendar.google.com/calendar/ical/96da15a762450c1ace3c7ce5a901a47165d1ba644922321e01d508b333886e19%40group.calendar.google.com/public/basic.ics
```

(`@` URL-encoded as `%40`.)

**Gig City Drupal Users Group**. Meetup.com exposes a public .ics
feed at the `/events/ical` path (no auth, no token). Confirmed
working 2026-04-20:

```
https://www.meetup.com/gigcity-drupal-users-group/events/ical
```

Feed metadata: `NAME:Gig City Drupal Users Group`,
`PRODID:-//Meetup//Meetup Calendar 1.0//EN`. Cadence: monthly, 3rd
Thursday 6:00pm ET, at Code Journeymen LLC (1028 Signal Mountain Rd
#103, Gig City TN) with simultaneous Zoom. 8 scheduled events
covering May–Dec 2026 at the time of check — the upstream generates
an RRULE-equivalent by pre-expanding monthly instances, which means
Feeds module will ingest them as discrete events (not a single
recurring entry). That's fine for our display purposes; the
`field_import_uid` de-dup still holds because each instance has a
distinct UID (`event_qrxzqtyjchbcc@meetup.com` etc.).

> **How this URL was discovered (so future-you doesn't re-hunt):**
> Meetup.com's help docs only document per-user "Export to Google/
> Outlook" buttons and per-event ICS tokens (long, auth-scoped URLs
> like `/events/ical/<event-id>/<token>/going`). The
> group-level feed at the unadorned `/events/ical` path is
> undocumented but functional — confirmed via the community
> writeup at `taylor.town/meetup-ics`. The Meetup knowledge base
> referenced a different per-event URL format that we do NOT want
> (requires auth, single event only). If the unadorned group feed
> stops working in the future, the fallback path is the community
> scraper at `github.com/davidawad/meetup_ical_export` or authoring
> DUG events manually via the admin UI with `field_source =
> Gig City Drupal Users Group`.

**Let's Learn Linux (authored, recurring)** — one event node with
weekly RRULE, `field_source = Authored`. Schedule details pending
from the client (reasonable default: Wednesdays 7pm ET until told
otherwise). Serves as the authored-side detail-page-branch demo.

### §10.5 — Homepage integration

Re-point `cd-calendar-river` at a Views block returning the 3 nearest
upcoming events. Two mechanisms:

- **Option A (preferred):** Twig template consumes the Views block
  and renders as `cd-calendar-river` slots. Smallest change; SDC
  schema unchanged.
- **Option B:** Custom block plugin pre-flattens 3 events into the
  SDC's `eN_*` prop shape. More code, more flexible.

Default to A unless a Twig-context limitation forces B.

### §10.6 — Shipping order

1. ✅ **DONE 2026-04-20.** `composer require drupal/smart_date
   drupal/feeds drupal/feeds_ical`. Added to Makefile + staging +
   production composer-update lists.
2. ✅ **DONE 2026-04-20.** Modules enabled via recipe `install:`
   list (`smart_date`, `smart_date_recur`, `feeds`, `feeds_ical`).
3. ✅ **DONE 2026-04-20.** `event` content type created in
   `recipes/gig_city_demo/config/node.type.event.yml` + 5 field
   storage + 5 field instance YAMLs (`field_when`, `field_place`,
   `field_source`, `field_external_url`, `field_import_uid`).
4. ✅ **DONE 2026-04-20.** `event_source` taxonomy vocabulary +
   4 seed terms (Authored, Cherry St Tavern, Gig City Drupal
   Users Group, example.org) via
   `recipes/gig_city_demo/content/taxonomy_term/event_source/*.yml`.
5. ✅ **DONE 2026-04-20.** Built `events` View with 3 displays
   (default, `page_list` at `/events`, `block_upcoming` returning 3
   nearest events for homepage). Upcoming-only filter on
   `field_when_value` (Smart Date's `date` plugin — NOT the generic
   `numeric` plugin which crashes with `DateTimePlus::createFromArray`).
   Stored in `recipes/gig_city_demo/config/views.view.events.yml`.
6. ✅ **DONE 2026-04-20; collapsed to ONE type 2026-07-10 (#229).**
   Originally two demo-specific Feed Type config entities
   (`cherry_st_tavern` + `drupal_users_group`). the client:
   "why do we have 3 Calendar feeds? Aren't they all just a URL?" —
   correct: the demo types were near-identical duplicates of the
   generic `ical_calendar` type (same `http` fetcher,
   `feeds_ical_url` parser, `entity:node` processor, and 6 field
   mappings). So the two demo types were **deleted** and the site now
   ships **one** Feed Type: `feeds.feed_type.ical_calendar.yml`.
   Mappings: summary→title, description→body,
   dtstart/dtend/rrule→field_when, location→field_place,
   uid→field_import_uid (unique), url→field_external_url. 12h import
   period. Editor flow: **Add feed → iCal Calendar → paste a public
   .ics URL.** Also added (unchanged): `body` field on event bundle +
   `feeds_item` field instance (required by Feeds before a FeedType
   can reference the bundle). `field_source` is deliberately NOT in
   the Feed Type mappings — it's set per-Feed-entity in step 8.
7. Create authored Let's Learn Linux recurring event node via
   `post_install.php` (content, not structure). Schedule still
   pending from the client.
8. ✅ **DONE 2026-04-20; re-typed onto ical_calendar 2026-07-10 (#229).**
   `post_install.php` now: (a) creates 2 Feed entities **on the
   generic `ical_calendar` type** with source URLs (Cherry St Tavern
   Google Calendar + DUG meetup.com), migrating any instance still on
   a removed demo type onto `ical_calendar` and deleting the orphaned
   old-type instances + configs; (b) triggers an inline import on
   each so `/calendar` populates on first boot; (c) backfills
   `field_source` on imported events by mapping the Feed's **title** →
   taxonomy term UUID (both feeds share one type now, so the backfill
   keys on title, not bundle). Fully idempotent — Feeds dedups on
   `field_import_uid` (unique). Also made `field_source`
   required=false (imports come in empty; backfill step fills it;
   authored events have it required via form validation) and fixed
   body mapping `format: content_format` (Drupal CMS's default
   author format; `basic_html` doesn't ship in this install). On
   2026-04-20 first-run test: 28 events imported (20 Cherry St
   Tavern, 8 DUG), 13 upcoming rendering at `/events`, detail
   pages serve 200 with source tag + body.
9. ✅ **DONE 2026-04-20.** The `/calendar` page Canvas tree now
   uses `block.views_block.events-block_upcoming` (Canvas
   auto-registers every Views block as a component) instead of
   `sdc.byte_theme.cd-calendar-river`. The river visual treatment
   is preserved via 2 template overrides in `themes/byte_theme/templates/`:
   `node--event--teaser.html.twig` (emits `<article class="cd-cal__event">`
   markup per event, reading from `field_when`, `field_place`,
   `field_source`, title) + `views/views-view-unformatted--events--block-upcoming.html.twig`
   (wraps rows in `<section class="cd-cal"><div class="cd-cal__river">`).
   Existing `cd-calendar-river` SDC stays registered but unreferenced —
   keep for now, delete in a future cleanup. Canvas version-hash
   gotcha: the Canvas `ComponentTreeItem` field name is
   `component_version` (NOT `components_component_version` as shown
   in an older version of §4 of this doc).
10. ✅ **DONE 2026-04-20.** Installed
    `drupal/fullcalendar_view` 5.2.5; added to recipe
    `install:` list + Makefile + compose composer lists. Added a
    `page_month` display to `views.view.events` at `/events/month`
    using the `fullcalendar_view_display` style plugin. Uses
    `smartdate_plain` formatter on `field_when` (the plain-text
    timestamp formatter avoids the SmartDateFormatterBase crash
    when no Smart Date format configs exist). Both `page_list` and
    `page_month` now share the same source filter and a top header
    link ("List view · Month view") so users can toggle.
11. ✅ **DONE 2026-04-20.** Exposed `field_source` on `page_list`
    (and `page_month`) as a `taxonomy_index_tid` filter with
    identifier `source`. Query params: `/events?source=3` (Cherry
    St Tavern), `/events?source=4` (DUG), `/events?source=2`
    (Authored), `/events?source=5` (example.org
    placeholder). All 4 seed terms appear as dropdown options;
    "- Any -" default shows all 13 upcoming events.

### §10.7 — Open questions before execution

| Question | Blocks | Ask whom |
|---|---|---|
| Let's Learn Linux schedule (day/time/location/online) | §10.4 authoring | the client |
| Members submit events via front-end form, or admin-only authoring? | §10.3 permissions + possible webform | the client |
| Month-grid at launch or defer? | §10.6 stretch-vs-launch | the client |
| Filter dropdown at launch or defer? | §10.6 stretch-vs-launch | the client |

Minor cosmetic: the `/events` page's empty-state text ("No upcoming
events yet.") doesn't render — the `view-empty` div shows but is
blank. Low priority; real deployments will always have events.
Worth fixing in step 6 or later.

### §10.8 — Effort estimate

Per the 2026-04-17 email to the client: "~3 hours after we agree" for
steps 1–8 + §10.5 Option A. Stretch goals: month-grid +1h, filter
dropdown +0.5h, per-event .ics export +0.5h.

### §10.9 — Rollback

Entire feature is additive:
- New modules → `drush pm:uninstall` cleanly removes
- New content type + taxonomy → recipe-owned; entity-storage delete
  + config removal
- `cd-calendar-river` stays; rolling back live wiring restores
  hardcoded-props variant

No changes to existing content types, pages, or themes. Ship list
view first, evaluate, add stretch goals as follow-ups.

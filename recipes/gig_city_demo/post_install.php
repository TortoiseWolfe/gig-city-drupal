<?php

/**
 * @file
 * Post-install cleanup for the example.org recipe.
 *
 * Drupal Recipes import config + content additively. They don't have a clean
 * way to delete or unpublish entities shipped by an upstream recipe. This
 * script runs once after `drush recipe gig_city_demo` to:
 *   1. Set system.site:page.front to point at the example.org homepage
 *      (UUID 04fb3bc8-42f3-5983-b7f8-0b64cb2c2c9d, which becomes /page/<id>).
 *   2. Unpublish the Byte demo Canvas pages (Home, About, Features, Contact,
 *      Resources, Careers, Pricing) — they remain in the DB as drafts so they
 *      can be referenced as templates if useful, but don't render publicly.
 *   3. Delete the Byte stock main-menu links (Home, Features, Contact,
 *      Resources, Pricing). The example.org recipe ships replacement
 *      menu links via content/menu_link_content/main/.
 *
 * Idempotent — safe to re-run. Looks up entities by UUID for stability.
 *
 * Usage: docker compose exec php drush php:script /var/www/html/recipes/gig_city_demo/post_install.php
 */

/**
 * Raw active-config write that does not leave a stale ConfigFactory entry.
 *
 * ALWAYS use this instead of calling config.storage->write() directly.
 *
 * WHY (#292, verified against Drupal 11.4.4):
 * ConfigFactory keeps a per-request static cache keyed by config name
 * (ConfigFactory::getConfigCacheKey — for a MUTABLE config the key is the bare
 * name), and it only invalidates on ConfigEvents::SAVE / ::DELETE. But
 * `config.storage` is CachedStorage, whose write() updates the DB row and the
 * cache backend and dispatches NO event. So a raw write is invisible to the
 * factory for the rest of the process: any later getEditable(), \Drupal::config()
 * or config-entity load() of that name hands back the PRE-write object, and
 * writing that object back silently reverts the change.
 *
 * That is not hypothetical. Section 4 below raw-wrote the blog CTA; section 4b,
 * 19 lines later, re-fetched the same config, got the stale object, and wrote it
 * straight back — reverting the CTA to Byte's stock SaaS pitch. It survived only
 * because drush-recipe.sh runs this script TWICE and the second pass happens to
 * land correct. A single manual run — which CLAUDE.md explicitly tells operators
 * to do — leaves the site broken with no HTTP signal at all.
 *
 * Note that EntityStorage::resetCache() does NOT substitute for this:
 * ConfigEntityStorage::doLoadMultiple() reads through configFactory->loadMultiple(),
 * so the factory's static cache is the one that has to be reset.
 *
 * @param string $name
 *   Config name, e.g. 'canvas.content_template.node.blog.full'.
 * @param array $data
 *   Complete config data to write.
 */
$cd_raw_config_write = static function (string $name, array $data): void {
  \Drupal::service('config.storage')->write($name, $data);
  \Drupal::configFactory()->reset($name);
};

/**
 * Provenance helpers (#301) — the run-once substrate this file never had.
 *
 * THE RULE: name what you delete, never delete what you do not recognise. A
 * deploy creates what is absent and repairs what it OWNS. It does not converge
 * state a human is expected to edit, and it does not treat absence as drift.
 *
 * Every safety check in this file before now was an existence probe — "is it
 * there right now" — which cannot answer the only question that matters: "did
 * a human decide it should not be." That is why the client's Calendar link was
 * deleted on every deploy for weeks (84e8357), and why 19 more operations still
 * overwrite or re-create things he changed.
 *
 * These two closures answer the historical question by recording what WE wrote
 * and what WE created, in Drupal's State API (database-backed, survives a
 * deploy, absent on a fresh install — which is exactly the semantics we want).
 *
 * ADOPT ON FIRST RUN. When state has no record for a key, the value that exists
 * is ADOPTED, not overwritten. This matters: the first deploy after this lands
 * has empty state for everything already on the site, and writing the desired
 * value then would overwrite whatever the client has edited to date — one final
 * act of the exact damage being fixed. The cost is that a genuine recipe-side
 * change to one of these values stops applying by itself. That is the right
 * trade for this file, and the escape hatch is explicit:
 *
 *   drush state:delete cd_post_install.<key>     # hand ownership back to the deploy
 *
 * Fresh installs are unaffected: no state and no object means create, as before.
 */
const CD_STATE_PREFIX = 'cd_post_install.';

/**
 * Update a value only while it is still the one we last wrote.
 *
 * @return string
 *   'adopted' first sighting, left alone. 'updated' ours, rewritten.
 *   'kept' a human changed it since we wrote it, so it was NOT touched.
 */
$cd_owned = static function (string $key, $current, $desired, callable $apply): string {
  $state = \Drupal::state();
  $name  = CD_STATE_PREFIX . $key;
  $last  = $state->get($name);

  // First sighting decides OWNERSHIP, not just the value.
  //
  // Recording the current value here and returning was the obvious version, and
  // it is wrong: drush-recipe.sh runs this script TWICE per deploy, so pass 1
  // adopted the client's edit as "ours" and pass 2 promptly overwrote it. The
  // deploy-safety test caught it. What matters at first sighting is whether the
  // value is still what the recipe asks for:
  //   same     -> nothing has touched it, so it is ours to maintain
  //   differs  -> a human set it, or it predates us. Never write it again.
  if ($last === NULL) {
    if ($current === $desired) {
      $state->set($name, $desired);
      return 'adopted';
    }
    $state->set($name, ['__foreign' => TRUE]);
    return 'kept';
  }
  if (is_array($last) && !empty($last['__foreign'])) {
    return 'kept';
  }
  // Ours once, but changed since. Ownership is surrendered permanently, not just
  // for this run, or the next deploy would claim it back and overwrite.
  if ($current !== $last) {
    $state->set($name, ['__foreign' => TRUE]);
    return 'kept';
  }
  $apply();
  $state->set($name, $desired);
  return 'updated';
};

/**
 * Do something once, and never again if a human later undid it.
 *
 * For "absence treated as drift": the banner re-injected when removed, menu
 * links re-created when deleted. If we recorded creating it and it is now gone,
 * that absence is a decision, not drift.
 *
 * @return string
 *   'created' did it and recorded it. 'exists' already present, nothing to do.
 *   'respected' we created it once, a human removed it, so it stays removed.
 */
$cd_create_once = static function (string $key, bool $exists_now, callable $create): string {
  $state = \Drupal::state();
  $name  = CD_STATE_PREFIX . 'created.' . $key;

  if ($exists_now) {
    $state->set($name, TRUE);
    return 'exists';
  }
  if ($state->get($name)) {
    return 'respected';
  }
  $create();
  $state->set($name, TRUE);
  return 'created';
};

/**
 * Report a provenance decision so a deploy that leaves client work alone is
 * distinguishable from one that trampled it. Before this, drush-recipe.sh
 * treated "both passes failed" as the only fault, so a deploy that deleted the
 * client's menu looked exactly like a healthy one.
 */
$cd_report = static function (string $what, string $verdict): void {
  $note = [
    'kept'      => 'KEPT (client-edited, not touched)',
    'respected' => 'RESPECTED (client removed it, not re-created)',
    'adopted'   => 'adopted (first sighting, left as found)',
    'updated'   => 'updated (still ours)',
    'created'   => 'created',
    'exists'    => 'already present',
  ][$verdict] ?? $verdict;
  echo "  provenance: {$what} — {$note}\n";
};

// 0. Ensure block_content is enabled AND its entity schema (table) exists,
// BEFORE any later section queries it. The announcements banner (#184) needs
// block_content, and the local `make build` path doesn't enable it (only
// start.sh / fix-settings do). TRICKY (#74): module_installer->install() marks
// the module enabled but can FATAL in a post-enable block-discovery query
// (`reusable IN (1)`) before the table is created — an uncaught SQLSTATE[42S02]
// that aborts the whole script. AND once enabled-but-table-less, ANY later
// block_content query (Canvas component discovery, the banner section) fatals.
// So heal it FIRST, at the very top: enable (tolerating the table-less throw),
// then install the entity schema directly if the table is missing. Idempotent.
if (!\Drupal::moduleHandler()->moduleExists('block_content')) {
  try {
    \Drupal::service('module_installer')->install(['block_content']);
    echo "Enabled block_content module (#184).\n";
  }
  catch (\Throwable $e) {
    echo "block_content install() threw (expected table-less #74 quirk) — healing schema next.\n";
  }
}
if (\Drupal::moduleHandler()->moduleExists('block_content')
  && !\Drupal::database()->schema()->tableExists('block_content')) {
  $em = \Drupal::entityTypeManager();
  $em->clearCachedDefinitions();
  \Drupal::service('entity_type.listener')->onEntityTypeCreate($em->getDefinition('block_content'));
  $kv = \Drupal::keyValue('system.schema');
  if (!$kv->has('block_content')) { $kv->set('block_content', 8000); }
  \Drupal::service('plugin.manager.block')->clearCachedDefinitions();
  echo "Installed block_content entity schema (#74 heal, #184).\n";
}

// 1. Set front page to the example.org homepage by UUID lookup.
$home_uuid = '04fb3bc8-42f3-5983-b7f8-0b64cb2c2c9d';
$pages = \Drupal::entityTypeManager()->getStorage('canvas_page')
  ->loadByProperties(['uuid' => $home_uuid]);
if ($pages) {
  $home = reset($pages);
  $front_path = '/page/' . $home->id();
    // GUARDED (#301). This was an unconditional write, twice per deploy, so any
    // deliberate front-page change at /admin/config/system/site-information was
    // silently reverted.
    //
    // NOT plain $cd_owned. On a fresh install page.front is Drupal's '/node',
    // which differs from what we want, so $cd_owned would stamp the key
    // __foreign on first sighting and NEVER set the front page at all. That is
    // the absent-key trap this file documents at the blog CTA. Seed on first
    // sighting, then hand over.
    $fp_key = 'system_site.page_front';
    $fp_state = \Drupal::state()->get(CD_STATE_PREFIX . $fp_key);
    $fp_current = \Drupal::config('system.site')->get('page.front');

    // A DEAD FRONT PAGE IS NOT A DELIBERATE CHOICE.
    //
    // $cd_owned surrenders ownership permanently the moment current differs from
    // what we last wrote. That is right for a human's edit and wrong for a value
    // that has merely gone stale: once stamped __foreign, no later deploy can
    // ever correct it, and if the path no longer resolves the site has no
    // homepage. Measured on staging 2026-08-27:
    //   cd_post_install.system_site.page_front: {__foreign: true}
    //   system.site:page.front: /page/67   (404)
    // The homepage content was intact at /home the whole time. The front page
    // was frozen at a dead path and every deploy reported success (#340).
    //
    // So before consulting ownership: if page.front points at a /page/<id> that
    // no longer loads, or loads unpublished, treat it as stale rather than as
    // somebody's decision. Re-seed and clear the stamp. A front page pointing
    // somewhere that RESOLVES is still respected, even if it is not ours.
    if (is_string($fp_current) && preg_match('#^/page/(\d+)$#', $fp_current, $fp_m)) {
      $fp_target = \Drupal::entityTypeManager()->getStorage('canvas_page')->load($fp_m[1]);
      $fp_dead = !$fp_target
        || (method_exists($fp_target, 'isPublished') && !$fp_target->isPublished());
      if ($fp_dead) {
        \Drupal::configFactory()->getEditable('system.site')
          ->set('page.front', $front_path)
          ->save();
        \Drupal::state()->set(CD_STATE_PREFIX . $fp_key, $front_path);
        $cd_report('Front page', "repaired (was $fp_current, which does not resolve)");
        $fp_state = $front_path;
        $fp_current = $front_path;
      }
    }

    if ($fp_state === NULL) {
      \Drupal::configFactory()->getEditable('system.site')
        ->set('page.front', $front_path)
        ->save();
      \Drupal::state()->set(CD_STATE_PREFIX . $fp_key, $front_path);
      $cd_report('Front page', 'created');
    }
    else {
      $verdict = $cd_owned(
        $fp_key,
        $fp_current,
        $front_path,
        static function () use ($front_path): void {
          \Drupal::configFactory()->getEditable('system.site')
            ->set('page.front', $front_path)
            ->save();
        }
      );
      $cd_report('Front page', $verdict);
    }
} else {
  echo "WARNING: example.org home (UUID $home_uuid) not found. Run the recipe first.\n";
}

// 2. DELETE Byte stock canvas_pages outright.
//
// Unpublish-only isn't enough — id=1 "Home" still resolves at /home and
// can win routing collisions if a logged-in user has the "view unpublished
// content" permission. Hard-delete every Byte stock page; the
// example.org recipe owns the entire canvas_page namespace.
//
// Identification: anything not authored by my recipe. My recipe's pages
// all have example.org-specific titles (example.org —
// Home, Gig City Venturing Facilitator Bank, *Workshop, etc.). The
// /404 page (Page not found) is kept — it's the real Drupal 404.
$storage = \Drupal::entityTypeManager()->getStorage('canvas_page');
$mine_substrings = [
  'Gig City', 'Workshop', 'Linux', 'Tech for Leaders',
  'Hack Sessions', 'Sponsors', 'Calendar', 'Open Source',
  'Venturing', 'Intro to',
  // Apr-27 the client redesign:
  'Programs', 'Services', 'Open for Business', 'Discover',
  // Blog landing page (Apr-29 Eduity-blog import):
  'Blog',
  // Apps gallery detail page (#75):
  'Apps',
];
// AUTHORSHIP GATE, added 2026-08-05. The title-substring test below is a terrible
// identity check: it is deny-by-default over loadMultiple(), so ANY page a human
// creates whose title happens not to contain one of those 16 words is hard-deleted
// on the next deploy — twice, since drush-recipe.sh runs this script on both
// passes. A client page called "Membership FAQ" or "Volunteer" simply disappears,
// logged as "Deleting Byte stock page". Renaming a legitimate page has the same
// effect. Reported by the client as menu items and pages "keeping disappearing".
//
// Byte's stock pages are created by the recipe as uid 1. Anything a person makes
// in the admin UI carries THEIR uid (the client is uid 2 on production). So refusing to
// delete pages owned by anyone else keeps the stock sweep working on a fresh
// install while making it structurally incapable of eating the client's work.
//
// This is a probe of the live system, not tracked state — the answer IS the
// content, and a restored database carries it.
$cd_recipe_owner = 1;
$deleted = 0;
$protected = 0;
foreach ($storage->loadMultiple() as $page) {
  if ($page->toUrl()->toString() === '/404') continue;
  $title = $page->label();
  $is_mine = false;
  foreach ($mine_substrings as $substr) {
    // Case-insensitive — 'Open Source' must match 'What is open source?' too.
    if (stripos($title, $substr) !== false) { $is_mine = true; break; }
  }
  if ($is_mine) continue;

  $owner_id = (int) ($page->get('owner')->target_id ?? $cd_recipe_owner);
  if ($owner_id !== $cd_recipe_owner) {
    echo "KEEPING human-authored page \"{$title}\" (id={$page->id()}, owner uid={$owner_id}) — not ours to delete.\n";
    $protected++;
    continue;
  }

  echo "Deleting Byte stock page: {$title} (id={$page->id()}, url={$page->toUrl()->toString()}).\n";
  $page->delete();
  $deleted++;
}
echo "Deleted $deleted Byte stock pages" . ($protected ? ", kept $protected human-authored page(s)" : "") . ".\n";

// 2b. Delete unwanted blog nodes by UUID:
//     - Byte's stock SaaS-template "expense visibility" placeholder posts
//       (recipe ships these every install)
//     - Eduity Substack archive posts that were imported in the Apr round
//       and removed per the client's May 4 ask ("Delete the Eduity blog posts and
//       replace with items in https://example.org/blog"). The 3
//       example.org posts now ship via recipe YAMLs at
//       content/node/blog-2025-{08,09}-*.yml; this list is the inverse
//       (everything the YAMLs USED to ship, but no longer should).
//
// Idempotent: nodes not present (already deleted, never imported) are
// silently skipped. Authorial blog posts created in the Drupal admin UI
// after deploy are NOT touched — only the explicit UUIDs below.
$stock_blog_uuids = [
  // Byte recipe stock placeholders
  'a7e4d81b-df75-4744-850e-c2ac4f8a3048', // The hidden costs of manual expense processing
  '9901ec9b-d7b7-4ec0-8620-938bf2441115', // Why real-time expense visibility matters more than you think
  'd298a745-72ba-485e-8614-91b30fb30df9', // How automated approvals transform expense management

  // Eduity Substack archive (Apr round, removed May 4 per the client)
  '3366e1bb-2c22-4862-a30b-2b7a2a8064fa', // Lessons from (Re)Starting Eduity: A Problem and a Product
  '9ab6687e-f203-4d7b-aa3a-860db8cd140e', // Lessons from (Re)Starting Eduity: Focus on Functionality
  '3a8442c9-9211-41ea-a8c6-ea405e85cece', // Developing Community Technology Leadership
  'd89d8f4d-dae7-410b-abae-4bea655a36a4', // Lessons from (Re)Starting Eduity: Simplify
  '0ca3b7d8-7c17-46e1-a912-2afecd9c9297', // Eduity Alpha-Version Launches!
  '1ad445c3-3b46-407b-a1ad-563424e82c42', // Job Mapping
  '1a62a47b-7b39-4ce3-aca3-293b1e4f7e7a', // On Smartness
  '91865688-7208-4f50-af9c-60311f263b26', // Gig City Startup Launches Job-Mapping
  '622bd89c-45bb-4382-a538-4e875fa40a82', // Mapping Jobs to Close the Skills Gap
  '195f7839-2d6f-4f35-a1d5-42a10a446949', // Why Everyone Should Do Workforce Planning
  '9a437451-7e8d-435c-a023-00f81c0c22c8', // Do You Plan Your Workforce?
  '1917bd5d-8616-454f-ab3e-688e82677fda', // How (and Why) to Plan Workforce 2
  'e9edb488-3e1a-40dc-aacf-5207658e2227', // The Executive Function: Three Essential Elements
  'a98f130c-f5bc-499e-ad79-90a9f64f5ca9', // Customer Value and the Value Chain
  'd2bb80d2-3f6f-4921-a8a6-4a96865149d3', // Capabilities and Their Development
];
$node_storage = \Drupal::entityTypeManager()->getStorage('node');
$blog_deleted = 0;
foreach ($stock_blog_uuids as $uuid) {
  $nodes = $node_storage->loadByProperties(['uuid' => $uuid]);
  foreach ($nodes as $node) {
    if ($node->bundle() === 'blog') {
      echo "Deleting unwanted blog node: {$node->label()}\n";
      $node->delete();
      $blog_deleted++;
    }
  }
}
echo "Deleted $blog_deleted unwanted blog nodes (Byte stock + Eduity archive).\n";


// 3. Delete Byte stock main-menu links not in the example.org recipe.
$keep_uuids = [
  '1dfc69d0-aec6-501a-9cda-aae7fc08aba2', // Programs
  'f538d02e-2ff3-5601-bc48-4d391f77e94e', // Facilitator Bank
  '3b1d7845-9fa4-5474-8385-8522cbcdcf82', // Let's Learn Linux
  '1237a4fb-ce89-5250-a166-a0992078b074', // Workshops
  '102cbc9d-ee4c-53ac-9bb7-14579b5f118a', // Basic Drupal
  '6205bbb8-585b-52d1-92fa-b93f75da17f8', // Nextcloud
  '4ab83889-7511-5707-990f-f76c5e28c9bc', // Tech for Leaders (now under Programs)
  'f529865a-de5f-5fca-b695-3016759337f4', // Hack Sessions
  '8b4ef21a-45f5-5417-8002-17d49757e18a', // Events (was Calendar)
  'f18d3cf1-5d9c-5858-9d97-e7c67a9b8386', // Sponsors
  '355726c1-cf0f-5e4a-9291-cdef42fc7b50', // Benefits
  'ef282f7b-dd50-5693-babb-e7eeeb774074', // Blog
  '3c410cad-80f5-52f8-bdb1-5a4c736a211a', // Contact
  '29a72eb0-4df9-4275-8562-c20de0ba3544', // Discover Open Source (Programs child)
  '70e50dd3-0385-4f28-9013-a003a9ce03db', // Open for Business (Programs child)
  '7de11058-6bca-431c-a925-65ebdaa70159', // Gig City Venturing (Programs child)
  'df42f5c0-d51d-4660-b48b-5de51723e7ee', // Services (top-level)
  'e15175c0-a11f-4612-9cf2-dd191c653ef0', // Join (membership form, May 4 round)
  'd841180b-f1d9-496a-a3bc-773ff2da93ac', // Strategic Planning Tool (#68, under Tech for Leaders)
];
// STOPPED DELETING 2026-08-05. This loop used $keep_uuids as a deny-by-default
// allowlist over every link in the main menu: anything whose UUID was not in the
// hardcoded list got hard-deleted, on every deploy, twice.
//
// A link a human adds in the admin UI gets a fresh random UUID, so it can NEVER be
// in a list that lives in git. Deny-by-default therefore guaranteed that every menu
// item the client ever added was deleted on our next deploy. That is the reported
// "the Calendar item keeps disappearing from the top nav" — he re-adds it, we
// delete it, repeat.
//
// menu_link_content carries no owner/uid, so unlike canvas_page above there is no
// authorship signal to gate on. Rather than guess, this now REPORTS what it does
// not recognise instead of destroying it. Byte's stock links were swept long ago
// (all 19 links on production are ours and on this list), so on a live site this is
// a no-op; on a fresh install a stray stock link is a cosmetic problem, which is
// strictly better than deleting a client's navigation.
//
// If a genuine Byte stock link ever needs removing, name its UUID here and delete
// exactly that. Name what you delete; never delete what you do not recognise.
$cd_byte_stock_link_uuids = [
  // (empty by design — add a specific UUID only when it is known to be Byte stock)
];
$mlc = \Drupal::entityTypeManager()->getStorage('menu_link_content');
$deleted = 0;
$unrecognised = [];
foreach ($mlc->loadByProperties(['menu_name' => 'main']) as $link) {
  if (in_array($link->uuid(), $cd_byte_stock_link_uuids, true)) {
    echo "Deleting known Byte stock menu link: {$link->getTitle()} (UUID {$link->uuid()}).\n";
    $link->delete();
    $deleted++;
    continue;
  }
  if (!in_array($link->uuid(), $keep_uuids, true)) {
    $unrecognised[] = "{$link->getTitle()} (UUID {$link->uuid()})";
  }
}
echo "Deleted $deleted known Byte stock menu links.\n";
if ($unrecognised) {
  echo "KEEPING " . count($unrecognised) . " menu link(s) this recipe does not own — previously these were deleted:\n";
  foreach ($unrecognised as $u) {
    echo "  - $u\n";
  }
}

// 3a. Reconcile menu link parents — ensures Programs / Workshops sub-trees
//     stay nested even if a parent menu link gets deleted + re-created
//     mid-session (which clears children's parent reference).
$expected_parents = [
  // Programs (parent UUID 1dfc69d0...) children:
  '3b1d7845-9fa4-5474-8385-8522cbcdcf82' => '1dfc69d0-aec6-501a-9cda-aae7fc08aba2', // Let's Learn Linux
  'f538d02e-2ff3-5601-bc48-4d391f77e94e' => '1dfc69d0-aec6-501a-9cda-aae7fc08aba2', // Facilitator Bank
  '4ab83889-7511-5707-990f-f76c5e28c9bc' => '1dfc69d0-aec6-501a-9cda-aae7fc08aba2', // Tech for Leaders
  '29a72eb0-4df9-4275-8562-c20de0ba3544' => '1dfc69d0-aec6-501a-9cda-aae7fc08aba2', // Discover Open Source
  '70e50dd3-0385-4f28-9013-a003a9ce03db' => '1dfc69d0-aec6-501a-9cda-aae7fc08aba2', // Open for Business
  '7de11058-6bca-431c-a925-65ebdaa70159' => '1dfc69d0-aec6-501a-9cda-aae7fc08aba2', // Gig City Venturing
  // Calendar (8b4ef21a…) is deliberately ABSENT from this list. It used to be
  // pinned under Programs here, which is the second reason the client could not
  // move it to the top nav: even if his edit had survived section 3's allowlist,
  // this reconciler would have dragged it back under Programs on the next
  // deploy. It now lives at the root of the main menu — see section 5a-i.
  // Workshops (parent UUID 1237a4fb...) children:
  '102cbc9d-ee4c-53ac-9bb7-14579b5f118a' => '1237a4fb-ce89-5250-a166-a0992078b074', // Basic Drupal
  '6205bbb8-585b-52d1-92fa-b93f75da17f8' => '1237a4fb-ce89-5250-a166-a0992078b074', // Nextcloud
];
  // GUARDED (#301). This reconciler is the SECOND mechanism that fought the client
  // over the Calendar link, and until now the fix was to exempt Calendar from the
  // list above -- leaving it live for the other eight. Dragging a link out of a
  // dropdown in /admin/structure/menu is one of the most ordinary admin actions
  // there is, and this dragged it back, twice per deploy, forever.
  //
  // $cd_owned is safe here specifically because the recipe's own menu-link YAML
  // sets `parent` to these same values, so on a fresh install current === desired
  // and the key is ADOPTED rather than read as foreign. Checked before using it:
  // 05-basic-drupal.yml carries `parent: menu_link_content:1237a4fb-...`. That is
  // the absent-key trap documented at the blog-CTA seed, and it does not apply.
  //
  // Reported through $cd_report, not a bare echo, so the deploy-safety harness can
  // see the decision -- it greps for `provenance:`.
  foreach ($expected_parents as $child_uuid => $parent_uuid) {
    $children = $mlc->loadByProperties(['uuid' => $child_uuid]);
    $child = reset($children);
    if (!$child) continue;
    $expected = "menu_link_content:{$parent_uuid}";
    $verdict = $cd_owned(
      "menu_parent.{$child_uuid}",
      $child->getParentId(),
      $expected,
      static function () use ($child, $expected): void {
        $child->set('parent', $expected);
        $child->save();
      }
    );
    $cd_report("Menu parent \"{$child->getTitle()}\"", $verdict);
  }

// Recipe 08 — explicit Canvas SDC component registration.
//
// All cd-* SDC components in themes/byte_theme/components/cd-*/ need
// matching `canvas.component.sdc.byte_theme.cd-*` config entities
// (with version hashes) before home.yml / calendar.yml can reference
// them. Today this fires as a SIDE EFFECT of `drush recipe` via
// Canvas's RecipeSubscriber listening on PreImportEvent — but that
// dependency is invisible from our recipe. Calling it directly here
// makes the contract explicit and idempotent (Canvas re-uses existing
// component configs if their version hash hasn't changed).
//
// See docs/REBUILD.md for the full reproducibility contract.
//
// Guarded (#150): on a from-zero build the build pipeline already ran
// generateComponents() via scripts/regen-canvas-components.php (BEFORE the Byte
// recipe, to reconcile our forked byte_theme SDCs with the recipe's pinned
// component configs) AND the recipe engine fires it as a PreImportEvent side
// effect. This call is the belt-and-suspenders third path. It can throw a
// Canvas-internal TypeError (ComponentInputs::resolveConfigSchemaMapping wants
// an array; a content template whose block component carries a JSON-string
// `inputs` — e.g. block.system_breadcrumb_block in the Byte recipe's
// blog.full/page.full templates — trips it). That validation quirk must not
// abort post_install when components are already registered, so swallow it and
// log. The earlier regen step is the authoritative generation.
if (\Drupal::hasService(\Drupal\canvas\ComponentSource\ComponentSourceManager::class)) {
  try {
    \Drupal::service(\Drupal\canvas\ComponentSource\ComponentSourceManager::class)
      ->generateComponents();
    echo "Canvas SDC components registered (generateComponents).\n";
  }
  catch (\Throwable $e) {
    echo "generateComponents() skipped (already registered upstream; Canvas schema quirk: "
      . substr($e->getMessage(), 0, 80) . ").\n";
  }
}

// Calendar — Feed entity instances (RECIPE-04 §10.6 step 8).
//
// The 2 Feed Type configs ship via recipe YAML. The Feed entities
// (actual "subscribe to this URL" instances with field_source
// defaults) are content, not structure, so they belong here.
// Idempotent: looks up by label, updates or creates.
//
// Feed Type config: feeds.feed_type.ical_calendar.yml (ONE generic type).
// Source URLs: documented in docs/RECIPE-04-CALENDAR-RIVER.md §10.4.
//
// ONE generic feed type (#229 / the client): the two demo feeds live on
// the generic `ical_calendar` type, keyed by a stable per-instance $key. The
// old cherry_st_tavern + drupal_users_group feed *types* were near-identical
// duplicates and are deleted from the recipe — this block migrates any feed
// instance that still sits on an old type onto `ical_calendar` (re-create with
// same title+source, then delete the old-type instance; imported events
// re-populate on import, deduped on field_import_uid, so nothing is lost).
if (\Drupal::moduleHandler()->moduleExists('feeds')) {
  $feed_type_id = 'ical_calendar';
  // Per-instance config, keyed by a stable slug. `title` identifies the Feed
  // entity (idempotent upsert); `term_uuid` drives the field_source backfill.
  $feed_configs = [
    'cherry_st_tavern' => [
      'title' => 'Cherry St Tavern',
      'source' => 'https://calendar.google.com/calendar/ical/96da15a762450c1ace3c7ce5a901a47165d1ba644922321e01d508b333886e19%40group.calendar.google.com/public/basic.ics',
      'term_uuid' => '7716b966-f189-4240-9a33-8d2c5701046a',
    ],
    'drupal_users_group' => [
      'title' => 'Gig City Drupal Users Group',
      'source' => 'https://www.meetup.com/gigcity-drupal-users-group/events/ical',
      'term_uuid' => '8d372a67-a03e-4264-afb6-4a381e0be06e',
    ],
    // C.D's own events. The event_source term for this shipped in April as a
    // placeholder for 'future example.org calendar feeds'; this is that.
    // Adding it here rather than through /admin/content/feed because a UI-added
    // feed is content, so staging loses it on reseed and production only keeps
    // it if a weekly backup happened to land in between.
    //
    // Mailfence publishes two URL shapes. /pub/ical/ is the public one and is
    // what this needs; /docs/ is the private documents area and answers 401.
    'gig_city_demo' => [
      'title' => 'example.org Events',
      'source' => 'https://mailfence.com/pub/ical/group-example.org%20Events',
      'term_uuid' => 'b2ab25eb-6050-497f-a243-c41f66f78083',
    ],
  ];

  $feed_storage = \Drupal::entityTypeManager()->getStorage('feeds_feed');

  // Create/upsert the two demo feeds on the generic ical_calendar type, and
  // map each (by title) → its source term id for the field_source backfill.
  // Now that both feeds share ONE type, the backfill keys on the Feed's title,
  // not its bundle.
  $title_to_tid = [];
  $new_feed_by_title = [];
  foreach ($feed_configs as $key => $cfg) {
    // Resolve source term by UUID (stable across deploys).
    $terms = \Drupal::entityTypeManager()->getStorage('taxonomy_term')
      ->loadByProperties(['uuid' => $cfg['term_uuid']]);
    $term = reset($terms);
    if (!$term) {
      echo "WARNING: event_source term with UUID {$cfg['term_uuid']} not found — skipping feed $key.\n";
      continue;
    }
    $title_to_tid[$cfg['title']] = $term->id();

    // Upsert, but the source URL is the client's to change (#301).
    //
    // This used to call setSource() unconditionally on every deploy, so editing
    // a feed's URL at /admin/content/feed reverted on the next one. That fought
    // #229, which made that form work in the first place, and #256, which asks
    // for more feeds to be added. Now the URL is only rewritten while it is
    // still the one we wrote.
    $feeds = $feed_storage->loadByProperties(['type' => $feed_type_id, 'title' => $cfg['title']]);
    if (!$feeds) {
      $feed = \Drupal\feeds\Entity\Feed::create([
        'type' => $feed_type_id,
        'title' => $cfg['title'],
        // Owner is corrected at the end of this script, once the content
        // owner account is known to exist.
        'uid' => 1,
      ]);
      $feed->setSource($cfg['source']);
      $feed->save();
      \Drupal::state()->set(CD_STATE_PREFIX . "feed.source.{$cfg['title']}", $cfg['source']);
      echo "Created Feed: {$cfg['title']} → {$cfg['source']} (source term: {$term->label()}, tid={$term->id()}).\n";
    }
    else {
      $feed = reset($feeds);
      $verdict = $cd_owned(
        "feed.source.{$cfg['title']}",
        $feed->getSource(),
        $cfg['source'],
        static function () use ($feed, $cfg): void {
          $feed->setSource($cfg['source']);
          $feed->save();
        }
      );
      $cd_report("Feed source \"{$cfg['title']}\"", $verdict);
    }
    $new_feed_by_title[$cfg['title']] = $feed;
  }

  // Migration (upgrade path from the 3-type layout): move events that were
  // imported by a now-removed demo-type Feed onto the matching new
  // ical_calendar Feed, THEN delete the old-type instances. Doing the re-point
  // BEFORE the delete means no event is ever left with a dangling feeds_item
  // reference. Match old→new by title (the demo feed titles are stable).
  foreach (['cherry_st_tavern', 'drupal_users_group'] as $old_type) {
    $stale = $feed_storage->loadByProperties(['type' => $old_type]);
    foreach ($stale as $old_feed) {
      $new_feed = $new_feed_by_title[$old_feed->label()] ?? NULL;
      if ($new_feed) {
        $moved = 0;
        // feeds_item is a custom field type — query its target_id column
        // explicitly (loadByProperties on the bare field name is unreliable
        // for non-entity_reference field types).
        $orphan_ids = \Drupal::entityQuery('node')
          ->condition('type', 'event')
          ->condition('feeds_item.target_id', $old_feed->id())
          ->accessCheck(FALSE)
          ->execute();
        foreach (\Drupal::entityTypeManager()->getStorage('node')->loadMultiple($orphan_ids) as $on) {
          $on->set('feeds_item', ['target_id' => $new_feed->id()]);
          $on->save();
          $moved++;
        }
        echo "Re-pointed $moved event(s) from removed feed '{$old_feed->label()}' ($old_type) → ical_calendar Feed {$new_feed->id()}.\n";
      }
      $old_feed->delete();
      echo "Deleted old-type Feed instance '{$old_feed->label()}' ($old_type).\n";
    }
  }
  // Delete the orphaned old feed_type config entities on already-built sites
  // (the recipe no longer ships them, but the recipe installer won't remove
  // config it previously installed — so remove it here).
  foreach (['cherry_st_tavern', 'drupal_users_group'] as $old_type) {
    $old_cfg = \Drupal::configFactory()->getEditable("feeds.feed_type.$old_type");
    if (!$old_cfg->isNew()) {
      $old_cfg->delete();
      echo "Deleted orphaned feed type config feeds.feed_type.$old_type.\n";
    }
  }

  // Trigger an import on each feed inline so /calendar populates on first boot.
  // Idempotent: Feeds dedups on field_import_uid (unique=1 in the mapping), so
  // re-running upserts existing nodes and creates new ones.
  foreach ($new_feed_by_title as $title => $feed) {
    try {
      $feed->import();
      echo "  Imported feed '{$title}'.\n";
    }
    catch (\Exception $e) {
      echo "  WARNING: import of '{$title}' failed: " . $e->getMessage() . "\n";
    }
  }

  // Backfill field_source on imported events by mapping the Feed's TITLE →
  // taxonomy term (both demo feeds share the ical_calendar type now, so the
  // old bundle-keyed mapping no longer distinguishes them). Pre-load every
  // referenced Feed in one query.
  $events = \Drupal::entityTypeManager()->getStorage('node')
    ->loadByProperties(['type' => 'event']);
  $feed_ids = [];
  foreach ($events as $n) {
    if (!$n->get('feeds_item')->isEmpty() && $n->get('field_source')->isEmpty()) {
      $fid = $n->get('feeds_item')->target_id;
      if ($fid) {
        $feed_ids[$fid] = TRUE;
      }
    }
  }
  $feeds = $feed_ids
    ? \Drupal\feeds\Entity\Feed::loadMultiple(array_keys($feed_ids))
    : [];

  $updated = 0;
  foreach ($events as $n) {
    if (!$n->get('feeds_item')->isEmpty() && $n->get('field_source')->isEmpty()) {
      $feed_id = $n->get('feeds_item')->target_id;
      if ($feed_id && isset($feeds[$feed_id])) {
        $feed = $feeds[$feed_id];
        if (isset($title_to_tid[$feed->label()])) {
          $n->set('field_source', $title_to_tid[$feed->label()]);
          $n->save();
          $updated++;
        }
      }
    }
  }
  if ($updated > 0) {
    echo "Backfilled field_source on $updated imported events.\n";
  }

  // Fix the "Save button does nothing" bug on the feed add/edit form (#229).
  // The Feeds default form display exposes an "Authored by" (uid) entity
  // autocomplete that requires the exact "Name (uid)" format; a content editor
  // submitting anything else fails validation with "There are no users
  // matching …" — the save silently errors and Save looks broken (reproduced on
  // prod 2026-07-11). Hide uid + created on every feed form display so the
  // author defaults to the current user and Save works. The recipe ships the
  // ical_calendar form-display config, but the installer won't overwrite an
  // existing (Feeds-default) active display on a deployed site, so force it here
  // for every feed type present.
  $efd_repo = \Drupal::service('entity_display.repository');
  foreach (\Drupal::entityTypeManager()->getStorage('feeds_feed_type')->loadMultiple() as $ft_id => $ft) {
    $fd = $efd_repo->getFormDisplay('feeds_feed', $ft_id, 'default');
    $changed = FALSE;
    foreach (['uid', 'created'] as $field) {
      // $cd_create_once inverted: what is recorded is the REMOVAL. Stripping
      // these on every deploy meant an editor who put Authored by / Authored on
      // back on a feed form lost them again at the next one (#301).
      $verdict = $cd_create_once(
        "feed_form_hidden.$ft_id.$field",
        $fd->getComponent($field) === NULL,
        static function () use ($fd, $field, &$changed): void {
          $fd->removeComponent($field);
          $changed = TRUE;
        }
      );
      $cd_report("Feed form $ft_id: $field hidden", $verdict);
    }
    if ($changed) {
      $fd->save();
      echo "Hid uid/created on the $ft_id feed form (Save-button fix, #229).\n";
    }
  }
}

// 4. Override Byte stock SaaS CTA on blog detail pages.
//
// The Byte recipe ships canvas.content_template.node.blog.full with a stock
// "Get ready to transform your operations / Sign up for a free trial" CTA
// (component UUID 4305752c-db60-48dc-837b-c7a12dd656fe) + two buttons. That
// copy is appropriate for a B2B SaaS landing page — wrong for the Gig City
// Digital member-co-op blog. Swap to a "Pre-join the co-op" CTA pointing at
// the homepage #contact form, and drop the secondary "Learn more" button
// (single CTA reads cleaner under a blog post).
//
// Idempotent: keys are stable, re-running with the same target inputs is
// a no-op (config save short-circuits identical values).
$blog_tpl = \Drupal::configFactory()->getEditable('canvas.content_template.node.blog.full');
$tree = $blog_tpl->get('component_tree');
// SHAPE-PRESERVING read/write for component `inputs` (#288).
//
// `inputs` can legitimately arrive as EITHER a JSON string or an already-decoded
// array, depending on when in the deploy this runs:
//   - straight after `drush recipe byte` it is a STRING (that is what the Byte
//     recipe ships and what the recipe engine imports)
//   - after regen-canvas-components.php's post-recipe pass it is an ARRAY (it
//     decodes content_template inputs so Canvas's cron health check stops
//     TypeError-ing — see #288)
//
// This block used to assume "string" unconditionally and died the moment the
// decode landed:
//   TypeError: json_decode(): Argument #1 ($json) must be of type string, array given
// It aborted post_install at THIS line — around 1,000 lines before §10, which
// provisions the announcements banner — so the banner silently stopped being
// re-added to the header and vanished site-wide while every page still returned
// HTTP 200. One unguarded json_decode, one missing banner, no error page.
//
// Read tolerantly, and write back in the SAME shape we found, so this section
// never changes the shape out from under whatever runs next. The is_string()
// idiom is already used at the §8 hero block and the §10 banner block below.
$cd_inputs_read = static function ($raw): array {
  if (is_array($raw)) { return $raw; }
  return is_string($raw) ? (json_decode($raw, TRUE) ?: []) : [];
};
$cd_inputs_write = static function (array $value, $original) {
  // Original was a string -> hand back a string. Original was an array (or
  // absent) -> hand back an array. Never coerce.
  return is_string($original)
    ? json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
    : $value;
};

  if (is_array($tree) && isset($tree['4']) && $tree['4']['component_id'] === 'sdc.byte_theme.cta') {
    // OWNED, NOT CONVERGED (#301). This block used to force-write eleven values on
    // every deploy and then delete a component. It is the blog CTA, so it sits on
    // every post: a rewritten heading, a retitled button or a changed link all
    // reverted on the next deploy, and a second button could not exist at all.
    //
    // Each input is keyed separately so the client can edit one and keep the rest
    // maintained. Surrendering 'heading_text' should not also surrender the href.
    $cta_raw    = $tree['4']['inputs'] ?? [];
    $cta_inputs = $cd_inputs_read($cta_raw);
    $cta_seed = [
      'heading_text' => 'Want updates from example.org?',
      'text'         => 'Pre-join the co-op to receive new posts, workshop schedules, and member updates.',
      'text_align'   => 'center',
      'level'        => 2,
    ];
    // ABSENT is not FOREIGN. $cd_owned decides ownership by comparing the current
    // value to the desired one, so a key that does not exist yet reads as "someone
    // else's" and would never be seeded — not even on a fresh install. That helper
    // was written for values that always exist (a feed always has a source). A
    // component input may simply be missing, so absence is handled here first:
    // seed it, and record it as ours so later deploys can still maintain it.
    // UPSTREAM'S DEFAULT IS NOT A HUMAN'S DECISION, and $cd_owned cannot tell the
    // difference. It decides ownership by comparing current to desired, so on any
    // site still carrying Byte's stock copy the FIRST sighting reads
    // present-and-different, stamps the key __foreign, and never writes it again.
    // Permanently.
    //
    // That is why every blog post on staging and production kept serving
    // "Get ready to transform your operations" after the CTA was supposedly
    // fixed, on deploys that reported success and post_install runs that exited
    // 0. Measured on staging 2026-08-27: active config still stock, our copy
    // absent, both passes green.
    //
    // Same shape as the legal-page seed-once rule ($cd_legal_placeholder): match
    // the KNOWN upstream string and treat it as unowned. A value that is neither
    // upstream's nor ours is a real edit and is still left alone. Writing state
    // here also clears an existing __foreign stamp, so sites already frozen by
    // the old logic heal themselves on the next deploy.
    $cta_upstream_stock = [
      'heading_text' => ['Get ready to transform your operations'],
      'text'         => ['Sign up for a free trial and discover a world of possibilities to elevate your outreach and engagement strategies'],
    ];
    foreach ($cta_seed as $cta_k => $cta_v) {
      if (!array_key_exists($cta_k, $cta_inputs)) {
        $cta_inputs[$cta_k] = $cta_v;
        \Drupal::state()->set(CD_STATE_PREFIX . "blog_cta.$cta_k", $cta_v);
        $cd_report("Blog CTA $cta_k", 'created');
        continue;
      }
      if (in_array((string) $cta_inputs[$cta_k], $cta_upstream_stock[$cta_k] ?? [], TRUE)) {
        $cta_inputs[$cta_k] = $cta_v;
        \Drupal::state()->set(CD_STATE_PREFIX . "blog_cta.$cta_k", $cta_v);
        $cd_report("Blog CTA $cta_k", 'created (was upstream stock, not a client edit)');
        continue;
      }
      $verdict = $cd_owned(
        "blog_cta.$cta_k",
        $cta_inputs[$cta_k],
        $cta_v,
        static function () use (&$cta_inputs, $cta_k, $cta_v): void { $cta_inputs[$cta_k] = $cta_v; }
      );
      $cd_report("Blog CTA $cta_k", $verdict);
    }
    $tree['4']['inputs'] = $cd_inputs_write($cta_inputs, $cta_raw);

    if (isset($tree['4:actions:0']) && $tree['4:actions:0']['component_id'] === 'sdc.byte_theme.button') {
      $btn_raw    = $tree['4:actions:0']['inputs'] ?? [];
      $btn_inputs = $cd_inputs_read($btn_raw);
      $btn_seed = [
        'variant'    => 'primary',
        'size'       => 'medium',
        'label'      => 'Pre-join',
        'icon'       => 'arrow-right',
        'icon_first' => false,
        'disabled'   => false,
        'href'       => '/#contact',
      ];
      // Same upstream-stock rule as the CTA text above. Byte ships this button
      // labelled "Get started"; that is its default, not the client's wording, and
      // treating it as a client edit froze the label permanently. `href` already
      // matched our seed, which is why the button looked half-converted.
      $btn_upstream_stock = [
        'label' => ['Get started'],
      ];
      foreach ($btn_seed as $btn_k => $btn_v) {
        if (!array_key_exists($btn_k, $btn_inputs)) {
          $btn_inputs[$btn_k] = $btn_v;
          \Drupal::state()->set(CD_STATE_PREFIX . "blog_cta.button.$btn_k", $btn_v);
          $cd_report("Blog CTA button $btn_k", 'created');
          continue;
        }
        if (in_array((string) $btn_inputs[$btn_k], $btn_upstream_stock[$btn_k] ?? [], TRUE)) {
          $btn_inputs[$btn_k] = $btn_v;
          \Drupal::state()->set(CD_STATE_PREFIX . "blog_cta.button.$btn_k", $btn_v);
          $cd_report("Blog CTA button $btn_k", 'created (was upstream stock, not a client edit)');
          continue;
        }
        $verdict = $cd_owned(
          "blog_cta.button.$btn_k",
          $btn_inputs[$btn_k],
          $btn_v,
          static function () use (&$btn_inputs, $btn_k, $btn_v): void { $btn_inputs[$btn_k] = $btn_v; }
        );
        $cd_report("Blog CTA button $btn_k", $verdict);
      }
      $tree['4:actions:0']['inputs'] = $cd_inputs_write($btn_inputs, $btn_raw);
    }

    // The secondary button: remove Byte's stock one ONCE, then never again.
    //
    // This was a bare unset() on every deploy, so a second button the client added
    // was deleted before anyone saw it. $cd_create_once inverted: what we record is
    // the removal, and once recorded, a button present later is the client's and
    // stays. Deleting a component on every deploy was the least defensible line in
    // this file.
    $verdict = $cd_create_once(
      'blog_cta.secondary_button_removed',
      !isset($tree['4:actions:1']),
      static function () use (&$tree): void { unset($tree['4:actions:1']); }
    );
    $cd_report('Blog CTA secondary button removal', $verdict);

  // Write via raw active-config storage, NOT configFactory->save() (#150). A
  // typed save re-validates the WHOLE component_tree, and this template carries
  // a block.system_breadcrumb_block whose `inputs` is a JSON string — Canvas's
  // ComponentInputs::resolveConfigSchemaMapping() expects an array and
  // TypeErrors on the string, aborting post_install. The raw storage write is
  // how the recipe engine itself imports these templates (string inputs and
  // all), so it's the consistent path. We only mutated the CTA's inputs above.
  //
  // MUST go through $cd_raw_config_write (see the helper at the top of this file),
  // not config.storage->write() directly. Section 4b below re-fetches this exact
  // config 20 lines from here; without the ConfigFactory reset it gets the stale
  // pre-write object and writes it back, reverting everything set above (#292).
  $blog_full = $blog_tpl->getRawData();
  $blog_full['component_tree'] = $tree;
  $cd_raw_config_write('canvas.content_template.node.blog.full', $blog_full);
  echo "Updated blog detail-page CTA (canvas.content_template.node.blog.full).\n";
}

// 4b. Drop the duplicate breadcrumb on nodes (#236).
//
// The Byte recipe's node.blog.full + node.page.full content templates each ship
// a root-level `block.system_breadcrumb_block` component, so every blog post and
// basic page renders the breadcrumb TWICE: once from page.html.twig's header
// `{{ breadcrumb }}` (the #68 fix, which also covers Canvas pages) and once from
// this content-template block. Canvas landing pages (/, /calendar, /apps) have no
// content-template block, so they already show exactly one — matching them means
// removing the block here. Raw active-config write (same reason as §4: these
// templates carry block.* components whose `inputs` is a JSON string, which a
// typed save TypeErrors on). Idempotent: no-op once the block is gone. Runs AFTER
// regen-canvas-components.php repins these templates, so the removal sticks on
// every deploy. Keep page.html.twig's `{{ page.breadcrumb }}` region-drop too —
// it's a harmless cleanup of an always-empty region, not the actual duplicate.
// GUARDED (#301). Was an unconditional delete on every deploy, so a site-builder
// who deliberately put a breadcrumb back on a content template lost it again next
// time. It was the last unguarded DELETE in this file, which makes it the one
// whose damage cannot be undone by re-running anything.
//
// Measured 2026-08-22 before changing it: the block is ABSENT from both templates
// in steady state and this removal does not re-fire. The comment's claim that it
// "sticks on every deploy" described intent, not behaviour -- the removal happened
// once and stayed. So the only thing that can put the block back is a human, and
// deleting it again is exactly the #301 failure.
//
// $cd_create_once INVERTED, the same shape as the Byte social-block removal
// further down: what is recorded is the REMOVAL. Absent means the removal is done.
foreach (['node.blog.full', 'node.page.full'] as $tpl_id) {
  $tpl = \Drupal::configFactory()->getEditable('canvas.content_template.' . $tpl_id);
  $tree = $tpl->get('component_tree');
  if (!is_array($tree)) {
    continue;
  }
  $has_crumb = FALSE;
  foreach ($tree as $item) {
    if (($item['component_id'] ?? '') === 'block.system_breadcrumb_block' && empty($item['parent_uuid'])) {
      $has_crumb = TRUE;
      break;
    }
  }
  $removed = FALSE;
  $verdict = $cd_create_once(
    'template.breadcrumb_removed.' . $tpl_id,
    !$has_crumb,
    static function () use (&$tree, &$removed): void {
      foreach ($tree as $k => $item) {
        if (($item['component_id'] ?? '') === 'block.system_breadcrumb_block' && empty($item['parent_uuid'])) {
          unset($tree[$k]);
          $removed = TRUE;
        }
      }
    }
  );
  if ($removed) {
    // Raw write: these templates carry block.* components whose `inputs` is a JSON
    // string, which a typed save TypeErrors on. $cd_raw_config_write resets the
    // ConfigFactory cache afterwards (see its doc block).
    $raw = $tpl->getRawData();
    $raw['component_tree'] = $tree;
    $cd_raw_config_write('canvas.content_template.' . $tpl_id, $raw);
  }
  $cd_report("Breadcrumb removal from $tpl_id", $verdict);
}

// 5. Idempotently create the "Join" main-menu link → /membership.
//
// Drupal Recipes' default-config import skipped the `19-membership.yml`
// menu_link_content content file on the May 4 staging redeploy — the
// 18 originals from the Apr round all imported, but the new May 4
// addition didn't. Workaround: create the menu link here by UUID.
// Idempotent: skips if a link with this UUID already exists (whether
// from the YAML import or a prior post_install run).
//
// If the YAML import starts working in a future Drupal Recipes version,
// this block becomes a no-op (UUID already present). Safe to leave.
$join_uuid = 'e15175c0-a11f-4612-9cf2-dd191c653ef0';
// GUARDED (#301). Was `if (!$existing) { create }` -- an existence probe, so a
// client deleting "Join" from the main menu got it back twice per deploy, for
// ever. Deleting a menu link is one click and an entirely reasonable thing to do.
$existing = $mlc->loadByProperties(['uuid' => $join_uuid]);
$verdict = $cd_create_once(
  'menu.join_link',
  (bool) $existing,
  static function () use ($join_uuid): void {
    \Drupal\menu_link_content\Entity\MenuLinkContent::create([
      'uuid' => $join_uuid,
      'title' => 'Join',
      'menu_name' => 'main',
      'link' => ['uri' => 'internal:/membership'],
      'weight' => 75,
      'enabled' => TRUE,
      'expanded' => FALSE,
      'rediscover' => TRUE,
    ])->save();
    \Drupal::service('cache.menu')->invalidateAll();
    \Drupal::service('plugin.manager.menu.link')->rebuild();
  }
);
$cd_report('Join menu link', $verdict);

// 5a-i. Promote the calendar link to the top nav — ONCE (the client, 2026-08-05).
//
// He reported the Calendar item "keeps disappearing from the top nav menu" and
// that he had added it back at least three times. Two separate mechanisms were
// fighting him, which is why re-adding never stuck:
//
//   1. Section 3's deny-by-default allowlist deleted it. A link created in the
//      admin UI gets a random uuid, so it could never appear on a list that
//      lives in git — deletion was guaranteed, twice per deploy. (84e8357)
//   2. The parent reconciler above pinned this link under Programs, so even
//      moving the EXISTING link by hand would have reverted next deploy.
//
// Nothing was ever actually missing: the link exists, points at /calendar, and
// has since the recipe was written. It was titled "Events" and nested inside
// the Programs dropdown, so it never appeared in the top nav he was looking at.
//
// ONCE, then never again. Recipe content YAML is create-only — an import cannot
// update an entity that already exists — so an existing site can only be moved
// from here. But a convergence write would re-impose this placement on every
// deploy and take the menu away from the client all over again, which is the
// exact class of bug this file is being cured of. The state flag makes this a
// one-time migration rather than a standing policy: after it runs, the link is
// his. To re-run it deliberately:
//
//   drush state:delete cd_post_install.migrated.calendar_toplevel
$cal_uuid = '8b4ef21a-45f5-5417-8002-17d49757e18a';
$cal_flag = CD_STATE_PREFIX . 'migrated.calendar_toplevel';
if (!\Drupal::state()->get($cal_flag)) {
  $cal_links = $mlc->loadByProperties(['uuid' => $cal_uuid]);
  if ($cal_links) {
    $cal = reset($cal_links);
    $was = sprintf('"%s" %s', $cal->label(), $cal->getParentId() ?: '(root)');
    $cal->set('title', 'Calendar');
    $cal->set('parent', '');
    $cal->set('weight', 15);
    $cal->set('enabled', TRUE);
    $cal->save();
    \Drupal::service('cache.menu')->invalidateAll();
    \Drupal::service('plugin.manager.menu.link')->rebuild();
    echo "Promoted calendar menu link to the top nav: was $was, now \"Calendar\" at root (weight 15).\n";
  }
  else {
    echo "Calendar menu link ($cal_uuid) not present — nothing to promote.\n";
  }
  \Drupal::state()->set($cal_flag, TRUE);
}

// 5a-ii. Menu link for the Strategic Planning Tool (#68) under Tech for Leaders.
//
// /tech-strategy (the tech_strategy webform) is NOT in the menu, so
// menu_breadcrumb couldn't build its parent chain — it rendered a flat
// "Home → Strategic Planning Tool". Adding a menu link under "Tech for Leaders"
// gives menu_breadcrumb the full trail: Home → Programs → Tech for Leaders →
// Strategic Planning Tool (acceptance #1). The link is enabled so it also
// appears under the Tech for Leaders dropdown — a reasonable nav addition.
//
// Parent is the Tech for Leaders menu link (UUID 4ab83889…, the same stable id
// used by the parent-reconcile block above and the $keep_uuids allowlist).
// Idempotent: keyed by this link's own UUID; skips if present. The UUID is in
// $keep_uuids so the stock-link cleanup above doesn't delete it on the next run.
$spt_uuid = 'd841180b-f1d9-496a-a3bc-773ff2da93ac';
// GUARDED (#301), same reasoning as the Join link above: an existence probe put
// this back twice per deploy every time the client removed it.
$existing_spt = $mlc->loadByProperties(['uuid' => $spt_uuid]);
$verdict = $cd_create_once(
  'menu.spt_link',
  (bool) $existing_spt,
  static function () use ($spt_uuid): void {
    \Drupal\menu_link_content\Entity\MenuLinkContent::create([
      'uuid' => $spt_uuid,
      'title' => 'Strategic Planning Tool',
      'menu_name' => 'main',
      'link' => ['uri' => 'internal:/tech-strategy'],
      'parent' => 'menu_link_content:4ab83889-7511-5707-990f-f76c5e28c9bc',
      'weight' => 10,
      'enabled' => TRUE,
      'expanded' => FALSE,
      'rediscover' => TRUE,
    ])->save();
    \Drupal::service('cache.menu')->invalidateAll();
    \Drupal::service('plugin.manager.menu.link')->rebuild();
  }
);
$cd_report('Strategic Planning Tool menu link', $verdict);

// 5b. Publish the Privacy Policy + Terms of Service nodes.
//
// Drupal CMS recipe ships these as `page` nodes with content moderation
// enabled (workflow: "editorial"). The Privacy Policy ships in `draft`
// state by default (regression from upstream Drupal CMS 2.x — was
// published in 2.0). Both pages are linked from the footer and #30
// (a11y "exactly one h1" on Privacy Policy) fails when /privacy-policy
// returns 404 / 403 because of an unpublished revision.
//
// Idempotent: short-circuits if moderation_state is already `published`.
// Identifies by title rather than nid so it survives content reorder.
// Setting `setPublished(true)` alone is NOT enough — content_moderation
// reverts the published flag from the moderation_state on save. Must
// transition the moderation_state explicitly.
foreach (['Privacy policy', 'Terms of service'] as $title) {
  $nodes = \Drupal::entityTypeManager()->getStorage('node')
    ->loadByProperties(['type' => 'page', 'title' => $title]);
  foreach ($nodes as $node) {
    // "Has this node EVER been published" — not "is it unpublished right now".
    // The old guard was the latter, which meant taking the page down in the admin
    // UI was undone by the next deploy, twice. That is the exact mirror-image
    // defect described at length further down this file for $cd_publish_nodes, and
    // the probe below is the same fix: `status` is revisionable, so the revision
    // table records a human's publication decision and a deploy does not get to
    // re-litigate it.
    $ever_published = (bool) \Drupal::entityQuery('node')
      ->allRevisions()
      ->accessCheck(FALSE)
      ->condition('nid', $node->id())
      ->condition('status', 1)
      ->range(0, 1)
      ->execute();
    if ($ever_published) {
      continue;
    }
    $current_state = $node->hasField('moderation_state') ? $node->get('moderation_state')->value : null;
    if ($node->hasField('moderation_state')) {
      $node->set('moderation_state', 'published');
    }
    $node->setPublished(TRUE);
    $node->setNewRevision(TRUE);
    // Without this the revision inherits the previous author, which is how a
    // machine write ends up stamped with the client's name.
    $node->setRevisionUserId(1);
    $node->setRevisionLogMessage('First publication by post_install.php. Not re-published on later deploys — the editor owns it from here.');
    $node->save();
    echo "Published $title (nid={$node->id()}, was state=$current_state) — first publication only.\n";
  }
}

// 5c. Seed the real Privacy Policy / Terms of Service body.
//
// 5b publishes these nodes; until 2026-08-21 nothing ever filled them in, so the
// site served Drupal's stock placeholder to the public. Measured on a from-scratch
// staging apply that same day: /privacy-policy came back reading "This content needs
// to be edited before publishing." A live content edit on production does not survive
// a rebuild, because these are nodes and recipe content is create-only.
//
// OWNERSHIP: seed-once, exactly like 5b. We replace the body only while it is still
// upstream's placeholder; the moment a human writes anything real, this never touches
// it again. Source text lives in docs/LEGAL-PAGES-SOURCE.md — change both together.
//
// TWO stock strings, not one. The privacy node ships "needs to be edited" and the
// terms node ships "Put your terms of service here." A check matching only the first
// reports success while leaving the second live, which is exactly what happened.
// The length test is the backstop for any third variant upstream introduces.
//
// h2 is the top heading on purpose: the node title supplies the page's single h1,
// which #30 asserts.
$cd_legal_placeholder = static function (string $html): bool {
  $text = trim(strip_tags($html));
  if ($text === '') {
    return TRUE;
  }
  foreach (['needs to be edited', 'Put your terms of service here'] as $needle) {
    if (stripos($text, $needle) !== FALSE) {
      return TRUE;
    }
  }
  // NO BLANKET LENGTH RULE. This used to end `return mb_strlen($text) < 120;`,
  // which is not a placeholder test at all -- it is a test for "short", and it
  // was the fallthrough for every body that is neither empty nor upstream's.
  //
  // A lawyer telling us to replace the policy with a 94-character holding
  // notice would have had it overwritten on every deploy, forever, because
  // nothing recorded that a human had decided. That is the #301 failure class,
  // and RECIPE-11 states the rule this file is supposed to follow: a deploy
  // creates what is absent and repairs what it owns, it does not converge the
  // site to a picture.
  //
  // Short human text is now simply respected. Only the two strings upstream
  // actually ships, and a truly empty body, count as unedited.
  return FALSE;
};

$cd_legal_bodies = [
  'Privacy policy' => [
    'description' => 'How example.org collects, uses, and disposes of your information.',
    'html' => implode('', [
      '<p><em>Last updated 21 August 2026. This policy is a working draft and is being reviewed.</em></p>',
      '<h2>Who we are</h2><p>example.org is a cooperative based in Gig City, Tennessee, supported by Eduity, LLC. This policy covers the website at example.org.</p>',
      '<h2>What we collect</h2><p>We only collect what you type into a form. We do not buy data about you, and we do not track you across other websites.</p>',
      '<p><strong>If you apply for membership</strong> we ask for your name, email address, postal address, phone number and date of birth, and optionally your organisation and role, your background and interests, and your level of experience with technology. We ask for date of birth and address because cooperative membership is a formal relationship and we need to know who our members are.</p>',
      '<p><strong>If you ask for information or to join our updates list</strong> we collect your name and email address.</p>',
      '<p><strong>If you use the Tech Strategy Tool</strong> we collect your name, email address, role and organisation, along with the answers you give about your organisation. Those answers are about your organisation rather than about you, but people often mention colleagues or suppliers in them, and we treat the whole submission as confidential.</p>',
      '<p><strong>If you sign up for the newsletter or use the contact form</strong> we collect your email address, and your name if you give it.</p>',
      '<p><strong>Automatically</strong>, our web server records the IP address you submit a form from, and records failed login attempts, which we use to block automated abuse.</p>',
      '<h2>What we do not collect</h2><p>We do not set any cookies on your browser unless you log in to an account on the site. If you are just reading the site, we set none at all.</p>',
      '<p>We host our own fonts, so browsing this site does not send a request to any font provider.</p>',
      '<p>We use Plausible for basic visitor statistics. Plausible does not use cookies, does not collect personal data, and does not build a profile of you or follow you to other sites. It tells us how many people read a page, not who they are.</p>',
      '<h2>How we use it</h2><p>To reply to you, to process your membership application, and to run the cooperative. If you asked for updates, we send you updates.</p><p>We do not sell your information. We do not share it for advertising.</p>',
      '<h2>Who else sees it</h2><ul>',
      '<li><strong>Resend</strong> delivers our outgoing email, such as replies and password resets.</li>',
      '<li><strong>Mailfence</strong> hosts the mailbox that receives form notifications.</li>',
      '<li><strong>Stripe</strong> processes payments, if and when you make one.</li>',
      '<li><strong>Plausible</strong> receives anonymous page-view statistics as described above.</li></ul>',
      '<p>Notifications we send ourselves when you submit a form contain no details from your submission, only a note that a submission arrived and a link that our own administrators must log in to open. We did that deliberately, so your information stays in one place rather than sitting in mailboxes.</p>',
      '<h2>How long we keep it</h2><p>Membership applications are kept while we process them and while you are a member. We are moving membership records into a dedicated system and reducing what the website itself stores. Other form submissions are kept only as long as we need them to respond to you.</p><p>If you want your information removed, ask us and we will remove it.</p>',
      '<h2>Your choices</h2><p>You can ask us to show you what we hold about you, to correct it, or to delete it. You can unsubscribe from updates at any time. Write to <a href="mailto:membership@example.org">membership@example.org</a> and we will act on it.</p><p>Deleting your information may mean we cannot continue your membership, and we will tell you if that is the case before we do it.</p>',
      '<h2>Security</h2><p>The site is served over HTTPS. Access to form submissions is limited to administrators of the site. We rate-limit and block repeated failed login attempts.</p>',
      '<h2>Changes</h2><p>If we change this policy we will update the date at the top. This is a working draft and we expect it to change once it has been reviewed.</p>',
      '<h2>Contact</h2><p><a href="mailto:membership@example.org">membership@example.org</a></p>',
    ]),
  ],
  'Terms of service' => [
    'description' => 'The terms under which you may use the example.org website.',
    'html' => implode('', [
      '<p><em>Last updated 21 August 2026. These terms are a working draft and are being reviewed.</em></p>',
      '<h2>Using this site</h2><p>This website is provided by example.org, a cooperative based in Gig City, Tennessee, supported by Eduity, LLC. You are welcome to read it, link to it, and use the forms on it to contact us.</p>',
      '<p>Please do not use the site to break the law, to attempt to gain access to accounts or systems that are not yours, or to submit automated or bulk form entries.</p>',
      '<h2>What you submit</h2><p>What you send us through a form stays yours. We use it to reply to you and to run the cooperative, as described in our <a href="/privacy-policy">privacy policy</a>. We do not sell it.</p>',
      '<p>Please only send information you have the right to share, and do not send anyone else\'s personal details without their knowledge.</p>',
      '<h2>Accuracy and availability</h2><p>We try to keep the site accurate and available, but we cannot promise it is free of errors or never offline. Information here is provided as-is and is not professional advice.</p>',
      '<h2>Links to other sites</h2><p>Where we link to other organisations, we are not responsible for their content or their handling of your information.</p>',
      '<h2>Contact</h2><p>Questions about these terms: <a href="mailto:membership@example.org">membership@example.org</a></p>',
    ]),
  ],
];

foreach ($cd_legal_bodies as $title => $spec) {
  $nodes = \Drupal::entityTypeManager()->getStorage('node')
    ->loadByProperties(['type' => 'page', 'title' => $title]);
  foreach ($nodes as $node) {
    if (!$node->hasField('field_content')) {
      echo "Legal page \"$title\": no field_content — skipped.\n";
      continue;
    }
    $current = $node->get('field_content')->value ?? '';
    if (!$cd_legal_placeholder($current)) {
      $cd_report("Legal page \"$title\"", 'kept');
      continue;
    }
    // SEED ONCE. Without a state record this block re-fired forever: a human
    // could not blank the page, because the next deploy read the blank as
    // "unedited" and wrote ours back. Recording the seed makes a later
    // placeholder-looking body a DECISION rather than drift, exactly as
    // $cd_create_once does for existence.
    $seed_key = CD_STATE_PREFIX . 'legal_seeded.' . $node->id();
    if (\Drupal::state()->get($seed_key)) {
      $cd_report("Legal page \"$title\"", 'respected');
      continue;
    }

    $node->set('field_content', ['value' => $spec['html'], 'format' => 'content_format']);
    // Only set a description if there is not one already. Overwriting it
    // unconditionally destroyed a human-written meta description whenever the
    // BODY tripped the heuristic -- a field the heuristic never looked at.
    if ($node->hasField('field_description') && trim((string) $node->get('field_description')->value) === '') {
      $node->set('field_description', $spec['description']);
    }
    // DO NOT re-publish. Section 5b eighty lines above deliberately declines to
    // republish a node that was ever published, because "taking the page down in
    // the admin UI was undone by the next deploy, twice". Re-publishing here
    // silently bypassed that guard. Seed the text; leave publication to 5b and
    // to the editor.
    
    $node->setNewRevision(TRUE);
    $node->setRevisionUserId(1);
    $node->setRevisionLogMessage('Seeded real content over the upstream placeholder. Draft pending legal review; the editor owns it from here.');
    $node->save();
    \Drupal::state()->set($seed_key, TRUE);
    // Reported through $cd_report so the deploy-safety harness can see it. The
    // old bare echo was invisible to client-work-survives-a-deploy.sh, which
    // greps for `provenance:` -- a destructive write the destruction-detector
    // could not detect.
    $cd_report("Legal page \"$title\"", 'created');
  }
}

// 6. Append a visible "Subscribe via RSS" link to the blog View's `all`
// display footer (per #41). The autodiscovery <link rel="alternate"> in
// html.html.twig handles feed-readers; this surfaces the same target as
// a clickable affordance on /blog for human visitors.
//
// Configured via post_install rather than overriding the upstream
// views.view.blog YAML wholesale — Byte's recipe owns the View, and a
// future Byte upgrade should be able to merge cleanly. Idempotent:
// re-running compares against the current footer entry and short-circuits
// if the content is already correct.
$blog_view = \Drupal::entityTypeManager()->getStorage('view')->load('blog');
if ($blog_view) {
  $displays = $blog_view->get('display');
  $rss_footer = [
    'id' => 'rss_link',
    'table' => 'views',
    'field' => 'area_text_custom',
    'relationship' => 'none',
    'group_type' => 'group',
    'admin_label' => 'RSS subscribe link',
    'plugin_id' => 'text_custom',
    'empty' => false,
    'tokenize' => false,
    'content' => '<p class="text-center text-sm mt-8 mb-4"><a href="/blog/feed" rel="alternate" type="application/rss+xml" class="underline hover:no-underline">Subscribe to this blog via RSS &rarr;</a></p>',
  ];
  $current = $displays['all']['display_options']['footer']['rss_link'] ?? null;
  $rss_write = static function () use (&$displays, $rss_footer, $blog_view): void {
    $displays['all']['display_options']['defaults']['footer'] = false;
    $displays['all']['display_options']['footer']['rss_link'] = $rss_footer;
    $blog_view->set('display', $displays);
    $blog_view->save();
    echo "Added/updated RSS subscribe link in views.view.blog 'all' display footer.\n";
  };
  if ($current === null) {
    // Absent means never seeded. Handing a missing key to $cd_owned reads it as
    // foreign and it would never be written at all — the trap the blog CTA hit.
    $rss_write();
    \Drupal::state()->set(CD_STATE_PREFIX . 'blog_view.rss_footer', $rss_footer);
    $cd_report('Blog view RSS footer', 'created');
  }
  else {
    // Was an unconditional converge, so editing the RSS blurb in the Views UI
    // was silently reverted on the next deploy (#301).
    $cd_report('Blog view RSS footer', $cd_owned('blog_view.rss_footer', $current, $rss_footer, $rss_write));
  }
}

// Pathauto bulk-update for event nodes (#60.B + Task 10). The
// pathauto.pattern.events config (created via recipe import) only
// applies to NEW nodes. Existing event nodes (from db-snapshot or
// prior feed imports) keep their stale aliases. After Task 10 the
// pattern is /calendar/[node:title]; this loop regenerates each
// event's alias under the new pattern. The redirect module auto-
// creates 301s from the old aliases.
// RUN-ONCE, NOT CONVERGED (#301). This is a one-time migration from the old
// alias pattern to /calendar/, and it was running on EVERY deploy.
//
// pathauto's updateEntityAlias() honours the per-node "generate automatic URL
// alias" tickbox, so an editor who unticks it there is safe. It does NOT know
// about an alias edited directly at /admin/config/search/path: that form writes
// no pathauto_state, so the node still reads as auto-managed and the next deploy
// silently overwrites the editor's URL. Every deploy, for every event.
//
// A migration that already happened is not drift. Recorded in the same state
// substrate as the rest of this file, so it runs once on sites predating the
// pattern change and never again. Hand it back deliberately with:
//   drush state:delete cd_post_install.created.event_alias_pattern_migration
if (\Drupal::moduleHandler()->moduleExists('pathauto')) {
  $alias_verdict = $cd_create_once('event_alias_pattern_migration', FALSE, static function (): void {
    $generator = \Drupal::service('pathauto.generator');
    $event_nids = \Drupal::entityQuery('node')
      ->condition('type', 'event')
      ->accessCheck(FALSE)
      ->execute();
    if ($event_nids) {
      $nodes = \Drupal::entityTypeManager()->getStorage('node')->loadMultiple($event_nids);
      $count = 0;
      foreach ($nodes as $node) {
        $generator->updateEntityAlias($node, 'update');
        $count++;
      }
      echo "Regenerated $count event node aliases under /calendar/ pattern (one-time migration).\n";
    }
  });
  // Not routed through $cd_report: its 'respected' wording is "client removed it,
  // not re-created", which is true for a banner and misleading for a migration
  // that has simply already run. A wrong log line is how this class of bug hides.
  echo $alias_verdict === 'created'
    ? "Event alias /calendar/ migration: ran once and recorded.\n"
    : "Event alias /calendar/ migration: already done on this site, skipped.\n";
}

// Listing-URL redirects: /events + /events/month → /calendar (Task 10).
// These are old Views display paths that have been consolidated into
// the single /calendar fullcalendar URL. Redirect module auto-creates
// per-node redirects when their aliases change, but doesn't redirect
// the old VIEW paths — we have to seed those explicitly.
if (\Drupal::moduleHandler()->moduleExists('redirect')) {
  $redirect_storage = \Drupal::entityTypeManager()->getStorage('redirect');
  foreach (['events' => 'calendar', 'events/month' => 'calendar'] as $src => $dest) {
    $existing = $redirect_storage->loadByProperties(['redirect_source__path' => $src]);
    if (!empty($existing)) {
      continue;
    }
    $r = $redirect_storage->create([
      'redirect_source' => ['path' => $src, 'query' => []],
      'redirect_redirect' => ['uri' => "internal:/$dest"],
      'status_code' => 301,
      'language' => 'und',
    ]);
    $r->save();
    echo "Created 301 redirect: /$src -> /$dest\n";
  }
}

// 7. Append "Take the Tech Strategy Tool" CTA button to the
// Tech for Leaders Canvas page (#59; label renamed in #70). Drupal Recipes'
// content/canvas_page/*.yml is initial-content-only — it won't update an
// existing canvas_page entity, so a second button added to
// tech-for-leaders.yml never lands on a redeploy of a running site.
// Idempotent: looks up the button UUID and skips the append if already
// present; when present, it CORRECTS a stale label (the #70 rename never
// reaches existing installs through the initial-content path — same
// corrective pattern as step 8). The button targets /tech-strategy and
// uses variant=secondary so it visually defers to the existing primary
// "Get involved" CTA.
$tfl_uuid = '11865a4e-3877-5779-9d4b-e470ad22cb9e';
$cta_uuid = '3b134295-68e6-55b5-adea-62c363fac722';
$tfl_pages = \Drupal::entityTypeManager()->getStorage('canvas_page')
  ->loadByProperties(['uuid' => $tfl_uuid]);
$tfl = reset($tfl_pages);
if ($tfl) {
  $components = $tfl->get('components')->getValue();
  $has_cta = false;
  $label_fixed = false;
  foreach ($components as $i => $c) {
    if (($c['uuid'] ?? null) === $cta_uuid) {
      $has_cta = true;
      // Corrective: rewrite the pre-#70 label on existing installs. The
      // inputs key is a JSON-encoded string (CLAUDE.md gotcha) — decode,
      // mutate, re-encode; never assign into it as an array.
      $inputs = is_string($c['inputs']) ? json_decode($c['inputs'], TRUE) : $c['inputs'];
      if (($inputs['label'] ?? '') === 'Take the Strategic Planning Tool') {
        $inputs['label'] = 'Take the Tech Strategy Tool';
        $components[$i]['inputs'] = json_encode($inputs, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $tfl->set('components', $components);
        $tfl->save();
        $label_fixed = true;
      }
      break;
    }
  }
  if ($label_fixed) {
    echo "Renamed tech-for-leaders CTA label to 'Take the Tech Strategy Tool' (#70).\n";
  }
  if (!$has_cta) {
    // Component version hash for sdc.byte_theme.button — query active config
    // so we always use the currently-registered version (Canvas generates a
    // fresh hash whenever the component schema changes).
    $btn_version = \Drupal::config('canvas.component.sdc.byte_theme.button')->get('active_version');
    $tfl->get('components')->appendItem([
      'parent_uuid' => 'ad257758-d2ea-5847-aed6-aafa7d3b0a83',
      'slot' => 'main_slot',
      'uuid' => $cta_uuid,
      'component_id' => 'sdc.byte_theme.button',
      'component_version' => $btn_version,
      'inputs' => json_encode([
        'variant' => 'secondary',
        'label' => 'Take the Tech Strategy Tool',
        'size' => 'medium',
        'mobile_width' => false,
        'icon_first' => false,
        'disabled' => false,
        'href' => '/tech-strategy',
      ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
    ]);
    $tfl->save();
    echo "Appended Tech Strategy Tool CTA button to /programs/tech-for-leaders.\n";
  }
}

// 8. Force the homepage hero to its current recipe inputs — drop the
// Co-op Spec panel + add the "Now accepting pilot members!" line
// (the client: "the 'Co-op Spec' panel is distracting and doesn't
// provide any real info. Let's delete it, make the heading full width,
// with the additional line: 'Now accepting pilot members!'").
//
// WHY THIS IS HERE AND NOT JUST IN home.yml: Drupal Recipes' content
// import is initial-content-only — it does NOT update an existing
// canvas_page entity. The live DB carries a home page from the committed
// db-snapshot (which predates this change), so editing home.yml alone
// would never reach a running/redeployed site. This block force-sets the
// cd-hero inputs on every deploy. Idempotent: re-running writes the same
// values (config/content save short-circuits identical state).
//
// Gotchas heeded (per CLAUDE.md): components `inputs` is a JSON-encoded
// STRING (decode → mutate → re-encode with UNESCAPED flags); the field
// key on each item is `component_version` (singular); `parent_uuid` stays
// as-is (NULL for the root hero); render/page caches are invalidated at
// the end of the script so anonymous visitors see the new hero.
$home_uuid = '04fb3bc8-42f3-5983-b7f8-0b64cb2c2c9d';
$hero_uuid = '4bf4cfe2-4469-5d67-8119-ae1fa5851a81';
$home_pages = \Drupal::entityTypeManager()->getStorage('canvas_page')
  ->loadByProperties(['uuid' => $home_uuid]);
$home_page = reset($home_pages);
if ($home_page) {
  $components = $home_page->get('components')->getValue();
  $changed = false;
  foreach ($components as $delta => $c) {
    if (($c['uuid'] ?? null) !== $hero_uuid) {
      continue;
    }
    $inputs = $c['inputs'] ?? '{}';
    $inputs = is_string($inputs) ? (json_decode($inputs, true) ?: []) : $inputs;
      // SEED, NOT CONVERGE (#301). These are the values the hero starts life with,
      // not values the deploy is entitled to keep re-asserting.
      //
      // This used to force-set all three on every deploy, so blanking the pilot line
      // when the pilot closes reverted on the next one. There is no run-once mechanism
      // in this file to appeal to, so the only honest signal available is presence: if
      // the key is there at all a decision has been made about it, including a
      // deliberate empty string. Absent means nobody has ever decided, and that is the
      // one case a deploy may fill in.
      $seed = [
        'spec_title' => '',
        'spec_id' => '',
        'pilot_call' => 'Now accepting pilot members!',
      ];
      $needs_update = false;
      $left_alone = [];
      foreach ($seed as $k => $v) {
        if (array_key_exists($k, $inputs)) {
          if (($inputs[$k] ?? null) !== $v) {
            $left_alone[] = $k;
          }
          continue;
        }
        $inputs[$k] = $v;
        $needs_update = true;
      }
      if ($left_alone) {
        echo "  hero: leaving client-edited input(s) alone: " . implode(', ', $left_alone) . "\n";
      }
    if ($needs_update) {
      $components[$delta]['inputs'] = json_encode($inputs, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
      $changed = true;
    }
    break;
  }
  if ($changed) {
    $home_page->set('components', $components);
    $home_page->save();
    echo "Updated homepage hero: dropped Co-op Spec panel + added pilot-members line.\n";
  }
}

// ---------------------------------------------------------------------------
// "Calendar sources" link in the admin Navigation sidebar (#60 Ask 4).
//
// This install uses the core Navigation module (left sidebar), which renders
// `navigation.block_layout` — NOT the classic `admin` menu. A menu_link_content
// in the `admin` menu therefore never appears in the sidebar (its level-3
// position is also re-rooted away by the Administration block's `level: 2`).
// The native mechanism is a `navigation_link` block in the layout.
//
// We add it here rather than via the `addNavigationBlock` config action because
// that action generates a fresh UUID on every apply (NOT idempotent — verified
// in core's AddNavigationBlock::apply()). On this redeploy-on-every-boot stack
// it would stack a duplicate link each deploy. This block uses a stable UUID
// and checks-before-adding, so re-running is safe.
// ---------------------------------------------------------------------------
if (\Drupal::moduleHandler()->moduleExists('navigation')) {
  $nav_uuid = 'a1b2c3d4-ca15-45c0-9abc-def012345678';
  $layout = \Drupal::configFactory()->getEditable('navigation.block_layout');
  $sections = $layout->get('sections');
  $already = isset($sections[0]['components'][$nav_uuid]);
  // Also guard against a differently-keyed duplicate (e.g. from a prior
  // addNavigationBlock action experiment) by label.
  if (!$already) {
    foreach ($sections[0]['components'] ?? [] as $existing) {
      if (($existing['configuration']['label'] ?? '') === 'Calendar sources') {
        $already = TRUE;
        break;
      }
    }
  }
  // Absence treated as drift, before this: an admin who removed the link from the
  // sidebar got it back on the next deploy and could never be rid of it (#301).
  $verdict = $cd_create_once('nav_block.calendar_sources', $already, static function () use (&$sections, $nav_uuid, $layout): void {
    $sections[0]['components'][$nav_uuid] = [
      'uuid' => $nav_uuid,
      'region' => 'content',
      'configuration' => [
        'id' => 'navigation_link',
        // 'label' is the block's group heading; 'title' is the LINK TEXT the
        // navigation_link plugin actually renders inside the <a> (see
        // NavigationLinkBlock::build() — #title=label, items[0].title=title).
        // Omitting 'title' produces a heading but an EMPTY link. Both set here.
        'label' => 'Calendar sources',
        'label_display' => '0',
        'title' => 'Calendar sources',
        'provider' => 'navigation',
        'uri' => 'internal:/admin/content/feed',
        'icon_class' => 'calendar',
      ],
      // Weight 5 places it just below the Content + Administration groups
      // (core weights 0-2) without disturbing core's ordering.
      'weight' => 5,
      'additional' => [],
    ];
    $layout->set('sections', $sections)->save();
    echo "Added 'Calendar sources' navigation_link block to the admin sidebar.\n";
  });
  $cd_report('Navigation "Calendar sources" block', $verdict);
}

// ---------------------------------------------------------------------------
// "CRM" link in the admin Navigation sidebar (#258).
//
// WHY THIS IS NEEDED: the civicrm module ships exactly ONE menu link —
// civicrm.admin_config_civicrm, parented to system.admin_config — and its route
// is /admin/config/civicrm, a systemAdminMenuBlockPage (a list of settings
// links), NOT the CRM itself. There is NO link to /civicrm anywhere. CiviCRM's
// own menubar (Contacts, Contributions, Events…) only renders once you are
// ALREADY on a CiviCRM page, so it cannot be the way in. An admin who does not
// know the URL simply cannot find the CRM.
//
// Same navigation_link mechanism as "Calendar sources" above — see that block's
// comment for why this is not a menu_link_content (the Navigation sidebar
// renders navigation.block_layout, not the classic `admin` menu) and why the
// addNavigationBlock config action is unusable here (fresh UUID per apply →
// duplicates on a redeploy-on-every-boot stack).
//
// GATED ON THE MODULE, NOT ON CIVICRM_ENABLED: post_install.php runs in every
// environment, but CiviCRM is currently staging-only (CIVICRM_ENABLED=0 on
// production). Keying off moduleExists() means the link appears exactly where
// the CRM does and never leaves a 404 in production's sidebar — and it starts
// appearing on its own if/when CiviCRM is enabled there.
// ---------------------------------------------------------------------------
if (\Drupal::moduleHandler()->moduleExists('navigation')
  && \Drupal::moduleHandler()->moduleExists('civicrm')) {
  $crm_uuid = 'd2fdf1c4-ceb6-59a1-97e5-2b3388ebd0ac';
  $layout = \Drupal::configFactory()->getEditable('navigation.block_layout');
  $sections = $layout->get('sections');
  $already = isset($sections[0]['components'][$crm_uuid]);
  if (!$already) {
    foreach ($sections[0]['components'] ?? [] as $existing) {
      if (($existing['configuration']['label'] ?? '') === 'CRM') {
        $already = TRUE;
        break;
      }
    }
  }
  // Same absence-is-a-decision rule as 'Calendar sources' above (#301).
  $verdict = $cd_create_once('nav_block.crm', $already, static function () use (&$sections, $crm_uuid, $layout): void {
    $sections[0]['components'][$crm_uuid] = [
      'uuid' => $crm_uuid,
      'region' => 'content',
      'configuration' => [
        'id' => 'navigation_link',
        // BOTH label and title are required: label is the group heading, title
        // is the text inside the <a>. Omitting title yields an EMPTY link.
        'label' => 'CRM',
        'label_display' => '0',
        'title' => 'CRM',
        'provider' => 'navigation',
        // The dashboard, NOT /admin/config/civicrm — that is settings, not the CRM.
        'uri' => 'internal:/civicrm',
        'icon_class' => 'people',
      ],
      // 6 = directly after 'Calendar sources' (5), still below core's 0-2 groups.
      'weight' => 6,
      'additional' => [],
    ];
    $layout->set('sections', $sections)->save();
    echo "Added 'CRM' navigation_link block to the admin sidebar (#258).\n";
  });
  $cd_report('Navigation "CRM" block', $verdict);
}

// Code-lookup autocomplete on the tech-strategy webform (#106 items 7 + 8).
//
// The recipe's webform.webform.tech_strategy.yml carries
// '#autocomplete_route_name' on the relevant textfields, so a FRESH install
// gets it. But config import won't overwrite an already-present webform on a
// redeploy (the restore-model gotcha), so on existing sites the attribute never
// lands. Patch it here: parse the active webform's elements, ensure each target
// field points at its route, and write back only if something changed.
// Idempotent — a no-op once every field carries its route. Each mapping is
// guarded on its providing module being enabled.
//
// Field → route map (field key => [route, providing module]):
//   organization_sector, customer_sectors → NAICS (sector lookup, item 7)
//   function (the Key Technologies "Product Type" composite sub-element) →
//     UNSPSC (product-type lookup, item 8)
$autocomplete_map = [];
if (\Drupal::moduleHandler()->moduleExists('cd_naics_autocomplete')) {
  $autocomplete_map['organization_sector'] = 'cd_naics_autocomplete.autocomplete';
  $autocomplete_map['customer_sectors'] = 'cd_naics_autocomplete.autocomplete';
}
if (\Drupal::moduleHandler()->moduleExists('cd_unspsc_autocomplete')) {
  $autocomplete_map['function'] = 'cd_unspsc_autocomplete.autocomplete';
}
if ($autocomplete_map) {
  $ts = \Drupal::configFactory()->getEditable('webform.webform.tech_strategy');
  $elements_yaml = $ts->get('elements');
  if (is_string($elements_yaml) && $elements_yaml !== '') {
    $elements = \Drupal\Core\Serialization\Yaml::decode($elements_yaml);
    $changed = FALSE;
    // Walk recursively so we don't hard-code the nesting — the sector fields
    // sit under section wrappers; `function` sits under the key_technologies
    // composite's #element. All targets are textfields.
    $apply = function (&$node) use (&$apply, &$changed, $autocomplete_map, $cd_create_once, $cd_report) {
      if (!is_array($node)) {
        return;
      }
      foreach ($node as $key => &$child) {
        if (isset($autocomplete_map[$key])
          && is_array($child)
          && ($child['#type'] ?? '') === 'textfield') {
          $have = $child['#autocomplete_route_name'] ?? NULL;
          // #301: absence is a DECISION. An editor who takes the code-lookup off
          // a field used to get it back on the next deploy, forever. Wiring it
          // the first time is still right, so this is create-once rather than a
          // straight removal of the write. Present-but-WRONG stays ours to
          // correct — a module rename must not strand a dead route.
          $verdict = $cd_create_once(
            "webform.autocomplete.$key",
            $have !== NULL,
            static function () use (&$child, $autocomplete_map, $key, &$changed): void {
              $child['#autocomplete_route_name'] = $autocomplete_map[$key];
              $changed = TRUE;
            }
          );
          $cd_report("Webform autocomplete $key", $verdict);
          if ($have !== NULL && $have !== $autocomplete_map[$key]) {
            $child['#autocomplete_route_name'] = $autocomplete_map[$key];
            $changed = TRUE;
          }
        }
        $apply($child);
      }
    };
    $apply($elements);
    if ($changed) {
      $ts->set('elements', \Drupal\Core\Serialization\Yaml::encode($elements))->save();
      echo "Wired code-lookup autocomplete (NAICS + UNSPSC) onto the tech-strategy fields (#106).\n";
    }
  }
}

// Linked Goals↔Objectives on the tech-strategy webform (#106 item 6).
// The recipe ships these on a FRESH install (config/webform.webform.tech_strategy.yml
// gained a `major_goals_list` composite + a `goal_links` textfield sub-element on
// every vc_*_objectives composite, plus config/webform.webform_options.tech_strategy_goals.yml).
// On a REDEPLOY config-import won't overwrite the already-present webform/options
// (restore-model gotcha), so patch active config here — idempotently. Additive only:
// the legacy `major_goals` textarea is never mutated, so existing submissions are
// unaffected. Same YAML-walk + add-missing-key pattern proven by items 7/8 above.
// (a) Ensure the shared identifier options entity exists before the form references it.
$go = \Drupal::configFactory()->getEditable('webform.webform_options.tech_strategy_goals');
if ($go->isNew()) {
  $go->setData([
    'langcode' => 'en',
    'status' => TRUE,
    'dependencies' => [],
    'id' => 'tech_strategy_goals',
    'category' => '',
    'title' => 'Tech Strategy goals',
    'options' => "G1: G1\nG2: G2\nG3: G3\nG4: G4\nG5: G5\nG6: G6\nG7: G7\nG8: G8",
    'likert' => FALSE,
  ])->save();
  echo "Created webform_options.tech_strategy_goals (#106 item 6).\n";
}
// (b) Inject the new elements into the active tech_strategy webform if absent.
$ts6 = \Drupal::configFactory()->getEditable('webform.webform.tech_strategy');
$elements6_yaml = $ts6->get('elements');
if (is_string($elements6_yaml) && $elements6_yaml !== '') {
  $elements6 = \Drupal\Core\Serialization\Yaml::decode($elements6_yaml);
  $changed6 = FALSE;
  // Add the identified-goals composite next to the legacy textarea (additive — we
  // never touch major_goals' #type, so legacy submission display is unchanged).
  if (isset($elements6['section_strategic']) && is_array($elements6['section_strategic'])
      && !isset($elements6['section_strategic']['major_goals_list'])) {
    $elements6['section_strategic']['major_goals_list'] = [
      '#type' => 'webform_custom_composite',
      '#title' => 'Major goals (with identifiers)',
      '#description' => 'List each major goal on its own row and give it a short identifier (G1, G2, …). You can tag each value-chain objective further down with the identifier(s) it supports.',
      '#multiple__add_more_input_label' => 'Add another goal',
      '#multiple__empty_items' => 1,
      '#multiple' => 8,
      '#element' => [
        'goal_id' => [
          '#type' => 'select',
          '#title' => 'ID',
          '#options' => 'tech_strategy_goals',
          '#empty_option' => '- ID -',
          '#help' => "Pick this goal's identifier (G1–G8). Use each one once.",
        ],
        'goal_text' => [
          '#type' => 'textfield',
          '#title' => 'Goal',
          '#placeholder' => 'Describe the goal',
        ],
      ],
    ];
    $changed6 = TRUE;
  }
  // Inject goal_links textfield into every vc_*_objectives composite that lacks it.
  $inject6 = function (&$node) use (&$inject6, &$changed6) {
    if (!is_array($node)) {
      return;
    }
    foreach ($node as $key => &$child) {
      if (is_array($child)
          && is_string($key) && preg_match('/^vc_..?_objectives$/', $key)
          && ($child['#type'] ?? '') === 'webform_custom_composite'
          && isset($child['#element']['item'])
          // Inject when absent, OR self-heal a non-textfield goal_links. A
          // multi-value options sub-element (checkboxes / multi-select) inside a
          // composite throws TypeError in OptionsBase::formatHtmlItem() on save
          // (the email handler renders the submission to HTML), so goal_links
          // MUST be a scalar textfield — users type the identifier(s) "G1, G3".
          && (($child['#element']['goal_links']['#type'] ?? '') !== 'textfield')) {
        $child['#element']['goal_links'] = [
          '#type' => 'textfield',
          '#title' => 'Linked goal(s)',
          '#placeholder' => 'e.g. G1, G3',
          '#help' => 'Enter the goal identifier(s) (G1–G8) this objective advances, comma-separated. Identifiers come from the Major goals list above.',
        ];
        $changed6 = TRUE;
      }
      $inject6($child);
    }
  };
  $inject6($elements6);
  if ($changed6) {
    $ts6->set('elements', \Drupal\Core\Serialization\Yaml::encode($elements6))->save();
    echo "Wired Goals↔Objectives linkage onto the tech-strategy webform (#106 item 6).\n";
  }
}

// ── PageRegion UUID heal (fixes the "can't edit any content" 500) ──────────
// A byte_theme PageRegion (header/footer) can end up in active config with an
// EMPTY entity `uuid`. Once that happens, Canvas's content editor 500s on EVERY
// save — `EntityFormController::form()` reconciles the theme's PageRegions, and
// ConfigEntityBase::save() throws "Attempt to save configuration entity X with
// UUID <new> when this entity already exists with UUID ''" (it refuses to change
// a UUID once the entity 'exists'). That blocks ALL content editing site-wide.
//
// Root cause: the modify-and-`->save()` we do on these PageRegions below (and in
// #184) persisted them without a UUID (the Byte-recipe import path leaves it
// empty, and a plain entity ->save() cannot ADD one afterward — see the error
// above). Fix: BEFORE any PageRegion ->save(), ensure it has a UUID; heal a
// missing one by writing it through the RAW config storage (which bypasses the
// UUID-immutability guard), then reload. Verified on staging 2026-07-01: healing
// both regions cleared the edit-save 500 and loadForTheme still returns both.
// (Do NOT try $pr->set('uuid',…)->save() — that throws the exact error above.)
// `use ($cd_raw_config_write)` is LOAD-BEARING. PHP closures do not inherit the
// enclosing scope, so without it the helper is NULL inside this function and the
// call below fatals with "Value of type null is not callable" — measured on a
// from-zero build 2026-08-12, which is the only path that reaches it (it needs a
// page_region with an empty UUID, which only a fresh install produces). Every
// other closure in this file already does this; this one was missed when the
// raw write was refactored to go through the helper.
$ensure_page_region_uuid = function (string $id) use ($cd_raw_config_write): void {
  $name = 'canvas.page_region.' . $id;
  $cfg = \Drupal::configFactory()->getEditable($name);
  $raw = $cfg->getRawData();
  if (empty($raw['uuid'])) {
    $raw['uuid'] = \Drupal::service('uuid')->generate();
    // Raw write bypasses ConfigEntityBase's UUID-change guard; then re-save the
    // active config object + reset the entity cache so subsequent loads see it.
    //
    // This site was already safe from the #292 stale-factory bug, but by accident:
    // the ->save(TRUE) below dispatches ConfigEvents::SAVE, which is what refreshes
    // the ConfigFactory static cache. Going through $cd_raw_config_write makes that
    // safety explicit instead of incidental, so it survives anyone touching the
    // save() line. Note resetCache() alone would NOT be enough — it clears the
    // entity storage cache, but ConfigEntityStorage::doLoadMultiple() reads through
    // configFactory->loadMultiple(), i.e. the cache reset() clears.
    //
    // TODO(#293): ->save(TRUE) is deprecated in Drupal 11.4, removed in 13.
    // Left as-is deliberately — this exact sequence cleared a site-wide
    // content-editing 500 (verified on staging 2026-07-01) and is not worth
    // re-testing mid-session. Replace before the Drupal 12→13 move.
    //
    // Read from core on production 2026-08-29 (Config.php:201-213), because the
    // exact mechanics decide how risky the swap is and were not recorded here:
    //   1. The notice fires on `func_num_args() > 0`, so save(FALSE) is deprecated
    //      too. The fix is save() with NO argument, not save(FALSE).
    //   2. Core says "There is no replacement." The trusted-data shortcut is going
    //      away outright rather than moving somewhere else.
    //   3. Without the argument, `$has_trusted_data` is FALSE, so core casts every
    //      value to the config schema before writing. That is a BEHAVIOUR change on
    //      this line, not a cosmetic one, and it is the reason this is not a
    //      find-and-replace: the whole point of TRUE here was to skip that casting.
    // So the swap needs a fresh-apply test on staging (a warm DB false-passes this
    // class of change), not an in-place edit.
    $cd_raw_config_write($name, $raw);
    $cfg->setData($raw)->save(TRUE);
    \Drupal::entityTypeManager()->getStorage('page_region')->resetCache([$id]);
    echo "Healed empty UUID on $name (unblocks content editing — see comment).\n";
  }
};
// Heal both byte_theme regions up-front, and again after each region ->save()
// below (so a fresh save can't re-introduce the empty UUID before the next edit).
$ensure_page_region_uuid('byte_theme.header');
$ensure_page_region_uuid('byte_theme.footer');

// 9. Subscribe buttons — RSS Feed + Newsletter (Substack) — in the footer
// "Stay up to date" area and on the /blog list page (#182, fwd-port of Eduity
// #130; the client: "Both, yes, thanks"). These are recipe-managed (not
// snapshot-only as on Eduity) so they survive a from-zero rebuild — CD's
// discipline is "recipes are the source of truth" (see CLAUDE.md). The RSS
// button targets the existing /blog/feed Views feed display (verified 200,
// application/rss+xml). The Newsletter button targets CD's Substack, set below
// from the URL the client supplied on 2026-08-11 (#193). There is no CD_SUBSTACK_URL
// placeholder any more; an empty string is what disables the button. Idempotent:
// every append is UUID-keyed and skipped when already present.
//
// Button component version: query active_version (the navbar's working "Sign
// up" button uses this same hash and renders its label fine on this build, so
// active is correct here — re-verify the label renders after any Canvas bump).
// the client, 2026-08-11 (#193): "Use https://eduity.substack.com/ for the moment."
// Note "for the moment": this is EDUITY's Substack, not a example.org
// one, so a C.D visitor clicking "Newsletter" lands on an Eduity-branded page.
// Expect this to change once C.D has its own. It matches the substack_url
// already used by the cd-social-links footer component below, so the button and
// the social icon point at the same place. Empty string disables both buttons.
$cd_substack_url = 'https://eduity.substack.com/';
$btn_ver = \Drupal::config('canvas.component.sdc.byte_theme.button')->get('active_version');

// Stable UUIDs (v5-style, deterministic) for the four button instances.
$rss_footer_uuid    = 'a1b2c3d4-0182-5f01-aaaa-000000000001';
$news_footer_uuid   = 'a1b2c3d4-0182-5f01-aaaa-000000000002';
$rss_blog_uuid      = 'a1b2c3d4-0182-5f01-aaaa-000000000003';
$news_blog_uuid     = 'a1b2c3d4-0182-5f01-aaaa-000000000004';

// Build the inputs for each button (RSS = secondary text button; Newsletter =
// primary with the user-plus icon, matching Eduity #130). inputs is a
// JSON-encoded string on canvas_page components and a plain array on
// page_region component_tree (two different storages — handle each below).
$rss_inputs = [
  'variant' => 'secondary', 'label' => 'RSS Feed', 'size' => 'small',
  'mobile_width' => false, 'icon_first' => false, 'disabled' => false,
  'href' => '/blog/feed',
];
$news_inputs = [
  'variant' => 'primary', 'label' => 'Newsletter', 'size' => 'small',
  'mobile_width' => false, 'icon_first' => true, 'disabled' => false,
  'href' => $cd_substack_url,
];

// 9a. Footer region (byte_theme.footer PageRegion), footer_last slot, after the
// newsletter signup webform — mirrors Eduity #130's placement. PageRegion
// component_tree is config; we MUST re-save through the entity API (never raw
// config.storage->write — that desyncs the loadByProperties index and the
// navbar/footer vanish site-wide; #169/#170 / CLAUDE.md).
$footer_pr = \Drupal::entityTypeManager()->getStorage('page_region')->load('byte_theme.footer');
if ($footer_pr) {
  // page_region is a CONFIG entity — get('component_tree') returns the raw
  // array (no typed-field ->getValue()).
  $tree = $footer_pr->get('component_tree');
  // Find the footer_last parent uuid (the shared layout container).
  $footer_last_parent = null;
  foreach ($tree as $item) {
    if (($item['slot'] ?? '') === 'footer_last' && !empty($item['parent_uuid'])) {
      $footer_last_parent = $item['parent_uuid'];
      break;
    }
  }
  $present = [];
  foreach ($tree as $item) { if (!empty($item['uuid'])) { $present[$item['uuid']] = true; } }
  $added = false;
  if ($footer_last_parent) {
    // #301: absence is a DECISION, not drift. Keyed on a stable UUID, these
    // used to be re-added on every deploy, so an editor who removed a subscribe
    // button from the footer got it back at the next one and could never
    // remove it at all. Same shape as the "Join" menu link above: create once,
    // then respect a removal.
    $verdict = $cd_create_once(
      'footer.rss_button',
      !empty($present[$rss_footer_uuid]),
      static function () use (&$tree, &$added, $rss_footer_uuid, $footer_last_parent, $btn_ver, $rss_inputs): void {
        $tree[] = [
          'uuid' => $rss_footer_uuid, 'parent_uuid' => $footer_last_parent,
          'slot' => 'footer_last', 'component_id' => 'sdc.byte_theme.button',
          'component_version' => $btn_ver, 'inputs' => $rss_inputs,
        ];
        $added = true;
      }
    );
    $cd_report('Footer RSS button', $verdict);
    if (!empty($cd_substack_url)) {
      $verdict = $cd_create_once(
        'footer.newsletter_button',
        !empty($present[$news_footer_uuid]),
        static function () use (&$tree, &$added, $news_footer_uuid, $footer_last_parent, $btn_ver, $news_inputs): void {
          $tree[] = [
            'uuid' => $news_footer_uuid, 'parent_uuid' => $footer_last_parent,
            'slot' => 'footer_last', 'component_id' => 'sdc.byte_theme.button',
            'component_version' => $btn_ver, 'inputs' => $news_inputs,
          ];
          $added = true;
        }
      );
      $cd_report('Footer newsletter button', $verdict);
    }
  }
  if ($added) {
    $footer_pr->set('component_tree', $tree);
    // Entity-API save → rebuilds the loadForTheme index (#169/#170).
    $footer_pr->save();
    // A plain ->save() re-introduces the empty UUID (the Byte-recipe entity has
    // none), which would re-break content editing — re-heal immediately after.
    $ensure_page_region_uuid('byte_theme.footer');
    echo "Added subscribe button(s) to the footer (#182)" . (empty($cd_substack_url) ? " — RSS only; Substack URL not set.\n" : ".\n");
  }
}

// 9c. Social-media icon strip in the footer's "Branding & Social" (footer_first)
// slot (#63, the client). the client supplied the co-op handles; render them via
// the cd-social-links SDC (each URL optional → empty ones skipped). Same
// PageRegion discipline as 9a: mutate byte_theme.footer's component_tree, save
// through the ENTITY API (never raw config.storage->write — that desyncs the
// loadForTheme index and the footer/navbar vanish; #169/#170), then re-heal the
// UUID. Idempotent: keyed by a stable UUID, skipped when already present. Keep
// these URLs in sync with the JSON-LD Organization.sameAs[] in html.html.twig.
$social_uuid = 'a1b2c3d4-0063-5f01-aaaa-000000000001';
$social_inputs = [
  'heading' => '',
  'facebook_url' => 'https://www.facebook.com/example.org',
  'linkedin_url' => 'https://www.linkedin.com/company/gigcity-digital/',
  'mastodon_url' => 'https://toot.example.org/',
  'substack_url' => 'https://eduity.substack.com/',
];
// active_version for the SDC — regen-canvas-components.php runs before this
// script in the deploy, so the component config exists here (query active so a
// Canvas bump can't stale-pin us; same pattern as the button above).
$social_ver = \Drupal::config('canvas.component.sdc.byte_theme.cd-social-links')->get('active_version');
$footer_pr2 = \Drupal::entityTypeManager()->getStorage('page_region')->load('byte_theme.footer');
if ($footer_pr2 && $social_ver) {
  $tree2 = $footer_pr2->get('component_tree');
  // Find the footer_first parent uuid (the "Branding & Social" layout container).
  $footer_first_parent = null;
  foreach ($tree2 as $item) {
    if (($item['slot'] ?? '') === 'footer_first' && !empty($item['parent_uuid'])) {
      $footer_first_parent = $item['parent_uuid'];
      break;
    }
  }
  $present2 = [];
  foreach ($tree2 as $item) { if (!empty($item['uuid'])) { $present2[$item['uuid']] = true; } }
  if ($footer_first_parent) {
    // #301: create once, then respect a removal — see the footer buttons above.
    $verdict = $cd_create_once(
      'footer.social_strip',
      !empty($present2[$social_uuid]),
      static function () use (&$tree2, $social_uuid, $footer_first_parent, $social_ver, $social_inputs, $footer_pr2, $ensure_page_region_uuid): void {
        $tree2[] = [
          'uuid' => $social_uuid, 'parent_uuid' => $footer_first_parent,
          'slot' => 'footer_first', 'component_id' => 'sdc.byte_theme.cd-social-links',
          'component_version' => $social_ver, 'inputs' => $social_inputs,
        ];
        $footer_pr2->set('component_tree', $tree2);
        $footer_pr2->save();
        $ensure_page_region_uuid('byte_theme.footer');
        echo "Added social-links strip to the footer (#63).\n";
      }
    );
    $cd_report('Footer social strip', $verdict);
  }
  else {
    echo "WARNING: footer_first slot parent not found — social strip NOT placed (#63).\n";
  }
}

// 9d. Remove Byte's STOCK social menu block from the footer (#63 follow-up).
//
// The Byte starter ships a `social` menu pre-populated with three DEMO links —
// Instagram/LinkedIn/Facebook pointing at the bare domains (instagram.com,
// linkedin.com, facebook.com), not at any real account — and places
// `block.system_menu_block.social` in the footer's footer_first slot. §9c above
// adds our cd-social-links strip to that SAME slot, so the footer rendered TWO
// social rows: the client's four real links next to three dead placeholders (including
// an Instagram account that doesn't exist). Found on live prod 2026-07-16.
//
// It's also an a11y defect: Byte's menu--social.html.twig builds its label as
// `aria-label="Follow us on {{ item.title }}"` where the title is rendered as an
// icon, so every stock link ships `aria-label="Follow us on "` — an unlabeled
// link for screen readers. (Our SDC hardcodes the platform name per link, which
// is why the strip is the keeper and this block is the one to drop.)
//
// Idempotent + healing: removes the component wherever it sits in the tree, and
// no-ops once gone. Entity-API save + UUID re-heal, same discipline as §9a/§9c
// (never raw config.storage->write on a page_region — #169/#170). We leave the
// `social` MENU entity itself alone: deleting menus is destructive, and an unused
// menu renders nothing once its block is gone.
$footer_pr3 = \Drupal::entityTypeManager()->getStorage('page_region')->load('byte_theme.footer');
if ($footer_pr3) {
  $tree3 = $footer_pr3->get('component_tree');
  $removed_social = FALSE;
  $has_social = FALSE;
  foreach ($tree3 as $item) {
    if (($item['component_id'] ?? '') === 'block.system_menu_block.social') {
      $has_social = TRUE;
      break;
    }
  }
  // Deleting this on every deploy meant a client who deliberately put the social
  // block back lost it again next time. Record the removal, then leave it (#301).
  $verdict = $cd_create_once('footer.social_block_removed', !$has_social, static function () use (&$tree3, &$removed_social): void {
    foreach ($tree3 as $k => $item) {
      if (($item['component_id'] ?? '') === 'block.system_menu_block.social') {
        unset($tree3[$k]);
        $removed_social = TRUE;
      }
    }
  });
  $cd_report('Byte social block removal from footer', $verdict);
  if ($removed_social) {
    // Do NOT array_values() this — a page_region component_tree is a UUID-KEYED
    // MAP, not a list (verified on staging: first_key='b4ea9fb2-…',
    // key_type=string, array_is_list=false). Re-indexing would rewrite every
    // component's UUID key to 0,1,2… and corrupt the footer. A plain unset()
    // leaves the surviving keys untouched, which is what every other tree
    // mutation in this file relies on.
    $footer_pr3->set('component_tree', $tree3);
    $footer_pr3->save();
    $ensure_page_region_uuid('byte_theme.footer');
    echo "Removed Byte's stock social menu block from the footer — it shipped 3 bare demo links + empty aria-labels (#63 follow-up).\n";
  }
}

// 9b. /blog Canvas page — append the same button(s) as a trailing section.
// canvas_page components store inputs as a JSON-encoded STRING (CLAUDE.md).
$blog_pages = \Drupal::entityTypeManager()->getStorage('canvas_page')
  ->loadByProperties(['uuid' => '6c2a085d-1043-4fb9-9550-8da7b423ef50']);
$blog_page = reset($blog_pages);
if ($blog_page) {
  $comps = $blog_page->get('components')->getValue();
  $have = [];
  foreach ($comps as $c) { if (!empty($c['uuid'])) { $have[$c['uuid']] = true; } }
  $blog_added = false;
  // #301: create once, then respect a removal — see the footer buttons above.
  $verdict = $cd_create_once(
    'blog_page.rss_button',
    !empty($have[$rss_blog_uuid]),
    static function () use ($blog_page, &$blog_added, $rss_blog_uuid, $btn_ver, $rss_inputs): void {
      $blog_page->get('components')->appendItem([
        'parent_uuid' => null, 'uuid' => $rss_blog_uuid,
        'component_id' => 'sdc.byte_theme.button', 'component_version' => $btn_ver,
        'inputs' => json_encode($rss_inputs, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
      ]);
      $blog_added = true;
    }
  );
  $cd_report('/blog RSS button', $verdict);
  if (!empty($cd_substack_url)) {
    $verdict = $cd_create_once(
      'blog_page.newsletter_button',
      !empty($have[$news_blog_uuid]),
      static function () use ($blog_page, &$blog_added, $news_blog_uuid, $btn_ver, $news_inputs): void {
        $blog_page->get('components')->appendItem([
          'parent_uuid' => null, 'uuid' => $news_blog_uuid,
          'component_id' => 'sdc.byte_theme.button', 'component_version' => $btn_ver,
          'inputs' => json_encode($news_inputs, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        ]);
        $blog_added = true;
      }
    );
    $cd_report('/blog newsletter button', $verdict);
  }
  if ($blog_added) {
    $blog_page->save();
    echo "Added subscribe button(s) to the /blog page (#182).\n";
  }
}

// 10. Announcements banner — provision + place it in the byte_theme.header
// Canvas tree (#184, fwd-port of Eduity #135). Under Canvas 1.7.0 the header
// PageRegion renders EXCLUSIVELY from its component_tree and no longer emits
// sibling block-layout blocks, so a banner placed via classic block layout
// silently vanishes. We make it recipe-managed (CD's "recipes are source of
// truth" discipline) and self-contained: a fresh build has NO `basic`
// block_content bundle, so we provision the bundle + body field + the banner
// entity imperatively here, then add the banner as a root-level component FIRST
// in the header tree. All idempotent (keyed by stable IDs/UUIDs).
$banner_uuid = 'cd111111-0184-5b01-aaaa-000000000001';
// block_content + its schema were enabled/healed at the top of this script
// (section 0), so the module + table are guaranteed present here.
if (\Drupal::moduleHandler()->moduleExists('block_content')) {
  // 10a. Ensure the `basic` block_content bundle exists.
  $bct_storage = \Drupal::entityTypeManager()->getStorage('block_content_type');
  if (!$bct_storage->load('basic')) {
    $bct_storage->create([
      'id' => 'basic',
      'label' => 'Basic block',
      'description' => 'A basic block contains a title and a body.',
    ])->save();
    echo "Created block_content type 'basic' (#184).\n";
  }
  // 10b. Ensure a `body` field on basic (storage + instance).
  $fsc = \Drupal\field\Entity\FieldStorageConfig::class;
  if (!$fsc::loadByName('block_content', 'body')) {
    $fsc::create([
      'field_name' => 'body',
      'entity_type' => 'block_content',
      'type' => 'text_with_summary',
      'cardinality' => 1,
    ])->save();
    echo "Created block_content body field storage (#184).\n";
  }
  $fc = \Drupal\field\Entity\FieldConfig::class;
  if (!$fc::loadByName('block_content', 'basic', 'body')) {
    $fc::create([
      'field_name' => 'body',
      'entity_type' => 'block_content',
      'bundle' => 'basic',
      'label' => 'Body',
    ])->save();
    echo "Created block_content.basic.body field instance (#184).\n";
  }
  // 10b-2. Ensure a view-display for block_content.basic that renders the body.
  // Without this the block plugin renders an EMPTY div (the body field has no
  // formatter), so the banner appears blank. Core block_content ships no basic
  // view-display on a fresh build — provision it. (Verified: missing → 0-byte
  // render; present → body renders.)
  $evd_storage = \Drupal::entityTypeManager()->getStorage('entity_view_display');
  if (!$evd_storage->load('block_content.basic.default')) {
    $evd_storage->create([
      'targetEntityType' => 'block_content',
      'bundle' => 'basic',
      'mode' => 'default',
      'status' => TRUE,
    ])->setComponent('body', ['type' => 'text_default', 'label' => 'hidden', 'weight' => 0])->save();
    echo "Created block_content.basic view-display with body (#184).\n";
  }
  // 10b-3. Ensure the `block_content.default` view-MODE config entity exists
  // (Canvas 1.8.0). Canvas 1.8 validates a block_content component's inputs
  // against core's block.settings.block_content:* schema (FullyValidatable),
  // whose `view_mode` key is required AND carries a
  // ConfigExists(prefix: core.entity_view_mode.block_content.) constraint. A
  // fresh CD build ships ZERO block_content view modes, so the banner's inputs
  // fail with "'view_mode' is a required key" — which blocks the editor from
  // PUBLISHING any Header-region change (the client screenshot). Provision
  // `default` (matches the block_content.basic.default view-display created in
  // 10b-2, so the banner body still renders). Idempotent by load.
  $evm_storage = \Drupal::entityTypeManager()->getStorage('entity_view_mode');
  if (!$evm_storage->load('block_content.default')) {
    $evm_storage->create([
      'id' => 'block_content.default',
      'targetEntityType' => 'block_content',
      'label' => 'Default',
    ])->save();
    echo "Created block_content.default view mode (#184, Canvas 1.8.0 view_mode requirement).\n";
  }
  // 10c. Create the banner block_content entity (idempotent by UUID). The body
  // text is a placeholder the client edits at /admin/content/block (an empty body
  // hides the banner). Mirrors Eduity content/block_content/announcements-banner.yml.
  $bc_storage = \Drupal::entityTypeManager()->getStorage('block_content');
    // GUARDED (#301). Was an existence probe, so a client who deleted the banner
    // at /admin/content/block got it back on the next deploy WITH THE RECIPE'S
    // PLACEHOLDER TEXT, losing whatever they had written. Deleting a block is an
    // ordinary editorial act.
    //
    // Distinct from the header-placement guard further down: that one is about
    // where the banner sits, this one is about the block existing at all.
    //
    // Body EDITS were always safe -- the create only fires when the entity is
    // absent -- so the loss here is deletion, not editing.
    $existing = $bc_storage->loadByProperties(['uuid' => $banner_uuid]);
    $verdict = $cd_create_once(
      'block.announcements_banner',
      (bool) $existing,
      static function () use ($bc_storage, $banner_uuid): void {
        $bc_storage->create([
          'uuid' => $banner_uuid,
          'type' => 'basic',
          'info' => 'Announcements Banner',
          'reusable' => TRUE,
          'body' => [
            'value' => '<p>example.org is an initiative to build community-owned digital infrastructure. <a href="/membership">Now accepting pilot members!</a></p>',
            'format' => 'content_format',
          ],
        ])->save();
      }
    );
    $cd_report('Announcements Banner block', $verdict);

  // 10d. Register the Canvas Component config for the banner block, then add it
  // as a root-level component FIRST in the byte_theme.header tree.
  // WHY the manual Component::create: Canvas's generateComponents() does NOT
  // auto-enumerate per-instance block_content components in 1.7.0 (they're
  // normally created on first UI placement). We replicate ComponentSourceManager
  // ::generateComponents()'s exact path (createInstance('block', …) →
  // generateVersionHash() → Component::create()->save()) so the version hash is
  // Canvas-computed (no OutOfRangeException risk). The `default_settings` MUST be
  // populated or the block renders empty.
  $banner_component_id = 'block.block_content.' . $banner_uuid;
  $block_plugin_id = 'block_content:' . $banner_uuid;
  \Drupal::service('plugin.manager.block')->clearCachedDefinitions();
  // `view_mode` is REQUIRED on block_content components under Canvas 1.8.0 (see
  // 10b-3). It must be in default_settings or the Component config + every
  // header-tree instance fail validation on publish.
  $default_settings = [
    'id' => $block_plugin_id,
    'label' => 'Announcements Banner',
    'label_display' => '0',
    'provider' => 'block_content',
    'view_mode' => 'default',
  ];
  // (Re)generate the Component when it's absent OR when an EXISTING one predates
  // the Canvas 1.8.0 view_mode requirement (its stored default_settings lacks
  // view_mode) — that's the case on prod/staging today, and it's why the client can't
  // publish. Adding view_mode changes the Canvas version hash, so we always
  // recompute active_version here; the header-tree sync branch below then carries
  // the new hash into the instance. Idempotent: a Component already carrying
  // view_mode regenerates to the same hash (no-op save).
  // Heal when the Component is absent OR its stored view_mode differs from the
  // one we ship ('default'). Two broken states exist in the wild: (a) pre-1.8
  // components with NO view_mode key at all; (b) components Canvas 1.8
  // auto-defaulted to view_mode='full' — but block_content.full has no view mode
  // config on this site, so its ConfigExists constraint STILL fails on publish.
  // Comparing to the exact value catches both.
  $existing_component = \Drupal\canvas\Entity\Component::load($banner_component_id);
  $needs_view_mode = TRUE;
  if ($existing_component) {
    $vp = $existing_component->get('versioned_properties') ?? [];
    $active = \Drupal\canvas\Entity\VersionedConfigEntityBase::ACTIVE_VERSION;
    $ds = $vp[$active]['settings']['default_settings'] ?? [];
    $needs_view_mode = ($ds['view_mode'] ?? NULL) !== 'default';
  }
  if (!$existing_component || $needs_view_mode) {
    // DELETE-then-recreate (not in-place set) — a reused Component entity keeps
    // its stale versioned_properties on save (the block plugin's
    // defaultConfiguration() view_mode='full' wins back), so an in-place ->set()
    // silently reverts view_mode to 'full'. A clean delete + create from the
    // source is how regen-canvas-components.php handles the same class of drift.
    if ($existing_component) {
      $existing_component->delete();
    }
    $csm = \Drupal::service(\Drupal\canvas\ComponentSource\ComponentSourceManager::class);
    $source = $csm->createInstance('block', [
      'local_source_id' => $block_plugin_id,
      'default_settings' => $default_settings,
    ]);
    $ver = $source->generateVersionHash();
    \Drupal\canvas\Entity\Component::create([
      'id' => $banner_component_id,
      'provider' => 'block_content',
      'source' => 'block',
      'status' => TRUE,
      'versioned_properties' => [
        \Drupal\canvas\Entity\VersionedConfigEntityBase::ACTIVE_VERSION => ['settings' => ['default_settings' => $default_settings]],
      ],
      'active_version' => $ver,
      'source_local_id' => $block_plugin_id,
      'label' => 'Announcements Banner',
    ])->save();
    echo ($existing_component ? "Healed" : "Registered") . " Canvas component $banner_component_id with view_mode=default (#184, Canvas 1.8.0).\n";
  }

  // Add the banner to the header tree. CRITICAL: re-save through the entity API
  // (page_region is a config entity; a raw config.storage->write() desyncs
  // PageRegion::loadForTheme and the navbar vanishes site-wide — #169/#170).
  // Idempotent: skip if present; if present, keep its version in sync.
  $header_pr = \Drupal::entityTypeManager()->getStorage('page_region')->load('byte_theme.header');
  if ($header_pr) {
    $tree = $header_pr->get('component_tree'); // config entity → raw array
    $ver = \Drupal::config('canvas.component.' . $banner_component_id)->get('active_version');
    $found = FALSE;
    foreach ($tree as $k => $item) {
      if (($item['component_id'] ?? '') === $banner_component_id) {
        $found = TRUE;
        // Heal BOTH the pinned version (hash changed when view_mode was added to
        // the Component) AND the instance inputs (Canvas 1.8.0 requires view_mode
        // on the instance too, else publish fails — the client's error). inputs on a
        // page_region tree item is a plain array (not the JSON-string form used
        // on canvas_page).
        $inst_inputs = $item['inputs'] ?? [];
        if (is_string($inst_inputs)) {
          $inst_inputs = json_decode($inst_inputs, TRUE) ?: [];
        }
        $version_stale = ($item['component_version'] ?? '') !== $ver;
        $inputs_stale = !array_key_exists('view_mode', $inst_inputs);
        if ($version_stale || $inputs_stale) {
          $tree[$k]['component_version'] = $ver;
          $inst_inputs['view_mode'] = 'default';
          $tree[$k]['inputs'] = $inst_inputs;
          $header_pr->set('component_tree', $tree);
          $header_pr->save();
          $ensure_page_region_uuid('byte_theme.header'); // re-heal after save (see §9 helper).
          echo "Healed banner in header tree — version + view_mode (#184, Canvas 1.8.0).\n";
        }
        break;
      }
    }
      // GUARDED (#301). This was `if (!$found && $ver)` -- a pure existence probe,
      // so removing the banner in Canvas put it straight back at position 0, above
      // the navbar, on every deploy. The editor could never be rid of it, and the
      // doc block on $cd_create_once names this exact operation as the example of
      // "absence treated as drift".
      //
      // $cd_create_once records the creation, so a LATER absence reads as a human
      // decision rather than drift: 'created' the first time, 'exists' while it is
      // there, 'respected' once we have made it and someone has since removed it.
      if ($ver) {
        $verdict = $cd_create_once(
          'header.announcements_banner',
          $found,
          static function () use (&$tree, $banner_component_id, $ver, $header_pr, $ensure_page_region_uuid): void {
            // Prepend so it renders ABOVE the navbar (matches the
            // .region-header > div:first-child:not(.navbar) CSS).
            array_unshift($tree, [
              'uuid' => 'cd111111-0184-5b01-bbbb-000000000001',
              'component_id' => $banner_component_id,
              'component_version' => $ver,
              'inputs' => ['label' => 'Announcements Banner', 'label_display' => '0', 'view_mode' => 'default'],
            ]);
            $header_pr->set('component_tree', $tree);
            $header_pr->save(); // entity API -> rebuilds loadForTheme index (#169/#170).
            $ensure_page_region_uuid('byte_theme.header'); // re-heal after save (see section 9 helper).
          }
        );
        $cd_report('Announcements banner in header', $verdict);
      }
  }
}

// 11. Cap snapshot-restored open-ended recurrence rules at the import horizon
// (#200). smart_date_recur's cron selects every smart_date_rule whose `limit`
// column is NULL (RuleStorage::getRuleIdsToCheck) and re-extends it through
// SmartDateRule::getNewInstances() — which resolves its window via
// getMonthsLimit($this), passing the RULE entity instead of the field
// definition. SmartDateRule has neither getThirdPartySetting() nor
// getSetting(), so the lookup falls through to the hard-coded 12-month default
// and field_when's month_limit=3 is never consulted (verified live on
// smart_date 4.2.8, 2026-07-02: one cron run grew each weekly feed series
// 14 → 53 deltas; the /calendar render then exceeded the 60 s FPM kill).
// SmartDateRecurTarget now bakes UNTIL at the horizon into every rule it
// creates, but rules restored from db-snapshot.sql.gz predate that fix and the
// first hourly cron after a deploy fires BEFORE the first 12 h re-import can
// replace them (the snapshot's stale smart_date_recur_check state doesn't
// gate it). This heal closes that window. Scope: only rules referenced from
// FEED-imported event nodes (feeds_item present) — hand-authored rules are
// left alone (an editor may legitimately manage an open-ended series; the
// upstream getMonthsLimit bug is tracked for a contrib patch in #200).
// Idempotent: the isNull('limit') query returns nothing once healed.
{
  $horizon_months = class_exists('\Drupal\cd_smart_date_import\Feeds\Target\SmartDateRecurTarget')
    ? \Drupal\cd_smart_date_import\Feeds\Target\SmartDateRecurTarget::HORIZON_MONTHS
    : 3;
  $db = \Drupal::database();
  $open_rids = [];
  if ($db->schema()->tableExists('smart_date_rule')) {
    $open_rids = $db->select('smart_date_rule', 'r')
      ->fields('r', ['rid'])
      ->isNull('r.limit')
      ->execute()
      ->fetchCol();
  }
  $healed = 0;
  if ($open_rids) {
    $rule_storage = \Drupal::entityTypeManager()->getStorage('smart_date_rule');
    $node_storage = \Drupal::entityTypeManager()->getStorage('node');
    // Date-only on purpose — the widget-canonical form that round-trips the
    // smart_date_recur edit form; see the matching comment in
    // SmartDateRecurTarget::buildRule().
    $until = 'UNTIL=' . gmdate('Y-m-d', strtotime('+' . $horizon_months . ' months'));
    foreach ($open_rids as $rid) {
      // Find the node whose field_when references this rule.
      $nid = $db->select('node__field_when', 'w')
        ->fields('w', ['entity_id'])
        ->condition('w.field_when_rrule', $rid)
        ->range(0, 1)
        ->execute()
        ->fetchField();
      if (!$nid) {
        continue; // Orphaned rule — hook_node_presave cleanup owns those.
      }
      $node = $node_storage->load($nid);
      if (!$node || $node->bundle() !== 'event'
        || !$node->hasField('feeds_item') || $node->get('feeds_item')->isEmpty()) {
        continue; // Hand-authored (or not an event) — leave untouched.
      }
      $rule = $rule_storage->load($rid);
      if ($rule) {
        $rule->set('limit', $until);
        $rule->set('unlimited', FALSE);
        $rule->save();
        $healed++;
      }
    }
  }
  echo "Recurrence-rule horizon heal (#200): {$healed} feed-imported rule(s) capped at +{$horizon_months} months.\n";
}

// 12. cd-section → cd-prose rich-text migration (#198). the client asked for a
// WYSIWYG editor instead of raw-HTML boxes. cd-prose is cd-section's twin with
// a Canvas rich-text `body` (CKEditor5 sidebar widget) — see
// components/cd-prose/. Rich text is backed by the canvas_html_block format,
// which allows only prose tags (p/a/em/strong/u/br/ul/ol/li); it STRIPS
// h2-h6/div/section. So we move only the instances whose body uses prose tags
// (25 of 28); the 3 that carry structural markup (the /services grid +
// category <h4>s, and the /services + /what-is-open-source FAQ <h3>s) STAY on
// cd-section (its plain-HTML body is the deliberate layout escape hatch) and
// are untouched. Modeling those two pages as first-class components is a
// tracked follow-up (#198), not a launch-eve change.
//
// Per moved instance: (a) component_id → sdc.byte_theme.cd-prose;
// (b) inputs.body bare string → {value, format: canvas_html_block} (the editor
// widget only rehydrates from the map; a bare string shows an empty editor);
// (c) component_version → cd-prose's active_version (each Canvas instance pins
// a component version hash; a wrong/absent pin throws OutOfRangeException at
// render — CLAUDE.md gotcha).
// Runs AFTER canvas-regen (cd-prose config + hash exist). Idempotent: an
// instance already on cd-prose is skipped. Fresh builds import the recipe YAMLs
// already split (25 cd-prose + 3 cd-section), so this only repins version on
// those; snapshot-restored sites (old snapshot = all cd-section, bare-string
// body) get the full move.
{
  $prose_ver = \Drupal::config('canvas.component.sdc.byte_theme.cd-prose')->get('active_version');
  // Also keep the 3 instances that STAY on cd-section pinned to its live hash,
  // so a future cd-section schema bump can't orphan them with a stale
  // component_version (OutOfRangeException at render — the CLAUDE.md gotcha).
  // regen only repins content_templates + page_regions, never canvas_page
  // content instances, so nothing else does this for them.
  $section_ver = \Drupal::config('canvas.component.sdc.byte_theme.cd-section')->get('active_version');
  // Prose-only tag allowlist mirrors canvas_html_block (keep in sync).
  $is_prose_body = static function (string $html): bool {
    preg_match_all('#</?([a-zA-Z0-9]+)#', $html, $m);
    $prose = ['p', 'a', 'em', 'strong', 'b', 'i', 'u', 'br', 'ul', 'ol', 'li'];
    foreach (array_unique($m[1]) as $tag) {
      if (!in_array(strtolower($tag), $prose, TRUE)) {
        return FALSE;
      }
    }
    return TRUE;
  };
  $page_storage = \Drupal::entityTypeManager()->getStorage('canvas_page');
  $moved = 0;
  $left = 0;
  $touched_pages = 0;
  if ($prose_ver) {
    foreach ($page_storage->loadMultiple() as $page) {
      $components = $page->get('components')->getValue();
      $page_changed = FALSE;
      foreach ($components as $delta => $c) {
        $cid = $c['component_id'] ?? '';
        if ($cid === 'sdc.byte_theme.cd-prose') {
          // Already migrated — just keep its version pinned to live.
          if (($c['component_version'] ?? '') !== $prose_ver) {
            $components[$delta]['component_version'] = $prose_ver;
            $page_changed = TRUE;
          }
          continue;
        }
        if ($cid !== 'sdc.byte_theme.cd-section') {
          continue;
        }
        $inputs = $c['inputs'] ?? '{}';
        $inputs = is_string($inputs) ? (json_decode($inputs, TRUE) ?: []) : $inputs;
        // Read the body text whether it's already a map or a bare string.
        $body = $inputs['body'] ?? '';
        $body_text = is_array($body) ? ($body['value'] ?? '') : (string) $body;
        if ($body_text === '' || !$is_prose_body($body_text)) {
          // Structural markup (or empty) — stays on cd-section. Keep its
          // version pin fresh so a future cd-section schema bump can't orphan
          // it (see $section_ver note above).
          $left++;
          if ($section_ver && ($c['component_version'] ?? '') !== $section_ver) {
            $components[$delta]['component_version'] = $section_ver;
            $page_changed = TRUE;
          }
          continue;
        }
        // Move this instance to cd-prose.
        if (is_string($body)) {
          $inputs['body'] = ['value' => $body, 'format' => 'canvas_html_block'];
        }
        $components[$delta]['component_id'] = 'sdc.byte_theme.cd-prose';
        $components[$delta]['component_version'] = $prose_ver;
        $components[$delta]['inputs'] = json_encode($inputs, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $moved++;
        $page_changed = TRUE;
      }
      if ($page_changed) {
        $page->set('components', $components);
        $page->save();
        $touched_pages++;
      }
    }
  }
  echo "cd-prose rich-text migration (#198): moved {$moved} instance(s) to cd-prose, left {$left} on cd-section, across {$touched_pages} page(s).\n";
}

// Backfill field_featured_image on the "How We Built It" blog series.
//
// Drupal recipe CONTENT import is create-only — it imports a content entity by
// UUID only if it doesn't already exist, and never UPDATES an existing one. On
// an environment where these blog nodes already exist (e.g. prod, restored from
// db-snapshot.sql.gz), a recipe re-run creates the NEW media/file entities but
// SKIPS the pre-existing nodes, so the field_featured_image value declared in
// each node YAML never reaches the DB — the hero renders imageless (the
// hero-blog.twig NULL guard keeps it from erroring, but there's no image).
// Fresh builds (staging) create the nodes WITH the field, so this is a no-op
// there. This backfill sets the link idempotently: only when the field is empty,
// and only if both the node and its media resolve. Same load→isEmpty→set→save
// pattern as the field_source backfill above. UUIDs are the stable recipe UUIDs
// (node uuid => the field_featured_image.entity media uuid in that node's YAML).
$hwbi_featured = [
  'b3a63569-76ba-55c6-a217-5424ff40009b' => '857cf675-4e8d-4cd0-92c0-6f59ecc5d8fa', // 00 why-this-stack
  '75946455-8027-5410-87ad-1b3c9e66d42a' => 'd7720db2-8ef8-4e90-a7a5-c7743bc1286f', // 01 install
  '5d2d3d76-57ed-588b-8710-c2b47630c82d' => '9036fe28-bb22-4647-8e69-4e3fa62ed78f', // 02 branding
  'cfd46706-0f6c-5066-bd8e-a63049e36f30' => 'de92d0d7-94cc-48c0-a732-8e2910c20124', // 03 components
  'cafa700c-1de9-511a-a24a-a453b154b915' => 'af5732b8-75e1-44dc-848d-df24c5820143', // 04 data-model
  '85f43647-8d67-5738-b134-c3423bd62069' => 'd4af52db-9920-44e6-80bf-8fb17e0a1647', // 05 calendar
  '17d26048-2914-5d65-a942-55488d7da452' => '7c4eb0ce-7ae1-4c7d-b80a-68ee7beb4e62', // 06 forms
  'dfed93a6-4391-5a20-a015-af9e520cc127' => '20213b8e-3bc7-4228-acf4-97d2dd229acf', // 07 cron
  '7e201143-7f73-5449-a516-722e42ccc439' => 'b970c890-002c-41f2-bee5-3fa397965f12', // 08 deploy
  'bb1dcd4c-6c69-52c1-ab3e-445f3bc32c41' => '82deaa1c-53ea-475f-9fa3-830d20dc2746', // 09 maintain
];
$node_storage = \Drupal::entityTypeManager()->getStorage('node');
$media_storage = \Drupal::entityTypeManager()->getStorage('media');
$hwbi_updated = 0;
$hwbi_missing = [];
foreach ($hwbi_featured as $node_uuid => $media_uuid) {
  $nodes = $node_storage->loadByProperties(['uuid' => $node_uuid]);
  $node = reset($nodes);
  if (!$node) {
    // Node not present in this environment (e.g. it wasn't in the snapshot) —
    // the recipe import will create it WITH the field, so nothing to do here.
    continue;
  }
  if (!$node->hasField('field_featured_image') || !$node->get('field_featured_image')->isEmpty()) {
    // Field already set (or absent on this bundle) — idempotent no-op.
    continue;
  }
  $medias = $media_storage->loadByProperties(['uuid' => $media_uuid]);
  $media = reset($medias);
  if (!$media) {
    $hwbi_missing[] = $media_uuid;
    continue;
  }
  $node->set('field_featured_image', ['target_id' => $media->id()]);
  $node->save();
  $hwbi_updated++;
}
if ($hwbi_updated > 0) {
  echo "Backfilled field_featured_image on $hwbi_updated How-We-Built-It blog post(s).\n";
}
if ($hwbi_missing) {
  echo "WARNING: " . count($hwbi_missing) . " How-We-Built-It featured media UUID(s) did not resolve (media not imported yet?): " . implode(', ', $hwbi_missing) . "\n";
}

// Backfill default_value on the event field_when Smart Date field (#216).
// SmartDateWidgetBase::formElement() reads the duration config from
// getDefaultValueLiteral()[0]; an empty default_value throws a warning wall +
// renders an empty Duration select on /node/add/event (the client). Recipe
// config import is create-only, so an environment where node.event.field_when
// already exists (prod, from the snapshot) won't pick up the YAML change — set it
// here idempotently. default_date_type: '' injects NO date on new events.
$fw = \Drupal::entityTypeManager()->getStorage('field_config')->load('node.event.field_when');
if ($fw && empty($fw->getDefaultValueLiteral())) {
  $fw->setDefaultValue([[
    'default_date_type' => '',
    'default_date' => '',
    'default_duration' => '60',
    'default_duration_increments' => "30\n60|1 hour\n90\n120|2 hours\ncustom",
    'min' => '',
    'max' => '',
  ]])->save();
  echo "Backfilled default_value on node.event.field_when (#216 — Create Event Duration select).\n";
}

// REMOVED 2026-08-05: this block re-synced field_content on the 12 How-We-Built-It
// posts FROM their YAMLs on every deploy, twice. It was the same defect as
// $cd_publish_nodes v1 (fixed in f4db316) but across twelve nodes instead of one,
// and worse in one respect: it called neither setNewRevision() nor
// setRevisionUserId(), so an editor's rewrite was either overwritten in place with
// no recoverable revision, or replaced by a revision stamped with THEIR uid.
//
// The diff check was not a guard. A human edit is exactly what makes the stored
// value differ from the YAML, so editing a post was the trigger for losing it.
//
// The rule, same as f4db316: recipe YAML CREATES content once. After that the
// editor owns it, and a deploy does not get to re-litigate their text. If a YAML
// revision genuinely needs to reach a live site, that is a deliberate
// `drush php:script` run by a human who can read a diff first — not an unattended
// step that fires twice on every deploy.
//
// Consequence, stated plainly because docs/SETUP.md used to imply otherwise: an
// edit to content/node/*.yml does NOT reach a site that already imported the node.

// 12. Register the `block_content_type` entity type as installed (#247).
//
// /admin/reports/status shows a permanent red Error on BOTH prod and staging:
//   "Entity/field definitions — Mismatched entity and/or field definitions
//    ... Block type: The /Block type/ entity type needs to be installed."
//
// It is a BOOKKEEPING inconsistency, not broken functionality: the
// block_content module is enabled, the block_content_type definition exists in
// code (label "Block type"), and the `basic` block type + the announcements
// banner both exist and render fine. What's missing is the definition's record
// in the installed entity-type definitions key-value store — Drupal compares
// code-defined vs installed-recorded and correctly reports the gap. Most likely
// from fix-settings' `drush en block_content` running in an order that skipped
// registration.
//
// Why fix a cosmetic error: a permanently red status page is noise the CLIENT
// sees, and it trains everyone to ignore the report — so a real error would hide
// in it. (This one hid on production for months; it only surfaced because the client
// pasted the status page.)
//
// Safe: block_content_type is a CONFIG entity type, so installEntityType() only
// records the definition — it creates no tables and touches no content. Guarded
// on the change summary, so it is a no-op once healed. Verified locally: change
// summary went ["block_content_type"] -> empty, the `basic` type and the banner
// survived, and byte_theme.header still validates with 0 violations (no #240
// regression).
//
// ⚠️ Do NOT use `drush entity:updates` — the historical fix for this class of
// error is REMOVED in Drupal 11.4 / drush 13.7+ ("Command not defined").
$dum = \Drupal::entityDefinitionUpdateManager();
if (!empty($dum->getChangeSummary()['block_content_type'])) {
  $bct_def = \Drupal::entityTypeManager()->getDefinition('block_content_type', FALSE);
  if ($bct_def) {
    $dum->installEntityType($bct_def);
    echo "Registered block_content_type entity type as installed (#247 — clears the status-report Error).\n";
  }
  else {
    echo "WARN: block_content_type definition not found — skipping (#247).\n";
  }
}

// Publish blog nodes whose recipe YAML says published but whose existing node is
// still a draft.
//
// WHY THIS IS NEEDED AT ALL: the recipe content importer keys on `_meta.uuid` and
// CREATES entities that do not exist — it does not push `status` / `moderation_state`
// onto an entity that already does. So flipping `status: false` -> `true` in a
// content YAML has NO EFFECT once the node has been imported once. The YAML looks
// authoritative and is silently ignored, which is a bad combination.
//
// Found 2026-08-04 publishing "How We Built It, Part 10": the YAML said published,
// the deploy reported success, and the post 404'd while Parts 0-9 were all live.
//
// MEASURED 2026-08-04, so it does not have to be guessed again: the importer updates
// NEITHER the moderation state NOR the body. Part 10 was published by the block below
// on one deploy and came back 200 — still serving the draft body written the previous
// day, "Seven things that broke" where the YAML said "Ten". So editing a content YAML
// after first import changes nothing at all, silently, in both respects. That is
// structural, not a misconfiguration: core's importer takes an `Existing` enum that has
// exactly two cases, Error and Skip (core/lib/Drupal/Core/DefaultContent/Existing.php),
// and RecipeRunner hardcodes Skip. There is no update mode to ask for.
//
// THE FIRST VERSION OF THIS BLOCK ALSO SYNCED title / description / body FROM THE YAML,
// and that was wrong. It converged the node on the YAML on EVERY deploy, so an editor's
// change in the admin UI was silently reverted the next time we shipped anything — and
// because Node::preSave() only assigns a revision user when none is set, the revision
// that ate their work was stamped with THEIR uid, not ours. Measured on staging with a
// throwaway node: edit as uid 2 -> deploy -> title back to the YAML value, revision_uid
// 2, log message "Synced from recipe YAML by post_install.php.".
//
// The guard below was wrong in the mirror image of the same way. It asked "is this node
// unpublished RIGHT NOW", so pulling a post down in the admin UI would be undone by the
// next deploy — republishing something a person deliberately took down, twice per deploy
// (drush-recipe.sh runs post_install on both passes). Measured the same way.
//
// So: this block now PUBLISHES ONCE and never touches content. The question it asks is
// "has this node ever been published", which is a probe of the live system in the house
// style (civicrm-install.sh:311-312) and the same create-only shape as setup-tfa.php:45.
// Our own publish write is the event that answers it, so the block disarms itself by
// design rather than by accident. After that first publication the editor owns the post.
//
// The consequence, stated plainly because docs/SETUP.md used to claim otherwise: a
// revision to a content YAML does NOT reach a site that already imported that node.
// Recipe YAML creates content once. If we ever want real convergence it belongs in a
// deliberate `drush php:script` run by a human who can see a diff first — not in an
// unattended step that runs on every deploy.
$cd_publish_nodes = [
  // How We Built It, Part 10: Putting a CRM Inside Your Website
  '83007c7f-79dd-5791-a678-d27a861cfe73' => 'How We Built It, Part 10',
];
$cd_node_yaml_dir = __DIR__ . '/content/node';
foreach ($cd_publish_nodes as $cd_uuid => $cd_label) {
  $cd_nodes = \Drupal::entityTypeManager()->getStorage('node')->loadByProperties(['uuid' => $cd_uuid]);
  $cd_node = $cd_nodes ? reset($cd_nodes) : NULL;
  if (!$cd_node) {
    echo "WARN: node $cd_uuid ($cd_label) not found — recipe import may not have run.\n";
    continue;
  }

  // Has this node EVER had a published revision? `status` is revisionable, so the
  // revision table answers this directly. Monotonic, and a pure probe — no marker
  // to keep in sync, nothing to reset, and a restored database carries the answer
  // with it because the answer IS the content.
  //
  // If it has been published, a human's publication decision is on record — including
  // a deliberate unpublish — and re-litigating it on every deploy is not ours to do.
  $cd_ever_published = (bool) \Drupal::entityQuery('node')
    ->allRevisions()
    ->accessCheck(FALSE)
    ->condition('nid', $cd_node->id())
    ->condition('status', 1)
    ->range(0, 1)
    ->execute();
  if ($cd_ever_published) {
    continue;
  }

  // Only act if the YAML actually asks for publication. Located by uuid rather than
  // by filename, so a rename cannot silently disconnect the two.
  $cd_yaml_published = FALSE;
  $cd_found_yaml = FALSE;
  foreach (glob("$cd_node_yaml_dir/*.yml") ?: [] as $cd_file) {
    $cd_data = \Symfony\Component\Yaml\Yaml::parse(file_get_contents($cd_file));
    if (($cd_data['_meta']['uuid'] ?? NULL) === $cd_uuid) {
      $cd_found_yaml = TRUE;
      $cd_yaml_published = ($cd_data['default']['status'][0]['value'] ?? FALSE) == TRUE;
      break;
    }
  }
  if (!$cd_found_yaml) {
    echo "WARN: no content YAML found for $cd_uuid ($cd_label) — skipping.\n";
    continue;
  }
  if (!$cd_yaml_published) {
    echo "Node '$cd_label': YAML does not say published — leaving it alone.\n";
    continue;
  }

  $cd_node->set('moderation_state', 'published');
  $cd_node->setPublished(TRUE);
  $cd_node->setNewRevision(TRUE);
  // Without this the revision inherits whoever wrote the PREVIOUS one — Node::preSave()
  // only assigns a revision user when none is set, and setNewRevision() clears only the
  // revision-ID key. That is how the old code managed to stamp a machine write with the
  // client's name. uid 1 is the account the recipe imports content as.
  $cd_node->setRevisionUserId(1);
  $cd_node->setRevisionLogMessage('First publication by post_install.php: the recipe YAML said published and this node had never been published. Content is NOT synced from YAML — the editor owns it from here.');
  $cd_node->setRevisionCreationTime(\Drupal::time()->getRequestTime());
  $cd_node->save();
  echo "Published node '$cd_label' (first publication).\n";
}

// ---------------------------------------------------------------------------
// Content is authored by an organisation account, not a person's.
//
// the client, 2026-08-05: "Why are you identified as Author on all of the content?
// Can we transfer that and disable direct use? For the C.D website it should be
// membership@example.org." Every node was owned by uid 1, the account the
// recipe and the feed importer run as.
//
// Deliberately nodes only. Canvas Pages keep uid 1 because the Byte stock-page
// sweep above uses that ownership to tell "the recipe made this, safe to
// delete" from "the client made this, never touch". Re-owning pages would blunt
// it.
$cd_owner_name = 'example.org';
$cd_owner_mail = 'membership@example.org';
$cd_user_storage = \Drupal::entityTypeManager()->getStorage('user');

$cd_owners = $cd_user_storage->loadByProperties(['name' => $cd_owner_name]);
$cd_owner = $cd_owners ? reset($cd_owners) : NULL;
if (!$cd_owner) {
  $cd_owner = $cd_user_storage->create([
    'name' => $cd_owner_name,
    'mail' => $cd_owner_mail,
    // No password is set, so it cannot be logged into. It exists to own
    // content, which is what the client meant by "disable direct use".
    'status' => 1,
  ]);
  $cd_owner->save();
  echo "Created content owner '{$cd_owner_name}' (uid {$cd_owner->id()}).\n";
}
$cd_owner_uid = (int) $cd_owner->id();

// Reassign anything still on uid 1. Runs every deploy so feed-imported events,
// which arrive owned by whoever owns the feed, land correctly too.
$cd_node_storage = \Drupal::entityTypeManager()->getStorage('node');
$cd_stale = \Drupal::entityQuery('node')->accessCheck(FALSE)->condition('uid', 1)->execute();
if ($cd_stale) {
  $cd_moved = 0;
  foreach (array_chunk($cd_stale, 50) as $cd_chunk) {
    foreach ($cd_node_storage->loadMultiple($cd_chunk) as $cd_n) {
      $cd_n->setOwnerId($cd_owner_uid);
      $cd_n->setRevisionUserId($cd_owner_uid);
      // No new revision: this is a correction, not an edit anyone made.
      $cd_n->setNewRevision(FALSE);
      $cd_n->save();
      $cd_moved++;
    }
    $cd_node_storage->resetCache($cd_chunk);
  }
  echo "Re-owned {$cd_moved} node(s) to '{$cd_owner_name}'.\n";
}

// The feeds themselves, so future imports arrive owned correctly rather than
// being corrected after the fact on the next deploy.
if (\Drupal::moduleHandler()->moduleExists('feeds')) {
  foreach (\Drupal::entityTypeManager()->getStorage('feeds_feed')->loadMultiple() as $cd_feed) {
    if ((int) $cd_feed->getOwnerId() !== $cd_owner_uid) {
      $cd_feed->setOwnerId($cd_owner_uid);
      $cd_feed->save();
      echo "Feed '{$cd_feed->label()}' re-owned to '{$cd_owner_name}'.\n";
    }
  }
}

// ─────────────────────────────────────────────────────────────────────────────
// The "How We Built It" series carries its author's byline and a link back to
// where it is also published.
//
// The series was written by the maintainer and cross-published at
// scripthammer.com. The #304 reassignment moved every node's OWNER to the
// example.org account, which is what the client asked for and is right: the
// co-op owns the content. Owner is not the same thing as author, though, and the
// reassignment left the series with no visible credit at all.
//
// Nothing needed building for the byline. field_blog__byline already exists on the
// blog type, canvas.content_template.node.blog.full already maps it to hero-blog's
// `author` prop, and hero-blog.twig already renders "By {{ author }}" when it is
// not empty. The field was simply never populated. Verified end to end on staging
// before this was written.
//
// CREATE-ONCE, NOT CONVERGED (#301). Recipe content YAML is create-only, so these
// values reach a fresh install through the YAML and existing posts through here.
// Both go through $cd_create_once: if the byline or the footer is later edited or
// removed, that is a decision and the next deploy leaves it alone.
$cd_series_byline = 'the maintainer';
// <div>, not <p>. content_format's filter_html allows `class` on <div> outright but
// only four text-align-* values on <p>, so the Tailwind classes on a <p> were stripped
// at render while sitting untouched in the database. Caught by diffing the stored value
// against the served HTML on production, not by reading the filter config.
$cd_series_credit = '<div class="text-center text-sm mt-8 mb-4"><em>Written by '
  . '<a href="https://scripthammer.com/">the maintainer</a> and also published at '
  . '<a href="https://scripthammer.com/blog/">ScriptHammer</a>.</em></div>';
$cd_credit_marker = '">ScriptHammer</a>.</em></div>';
$cd_credit_old    = '">ScriptHammer</a>.</em></p>';

$cd_series_nids = \Drupal::entityQuery('node')
  ->condition('type', 'blog')
  ->condition('title', 'How We Built It%', 'LIKE')
  ->accessCheck(FALSE)
  ->execute();

$cd_bylined = $cd_credited = 0;
foreach (\Drupal::entityTypeManager()->getStorage('node')->loadMultiple($cd_series_nids) as $cd_post) {
  $cd_key = 'series_byline.' . $cd_post->uuid();
  $cd_has_byline = $cd_post->hasField('field_blog__byline')
    && trim((string) $cd_post->get('field_blog__byline')->value) !== '';

  $verdict = $cd_create_once($cd_key, $cd_has_byline, static function () use ($cd_post, $cd_series_byline, &$cd_bylined): void {
    $cd_post->set('field_blog__byline', $cd_series_byline);
    $cd_post->setNewRevision(TRUE);
    $cd_post->setRevisionUserId(1);
    $cd_post->setRevisionLogMessage('Byline restored for the How We Built It series.');
    $cd_post->save();
    $cd_bylined++;
  });
  if ($verdict === 'respected') {
    echo "  byline on '{$cd_post->label()}' was removed by hand — leaving it off.\n";
  }

  if (!$cd_post->hasField('field_content')) {
    continue;
  }
  $cd_body = (string) $cd_post->get('field_content')->value;

  // One-time upgrade for posts that got the <p> version from an earlier deploy.
  // Rewrites in place rather than appending, so nobody ends up with two footers.
  if (str_contains($cd_body, $cd_credit_old) && !str_contains($cd_body, $cd_credit_marker)) {
    $cd_old_full = str_replace(['<div class="text-center text-sm mt-8 mb-4">', '</div>'], ['<p class="text-center text-sm mt-8 mb-4">', '</p>'], $cd_series_credit);
    $cd_body = str_replace($cd_old_full, $cd_series_credit, $cd_body);
    $cd_post->set('field_content', ['value' => $cd_body, 'format' => $cd_post->get('field_content')->format ?: 'content_format']);
    $cd_post->setNewRevision(TRUE);
    $cd_post->setRevisionUserId(1);
    $cd_post->setRevisionLogMessage('Credit footer markup corrected so its classes survive the text filter.');
    $cd_post->save();
    echo "  credit footer markup corrected on '{$cd_post->label()}'.\n";
  }

  $cd_key2 = 'series_credit.' . $cd_post->uuid();

  $verdict2 = $cd_create_once($cd_key2, str_contains($cd_body, $cd_credit_marker), static function () use ($cd_post, $cd_body, $cd_series_credit, &$cd_credited): void {
    $cd_post->set('field_content', [
      'value'  => rtrim($cd_body) . "\n" . $cd_series_credit,
      'format' => $cd_post->get('field_content')->format ?: 'content_format',
    ]);
    $cd_post->setNewRevision(TRUE);
    $cd_post->setRevisionUserId(1);
    $cd_post->setRevisionLogMessage('ScriptHammer credit footer added.');
    $cd_post->save();
    $cd_credited++;
  });
  if ($verdict2 === 'respected') {
    echo "  credit footer on '{$cd_post->label()}' was removed by hand — not re-adding.\n";
  }
}
if ($cd_bylined || $cd_credited) {
  echo "How We Built It series: {$cd_bylined} byline(s) set, {$cd_credited} credit footer(s) added.\n";
}



// A DANGLING SHARE IMAGE MUST NOT DEGRADE SILENTLY (#336).
//
// byte_theme.settings:default_share_image holds a file id. preprocessHtml loads
// it and, when the load fails, simply leaves cd_default_share_image null so
// html.html.twig falls back to the committed og-image.png. Nothing reports the
// difference, so the config claims an image the site is not serving.
//
// That is the live state on production: the setting points at fid 33, the file
// entity is gone (it was never marked permanent, so Drupal's temporary-file cron
// removed it within hours), and every share card has been using the stock image
// since. The theme fix stops NEW uploads being lost; it cannot resurrect one.
//
// So: if the referenced file cannot be loaded, clear the reference and say so.
// Clearing is not destroying the client's choice — the choice is already gone —
// it is making the config agree with what the site actually serves, and putting
// a line in the deploy log that says the image needs re-uploading.
$cd_share_fid = theme_get_setting('default_share_image', 'byte_theme');
if (is_array($cd_share_fid)) {
  $cd_share_fid = reset($cd_share_fid);
}
if ($cd_share_fid) {
  $cd_share_file = \Drupal::entityTypeManager()->getStorage('file')->load((int) $cd_share_fid);
  if ($cd_share_file) {
    $cd_report('Default share image', 'kept (fid ' . $cd_share_fid . ' resolves)');
  }
  else {
    \Drupal::configFactory()->getEditable('byte_theme.settings')
      ->set('default_share_image', [])
      ->save();
    $cd_report(
      'Default share image',
      'CLEARED (fid ' . $cd_share_fid . ' no longer exists; share cards were already using the committed default. Re-upload at /admin/appearance/settings/byte_theme)'
    );
  }
}

\Drupal::service('cache.render')->invalidateAll();
\Drupal::service('cache.dynamic_page_cache')->invalidateAll();
\Drupal::service('cache.page')->invalidateAll();
echo "Done.\n";

# Changelog

All notable changes to this project are documented in this file.

## 6.3.4

- Keep less in the database:
  - remote products and variations are cached for 1 day instead of 7, without the REST `_links` every product carries. Without a persistent object cache, weekly verification used to keep a copy of each remote catalog in `wp_options`;
  - daily maintenance deletes the plugin's completed and canceled Action Scheduler actions, and their logs, after 7 days instead of Action Scheduler's 30. The queue runs every minute, so that alone was more than 40,000 actions;
  - daily maintenance deletes conflicts resolved more than 90 days ago. Open conflicts are kept.
- Honour the Webhook Log Retention setting. Daily maintenance always deleted webhook logs after 30 days, whatever the setting said. The default is now 30 days, as before in practice.

## 6.3.3

- Sync products whose image exists in the media library but has no file, as an import whose download failed leaves behind. The image is left out and the log names the product, instead of every full sync failing with "Image attachment … has no usable URL". An image that has a file but no URL still stops the sync.
- Explain what to fix when the remote store refuses a product or variation, instead of showing its message alone:
  - a GTIN it does not accept: the sync goes to the dead letter queue on the first attempt;
  - a downloadable file outside its approved download directories: the message gives the folder to approve there, and the sync goes to the dead letter queue on the first attempt;
  - an image it could not download, or got something other than an image: the message says to check firewall and hotlink protection. These are still retried, as they can be temporary.
- Load a new plugin class even when the site's `vendor/` folder comes from an older version, as when the plugin is updated by copying its files without running Composer.

## 6.3.2

- Explain a GTIN, UPC, EAN or ISBN that another product already uses on the remote store. WooCommerce there refused such a product with "Invalid or duplicated GTIN, UPC, EAN or ISBN" (in the remote site's language), and the sync was retried three times before going to the dead letter queue. The message now gives the GTIN and the remote product or variation that already has it, and the sync goes to the dead letter queue on the first attempt.
- Do the same for a variation whose GTIN or SKU another product already uses on the remote store. The message names the variation by its SKU and gives the remote product that already has the value.
- Fix a PHP warning ("Trying to access array offset on null") when a product deleted on the remote store was created again and the new copy was refused for a duplicate SKU or GTIN.

## 6.3.1

- Sync products that refer to an image deleted from the media library, or to an ID that is not an image. The missing image is left out, as it is not shown on the main site either, and the log says which product refers to it. Before, every full sync of such a product failed with "Image attachment … has no usable URL". An image that exists but has no URL (for example, an offloaded file that cannot be reached) still stops the sync, so a storage problem never removes images from remote stores.

## 6.3.0

- Fix "Remote identity mismatch" for duplicated products. WooCommerce's **Duplicate** copied the original's link to its remote product, so a copy with a new SKU pointed at the original's remote copy and every sync of it failed. Duplicates no longer copy the links, and a sync removes such a link by itself when the remote product carries the SKU of a different local product; the product is then created on the remote store. The remote product is not changed.
- Add **Product Links** on the Dead Letter Queue screen: check, or repair, the stored remote-product links of a store, for the products in the dead letter queue or for all linked products. Fixed products leave the dead letter queue and are synced again. `wp mss audit-links` does the same and gains `--dead-letter-only`.
- Stop retrying a sync blocked by a wrong product link or duplicate remote SKUs. It goes to the dead letter queue on the first attempt.

## 6.2.0

- Sync upsells, cross-sells and the products of a grouped product. They are found on each remote store by SKU; a linked product without an SKU, or not on the remote store yet, is left out until the next full sync. If the remote store cannot be asked, its links are left as they are.
- Keep global attributes global on remote stores. They were sent by name only, which WooCommerce saves as a custom attribute of the product, so remote attribute filters did not find those products. They are now sent with the remote store's attribute ID, matched by slug (or by the new name when the per-store attribute mapping renames them); a global attribute the remote store does not have is created there. Products and their variations switch over on their next full sync. A sync stops with an error if the remote store's attributes cannot be read, rather than sending them as custom ones.
- Sync brands (WooCommerce 9.6 and later), matched on each remote store by slug. A brand missing there is created, with its parent brands, when category auto-create is on, and left out otherwise. A product without brands clears the remote brands. Remote stores without brands are skipped.
- Send more of each product on a full sync: sold individually, purchase note, menu order, reviews allowed, low stock threshold, GTIN/EAN (WooCommerce 9.2 and later), the link and button text of external products, image titles and alt text, and the order of attributes.
- Send each variation's own description, weight, dimensions, shipping class, tax class, backorders, low stock threshold, menu order, enabled status, GTIN, virtual and downloadable settings, and its sale dates.
- Send a sale scheduled for later with its dates, instead of clearing it on the remote store until it starts.
- Clear on the remote store what was removed locally: weight, dimensions, shipping class, low stock threshold, all categories, all tags, all attributes, default attributes, a variation's image, and the virtual and downloadable ticks. Backorders are sent even when stock is not managed.
- Fix Primary Site Wins failing every time with "Primary-wins repair verification failed for description" for products whose description has a video embed (`<iframe>`), a `<style>` or `<script>` block, a form, an SVG or event attributes. WooCommerce's REST API removes these when it saves a description, so the check after the sync never matched and the conflict stayed open. The check now expects what WooCommerce keeps. The remote copies still have no embeds, as before.
- Fix moving a product to the trash, which never reached the remote stores. The trashed product was already in the trash when the plugin looked it up, so its deletion was not queued.
- Fix restoring a product from the trash, which left the remote copy in the remote trash. The remote product is now looked up in the trash, where WooCommerce keeps it out of ordinary searches.
- Fix permanent deletion of a product that was already in the remote trash, which left it there. With deletion mode "Delete permanently" it is now found in the remote trash and deleted.
- Fix "Delete permanently" and "Empty trash" in the product list, which never deleted the remote copies. WordPress deletes products there without the WooCommerce hook the plugin listened for.
- Fix deleting a variation, which never deleted the remote variation. The variation was already gone when the plugin read its SKU and parent.
- Fix `wp mss stores test`, which stopped with a fatal error. It now runs the store health check.
- Fix `wp mss sync --category=… --no-children`, which WP-CLI rejected, and `wp mss sync --store=…`, which queued the products for every store instead of that one.
- Fix `--yes` on `wp mss queue clear`, `wp mss dlq retry`, `wp mss dlq clear` and `wp mss config import`. WP-CLI rejected it, so these commands could not run from cron or scripts.

## 6.1.1

- Fix the Store Health Alert email, which was never sent. It read settings the email page does not save. It now goes to the address under **Settings → Email Notifications** when a remote store fails three health checks in a row, if email notifications and **API error and store health alerts** are on.

## 6.1.0

- Follow orders edited on a remote store after their stock was taken. More of a product, or a product added, waits for approval as a deduction of the difference. Less of one, or a product removed, waits as a return of the difference. Edits never change stock without approval, even when new orders deduct automatically. Returns still never give back more than the order took, edits included. An edit to an order whose deduction is still waiting updates the waiting deduction. Orders handled before this version are compared from their next delivery on.

## 6.0.0

**Breaking:** stock changes from orders on remote stores now wait for approval by default. After updating, a new order on a remote store does not deduct the main store's stock until you approve it under **Multi-Store Sync → Stock Approvals**. To keep deducting automatically, set **Settings → Order-Based Stock Sync → New Orders** to "Deduct stock automatically".

- Add the **Stock Approvals** page. It lists every stock change an order on a remote store asks for, with Approve and Reject buttons, one at a time or in bulk. Applied changes stay listed with their result. The tab and the dashboard show how many changes are waiting.
- Return stock to the main store when an order on a remote store is cancelled, refunded or fails (choose the statuses under Settings). Returns always wait for approval and give back only what the order took, once. An order cancelled while its deduction is waiting drops the deduction.
- Handle partial refunds. A refund that keeps the order's status reads the refunded products from the remote store and waits for approval. Refunds together never return more than the order took. A full refund after partial ones returns only the rest.
- Find orders the webhook missed. After each import of remote orders, an order that changed no stock, or a cancellation that was never returned, is added to Stock Approvals with a note, whatever the deduction mode. Checking starts from the first import after the update.
- Check each remote store's order webhook in the daily store health check. The check reports when no webhook sends orders here, when it is paused or disabled (WooCommerce disables a webhook after repeated failed deliveries), when it names another store, and when it only sends new orders. A broken webhook raises a store alert and shows on the Stock Approvals page.
- Add an optional email when stock changes wait for approval, at most once an hour (Settings → Email Notifications, off by default).
- Record what each remote order deducted and returned, so returns can be checked against it. Returns for orders handled before 6.0.0 show the quantities from the order and need checking before approval.
- The remote store's webhook must use the "Order updated" topic. "Order created" does not report cancellations or refunds.

## 5.8.1

- Fix Primary Site Wins failing to close conflicts for products whose description has line breaks, shortcodes or ampersands. WooCommerce returns descriptions with added paragraph markup and encoded entities, so the check after the sync now compares the text instead of the exact markup. The write itself had succeeded; a resync of the affected products now passes.
- Make one API call fewer for every product update while conflict detection is on, by reusing the remote product the sync has just looked up.
- Show the plugin's tab in WooCommerce Settings on the same grey background as the other tabs instead of white.
- Show a passed local `composer check` on GitHub: a `local-checks` commit status and a pull request comment with the results.

## 5.8.0

- Add a **Reset & test** button per store in the Store API Status panel. It closes the circuit breaker, clears the store's alerts and tests reading and writing at once. After a reset, the monitor judges the store only by calls made since then.
- Build release ZIPs only after the PHP Tests, Docker integration tests and Plugin Check pass on the tagged commit.
- Add `composer check` and a `pre-push` hook that runs it, so PHPCS, PHPStan and test failures are caught before a push.
- Tidy the admin screens. The Store API Status table has six columns instead of eight, with versions under the store name and one Problems column for the reasons and the last error. The dashboard shows store API health and drops the buttons that repeated the section links. The stores list shows the store name, puts the added date under it, and shows the monitor's status in the Health column. Queue, history and dashboard show readable sync types, sources and settings instead of raw values, and the queue says when a pending item waits for a failing store.

## 5.7.7

- Add a store API monitor. Every 15 minutes it reads recorded API calls and compares each store's error rate, retries and response time with its usual values. It probes stores with no successful call for 30 minutes. Problems show as an admin notice, in a new Store API Status panel on the API Usage page and, when API error emails are on, by email.
- Alert at once when a store rejects the API credentials, a firewall blocks requests or a redirect turns writes into reads. The daily health check now also checks that the key can write and reports remote WooCommerce, WordPress and PHP version changes.
- Name common failure pages instead of reporting "Invalid JSON": Cloudflare, Sucuri, Wordfence and other firewall blocks, maintenance and login pages, PHP notices printed before the JSON, and empty responses.
- Writes no longer follow redirects, and a write answered with a list is an error.
- Honour Retry-After. Lower the request timeout to 60 seconds with a 10-second connect timeout, and start retries only in the first 30 seconds of a call, so one slow store cannot hold a background worker for minutes.
- Record the HTTP status, the WooCommerce error code and the retry count of every API call. Error codes and SKUs stay readable in logs; only credentials are redacted.
- The circuit breaker counts only store failures (connection, 5xx, 429, 401/403, firewall). Validation errors for one product no longer pause syncing to the store.

## 5.7.6

- Group store connection diagnostics in the store edit screen and remove the plugin settings container background.

## 5.7.5

- Test WooCommerce product access from the store edit form using saved or newly entered API credentials.

## 5.7.4

- Add per-store diagnostics for WooCommerce product access, system status and WordPress application password authentication, including optional SKU lookup and error details.
- Protect saved store connection fields from accidental changes, clarify health check errors and fix the exclusions export script.

## 5.7.3

- Force Sync by Category now queues only directly assigned products by default; an option includes child categories. The category sync setting also defaults to direct products, and the query respects the selected option.

## 5.7.2

- Document the paginated metadata lookup used by the manual link audit for WordPress code checks.

## 5.7.1

- Apply category exclusions only to categories directly assigned to a product. Select each subcategory separately when it should also be excluded; sync preview and weekly verification follow the same rule.

## 5.7.0

- Use exact SKU as the primary product identity and validate saved remote IDs before product writes. Repair mismatched links when there is exactly one exact SKU match; stop for ambiguous or missing matches.
- Add `wp mss audit-links` for a read-only link audit and optional exact-SKU repair.
- Make Primary Site Wins detect remote changes, send full product data when a partial sync cannot repair changed fields, and verify changed fields before closing conflicts.
- Report actual Force Sync by category queue counts and distinguish filtered products, queue failures, and inactive stores.

## 5.6.3

- Fix orphan cleanup on stores that match products by slug: when the remote product ID is unknown, the lookup now searches by SKU.
- Cache the remote global attribute list per store for up to one hour during attribute term sync.
- Keep development files out of the release ZIP.
- Internal cleanup: removed unused methods, split the single-store product sync into smaller steps, and made the PHP test suite faster.

## 5.6.2

- Reduce repeated settings processing, email notification settings reads, and stock allocation setup during discrepancy rechecks.
- Build only the required category and tag lookup index during synchronization.
- Adjust dashboard action spacing and plugin settings layout.

## 5.6.1

- Recheck pending stock discrepancies in bounded daily batches and correct eligible mismatches using the primary store. Close older records after stock is verified.
- Align the plugin settings layout with WooCommerce and remove white section backgrounds.

## 5.6.0

- Weekly verification batches remote product reads and builds the catalog index and remote-only product list in one pass. Verification and preview share per-store price, stock, and product lookup rules.
- Force Sync resumes by product ID. Variation sync reuses a successfully uploaded attachment for variations that share the same source image in that run.
- The queue preserves wider sync requests during concurrent claims and uses an indexed pending count during processing. Weekly auto-correction counts products with accepted queue requests.
- Deletion audits track outcomes per store. Maintenance restores missing outcomes from the queue before cleaning up terminal rows.
- Webhook propagation retries failed store enqueues without deducting stock again. Force Sync and async verification handle Action Scheduler failures when starting or creating follow-up batches.
- Database upgrades verify the schema before recording the new version and preserve legacy conflict data until it has been copied successfully.
- Updated Chart.js to 4.6.3 and rebuilt the browser bundle. Updated PHPUnit to 13.5.4, PHPStan to 2.4.0, WP-CLI stubs to 3.0.0, and other compatible development dependencies.
- Added the PHP 8.3 Docker integration suite to GitHub Actions.

## 5.5.0 — 2026-11-11

- Dependencies: updated Chart.js to 4.6.1 and rebuilt the bundled chart asset.
- Tests: migrated PHPUnit configuration to the 13.4 schema and explicit dependency resolution; verified 4,528 PHP tests, 166 JavaScript tests and integration scenarios on PHP 8.3/8.4/8.5 with and without Redis.
- Development: updated WooCommerce stubs to 11.2.2, PHPStan to 2.3.5, PHPUnit to 13.4.6 and compatible transitive dependencies.

## 5.4.0 — 2026-10-25

- Security: strengthened product-action authorization, webhook stock handling, image fetching, archive storage and CSV exports.
- Changed: downloadable files retain their original URLs, including legacy API-transfer configurations; remote stores must be able to access the source URLs.
- Fixed: coupon deletion captures its code before removal, and WP-CLI runners register background callbacks.
- Tests: added local integration checks for real concurrent webhook deliveries, cross-process rate limiting, HTTP redirects and upgrade migration across PHP 8.3/8.4/8.5, with and without Redis.
- Build: clarified PHP 8.3+ runtime and PHP 8.5+ development requirements.

## 5.3.1 — 2026-10-23

- Fixed: updating a remote product that was deleted on the remote store (stale cached or stored ID, "Invalid ID") now forgets the stale ID, looks the product up again and updates what is there, or re-creates it on a full sync, instead of failing on every retry.
- Improved: a duplicate SKU on the remote store (detected by WooCommerce's error code, so it works whatever language the remote site uses) now produces a clear message that names the remote product holding the SKU, and the queue stops retrying it.
- Added: products blocked by a duplicate SKU are listed as a warning on the plugin dashboard and in the WordPress dashboard widget until they sync successfully.
- Changed: plugin pages no longer draw white boxes, borders and shadows around their sections; they use the plain WordPress look with side padding, like other plugins.

## 5.3.0 — 2026-10-23

- New: **Primary Site Wins** (Settings). When on, the main store is the source of truth: sync conflicts resolve themselves by overwriting the remote edit (closed as `auto_overwrite` after the sync succeeds), stock discrepancies are corrected from the main store (max 3 attempts per product and store per day), and Weekly Verification always auto-corrects. Existing unresolved conflicts are queued when the option is turned on. Removing remote products that no longer exist locally stays a separate Orphan Cleanup setting.
- Fixed: Orphan Cleanup aborts instead of flagging every remote product as an orphan (and auto-trashing them) when the local SKU list is empty or unreadable.
- Fixed: bracketed IPv6 link-local addresses (`[fe80::1]`) are now blocked by the store URL and cache-purge URL checks like `169.254.x.x`.
- Fixed: newly created and renamed remote categories/tags were written to a cache key nothing read, so every following product re-detected them as missing.
- Fixed: stock allocation no longer returns negative quantities for backorder (negative) stock, ignores negative reserves, and caps the extra reserve percentage at 100.
- Fixed: a sale price equal to the regular price after clamping is removed instead of kept as `0`.
- Fixed: the product "delete from stores" box can save "no store selected"; browsers send nothing when every checkbox is unticked.
- Fixed: attribute sync looks through every page of remote attributes instead of only the first 100, so large stores no longer get duplicates; an attribute named `0` no longer returns the whole value-mapping table.
- Fixed: the webhook log export now applies the status and SKU filters that the list shows, and keeps UTF-8 characters in the CSV.
- Fixed: sorting remote orders by the Order column; weekly-verification recipient lists with a trailing comma; a PHP warning for addresses with only a first or last name; price discrepancy messages are escaped; corrupt shipping-class cache entries are ignored.
- Fixed (admin): quotes are escaped in mapping tables, store switches ignore stale responses, failed webhook delete/detail requests show an error, Dead Letter Queue buttons re-enable after a failure, config export tolerates a missing checkbox.
- Fixed (webhooks): the CSV export could be split into extra cells by a crafted SKU/error message, defeating the formula-injection guard; failed deductions no longer block WooCommerce's retry; negative or non-numeric quantities never deduct stock; one failing line no longer aborts the rest of an order or crashes on a product deleted mid-request; log filters accept a literal `0`, a zero page size no longer errors, and an invalid retention setting can no longer wipe every log.
- Fixed (queue): deletions, restores and status changes are no longer swallowed by a pending regular sync of the same product; items for an inactive store are failed instead of synced; claiming an item is atomic so two workers cannot process it twice; an item that keeps crashing the worker is parked as failed after three resets instead of looping forever; a failed database read or an invalid batch size no longer causes a fatal error.
- Fixed (images): local attachments are only read from inside the uploads directory, remote image URLs must be http(s) and not a link-local address, and URLs without a path get a safe filename.
- Fixed (configuration): a redacted export now also hides the application password; importing validates everything before writing anything, restores each redacted credential separately, rejects malformed store entries, keeps unknown or wrongly typed values out of the settings (batch sizes, hours and retention are clamped like the Settings screen).
- Fixed (data safety): deleting a category no longer removes products whose remote deletion could not be queued, and "uncategorize" keeps a product's other categories; deletion-audit cleanup keeps rows it could not archive; sync-history cleanup/deletion no longer wipes everything for a zero or fractional age and only matches the exact store host.
- Fixed (orders and scheduling): remote order sync reports failed inserts/updates and survives malformed API entries, unchanged orders are no longer rewritten on every run, a date-only "to" filter includes that whole day, peak hours that cross midnight work and batch sizes are at least 1.
- Fixed (robustness): sync profile import rejects malformed files and sanitises names, product exclusion lists tolerate corrupt values, empty health-alert recipients fall back to the admin email, and corrupt order/health options no longer cause fatal errors.
- Tests: added coverage for most previously untested classes and the admin scripts; the suite now passes in random order.

## 5.2.0 — 2026-10-20

- Changed: unified actionable sync lists and read-only reports using native WordPress list tables, notices, cards, and the WordPress dialog.
- Changed: shared WordPress AJAX handling and one verification controller for Dashboard and Weekly Verification; removed duplicated scripts and presentation styles.
- Improved: translatable admin messages and consistent pagination that preserves active filters.
- Fixed: Orphan Cleanup processes selected products only from the corresponding store.
- Fixed: late cancellation responses no longer resume verification polling after leaving the page.
- Tests: expanded coverage for asynchronous verification, bulk-action failures, remote-data escaping, and release metadata consistency.
- Fixed: discrepancy queries prepare filters and pagination together and restrict sorting to known columns.
- Improved: documented necessary direct database calls at their use sites and made PHPCS and Plugin Check required CI checks.
- Fixed: distinct SKUs and store URLs no longer collide in cache keys; long URLs produce keys within WordPress's 172-character limit and store invalidation uses the same identity.
- Fixed: remote category/tag invalidation uses the WordPress Transients API for every configured store, including disabled stores and persistent object caches.
- Fixed: daily email summaries use the WordPress calendar day across timezone/DST changes and skip sending when statistics cannot be read.
- Fixed: global/store cache invalidation now rotates persistent WordPress option generations, works with Redis/Memcached transients, and preserves unrelated stores and other plugins' caches.
- Fixed: expired-transient maintenance escapes the exact plugin prefix, rechecks expiration atomically when deleting bounded pairs, and invalidates stale WordPress option-cache entries.
- Fixed: store saves and configuration imports report failed cache invalidation, support retrying identical saved settings, and show admin errors instead of success notices.
- Fixed: invalid cached product/category/tag/taxonomy values are treated as cache misses while valid empty arrays and negative-product markers retain their meaning.
- Fixed: daily summaries skip sending incomplete reports when the per-store statistics query fails.

## 5.0.0

- New: Orphan Cleanup's "Delete Selected" now shows live progress (X of Y products processed) in a persistent status banner that survives page reloads, instead of leaving a "Deleting…" button with no feedback for the minutes a large batch can take in the background
- Change: the Category Mapping, Attribute Mapping, and Conflicts settings tabs are now hidden until their matching feature toggle is turned on in Settings, so the tab bar doesn't show screens that don't apply to a store that never enabled them
- Fix: lowered the declared minimum PHP version from 8.4 to 8.3 — the codebase never actually used any PHP 8.4-only syntax (the two newest features in use, typed class constants and the `#[\Override]` attribute, both shipped in PHP 8.3), and the inflated requirement was blocking activation in PHP 8.3 environments, including the WordPress Plugin Check CI job
- Updated compatibility headers: `WC tested up to` 9.5 → 11.1, added a `Tested up to` header for WordPress core (7.1)
- Fix: added the `Requires Plugins: woocommerce` header (WordPress 6.5+'s native plugin-dependency declaration) — WordPress now refuses activation with a clear message when WooCommerce isn't active, instead of the plugin fataling the moment activation touches a WooCommerce class
- Chore: updated dev dependencies (PHPUnit, PHPStan, WooCommerce stubs, Mockery) to their latest compatible versions

## 4.2.2

- New: "Delete Selected" in Orphan Cleanup now runs as a background Action Scheduler job with status polling instead of blocking the AJAX request, so deleting 100+ orphan products no longer risks a PHP/webserver timeout

## 4.2.1

- Fix: a swapped-argument bug in the weekly verifier's auto-correction called the queue manager with the wrong parameter order, causing a fatal error on every discrepancy auto-correct; queue manager methods are now type-hinted so this class of bug is caught at the call site
- Improved: widened the dead-letter-queue admin notification cooldown from 1 hour to 1 day to stop email spam
- Improved: the Logs admin page now falls back to the most recent log file when today's hasn't been written yet (WooCommerce rotates log files daily)

## 4.2.0

- New: **Product Review Sync** — sync product reviews to child stores
- New: **Global Attribute/Term Sync** — sync global product attributes and terms to child stores

## 4.1.3

- Improved: removed dead code from the logger and hardened the queue manager, hooks, conflict detector, coupon sync, and stock update tracker

## 4.1.2

- Fix: plugin initialization now defers WooCommerce-dependent setup to `plugins_loaded`, since WordPress's active-plugins order doesn't guarantee WooCommerce loads before this plugin — prevents a fatal error on some installs
- Improved: hardened queue locking and handling of sensitive settings

## 4.1.1

- Fix: dashboard statistics calculation and hardened the cache-purge request

## 4.1.0

- New: **Category Mapping** admin screen — map local categories/tags to different names per remote store (WooCommerce > Settings > Multi-Store Sync > Category Mapping)
- New: **Attribute Mapping** admin screen — map local attribute names and values to different names per remote store (WooCommerce > Settings > Multi-Store Sync > Attribute Mapping)
- Fix: category/attribute mapping's store selector failed to load existing mappings (request data was read from the wrong PHP superglobal)
- Improved: removed dead code paths and duplicated logic across the sync engine, pricing rules, and mapping modules

## 4.0.0

- New: **Custom Field / ACF Mapper** — sync custom post meta and Advanced Custom Fields (including repeater fields) to child stores with per-field local-to-remote mapping
- New: **Remote Orders** — pull orders from child stores back to the main store on a schedule and browse them (items, customer, billing, shipping) in a dedicated read-only viewer under WooCommerce > Remote Orders
- Change: plugin admin UI moved from its own top-level menu into **WooCommerce > Settings > Multi-Store Sync**
- Change: project renamed to **Multi-Store Sync for WooCommerce**, repository moved to [Open-WP-Club/multi-store-sync-for-woocommerce](https://github.com/Open-WP-Club/multi-store-sync-for-woocommerce)

## 3.8.0

- Fix: several sync-accuracy issues where fields other than the configured match key (SKU/slug) could silently drift out of sync between stores
- Fix: name/slug drift handling during product matching
- Improved matching logic for more reliable product sync

## 3.7.5

- Security: SSRF guard on outbound requests to remote stores
- Security: consumer key is now hidden/masked instead of shown in plain text
- Reliability: advisory lock around the circuit breaker to prevent race conditions, plus additional warnings
- Performance: batched remote-prefetch cache added to the weekly verifier
- Coupon and shipping class sync are now deferred to reduce impact on the main sync flow

## 3.7.1

- Fix: CSV export sanitization
- Security: added regression tests for security-sensitive code paths
- Security: `ORDER BY` values are now allow-listed to prevent SQL injection via sort parameters
- Change: switched default authentication method
- Fix: settings cache is now cleared for the specific store being updated instead of globally

## 3.7.0

- New: email notifications UI with a daily rate limit (later tightened to 12 hours in 3.7.1)
- New: force-sync AJAX handler with test coverage

## 3.6.5

- New: circuit breaker for remote store requests to avoid hammering a store that's down
- New: verbose per-item output during queue processing
- Fix: `completed_at` timestamp is now recorded when a queue item is marked as failed

## 3.6.2

- Fix: weekly verification now uses async batched processing instead of a single synchronous request — prevents Action Scheduler timeouts on large catalogs
- Fix: slug collision detection for categories and tags — parallel sync workers no longer create duplicate terms; duplicates are auto-deleted and the real existing term is used instead
- New: Force Full Sync by Category — queue all published products in a category from the Logs page

For older versions, see the [Git history](https://github.com/Open-WP-Club/multi-store-sync-for-woocommerce/commits/master).

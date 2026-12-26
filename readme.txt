=== Horamic Connector ===
Contributors: derfex, horamic
Tags: analytics, statistics, seo, ai, privacy
Requires at least: 6.2
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 0.4.2
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Sends privacy-friendly page statistics from your site to your Horamic project.

== Description ==

Horamic Connector counts page views per URL and day, grouped by traffic source (search, direct, social, referral, internal and AI assistants such as ChatGPT or Perplexity), and sends these counters to your Horamic project. It also counts how visitors move between the pages of your site and how engaged they are on each page, so Horamic can show which pages perform.

The plugin connects to Horamic. Horamic never connects to your site.

**Privacy by default**

* No cookies, no IP addresses, no user IDs, no fingerprinting. The scripts on your pages store nothing on the visitor's device: no cookies, no local or session storage, no IndexedDB.
* Only counters are stored and sent, never single visits: counters per page and day, and counters per hour of the day for the whole site (see below). Besides the counters, the plugin sends a few facts about the site itself, such as its URL and the WordPress version (full list under External services).
* Navigation: only daily counters per pair of pages of your site (from page, to page). There is no way to follow a single visitor.
* Engagement: only daily counters per page (engaged views, active seconds, scroll depth). Nothing is stored per visitor.
* Hour of day: counters per hour for the whole website and traffic source, to show when visitors come. No time per visit is stored, and no hour per page.
* Sources in detail: only the name of the search engine or social network, the host of the referring website and the campaign name (utm_campaign), as daily counters per page. Never the full referrer address, and campaigns that look like an e-mail address or an ID (customer numbers, hashes, UUIDs) are dropped.
* Logged-in editors, bots, feeds, previews and search result pages are not counted.
* AI bots: fetches by known AI bots (GPTBot, ChatGPT-User, ClaudeBot, PerplexityBot and others from a fixed list) are counted per page, day and bot, with the status class (redirect, missing page, server error). Only the bot's name from the list, the page URL and daily counters are stored: no IP address, and the user agent is not stored. Bots never count as visitors. Can be switched off.
* Browser reports from other websites are ignored. With a persistent object cache (Redis, Memcached), a flood from one visitor is cut off: for that a salted hash of the IP address is kept in the server memory for 10 minutes. It is never written to the database and never sent.
* Visitors who send a Do Not Track or Global Privacy Control signal are not counted (can be switched off).

**Navigation and engagement**

* Navigation uses the page the visitor came from (the referrer of the request). A link from page A to page B adds one to the counter "A to B" for that day. Visitors whose browser sends no referrer are not part of it.
* Engagement uses a tiny inline script on each page that measures active time (page visible and the visitor is doing something) and scroll depth and reports once when the visitor leaves. A view is engaged after 10 active seconds or after scrolling halfway. The script also runs with the server counting method, because the server cannot see what happens in the browser.
* Sources in detail tells apart Google from Bing, LinkedIn from Facebook, and shows which websites and campaigns send visitors. It can be switched off separately.
* Navigation and engagement can be switched off in Settings > Horamic > Statistics. The page cache is cleared when you change the engagement setting, if the cache plugin is known.

**Page caches**

A page served from a full-page cache never reaches PHP, so the server cannot count it. For such sites the plugin can count in the browser instead: a tiny inline script on each page reports the view to your own site (`admin-ajax.php`, a POST that is never cached). Nothing is sent to third parties and the same privacy rules apply.

* Settings > Horamic > Counting method: "Automatic" (default) uses the browser method when a page cache plugin is detected, "Server (PHP)" and "Browser" force one of the two. Only one method is active at a time, so nothing is counted twice.
* If your host or CDN caches whole pages without a plugin (for example an nginx cache or Cloudflare page cache), choose "Browser" by hand.
* With the browser method, visitors who block JavaScript are not counted. The page cache is cleared when you change the method, if the cache plugin is known (WP Rocket, WP Super Cache, W3 Total Cache, LiteSpeed Cache, Kinsta). Otherwise clear it yourself.
* AI bots are always counted on the server, also with the browser method, because bots run no JavaScript. Pages a page cache answers never reach WordPress, so fetches of those pages are not counted; the plugin tells Horamic whether a page cache, Kinsta or Cloudflare sits in front of the site, so Horamic can show the bot counts as lower bounds. A robots.txt file on disk is served by the web server and is not counted either; the robots.txt that WordPress generates is.
* Site Health shows which method is active and warns when browser counts are rejected, which usually means a cache still serves old pages.

== External services ==

This plugin sends data to the Horamic service you connect it to (default: https://app.horamic.com), only after you enter an API key.

Data sent: the site URL, WordPress/PHP/plugin versions, language, whether search engines are discouraged in Settings > Reading, detected SEO and cache plugin, the counting method (server or browser), and per page URL and day the number of views by traffic source, per day the number of visits from one page of your site to another, per page URL and day the number of engaged views, the active seconds and the scroll depth counters, and per hour of the day (UTC) the number of views by traffic source, the time zone of your site, and per page URL and day how many views came from which search engine, social network, referring website (host only) and campaign (utm_campaign), per page URL, day and AI bot the number of fetches and how many of them were redirects, missing pages and server errors, and whether a page cache, Kinsta or Cloudflare sits in front of the site. No personal data of visitors is sent.

Sent when: you click "Test connection" or "Sync now", and once per hour by WP-Cron. The site facts are also sent by WP-Cron, at most once a day, when they changed (for example after an update) or were last sent more than a week ago.

The service is provided by Horamic. Terms of service: https://horamic.com/leistungsbeschreibung/ Privacy policy: https://horamic.com/datenschutz-app/

== Installation ==

1. Upload the `horamic-connector` folder to `/wp-content/plugins/` and activate it.
2. Go to Settings > Horamic and enter the API key from your Horamic project (Configuration).
3. Click "Test connection".

Recommended: define the key in wp-config.php instead, so it is not stored in the database (and in its backups): `define( 'HORAMIC_API_KEY', 'hmc_live_...' );`

== Changelog ==

= 0.4.2 =
* Security: the request path of AI bot fetches only keeps characters allowed in a URL path (RFC 3986); any other character drops the fetch. All request values pass through WordPress sanitizing functions.
* Readme: describes exactly which counters and site facts are stored and sent.

= 0.4.1 =
* Database queries pass table and column names as identifiers (`%i`) to `$wpdb->prepare()`. Requires WordPress 6.2 or later.
* Tested with WordPress 7.2.
* Readme: contributors, tags and links to Horamic's terms of service and privacy policy.

= 0.4.0 =
* New: fetches by known AI bots are counted per page, day and bot, with redirects (3xx), missing pages (4xx) and server errors (5xx), and sent to Horamic (feed `/bots`). Missing pages, redirects and the robots.txt generated by WordPress are counted too; admin, AJAX, cron, REST, XML-RPC, feeds, sitemaps and image, CSS, JavaScript and font files are not.
* New setting Statistics > AI bots (on by default). Off when page views are not counted at all.
* At most 5,000 new bot rows per day, so a flood of made-up addresses cannot fill the table; known rows keep counting.
* The handshake reports whether a page cache, Kinsta or Cloudflare sits in front of the site (`cache`) and whether AI bots are counted (`bots`).
* The handshake is sent by WP-Cron, at most once a day, when the site facts changed or are older than a week, so new fields reach Horamic without a click.
* Every AI bot of the list is excluded from the visitor counts, also those the bot pattern did not catch before.
* The privacy policy text mentions the AI bot counters.
* New table `horamic_bots_daily` (database version 7).

= 0.3.0 =
* Fix: browser counts of pages with non-ASCII permalinks (umlauts, e.g. /gr%c3%bc%c3%9fe/) were rejected and lost.
* Security: browser reports sent from other websites are ignored; with a persistent object cache, floods from one visitor are limited (filter `horamic_beacon_rate_limit`, 0 switches it off).
* Security: the browser tokens use their own key instead of the login salt. Cached pages are rebuilt once after the update.
* Security: rejected browser counts no longer write to the database on every request and no longer touch the sync state.
* Security: the Horamic URL can only be changed in wp-config.php (HORAMIC_ENDPOINT); plain HTTP only while the site itself is in development.
* utm_source=chatgpt.com (and other assistants) only counts as AI traffic when there is no referrer. A link from another site stays that site's traffic.
* Campaign names that look like an ID (customer number, hash, UUID) are dropped.
* Counters that could not be sent (no key, key rejected) are deleted after 90 days.
* Multisite: every site syncs and cleans up, uninstall removes the data of every site.
* Suggested text for the privacy policy (Settings > Privacy).

= 0.2.0 =
* Page paths removed. The plugin no longer stores anything on the visitor's device: no session storage, no cookies.
* The settings option "Page paths", the page path counters and the sending of page paths are gone. The local table of page paths is deleted on update.
* Navigation between pages (from the referrer of the request) is unchanged.
* The page cache is cleared once after the update, so cached pages get the current scripts.

= 0.1.0 =
* First version: page view counting by source, hourly sync, settings page, Site Health check.
* Browser counting method for sites behind a full-page cache.
* Navigation between pages (daily counters per pair of pages).
* Page paths: daily counters per path of up to 8 pages, kept in the visitor's browser tab (switch-off available).
* Engagement per page (engaged views, active time, scroll depth), measured in the browser.
* Sources in detail: search engine, social network, referring website and campaign per page and day.
* Hour of day: views per hour and traffic source for the whole site.
* The page cache is cleared once after an update that changes the scripts, so cached pages get the current ones.

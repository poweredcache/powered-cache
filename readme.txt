=== Powered Cache – Caching and Optimization for WordPress – Easily Improve PageSpeed & Web Vitals Score ===
Contributors:  poweredcache, wphandle, skopco, m_uysl
Tags: cache, web vitals, performance, page speed, optimize
Requires at least:  6.5
Tested up to:  7.2
Stable tag:  4.1.1
License: GPLv2 (or later)
License URI: http://www.gnu.org/licenses/gpl-2.0.html
Donate link: https://poweredcache.com/donate/
Requires PHP: 7.4

Powered Cache is the most powerful caching and performance suite for WordPress. Easily Improve PageSpeed & Web Vitals Score.

== Description ==

Powered Cache is your comprehensive solution for enhancing WordPress site performance, ensuring a swift and seamless user experience.

The Free version provides essential tools to boost your site's speed while the [Premium version](https://poweredcache.com) unlocks a suite of advanced optimization features.

= Features ⚡️ =

__Simple and easily configurable__: Import and export settings effortlessly.

__Page Caching__: Accelerate page loads, trusted by top-tier websites.

__Object Caching__: Speed up dynamic pageviews. It supports Redis, Memcached, Memcache, and APCu.

__Page Cache Rule Management__: Need advanced caching configurations? Got it covered under advanced options. [Details](https://poweredcache.com/docs/advanced-cache-rules/)

__File Optimization__: Easily minify and combine CSS, JS files. Eliminate render-blocking resource problems easily. [And more](https://poweredcache.com/docs-category/file-optimization/)

__Database Optimization__: Keep redundant data away from your database.

__Media Optimization__: Enable Lazy Load, replace YouTube videos with thumbnails, control WordPress embeds, remove emoji scripts.

__Combine Google Fonts__: Combine Google Fonts URLs into a single URL and optimize the font loading.

__Rewrite Support__: Automatic .htaccess configuration for the ideal setup. The cached file can be served without executing PHP at all.

__Mobile Support__: Separate cache file for mobile, in case want to use the separate theme for the mobile.

__Logged-in User Cache__: If you have user-specific content or running a membership site, it creates cached results for the logged-in users.

__CDN Integration__: Integrate your website with CDN; you just need to enter CNAME(s) and corresponding zones.

__Cache Preloading__: Creating cached pages in advance. This feature will keep caching layer warm.

__Prefetched DNS__: Resolve domain names before resources get requested. Reduce DNS lookup time.

__Gzip Support__: Compress caching files with gzip.

__Built-in Extensions__: Cloudflare, Heartbeat

__Multisite Support__: You can activate network-wide or site basis. It's compatible with domain mapping.

__Smart Cache Purging__: Only purge the cache that is affected by the content changes.

__Compatible__: Tested and compatible with popular plugins.

__Battle Tested__: Trusted by enterprise-grade websites.


= Built-in Extensions =
Built-in extensions (aka add-ons) shipped with Powered Cache to provide more functionality.

__Cloudflare__: Cloudflare compatibility and functionalities ***Free***
__Heartbeat__: Manage the frequency of the WordPress Heartbeat API. ***Free***
__Varnish__: Varnish cache purging ***Premium only***
__Google Tracking__: Powered Cache will host Google scripts on your server to help satisfy the PageSpeed recommendation. ***Premium only***
__Facebook Tracking__: Powered Cache will host Facebook scripts on your server to help satisfy the PageSpeed recommendation. ***Premium only***

= Premium Features =
Explore the powerful capabilities offered by Powered Cache Premium:

- __Critical CSS & Load CSS Asynchronously:__ Accelerate your page load times by prioritizing essential styles.
- __Remove Unused CSS:__ Smartly scans your website to identify and eliminate unused CSS rules, optimizing performance.
- __Automatic Image Dimension Assignment:__ Adds missing dimensions to images to improve layout stability and speed.
- __Instant Navigation:__ Starts loading a page when visitors hover over or touch its link, so it opens almost instantly.
- __Image Optimizer:__ On the fly image compression, including AVIF/WebP format conversion, to enhance load speed.
- __Sitemap Preloading:__ Automatically visits URLs listed in your sitemap to pre-generate cache, ensuring faster load times for your visitors.
- __Scheduled Database Cleanups:__ Automates database optimization tasks to maintain peak performance.
- __Varnish Extension:__ Enhance your site's caching capabilities with Varnish support.
- __Google & Facebook Tracking Extensions:__ Host external tracking scripts locally, with automatic updates when the external resource changes.
- __WP-CLI Support:__ Command-line options available to streamline your workflow.
- __Top-Notch Premium Support:__ Get high-quality support for any issues you might encounter.
- __Ad-Free Plugin Interface:__ Enjoy an uncluttered, ad-free plugin admin page.

By upgrading to Powered Cache Premium you also get access to one-on-one help from our knowledgeable support team and our extensive documentation site.

**[Learn more about Powered Cache Premium](https://poweredcache.com/)**

= Contributing & Bug Report =
Bug reports and pull requests are welcome on [Github](https://github.com/poweredcache/powered-cache). Some of our features are premium only, please consider before sending PR.

= Documentation =

__Documentation site__: [https://poweredcache.com/docs/](https://poweredcache.com/docs/)

__Developer Docs__: [https://poweredcache.github.io/docs/](https://poweredcache.github.io/docs/)  (***Hook reference***)


== Installation ==

= From within WordPress =
1. Visit 'Plugins > Add New'
2. Search for 'Powered Cache'
3. Activate Powered Cache from your Plugins page.
4. That's all.

= Manually =
1. Upload the `powered-cache` folder to the `/wp-content/plugins/` directory
2. Activate the Powered Cache plugin through the 'Plugins' menu in WordPress
3. That's all.

== Frequently Asked Questions ==

= How do I know my site is being cached? =
The easiest way is to make sure your site is being cached. Open your site in incognito mode of your browser and right-click on the page. If you see `<!-- Cache served by Powered Cache -->` information that means you are getting a cached result.

= Is it compatible with multisite? =
Yes, it's 100% compatible with multisite. You can activate it on the network-wide or per-site basis.

= Is it compatible with domain mapping? =
Yes, it's compatible with Mercator and native domain mapping feature with WordPress core.

= What is the built-in extension? =
We designed Powered Cache is a complete optimization solution for WordPress. However, we believe that your system should be tailored to your needs without the added weight of unwanted functionality. We strive to perfect this balance with our built-in extensions.

= What about mobile caching? =
We support mobile devices and user agents, if your template is not responsive you can use mobile caching with a separate file. It all works.

= How to get premium version of plugin? =
You can buy from [poweredcache.com](https://poweredcache.com/)

= Is it compatible with Cloudflare? =
Yes, you just need to enable Cloudflare extension. [Learn More](https://poweredcache.com/docs/cloudflare-integration/)

= Is it compatible with Jetpack? =
Yes, we don't get any problems with Jetpack.

= Is it compatible with WPML? =
Yes, it's compatible with [WPML](https://wpml.org/).


= Is it compatible with ecommerce plugins? =
Yes, you can use with WooCommerce, Easy Digital Downloads and BigCommerce. If you are using any other eCommerce plugin, just make sure dynamic pages are excluded from the cache.

= How can I disable caching for a particular page? =
You can disable caching from the meta box in the post editing page or enter pages in the "Never cache the following pages" under the "Advanced Options" section.

= Can I export/import settings? =
Yes, you can find export/import options in the "Misc" sections of the settings page.

= Does it cache API requests? =
Yes, it caches GET requests on API. If you have query parameters on the request, you will need to allow query parameter in the"Cache query strings" under the "Advanced Options" section.

= Is it compatible with PHP 8+ =
Yes, it’s compatible with PHP 8+


== Screenshots ==
1. Cache Configuration
2. Advanced Options
3. File Optimization
4. Media Optimization
5. CDN Integration
6. Preload Options
7. Database Optimization
8. Integrations
9. Optimization Advisor
10. Tools


== Changelog ==

= 4.1.1 (December 23, 2026) =
- [Security] Fixed private responses being served from the page cache to other visitors. This affected Logged-in User Cache, authenticated REST API requests, and WooCommerce guest carts loaded through the REST API. Props [@kta1kri](https://github.com/kta1kri)
- [Fixed] The homepage is now served from the page cache when permalinks don't end with a slash. Props [@dusta](https://github.com/dusta)
- [Fixed] Response headers are now cached separately for each version of a page, such as Vary Cookies, mobile, and logged-in user copies. Props [@dusta](https://github.com/dusta)
- [Changed] Logged-in User Cache keeps a separate copy for each login session instead of each username.
- [Changed] REST API responses are no longer cached for logged-in users or when they are marked as private. Public REST API responses are still cached.
- [Improved] The page cache is purged once when updating to this version.

= 4.1 (December 04, 2026) =
- [Added] Choose when full-cache preload runs. Start it automatically after a full purge, trigger it on demand, or schedule it daily in the site's timezone.
- [Improved] Full-cache preload saves URLs in small batches, rebuilds missing work automatically, and retries temporary request failures with a delay.
- [Improved] Full preloads warm the homepage before bulk discovery when no full-list filter is active, and automatic runs prioritize recently published content.
- [Improved] Full preloads verify cache creation and slow down after late responses or temporary HTTP failures.
- [Added] The Preload settings explain in plain language what preloading is doing, how far a full preload has got against an estimate of its pages, how many pages are ready for visitors, why some pages were not preloaded with recent example URLs, and when the next full preload runs. It also shows a full preload that is about to start, one that was stopped, and a cache that was cleared after the last full preload.
- [Added] Preload all pages now checks every page again, including pages skipped earlier, without clearing the cache.
- [Added] Stop preload in the Preload status panel ends a running or queued full preload. Pages already preloaded stay cached.
- [Added] Preload Speed setting with Gentle, Balanced, Fast, and Custom options. Existing sites keep their 4.0 pace: the default 2-second interval becomes Gentle, and other intervals carry over as a custom speed.
- [Added] Link Prefetching is now Instant Navigation, with a Premium choice between prefetching and prerendering pages.
- [Improved] Full preload prioritizes enabled sitemap sources and processes public posts and archives in bounded pages. Existing preload limit filters continue to apply.
- [Improved] Activation and upgrading to 4.1 install the incremental preload table. Existing queue entries are preserved when the schema changes.
- [Improved] Preload jobs run at a lower Action Scheduler priority. Incremental preloads group URLs into small batches, and pending single-URL jobs remain compatible after updating.
- [Improved] The admin-bar Preload Cache command works with automatic cache warming disabled and preserves the selected WPML language.
- [Fixed] Automatic full-cache preload starts after cache files are removed, including when a purge runs in the background.
- [Fixed] Full preloads warm multiple pages per action at the selected speed and yield to other due jobs. Expiry sweeps leave existing preload work time to finish.
- [Fixed] Upgrading clears pending legacy preload jobs and starts a new full run when automatic full preload is enabled.
- [Fixed] Preloading uses current settings and skips excluded URLs and WooCommerce cart, checkout, and account pages.
- [Fixed] Trash and permanent deletion clear the affected page cache and drop the removed content URLs from incremental preload.
- [Improved] Preloading continues right away instead of waiting for the next scheduler run, so full preloads finish much faster.
- [Improved] Preload records why a page was not warmed: it cannot be cached, redirects, was not found, or failed. Full preloads skip redirects, missing pages, and uncacheable pages for a week.
- [Improved] Preload all pages now and WP-CLI cover every public post and non-empty archive. Automatic, scheduled, and admin-bar full preloads keep the 4.0 limits of 1,000 posts and 100 terms per taxonomy, and the preload limit filters still apply.
- [Fixed] Automatic, scheduled, and admin-bar full preloads pick the 1,000 newest posts and, per taxonomy, the 100 archives with the most posts. They used to pick the oldest posts and the least used archives, including empty ones.
- [Improved] Preload requests only HTML pages and skips feeds, REST API, and XML URLs.
- [Fixed] Preload no longer requests post types and taxonomies that have no front-end pages, which returned 404 errors.
- [Fixed] WPML sites preload translated URLs beyond the first 1,000 posts and 100 terms.
- [Fixed] The Powered Cache meta box only appears on post types with front-end pages.
- [Fixed] Upgrading keeps pending 4.0 preload jobs until the preload URL table is installed.
- [Changed] `populate_preload_queue_urls` receives the complete homepage, post, and archive list once per full preload, as in 4.0. The new `powered_cache_full_preload_urls` filter receives each discovered batch with the selected language.
- [Changed] Preload requests wait for the response to confirm the page was cached. The `powered_cache_preload_url_request_args` filter still applies, but requests always wait for a response with a timeout of at least one second.
- Tested with WP 7.2

= 4.0.3 (November 06, 2026) =
- [Fixed] Added a language URL fallback for WPML home and archive cache purges when full URL resolution leaves the URL unchanged.
- [Fixed] Restored translated home pages in WPML preload queues while preserving translated post and taxonomy slugs.
- [Fixed] Purged the saved post's language home, archives, and posts page after block editor saves affected by WPML's editor language detection.
- [Fixed] Prevented duplicate WPML query filters when generating cache configuration files.

= 4.0.2 (November 03, 2026) =
- [Fixed] Prevented a PHP warning when CDN URL rewriting receives an empty optimized asset path.
- [Fixed] WPML post updates now also purge the home page and related archives in the post's language.
- [Fixed] Saving or publishing a WPML translation now purges other published translations so hreflang links and language switchers stay current.
- [Fixed] Root-relative font preload URLs no longer include language or WordPress installation directory prefixes.
- [Fixed] WPML cache preloading now resolves translated post and taxonomy slugs instead of only changing the language prefix.

= 4.0.1 (October 20, 2026) =
- [Improved] Made one-time database cleanup clearer with a dedicated save-and-run action in Database settings.
- [Improved] Saved integration credentials now show a clear saved state without returning their contents to the browser.
- [Fixed] Prevented ordinary post updates on multisite installations from triggering a full site purge and preload queue rebuild.
- [Fixed] Prevented Action Scheduler function conflicts when another plugin loads its bundled copy first.

= 4.0 (October 17, 2026) =
- [Added] A redesigned React-based settings experience with dedicated sections, direct links, contextual documentation, and accessible controls.
- [Added] Site-aware recommended defaults and an Optimization Advisor that adapts guidance to the active hosting environment, plugins, and site configuration.
- [Added] Action Scheduler as the foundation for reliable cache purging, preloading, database cleanup, and CSS optimization jobs.
- [Added] Environment and plugin compatibility safeguards with support for remotely refreshed rule definitions.
- [Added] Improved CDN zone management for assigning different hostnames to specific asset types.
- [Added] Sucuri cache integration and expanded external cache compatibility guidance.
- [Added] Wildcard (`*`) support in exclusion rules, including Never Cache URLs, file optimization, lazy load, and CDN exclusions. Re-save settings once after upgrading so existing page cache rules use the new matching.
- [Added] Manual database cleanup from the Tools section.
- [Added] A "Fix configuration" action in admin notices, the settings check, and Tools that rewrites `WP_CACHE`, `advanced-cache.php`, and `object-cache.php` from the saved settings, for example after another cache plugin was removed.
- [Added] An admin notice when Powered Cache Premium is older than 4.0.
- [Improved] Upgrades from 3.x now preserve existing settings while migrating data and removing retired background-processing jobs.
- [Improved] Lazy loading now handles dynamically inserted content and background images more reliably.
- [Improved] Local Google Fonts caching with safer requests, temporary failure caching, and broader stylesheet URL support.
- [Improved] Object cache choices are limited to drivers supported by the current PHP environment.
- [Improved] Sensitive settings, imports, REST updates, and administrative actions are handled more securely.
- [Fixed] Compatibility notices no longer report inactive parent settings or empty CDN zone placeholders as problems.
- [Fixed] Malformed cache exclusion lines no longer disable otherwise valid cookie, user-agent, or URL rules. Lines that are not valid regular expressions are matched as plain text.
- [Fixed] Exclusion rules copied from URLs, such as `app.js?ver=2`, now match their exact text.
- [Fixed] Database table optimization on MySQL 8. Optimization is now limited to WordPress tables.
- [Fixed] Rejected user agents in `.htaccess` rules now match anywhere in the user agent, consistent with nginx and the page cache drop-in.
- [Fixed] Confirmation and error messages for cache purge, reset, import, and other tools are shown again on the settings page.
- [Changed] The minimum supported WordPress version is now 6.5.
- [Read the Powered Cache 4.0 announcement](https://poweredcache.com/blog/powered-cache-4-0/)

= 3.7.3 (April 22, 2026) =
- [Fixed] Regex warnings in page cache drop-in.
- [Fixed] PHP 8.2 warning when the site URL is unavailable in local or mocked environments.
- [Improved] PHPUnit coverage for CDN rewriting and LazyLoad HTML transformations.
- Tested with WP 7.0

= 3.7.2 (February 02, 2026) =
- [Fixed] Elementor ajax conflict with background processing.
- [Updated] Dependencies.

= 3.7.1 (December 17, 2025) =
- [Updated] Dependencies.
- Strictly validate DB_NAME before applying object cache prefixing, preventing errors when wp-config.php is not loaded.

= 3.7 (November 19, 2025) =
- [Improved] Cache purge dismissing - via ajaxified.
- [Improved] Delayed JS dependency chain resolution for better performance and reliability.
- [Improved] Delayed JS execution now supports DOMContentLoaded.
- [Updated] Defer.js to 3.9.0
- [Updated] Redis drop-in for object cahce.
- [Updated] Dependencies.
- [Fixed] Missing i18n text-domains for some strings.
- Tested with WP 6.9

= 3.6.3 (July 23, 2025) =
- [Improved] Removed the `loading` attribute from the first *n* elements for better compatibility and performance. [#157](https://github.com/poweredcache/powered-cache/issues/157)
- [Fixed] Resolved a missing host key warning. [#158](https://github.com/poweredcache/powered-cache/issues/158)
- [Updated] Updated dependency packages to their latest versions.

= 3.6.2 (June 14, 2025) =
- [Fixed] Redis flush_group call. [#156](https://github.com/poweredcache/powered-cache/issues/156)

= 3.6.1 (May 30, 2025) =
- [Removed] Logging from page cache drop-in.

= 3.6 (May 28, 2025) =
- [Added] Cache exclusions based on specific referrers.
- [Added] Dev mode to disable caching and optimizations during development.
- [Fixed] Table names are now validated before running optimize queries.
- [Improved] Preloader performance: Now dispatched on shutdown and throttled to avoid high CPU usage.
- [Updated] Redis object-cache drop-in.
- [Updated] Memcache object-cache drop-in.
- [Updated] APCu object-cache drop-in.
- [Changed] Minimum required PHP version bumped to 7.4.
- [Updated] Dependency packages.

= 3.5.4 (April 14, 2025) =
- Dependency updates.
- Tested with WP 6.8

= 3.5.3 (October 29, 2024) =
- [Added] AMP compatibility for delay js.
- [Added] `powered_cache_cache_dir_htaccess_file_content` filter to modify the cache directory .htaccess content.
- [Updated] Cache key for logged-in user cache. (Advised to purge cache if you are using logged-in user cache).
- [Improved] Cookie control for cache skipping.
- Tested with Upcoming WP 6.7
- Various dependency updates.

= 3.5.2 (October 01, 2024) =
- [Added] Clear Cache for Me compatibility.
- [Updated] Minifier libraries.
- Various dependency updates.

= 3.5.1 (August 14, 2024) =
- [Added] Logging for CF cache purge.
- [Improved] CF cache purge.
- Dependency updates.

= 3.5 (July 16, 2024) =
- [Added] Image Optimizer purge feature.
- Dependency updates.
- Tested with WP 6.6

= 3.4.5 (May 14, 2024) =
- [Improved] HTML minification without dom optimization.
- [Fixed] Resolved PHP warnings caused by accessing superglobals.
- Dependency updates.

= 3.4.4 (April 29, 2024) =
- [Fixed] Resolved an issue with comment cache not purging correctly.
- [Added] Support for purging paginated comments.

= 3.4.3 (April 22, 2024) =
- [Fixed] Cloudflare cache purge issue.
- [Updated] Background job processing.
- Dependency updates.

= 3.4.2 (February 20, 2024) =
- [Added] Term cache clearing upon term changes.
- [Added] Compatibility with ShortPixel Adaptive Images when delay JS is enabled.
- [Added] Date archive cache clearing upon post updates.
- [Improved] Term archive purging upon post updates.

= 3.4.1 (February 13, 2024) =
- [Fix] YouTube video positioning when iframe is replaced with thumbnail.

= 3.4 (February 07, 2024) =
- [Added] Lazyload - Replace YouTube videos with thumbnails.
- [Added] Introduced an option to exclude specific images and iframes from being lazy-loaded.
- [Added] Add warning message for memcached-based object cache backends if alloptions size is too large.
- [Added] Preloader request interval setting to control the preloader request rate.
- [Added] Preloader feedback message to understand the preloader status.
- [Added] Preloader cache footprint to understand a page generated by the preloader.
- [Added] A secondary button for cache clearance upon settings update. Props [@emreerkan](https://github.com/emreerkan)
- [Added] New option to control delay js timeout.
- [Improvement] Performance improvements for Delayed JS execution, introducing a more sophisticated dependency resolution mechanism to prevent possible JS errors.
- [Improvement] Page cache purging strategy.
- [Improvement] Preloader performance improvement and avoid unnecessary requests.
- [Security] Cloudflare extension security improvements. (Encrypted API Key/Token)
- [Security] Added verification of Cloudflare IP to accurately update `REMOTE_ADDR` when behind Cloudflare proxy.
- [Fix] CDN dropdrop width.
- [Fix] Lazyload compatibility fix with core image blocks lightbox feature.
- [Fix] Do not delay interactivity and image block scripts.
- Dependency updates.

= 3.3.3 (January 02, 2024) =
- [Fix] Typos. Props [@szepeviktor](https://github.com/szepeviktor).
- [Added] WebP option as preferred image format.
- [Added] Windows specific warning for File Optimizer rewrite.

= 3.3.2 (December 03, 2023) =
- [Fix] Improved comment cookie handling to prevent serving cached pages to users with a comment cookie. Props [@jumbo](https://profiles.wordpress.org/jumbo/).
- [Fix] Ensured empty lines in wp-config.php are not removed upon WP_CACHE definition. Props [@jumbo](https://profiles.wordpress.org/jumbo/).
- [Fix] CDN integration now skipped for Block Editor requests. Props [@jumbo](https://profiles.wordpress.org/jumbo/).
- [Improvement] Added support for custom wp-content structure in File Optimizer.
- [Improvement] Added File Optimizer rewrite rules for Nginx.
- [Misc] Dependency updates.

= 3.3.1 (November 01, 2023) =
- [Fix] Save file optimizer rewrite setting.

= 3.3 (November 01, 2023) =
- [Fix] Fix partially supported deprecated callable for PHP 8.2
- [Added] Add WPS Hide Login compat.
- [Added] Rewrite support for File Optimizer.
- [Added] DOM Optimization option for HTML Minification.
- Dependency updates.
- Tested with WP 6.4

= 3.2.1 (September 05, 2023) =
- [Fix] Dynamic property deprecations for PHP 8.2
- [Fix] Deprecated variable format for PHP 8.2
- [Added] Pass $css_url with `powered_cache_fo_css_do_concat` filter.

= 3.2 (August 31, 2023) =
- [Refactored] Improved JS optimization and execution options for better performance.
- [Updated] Enhanced Delay JS feature and removed the default timeout.
- [Added] Introduced post-level controls for delay and defer JS options.
- [Added] New feature to automatically add missing image dimensions.
- [Added] Added a link prefetching option to improve user experience.
- [Added] Compatibility with Bricks Builder introduced.
- [Added] New global admin notice to prompt cache purging upon plugin activation or deactivation.
- [Fix] File optimizer no longer runs in Customizer preview; now compatible with Colibri Page Builder.
- [Fix] Ensure conditional tags on the page for page cache drop-in.
- [Fix] Disabled DOM parser optimization for HTML minification.
- [Fix] Resolved a glitch in the Diagnostic modal.
- [Fix] Fixed DOM violations on the Settings page.

= 3.1.1 (August 1, 2023) =
- Added some clarifications about AVIF support

= 3.1 (July 20, 2023) =
- Moved the image optimizer from beta to the stable release. [Learn More] (https://poweredcache.com/features/image-optimizer/)
- New Feature: Introduced the ability to bypass the first nth images with lazy load.
- General enhancements made to the Lazy Load feature.
- Resolved: Deprecated jQuery functions.
- Updated: Minify package.
- Updated: Background processing package.
- Tested with WP 6.3.

= 3.0.5 (May 30, 2023) =
- Fix: PhastPress cache purge callback
- Fix: Memcached drop-in `set_multiple` warning
- ensure html tag exists before running HTML minifier

= 3.0.4 (May 25, 2023) =
- DelayedJS bugfix
- Added new compatibility with PhastPress

= 3.0.3 (May 22, 2023) =
- Fix: Html Minification bugfix

= 3.0.2 (May 21, 2023) =
- Fix: Html Minification error below PHP 8.1
- Added: x-cache-enabled and age headers
- Added: sorting for cache query strings
- nginx configuration tweaking

= 3.0.1 (May 16, 2023) =
- Fix: Malformed robots.txt due to FileOptimizer
- Fix: Don't execute lazyload script as delayed.
- Adding clarity to the JS execution field.

= 3.0 (May 15, 2023) =
- Added: Bunny Fonts as replacement of Google Fonts
- Added: global `nopoweredcache` parameter to skip optimizations
- Added: Cache query strings to generate separate cache based on query and value
- Added: WooCommerce compat for geolocation with page cache support.
- Added: Delayed JS execution.
- Added: Remove Unused CSS feature.
- Added: New HTML minification library.
- Updated: Background processing library.
- Bump required PHP version to 7.2
- Object cache drop-in updates: supporting *multiple and wp_cache_supports
- Refactored: Accepted query strings renamed as ignored query strings.
- Various small improvements and fixes.

Detailed changelog located in [changelog page](https://poweredcache.com/changelog)

== Upgrade notice ==

= 4.0 =
 - Major update with a new settings experience and Action Scheduler based background processing. Update Powered Cache and Powered Cache Premium together.
 - Exclusion rules now support `*` wildcards. Re-save settings once after upgrading so existing page cache rules use the new matching.

= 3.3.2 =
 - Contains a bug fix related to CDN integration. If you enabled CDN integration, please [search-replace](https://developer.wordpress.org/cli/commands/search-replace/) command to update your CDN hostname(s) with the original URL in the database.

= 2.0 =
 - Requirements have been updated.
 - Includes some breaking changes. If you have been using the plugin functions or hooks, consider testing it before the upgrade.


= 1.2 =
 - Default `WP_CACHE_KEY_SALT` has been changed, be careful about upgrading

If you get unexpected results after upgrade or migrating to new hosting, please check WordPress drop-in caching files which are located in `wp-content/advanced-cache.php` and `wp-content/object-cache.php`

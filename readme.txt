=== MediaSmith ===
Contributors: vivdigital
Tags: alt text, image seo, rename media, accessibility, meta description
Requires at least: 6.0
Tested up to: 7.1
Requires PHP: 7.4
Stable tag: 0.1.1
License: MIT
License URI: https://opensource.org/licenses/MIT

AI alt text and meta descriptions, plus safe SEO renaming of messy media filenames with redirects and one-click undo. Powered by Grok.

== Description ==

MediaSmith tidies your Media Library.

* **Alt text, titles, captions and descriptions** written by a Grok vision model from the xAI API. Alt text stays under 125 characters, never starts with "image of", and never names or identifies people.
* **SEO renaming** of messy files such as `IMG_1234 copy (2).JPG` to short, descriptive, lowercase names. Every size and the original are renamed together.
* **Every reference is updated**: post content, excerpts, post meta (including Elementor data), options and serialized data. Serialized data that holds PHP objects is skipped and reported, never corrupted.
* **301 redirects** from old file URLs, so links from other sites and search results keep working.
* **One-click undo** for every change, plus a crash-safe journal: if PHP stops in the middle of a rename, MediaSmith puts everything back.
* **Meta descriptions** for posts and pages, saved to Rank Math, Yoast SEO, or MediaSmith's own tag.
* **Privacy mode** for medical, legal and other sensitive sites: nothing is sent to the API, and files and alt text use your templates (for example "Patient result, view 3").
* **Gentle background queue** for large libraries, in small, spaced-out batches (Action Scheduler when available, WP-Cron otherwise).
* **Inline buttons** to generate alt text, rename or exclude an image from the Media Library, the Media modal and the edit screen. Editors can generate alt text; renames stay with administrators.
* **Cache purge** after renames, undo and metadata changes: LiteSpeed Cache, WP Rocket, W3 Total Cache, WP Super Cache, SiteGround Optimizer, Hostinger (via LiteSpeed), Breeze and WP Fastest Cache automatically, Cloudflare by URL with a zone-scoped token, and hooks for others. If no cache is detected, a notice after a rename reminds you to clear it.
* **Usage tab** with real token counts and cost per image.
* **WP-CLI**: `wp mediasmith alt|rename|meta|run|undo|log|queue|recover|consent`.

Renames are limited to JPEG, PNG, GIF, WebP and AVIF files inside the uploads folder. SVG, PDF and other files are never renamed, and neither are files served from offload plugins such as WP Offload Media or Media Cloud.

Built with Grok.

== External services ==

MediaSmith connects to the **xAI API** (`https://api.x.ai/v1/chat/completions`) to describe images and write meta descriptions. It is only used when all of these are true:

1. You saved an xAI API key (or defined `MEDIASMITH_XAI_KEY`).
2. You ticked "Send images to xAI" in Media > MediaSmith > Settings (or defined `MEDIASMITH_XAI_CONSENT`).
3. Privacy mode is off and the image is not excluded.
4. You run an action (or turned on the optional upload automation).

What is sent:

* For alt text and renames: a downscaled copy of the image (longest side 768 pixels), re-encoded so that EXIF, GPS location, camera and other embedded data are removed. The original file is never sent or changed. The site name, your optional "About this site" text and the title of the page the image is attached to are sent as context.
* For meta descriptions: the page title and up to 3,000 characters of its text.

Nothing is sent on page views. The API key is stored in a separate, non-autoloaded option and is never shown again or logged.

xAI terms of service: https://x.ai/legal/terms-of-service
xAI privacy policy: https://x.ai/legal/privacy-policy

== Installation ==

1. Upload the `mediasmith` folder to `/wp-content/plugins/`, or install the zip from Plugins > Add New > Upload Plugin.
2. Activate MediaSmith.
3. Go to Media > MediaSmith > Settings, add your xAI API key (from https://console.x.ai) and tick "Send images to xAI".
4. Open the Library tab, pick a filter such as "Messy filenames", and run "Preview new names and alt text (dry run)" on a few rows first.

To keep the key out of the database, add this to `wp-config.php` instead:

`define( 'MEDIASMITH_XAI_KEY', 'your-key' );`

To force privacy mode on a sensitive site:

`define( 'MEDIASMITH_PRIVACY', true );`

== Frequently Asked Questions ==

= Will renaming break my images? =

MediaSmith renames every size of the file together, updates every reference it can find (including Elementor and serialized data), and adds a 301 redirect from each old URL. If anything fails while moving files, it rolls back. If PHP stops part-way, the journal puts everything back the next time an administrator loads the dashboard, or when you run `wp mediasmith recover`.

= Can I undo a rename? =

Yes. Every rename, alt text change and meta description is listed under Media > MediaSmith > Undo log with an Undo button. Undo renames newest first.

= Do redirects work on every server? =

They work when requests for missing uploads reach WordPress, which is the default with Apache's WordPress .htaccess and the usual nginx `try_files` setup. If your server returns its own 404 for missing files in the uploads folder, add a rule that passes them to `index.php`.

= Does it work with page caches and CDNs? =

Page HTML is updated in the database. Clear your page cache after large renames so cached pages pick up the new file names. Old URLs redirect, so cached pages keep working in the meantime.

= Does it identify people in photos? =

No. The instructions sent with every image tell the model to describe objects and scenes only, and never to identify, name or guess anything personal about people.

= What does it cost? =

You pay xAI directly for API usage. Images are sent as a small 768-pixel copy with low detail. The default model is grok-4.3, which came to about $0.0009 per image on real photos. grok-4.7 is available as a more capable option at about $0.0036 per image (December 2026 prices). The Usage tab shows your real token counts and cost.

= What happens when I delete the plugin? =

By default the redirects and undo log are kept, so old URLs keep redirecting if you reinstall. Turn on "Delete all MediaSmith data on uninstall" in the settings to remove everything. Renamed files and written alt text are never changed back on uninstall.

== Screenshots ==

1. Library tab with messy filenames and a dry-run preview of new names.
2. Library after renaming, with undo buttons.
3. Background queue with progress.
4. Undo log.
5. Settings, including the consent switch, model and privacy mode.
6. Privacy mode on.
7. Exclude an image from the media edit screen.
8. Inline actions in the Media Library list.
9. Inline actions on the attachment edit screen.
10. Inline actions in the Media modal.
11. Usage and cost per image.

== Changelog ==

= 0.1.1 =
* Safety fixes: a rename can never overwrite an existing file (it refuses when every candidate name is taken), renames/undo/recovery run under a per-image lock, and undo refuses to clobber later hand edits.
* Attachment slug and GUID follow a filename-derived rename, so an old or sensitive name does not linger in the attachment page URL. Privacy mode can skip redirects from old URLs, and its log entries no longer record the old name.
* Queue hardening: items are claimed instead of removed before processing, so a crash or a concurrent enqueue cannot lose work; identical items are not queued twice; failed items are kept and can be retried from the Queue tab or `wp mediasmith queue retry-failed`; a rate-limit pause is honoured by cron.
* Editors can no longer run a queue batch containing renames or meta descriptions, and bulk actions check edit rights per image.

= 0.1.0 =
* First release. Default model is grok-4.3 (about $0.0009 per image); grok-4.7 remains available. Cache purge covers the common cache plugins.

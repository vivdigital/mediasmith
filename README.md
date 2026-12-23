# MediaSmith

**AI alt text, meta descriptions and SEO-friendly file renaming for the WordPress Media Library. Powered by Grok.**

MediaSmith looks at each image with a vision model from xAI's Grok API and writes useful alt text, titles, captions and descriptions. It also turns messy names like `IMG_4823 copy (2).JPG`, `DSC01234.JPG`, `Screenshot 2026-11-30 at 10.15.22 AM.png` or a random UUID into short, descriptive, lowercase names like `red-brick-paver-patio-fire-pit.jpg`. It updates every reference on the site, redirects the old URLs, and keeps an undo log, so a rename never breaks a page.

Built by [VIV Digital](https://vivdigi.com) for the WordPress sites we run, released under the MIT license.

![Media > MediaSmith: messy filenames with a dry-run preview](docs/screenshots/01-library-messy-dry-run.png)

## Features

### AI metadata
- Alt text under 125 characters that never starts with "image of", plus an optional title, caption and description.
- Meta descriptions for posts and pages (about 150 to 160 characters). These are written to **Rank Math** (`rank_math_description`) when it is active, to Yoast when Yoast is active, and otherwise printed by MediaSmith itself.
- Existing values are never replaced unless you choose **Overwrite**. Titles that are just the camera filename count as empty.
- The prompt tells the model to describe objects, products, places and scenes, and **never to identify or name people**.

### SEO rename
- Detects messy names: spaces, uppercase, camera prefixes (`IMG_`, `DSC`, `PXL_`, `Screenshot`, `WhatsApp Image`...), UUIDs and hashes, `copy`/`(2)` suffixes, and names that are mostly numbers.
- Builds a unique, lowercase, hyphenated slug of up to 60 characters from the vision description, with a lowercase extension.
- Renames the original, every intermediate size, the `-scaled` version, any WebP sources and image-editor backups, then updates `_wp_attached_file` and `_wp_attachment_metadata`.
- Updates references in `post_content` and excerpts, Elementor `_elementor_data` (JSON-escaped URLs), other post meta, and options. Serialized data is unserialized, updated and re-serialized safely. Values that contain PHP objects are skipped and reported, never corrupted. Elementor CSS and element caches are cleared.
- Stores old-to-new paths and serves **301 redirects** from old upload URLs, including chains (A to B to C becomes A to C).
- **Dry-run preview table** before anything changes, and a **one-click undo** for every rename (files, metadata, references and redirects).
- If a rename was made from a camera-style title, that title is replaced too, so an old filename can't linger in the title.
- **Crash-safe journal.** A pending undo record is written before any file moves and finalised afterwards. If PHP dies part-way (fatal error, timeout, restart), the rename is put back automatically the next time an administrator opens the dashboard (after 10 minutes), or right away with `wp mediasmith recover`.
- **Safety limits.** Only JPEG, PNG, GIF, WebP and AVIF files are renamed (never SVG, PDF or other files). Every path is checked with `realpath()` to stay inside the uploads folder. Files served by offload plugins (WP Offload Media, Media Cloud, or anything that returns true from the `mediasmith_is_offloaded` filter) are never renamed.

### Bulk work that is gentle on shared hosting
- A Media Library bulk action (list view) and a **Media > MediaSmith** screen (tabs: Library, Queue, Undo log, Settings) with filters for *Missing alt text*, *Messy filenames* and *Excluded*.
- Up to 10 selected rows run right away. Bigger jobs go to a background queue, which uses **Action Scheduler** when it is available (WooCommerce, Rank Math and others bundle it) and **WP-Cron** otherwise. Batches are small (3 by default) with a configurable delay between them (60 seconds by default).
- WP-CLI commands (see below).
- **Inline actions**: *Generate alt text*, *SEO rename* and *Exclude* buttons on the attachment edit screen, in the Media modal (grid view and editor), and as row actions in the list view. They run instantly through the REST API (`mediasmith/v1`).
- **Live queue progress**: the Queue tab refreshes every 5 seconds with the current file, the next batch time and a warning when WP-Cron looks stalled.
- **Roles**: a `mediasmith_generate` capability (Administrators and Editors by default) allows alt text and previews. Renames, meta descriptions, the undo log and settings stay with `manage_options`.
- **Rate limits**: API calls retry with exponential backoff on 429, 5xx and timeouts, honouring `Retry-After` (capped at 30 seconds). A rate-limited queue keeps its items and pauses instead of failing them.

### Cost and quality
- Images are sent as a **768-pixel copy with low detail** by default (both adjustable). Measured on real photos: **about $0.0009 per image on the default grok-4.3**, or **about $0.0036 per image on grok-4.7** (Dec 2026 prices, 178 image tokens per photo).
- A **Model** dropdown (default grok-4.3, or the more capable grok-4.7; both vision-capable) and a **Reasoning** setting that defaults to the lowest effort each model allows (reasoning tokens are billed as output).
- A **Usage** tab with real token counts and cost from the `usage` data xAI returns with every call: images described, cost per image, totals per model and the last 50 calls.
- Structured output (`response_format: json_schema`), with an automatic fallback to plain JSON if a model rejects it.
- Alt text in the **site language**, with the page's **Rank Math or Yoast focus keyword** and the parent page title as context.
- Suggestions are cached per model, prompt version and image settings, so switching models gives fresh results.
- The *Messy filenames* filter is one SQL query, and the reference scan searches for full upload paths (never bare basenames), so big libraries and short names like `logo.png` stay fast and safe.

### Cache purge
After every rename, undo and metadata change, MediaSmith purges the affected file URLs and pages (or the whole cache if a plugin has no per-URL API):
- **LiteSpeed Cache**, **WP Rocket**, **W3 Total Cache**, **WP Super Cache**, **SiteGround Optimizer**, **Breeze** and **WP Fastest Cache**, using each plugin's public purge functions or actions.
- **Hostinger**: page cache is LiteSpeed-based, so LiteSpeed Cache is used when it is active. Detected caches are listed under Settings.
- **Cloudflare** purge-by-URL (optional): add the zone ID and an API token with only the *Zone > Cache Purge* permission for that zone. The token is stored in a separate, non-autoloaded option and never shown again (or define `MEDIASMITH_CF_TOKEN`).
- Anything else can hook `do_action( 'mediasmith_purge_cache', $urls, $post_ids, $context, $detected )` or `do_action( 'mediasmith_purge_urls', $urls, $post_ids )`.
- If no supported cache is detected, a one-line admin notice after a rename reminds you to clear your cache.

### On upload (both off by default)
- Auto alt text for new uploads.
- Rename messy filenames on upload.

### Privacy mode
For medical, legal and other sites where photos may show patients or clients:
- A site-wide setting, or `define( 'MEDIASMITH_PRIVACY', true );` in `wp-config.php` (the constant wins and locks the setting).
- When it is on, **no image and no page content is sent to any API**.
- Renames use a generic pattern, `{site}-{parent}-view-{n}` by default. Alt text uses a template, `Patient result, view {n}` by default.
- Single images can be excluded from all MediaSmith processing with a checkbox on the media edit screen and in the media modal.
- A filename-derived attachment slug and GUID follow the rename, log entries do not record the old name, and **Redirects** can be turned off so old URLs stop working instead of redirecting from a sensitive name.

![Privacy mode](docs/screenshots/06-privacy-mode.png)

### What is sent to xAI
Nothing is sent until an administrator ticks **Send images to xAI** under Settings (or you define `MEDIASMITH_XAI_CONSENT` as `true`). The consent records who agreed and when.

When it is on, MediaSmith sends a **downscaled copy** of each image you process (768 pixels on the longest side), re-encoded so that **EXIF, GPS location, camera serials and other embedded data are removed**. The original file is never sent or changed. The site name, your optional "About this site" line and the title of the page the image is attached to go along as context. For meta descriptions, the page title and up to 3,000 characters of text are sent. See the xAI [terms of service](https://x.ai/legal/terms-of-service) and [privacy policy](https://x.ai/legal/privacy-policy).

## Requirements
- WordPress 6.0 or later, PHP 7.4 or later.
- An xAI API key from [console.x.ai](https://console.x.ai), unless you only use privacy mode.
- For 301 redirects, requests for missing files under `/wp-content/uploads/` must reach WordPress. This works with the standard Apache `.htaccess` and the usual nginx `try_files ... /index.php` setup. If your server returns its own 404 for missing static files, add a fallback to `index.php` for the uploads folder.

## Setup
1. Download or clone this repository into `wp-content/plugins/mediasmith` and activate **MediaSmith**.
2. Go to **Media > MediaSmith > Settings** and paste your xAI API key. You can also keep it out of the database:
   ```php
   // wp-config.php
   define( 'MEDIASMITH_XAI_KEY', 'xai-...' );
   ```
   An environment variable named `MEDIASMITH_XAI_KEY` works too. The key is never displayed after saving and is never written to logs.
3. Tick **Send images to xAI** to allow API calls. Nothing is sent before this.
4. Optionally pick the model (default `grok-4.3`, about $0.0009 per image; `grok-4.7` is more capable and costs about $0.0036) and add a one-line description of the business.
5. On the **Library** tab, open the **Messy filenames** filter, select a few rows and run **Preview new names and alt text (dry run)**. Check the proposed names, then run **SEO rename** or **Rename and alt text**.
6. Every change appears in the **Undo log**. Undo buttons send a POST request with a nonce.

Take a full backup before the first bulk run on a live site.

![Settings](docs/screenshots/05-settings.png)

## WP-CLI

```bash
wp mediasmith rename --dry-run            # preview new names for messy files
wp mediasmith rename --limit=20           # rename up to 20 messy files
wp mediasmith rename 123 124 --force      # rename specific images even if tidy
wp mediasmith alt --dry-run --limit=10    # preview alt text for images missing it
wp mediasmith alt --all --overwrite       # regenerate everything
wp mediasmith meta --dry-run              # meta descriptions for posts and pages missing one
wp mediasmith run --dry-run --limit=10    # rename, then alt text, in one pass
wp mediasmith run --queue                 # same, through the background queue
wp mediasmith log                         # recent changes with their undo IDs
wp mediasmith undo 42                     # undo one change
wp mediasmith undo --all                  # undo everything, newest first
wp mediasmith queue [status|process|clear|retry-failed]
wp mediasmith recover [--dry-run] [--force]  # put back renames interrupted by a crash
wp mediasmith consent [status|grant|revoke]  # consent to send images to xAI
```

## Screenshots

| | |
|---|---|
| ![After rename](docs/screenshots/02-library-after-rename.png) | ![Queue](docs/screenshots/03-queue.png) |
| ![Undo log](docs/screenshots/04-undo-log.png) | ![Exclude a single image](docs/screenshots/07-exclude-field.png) |
| ![Inline actions in the list view](docs/screenshots/08-list-row-actions.png) | ![Inline actions on the edit screen](docs/screenshots/09-edit-screen-actions.png) |
| ![Inline actions in the Media modal](docs/screenshots/10-media-modal-actions.png) | ![Usage and cost per image](docs/screenshots/11-usage.png) |

## Developers
- Hooks: `mediasmith_capability` (default `manage_options`), `mediasmith_generate_capability` (default `mediasmith_generate`), `mediasmith_generate_roles`, `mediasmith_retry_attempts`, `mediasmith_retry_delay`, `mediasmith_models`, `mediasmith_model_prices`, `mediasmith_locale`, `mediasmith_focus_keyword`, `mediasmith_provider` (swap the AI provider), `mediasmith_filename_problems`, `mediasmith_skip_meta_keys`, `mediasmith_meta_post_types`, `mediasmith_privacy_allow_text_meta`, `mediasmith_raster_mimes`, `mediasmith_is_offloaded`, `mediasmith_analysis_max`, `mediasmith_cache_integrations`, `mediasmith_detected_caches`, and the actions `mediasmith_renamed`, `mediasmith_rename_reverted`, `mediasmith_references_updated`, `mediasmith_rename_step` (journal checkpoints), `mediasmith_purge_urls`, `mediasmith_purge_cache`, `mediasmith_metadata_updated` and `mediasmith_analysis_image` (the stripped copy about to be sent).
- An offline mock provider is used for tests: `define( 'MEDIASMITH_PROVIDER', 'mock' );`.
- To run the end-to-end smoke test on a **throwaway** site, use `wp eval-file wp-content/plugins/mediasmith/tests/smoke-test.php`.
- To build a WordPress.org-ready zip (no tests, docs or dev files), run `bin/build-zip.sh` (output in `dist/`).
- For coding standards, run `composer install && composer lint` (WordPress Coding Standards plus PHPCompatibility for 7.4 and later).

## Uninstall
By default, deleting the plugin removes nothing: the undo log, redirect table and settings stay in the database. (Redirects are served by the plugin, so old URLs only redirect while it is active.) To wipe everything, turn on **Delete all MediaSmith data on uninstall** under Settings before deleting. That removes the settings, stored API key, queue, undo log and redirects. Renamed files and metadata already written always stay in place.

## License
MIT. Copyright (c) 2026 VIV Digital. See [LICENSE](LICENSE).

"Grok" is a trademark of xAI. MediaSmith is an independent plugin that uses the xAI API and isn't affiliated with or endorsed by xAI.

Built with Grok.

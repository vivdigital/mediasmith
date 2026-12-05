=== MediaSmith ===
Contributors: vivdigital
Tags: alt text, image seo, rename media, accessibility, meta description
Requires at least: 6.0
Tested up to: 7.1
Requires PHP: 7.4
Stable tag: 0.1.0
License: MIT
License URI: https://opensource.org/licenses/MIT

AI alt text, meta descriptions and safe SEO renaming of messy media filenames, with redirects and undo. Powered by Grok.

== Description ==

MediaSmith uses a vision model from the xAI API to write alt text, titles, captions and meta descriptions. It also renames messy files such as IMG_1234 copy (2).JPG to short, descriptive, lowercase names. Every reference is updated (including Elementor and serialized data), old URLs get 301 redirects, and every change can be undone.

Privacy mode sends nothing to the API and uses generic names and alt text templates, for medical and other sensitive sites.

This plugin sends image data to the xAI API (https://x.ai) only when privacy mode is off and you run MediaSmith on an image. See the xAI terms and privacy policy at https://x.ai/legal.

== Changelog ==

= 0.1.0 =
* First release.

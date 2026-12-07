=== AltQuill – AI Alt Text Generator for WooCommerce & Image SEO ===
Contributors: alhaq6205
Tags: alt text, image seo, accessibility, ai alt text, woocommerce
Requires at least: 6.3
Tested up to: 7.1
Requires PHP: 7.4
Stable tag: 0.2.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Fill missing alt text on product and media images in bulk. Uses the product name and attributes. You approve every line. Free for 25 images a month.

== Description ==

Most stores have hundreds of product photos with empty alt text. Search engines and screen readers get nothing from them. AltQuill writes a short, specific description for each image, using the picture itself plus the product name and attributes your WooCommerce store already has, and holds every suggestion for you to read, edit and approve.

**Start in one click.** After you activate the plugin, open Media > AltQuill Alt Text and press "Start free". Your free account is created and its key saved for you. There is nothing to copy or paste, and no payment card. The first suggestions appear within a minute or two.

**What it does**

* **Fill missing alt text in bulk.** One button finds every image with no alt text and writes a suggestion for each, with a live progress count. You can stop at any time.
* **Review before anything changes.** Suggestions wait in a list. Edit any line, then approve or reject one at a time, or approve every selected row at once.
* **Product-aware.** For WooCommerce product images it uses the product name and attributes (colour, material, size and so on). For other images it uses the image title when you have given it one (titles that are just the file name are ignored).
* **New uploads too.** Images you upload later get a suggestion in the background.
* **Never overwrites your work.** Images that already have alt text are skipped unless you switch on "Overwrite existing".
* **Optional automatic mode.** Turn on auto-publish if you want suggestions written straight to images without review. It is off by default.
* **Titles and captions.** Optionally suggest an image title and caption as well (both off by default).
* **English and Spanish.** Follows your site language, or choose one in Settings.
* **WP-CLI.** `wp altquill-alt-text bulk`, `pending`, `approve`, `reject`, `usage`.

**What a suggestion looks like**

One plain sentence under 125 characters that describes what is visible, for example: "Teal insulated steel water bottle with a black screw cap." It does not start with "image of" or "picture of".

**Plans**

* Free: 25 images a month, no card.
* Paid plans with more images are listed at https://altquill.com/pricing.
* Generation pauses at your monthly limit. There are never overage charges.

**Your responsibility**

The plugin produces suggested text, and suggestions can be wrong. You remain responsible for what you publish and for the accessibility of your site. Alt text is one part of accessibility; the plugin does not make a site compliant with any law or standard.

WooCommerce is optional. Without it, the plugin works on any media-library image.

== External services ==

This plugin needs an external service to write alt text. It does not work without one.

Service: the AltQuill API (https://api.altquill.com), operated by M&M Consulting Firm LLC. Contact: hello@altquill.com

What is sent, and when:

* **When you press "Start free"**: the email address you confirm in the form, and your acceptance of the terms. Nothing else about your site is sent. The service returns an API key, which the plugin saves in your WordPress settings.
* **When an image is processed** (in the background after upload, or from "Fill missing alt text"): a copy of the image resized to at most 768 pixels when the WordPress image editor is available (otherwise the original image, up to 8 MiB), the product name and product attributes (for a WooCommerce product image; otherwise the image title, unless the title is only the file name), the chosen language, and your API key. The plugin never sends the image's URL.
* **When you press "Refresh usage"** in Settings: your API key, to fetch your monthly usage and plan limit. Each generation response also returns the current usage.

Nothing is sent until you press "Start free" or enter an API key in Settings.

What the service keeps:

* The image is processed in memory and is not stored.
* Text is generated on the operator's own hardware by an open vision-language model. No third-party AI provider receives your images.
* For each request the service records: key id, request id, timestamp, language, character count, processing time and status. This is used for usage counts and billing.
* Account records include your email, plan, and a hash of your API key. Your WordPress database stores the API key so it can authenticate requests; AltQuill stores only its hash.
* Cloudflare provides HTTPS delivery. Stripe processes paid subscriptions. The plugin sends no shopper data or analytics events.
* Suggestions and the most recent request id stay in your WordPress database for review and diagnostics. Uninstalling removes the plugin's settings, usage cache and review data; alt text you approved stays on your images.

Terms of service: https://altquill.com/terms
Privacy policy: https://altquill.com/privacy

== Installation ==

1. In WordPress go to Plugins > Add New, search for "AltQuill", then Install and Activate.
2. Open Media > AltQuill Alt Text (or press "Start free" in the notice that appears).
3. Confirm your email, tick the box to accept the terms, and press "Start free and fill missing alt text".
4. Keep the tab open while suggestions are written. Each image takes up to a minute.
5. Read the suggestions, edit any you want to change, and press "Approve selected".

Already have a key from altquill.com? Paste it in Settings > AltQuill Alt Text instead of step 3.

== Frequently Asked Questions ==

= Is it free? =

Yes, for 25 images a month, with no payment card. Paid plans with more images are at https://altquill.com/pricing.

= Do I need to sign up on a website or copy an API key? =

No. "Start free" inside WordPress creates your free account and saves the key for you. If you already have a key, you can paste it in Settings.

= Will it change my images without asking? =

No. Every suggestion waits for your approval unless you turn on auto-publish in Settings.

= Will it replace alt text I already wrote? =

No. Images that already have alt text are skipped unless you tick "Overwrite existing".

= How does it fill alt text for all my existing images? =

Media > AltQuill Alt Text > "Fill missing alt text". It works through every image without alt text, one at a time, up to what your plan has left this month, and shows progress as it goes. Keep the tab open while it runs, or press Stop and continue later.

= Does it work with WooCommerce? =

Yes. For product images (featured and gallery) it adds the product name and attributes, so a suggestion says "Brown leather wristwatch with a gold-tone case" instead of "a watch".

= Do I need WooCommerce? =

No. It works on any media-library image.

= Is the alt text good for SEO? =

Each suggestion is one specific, plain sentence under 125 characters describing what is in the picture, with the product name where it fits. That is what search engines and screen readers use. It does not stuff keywords.

= Which languages are supported? =

English and Spanish.

= Where are my images sent? =

To the AltQuill API run by M&M Consulting Firm LLC. The image is processed in memory and not stored. No third-party AI provider receives it. See "External services" above.

= What model writes the text? =

An open vision-language model (Qwen3-VL-8B-Instruct, Apache-2.0) running on the operator's own hardware.

= What counts toward my monthly limit? =

Each image the service writes a suggestion for counts as one. Usage resets at the start of each calendar month (UTC).

= What happens when I reach my limit? =

Generation pauses until next month or until you change plan. Nothing is charged.

= I lost my key, or the email already has one. =

The service stores only a hash of each key, so it cannot show a key again. Start free with a different email, or contact hello@altquill.com.

= Does this make my store ADA or WCAG compliant? =

No. Alt text is one part of accessibility, and suggested text can be wrong. You are responsible for reviewing what is published.

== Screenshots ==

1. Right after activation: how many images have no alt text, and a Start free button.
2. Start free in one click: no key to copy, no payment card.
3. Fill missing alt text: suggestions appear as they are written, with a live progress count.
4. Review: edit any suggestion, then approve or reject one at a time or all selected at once.
5. Settings: language, upload behaviour, auto-publish, overwrite, titles and captions, and monthly usage.

== Changelog ==

= 0.2.0 =
* New: "Start free" creates your free account and saves its key from inside WordPress. No key to copy.
* New: setup notice after activation showing how many images have no alt text.
* New: "Fill missing alt text" processes every image without alt text, one per request, with progress and a Stop button. Replaces "Generate next 5", which could exceed host time limits.
* New: approve or reject all selected suggestions at once; product name shown beside each image.
* New: "Start free" and "Settings" links on the Plugins screen. The page is now Media > AltQuill Alt Text.
* Fixed: images uploaded before a key existed were marked failed. They are now left for "Fill missing alt text".
* Fixed: an image title that WordPress copied from the file name (such as "IMG_1234") is no longer sent, so it cannot leak into the suggestion.
* Improved: plain error messages for network problems, a busy service, unsupported files and used-up allowance; busy responses are retried.

= 0.1.0 =
* First release.

== Upgrade Notice ==

= 0.2.0 =
One-click free start inside WordPress, bulk "Fill missing alt text" with progress, and approve-all.

=== Graceful Accessibility Checker ===
Contributors: aslamnaik
Tags: accessibility, accessibility checker, wcag, a11y, alt text
Requires at least: 6.5
Tested up to: 7.1
Requires PHP: 7.4
Stable tag: 1.0.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Find accessibility issues as you edit, with plain-language guidance. WCAG checks in the block editor. No account, no overlay, no scan limits.

== Description ==

Graceful Accessibility Checker scans your pages, posts and other content for accessibility problems, explains each one, and shows you where to fix it.

It is a checker, not an overlay: it looks at the page your site actually outputs and helps you improve the content and code itself. It adds nothing to your visitors' pages. Scans run in your own browser using the open-source axe-core engine. There is no account, no external service, and nothing is sent anywhere.

Automated tools can test only part of the Web Content Accessibility Guidelines (WCAG). Manual and assistive-technology testing, such as keyboard-only and screen reader testing, is still needed. This plugin helps you find and fix the issues that can be detected automatically, and lists the ones it can't decide as "Needs review".

= What it does =

* **Accessibility panel in the block editor.** After each save, a quick check runs in the background. "Scan now" runs the full set of checks. Saving is never blocked.
* **Plain-language guidance.** The most common issues, and all of the plugin's own checks, come with written guidance: what is wrong, why it matters, who is affected and how to fix it, with "where to click" steps for the block editor (and for common page builders where they differ) or for your theme. Other issues show axe-core's own description, general fix steps for that type of issue and a link to the rule's documentation.
* **Tells you who can fix it.** Each issue is labelled Content, Builder, Theme, Plugin or Unknown, so editors can see what they can fix on the page and what needs a theme or plugin change.
* **WordPress-specific checks** on top of axe-core's WCAG 2.0, 2.1 and 2.2 A/AA rules: alt text that is a file name or starts with "image of", "click here" links, repeated "Read more" links, document links with no file type, links that open a new tab without saying so, media that autoplays with sound, fields labelled only by placeholder text, skipped heading levels in your content, and very small text.
* **Ignores that stick.** Ignore one element, one rule on a page, or (for administrators) one rule everywhere, with a required reason and an optional comment. Ignores stay in place when a page builder changes its class names. Undo any time.
* **Pre-publish check.** Before you publish, the panel lists serious issues on the page. It never blocks publishing.
* **Content scan.** Scan all published content, one page at a time, in your browser tab. Pause, resume and pick up again after a reload. No limits on pages or post types.
* **Overview.** An accessibility score (automated checks), issue counts by severity and source, the most common issues, the content with the most issues, a count of issues fixed, and a 90-day trend with a data table. The post list screens get a sortable "Accessibility" column.
* **Roles and capabilities.** Contributors and up can see results for content they can edit; editors and administrators can ignore issues; administrators manage settings and the content scan.
* Translation-ready, RTL-ready and multisite-compatible.

= Nothing for visitors =

The plugin adds no scripts, styles, markup or cookies to your public pages. Scans load your page in a hidden frame in the editor's own browser, using a short-lived token that works only for the logged-in user who started the scan and only for that page. The token can be reused until it expires (within a day), so a scan is saved only after the plugin confirms the page that loaded shows the intended content.

= Works with Graceful Accessibility Widget =

If you also use the separate Graceful Accessibility Widget plugin (a visitor display-preferences toolbar), scans leave the widget out so you see your site's real output. Neither plugin needs the other.

= Privacy =

The plugin stores scan results in your own database, with the user ID of the person who ran a scan or ignored an issue. When a user is deleted, their ID is removed from these records. It stores nothing about visitors. Suggested text is added to Settings → Privacy.

= Development =

The plugin includes its readable source code. JavaScript and CSS sources are in `src/`; the compiled files are in `build/`. To rebuild them, use the files in `source-build/`: with Node.js 20 or later, run `npm ci` and then `npm run build` inside that folder (see `source-build/README.md`). The bundled axe-core library is unchanged from its official release.

== Installation ==

1. Install and activate Graceful Accessibility Checker from **Plugins → Add New Plugin**.
2. Click **Scan your homepage** in the notice, or go to **Accessibility Checker → Overview**.
3. Open any post or page in the block editor and open the **Accessibility** panel from the toolbar. Results appear after each save.
4. To check everything at once, go to **Accessibility Checker → Content scan**.

== Frequently Asked Questions ==

= Will this make my site compliant? =

No. No plugin can do that on its own. Automated checks find many common issues, but only part of WCAG can be tested automatically. This plugin helps you find and fix those issues and track your progress. You still need manual testing, for example keyboard-only and screen reader testing, and an expert review where needed.

= Is this an accessibility overlay? =

No. Overlays change your site for visitors on the fly. This plugin checks your real pages and helps you fix the content and code. It adds nothing at all to your visitors' pages.

= Does it send my data anywhere? =

No. Scans run in your browser using the bundled axe-core library, and results are stored in your own database. This plugin does not connect to any external service.

= Why do some issues say "Needs review"? =

Some checks can't be decided automatically, for example whether a video has captions in another form, or text over a background image. These are listed separately so you can check them yourself. They don't lower your score.

= Does it slow down my site? =

No. Scans happen only when someone with access saves a page or clicks a scan button, in that person's browser. Visitors get no extra scripts or styles.

= Does it work with page builders? =

The checker scans the rendered page, so it sees what page builders output. Issues inside builder-made content are labelled "Builder", and the guidance includes builder-specific steps where they apply. The Accessibility panel itself is part of the block editor; for pages you edit in a builder, use the content scan and the Overview.

= Does it work with the Classic Editor and WooCommerce? =

In this version, the Accessibility panel is available in the block editor only. The content scan, the Overview and the "Accessibility" column also cover content edited in the Classic Editor, and every public post type, including WooCommerce products.

= Who can see the results? =

Anyone who can edit a post and has the "view issues" capability (contributors and up, by default) sees that post's results. The Overview, content scan and settings are for administrators.

= Does it work on multisite? =

Yes. Each site has its own results and settings. When the plugin is network-activated, each site sets itself up the first time someone opens its admin.

= How are large scans saved? =

Large scans are uploaded in parts. Per user and site, unfinished uploads can temporarily hold up to 64 MiB of findings or 2,048 parts, whichever is reached first. A retried part replaces its previous size. If storage fills, the current scan is refused and its staged parts are discarded. Previously saved results stay intact. Abandoned parts become eligible for cleanup after 24 hours.

== Screenshots ==

1. The Accessibility panel in the block editor, with issues you can fix on the page
2. Plain-language guidance and the ignore dialog
3. The pre-publish check, which never blocks publishing
4. The Overview with the accessibility score (automated checks) and trend
5. The content scan with pause and resume
6. Settings

== External Services ==

This plugin does not connect to any external service. Scans run in your own browser using the bundled axe-core library (Mozilla Public License 2.0, https://github.com/dequelabs/axe-core). No scan data is sent anywhere.

== Third-party code ==

* axe-core 4.14.1, Copyright (c) Deque Systems, Inc., Mozilla Public License 2.0. Source: https://github.com/dequelabs/axe-core. Bundled unchanged at the start of `build/scanner.js`, with its licence header; licence files are in `build/licenses/axe-core/`.

== Changelog ==

= 1.0.0 =
* First release.

== Upgrade Notice ==

= 1.0.0 =
First release.

# Changelog

All notable changes to this project will be documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

## [1.16.4] - 2026-12-11

### Accessibility

Reviewed on 11 December 2026 against WCAG 2.2 AA, as set out in [ACCESSIBILITY.md](ACCESSIBILITY.md): a review of the control panel templates, scripts and stylesheets, an axe-core scan of each screen, keyboard testing, reflow at 320 pixels wide and contrast measured in the browser. Screen readers and speech input haven't been tested yet. This version fixes everything the review found:

- The chart on the Analytics page can now be filtered from the keyboard. Its legend is a row of buttons that say whether they're selected, instead of part of the chart picture that only a mouse could use.
- The chart now has a text alternative: a one-line summary that follows the view and filter, and a **Show the chart as a table** disclosure with the same numbers. Requests over time weren't available anywhere else.
- The **Enabled**, **LLM Template** and **Label** controls in Section Settings are now named for their section and site, for example "Enabled for Blog on Default". Screen readers used to announce them as just "switch" or by their placeholder.
- After **Run cache probe**, focus returns to the button or URL field instead of the top of the page, and the result is announced.
- Nothing scrolls sideways at 320 pixels wide any more. On the Analytics page, the controls, stat cards and chart buttons wrap. On the settings page, each section table scrolls inside its own box. In the Cache check panel, **Run cache probe** is no longer cut off.
- Small grey text in the Cache check panel and the stat card labels on the Analytics page now reach a contrast ratio of 4.5:1.
- The Total, By Bot and By Type buttons now say which one is selected, and keyboard focus on them is no longer clipped.
- The Analytics page now says so if new figures fail to load, instead of leaving the old ones looking current, and announces the new totals after a date range, site or filter change.
- The edit link next to a page in Most Accessed Pages is now announced as "Edit entry: " and the path, not "✎", and is easier to hit (24 by 24 pixels).
- Headings on the Analytics page no longer skip a level, and the decorative arrows in disclosures and the dashboard widget are no longer read out.
- Links in help text on the settings page and in the CloudFront notice are now underlined, so they don't rely on colour alone.

### Fixed

- On Craft 6, the settings page now shows the **Serve Markdown to known AI bots** switch and the Cache check panel under **AI Bot User-Agent Detection**. Only the **When is it unsafe?** link appeared before, so the setting couldn't be changed from the control panel.
- On Craft 6, the settings page is now spaced like Craft 6's own settings pages. Fields, headings and rules used to run together.
- On Craft 6, the note that a setting is overridden in `config/craft/llm-ready.php`, and the notice about sites whose base URL comes from the request's Host header, are now shown as warnings instead of plain text.

## [1.16.3] - 2026-12-02

### Fixed

- An entry whose expiry date passes is now dropped from the stored `/llms.txt` and listing pages on the next request, as the documentation promises, instead of staying listed until the copy is rebuilt. Copies stored before this version pick it up when they next rebuild.
- Deleting a section or an entry type now removes its entries from the stored `/llms.txt` and listing pages at once. Craft trashes those entries without per-entry events, so they used to stay listed until the copies were rebuilt.
- **Delete for site** now removes the entry from that site's stored `/llms.txt` and listing page at once. It used to stay listed there until the copies were rebuilt.
- Stored `/llms.txt` and listing pages are now updated after an entry's save or delete has committed, not during it. A rebuild running at the same moment could store a copy that still listed the change, and requests that needed a fresh build waited for the save to finish.
- Disabling or enabling LLM Ready now deletes its stored `/llms.txt` and listing pages, which could otherwise keep listing content changed while it was disabled.

## [1.16.2] - 2026-12-02

### Fixed

- The cache probe now pins each connection to the address it checked before any request is sent, whatever DNS answers by then, and refuses host names that end with a dot.
- Entry titles in `/llms.txt`, listing pages and the basic Markdown heading are now kept to one line, with `\`, `[` and `]` backslash-escaped (and a `(` that follows a `]`), so a title can no longer break its own line or link. A title containing square brackets now shows them escaped in the raw Markdown. Stored copies pick this up when they next rebuild (within the cache TTL), or at once with `craft llm-ready/indexes/regenerate`.

## [1.16.1] - 2026-12-02

### Fixed

- Entry Markdown is now cached only for guests viewing a live entry. A logged-in visitor's render, which can include what their template shows only to them, and a preview render are no longer stored, and a `.md` response for either is sent with `Cache-Control: private, no-store`.
- On a site whose base URL comes from a request-derived `@web` alias, entry Markdown, `/llms.txt` and listing pages are no longer cached, since their URLs follow each request's Host header. The plugin settings page warns about this configuration. Set `@web` or an absolute base URL to keep caching.
- `/.well-known/llms.txt` now redirects with a relative `Location` (`/llms.txt`).
- Analytics now records the path that was served (the entry's URI, the section's listing URI, or `llms.txt`) rather than the raw request path, and the dashboard builds its links on the site's base URL. A migration removes stored request paths that begin with a URL scheme. Dashboard links open with `rel="noopener"`.
- The LLM Ready Analytics widget now reports on the same site as the analytics dashboard: the current site if the user can edit it, otherwise their first editable site. Users who can't edit any site no longer see the widget. Before, it always showed the primary site.
- Purging from the analytics dashboard now removes old data only for the sites the user can edit. The `llm-ready/analytics/purge` console command still purges every site.
- The cache probe now requests only this install's own site URLs or hosts whose every address is public. It refuses loopback, private, link-local and reserved addresses, checks each redirect the same way (up to three), connects to the address it checked, and discards a response unless the address it actually connected to is public. Behind an outbound proxy (Craft's `httpProxy`), the probe can request only this install's own URLs. Failed requests show a short reason instead of the transport's error text, which goes to the log.

## [1.16.0] - 2026-12-02

### Fixed

- An entry's `.md` URL now treats a request as a control panel preview only when it carries a valid Craft preview token for that entry. Disabled, pending and expired entries are served as Markdown only to genuine previews.
- Content negotiation (`Accept: text/markdown`) now respects Craft's offline mode. While the system is offline, the request gets Craft's offline response unless the visitor may access the site then: a user with the "Access the site when the system is off" permission, or a request with a valid site token.
- The Markdown alternate (`<link rel="alternate">` tag and `Link` header) is now advertised only where the `.md` URL is actually served: for a live, included entry, or during a control panel preview. Craft's error and offline pages no longer carry one.
- An entry whose URL a module's `EVENT_SET_ROUTE` handler (or, on Craft 6, its section's route setting) sends to a controller is no longer served as Markdown, listed in `/llms.txt` or listing pages, or advertised, so the controller decides who sees it.
- When an entry's template answers the request itself with `{% exit %}`, `{% requirePermission %}`, `{% requireLogin %}` or `{% redirect %}`, its `.md` URL and content negotiation now give that same response instead of falling back to the entry's field content, on Craft 5 and Craft 6. The field fallback is still used for genuine render errors, and is no longer cached.
- Content negotiation no longer runs while Craft renders its error page, which could turn a template's 403 or 404 into a 500.
- During a control panel preview, the advertised Markdown alternate now points to `entry.md?token=…` instead of appending `.md` to the end of the preview query string. On Craft 6, where preview URLs don't carry the token, the alternate now includes it.

## [1.15.0] - 2026-11-18

### Added

- **`MarkdownService::EVENT_INCLUDE_ENTRY`**, an event a module can use to exclude individual entries by its own rules, such as a lightswitch field or a page whose `noindex` is set in a template. An excluded entry is treated like a `noindex` one: left out of `/llms.txt` and listing pages, a 404 at its `.md` URL, and no Markdown alternate advertised. See [Excluding individual entries](https://github.com/johnfmorton/craft-llm-ready/blob/main/DOCUMENTATION.md#excluding-individual-entries). ([#51](https://github.com/johnfmorton/craft-llm-ready/issues/51))

## [1.14.1] - 2026-11-12

### Fixed

- Craft 6: the Requests Over Time chart on the analytics dashboard was blank. Craft 6's control panel mounts page content after asset scripts run, so the dashboard script now initializes when the chart's canvas appears (and again if it's replaced).

## [1.14.0] - 2026-11-12

### Added

- **Craft CMS 6 support.** LLM Ready now runs on Craft 6 (beta) as well as Craft 5.9.18+, from the same release, through Craft's Yii2 adapter, which it suggests rather than requires so Craft 5 projects are unaffected. See [Craft CMS 6](https://github.com/johnfmorton/craft-llm-ready/blob/main/DOCUMENTATION.md#craft-cms-6) for where things live on Craft 6 (`config/craft/llm-ready.php`, `php artisan craft:llm-ready:...`).
- On Craft 6, Markdown on canonical URLs (content negotiation and user-agent detection) and the `Link` header on HTML pages are served by Laravel middleware. Craft 6 serves pages from Laravel routes, which never fire the Yii event these used on Craft 5, so without it they silently stopped working.

### Fixed

- Craft 6: `/llms.txt`, listing pages, `indexes:regenerate` and the queued rebuild crashed, because Craft 6 element queries' `each()` takes a callback. Queries are now iterated through a helper that uses `lazy()` on Craft 6 and `each()` on Craft 5.
- Craft 6: a missing `.md` URL returned a 500 instead of a 404, because the Yii adapter doesn't convert Yii HTTP exceptions thrown from site URL-rule routes. The plugin throws Symfony HTTP exceptions on Craft 6.
- Craft 6: the settings page crashed on the section type, which is an enum on Craft 6; its override notices now name `config/craft/llm-ready.php`.
- Craft 6: the description fallback ignored Plain Text fields, which aren't instances of `craft\fields\PlainText` there. Field type checks now go through a helper that works on both versions.

## [1.13.0] - 2026-11-09

### Added

- **Flatten Card Links** setting (`flattenCardLinks`), on by default. Listing pages often wrap each card (image, heading, date) in one link, which converted to a multi-line Markdown link with a heading and an image inside it, sometimes with a long `data:` placeholder URI. Each such link is now one line: the heading as the link, and the card's other text, such as the date, as plain text after it. This changes the Markdown of existing sites that have such cards. Links with only inline content, and links whose only content is an image (however it's wrapped), convert as before. Turn the setting off to keep the old output. See "Links that wrap a whole card" in DOCUMENTATION.md.

### Fixed

- Markdown converted from HTML kept HTML entities as literal text: `Planes, Trains &amp; Automobiles`, and `&quot;` in image alt text. The converter escapes `&` in text so the output can't be read as HTML. A Markdown renderer decodes it, but an LLM or any tool reading the raw Markdown saw the entity. Entities are now decoded after conversion, except `&lt;` and `&gt;`, which stay encoded so literal text such as `&lt;div&gt;` doesn't become a tag. Code spans and code blocks are left as they are.

## [1.12.0] - 2026-11-09

### Added

- **Label** column in the per-section settings table. It sets the name a section goes by in `/llms.txt` (its `##` heading), on its listing page (`# Label — Site`), and in each entry's `section:` front matter. Section names are written for content authors, so one like "User Created Pages" can now stay in the control panel without being published. Blank uses the section's name, as before. Labels are per site, like the other section settings, so a multi-site install can translate them. They are stored in project config only when set, so upgrading doesn't add a line to every section's config.

### Fixed

- A section setting that arrives by `project-config/apply` on deploy, such as switching a section off, now refreshes the section's cached Markdown, `/llms.txt`, and its listing page. Before, only saving the settings page did, so a deployed change waited out **Cache TTL**.
- Markdown converted from an entry's HTML could start with `&lt;!\[CDATA\[YII-BLOCK-BODY-BEGIN\]\]&gt;` (and end with `…BODY-END`) when the layout calls `head()`, `beginBody()` or `endBody()`, as standard Craft layouts do. Those are Yii placeholders that only a full page render replaces, and the entry was rendered as a fragment. It is now rendered as a page, so the placeholders are filled in and then removed with the rest of the `<head>` and scripts, and any left over (a `beginBody()` without a page render) are removed before conversion.
  - JS and CSS a template registers (`{% js %}`, `{% css %}`, asset bundles) are now cleared after each entry, rather than piling up on the shared view when several entries render in one process.
  - The entry's template is rendered in site mode explicitly. A console command or queue job starts in control-panel mode, where the site template isn't found, so Markdown built there fell back to the basic title-and-body output.
  - Plugins that hook the end of a page render now run for the `.md` render too. SEOmatic, for example, adds its `Referrer-Policy` and `X-Powered-By` headers to the `.md` response.

## [1.11.0] - 2026-10-14

### Added

- **Entries per Section** setting (`llmsTxtEntryLimit`) for how many of each section's most recent entries `/llms.txt` lists — 50 by default, as before, and `0` lists every entry.
- **Entries per Listing Page** setting (`listingPageEntryLimit`) for how many of a section's most recent entries its listing page (e.g. `/blog.md`) lists — 100 by default, as before, and `0` lists every entry.
- `php craft llm-ready/indexes/regenerate [--site=<handle>]` builds `/llms.txt` and every section listing page ahead of visitors, for a deploy script or after clearing caches.

### Fixed

- `/llms.txt` could time out with a `504` on large sites, because a cache miss built the whole file inside the request, and every entry save caused a miss. Section listing pages (`/blog.md`) had the same problem on a smaller scale. Both are now built in the background. See "How /llms.txt and listing pages are cached" in DOCUMENTATION.md. Thanks to [@tomkiss](https://github.com/tomkiss) for the report ([#46](https://github.com/johnfmorton/craft-llm-ready/issues/46))
  - The last built copy is always served. A queue job builds its replacement when content changes or the copy outlives **Cache TTL**.
  - A burst of saves queues a single rebuild. An entry save only rebuilds `/llms.txt` and its own section's listing page; drafts and revisions don't trigger one.
  - When there is no copy at all, one request builds it. Others wait briefly, then get a `503` with `Retry-After` rather than piling up behind it.
  - An entry that stops being live (disabled, expired, deleted) is removed from the stored copies immediately, not at the next rebuild.
  - A copy left stale for ten minutes (no queue runner, or the job couldn't be queued) is rebuilt by the next request instead of being served indefinitely.
  - The job rereads the plugin's settings from the database each run, so a long-running `queue/listen` worker doesn't build with settings from before a change.
  - With SEOmatic and `seomatic:description`, each entry's meta is resolved once rather than twice.
- Site Title and Site Description templates now see the global sets of the site being built, so a rebuild covering several sites in one process can't hand one site another's values.

## [1.10.0] - 2026-09-19

### Added

- **Excluded Elements** setting. The HTML elements removed during HTML-to-Markdown conversion were a fixed list (`script, style, nav, footer, header, audio, video, iframe, form, svg`); that list is now the default of a setting, editable in the control panel and as `excludeElements` in `config/llm-ready.php`. Articles that use `<header>` for the title block or `<footer>` for a byline keep them by taking those two names out, and elements of your own (`aside`, `dialog`, a custom element) can be added. Comma-separated tag names only, like the two selector settings above it — classes and attributes stay with Exclude Selector, and the field says so when given one. Requested by [@sparkalow](https://github.com/sparkalow) ([#43](https://github.com/johnfmorton/craft-llm-ready/issues/43)).
- **`htmlConverterOptions`** in `config/llm-ready.php` passes any other [league/html-to-markdown option](https://github.com/thephpleague/html-to-markdown#configuration-options) — `list_item_style`, `hard_break`, `use_autolinks`, and the rest — to the converter. It is merged over the plugin's own options, so a key set there wins; a `remove_nodes` key replaces the Excluded Elements list and the settings page says so. Also from [#43](https://github.com/johnfmorton/craft-llm-ready/issues/43).
- A **FAQ** section in DOCUMENTATION.md, starting with the content-extraction questions this setting raises: `body` plus exclusions, Exclude Selector versus Excluded Elements, a missing title block, and automatic conversion versus a dedicated template. AI-INSTALL.md tells agents to compare the first `.md` response with the HTML page and fix a missing title block through Excluded Elements rather than the template.

### Changed

- **Exclude Selector** accepts hyphenated tag names — a custom element such as `newsletter-signup`, alone or as `newsletter-signup.compact` — which it previously skipped with a warning. Its instructions and the Excluded Elements field now both say "remove", so the two settings read as what they are: the same operation on CSS selectors and on tag names respectively.

### Fixed

- AI-INSTALL.md said per-section settings were stored in a plugin database table; they have been in project config (`llm-ready.sectionSettings`) since 1.0.0, and the note now says so.

## [1.9.0] - 2026-09-11

### Added

- **The plugin now detects whether a shared cache sits in front of the site, and says so right where the decision is made.** 1.6.0 turned "AI Bot User-Agent Detection" off by default because it is unsafe behind a caching edge — but left the site owner to work out for themselves which kind of site they have. Most of that evidence is available to the plugin, so it now gathers it in three tiers ([#33](https://github.com/johnfmorton/craft-llm-ready/issues/33)):

  - **Request-header inspection (automatic).** A proxying edge stamps identifying headers on its way to the origin — `CF-Ray` (Cloudflare in proxied mode), `Fastly-Client-IP`, `X-Varnish`, `True-Client-IP` (Akamai), `X-Azure-FDID` (Azure Front Door), `Via`, `Surrogate-Capability`, `CDN-Loop` — and the settings page now reports what it sees, directly below the toggle. This cleanly separates DNS-only Cloudflare (no `CF-*` headers, safe) from orange-cloud proxying (always stamped, unsafe), so a site that is safe today starts warning the moment the proxy is switched on.
  - **In-Craft page-cache inspection (automatic).** Cache headers never reach a page cache running inside Craft, so Blitz's configuration is read directly: a warning when `cacheNonHtmlResponses` is enabled (the documented setting that removes Blitz's incidental protection, see [#30](https://github.com/johnfmorton/craft-llm-ready/issues/30)), an informational note when Blitz is caching HTML.
  - **An active probe (behind a button).** Requests a URL twice with a browser User-Agent — never a bot one, which would push Markdown into the very caches the check exists to protect — and inspects the second response for `Age`, `X-Cache`/`X-Page-Cache: HIT`, or `CF-Cache-Status: HIT`. A hit is proof. Azure Front Door's `X-Cache` vocabulary is read for what it means — `TCP_HIT` is a hit, `TCP_MISS` means the route caches, `CONFIG_NOCACHE` means caching is off on the route serving that URL. The probe defaults to the current site's URL but accepts any URL, which is what bridges the dev/prod gap: the setting is usually decided from a local copy of the site, and pointing the probe at the production URL reads the live edge's response headers from anywhere. The probe also reports page-cache evidence the passive tiers can't see on a remote site: Blitz announcing itself in `X-Powered-By`, an nginx-style `X-Page-Cache` layer, and a `Cache-Control: s-maxage` directive — which only ever addresses shared caches, so its presence means the site is built to have one storing its HTML.

  Results are persisted per `CRAFT_ENVIRONMENT` (in a new `llmready_cache_checks` table — never project config, since environment state must not sync), so the settings page also shows what the last check found in other environments. A new **LLM Ready Cache Check** utility surfaces the same summary where `allowAdminChanges` hides plugin settings — production, typically — and viewing it there is what records that environment's result.

  The wording is deliberately asymmetric. A positive detection is confident: a shared cache is in front, keep the setting off. A negative one only ever says "nothing detected" — an nginx `proxy_cache` or a Varnish configured not to announce itself is invisible to every tier, so the check never claims a site is safe.

  The result is stated where it can't be missed. When evidence is found, the Cache check pane's header becomes a warning banner that names what was found and where ("Shared cache detected on the probed site", "Proxy detected in this environment (dev)") and carries the recommendation itself — keep AI Bot User-Agent Detection off — followed by an "Evidence · N findings" list. A site that runs a page cache or declares its HTML shared-cacheable (`s-maxage`) is reported with the same confidence as a cache hit, since the configuration is the evidence even when two probe requests happen to miss. The pane also says which site each line is about: the passive tier's own note ("this environment: nothing detected") lives in a collapsed "About this environment" disclosure, and outside production that note asks for the production URL, because a CDN or page cache usually exists only there and a local check says little about the live site.

- **Settings overridden in `config/llm-ready.php` are now flagged on the settings page.** Each such field shows "This is being overridden by the `…` setting in config/llm-ready.php" and is disabled, mirroring Craft's treatment of its own config overrides, so nobody flips a switch that has no effect. The config-only bot list options (`botUserAgents`, `excludeBotUserAgents`) are reported under Additional Bot User-Agents, since they change what that field does.
- The shipped `config.php` template and DOCUMENTATION.md now show how to make AI Bot User-Agent Detection follow the environment — on in dev, off behind the production CDN — either from a `.env` variable via `App::parseBooleanEnv()` or with a multi-environment config keyed on `CRAFT_ENVIRONMENT`.
- **Site Title** setting to override the `/llms.txt` H1 heading, which otherwise defaults to the site's name. Like Site Description, a value containing `{` is rendered as a Craft object template with the site as `site`, so `{{ siteInfo.llmTitle }}` hands the heading to content editors and keeps it per site, where a fixed title applies to every site. The result is collapsed to one line, and a template that renders to nothing or throws falls back to the site's name. See "Letting editors manage the site title and description" in DOCUMENTATION.md (the section that covered the description alone). Thanks to [@DigitaleJungle](https://github.com/DigitaleJungle) for the contribution ([#39](https://github.com/johnfmorton/craft-llm-ready/pull/39))

### Changed

- The AI Bot User-Agent Detection field on the settings page is reorganised. Its instructions now carry the warning ("Off by default — and keep it off behind a shared cache or CDN, where cached Markdown can reach real visitors"), the explanation of why sits behind a collapsed "When is it unsafe? (Cloudflare, Fastly, Varnish, Servd…)" disclosure instead of a callout, and the toggle is labelled "Serve Markdown to known AI bots".

## [1.8.0] - 2026-09-10

### Added

- **Site Description** now accepts a Craft object template, the same `{{ ... }}` syntax Title Field and Author Override take, with the site available as `site`. Set it to `{{ craft.entries.section('siteInfo').site(site).one().llmDescription ?? '' }}` (a Single, as entrification produces) or `{{ siteInfo.llmDescription }}` (a global set) and the `/llms.txt` blockquote comes from a field that content editors can edit, outside project config and per site — until now the text lived in plugin settings, which only an admin can change and which are read-only in production under `allowAdminChanges: false`. A value with no `{` is plain text as before, so existing settings are untouched. Rich-text fields are reduced to plain text with paragraph breaks kept, a template that renders to nothing or throws omits the blockquote (with a warning logged for the latter), and the cached file is dropped whenever an entry or global set is saved so edits are live immediately. See "Letting editors manage the site description" in DOCUMENTATION.md. Thanks to [@ssmithGT](https://github.com/ssmithGT) for the request ([#40](https://github.com/johnfmorton/craft-llm-ready/issues/40))

### Changed

- Blank lines in a plain-text Site Description are now collapsed to a single paragraph break, and leading and trailing blank lines are dropped, instead of each producing an empty `>` line.

## [1.7.1] - 2026-09-07

### Added

- The analytics dashboard now warns when requests in the selected range arrived with the User-Agent `Amazon CloudFront`. That is the value CloudFront substitutes for the viewer's header unless the distribution's origin request policy forwards it, so none of those requests can be matched to a bot, and until now they were indistinguishable from any other `direct` traffic. The warning links to a new Troubleshooting entry with the CloudFront fix. Thanks to [@strandofgenius](https://github.com/strandofgenius) for the report ([#36](https://github.com/johnfmorton/craft-llm-ready/issues/36))

### Changed

- Requests carrying the User-Agent `Amazon CloudFront` are logged under that name instead of `direct`, so the bot breakdown shows how much traffic is affected. Rows logged before this release are unchanged.
- DOCUMENTATION.md now explains what the `direct` label covers, and the new Troubleshooting entry for an all-`direct` dashboard covers CloudFront's origin request policy (and why `User-Agent` must stay out of the cache policy), the `Accept` header caveat behind CloudFront, other proxies that rewrite the header, and Blitz's cache generator.

## [1.7.0] - 2026-09-07

### Added

- **Title Field** and **Author Override** now accept Craft object templates — the same `{{ ... }}` syntax as an entry type's Title Format or a section's URI format — with the entry available as `entry`. A value with no `{` behaves exactly as before (a field path for Title Field, a fixed name for Author Override), so existing settings are untouched. This covers the two requests the fixed override added in 1.4.0 couldn't: showing authors in some sections only (`{% if entry.section.handle in ['blog', 'news'] %}{{ entry.authors|map(a => a.fullName ?: a.username)|join(', ') }}{% endif %}`) and combining several fields into one value (`{{ entry.externalAuthors ?: entry.entryAuthors.all()|map(a => a.title)|join(', ') }}`). The result is reduced to plain text and escaped for YAML by the plugin, so the template outputs only the value; a template that throws logs a warning and is treated as empty rather than breaking the response. See "Customizing the title and author" in DOCUMENTATION.md. Thanks to [@Mathew-WD](https://github.com/Mathew-WD) and [@john-henry](https://github.com/john-henry) for the requests ([#6](https://github.com/johnfmorton/craft-llm-ready/issues/6))
- New `MarkdownService::EVENT_DEFINE_FRONT_MATTER` event for modules and plugins. It fires after LLM Ready has resolved its own front matter keys (`title`, `date`, `author`, `canonical_url`, `section`) and before they are written out, carrying the entry, the site and the keys in output order. Handlers can add, change or remove any key: a string becomes a YAML scalar, a list of strings becomes a YAML sequence (an `authors:` list, say), and `null` or an empty value drops the key. See "Extending the front matter from a module" in DOCUMENTATION.md.

### Changed

- Entries with more than one author (Craft 5's multi-author support) now list every author in the front matter, comma-separated in the order they're set on the entry: `author: "Jane Doe, Bob Smith"`. Previously only the primary author was written and co-authors were silently dropped. Single-author entries are unchanged.
- The Description Field, Title Field, Author Override and per-section LLM Template inputs on the settings page now span the full width instead of a fixed 40 characters, so a longer object template or field path is readable while you edit it.
- The `author:` line is now omitted when an Author Override template renders to nothing. A fixed Author Override name and an entry's own author are written exactly as before.

### Fixed

- Front matter values containing a backslash, a newline or a tab are now escaped correctly inside YAML double quotes. Previously a title such as `C:\path` was quoted (because of the colon) but its backslash was left bare, which strict YAML parsers reject. Values starting with `-` are now quoted as well.

## [1.6.1] - 2026-08-12

### Fixed

- SEOmatic sites no longer lose their dynamic meta — breadcrumbs JSON-LD, hreflang `<link>` tags, `sameAs`, the homepage name override, everything SEOmatic's `DynamicMeta` pass adds — on pages rendered while LLM Ready is enabled. Reading an entry's resolved `robots` value for the `noindex` handling introduced in 1.6.0 went through SEOmatic's `previewMetaContainers()`, which is destructive in two ways: it flips SEOmatic into a request-wide "previewing" state that LLM Ready never switched back, and it replaces SEOmatic's already-built meta containers with throwaway preview ones that deliberately omit the dynamic-meta pass. Since the lookup runs just before Craft renders each page (to decide whether to advertise the Markdown alternate), SEOmatic then skipped its own meta-container load for the page and rendered the preview leftovers instead.

  The fix removes the preview from that path entirely. For the entry the current request is rendering — the discovery tag and content-negotiation checks — LLM Ready now triggers the same normal, cached container load SEOmatic's own Twig extension performs and reads `robots` from it: the identical value SEOmatic emits in the page's own robots tag, at zero extra cost, with no state to corrupt. Previews remain only for foreign entries (`/llms.txt` listings, `.md` lookups), where no HTML page render follows, and even there SEOmatic's static state is now saved and restored around the call — mirroring what SEOmatic's own `MetaBundle` does internally — so anything rendered afterwards, such as a 404 template, still gets a normal SEOmatic load. One narrow caveat remains, inherent to SEOmatic's preview API: a foreign-entry preview still rebuilds SEOmatic's container state, so if third-party code both forces SEOmatic to load early *and* renders a page after such a lookup in the same request, that page's dynamic meta can still be stale — a sequence LLM Ready itself never produces. Thanks to [@MGxpwr](https://github.com/MGxpwr) for the report and the diagnosis of the state leak ([#34](https://github.com/johnfmorton/craft-llm-ready/issues/34))

## [1.6.0] - 2026-08-02

### Added

- New "Enable llms.txt" setting (`enableLlmsTxt`, default `true`) — turns off `/llms.txt` and the `/.well-known/llms.txt` redirect without disabling the rest of the plugin, so `.md` URLs, content negotiation and discovery tags keep working. Previously the only way to remove the route was the global `enabled` setting, which took everything else with it. When off, the URL rules are never registered so the paths 404 naturally, the controller actions refuse to run (keeping them unreachable via their `actions/…` URLs), and the home page stops advertising an `llms.txt` alternate — there is no `.md` for the bare home page, so with llms.txt off it has no Markdown alternate to point at. Existing installs are unaffected: the default leaves the route on. Thanks to [@nikolenko-dmitriy](https://github.com/nikolenko-dmitriy) for the request ([#23](https://github.com/johnfmorton/craft-llm-ready/issues/23))

### Changed

- **"AI Bot User-Agent Detection" now defaults to off.** Serving Markdown on the *canonical* URL based on the request's `User-Agent` is what made cache poisoning possible in the first place: the response varies by a header shared caches don't key on, so a bot request could be stored and replayed to real visitors as raw Markdown. Declaring `Vary: User-Agent` is the correct fix on paper but unusable in practice — the header has effectively unbounded cardinality, so honouring it would give every browser build its own cache entry, which is exactly why Cloudflare and others ignore `Vary` for HTML. Cache-correct and cache-efficient can't both hold, so the canonical URL now keeps a single representation by default.

  Crawlers are unaffected in the ways that matter: `/llms.txt` lists every entry's `.md` URL, and every HTML page still carries the `<link rel="alternate">` tag and the `Link` header pointing at its Markdown alternate. Each of those is its own URL whose response never varies, so all of it stays cacheable. `Accept: text/markdown` content negotiation is unchanged and still on.

  **Upgrading from 1.5.x or earlier? Nothing changes automatically — but please make this change yourself.** An upgrade migration writes `enableUserAgentDetection: true` explicitly for any install that was relying on the old default, so the upgrade is behaviour-neutral; if you had already set the value either way, your choice is left alone, and only fresh installs get the new default. The migration deliberately doesn't decide for you: silently switching a working feature off during an upgrade would be its own kind of surprise.

  **Recommended action:** if a CDN or shared cache sits in front of your site — Cloudflare, Fastly, Varnish, or a platform edge such as Servd — go to the plugin settings and turn **AI Bot User-Agent Detection** off. That is the configuration this release steers toward, and it removes the variation behind [#24](https://github.com/johnfmorton/craft-llm-ready/issues/24) rather than only neutralising it with cache headers. Your crawlers keep working through `.md` URLs, `/llms.txt`, and the discovery tag and header. If your site is served straight from its origin with nothing caching in front, leaving it on is fine and costs you nothing. See "Why User-Agent detection is off by default" in DOCUMENTATION.md. Follow-up to the cache-poisoning report in ([#24](https://github.com/johnfmorton/craft-llm-ready/issues/24))

- **Entries marked `noindex` in SEOmatic or Ether SEO are now excluded from all Markdown output.** `noindex` is an explicit "don't surface this URL" signal, so LLM Ready now honours it the way a search engine would: the entry is dropped from `/llms.txt` and listing pages, its `.md` URL returns a 404, its canonical URL stops serving Markdown to AI bots and `Accept: text/markdown` requests, and its HTML page stops advertising a Markdown alternate in both the `<link rel="alternate">` tag and the `Link` header. Live preview is exempt, so authors can still check a `noindex` entry's Markdown from the control panel.

  **Note for existing installs.** This changes output on upgrade. If you run SEOmatic or Ether SEO and have entries marked `noindex` today, those entries will disappear from `/llms.txt` and their `.md` URLs will begin returning 404 as soon as the cached output is rebuilt. That is the intended behaviour — but if you were relying on `noindex` entries staying available as Markdown, review them before upgrading. Sites with neither plugin installed are unaffected, and no lookups run.

  Both `noindex` and `none` count (`none` is shorthand for `noindex, nofollow`); `nofollow`, `noarchive` and `nosnippet` on their own do not. SEOmatic is read through its own resolver, so an entry inheriting `noindex` from its section or global meta bundle counts, not only one with a per-entry override — which means that for SEOmatic sites, building `/llms.txt` now runs SEOmatic's meta-container resolution once per listed entry. Results are memoised per request and `/llms.txt` remains cached for **Cache TTL** seconds, so the cost lands on a cache miss rather than every request. Every lookup fails open: if an SEO plugin's API throws or returns something unexpected, the entry is treated as indexable and a warning is logged. Thanks to [@Mathew-WD](https://github.com/Mathew-WD) for the request ([#19](https://github.com/johnfmorton/craft-llm-ready/issues/19))

- On the sites that deliberately keep canonical-URL User-Agent detection enabled, Markdown on that URL is best-effort behind a shared cache. The Markdown variant is no longer storable, and the HTML variant doesn't declare a `Vary` dependency on `User-Agent`, so an AI bot requesting a page a CDN has already cached as HTML receives that HTML. Nothing is ever served incorrectly; the feature just doesn't fire on a cache hit. Crawlers still reach the Markdown through the explicit `.md` URL and through the `rel="alternate"` discovery tag and `Link` header, none of which are affected — which is the reasoning behind the new default above.

### Fixed

- Markdown served on an entry's canonical URL now sends `Cache-Control: private, no-store` and `Vary: User-Agent, Accept`. The plugin chooses the Markdown representation from the request's `User-Agent` and `Accept` headers, but the response carried no cache directives, so a shared cache keying only on the URL could store the Markdown variant from a single AI-bot request and replay it to every later visitor — real browsers included — until the entry expired. Affected pages rendered as raw Markdown for everyone and then recovered on their own once the cache refreshed, which made the fault look mysterious and location-dependent. Thanks to [@aedan-umd](https://github.com/aedan-umd) for the detailed report and the fix ([#24](https://github.com/johnfmorton/craft-llm-ready/issues/24), [#25](https://github.com/johnfmorton/craft-llm-ready/pull/25)).
- Blitz no longer stores the Markdown served on an entry's canonical URL. `Cache-Control: private, no-store` stops a shared cache sitting in front of the site, but a page cache running *inside* Craft never sees those headers — Blitz decides what to store from the response format and its own URI patterns, and doesn't inspect `Cache-Control` at all. Its default of `cacheNonHtmlResponses = false` happened to spare this response, since it is `FORMAT_RAW` rather than `FORMAT_HTML`, but that protection was incidental: turning that documented Blitz setting on was enough for a single AI-bot request to be stored under the canonical URI and replayed to every later visitor — served as `Content-Type: text/html`, so browsers tried to render the raw Markdown as a page. LLM Ready now opts out through Blitz's own API instead of relying on a header Blitz never reads. `.md` URLs and `/llms.txt` stay fully cacheable, since each is its own URL with a single representation. Found while verifying the fix for ([#24](https://github.com/johnfmorton/craft-llm-ready/issues/24))
- Nested entries no longer take the page down with a `TypeError`. A Matrix entry — and any other field-owned entry — belongs to a field rather than a section, so its `sectionId` is null. Give one its own URI format and template and it becomes routable, at which point the plugin passed that null straight into `isSectionEnabled(int $sectionId)` and fataled. `getSectionConfig()` and `isSectionEnabled()` now accept `?int` and treat a null section as not enabled, since a nested entry has nothing to toggle in the settings UI. The guard covers all four paths that look a section up: the content-negotiation handler, the discovery-tag injector, the `.md` route, and `renderMarkdown()`. Thanks to [@patrikkaprinay](https://github.com/patrikkaprinay) for the report ([#21](https://github.com/johnfmorton/craft-llm-ready/issues/21))
- `/llms.txt` no longer fatals when a live entry in an enabled section has no URL. `Entry::getUrl()` returns null for entries that have no URI — entries used as globals or as structural data — and `formatEntryLink()` handed that null to `rtrim()`, which throws a `TypeError` on PHP 8 before the existing `!$url` guard on the very next line could skip the entry. Thanks to [@S-n-d](https://github.com/S-n-d) for the report and the diagnosis ([#20](https://github.com/johnfmorton/craft-llm-ready/issues/20))
- The analytics dashboard's date-range and site filters now actually filter. The dashboard appended `'?' + params` to an action URL that already carried a query string, so the result held two `?` separators. Which way that broke depended on the install's control-panel URL format: either the request 404'd — and the dashboard then threw a `TypeError` trying to read stats off the failed response — or the `range` value was folded into another parameter's value and silently ignored, so every range returned the same default 30 days of data. The parameters are now passed to `Craft.getActionUrl()`, which merges them correctly for both formats. Thanks to [@markdrzy](https://github.com/markdrzy) for the report ([#22](https://github.com/johnfmorton/craft-llm-ready/issues/22))

## [1.5.3] - 2026-07-09

### Security

_These fixes were surfaced by an independent security review of the plugin. Thank you to the reporter for the careful and well-documented findings._

- The analytics dashboard no longer embeds server-side data into its inline `<script type="application/json">` blocks with an unescaped `json_encode`. A logged `requestPath` containing a literal `</script>` sequence could otherwise close the block and inject arbitrary HTML into the authenticated control panel. The `chartData` and `siteBaseUrl` payloads are now encoded with `JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT`, so HTML-special characters are emitted as `\uXXXX` escapes.
- The analytics data endpoint (`analytics/data`) now validates the `range` parameter against the values the dashboard offers (`7`, `30`, `90`, `all`), falling back to `30` for anything else. Previously an arbitrary integer was passed straight to `DateTime::modify()`, letting a caller push the query's start date far into the past (a full-table scan) or the future (skewed results).
- The `botName` and `requestType` filter parameters on `analytics/data` are now bounded: each comma-separated list is trimmed, de-duplicated and capped at 50 values, and `requestType` is additionally constrained to the known set (`entry`, `llmstxt`, `listing`, `negotiated`). This prevents a caller from forcing a many-thousand-element SQL `IN (...)` clause on every analytics query.
- The dedicated-LLM-template path guard in `MarkdownService` now uses a positive character allowlist (`[A-Za-z0-9_\-./]`) in addition to the existing `..` / leading-`/` checks, rejecting backslash traversal, null bytes and stray percent-encoding rather than relying on a blocklist alone.

## [1.5.2] - 2026-07-08

### Security

- The analytics dashboard's Chart.js library is now bundled with the plugin instead of being loaded from a third-party CDN (`cdn.jsdelivr.net`). The dashboard renders in the authenticated control panel, so a compromised or MITM'd CDN response would have executed with full CP privileges. The vendored copy is pinned to Chart.js 4.4.7.
- The analytics data endpoints are now scoped to the sites the current user is allowed to edit. Previously any user with the "View the analytics dashboard" permission could request analytics for any `siteId`, disclosing request paths and bot activity for sites they otherwise couldn't access. Requests for a non-editable site now return a 403, and the dashboard's site switcher lists only editable sites.

## [1.5.1] - 2026-06-26

### Fixed

- Deleting a site no longer leaves orphaned section settings in project config. The plugin now prunes its `llm-ready.sectionSettings.*.{siteUid}` entries when a site is removed, so a later `project-config/apply` (or a fresh install of the config) no longer aborts referencing a site that no longer exists.
- The project config add/update/remove handlers and the install-time rebuild no longer abort with a `SiteNotFoundException` when a section setting references a missing site. `Sites::getSiteByUid()` throws rather than returning null for an unknown UID, which defeated the existing `=== null` guards; lookups now resolve to null and skip the orphaned entry as intended.
- The install-time rebuild of the section settings table is now best-effort: a single entry that fails to save no longer aborts the plugin install. Failures are logged and skipped, since the table is a cache that the config event listeners repopulate when project config is applied.

## [1.5.0] - 2026-06-12

### Added

- Expanded the built-in AI bot detection list with current crawlers: `Claude-SearchBot` and `Claude-User` (Anthropic), `Perplexity-User` (Perplexity), and `Meta-ExternalAgent`, `Meta-ExternalFetcher`, and `Meta-WebIndexer` (Meta) ([#16](https://github.com/johnfmorton/craft-llm-ready/issues/16))
- New `botUserAgents` config setting — a full replacement for the built-in bot user-agent list, for installs that want complete control. `additionalBotUserAgents` continues to append on top ([#16](https://github.com/johnfmorton/craft-llm-ready/issues/16))
- New `excludeBotUserAgents` config setting — remove specific entries from the effective list (e.g. drop a single default) without re-listing the whole list ([#16](https://github.com/johnfmorton/craft-llm-ready/issues/16))

### Changed

- Removed `Claude-Web` (legacy, not in Anthropic's current crawler docs) and `FacebookBot` (a general crawler, not AI-specific) from the default detection list. Add either back via `additionalBotUserAgents` if you still want it ([#16](https://github.com/johnfmorton/craft-llm-ready/issues/16))
- Removed `Google-Extended` and `Applebot-Extended` from the default list — these are robots.txt opt-out tokens, not request User-Agents, so they never appear in a `User-Agent` header and matching them was a no-op ([#16](https://github.com/johnfmorton/craft-llm-ready/issues/16))

### Documentation

- Brought the `config.php` template fully in sync with the available settings — it now includes `excludeSelector`, `autoInjectLinkHeader`, `titleField`, `authorOverride`, and the analytics options that were added in 1.4.0/1.4.1 but never documented in the template, and the `descriptionField` / `titleField` comments now describe the dot-notation, `()` method-call, Generated Field, and SEOmatic-resolver syntax
- Documented the HTTP `Link` discovery header (Auto-inject Link Header) and the analytics dashboard/purge permissions in `DOCUMENTATION.md`
- Overhauled `AI-INSTALL.md` to match 1.4.0/1.4.1/1.5.0: corrected the minimum Craft version to 5.9.18, added an SEO-plugin detection step (SEOmatic / Ether SEO / SEOmate / SEO Fields) for the Description/Title fields, an analytics setup step, an HTTP `Link` header verification test, and the Exclude Selector / Auto-inject Link Header / Title Field / Author Override settings

## [1.4.1] - 2026-06-09

### Fixed

- Auto-injected `Link` header is now emitted on `HEAD` requests as well as `GET`. Per RFC 9110, a `HEAD` response must carry the same headers as the equivalent `GET`, and some clients (uptime monitors, link checkers, `curl -I`) only issue `HEAD` ([#7](https://github.com/johnfmorton/craft-llm-ready/issues/7))

### Changed

- Bumped minimum Craft CMS to `^5.9.18` (was `^5.5.0`) so consumers no longer install Craft versions affected by [GHSA-gj2p-p9m4-c8gw](https://github.com/advisories/GHSA-gj2p-p9m4-c8gw), [GHSA-qrgm-p9w5-rrfw](https://github.com/advisories/GHSA-qrgm-p9w5-rrfw), and [GHSA-33m5-hqp9-97pw](https://github.com/advisories/GHSA-33m5-hqp9-97pw), all patched in Craft 5.9.18
- Stopped committing `composer.lock` — distributed plugins shouldn't ship lock files, since consumers resolve dependencies against their own. This also clears noise from Dependabot scans of transitive dependencies that don't actually affect consumers

## [1.4.0] - 2026-06-07

### Added

- New "Exclude Selector" setting under Content Extraction — strip decorative or non-content elements (e.g. carousels, `[data-nosnippet]`) from the HTML before Markdown conversion ([#3](https://github.com/johnfmorton/craft-llm-ready/issues/3))
- "Description Field" now supports dot notation for traversing nested fields and sub-objects (e.g. `seo.seoDescription` inside a ContentBlock field, or `seo.description` for an Ether SEO field), `()` method-call syntax (e.g. `metaData.getMetaDescription()` for SEO Fields), and Generated Field handles ([#4](https://github.com/johnfmorton/craft-llm-ready/issues/4))
- Native SEOmatic resolver: set Description Field to `seomatic:description` (or `seomatic:og-description`, `seomatic:twitter-description`) to use SEOmatic's full resolution chain — per-entry override → section default → global default, with Twig token parsing. No Generated Field required
- New "Title Field" front-matter setting — point at any field handle/path to override the front-matter `title:` value, with the same syntax as Description Field. Falls back to the entry's native title when unresolved ([#6](https://github.com/johnfmorton/craft-llm-ready/issues/6))
- New "Author Override" front-matter setting — write a single authoritative author name (e.g., an editorial team) to every entry's front matter instead of leaking individual editor names ([#6](https://github.com/johnfmorton/craft-llm-ready/issues/6))
- New CP dashboard widget — compact summary of last-30-day analytics for the current site (total requests, top bot, top page) with a click-through to the full dashboard. Hidden when analytics are disabled or the user lacks the `llm-ready:viewAnalytics` permission ([#5](https://github.com/johnfmorton/craft-llm-ready/issues/5))
- New "Auto-inject Link Header" setting (default on) — adds an HTTP `Link` response header (RFC 8288) pointing at the Markdown alternate, alongside the existing `<link rel="alternate">` HTML tag. Useful for crawlers that inspect headers without parsing HTML ([#7](https://github.com/johnfmorton/craft-llm-ready/issues/7))
- New `SEO-PLUGINS.md` documenting how to wire LLM Ready into SEOmatic, Ether SEO, SEOmate, and Studio Espresso SEO Fields
- New user permissions under "LLM Ready": "View the analytics dashboard" and the nested "Purge analytics data". Admins have both by default

### Changed

- When "Description Field" is explicitly configured but resolves to an empty value, the entry's description is now omitted rather than silently falling back to auto-extraction from other fields ([#4](https://github.com/johnfmorton/craft-llm-ready/issues/4))

### Security

- Analytics dashboard, JSON data endpoint, and purge action now require the corresponding permission. Previously any CP user could view analytics and trigger a purge. Existing non-admin users will lose access until granted the new permissions

## [1.3.2] - 2026-04-05

### Changed

- Chart legend filtering is now additive — clicking a bot or type shows only that item instead of hiding it; clicking it again shows all
- Clicking a chart legend item now updates the bot breakdown table, request types table, most accessed pages table, and stats cards to reflect the selected filter

## [1.3.1] - 2026-03-27

### Changed

- Chart legend items now show a pointer cursor on hover to indicate they are clickable for toggling datasets

### Added

- Documentation on how to block specific bots via `robots.txt`

## [1.3.0] - 2026-03-27

### Added

- Toggle on the Requests Over Time chart to view stacked breakdowns by bot or by request type

### Fixed

- Strip trailing slash from entry URLs before appending `.md`, preventing broken links like `/about/.md` in `llms.txt` and `<link rel="alternate">` discovery tags
- Homepage discovery `<link>` tag now points to `/llms.txt` instead of the non-existent `/.md`
- Homepage analytics requests are now logged with a meaningful path and displayed as "Homepage" in the analytics dashboard

## [1.2.2] - 2026-03-24

### Fixed

- "Last Seen" dates in the analytics bot breakdown now correctly display in the Craft system timezone instead of UTC

## [1.2.1] - 2026-03-24

### Added

- 301 redirect from `/.well-known/llms.txt` to `/llms.txt` so LLMs checking the RFC 8615 well-known path are directed to the canonical location
- Documentation for the analytics dashboard, including explanations of the four request types (entry, listing, llmstxt, negotiated) and data retention

## [1.2.0] - 2026-03-24

### Added

- Opt-in analytics dashboard tracking AI bot visits to `.md` pages, `/llms.txt`, and content negotiation responses
- Bot breakdown table showing request counts and last-seen timestamps per crawler (GPTBot, ClaudeBot, PerplexityBot, etc.)
- Requests over time bar chart powered by Chart.js with date range filtering (7d / 30d / 90d / all time)
- Most accessed pages table with links to the served Markdown page and entry edit page
- Request type breakdown (entry, llmstxt, listing, negotiated)
- Multi-site support for analytics with site selector
- Configurable data retention period (default 90 days) with manual purge from dashboard
- Console command `llm-ready/analytics/purge` for cron-based data cleanup
- CP section for the analytics dashboard

### Changed

- Analytics dashboard edit links are only shown to users with permission to view the entry
- Use Yii's `registerLinkTag()` for discovery tag injection instead of manual HTML string replacement
- Use Yii's `getAcceptableContentTypes()` for content negotiation instead of manual Accept header parsing
- Use Yii's `Html::decode()` for HTML entity decoding instead of raw `html_entity_decode()`

### Fixed

- Logged-in users without section edit permissions no longer get a 403 error on public `.md` pages

## [1.1.1] - 2026-03-23

### Fixed

- Homepage singles no longer appear in the plugin settings page, since they can't serve `.md` URLs

## [1.1.0] - 2026-03-21

### Added

- Entry descriptions in `/llms.txt` and listing pages — each link now includes a brief description following the llms.txt spec format
- New "Description Field" setting to specify a field handle for entry descriptions (e.g., `summary`, `excerpt`)
- Auto-extract fallback that pulls a description from the first text field when no description field is configured
- Config file support — copy `src/config.php` to `config/llm-ready.php` to manage settings in code instead of the control panel

## [1.0.1] - 2026-03-21

### Fixed

- Homepage singles no longer appear in `/llms.txt` and listing pages with broken `/.md` URLs
- Sections with no listable entries (e.g. homepage singles) no longer show empty headings in `/llms.txt`

## [1.0.0] - 2026-03-21

### Added

- Markdown endpoint via `.md` URL suffix — append `.md` to any entry URL to get a Markdown version
- Content negotiation support — serve Markdown for requests with `Accept: text/markdown` header
- AI bot user-agent detection — automatically serve Markdown to known AI crawlers (GPTBot, ClaudeBot, Amazonbot, PerplexityBot, and others)
- Smart HTML-to-Markdown conversion using [league/html-to-markdown](https://github.com/thephpleague/html-to-markdown) with configurable CSS selectors for content extraction
- Dedicated LLM template support — assign a Twig template per section/site that outputs raw Markdown directly
- Auto-generated `/llms.txt` site index following the [llms.txt specification](https://llmstxt.org/)
- YAML front matter with entry metadata (title, date, author, canonical URL, section)
- Auto-injection of `<link rel="alternate" type="text/markdown">` discovery tags into HTML pages
- Listing page support — append `.md` to a section's base URL for a Markdown list of entries
- Per-section enable/disable control with optional LLM template configuration stored in project config for version control and multi-environment sync
- Markdown response caching via Craft's cache component with automatic invalidation on entry save/delete
- `X-Robots-Tag: noindex` header on Markdown responses to prevent search engine indexing (configurable)
- `Content-Type: text/markdown; charset=utf-8` header with explicit charset to prevent encoding issues
- `Link` canonical header pointing to the HTML version of the page
- Graceful fallback to field-level content extraction when template rendering fails
- Multi-site support with independent settings per section/site combination
- Permission checks on all Markdown endpoints — logged-in users without view permission receive a 403
- Template path traversal protection and XPath injection prevention

[Unreleased]: https://github.com/johnfmorton/craft-llm-ready/compare/v1.16.4...HEAD
[1.16.4]: https://github.com/johnfmorton/craft-llm-ready/compare/v1.16.3...v1.16.4
[1.16.3]: https://github.com/johnfmorton/craft-llm-ready/compare/v1.16.2...v1.16.3
[1.16.2]: https://github.com/johnfmorton/craft-llm-ready/compare/v1.16.1...v1.16.2
[1.16.1]: https://github.com/johnfmorton/craft-llm-ready/compare/v1.16.0...v1.16.1
[1.16.0]: https://github.com/johnfmorton/craft-llm-ready/compare/v1.15.0...v1.16.0
[1.15.0]: https://github.com/johnfmorton/craft-llm-ready/compare/v1.14.1...v1.15.0
[1.14.1]: https://github.com/johnfmorton/craft-llm-ready/compare/v1.14.0...v1.14.1
[1.14.0]: https://github.com/johnfmorton/craft-llm-ready/compare/v1.13.0...v1.14.0
[1.13.0]: https://github.com/johnfmorton/craft-llm-ready/compare/v1.12.0...v1.13.0
[1.12.0]: https://github.com/johnfmorton/craft-llm-ready/compare/v1.11.0...v1.12.0
[1.11.0]: https://github.com/johnfmorton/craft-llm-ready/compare/v1.10.0...v1.11.0
[1.10.0]: https://github.com/johnfmorton/craft-llm-ready/compare/v1.9.0...v1.10.0
[1.9.0]: https://github.com/johnfmorton/craft-llm-ready/compare/v1.8.0...v1.9.0
[1.8.0]: https://github.com/johnfmorton/craft-llm-ready/compare/v1.7.1...v1.8.0
[1.7.1]: https://github.com/johnfmorton/craft-llm-ready/compare/v1.7.0...v1.7.1
[1.7.0]: https://github.com/johnfmorton/craft-llm-ready/compare/v1.6.1...v1.7.0
[1.6.1]: https://github.com/johnfmorton/craft-llm-ready/compare/v1.6.0...v1.6.1
[1.6.0]: https://github.com/johnfmorton/craft-llm-ready/compare/v1.5.3...v1.6.0
[1.5.3]: https://github.com/johnfmorton/craft-llm-ready/compare/v1.5.2...v1.5.3
[1.5.2]: https://github.com/johnfmorton/craft-llm-ready/compare/v1.5.1...v1.5.2
[1.5.1]: https://github.com/johnfmorton/craft-llm-ready/compare/v1.5.0...v1.5.1
[1.5.0]: https://github.com/johnfmorton/craft-llm-ready/compare/v1.4.1...v1.5.0
[1.4.1]: https://github.com/johnfmorton/craft-llm-ready/compare/v1.4.0...v1.4.1
[1.4.0]: https://github.com/johnfmorton/craft-llm-ready/compare/v1.3.2...v1.4.0
[1.3.2]: https://github.com/johnfmorton/craft-llm-ready/compare/v1.3.1...v1.3.2
[1.3.1]: https://github.com/johnfmorton/craft-llm-ready/compare/v1.3.0...v1.3.1
[1.2.2]: https://github.com/johnfmorton/craft-llm-ready/compare/v1.2.1...v1.2.2
[1.2.1]: https://github.com/johnfmorton/craft-llm-ready/compare/v1.2.0...v1.2.1
[1.2.0]: https://github.com/johnfmorton/craft-llm-ready/compare/v1.1.1...v1.2.0
[1.1.1]: https://github.com/johnfmorton/craft-llm-ready/compare/v1.1.0...v1.1.1
[1.1.0]: https://github.com/johnfmorton/craft-llm-ready/compare/v1.0.1...v1.1.0
[1.0.1]: https://github.com/johnfmorton/craft-llm-ready/compare/v1.0.0...v1.0.1
[1.0.0]: https://github.com/johnfmorton/craft-llm-ready/releases/tag/v1.0.0

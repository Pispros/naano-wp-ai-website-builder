=== Naano AI Website Builder ===
Contributors: pispros
Tags: ai, website builder, claude, gemini, page builder
Requires at least: 6.0
Tested up to: 7.0
Requires PHP: 8.1
Stable tag: 3.2.7
License: GPL-2.0-or-later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

An AI-powered section-by-section WordPress website builder using Claude, Gemini, OpenAI, Deepseek or Kimi. Pure PHP — no external backend needed.

== Description ==

**Naano AI Website Builder** generates complete, production-ready websites inside your WordPress dashboard using the AI model of your choice.

You bring your own API key (Claude, Gemini, OpenAI, or Kimi). The plugin does not run any Naano-hosted service: prompts go directly from your server to the LLM provider you selected. See the **External services** section below for the full list of endpoints, what is sent, and provider terms / privacy policies.

**Key highlights:**

* Section-by-section editing with token-optimized payloads (70–90% savings per edit)
* Multi-LLM support: Claude (Anthropic), Gemini (Google), OpenAI, Kimi (Moonshot)
* Screenshot and URL references per section for visual inspiration
* Custom design variables (colors, fonts, brand name, tone)
* Automatic HTML sanitization — scripts and event handlers stripped from every response
* Responsive preview (desktop / tablet / mobile)
* Export as HTML, copy to clipboard, or save as a WordPress draft page
* Pure PHP with cURL — no Node.js, no build step, no webpack
* Upload Agent Skills (.zip with SKILL.md, references, assets) with chunked upload, deterministic + optional AI compilation, native provider skill artifacts on OpenAI and Anthropic only (the only providers with a native skill-artifact API: versioned /v1/skills mounted in every prompt via skill_id + version with mandatory-use instructions), hybrid full-injection fallback on Gemini/Kimi/DeepSeek (no native skill-artifact API), and automatic provider prompt-cache prewarming for token savings across turns

**How it works:**

1. Go to **Naano AI Builder → Settings** and enter your API key.
2. Add optional design variables (brand colors, fonts, tone, etc.).
3. Go to **New Page**, describe your site, select sections, and click **Generate**.
4. Use the section cards to refine individual sections with natural-language instructions.
5. Preview, export, or publish your site.

== Installation ==

1. Upload the `naano-ai-website-builder` folder to `/wp-content/plugins/`.
2. Activate the plugin through the **Plugins** menu in WordPress.
3. Go to **Naano AI Builder → Settings** to configure your API key.

Or use the built-in plugin installer:

1. Go to **Plugins → Add New Plugin → Upload Plugin**.
2. Upload the plugin zip file.
3. Click **Activate Plugin**.

== Frequently Asked Questions ==

= Which LLM providers are supported? =

Claude (Anthropic), Gemini (Google), and Kimi (Moonshot AI). All three use HTTPS cURL calls directly from PHP — no proxy or backend needed.

= Do I need my own API key? =

Yes. The plugin does not include any API keys. You must create an account with your chosen LLM provider and paste your key into the Settings page.

= Is the generated HTML safe to use? =

Every LLM response is passed through `Naano_HTML_Sanitizer::clean()` which strips `<script>` tags, `on*` event attributes, and `javascript:` URIs before the HTML is stored. The output is then stored in `wp_postmeta` and displayed inside a sandboxed iframe in the admin UI.

= How does token optimization work? =

When you edit a single section, only that section's full HTML is included in the payload. All other sections are replaced with 8-character md5 hash placeholders (e.g. `<!-- section:hero type=hero hash=a1b2c3d4 -->`). This reduces payload size by 70–90% compared to sending the entire page.

= Can I use screenshot references? =

Yes. Click the 🖼️ button on any section card to open the WordPress media library. The selected image is resized to a maximum of 1024 × 1024 px and JPEG-encoded at 75% quality before being base64-encoded and sent to the LLM (Claude / Gemini support inline images; Kimi receives a text note).

= Can I rename or rebrand the plugin? =

Yes — see RENAMING.md in the plugin folder for a full guide with automated `sed` / PowerShell commands and a database migration snippet.

= What PHP extensions are required? =

curl, json, gd, dom, and mbstring. The plugin checks for these on activation and shows an admin notice if any are missing.

== Screenshots ==

1. Settings page — configure your API key, provider, and design variables.
2. Generation form — describe your site and select sections.
3. Builder view — section cards with drag-to-reorder.
4. Edit panel — instruction field with screenshot and URL references.
5. Preview modal — responsive desktop / tablet / mobile preview.

== External services ==

This plugin relies on third-party AI services to generate website HTML. It is "bring your own API key" — no calls are made until **you** paste a key into Settings and choose a provider, and your data is sent **directly** from your WordPress server to the provider you selected (no Naano-hosted proxy).

In addition, an optional Firecrawl integration can be enabled to fetch reference URLs you supply in the builder.

For each service below we list: what the service is, what data is sent, when it is sent, and links to that service's terms and privacy policy.

= Anthropic Claude (default LLM provider) =

* What it is and what it is used for: Anthropic's hosted Claude language model. Used to generate the HTML for each website section and, optionally, to rewrite a section based on a user instruction.
* What data is sent: your Anthropic API key (as an HTTP header), the generation prompt assembled by the plugin, the natural-language site description you typed, the list of section types to generate, any custom design variables you saved in Settings (brand name, colors, fonts, tone), the current HTML of the section being edited when you edit one, the URL/notes of any references you attached, and — if you attached a screenshot reference — that image, downscaled to a maximum of 1024 × 1024 px and JPEG-encoded at 75 % quality, base64-encoded inside the request body.
* When it is sent: only when you click **Generate**, **Update section**, **Enhance prompt**, or **Test connection** in the builder UI; and only if Claude is the currently-selected provider.
* Endpoint: https://api.anthropic.com/v1/messages
* Provider: Anthropic, PBC.
* Terms of Service: https://www.anthropic.com/legal/consumer-terms
* Privacy Policy: https://www.anthropic.com/legal/privacy

= Google Gemini (alternate LLM provider) =

* What it is and what it is used for: Google's hosted Gemini language model. Used to generate the HTML for each website section and, optionally, to rewrite a section based on a user instruction.
* What data is sent: your Google API key (as a URL query parameter), the generation prompt, the natural-language site description, the list of section types, any custom design variables you saved in Settings, the current HTML of the section being edited when you edit one, the URL/notes of any references you attached, and — if you attached a screenshot reference — that image, downscaled to a maximum of 1024 × 1024 px and JPEG-encoded at 75 % quality, base64-encoded inside the request body.
* When it is sent: only when you click **Generate**, **Update section**, **Enhance prompt**, or **Test connection** in the builder UI; and only if Gemini is the currently-selected provider.
* Endpoint: https://generativelanguage.googleapis.com/v1beta/models/
* Provider: Google LLC.
* Terms of Service: https://policies.google.com/terms
* Privacy Policy: https://policies.google.com/privacy
* Additional Gemini API terms: https://ai.google.dev/gemini-api/terms

= Moonshot AI Kimi (alternate LLM provider) =

* What it is and what it is used for: Moonshot AI's hosted Kimi language model. Used to generate the HTML for each website section and, optionally, to rewrite a section based on a user instruction.
* What data is sent: your Moonshot API key (as an HTTP Authorization header), the generation prompt, the natural-language site description, the list of section types, any custom design variables you saved in Settings, the current HTML of the section being edited when you edit one, the URL/notes of any references you attached. Screenshot references are sent to Kimi as a text note (the image itself is not uploaded — Kimi does not accept inline images on this endpoint).
* When it is sent: only when you click **Generate**, **Update section**, **Enhance prompt**, or **Test connection** in the builder UI; and only if Kimi is the currently-selected provider.
* Endpoint: https://api.moonshot.cn/v1/chat/completions
* Provider: Moonshot AI (Beijing).
* Terms of Service: https://platform.moonshot.cn/docs/agreement/serviceAgreement
* Privacy Policy: https://platform.moonshot.cn/docs/agreement/privacyPolicy

= OpenAI (alternate LLM provider) =

* What it is and what it is used for: OpenAI's hosted GPT models. Used to generate the HTML for each website section and, optionally, to rewrite a section based on a user instruction.
* What data is sent: your OpenAI API key (as an HTTP Authorization header), the generation prompt, the natural-language site description, the list of section types, any custom design variables you saved in Settings, the current HTML of the section being edited when you edit one, the URL/notes of any references you attached, and — if you attached a screenshot reference — that image, downscaled to a maximum of 1024 × 1024 px and JPEG-encoded at 75 % quality, base64-encoded inside the request body.
* When it is sent: only when you click **Generate**, **Update section**, **Enhance prompt**, or **Test connection** in the builder UI; and only if OpenAI is the currently-selected provider.
* Endpoint: https://api.openai.com/v1/chat/completions
* Provider: OpenAI, L.L.C.
* Terms of Service: https://openai.com/policies/row-terms-of-use/
* Privacy Policy: https://openai.com/policies/row-privacy-policy/

= Firecrawl (optional URL scraper) =

* What it is and what it is used for: Firecrawl is a hosted web-scraping API. The plugin optionally calls it to fetch the readable content of any reference URL you paste in the builder, so the chosen LLM provider can use that page as design / copy inspiration.
* What data is sent: your Firecrawl API key (as an HTTP Authorization header) and the reference URL you typed. No WordPress content, user data, or visitor data is sent.
* When it is sent: only when (a) you paste a reference URL in the builder and (b) you have saved a Firecrawl API key in Settings → Firecrawl. If you leave the Firecrawl key blank, the plugin never contacts Firecrawl. Results are cached locally in a WordPress transient for 90 days so the same URL is not scraped more than once during that window.
* Endpoint: https://api.firecrawl.dev/v2/scrape
* Provider: Firecrawl, Inc.
* Terms of Service: https://www.firecrawl.dev/terms-of-service
* Privacy Policy: https://www.firecrawl.dev/privacy-policy

No data is sent to any of these services without an explicit user action (clicking a builder button while a corresponding API key is configured). The plugin does not phone home, does not collect telemetry, and does not contact any Naano- or developer-controlled server.

== Changelog ==

= 3.2.9 =
* Fixed: published header/mobile JS was disabled by baked-in runtime attributes — publishing serialized the live preview DOM for every section, capturing script-added attributes like `data-menu-bound="true"`; the published script then saw the guard and skipped binding its listeners. The snapshot now only serializes manually edited sections, runtime “guard” attributes are stripped client-side and by the server sanitizer (previously polluted sections self-heal on next Save changes/Publish), and prompts forbid persisting guard state as DOM attributes.
* Changed: version 3.2.9; docs/README/readme/changelog synchronized.

= 3.2.8 =
* Fixed: the HTML sanitizer no longer mangles inline JavaScript — the `on*=` attribute-stripping regex was also matching `<script>` bodies (`const onClick = ...`, `var onlyOne = ...`), truncating generated mobile/tablet navigation toggles; inline scripts are now protected during the regex passes and restored verbatim.
* Changed: version 3.2.8; docs/README/readme/changelog synchronized.

= 3.2.7 =
* Fixed: the LLM no longer refuses to generate the header mobile/tablet navigation JavaScript — the design rules appended `- No JavaScript` to every prompt, overriding the JavaScript policy. Essential interactions are allowed again and a working vanilla JS toggle is REQUIRED for header/navigation sections with a hamburger or mobile/tablet menu (single scoped `<script>` inside the section, before the END marker).
* Fixed: payload compression preserved `<script>` bodies verbatim (whitespace collapsing could break `//` comments, template literals and ASI in edited sections).
* Changed: version 3.2.7; docs/README/readme/changelog synchronized.

= 3.2.6 =
* Fixed: custom-HTML content was rendered as placeholder and overwritten when it contained no visible text/media (embeds, widget containers, styled empty blocks, etc.). Only truly blank HTML or the explicit empty marker now triggers the builder placeholder; any user markup is preserved and saved verbatim.
* Fixed: a custom-HTML section can now be opened in its raw-HTML editor from the section list even when it renders with zero height in the preview.
* Changed: version 3.2.6; docs/README/readme/changelog synchronized.

= 3.2.5 =
* Fixed: empty custom-HTML sections no longer save the preview placeholder (“Cliquez pour éditer le HTML”) as real content — the placeholder is never serialized, the HTML editor self-heals previously corrupted sections, and publishing rewrites them cleanly.
* Fixed: the ♻ recycle and ⧉ duplicate buttons are hidden on section-root wrappers (including custom-HTML blocks) where they had no valid target.
* Changed: version 3.2.5; docs/README/readme/changelog synchronized.

= 3.2.4 =
* Fixed: publishing dropped manual section edits — `naano_save_as_page` rebuilt the page from the stale `_naano_sections` meta whenever sections existed and ignored the current builder state. Publish now persists the full current snapshot (sections in order with their type + Global CSS) atomically before assembling the published HTML, and clears the local “Save changes” counters on success.
* Fixed: “Save changes” now flushes a fresh preview snapshot, sends every section with its `type`, and the save handler preserves it.
* Changed: version 3.2.4; docs/README/readme/changelog synchronized.

= 3.2.3 =
* Fixed: homepage not showing the Naano page — a self-heal on `init` clears `page_for_posts` when it points at the same page as `page_on_front` (WordPress then silently serves the blog posts index at `/`, e.g. the default “Hello world!” post), and `maybe_render_standalone_page()` now also serves the configured Naano static front page on a home-like site-root request, accepts `_naano_page_html` without `_naano_standalone`, and rebuilds missing assembled HTML from the stored sections.
* Fixed: stale homepage cache — publishing a page or setting it as homepage now purges the common page caches (LiteSpeed Cache, WP Rocket, W3 Total Cache, WP Super Cache, SiteGround Optimizer, Kinsta, WP Engine, Pantheon) and the post cache.
* Changed: version 3.2.3; docs/README/readme/changelog synchronized.

= 3.2.2 =
* Fixed: homepage permalink in the Pages list — the static front page now displays the root permalink with a “Homepage” label instead of a slug input, and `naano_update_permalink` accepts an empty slug for `page_on_front` (non-homepage pages still require a slug).
* Changed: version 3.2.2; docs/README/readme/changelog synchronized.

= 3.2.1 =
* Fixed: “Set as homepage” in the Publish modal — uses the authoritative `page_id` returned by `naano_save_as_page` (and updates the local page ID) instead of a potentially stale/zero ID, with error feedback if setting fails.
* Fixed: standalone rendering now supports the WordPress static front page (`is_front_page()` + `page_on_front` fallback), so a Naano page set as homepage is served correctly at `/`.
* Fixed: `naano_set_homepage` validates that the target is a page, publishes it if still draft, and clears `page_for_posts` if it pointed to the same page.
* Changed: version 3.2.1; docs/README/readme/changelog synchronized.

= 3.2.0 =
* Added: native provider skill artifacts — on OpenAI and Anthropic, uploaded skills are packaged as canonical versioned ZIPs and uploaded once to `/v1/skills`; generation/update/refinement calls mount the artifact by `skill_id` + `version` (OpenAI Responses API hosted shell; Anthropic Messages API code-execution container) with very explicit mandatory-use system and per-message instructions.
* Added: blocking artifact errors on OpenAI/Anthropic — generation fails loudly when the required artifact cannot be uploaded; manual “Sync provider skill artifacts” action and artifact status (skill_id/version/error) in the Skills list.
* Changed: Gemini, Kimi and DeepSeek keep the hybrid fallback (full skill injection + mandatory instructions) because they have no native skill artifact API; no active skills keeps the traditional prompt flow unchanged.
* Changed: `enhance_prompt` and skill AI compression remain on the legacy flow.
* Changed: docs/README/readme synchronized; version 3.2.0.

= 3.1.0 =
* Added: full skill injection — when skills are active, the full verbatim text of every skill file (SKILL.md, references, templates, scripts, metadata, licenses…) is injected into the system prompt with deterministic ordering; script/tooling files are reference-only and never executed; binary assets remain URL-only.
* Added: mandatory skill enforcement — the skills block is labeled MANDATORY and every user message includes a MANDATORY SKILL ENFORCEMENT directive whenever a skill is active. Only explicit user content/language instructions may override.
* Added: full-prompt stats/warnings (chars/tokens, >272K-token long-context pricing warning, truncation warning) in the Skills admin list.
* Changed: full prompt safety cap 1,500,000 chars (~375k tokens) via the naano_skill_full_max_chars filter; disable full mode via naano_skill_full_injection to restore compiled core + on-demand reference retrieval.
* Changed: retrieval is skipped in full mode because the whole skill already lives in the cached system prefix.
* Changed: docs/README/readme synchronized; version 3.1.0.

= 3.0.1 =
* Added: non-blocking skill validation warnings (missing SKILL.md, invalid/missing frontmatter name or description, instruction body > 500 lines, condensed body) plus clearer script/tooling warnings.
* Changed: skill limits aligned with common provider conventions — 64 MiB ZIP, 128 MiB uncompressed, 500 files, 25 MiB per file (filterable; new naano_skill_max_file_bytes). `.skill` archives accepted alongside `.zip`.
* Changed: `.mjs`/`.cjs` code files outside technical folders are indexed as retrievable code references; technical folders and executable/tooling extensions stay private and never sent to the LLM.
* Changed: OpenAI requests send a stable prompt_cache_key derived from the static skill prefix/model when skills are active (safe fallback if rejected).
* Changed: Skills settings description now documents expected archive layout, compilation/caching behavior, limits and trusted-sources security warning.

= 3.0.0 =
* Added: Skills tab to upload .zip Agent Skills archives (instructions + references/, scripts/, assets/). SKILL.md is recommended but README.md, instructions.md, guide.md, index.md, main.md or top-level markdown/text files are also detected; YAML frontmatter is optional. Chunked upload supports large archives regardless of server upload limits.
* Added: deterministic skill compilation (safe ZIP validation, markdown cleanup/condensation, reference chunk indexing, asset URL manifest, generic script/boilerplate classification: source-code extensions anywhere plus common technical folders (`scripts/`, `tools/`, `build/`, `tests/`, `fixtures/`…) kept private, standard LICENSE/NOTICE/CHANGELOG/LICENSES ignored, references over 64 KB indexed as outline only) plus optional one-time AI compression.
* Added: skills injected into the system prompt via a cacheable {skills_block}; relevant reference excerpts are retrieved locally and added to user messages. Assets are served by URL, never inlined; scripts are never executed or sent to the LLM.
* Added: provider prompt caching and automatic prewarm after upload — Claude explicit cache_control (1h default TTL), Kimi implicit prompt_cache_options, automatic prefix caching for OpenAI/Gemini/DeepSeek. Manual “Prewarm prompt cache now” button included.
* Changed: version 3.0.0. Without uploaded/active skills the generation flow and prompts are unchanged.

= 2.5.1 =
* Changed: the green ⧉ duplicate button now stacks directly below the ♻ recycle button instead of sitting to its right. The pair remains clamped inside the viewport.

= 2.5.0 =
* Added: an Elementor-style Navigator panel listing every section and its internal element hierarchy. Drag rows to reorder sections or move elements before/after siblings and into compatible containers, including across sections. Changes flow through the same dirty-section / Save changes pipeline.
* Added: navigator iframe bridge messages and a helper-ready signal so the panel refreshes after every preview rebuild.
* Fixed: a stray semicolon that prevented the duplicate (⧉) button CSS from being applied in the preview.

= 2.4.0 =
* Added: a green ⧉ duplicate button next to the ♻ recycle button in the element inspector. It clones the hovered element and inserts the copy right after the original, then marks the section dirty; builder-only attributes and duplicate ids are stripped from the copy.
* Removed: the floating translation language switcher that was injected at the bottom-right of published standalone pages. Translation pages and the builder toolbar switcher are unchanged.

= 2.3.6 =
* Added: LSAPI-compliant tick-based job scheduling system. Each LLM call now runs in its own WP-Cron tick, ensuring compatibility with shared hosting environments that enforce LSAPI_MAX_PROCESS_TIME limits.
* Added: Retry policy for `enhance_prompt` and `update_section` jobs (max 2 attempts) to tolerate transient LSAPI kills.
* Added: Enhanced error handling with tiered recovery — skip failing sections for `generate_site`, retry for single-shot jobs.
* Fixed: State persistence between ticks ensures multi-step jobs survive host kills and resume cleanly.

= 2.3.5 =
* Fixed: Kimi-K3 now correctly uses temperature=1 (Kimi-K2.5 still uses the default 0.6, but cannot be changed).

= 2.3.4 =
* Global CSS is now applied on the very first live-preview render when you open the editor (passed in the localized page data and pre-filled before the first paint), instead of after the first interaction.
* Added French translations for the new JS tab (label, help text, and the syntax-error notice); updated .po/.mo/.pot.
* Cache-bust: NAANO_VERSION bumped so browsers fetch the latest builder.js.

= 2.3.2 =
* New JS tab in the Element Editor, shown only for button-like elements (button, input[button|submit|reset], role="button", or an <a> with a btn/button/cta class). Type JavaScript that becomes the button's click handler on the published page, with `this` bound to the button and `event` available.
* Code is stored on the element as a `data-naano-cust-js` attribute and executed by a regenerated `<script>` binder, mirroring the Custom CSS persistence model; both survive the HTML sanitizer.
* The handler never runs inside the editor preview, and if it throws it calls `event.preventDefault()` so a broken script on a submit button can't navigate the page away.
* The editor validates the JS syntax on Apply and shows the exact error, while still saving.

= 2.3.1 =
* Recycle (♻) button on every hovered element in the live preview — swap an element for a fresh Text or Image widget in one click; AI-generated classes are preserved and the section is marked dirty automatically.

= 2.1.3 =
* Documented all external services (Claude, Gemini, OpenAI, Kimi, Firecrawl) in the readme.
* Moved every inline `<style>` / `<script>` block in admin screens to enqueued CSS/JS files (or `wp_add_inline_style`).
* Removed runtime `ini_set()` calls for `max_execution_time`, `max_input_time`, and `default_socket_timeout`. Only the function-scoped `set_time_limit(0)` remains on the LLM request path.
* Removed the redundant `load_plugin_textdomain()` call (WP 4.6+ auto-loads plugin translations).
* Added explicit nonce + capability verification inside the `register_setting()` sanitize callbacks for `naano_variables` and `naano_languages`.
* Section-save and "save as page" AJAX handlers now run all user-submitted HTML through `Naano_HTML_Sanitizer::clean()` (previously only `<script>` was stripped in the fallback path).
* The page-level Global CSS is now passed through `wp_strip_all_tags()` before storage.
* Updated the Plugin URI to point to the wordpress.org plugin page (the previous GitHub URL returned 404).

= 1.0.0 =
* Initial release.
* Support for Claude, Gemini, and Kimi providers.
* Section-based generation and editing.
* Token-optimized compressed payloads.
* Screenshot and URL references per section.
* Custom design variables.
* HTML sanitization.
* Responsive preview modal.
* Export as HTML, copy to clipboard, save as WP page.
* Conversation history with automatic trimming.

== Upgrade Notice ==

= 2.3.6 =
Adds LSAPI-compliant tick-based job scheduling with retry policies for enhanced reliability on shared hosting. Recommended for everyone.

= 2.3.4 =
Adds a per-button JS tab to the Element Editor and applies your Global CSS the moment the editor opens. Safe, additive update — recommended for everyone.

= 2.1.3 =
Compliance fixes for the WordPress.org plugin review (asset enqueueing, external-service disclosure, sanitization). Recommended for everyone.

= 1.0.0 =
Initial release — no upgrade steps required.

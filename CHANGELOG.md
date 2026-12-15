# Changelog

All notable changes to Naano AI Website Builder are documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.0.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

---

## [3.0.1] - 2026-12-15

### Added

- **Skill validation warnings** — Non-blocking warnings in the Skills list for missing `SKILL.md` (fallback instruction detection used), missing or invalid YAML frontmatter (`name` rules, `description` limits), instruction bodies over 500 lines, condensed instruction bodies, and readable script/tooling warnings.

### Changed

- **Limits aligned with common provider conventions** — Defaults are now 64 MiB ZIP, 128 MiB uncompressed, 500 files and 25 MiB per file (all filterable; new `naano_skill_max_file_bytes` filter). `.skill` archives are accepted alongside `.zip`.
- **Generic code classification** — `.mjs`/`.cjs` files outside technical folders (`scripts/`, `tools/`, `build/`, `tests/`, `fixtures/`…) are now indexed as retrievable code references instead of always being treated as private scripts; technical folders and executable/tooling extensions remain private and never sent to the LLM.
- **OpenAI prompt cache routing** — Stable `prompt_cache_key` derived from the static skill prefix and model when skills are active, with a safe retry without the field if a gateway/legacy model rejects it.
- **Skills settings copy** — The Skills tab description now explains the expected archive layout (standard `SKILL.md` + compatibility fallback), compilation/caching behavior, default limits and a trusted-sources security warning.
- **Documentation** — Limits, validation behavior, filters and version synchronized in `naano-docs.html`, `README.md` and `readme.txt`.

---

## [3.0.0] - 2026-12-15

### Added

- **Skills (Agent Skills ZIP upload)** — New **Settings → Skills** tab to upload `.zip` skill archives with instructions plus optional `references/`, `scripts/`, `library/` and `assets/` folders. Instruction files are detected heuristically: `SKILL.md` is recommended (anywhere in the skill folder), but `README.md`, `instructions.md`, `guide.md`, `index.md`, `main.md`, or top-level markdown/text files also work. YAML frontmatter (`name`/`description`) is optional — the first heading or folder/zip name is used as fallback. Multiple instruction documents or non-resource top-level folders become separate skills automatically.
- **Chunked upload** — Skill archives (e.g. 30+ MB asset packs) are uploaded in chunks through dedicated AJAX endpoints, so they work even when `upload_max_filesize`/`post_max_size` are low on shared hosting.
- **Post-upload compilation** — Each skill is processed once at upload: safe ZIP validation (path traversal, symlinks, zip-bomb limits, forbidden extensions), deterministic instruction cleanup/condensation, reference outline + chunk indexing, asset manifest with public URLs, and generic classification: source-code extensions anywhere (`.mjs`, `.sh`, `.py`, `.php`, …) plus common technical folders (`scripts/`, `tools/`, `build/`, `tests/`, `fixtures/`…) are stored privately and never executed or sent to the LLM; standard boilerplate (`LICENSE`, `NOTICE`, `CHANGELOG`, `LICENSES/`…) is ignored; large reference files (> 64 KB by default) are indexed as outline + summary only (not chunked) to keep retrieval focused. Assets are served by stable URL and never inlined into token-heavy prompts.
- **Optional AI compression** — After deterministic compilation, an optional one-time LLM compression pass (checkbox at upload) distills the skill instructions into a lossless, compact operating manual while preserving rules, constraints, workflows and resource references. Original deterministic core is kept as fallback.
- **Progressive-disclosure emulation** — The compiled skill core + resource index are injected into the system prompt via a new `{skills_block}` placeholder, while relevant reference excerpts are selected locally per request (keyword scoring) and injected into the user message. This preserves the cached system prefix across generation/refinement turns. When no skill is active, prompts and payloads are unchanged.
- **Provider prompt caching + automatic prewarm** — The static system prefix (base prompt + skills + design rules) is sent as a cacheable block when skills are active. Claude uses explicit `cache_control` breakpoints (default 1h TTL, filterable via `naano_skill_cache_ttl`), Kimi uses implicit `prompt_cache_options`, while OpenAI, Gemini and DeepSeek rely on their automatic prefix caches. After upload the provider cache is pre-warmed automatically (Claude `max_tokens: 0` prewarm, lightweight warmup requests for the others), and a manual “Prewarm prompt cache now” button is available in the Skills tab.
- **Skills admin UI** — Skills list with description, token/char stats, reference/asset/script counts, warnings, active toggle, delete, upload progress and cache prewarm status. Includes a manual re-warm button after toggling skills.

### Changed

- **Version 3.0.0** — Plugin header, constant, readme and changelog updated. No breaking changes for sites without uploaded skills: the historical prompt, provider payloads and generation flow are preserved.

---

## [2.5.1] - 2026-11-28

### Changed

- **⧉ duplicate button placement** — The green duplicate button now stacks directly below the ♻ recycle button instead of sitting to its right, matching the requested inspector layout. The pair stays clamped inside the viewport.

---

## [2.5.0] - 2026-11-28

### Added

- **🧭 Navigator panel** — A new Elementor-style floating Navigator lists every section and, on expansion, its internal element hierarchy. Rows are draggable: sections reorder at the page level (same persistence as the sections drawer), while internal elements can be moved before/after siblings or into compatible containers, including across sections. Moves reuse the existing `naano-element-html-updated` flow, so the affected section(s) are marked dirty and committed by **Save changes**. Custom-HTML sections stay atomic and appear as locked leaves.
- **Navigator iframe bridge** — New `naano-navigator-request`, `naano-navigator-tree`, `naano-navigator-select`, and `naano-navigator-move` messages. The preview helper now also emits `naano-helper-ready`, so the panel refreshes automatically after every srcdoc rebuild.
- **Cross-section-safe serialisation** — Element deletion and widget replacement now go through the same artifact-stripping serialiser as other edits, so navigator-assigned `data-naano-el` ids never leak into saved HTML.

### Fixed

- **⧉ duplicate button CSS** — Fixed a stray semicolon that kept the duplicate button's styles out of the injected preview stylesheet.

---

## [2.4.0] - 2026-11-28

### Added

- **⧉ Duplicate button in the element inspector** — Hovering any element in the live preview now shows a green ⧉ button immediately to the right of the ♻ recycle button. Clicking it clones the hovered element and inserts the copy right after the original (sequential next sibling), then marks the section dirty through the existing `naano-element-html-updated` flow. Builder-only attributes (`data-naano-el`, `contenteditable`, hover/selected classes) and duplicated `id`s are stripped from the copy so they never reach the saved HTML. The option is hidden on custom-HTML section wrappers, where cloning would duplicate the section node itself.

### Removed

- **Frontend language switcher widget** — The floating translation switcher that was injected at the bottom-right of published standalone pages has been removed. Translation pages and the builder's toolbar language switcher are unchanged.

---

## [2.3.9] - 2026-09-25

### Fixed

- **Removed icons from buttons** — Removed dashicons from "Create New Page with AI", "Site Configuration", and "Build Your First Page" buttons to fix alignment issues with text.

### Added

- **LSAPI-compliant job scheduling system** — The entire generation system now uses a tick-based approach where each WP-Cron tick executes exactly one LLM call (or setup/persist operations). This ensures compatibility with shared hosting environments that enforce `LSAPI_MAX_PROCESS_TIME` limits (typically 60-300s).
  - `generate_site`: Each section (initial generation + refinement passes) runs in its own tick. Failed sections are recorded and can be retried individually via the UI.
  - `update_section`: Implemented retry policy (max 2 attempts) with persistence of intermediate state between retries.
  - `enhance_prompt`: Implemented retry policy (max 2 attempts) to tolerate transient LSAPI kills during the LLM call.
- **State persistence between ticks** — Multi-step jobs (generate_site, update_section) store their cursor and intermediate data in post meta, surviving host kills and resuming cleanly on the next cron tick.
- **Enhanced error handling** — Added tiered recovery policy:
  - `generate_site`: Skip failing sections and continue with remaining ones.
  - `update_section` / `enhance_prompt`: Retry up to 2 times before marking as error with a clear message.

---

## [2.3.5] - 2026-XX-XX

### Fixed

- **Kimi-K3 temperature fix** — Kimi-K3 now correctly uses `temperature=1` (fixed HTTP 400 error: "invalid temperature: only 1 is allowed for this model"). Kimi-K2.5 still uses the default 0.6 and cannot be changed.

---

## [2.3.4] - 2026-XX-XX

### Added

- **Global CSS applied on editor open** — Your saved Global CSS is now injected into the very first live-preview render (passed in the localized page data and pre-filled before the first paint). Previously it was fetched asynchronously after the first render, leaving the editor briefly un-styled until you touched the field.
- **French translations** — The new JS tab label, its help text, and the syntax-error toast ship translated (`.po`/`.mo`/`.pot` updated).

### Changed

- Cache-bump: `NAANO_VERSION` is now `2.3.4` so WordPress regenerates the asset URL and browsers fetch the new `builder.js`.

---

## [2.3.2] - 2026-XX-XX

### Added

- **JS tab on buttons** — The floating Element Editor gains a contextual **JS** tab, shown only for button-like elements (`<button>`, `<input type="button\|submit\|reset">`, `role="button"`, or an `<a>` whose class contains `btn` / `button` / `cta`). Type raw JavaScript and it becomes the button's click handler **on the published page** — no theme files, no enqueue, no build step. Inside the code, `this` is the button and `event` is the click event.
- **Same persistence model as Custom CSS** — The code is stored verbatim on the element as a `data-naano-cust-js` attribute (single source of truth, auto HTML-escaped), and a generic `<script data-naano-cust-scripts>` block is regenerated at the end of the section. It reads each button's code at click time via `new Function`, so nothing is inlined into the script body (a stray `</script>` can never break out). Both survive the server-side sanitizer, which keeps inline scripts and `data-*` attributes.
- **Never runs in the editor** — A builder flag short-circuits the handler inside the preview iframe, so clicks there keep selecting elements instead of firing your code.
- **Broken code no longer hijacks the page** — If your handler throws (syntax or runtime error), the binder calls `event.preventDefault()` and logs to the console, so a faulty script on a `type="submit"` button can't submit the form and land the visitor on a blank/default template.
- **Syntax checked on Apply** — The editor compiles your code with the same `new Function` the live page uses; on error it shows the exact message in a toast and still saves so you don't lose your work.

---

## [2.3.1] - 2026-XX-XX

### Added

- **♻ Recycle button on every hovered element** — In the live preview iframe (where inspect mode is the default), every element you hover now gets a small amber ♻ button at its top-right corner. Click it to open a widget picker modal and swap the element for a fresh Text or Image widget.
- **Text widget** — Replaces the target element with an editable `<p>` containing `"Texte à éditer…"`. AI-generated class names are preserved so the new paragraph keeps the section's layout context.
- **Image widget** — Opens the WordPress media library immediately. On select, the element is replaced with an `<img>` whose `src` and `alt` come from the attachment. `max-width: 100%` and `height: auto` are applied inline so the image scales correctly.
- **Section is marked dirty automatically** — The replacement triggers the same `naano-element-html-updated` flow as every other DOM mutation, so the toolbar's _Save changes_ button surfaces immediately.
- **No existing behaviour changed** — The section "+" button, click-to-edit inspect mode, contenteditable inline typing, and the floating Element Editor panel all continue to work exactly as before. The recycle button has its own hover scope and z-index.

---

## [1.3.0] - 2026-XX-XX

### Added

- **WP-Cron job runner** — Long generations now run as a chain of single-LLM-call cron ticks, so a 12-section website never trips a shared host's `LSAPI_MAX_PROCESS_TIME` ceiling.
- **Skip-on-fail policy** — If a single section's worker is killed, the runner persists whatever it had, advances the cursor, and continues. The whole job no longer dies on one bad section.
- **Failed sections drawer with Retry** — Recovered sections clear automatically.
- **Click-to-edit by default** — The previous `Inspect Elements` toggle is gone; clicking any element in the live preview opens the floating Element Editor (top-right of the canvas, Elementor-style).
- **Inline text editing** via `contenteditable` — Type directly in the preview to change copy.
- **Link tab** for `<a>` elements (href / target / rel + in-page anchor picker).
- **Classes tab** — Add or replace user CSS classes; AI classes are preserved.
- **Save changes vs Publish** — Manual edits are stored as a draft via the new orange `Save changes` button; `Publish` is its own action.
- **Global CSS textarea** in the drawer, persisted alongside section edits.
- **Body-margin reset** — `html, body { margin: 0; padding: 0 }` is injected into both the live preview and the published page so AI-generated sections sit flush with the page edges.
- **Recovery UI on errors** — When a job ends in error or polling times out, the builder still loads the sections that were already persisted in the DB.
- **OpenAI / GPT-5.x adapter** with `reasoning_effort: none` to keep tokens flowing within shared-host execution windows.

---

## Format note

Each entry includes:

- **Added** — New features
- **Changed** — Behavior or UX changes
- **Fixed** — Bug fixes
- **Removed** — Deprecated features removed

<?php
/**
 * Skill Compiler – parses, compresses, indexes and retrieves uploaded skills.
 *
 * A "skill" follows the Agent Skills layout: a directory containing a
 * SKILL.md file (YAML frontmatter + markdown instructions) plus optional
 * references/, scripts/ and assets/ folders.
 *
 * This class performs the deterministic half of the post-upload pipeline:
 *  - extraction of metadata (name / description)
 *  - conservative markdown cleanup (no semantic rewriting)
 *  - optional condensation when the instructions exceed the prompt budget
 *  - chunking + outline generation for reference files
 *  - local keyword retrieval used to inject only the relevant excerpts into
 *    per-request user messages (preserving the cached system prefix).
 *
 * @package NaanoAIWebsiteBuilder
 */

if (!defined("ABSPATH")) {
    exit();
}

/**
 * Deterministic skill content processor.
 */
class Naano_Skill_Compiler
{
    /** @var string[] Extensions treated as static assets (served by URL, never inlined). */
    public const ASSET_EXTENSIONS = [
        "png",
        "jpg",
        "jpeg",
        "gif",
        "webp",
        "avif",
        "svg",
        "ico",
        "woff",
        "woff2",
        "ttf",
        "otf",
        "eot",
        "mp4",
        "webm",
        "ogg",
        "mp3",
        "wav",
    ];

    /** @var string[] Extensions that are publicly servable (safe static assets). */
    public const PUBLIC_ASSET_EXTENSIONS = [
        "png",
        "jpg",
        "jpeg",
        "gif",
        "webp",
        "avif",
        "svg",
        "ico",
        "woff",
        "woff2",
        "ttf",
        "otf",
        "eot",
    ];

    /** @var string[] Extensions treated as executable scripts (never injected). */
    public const SCRIPT_EXTENSIONS = [
        "php",
        "phtml",
        "py",
        "sh",
        "bash",
        "zsh",
        "rb",
        "pl",
        "ps1",
        "bat",
        "cmd",
        "exe",
        "dll",
        "so",
        "jar",
        "go",
        "rs",
        "c",
        "cpp",
        "h",
        "hpp",
        "java",
        "kt",
        "swift",
    ];

    /** @var string[] Extensions treated as retrievable text resources. */
    public const TEXT_EXTENSIONS = [
        "md",
        "markdown",
        "txt",
        "json",
        "yaml",
        "yml",
        "css",
        "scss",
        "sass",
        "less",
        "js",
        "jsx",
        "ts",
        "tsx",
        "mjs",
        "cjs",
        "html",
        "htm",
        "xml",
        "csv",
    ];

    /** @var string[] Extensions that should never be extracted at all. */
    public const FORBIDDEN_EXTENSIONS = [
        "php",
        "phtml",
        "phps",
        "phar",
        "pht",
        "shtml",
        "cgi",
        "asp",
        "aspx",
        "jsp",
        "htaccess",
        "htpasswd",
    ];

    /** @var string[] Basic stopwords ignored during local retrieval. */
    private const STOPWORDS = [
        "the",
        "and",
        "for",
        "with",
        "that",
        "this",
        "from",
        "your",
        "you",
        "are",
        "was",
        "were",
        "into",
        "use",
        "using",
        "when",
        "then",
        "than",
        "will",
        "must",
        "should",
        "can",
        "may",
        "not",
        "but",
        "all",
        "any",
        "each",
        "every",
        "les",
        "des",
        "une",
        "dans",
        "pour",
        "avec",
        "sur",
        "par",
        "est",
        "sont",
        "que",
        "qui",
        "pas",
        "plus",
        "tout",
        "tous",
        "toute",
        "toutes",
        "aux",
        "ces",
        "cette",
        "comme",
        "mais",
        "ou",
        "et",
        "un",
        "le",
        "la",
        "de",
        "du",
    ];

    /**
     * Rough token estimate (4 characters per token).
     */
    public static function estimate_tokens(string $text): int
    {
        return (int) ceil(strlen($text) / 4);
    }

    /**
     * List all files in a directory as relative-path => size, sorted.
     *
     * @return array<string,int>
     */
    private static function list_relative_files(string $dir): array
    {
        $files = [];
        if (!is_dir($dir)) {
            return $files;
        }
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
        );
        foreach ($iterator as $file) {
            if (!$file instanceof SplFileInfo || !$file->isFile()) {
                continue;
            }
            $full = $file->getPathname();
            $rel = ltrim(
                str_replace("\\", "/", substr($full, strlen($dir))),
                "/",
            );
            if ($rel === "") {
                continue;
            }
            $files[$rel] = (int) $file->getSize();
        }
        ksort($files);
        return $files;
    }

    /**
     * Find the instruction files for a skill directory.
     *
     * Priority:
     *   1. SKILL.md (case-insensitive, anywhere; shallowest wins)
     *   2. README / instructions / guide / index / main in md or txt
     *   3. other top-level markdown/text files
     *   4. shallowest markdown/text file anywhere
     *
     * @return string[] Relative paths sorted by priority.
     */
    public static function find_instruction_files(string $skill_dir): array
    {
        $files = self::list_relative_files($skill_dir);
        if (empty($files)) {
            return [];
        }
        $paths = array_keys($files);

        $skill_md = [];
        foreach ($paths as $rel) {
            if (strtolower(basename($rel)) === "skill.md") {
                $skill_md[] = (string) $rel;
            }
        }
        if (!empty($skill_md)) {
            return [self::pick_shallowest($skill_md)];
        }

        $preferred_names = [
            "readme.md",
            "instructions.md",
            "instruction.md",
            "guide.md",
            "index.md",
            "main.md",
            "skill.txt",
            "readme.txt",
            "instructions.txt",
            "instruction.txt",
            "guide.txt",
        ];
        $preferred = [];
        foreach ($paths as $rel) {
            if (in_array(strtolower(basename($rel)), $preferred_names, true)) {
                $preferred[] = (string) $rel;
            }
        }
        if (!empty($preferred)) {
            usort($preferred, static function ($a, $b) {
                $da = substr_count($a, "/");
                $db = substr_count($b, "/");
                if ($da === $db) {
                    return strcmp($a, $b);
                }
                return $da <=> $db;
            });
            $min_depth = substr_count($preferred[0], "/");
            return array_values(
                array_filter($preferred, static function ($rel) use ($min_depth) {
                    return substr_count($rel, "/") === $min_depth;
                }),
            );
        }

        $excluded_names = [
            "license.md",
            "licence.md",
            "changelog.md",
            "contributing.md",
            "code_of_conduct.md",
            "authors.md",
            "notice.md",
        ];
        $top_level = [];
        foreach ($paths as $rel) {
            if (substr_count($rel, "/") > 0) {
                continue;
            }
            $ext = strtolower(pathinfo($rel, PATHINFO_EXTENSION));
            $base = strtolower(basename($rel));
            if (
                in_array($ext, ["md", "markdown", "txt"], true) &&
                !in_array($base, $excluded_names, true)
            ) {
                $top_level[] = (string) $rel;
            }
        }
        if (!empty($top_level)) {
            sort($top_level);
            return $top_level;
        }

        $any = [];
        foreach ($paths as $rel) {
            $ext = strtolower(pathinfo($rel, PATHINFO_EXTENSION));
            if (in_array($ext, ["md", "markdown", "txt"], true)) {
                $any[] = (string) $rel;
            }
        }
        if (!empty($any)) {
            return [self::pick_shallowest($any)];
        }
        return [];
    }

    /**
     * Pick the shallowest (then alphabetically first) path.
     *
     * @param string[] $paths
     */
    private static function pick_shallowest(array $paths): string
    {
        usort($paths, static function ($a, $b) {
            $da = substr_count($a, "/");
            $db = substr_count($b, "/");
            if ($da !== $db) {
                return $da <=> $db;
            }
            return strcmp($a, $b);
        });
        return (string) ($paths[0] ?? "");
    }

    /**
     * Parse YAML frontmatter from a markdown document.
     *
     * Supports single-line scalars as well as simple "|" / ">" multi-line
     * values. Any non-supported YAML is ignored gracefully.
     *
     * @return array{meta:array{name:string,description:string},body:string}
     */
    public static function parse_frontmatter(string $markdown): array
    {
        $markdown = preg_replace('/^\xEF\xBB\xBF/', "", $markdown);
        $meta = ["name" => "", "description" => ""];
        $body = (string) $markdown;

        if (
            !preg_match(
                '/^---\s*\r?\n(.*?)\r?\n---\s*(?:\r?\n|$)/s',
                (string) $markdown,
                $match,
            )
        ) {
            return ["meta" => $meta, "body" => $body];
        }

        $front = $match[1];
        $body = substr((string) $markdown, strlen($match[0]));

        $lines = preg_split('/\r?\n/', $front);
        $count = is_array($lines) ? count($lines) : 0;

        for ($i = 0; $i < $count; $i++) {
            $line = (string) $lines[$i];
            if (
                !preg_match(
                    '/^([A-Za-z0-9_-]+)\s*:\s*(.*)$/',
                    $line,
                    $kv,
                )
            ) {
                continue;
            }

            $key = strtolower($kv[1]);
            if ($key !== "name" && $key !== "description") {
                continue;
            }

            $value = trim($kv[2]);
            if (
                $value === "|" ||
                $value === ">" ||
                $value === "|-" ||
                $value === ">-" ||
                $value === ""
            ) {
                $fold = $value === ">" || $value === ">-";
                $parts = [];
                while ($i + 1 < $count) {
                    $next = (string) $lines[$i + 1];
                    if ($next !== "" && $next[0] !== " " && $next[0] !== "\t") {
                        break;
                    }
                    $i++;
                    $parts[] = trim($next);
                }
                $value = $fold
                    ? trim(implode(" ", $parts))
                    : trim(implode("\n", $parts));
            } else {
                if (
                    strlen($value) >= 2 &&
                    $value[0] === '"' &&
                    substr($value, -1) === '"'
                ) {
                    $value = stripcslashes(substr($value, 1, -1));
                } elseif (
                    strlen($value) >= 2 &&
                    $value[0] === "'" &&
                    substr($value, -1) === "'"
                ) {
                    $value = str_replace("''", "'", substr($value, 1, -1));
                }
            }

            $meta[$key] = trim((string) $value);
        }

        return ["meta" => $meta, "body" => $body];
    }

    /**
     * Conservative deterministic markdown cleanup.
     *
     * Removes things that purely waste tokens (HTML comments, embedded
     * base64 data, trailing whitespace, excessive blank lines) while
     * preserving every instruction, list and code block.
     */
    public static function clean_markdown(string $markdown): string
    {
        $text = str_replace(["\r\n", "\r"], "\n", $markdown);
        $text = (string) preg_replace('/<!--.*?-->/s', "", $text);
        $text = (string) preg_replace(
            '/data:[a-z0-9.+-]+\/[a-z0-9.+-]+;base64,[A-Za-z0-9+\/=]+/i',
            "[embedded data removed]",
            $text,
        );
        $text = (string) preg_replace("/[ \t]+$/m", "", $text);
        $text = (string) preg_replace("/\n{3,}/", "\n\n", $text);
        return trim($text);
    }

    /**
     * Deterministically condense long markdown instructions.
     *
     * Keeps the preamble and, for every heading section, the heading plus
     * its first paragraph (up to a small cap). Full content remains indexed
     * in the chunk store and can be retrieved per request.
     */
    public static function condense_markdown(
        string $markdown,
        int $max_chars,
    ): string {
        if (strlen($markdown) <= $max_chars) {
            return $markdown;
        }

        $lines = explode("\n", $markdown);
        $out = [];
        $length = 0;
        $in_section = false;
        $section_kept_chars = 0;
        $section_cap = 420;

        foreach ($lines as $line) {
            $is_heading = (bool) preg_match('/^#{1,6}\s+/', $line);
            if ($is_heading) {
                $in_section = true;
                $section_kept_chars = 0;
                if ($length + strlen($line) + 1 > $max_chars - 200) {
                    break;
                }
                $out[] = $line;
                $length += strlen($line) + 1;
                continue;
            }

            if (!$in_section) {
                if ($length + strlen($line) + 1 > $max_chars - 200) {
                    break;
                }
                $out[] = $line;
                $length += strlen($line) + 1;
                continue;
            }

            if ($section_kept_chars >= $section_cap) {
                continue;
            }
            if (trim($line) === "" && $section_kept_chars > 0) {
                continue;
            }

            $remaining = $max_chars - 200 - $length;
            if (strlen($line) + 1 > $remaining) {
                break;
            }
            $out[] = $line;
            $length += strlen($line) + 1;
            $section_kept_chars += strlen($line) + 1;
        }

        $assembled = self::clean_markdown(implode("\n", $out));
        $note =
            "\n\n[Note: the full SKILL.md is indexed and relevant sections are injected on demand.]";
        if (strlen($note) + 10 < $max_chars) {
            $assembled .= $note;
        }
        return $assembled;
    }

    /**
     * Split a text document into heading-aware retrieval chunks.
     *
     * @return array<int,array{path:string,heading:string,text:string}>
     */
    public static function split_chunks(
        string $text,
        string $path,
        int $max_chars = 3500,
    ): array {
        $text = self::clean_markdown($text);
        if ($text === "") {
            return [];
        }

        $sections = [];
        $current_heading = "";
        $current_body = [];

        foreach (explode("\n", $text) as $line) {
            if (preg_match('/^(#{1,6})\s+(.+)$/', $line, $m)) {
                if (!empty($current_body)) {
                    $sections[] = [
                        "heading" => $current_heading,
                        "text" => trim(implode("\n", $current_body)),
                    ];
                    $current_body = [];
                }
                $current_heading = trim($line);
                continue;
            }
            $current_body[] = $line;
        }
        if (!empty($current_body)) {
            $sections[] = [
                "heading" => $current_heading,
                "text" => trim(implode("\n", $current_body)),
            ];
        }

        $chunks = [];
        foreach ($sections as $section) {
            $body = (string) $section["text"];
            $heading = (string) $section["heading"];
            if ($body === "" && $heading === "") {
                continue;
            }

            $full = $heading !== "" ? $heading . "\n" . $body : $body;
            if (strlen($full) <= $max_chars) {
                $chunks[] = [
                    "path" => $path,
                    "heading" => $heading,
                    "text" => trim($full),
                ];
                continue;
            }

            $paragraphs = preg_split('/\n{2,}/', $full);
            $buffer = "";
            foreach (is_array($paragraphs) ? $paragraphs : [] as $p) {
                $p = trim((string) $p);
                if ($p === "") {
                    continue;
                }
                if (strlen($buffer) + strlen($p) + 2 > $max_chars && $buffer !== "") {
                    $chunks[] = [
                        "path" => $path,
                        "heading" => $heading,
                        "text" => trim($buffer),
                    ];
                    $buffer = "";
                }
                if (strlen($p) > $max_chars) {
                    $offset = 0;
                    while ($offset < strlen($p)) {
                        $slice = substr($p, $offset, $max_chars);
                        $chunks[] = [
                            "path" => $path,
                            "heading" => $heading,
                            "text" => trim($slice),
                        ];
                        $offset += $max_chars;
                    }
                    continue;
                }
                $buffer .= ($buffer !== "" ? "\n\n" : "") . $p;
            }
            if ($buffer !== "") {
                $chunks[] = [
                    "path" => $path,
                    "heading" => $heading,
                    "text" => trim($buffer),
                ];
            }
        }

        return $chunks;
    }

    /**
     * Build the compiled skill payload from an extracted skill directory.
     *
     * @param string $skill_dir     Directory containing SKILL.md (raw copy).
     * @param array  $assets        Prepared asset manifest entries.
     * @param string $fallback_name Name used when frontmatter has no name.
     * @return array Compiled skill structure.
     */
    public static function build_compiled(
        string $skill_dir,
        array $assets,
        string $fallback_name = "",
    ): array {
        $core_limit = (int) apply_filters(
            "naano_skill_core_max_chars",
            20000,
        );
        if ($core_limit < 2000) {
            $core_limit = 2000;
        }
        $chunk_limit = (int) apply_filters(
            "naano_skill_chunk_max_chars",
            3500,
        );
        if ($chunk_limit < 800) {
            $chunk_limit = 800;
        }
        $max_text_file_bytes = (int) apply_filters(
            "naano_skill_max_text_file_bytes",
            2 * 1024 * 1024,
        );
        $max_chunked_file_bytes = (int) apply_filters(
            "naano_skill_max_chunked_file_bytes",
            65536,
        );
        if ($max_chunked_file_bytes < 4096) {
            $max_chunked_file_bytes = 4096;
        }
        $outline_only_refs = 0;
        $warnings = [];

        $files = self::list_relative_files($skill_dir);
        $total_bytes = array_sum($files);
        $has_skill_md = false;
        foreach (array_keys($files) as $rel) {
            if (strtolower(basename((string) $rel)) === "skill.md") {
                $has_skill_md = true;
                break;
            }
        }

        // Instructions are detected heuristically: SKILL.md is preferred but
        // not required at the root (README.md, instructions.md, guide.md,
        // index.md, main.md, or top-level markdown/text files also work).
        $instruction_files = self::find_instruction_files($skill_dir);
        $instruction_set = array_flip($instruction_files);
        $meta = ["name" => "", "description" => ""];
        $instruction_parts = [];
        $instruction_cleaned = [];

        foreach ($instruction_files as $rel) {
            $raw = @file_get_contents($skill_dir . "/" . $rel);
            if (!is_string($raw)) {
                continue;
            }
            $parsed = self::parse_frontmatter($raw);
            if (
                ($meta["name"] ?? "") === "" &&
                trim((string) ($parsed["meta"]["name"] ?? "")) !== ""
            ) {
                $meta["name"] = $parsed["meta"]["name"];
            }
            if (
                ($meta["description"] ?? "") === "" &&
                trim((string) ($parsed["meta"]["description"] ?? "")) !== ""
            ) {
                $meta["description"] = $parsed["meta"]["description"];
            }
            $clean = self::clean_markdown((string) $parsed["body"]);
            if ($clean !== "") {
                $instruction_parts[] = $clean;
                $instruction_cleaned[$rel] = $clean;
            }
        }
        $skill_md_body = trim(implode("\n\n", $instruction_parts));

        // Non-blocking standards validation warnings.
        if (!$has_skill_md) {
            $warnings[] = "No SKILL.md found; using fallback instruction detection (non-standard Agent Skills layout).";
        }
        $raw_name = trim((string) ($meta["name"] ?? ""));
        $raw_desc = trim((string) ($meta["description"] ?? ""));
        if ($has_skill_md) {
            if ($raw_name === "") {
                $warnings[] = "SKILL.md frontmatter is missing the standard 'name' field.";
            }
            if ($raw_desc === "") {
                $warnings[] = "SKILL.md frontmatter is missing the standard 'description' field.";
            }
        }
        if ($raw_name !== "") {
            if (strlen($raw_name) > 64) {
                $warnings[] = "Frontmatter 'name' exceeds 64 characters.";
            }
            if (!preg_match('/^[a-z0-9-]+$/', $raw_name)) {
                $warnings[] = "Frontmatter 'name' should contain only lowercase letters, numbers and hyphens.";
            }
            if (preg_match('/anthropic|claude/i', $raw_name)) {
                $warnings[] = "Frontmatter 'name' uses a reserved word (anthropic/claude).";
            }
            if (preg_match('/[<>]/', $raw_name)) {
                $warnings[] = "Frontmatter 'name' contains XML-like markup.";
            }
        }
        if ($raw_desc !== "") {
            if (strlen($raw_desc) > 1024) {
                $warnings[] = "Frontmatter 'description' exceeds 1,024 characters.";
            }
            if (preg_match('/[<>]/', $raw_desc)) {
                $warnings[] = "Frontmatter 'description' contains XML-like markup.";
            }
        }
        $instruction_lines = $skill_md_body === ""
            ? 0
            : substr_count($skill_md_body, "\n") + 1;
        if ($instruction_lines > 500) {
            $warnings[] = sprintf(
                "Instruction body is %d lines (best practice: under 500); consider splitting details into references.",
                $instruction_lines,
            );
        }

        $name = trim((string) ($meta["name"] ?? ""));
        if ($name === "" && preg_match('/^#\s+(.+)$/m', $skill_md_body, $hm)) {
            $name = trim((string) $hm[1]);
        }
        if ($name === "") {
            $name = trim($fallback_name);
        }
        if ($name === "") {
            $name = "Skill";
        }
        $description = trim((string) ($meta["description"] ?? ""));
        if ($description === "") {
            $desc_source = (string) preg_replace(
                '/^(#{1,6})\s+.*$/m',
                "",
                $skill_md_body,
            );
            $first = trim((string) preg_replace('/\s+/', " ", $desc_source));
            if (strlen($first) > 240) {
                $first = substr($first, 0, 237) . "...";
            }
            $description = $first;
        }

        $core = $skill_md_body;
        $chunks = [];
        if (strlen($core) > $core_limit) {
            $original_core_len = strlen($core);
            $condensed = self::condense_markdown($core, $core_limit);
            foreach ($instruction_cleaned as $rel => $clean) {
                $chunks = array_merge(
                    $chunks,
                    self::split_chunks($clean, (string) $rel, $chunk_limit),
                );
            }
            $core = $condensed;
            $warnings[] = sprintf(
                "Instructions exceeded %d characters and were condensed (%d → %d chars); full sections remain retrievable.",
                $core_limit,
                $original_core_len,
                strlen($core),
            );
        }

        $references = [];
        $scripts = [];
        $ignored = 0;

        foreach ($files as $rel => $size) {
            if (isset($instruction_set[$rel])) {
                continue;
            }
            $ext = strtolower(pathinfo($rel, PATHINFO_EXTENSION));
            $rel_lower = strtolower((string) $rel);
            $base_lower = strtolower(basename((string) $rel));

            if (in_array($ext, self::ASSET_EXTENSIONS, true)) {
                continue; // Tracked via the asset manifest.
            }

            // Standard repository boilerplate never helps the model.
            $is_boilerplate =
                preg_match(
                    '#(^|/)(licenses?|licences?|notice|copying|patents?)/#',
                    $rel_lower,
                ) === 1 ||
                preg_match(
                    '/^(license|licence|notice|changelog|contributing|code[_-]of[_-]conduct|authors|security|copying|patents?)(\..*)?$/',
                    $base_lower,
                ) === 1;
            if ($is_boilerplate) {
                $ignored++;
                continue;
            }

            // Generic code/script classification: source-code extensions
            // anywhere, plus common technical/tooling folders regardless of
            // how the skill author named the structure.
            $in_technical_dir =
                preg_match(
                    '#(^|/)(scripts?|tools?|tooling|bin|build|dist|tests?|fixtures?|specs?|__tests__|ci|\.github|\.gitlab|node_modules|vendor)(/|$)#',
                    $rel_lower,
                ) === 1;
            if (
                $in_technical_dir ||
                in_array($ext, self::SCRIPT_EXTENSIONS, true)
            ) {
                $scripts[] = ["path" => $rel, "bytes" => $size];
                continue;
            }
            if (!in_array($ext, self::TEXT_EXTENSIONS, true)) {
                $ignored++;
                continue;
            }
            if ($size > $max_text_file_bytes) {
                $ignored++;
                continue;
            }

            $is_outline_only = $size > $max_chunked_file_bytes;
            $read_length = $is_outline_only
                ? min($size, 16384)
                : $size;
            $content = @file_get_contents(
                $skill_dir . "/" . $rel,
                false,
                null,
                0,
                $read_length,
            );
            if (!is_string($content)) {
                $ignored++;
                continue;
            }
            $valid_utf8 = function_exists("mb_check_encoding")
                ? mb_check_encoding($content, "UTF-8")
                : preg_match("//u", $content) === 1;
            if (!$valid_utf8) {
                $ignored++;
                continue;
            }
            $cleaned = self::clean_markdown($content);
            if ($cleaned === "") {
                continue;
            }

            $headings = [];
            if (preg_match_all('/^(#{1,6})\s+(.+)$/m', $cleaned, $hm)) {
                foreach (array_slice($hm[0], 0, 12) as $h) {
                    $headings[] = trim((string) $h);
                }
            }
            $summary_source = trim(
                (string) preg_replace('/^(#{1,6})\s+.*$/m', "", $cleaned),
            );
            if (in_array($ext, ["html", "htm"], true)) {
                $summary_source = strip_tags($summary_source);
            }
            $summary = trim((string) preg_replace('/\s+/', " ", $summary_source));
            if (strlen($summary) > 240) {
                $summary = substr($summary, 0, 237) . "...";
            }

            $reference = [
                "path" => $rel,
                "type" => $ext,
                "bytes" => $size,
                "chars" => $is_outline_only ? $size : strlen($cleaned),
                "tokens_est" => $is_outline_only
                    ? (int) ceil($size / 4)
                    : self::estimate_tokens($cleaned),
                "headings" => $headings,
                "summary" => $summary,
            ];
            if ($is_outline_only) {
                $reference["indexed"] = "outline";
                $outline_only_refs++;
            }
            $references[] = $reference;

            if (!$is_outline_only) {
                $chunks = array_merge(
                    $chunks,
                    self::split_chunks($cleaned, $rel, $chunk_limit),
                );
            }
        }

        $script_bytes = 0;
        foreach ($scripts as $script) {
            $script_bytes += (int) ($script["bytes"] ?? 0);
        }

        if (!empty($scripts)) {
            $warnings[] = sprintf(
                "%d script/tooling file(s) (%s) are stored privately and never executed; in full-injection mode they are included as reference-only text and must not be run.",
                count($scripts),
                size_format(max(1, $script_bytes)),
            );
        }
        if (!empty($assets)) {
            $warnings[] = sprintf(
                "%d asset(s) are served by URL and never inlined into the prompt.",
                count($assets),
            );
        }
        if ($ignored > 0) {
            $warnings[] = sprintf(
                "%d non-instruction or unsupported file(s) were ignored.",
                $ignored,
            );
        }
        if ($outline_only_refs > 0) {
            $warnings[] = sprintf(
                "%d large reference file(s) were indexed as outline only (not chunked for retrieval).",
                $outline_only_refs,
            );
        }
        if (trim($core) === "") {
            $warnings[] = "No instruction file (SKILL.md, README.md, instructions.md…) was found in this skill.";
        }

        $compiled_chars = strlen($core);
        return [
            "schema" => 1,
            "meta" => [
                "name" => $name,
                "description" => $description,
            ],
            "core" => $core,
            "core_ai" => "",
            "core_source" => "deterministic",
            "index" => [
                "references" => $references,
                "assets" => array_values($assets),
                "scripts" => $scripts,
                "ignored" => $ignored,
                "warnings" => $warnings,
            ],
            "chunks" => $chunks,
            "stats" => [
                "files" => count($files),
                "source_bytes" => $total_bytes,
                "instruction_chars" => strlen($skill_md_body),
                "compiled_chars" => $compiled_chars,
                "tokens_estimate" => self::estimate_tokens($core),
                "references" => count($references),
                "chunks" => count($chunks),
                "assets" => count($assets),
                "scripts" => count($scripts),
                "ignored" => $ignored,
            ],
        ];
    }

    /**
     * Retrieve the most relevant chunks across active compiled skills.
     *
     * @param array<int,array{skill_name:string,compiled:array}> $skills
     * @param string                                             $query
     * @param int                                                $budget_chars
     */
    public static function build_retrieval_context(
        array $skills,
        string $query,
        int $budget_chars = 12000,
    ): string {
        $query = trim($query);
        if ($query === "" || empty($skills) || $budget_chars < 400) {
            return "";
        }

        $terms = self::tokenize($query);
        if (empty($terms)) {
            return "";
        }

        $candidates = [];
        foreach ($skills as $skill) {
            $skill_name = (string) ($skill["skill_name"] ?? "");
            $chunks = $skill["compiled"]["chunks"] ?? [];
            if (!is_array($chunks)) {
                continue;
            }
            foreach ($chunks as $chunk) {
                $text = (string) ($chunk["text"] ?? "");
                if ($text === "") {
                    continue;
                }
                $heading = (string) ($chunk["heading"] ?? "");
                $lower_text = self::lower($text);
                $lower_heading = self::lower($heading);
                $score = 0;
                foreach ($terms as $term => $weight) {
                    $count = function_exists("mb_substr_count")
                        ? mb_substr_count($lower_text, $term)
                        : substr_count($lower_text, $term);
                    if ($count > 0) {
                        $score += min(4, $count) * $weight;
                    }
                    $heading_pos = function_exists("mb_strpos")
                        ? mb_strpos($lower_heading, $term)
                        : strpos($lower_heading, $term);
                    if ($lower_heading !== "" && $heading_pos !== false) {
                        $score += 3 * $weight;
                    }
                }
                if ($score <= 0) {
                    continue;
                }
                $candidates[] = [
                    "skill" => $skill_name,
                    "path" => (string) ($chunk["path"] ?? ""),
                    "heading" => $heading,
                    "text" => $text,
                    "score" => $score,
                ];
            }
        }

        if (empty($candidates)) {
            return "";
        }

        usort($candidates, static function ($a, $b) {
            if ($a["score"] === $b["score"]) {
                return strcmp((string) $a["path"], (string) $b["path"]);
            }
            return $b["score"] <=> $a["score"];
        });

        $lines = [
            "════════════════════════════════",
            "SKILL REFERENCE EXCERPTS",
            "════════════════════════════════",
            "",
            "Relevant excerpts from the active skills. Follow these instructions and patterns when they apply to the task.",
            "",
        ];
        $header_chars = strlen(implode("\n", $lines));
        $used = $header_chars;
        $added = 0;
        $seen = [];

        foreach ($candidates as $candidate) {
            $key = $candidate["skill"] . "|" . $candidate["path"] . "|" . $candidate["heading"];
            if (isset($seen[$key])) {
                continue;
            }
            $block = "### " . $candidate["skill"];
            if ($candidate["path"] !== "") {
                $block .= " — " . $candidate["path"];
            }
            if ($candidate["heading"] !== "") {
                $block .= " › " . $candidate["heading"];
            }
            $block .= "\n" . $candidate["text"];
            $remaining = $budget_chars - $used;
            if ($remaining < 250) {
                break;
            }
            if (strlen($block) > $remaining) {
                $block = substr($block, 0, $remaining - 20) . "\n[...truncated...]";
            }
            $lines[] = $block;
            $seen[$key] = true;
            $used += strlen($block) + 2;
            $added++;
            if ($added >= 8) {
                break;
            }
        }

        if ($added === 0) {
            return "";
        }

        return trim(implode("\n\n", $lines));
    }

    /**
     * Tokenize a query into weighted terms.
     *
     * @return array<string,int> term => weight
     */
    private static function tokenize(string $text): array
    {
        $parts = preg_split('/[^\p{L}\p{N}]+/u', self::lower($text));
        $terms = [];
        foreach (is_array($parts) ? $parts : [] as $part) {
            $len = function_exists("mb_strlen")
                ? mb_strlen($part)
                : strlen($part);
            if ($len < 3 || in_array($part, self::STOPWORDS, true)) {
                continue;
            }
            if (ctype_digit($part)) {
                continue;
            }
            $weight = $len >= 6 ? 2 : 1;
            if (!isset($terms[$part]) || $terms[$part] < $weight) {
                $terms[$part] = $weight;
            }
            if (count($terms) >= 60) {
                break;
            }
        }
        return $terms;
    }

    /**
     * Lowercase helper with mbstring fallback.
     */
    private static function lower(string $text): string
    {
        return function_exists("mb_strtolower")
            ? mb_strtolower($text, "UTF-8")
            : strtolower($text);
    }

    /**
     * Strip an optional markdown code fence from an LLM response.
     */
    public static function strip_outer_fences(string $text): string
    {
        $clean = trim($text);
        if (
            preg_match(
                '/^```(?:markdown|md)?\s*\n(.*?)\n```\s*$/is',
                $clean,
                $m,
            )
        ) {
            return trim($m[1]);
        }
        return $clean;
    }
}

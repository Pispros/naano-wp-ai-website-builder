<?php
/**
 * Skills Manager – uploads, stores and exposes Agent Skills to the prompt
 * builder and to the configured LLM provider cache.
 *
 * Storage layout (inside wp-content/uploads):
 *
 *   naano-skills/
 *     _tmp/                      temporary chunk uploads + extraction dirs
 *     {skill-id}/
 *       raw/                     private extracted files (SKILL.md, references, scripts)
 *       public/                  safe static assets served by URL (images, fonts)
 *       compiled.json            compiled core + index + retrieval chunks
 *
 * The option `naano_skills` stores a small manifest:
 *   id => {name, description, enabled, stats, warnings, ...}
 *
 * @package NaanoAIWebsiteBuilder
 */

if (!defined("ABSPATH")) {
    exit();
}

/**
 * Manages uploaded skill packs.
 */
class Naano_Skills_Manager
{
    private const OPTION = "naano_skills";
    private const CACHE_STATUS_OPTION = "naano_skills_cache_status";
    private const MAX_FILES = 500;
    private const DEFAULT_MAX_ZIP_BYTES = 67108864; // 64 MiB
    private const DEFAULT_MAX_UNCOMPRESSED_BYTES = 134217728; // 128 MiB
    private const DEFAULT_MAX_FILE_BYTES = 26214400; // 25 MiB
    private const DEFAULT_CHUNK_BYTES = 1048576; // 1 MB
    private const UPLOAD_TOKEN_TTL = 7200; // 2 hours

    // -------------------------------------------------------------------------
    // Manifest / public helpers
    // -------------------------------------------------------------------------

    /**
     * @return array<string,array<string,mixed>>
     */
    public static function get_skills(): array
    {
        $skills = get_option(self::OPTION, []);
        if (!is_array($skills)) {
            return [];
        }
        $clean = [];
        foreach ($skills as $id => $skill) {
            if (!is_string($id) || !is_array($skill)) {
                continue;
            }
            $clean[$id] = $skill;
        }
        return $clean;
    }

    /**
     * Whether at least one skill is enabled.
     */
    public static function has_enabled_skills(): bool
    {
        foreach (self::get_skills() as $skill) {
            if (!empty($skill["enabled"])) {
                return true;
            }
        }
        return false;
    }

    /**
     * TTL used for provider prompt caching. "1h" is the default because
     * generation jobs span multiple WP-Cron ticks that may be spaced apart.
     */
    public static function cache_ttl(): string
    {
        $ttl = (string) apply_filters("naano_skill_cache_ttl", "1h");
        return in_array($ttl, ["5m", "1h"], true) ? $ttl : "1h";
    }

    /**
     * Whether every text file of each active skill is injected verbatim into
     * the system prompt (default: true). Disable via filter to fall back to the
     * compact compiled core + reference retrieval mode.
     */
    public static function full_injection_enabled(): bool
    {
        return (bool) apply_filters("naano_skill_full_injection", true);
    }

    /**
     * Safety cap (characters) for the full skill injection. Default 1,500,000
     * chars (~375k tokens) covers large skills such as design-taste (~1.2M
     * chars) while bounding context size and cost. Filterable.
     */
    public static function full_max_chars(): int
    {
        $max = (int) apply_filters("naano_skill_full_max_chars", 1500000);
        if ($max < 4000) {
            $max = 4000;
        }
        return $max;
    }

    /**
     * @return array<string,array<string,mixed>> Enabled skills keyed by id.
     */
    public static function get_enabled_skills(): array
    {
        $enabled = [];
        foreach (self::get_skills() as $id => $skill) {
            if (!empty($skill["enabled"])) {
                $enabled[$id] = $skill;
            }
        }
        return $enabled;
    }

    /**
     * Store the provider-side native artifact reference for one skill.
     *
     * @param array<string,mixed> $artifact
     */
    public static function set_skill_artifact(
        string $id,
        string $provider,
        array $artifact,
    ): void {
        $manifest = self::get_skills();
        if (!isset($manifest[$id])) {
            return;
        }
        if (!isset($manifest[$id]["artifacts"]) || !is_array($manifest[$id]["artifacts"])) {
            $manifest[$id]["artifacts"] = [];
        }
        $manifest[$id]["artifacts"][strtolower($provider)] = $artifact;
        self::save_skills($manifest);
    }

    /**
     * @return array<string,mixed>
     */
    public static function get_skill_artifact(string $id, string $provider): array
    {
        $manifest = self::get_skills();
        $provider = strtolower($provider);
        $artifact = $manifest[$id]["artifacts"][$provider] ?? [];
        return is_array($artifact) ? $artifact : [];
    }

    /**
     * Absolute path of a skill's private raw directory.
     */
    public static function get_raw_dir(string $id): string
    {
        return self::skill_dir($id) . "/raw";
    }

    /**
     * Public wrapper around the compiled skill JSON loader.
     *
     * @return array<string,mixed>|null
     */
    public static function get_compiled(string $id): ?array
    {
        return self::load_compiled($id);
    }

    /**
     * Temporary directory used to build native provider artifact ZIPs.
     */
    public static function artifact_temp_dir(): string
    {
        $dir = self::base_dir() . "/_artifacts";
        self::ensure_dir($dir, false);
        return $dir;
    }

    /**
     * Ensure provider artifacts for all active skills and return status for
     * the admin UI / manual sync endpoint.
     *
     * @return array{success:bool,message:string,html?:string,refs?:array}
     */
    public static function sync_artifacts_for_current_provider(): array
    {
        $provider = strtolower((string) get_option("naano_provider", "claude"));
        if (
            !class_exists("Naano_Skill_Artifacts") ||
            !Naano_Skill_Artifacts::supported_provider($provider)
        ) {
            return [
                "success" => false,
                "message" => __(
                    "The active provider does not support native skill artifacts; the hybrid fallback is used for Gemini, Kimi and DeepSeek.",
                    "naano-ai-website-builder",
                ),
                "html" => self::render_admin_list(),
            ];
        }
        if (!self::has_enabled_skills()) {
            return [
                "success" => false,
                "message" => __(
                    "No active skill to sync.",
                    "naano-ai-website-builder",
                ),
                "html" => self::render_admin_list(),
            ];
        }
        try {
            $refs = Naano_Skill_Artifacts::prepare_for_provider($provider);
            if (empty($refs)) {
                return [
                    "success" => false,
                    "message" => __(
                        "No skill artifact could be prepared.",
                        "naano-ai-website-builder",
                    ),
                    "html" => self::render_admin_list(),
                ];
            }
            return [
                "success" => true,
                "message" => sprintf(
                    __(
                        "Synced %1$d skill artifact(s) for %2$s.",
                        "naano-ai-website-builder",
                    ),
                    count($refs),
                    $provider,
                ),
                "refs" => $refs,
                "html" => self::render_admin_list(),
            ];
        } catch (\Throwable $e) {
            return [
                "success" => false,
                "message" => $e->getMessage(),
                "html" => self::render_admin_list(),
            ];
        }
    }

    /**
     * @param array<string,array<string,mixed>> $manifest
     */
    private static function save_skills(array $manifest): void
    {
        update_option(self::OPTION, $manifest);
    }

    public static function get_cache_status(): array
    {
        $status = get_option(self::CACHE_STATUS_OPTION, []);
        return is_array($status) ? $status : [];
    }

    // -------------------------------------------------------------------------
    // Filesystem paths
    // -------------------------------------------------------------------------

    private static function uploads_base(): array
    {
        $upload = wp_upload_dir();
        if (!empty($upload["error"])) {
            throw new RuntimeException(
                esc_html(
                    sprintf(
                        "Uploads directory unavailable: %s",
                        (string) $upload["error"],
                    ),
                ),
            );
        }
        return [
            "basedir" => rtrim((string) $upload["basedir"], "/\\") . "/naano-skills",
            "baseurl" => rtrim((string) $upload["baseurl"], "/") . "/naano-skills",
        ];
    }

    private static function base_dir(): string
    {
        $base = self::uploads_base();
        return $base["basedir"];
    }

    private static function base_url(): string
    {
        $base = self::uploads_base();
        return $base["baseurl"];
    }

    private static function temp_dir(): string
    {
        $dir = self::base_dir() . "/_tmp";
        self::ensure_dir($dir);
        return $dir;
    }

    private static function skill_dir(string $id): string
    {
        return self::base_dir() . "/" . $id;
    }

    private static function ensure_dir(string $dir, bool $index = true): void
    {
        if (!is_dir($dir)) {
            wp_mkdir_p($dir);
        }
        if ($index && is_dir($dir) && !file_exists($dir . "/index.php")) {
            @file_put_contents($dir . "/index.php", "<?php\n// Silence is golden.\n");
        }
    }

    private static function protect_dir(string $dir): void
    {
        self::ensure_dir($dir);
        $htaccess = "Order deny,allow\nDeny from all\n<IfModule mod_authz_core.c>\nRequire all denied\n</IfModule>\n";
        if (!file_exists($dir . "/.htaccess")) {
            @file_put_contents($dir . "/.htaccess", $htaccess);
        }
    }

    private static function delete_directory(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($iterator as $item) {
            if (!$item instanceof SplFileInfo) {
                continue;
            }
            $path = $item->getPathname();
            if ($item->isDir() && !$item->isLink()) {
                @rmdir($path);
            } else {
                wp_delete_file($path);
            }
        }
        @rmdir($dir);
    }

    // -------------------------------------------------------------------------
    // Chunked upload
    // -------------------------------------------------------------------------

    /**
     * Start a chunked upload.
     *
     * @return array{token:string,chunk_size:int,max_bytes:int}
     */
    public static function init_upload(string $filename, int $size): array
    {
        $filename = sanitize_file_name($filename);
        $ext = strtolower(pathinfo($filename, PATHINFO_EXTENSION));
        if (!in_array($ext, ["zip", "skill"], true)) {
            throw new RuntimeException(
                __("Only .zip or .skill archives are supported.", "naano-ai-website-builder"),
            );
        }

        $max_bytes = (int) apply_filters(
            "naano_skill_max_zip_bytes",
            self::DEFAULT_MAX_ZIP_BYTES,
        );
        if ($size <= 0 || $size > $max_bytes) {
            throw new RuntimeException(
                sprintf(
                    __(
                        "The archive size is invalid or exceeds the %s limit.",
                        "naano-ai-website-builder",
                    ),
                    size_format($max_bytes),
                ),
            );
        }

        self::cleanup_stale_uploads();

        $token = wp_generate_uuid4();
        $temp = self::temp_dir();
        $meta_path = $temp . "/" . $token . ".json";
        $part_path = $temp . "/" . $token . ".part";
        @file_put_contents($part_path, "");
        @file_put_contents(
            $meta_path,
            wp_json_encode([
                "filename" => $filename,
                "size" => $size,
                "created" => time(),
            ]),
        );

        $chunk_size = (int) apply_filters(
            "naano_skill_chunk_size",
            self::DEFAULT_CHUNK_BYTES,
        );
        if ($chunk_size < 65536) {
            $chunk_size = 65536;
        }

        return [
            "token" => $token,
            "chunk_size" => $chunk_size,
            "max_bytes" => $max_bytes,
        ];
    }

    /**
     * Append one chunk to a pending upload.
     *
     * @return array{received:int}
     */
    public static function append_chunk(
        string $token,
        int $index,
        string $data,
    ): array {
        if (!preg_match('/^[a-f0-9\-]{36}$/i', $token)) {
            throw new RuntimeException(
                __("Invalid upload token.", "naano-ai-website-builder"),
            );
        }
        $temp = self::temp_dir();
        $meta_path = $temp . "/" . $token . ".json";
        $part_path = $temp . "/" . $token . ".part";
        if (!file_exists($meta_path) || !file_exists($part_path)) {
            throw new RuntimeException(
                __("Upload session not found or expired.", "naano-ai-website-builder"),
            );
        }
        $meta = json_decode((string) file_get_contents($meta_path), true);
        if (!is_array($meta)) {
            throw new RuntimeException(
                __("Upload session is corrupted.", "naano-ai-website-builder"),
            );
        }
        $max_bytes = (int) apply_filters(
            "naano_skill_max_zip_bytes",
            self::DEFAULT_MAX_ZIP_BYTES,
        );
        $current = (int) filesize($part_path);
        if ($current + strlen($data) > $max_bytes) {
            throw new RuntimeException(
                __("Archive exceeds the maximum allowed size.", "naano-ai-website-builder"),
            );
        }
        $written = @file_put_contents($part_path, $data, FILE_APPEND | LOCK_EX);
        if ($written === false) {
            throw new RuntimeException(
                __("Failed to write upload chunk.", "naano-ai-website-builder"),
            );
        }
        return ["received" => $current + strlen($data)];
    }

    /**
     * Finish a chunked upload, validate and process the ZIP archive.
     *
     * @return array{skills:string[],errors:string[],html:string}
     */
    public static function finalize_upload(
        string $token,
        string $filename,
    ): array {
        if (!preg_match('/^[a-f0-9\-]{36}$/i', $token)) {
            throw new RuntimeException(
                __("Invalid upload token.", "naano-ai-website-builder"),
            );
        }
        $temp = self::temp_dir();
        $meta_path = $temp . "/" . $token . ".json";
        $part_path = $temp . "/" . $token . ".part";
        if (!file_exists($meta_path) || !file_exists($part_path)) {
            throw new RuntimeException(
                __("Upload session not found or expired.", "naano-ai-website-builder"),
            );
        }
        $meta = json_decode((string) file_get_contents($meta_path), true);
        if (!is_array($meta)) {
            throw new RuntimeException(
                __("Upload session is corrupted.", "naano-ai-website-builder"),
            );
        }
        $expected = (int) ($meta["size"] ?? 0);
        $actual = (int) filesize($part_path);
        if ($expected > 0 && $actual !== $expected) {
            @unlink($meta_path);
            @unlink($part_path);
            throw new RuntimeException(
                __("Upload is incomplete. Please retry.", "naano-ai-website-builder"),
            );
        }

        $zip_path = $temp . "/" . $token . ".zip";
        if (!@rename($part_path, $zip_path)) {
            throw new RuntimeException(
                __("Could not prepare the uploaded archive.", "naano-ai-website-builder"),
            );
        }
        @unlink($meta_path);

        $name = $filename !== "" ? sanitize_file_name($filename) : (string) ($meta["filename"] ?? "skill.zip");
        try {
            return self::process_zip($zip_path, $name);
        } finally {
            if (file_exists($zip_path)) {
                wp_delete_file($zip_path);
            }
        }
    }

    private static function cleanup_stale_uploads(): void
    {
        $temp = self::base_dir() . "/_tmp";
        if (!is_dir($temp)) {
            return;
        }
        $cutoff = time() - self::UPLOAD_TOKEN_TTL;
        foreach ((array) glob($temp . "/*") as $path) {
            if (!is_string($path) || !file_exists($path)) {
                continue;
            }
            $mtime = (int) @filemtime($path);
            if ($mtime > 0 && $mtime < $cutoff) {
                if (is_dir($path)) {
                    self::delete_directory($path);
                } else {
                    wp_delete_file($path);
                }
            }
        }
    }

    // -------------------------------------------------------------------------
    // ZIP processing
    // -------------------------------------------------------------------------

    /**
     * Validate, extract and compile an uploaded skill archive.
     *
     * @return array{skills:string[],errors:string[],html:string}
     */
    private static function process_zip(
        string $zip_path,
        string $original_name,
    ): array {
        if (!class_exists("ZipArchive")) {
            throw new RuntimeException(
                __(
                    "The PHP ZipArchive extension is required to read skill archives.",
                    "naano-ai-website-builder",
                ),
            );
        }

        $max_uncompressed = (int) apply_filters(
            "naano_skill_max_uncompressed_bytes",
            self::DEFAULT_MAX_UNCOMPRESSED_BYTES,
        );
        $max_files = (int) apply_filters(
            "naano_skill_max_files",
            self::MAX_FILES,
        );
        $max_file_bytes = (int) apply_filters(
            "naano_skill_max_file_bytes",
            self::DEFAULT_MAX_FILE_BYTES,
        );

        $zip = new ZipArchive();
        if ($zip->open($zip_path) !== true) {
            throw new RuntimeException(
                __("Could not open the ZIP archive.", "naano-ai-website-builder"),
            );
        }

        $num = (int) $zip->numFiles;
        if ($num < 1 || $num > $max_files) {
            $zip->close();
            throw new RuntimeException(
                sprintf(
                    __("Archive contains an invalid number of files (max %d).", "naano-ai-website-builder"),
                    $max_files,
                ),
            );
        }

        $entries = [];
        $total_uncompressed = 0;
        $skipped = 0;

        for ($i = 0; $i < $num; $i++) {
            $stat = $zip->statIndex($i);
            if (!is_array($stat)) {
                continue;
            }
            $original = (string) ($stat["name"] ?? "");
            if ($original === "") {
                continue;
            }
            $name = str_replace("\\", "/", $original);
            $name = (string) preg_replace('#^\./#', "", $name);
            if (substr($name, -1) === "/") {
                continue;
            }
            if (strpos($name, "\0") !== false || $name[0] === "/") {
                $zip->close();
                throw new RuntimeException(
                    __("Archive contains an unsafe path.", "naano-ai-website-builder"),
                );
            }
            if (preg_match('#(^|/)\.\.(/|$)#', $name) || preg_match('/^[A-Za-z]:/', $name)) {
                $zip->close();
                throw new RuntimeException(
                    __("Archive contains an unsafe path.", "naano-ai-website-builder"),
                );
            }

            // Reject symlinks.
            if (method_exists($zip, "getExternalAttributesIndex")) {
                $opsys = 0;
                $attr = 0;
                $flags = 0;
                if (@$zip->getExternalAttributesIndex($i, $opsys, $attr, $flags)) {
                    if (
                        $opsys === ZipArchive::OPSYS_UNIX &&
                        (($attr >> 16) & 0170000) === 0120000
                    ) {
                        $zip->close();
                        throw new RuntimeException(
                            __("Archive contains a symbolic link, which is not allowed.", "naano-ai-website-builder"),
                        );
                    }
                }
            }

            $size = (int) ($stat["size"] ?? 0);
            if ($size > $max_file_bytes) {
                $zip->close();
                throw new RuntimeException(
                    sprintf(
                        __("Archive contains a file exceeding the %s per-file limit.", "naano-ai-website-builder"),
                        size_format($max_file_bytes),
                    ),
                );
            }
            $total_uncompressed += $size;
            if ($total_uncompressed > $max_uncompressed) {
                $zip->close();
                throw new RuntimeException(
                    sprintf(
                        __("Archive uncompressed size exceeds the %s limit.", "naano-ai-website-builder"),
                        size_format($max_uncompressed),
                    ),
                );
            }

            $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
            if (in_array($ext, Naano_Skill_Compiler::FORBIDDEN_EXTENSIONS, true)) {
                $skipped++;
                continue;
            }

            $entries[] = [
                "index" => $i,
                "zip_name" => $original,
                "name" => ltrim($name, "/"),
                "size" => $size,
            ];
        }

        if (empty($entries)) {
            $zip->close();
            throw new RuntimeException(
                __("Archive contains no usable files.", "naano-ai-website-builder"),
            );
        }

        $extract_token = wp_generate_uuid4();
        $extract_dir = self::temp_dir() . "/extract-" . $extract_token;
        self::ensure_dir($extract_dir);

        foreach ($entries as $entry) {
            $target = $extract_dir . "/" . $entry["name"];
            self::ensure_dir(dirname($target), false);
            $stream = $zip->getStream($entry["zip_name"]);
            if (!is_resource($stream)) {
                continue;
            }
            $out = @fopen($target, "wb");
            if (!is_resource($out)) {
                fclose($stream);
                continue;
            }
            while (!feof($stream)) {
                $chunk = fread($stream, 8192);
                if ($chunk === false) {
                    break;
                }
                fwrite($out, $chunk);
            }
            fclose($stream);
            fclose($out);
        }
        $zip->close();

        $roots = self::find_skill_roots($extract_dir);
        $manifest = self::get_skills();
        $created = [];
        $errors = [];
        $used_ids = [];

        foreach ($roots as $root) {
            try {
                $id = self::ingest_skill_root(
                    $root,
                    $extract_dir,
                    $original_name,
                    $manifest,
                    $used_ids,
                );
                if ($id !== "") {
                    $created[] = $id;
                    $used_ids[$id] = true;
                }
            } catch (\Throwable $e) {
                $errors[] = $e->getMessage();
            }
        }

        self::delete_directory($extract_dir);
        self::save_skills($manifest);

        $artifact_results = [];
        if (!empty($created) && class_exists("Naano_Skill_Artifacts")) {
            $artifact_sync = Naano_Skill_Artifacts::sync_uploaded_skills($created);
            $artifact_results = $artifact_sync["artifacts"] ?? [];
            if (!empty($artifact_sync["errors"])) {
                $errors = array_merge($errors, (array) $artifact_sync["errors"]);
            }
        }

        $html = self::render_admin_list();
        return [
            "skills" => $created,
            "errors" => $errors,
            "skipped" => $skipped,
            "artifacts" => $artifact_results,
            "html" => $html,
        ];
    }

    /**
     * Find directories containing a SKILL.md file.
     *
     * @return string[]
     */
    private static function find_skill_roots(string $extract_dir): array
    {
        $files = [];
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($extract_dir, FilesystemIterator::SKIP_DOTS),
        );
        foreach ($iterator as $file) {
            if (!$file instanceof SplFileInfo || !$file->isFile()) {
                continue;
            }
            $full = $file->getPathname();
            $rel = ltrim(
                str_replace("\\", "/", substr($full, strlen($extract_dir))),
                "/",
            );
            if ($rel === "") {
                continue;
            }
            $files[$rel] = $full;
        }
        ksort($files);
        if (empty($files)) {
            return [$extract_dir];
        }

        // 1) SKILL.md anywhere (shallowest wins).
        $roots = [];
        foreach ($files as $rel => $full) {
            if (strtolower(basename((string) $rel)) === "skill.md") {
                $roots[dirname($full)] = true;
            }
        }
        if (!empty($roots)) {
            return self::sort_roots(array_keys($roots));
        }

        // 2) Common instruction filenames anywhere; resolve to the
        //    top-level skill folder unless the file sits at archive root.
        $preferred = [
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
        $resource_dirs = [
            "references",
            "reference",
            "refs",
            "scripts",
            "script",
            "assets",
            "asset",
            "library",
            "lib",
            "examples",
            "example",
            "media",
            "images",
            "image",
            "img",
            "fonts",
            "font",
        ];
        $roots = [];
        foreach ($files as $rel => $full) {
            if (!in_array(strtolower(basename((string) $rel)), $preferred, true)) {
                continue;
            }
            $parts = explode("/", (string) $rel);
            if (count($parts) === 1) {
                $roots[$extract_dir] = true;
                continue;
            }
            $top = strtolower((string) $parts[0]);
            if (in_array($top, $resource_dirs, true)) {
                continue;
            }
            $roots[$extract_dir . "/" . $parts[0]] = true;
        }
        if (!empty($roots)) {
            return self::sort_roots(array_keys($roots));
        }

        // 3) Any top-level markdown/text file at the archive root.
        foreach ($files as $rel => $full) {
            if (substr_count((string) $rel, "/") > 0) {
                continue;
            }
            $ext = strtolower(pathinfo((string) $rel, PATHINFO_EXTENSION));
            if (in_array($ext, ["md", "markdown", "txt"], true)) {
                return [$extract_dir];
            }
        }

        // 4) Top-level folders containing markdown/text (excluding resource
        //    folders) are treated as one skill each.
        $roots = [];
        foreach ($files as $rel => $full) {
            $parts = explode("/", (string) $rel);
            if (count($parts) < 2) {
                continue;
            }
            $top = strtolower((string) $parts[0]);
            if (in_array($top, $resource_dirs, true)) {
                continue;
            }
            $ext = strtolower(pathinfo((string) $rel, PATHINFO_EXTENSION));
            if (in_array($ext, ["md", "markdown", "txt"], true)) {
                $roots[$extract_dir . "/" . $parts[0]] = true;
            }
        }
        if (!empty($roots)) {
            return self::sort_roots(array_keys($roots));
        }

        return [$extract_dir];
    }

    /**
     * @param string[] $roots
     * @return string[]
     */
    private static function sort_roots(array $roots): array
    {
        usort($roots, static function ($a, $b) {
            $da = substr_count($a, "/");
            $db = substr_count($b, "/");
            if ($da === $db) {
                return strcmp($a, $b);
            }
            return $da <=> $db;
        });
        return $roots;
    }

    /**
     * Copy one skill root into persistent storage and compile it.
     *
     * @param array<string,array<string,mixed>> $manifest
     * @param array<string,bool>                $used_ids
     */
    private static function ingest_skill_root(
        string $root,
        string $extract_root,
        string $original_name,
        array &$manifest,
        array $used_ids,
    ): string {
        $is_archive_root = realpath($root) === realpath($extract_root);
        $fallback_name = $is_archive_root
            ? (string) pathinfo($original_name, PATHINFO_FILENAME)
            : basename($root);
        if ($fallback_name === "") {
            $fallback_name = "Skill";
        }

        $parsed = ["meta" => ["name" => "", "description" => ""], "body" => ""];
        $instruction_files = Naano_Skill_Compiler::find_instruction_files($root);
        if (!empty($instruction_files)) {
            $raw = @file_get_contents($root . "/" . $instruction_files[0]);
            if (is_string($raw)) {
                $parsed = Naano_Skill_Compiler::parse_frontmatter($raw);
            }
        }

        $name = trim((string) ($parsed["meta"]["name"] ?? ""));
        $description = trim((string) ($parsed["meta"]["description"] ?? ""));
        $body_clean = Naano_Skill_Compiler::clean_markdown(
            (string) ($parsed["body"] ?? ""),
        );
        if ($name === "" && preg_match('/^#\s+(.+)$/m', $body_clean, $hm)) {
            $name = trim((string) $hm[1]);
        }
        if ($name === "") {
            $name = $fallback_name;
        }
        if ($description === "") {
            $desc_source = (string) preg_replace(
                '/^(#{1,6})\s+.*$/m',
                "",
                $body_clean,
            );
            $desc = trim((string) preg_replace('/\s+/', " ", $desc_source));
            if (strlen($desc) > 220) {
                $desc = substr($desc, 0, 217) . "...";
            }
            $description = $desc;
        }

        $id = sanitize_title($name);
        if ($id === "") {
            $id = sanitize_title($fallback_name);
        }
        if ($id === "") {
            $id = "skill";
        }
        $id = (string) preg_replace('/[^a-z0-9_-]/', '-', strtolower($id));
        $id = trim($id, "-");
        if ($id === "") {
            $id = "skill";
        }

        $base_id = $id;
        $counter = 2;
        while (isset($used_ids[$id])) {
            $id = $base_id . "-" . $counter;
            $counter++;
        }

        $existing = $manifest[$id] ?? null;
        $preserve_enabled = is_array($existing) && !empty($existing["enabled"]);
        if (is_array($existing)) {
            self::delete_directory(self::skill_dir($id));
        }

        $skill_dir = self::skill_dir($id);
        $raw_dir = $skill_dir . "/raw";
        $public_dir = $skill_dir . "/public";
        self::protect_dir($raw_dir);
        self::ensure_dir($public_dir);
        self::ensure_dir($skill_dir);

        $assets = [];
        $source_files = 0;
        $total_source_bytes = 0;

        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS),
        );
        foreach ($iterator as $file) {
            if (!$file instanceof SplFileInfo || !$file->isFile() || $file->isLink()) {
                continue;
            }
            $source_files++;
            $total_source_bytes += (int) $file->getSize();
            $full = $file->getPathname();
            $rel = ltrim(
                str_replace("\\", "/", substr($full, strlen($root))),
                "/",
            );
            if ($rel === "") {
                continue;
            }
            $ext = strtolower(pathinfo($rel, PATHINFO_EXTENSION));

            if (in_array($ext, Naano_Skill_Compiler::PUBLIC_ASSET_EXTENSIONS, true)) {
                $target = $public_dir . "/" . $rel;
                self::ensure_dir(dirname($target), false);
                if ($ext === "svg") {
                    $svg = @file_get_contents($full);
                    if (is_string($svg)) {
                        @file_put_contents($target, self::sanitize_svg($svg));
                    }
                } elseif (!@copy($full, $target)) {
                    @copy($full, $target);
                }
                if (!file_exists($target)) {
                    continue;
                }
                $bytes = (int) @filesize($target);
                $mime = function_exists("mime_content_type")
                    ? (string) @mime_content_type($target)
                    : "";
                if ($mime === "") {
                    $ft = wp_check_filetype(basename($target));
                    $mime = (string) ($ft["type"] ?? "");
                }
                $width = 0;
                $height = 0;
                if (strpos($mime, "image/") === 0 && $ext !== "svg") {
                    $info = @getimagesize($target);
                    if (is_array($info)) {
                        $width = (int) ($info[0] ?? 0);
                        $height = (int) ($info[1] ?? 0);
                    }
                }
                $encoded_rel = implode(
                    "/",
                    array_map("rawurlencode", explode("/", $rel)),
                );
                $assets[] = [
                    "path" => $rel,
                    "url" => self::base_url() . "/" . $id . "/public/" . $encoded_rel,
                    "bytes" => $bytes,
                    "mime" => $mime,
                    "width" => $width,
                    "height" => $height,
                ];
                continue;
            }

            if (in_array($ext, Naano_Skill_Compiler::ASSET_EXTENSIONS, true)) {
                // Non-public assets (video/audio) are not used by the prompt.
                continue;
            }

            $target = $raw_dir . "/" . $rel;
            self::ensure_dir(dirname($target), false);
            @copy($full, $target);
        }

        $compiled = Naano_Skill_Compiler::build_compiled(
            $raw_dir,
            $assets,
            $fallback_name,
        );
        if (trim((string) ($compiled["meta"]["name"] ?? "")) === "") {
            $compiled["meta"]["name"] = $name;
        }
        if (
            trim((string) ($compiled["meta"]["description"] ?? "")) === "" &&
            $description !== ""
        ) {
            $compiled["meta"]["description"] = $description;
        }
        if (!isset($compiled["stats"]) || !is_array($compiled["stats"])) {
            $compiled["stats"] = [];
        }
        $compiled["stats"]["source_bytes"] = $total_source_bytes;
        $compiled["stats"]["files"] = $source_files;

        // Measure the full verbatim text bundle injected in full-injection
        // mode so the UI can show the real prompt footprint before generation.
        $full_bundle = self::collect_full_skill_content($id, $compiled, self::full_max_chars());
        $compiled["stats"]["full_text_chars"] = (int) ($full_bundle["chars"] ?? 0);
        $compiled["stats"]["full_text_files"] = (int) ($full_bundle["files"] ?? 0);
        $compiled["stats"]["full_tokens_estimate"] = Naano_Skill_Compiler::estimate_tokens(
            (string) ($full_bundle["text"] ?? ""),
        );
        $compiled["stats"]["full_truncated"] = !empty($full_bundle["truncated"]);
        if (!isset($compiled["index"]["warnings"]) || !is_array($compiled["index"]["warnings"])) {
            $compiled["index"]["warnings"] = [];
        }
        if ((int) $compiled["stats"]["full_tokens_estimate"] > 272000) {
            $compiled["index"]["warnings"][] = sprintf(
                "Full skill prompt is large (~%s tokens). Some models have smaller context windows and providers may apply long-context pricing above ~272K tokens; lower naano_skill_full_max_chars if needed.",
                number_format_i18n((int) $compiled["stats"]["full_tokens_estimate"]),
            );
        }
        if (!empty($compiled["stats"]["full_truncated"])) {
            $compiled["index"]["warnings"][] = "The full skill text exceeds naano_skill_full_max_chars and was truncated.";
        }

        $encoded = wp_json_encode(
            $compiled,
            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE,
        );
        if (!is_string($encoded)) {
            throw new RuntimeException(
                __("Failed to compile the skill.", "naano-ai-website-builder"),
            );
        }
        @file_put_contents($skill_dir . "/compiled.json", $encoded);

        $manifest[$id] = [
            "id" => $id,
            "name" => (string) ($compiled["meta"]["name"] ?? $name),
            "description" => (string) ($compiled["meta"]["description"] ?? $description),
            "enabled" => is_array($existing) ? $preserve_enabled : true,
            "source_filename" => $original_name,
            "uploaded_at" => time(),
            "updated_at" => time(),
            "ai_compressed" => false,
            "core_source" => "deterministic",
            "stats" => $compiled["stats"] ?? [],
            "warnings" => $compiled["index"]["warnings"] ?? [],
            "source_files" => $source_files,
        ];

        return $id;
    }

    /**
     * Strip active content from SVG files before making them public.
     */
    private static function sanitize_svg(string $svg): string
    {
        $svg = (string) preg_replace('/<\?php.*?\?>/is', "", $svg);
        $svg = (string) preg_replace(
            '#<(script|foreignObject|iframe|object|embed)\b[^>]*>.*?</\1>#is',
            "",
            $svg,
        );
        $svg = (string) preg_replace(
            '#<(script|foreignObject|iframe|object|embed)\b[^>]*/?>#is',
            "",
            $svg,
        );
        $svg = (string) preg_replace('/\s+on[a-z]+\s*=\s*("[^"]*"|\'[^\']*\'|[^\s>]+)/i', "", $svg);
        $svg = (string) preg_replace(
            '/(href|xlink:href)\s*=\s*(["\'])\s*javascript:[^"\']*\2/i',
            '$1="#"',
            $svg,
        );
        return $svg;
    }

    // -------------------------------------------------------------------------
    // Skill lifecycle
    // -------------------------------------------------------------------------

    public static function delete_skill(string $id): bool
    {
        $manifest = self::get_skills();
        if (!isset($manifest[$id])) {
            return false;
        }
        $artifacts = is_array($manifest[$id]["artifacts"] ?? null)
            ? $manifest[$id]["artifacts"]
            : [];
        self::delete_directory(self::skill_dir($id));
        unset($manifest[$id]);
        self::save_skills($manifest);
        if (!empty($artifacts) && class_exists("Naano_Skill_Artifacts")) {
            Naano_Skill_Artifacts::delete_for_skill($artifacts);
        }
        return true;
    }

    public static function toggle_skill(string $id, bool $enabled): bool
    {
        $manifest = self::get_skills();
        if (!isset($manifest[$id])) {
            return false;
        }
        $manifest[$id]["enabled"] = $enabled;
        $manifest[$id]["updated_at"] = time();
        self::save_skills($manifest);
        return true;
    }

    /**
     * Optionally compress the deterministic SKILL.md core using the configured LLM.
     *
     * @return array{success:bool,message:string,html?:string,stats?:array}
     */
    public static function compress_skill_with_ai(string $id): array
    {
        $manifest = self::get_skills();
        if (!isset($manifest[$id])) {
            return [
                "success" => false,
                "message" => __("Skill not found.", "naano-ai-website-builder"),
            ];
        }
        $dir = self::skill_dir($id);
        $compiled_path = $dir . "/compiled.json";
        if (!file_exists($compiled_path)) {
            return [
                "success" => false,
                "message" => __("Compiled skill not found.", "naano-ai-website-builder"),
            ];
        }
        $compiled = json_decode((string) file_get_contents($compiled_path), true);
        if (!is_array($compiled)) {
            return [
                "success" => false,
                "message" => __("Compiled skill is corrupted.", "naano-ai-website-builder"),
            ];
        }

        $raw_dir = $dir . "/raw";
        $instruction = "";
        $skill_md = $raw_dir . "/SKILL.md";
        if (is_file($skill_md)) {
            $raw = @file_get_contents($skill_md);
            if (is_string($raw)) {
                $parsed = Naano_Skill_Compiler::parse_frontmatter($raw);
                $instruction = Naano_Skill_Compiler::clean_markdown($parsed["body"]);
            }
        }
        if (trim($instruction) === "") {
            $instruction = (string) ($compiled["core"] ?? "");
        }
        if (trim($instruction) === "") {
            return [
                "success" => false,
                "message" => __("No instructions to compress in this skill.", "naano-ai-website-builder"),
            ];
        }

        $provider = (string) get_option("naano_provider", "claude");
        $api_key = (string) get_option("naano_api_key", "");
        $model = (string) get_option("naano_model", "");
        if ($api_key === "") {
            return [
                "success" => false,
                "message" => __("No LLM API key configured. Configure it in Settings first.", "naano-ai-website-builder"),
            ];
        }

        $target_chars = (int) apply_filters("naano_skill_ai_target_chars", 18000);
        if ($target_chars < 2000) {
            $target_chars = 2000;
        }
        $max_input = (int) apply_filters("naano_skill_ai_max_input_chars", 120000);
        if (strlen($instruction) > $max_input) {
            $instruction = substr($instruction, 0, $max_input);
        }

        $references = $compiled["index"]["references"] ?? [];
        $ref_lines = [];
        foreach (is_array($references) ? $references : [] as $ref) {
            $ref_lines[] = "- " . (string) ($ref["path"] ?? "");
        }

        $system =
            "You are an expert at distilling Agent Skills into compact operating manuals for another AI model.\n\n" .
            "Rewrite the provided SKILL.md into a concise but LOSSLESS Markdown operating manual.\n\n" .
            "RULES:\n" .
            "- Preserve EVERY instruction, rule, constraint, workflow step, checklist, do/don't, example, naming convention, exact value, color, selector and code pattern.\n" .
            "- Preserve references to resources/files/assets using their exact paths.\n" .
            "- Do not invent new rules. Do not drop edge cases.\n" .
            "- Remove filler, repetition, meta-commentary and redundant explanations.\n" .
            "- Prefer short headings and bullet lists. Keep code blocks intact.\n" .
            "- Output ONLY the rewritten Markdown document. No preamble, no explanation, no outer code fence.\n" .
            "- Target at most {$target_chars} characters while keeping 100% of the actionable guidance.";

        $user = $instruction;
        if (!empty($ref_lines)) {
            $user .=
                "\n\nAVAILABLE RESOURCE FILES (keep references to these exact paths):\n" .
                implode("\n", $ref_lines);
        }

        try {
            Naano_LLM_Utils::prepare_long_running_request();
            $router = new Naano_LLM_Router($provider, $api_key, ["model" => $model]);
            $raw_result = $router->generate_text($system, [
                ["role" => "user", "content" => $user],
            ]);
        } catch (\Throwable $e) {
            return [
                "success" => false,
                "message" => $e->getMessage(),
            ];
        }

        $ai_core = Naano_Skill_Compiler::strip_outer_fences($raw_result);
        if (strlen($ai_core) < 120) {
            return [
                "success" => false,
                "message" => __("The AI returned an unusable compression result.", "naano-ai-website-builder"),
            ];
        }

        $before = strlen((string) ($compiled["core"] ?? ""));
        $compiled["core_ai"] = $ai_core;
        $compiled["core_source"] = "ai";
        if (!isset($compiled["stats"]) || !is_array($compiled["stats"])) {
            $compiled["stats"] = [];
        }
        $compiled["stats"]["compiled_chars"] = strlen($ai_core);
        $compiled["stats"]["tokens_estimate"] = Naano_Skill_Compiler::estimate_tokens($ai_core);

        @file_put_contents(
            $compiled_path,
            wp_json_encode($compiled, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
        );

        $manifest[$id]["ai_compressed"] = true;
        $manifest[$id]["core_source"] = "ai";
        $manifest[$id]["stats"] = $compiled["stats"];
        $manifest[$id]["updated_at"] = time();
        self::save_skills($manifest);

        return [
            "success" => true,
            "message" => sprintf(
                __(
                    "AI compression done: %d → %d characters (~%d tokens).",
                    "naano-ai-website-builder",
                ),
                $before,
                strlen($ai_core),
                (int) ($compiled["stats"]["tokens_estimate"] ?? 0),
            ),
            "html" => self::render_admin_list(),
            "stats" => $compiled["stats"],
        ];
    }

    // -------------------------------------------------------------------------
    // Prompt + retrieval integration
    // -------------------------------------------------------------------------

    private static function load_compiled(string $id): ?array
    {
        $path = self::skill_dir($id) . "/compiled.json";
        if (!file_exists($path)) {
            return null;
        }
        $data = json_decode((string) file_get_contents($path), true);
        return is_array($data) ? $data : null;
    }

    /**
     * @param array<string,mixed> $compiled
     */
    private static function compiled_core(array $compiled): string
    {
        $core = trim((string) ($compiled["core_ai"] ?? ""));
        if ($core === "") {
            $core = trim((string) ($compiled["core"] ?? ""));
        }
        return $core;
    }

    /**
     * List every file under a directory as relative-path => size.
     *
     * @return array<string,int>
     */
    private static function list_raw_files(string $dir): array
    {
        $files = [];
        if (!is_dir($dir)) {
            return $files;
        }
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
        );
        foreach ($iterator as $file) {
            if (!$file instanceof SplFileInfo || !$file->isFile() || $file->isLink()) {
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
     * Build a deterministic bundle containing every text file of a skill.
     * Instruction files come first, then indexed references, then every
     * remaining file sorted by path (templates, scripts, fixtures, metadata…).
     *
     * @param array<string,mixed> $compiled
     * @return array{text:string,chars:int,files:int,truncated:bool,skipped:int}
     */
    public static function collect_full_skill_content(
        string $id,
        array $compiled = [],
        int $budget_chars = 0,
    ): array {
        $result = [
            "text" => "",
            "chars" => 0,
            "files" => 0,
            "truncated" => false,
            "skipped" => 0,
        ];
        $raw_dir = self::skill_dir($id) . "/raw";
        $files = self::list_raw_files($raw_dir);
        if (empty($files)) {
            return $result;
        }
        if ($budget_chars <= 0) {
            $budget_chars = self::full_max_chars();
        }
        if ($budget_chars < 4000) {
            $budget_chars = 4000;
        }

        $ordered = [];
        if (class_exists("Naano_Skill_Compiler")) {
            foreach (Naano_Skill_Compiler::find_instruction_files($raw_dir) as $p) {
                if (isset($files[$p])) {
                    $ordered[$p] = true;
                }
            }
        }
        $refs = $compiled["index"]["references"] ?? [];
        if (is_array($refs)) {
            foreach ($refs as $ref) {
                $p = (string) ($ref["path"] ?? "");
                if ($p !== "" && isset($files[$p])) {
                    $ordered[$p] = true;
                }
            }
        }
        foreach (array_keys($files) as $p) {
            $ordered[$p] = true;
        }

        $parts = [];
        $used = 0;
        foreach (array_keys($ordered) as $rel) {
            if ($used >= $budget_chars) {
                $result["truncated"] = true;
                break;
            }
            $ext = strtolower(pathinfo($rel, PATHINFO_EXTENSION));
            if (
                class_exists("Naano_Skill_Compiler") &&
                in_array($ext, Naano_Skill_Compiler::ASSET_EXTENSIONS, true)
            ) {
                $result["skipped"]++;
                continue;
            }
            $full = $raw_dir . "/" . $rel;
            if (!is_file($full) || is_link($full)) {
                continue;
            }
            $remaining = $budget_chars - $used;
            $header = "### File: " . $rel . "\n";
            $header_len = strlen($header);
            if ($remaining <= $header_len + 64) {
                $result["truncated"] = true;
                break;
            }
            $read_len = min((int) ($files[$rel] ?? 0), $remaining - $header_len);
            if ($read_len <= 0) {
                $result["skipped"]++;
                continue;
            }
            $content = @file_get_contents($full, false, null, 0, $read_len + 1);
            if (!is_string($content)) {
                $result["skipped"]++;
                continue;
            }
            $is_cut = strlen($content) > $read_len;
            if ($is_cut) {
                $content = substr($content, 0, $read_len);
            }
            if (strpos($content, "\0") !== false) {
                $result["skipped"]++;
                continue;
            }
            if (function_exists("wp_check_invalid_utf8")) {
                $content = (string) wp_check_invalid_utf8($content, true);
            }
            if ($content === "") {
                $result["skipped"]++;
                if ($is_cut) {
                    $result["truncated"] = true;
                    break;
                }
                continue;
            }
            $content = str_replace(["\r\n", "\r"], "\n", $content);
            $piece = $header . $content;
            if ($is_cut) {
                $piece .= "\n[...file truncated...]\n";
                $result["truncated"] = true;
            }
            $piece .= "\n\n";
            $parts[] = $piece;
            $used += strlen($piece);
            $result["files"]++;
            if ($is_cut) {
                break;
            }
        }
        $result["text"] = rtrim(implode("", $parts));
        $result["chars"] = strlen($result["text"]);
        return $result;
    }

    private static function build_asset_manifest(array $asset_list): string
    {
        $out = "\n### Skill assets (use these exact URLs in HTML when relevant)\n";
        foreach ($asset_list as $asset) {
            $url = (string) ($asset["url"] ?? "");
            $p = (string) ($asset["path"] ?? "");
            if ($url === "") {
                continue;
            }
            $extra = "";
            $w = (int) ($asset["width"] ?? 0);
            $h = (int) ($asset["height"] ?? 0);
            if ($w > 0 && $h > 0) {
                $extra = " ({$w}×{$h})";
            }
            $out .= "- " . $p . " → " . $url . $extra . "\n";
        }
        return $out;
    }

    private static function build_legacy_skill_sections(
        $refs,
        $asset_list,
        $scripts,
    ): string {
        $out = "";
        if (is_array($refs) && !empty($refs)) {
            $out .= "\n### Skill resource index (references)\n";
            foreach ($refs as $ref) {
                $p = (string) ($ref["path"] ?? "");
                $sum = (string) ($ref["summary"] ?? "");
                $out .= "- " . $p;
                if ($sum !== "") {
                    $out .= " — " . $sum;
                }
                $out .= "\n";
            }
        }
        if (is_array($asset_list) && !empty($asset_list)) {
            $out .= self::build_asset_manifest($asset_list);
        }
        if (is_array($scripts) && !empty($scripts)) {
            $out .= "\n### Skill scripts\n";
            $out .=
                "- " .
                count($scripts) .
                " auxiliary script/tooling file(s) are present but are NOT executable in this WordPress environment. Do not claim to run them; rely on the written instructions and reference excerpts instead.\n";
        }
        return $out;
    }

    /**
     * Build the stable skills block injected into the system prompt.
     * Deterministic ordering and no volatile data so provider caches match.
     */
    public static function build_prompt_block(): string
    {
        $manifest = self::get_skills();
        if (empty($manifest)) {
            return "";
        }
        $enabled = [];
        foreach ($manifest as $id => $skill) {
            if (!empty($skill["enabled"])) {
                $enabled[$id] = $skill;
            }
        }
        if (empty($enabled)) {
            return "";
        }
        ksort($enabled);

        $full_mode = self::full_injection_enabled();
        $max_chars = $full_mode
            ? self::full_max_chars()
            : (int) apply_filters("naano_skill_prompt_max_chars", 60000);
        if ($max_chars < 4000) {
            $max_chars = 4000;
        }

        $lines = [
            "════════════════════════════════",
            "SKILLS / CAPABILITIES — MANDATORY",
            "════════════════════════════════",
            "",
            "ACTIVE SKILLS ARE MANDATORY. You MUST use every active skill below for this generation. " .
                "Follow ALL of their rules, constraints, checklists, workflows, anti-patterns and design principles. " .
                "Do not ignore, partially apply, or replace them with generic patterns. " .
                "If a skill rule conflicts with generic guidance in this prompt, follow the skill. " .
                "Only explicit user instructions about content or language may override where they conflict.",
        ];
        if ($full_mode) {
            $lines[] = "";
            $lines[] =
                "Every text file of each active skill is included verbatim below (SKILL.md, references, templates, scripts, metadata, etc.). " .
                "Script/tooling files are reference-only and are NOT executable in this WordPress environment; never claim to run them. " .
                "Binary assets (images, fonts) are not inlined and are exposed as stable URLs.";
        } else {
            $lines[] = "";
            $lines[] =
                "The following expert skills are installed. Apply their instructions, workflows and design rules when generating HTML.";
        }
        $lines[] = "";
        $used = strlen(implode("\n", $lines));
        $added_skills = 0;

        foreach ($enabled as $id => $skill) {
            $compiled = self::load_compiled((string) $id);
            if (!$compiled) {
                continue;
            }
            $name = (string) ($compiled["meta"]["name"] ?? ($skill["name"] ?? $id));
            $description = trim((string) ($compiled["meta"]["description"] ?? ($skill["description"] ?? "")));
            $refs = $compiled["index"]["references"] ?? [];
            $asset_list = $compiled["index"]["assets"] ?? [];
            $scripts = $compiled["index"]["scripts"] ?? [];

            $block = "## Skill: " . $name . "\n";
            if ($description !== "") {
                $block .= $description . "\n";
            }

            if ($full_mode) {
                $remaining_global = $max_chars - $used;
                $bundle = self::collect_full_skill_content(
                    (string) $id,
                    $compiled,
                    $remaining_global > 0 ? $remaining_global : 0,
                );
                $full_text = trim((string) ($bundle["text"] ?? ""));
                if ($full_text !== "") {
                    $block .= "\n### Full skill source files (mandatory — apply all of it)\n\n" . $full_text . "\n";
                    if (!empty($bundle["truncated"])) {
                        $block .= "\n[...skill content truncated at the configured limit...]\n";
                    }
                    if (is_array($scripts) && !empty($scripts)) {
                        $block .= "\n### Skill scripts\n";
                        $block .=
                            "- " .
                            count($scripts) .
                            " auxiliary script/tooling file(s) are included for reference only and are NOT executable in this WordPress environment. Do not claim to run them.\n";
                    }
                    if (is_array($asset_list) && !empty($asset_list)) {
                        $block .= self::build_asset_manifest($asset_list);
                    }
                } else {
                    $core = self::compiled_core($compiled);
                    if ($core === "") {
                        continue;
                    }
                    $block .= "\n" . $core . "\n";
                    $block .= self::build_legacy_skill_sections($refs, $asset_list, $scripts);
                }
            } else {
                $core = self::compiled_core($compiled);
                if ($core === "") {
                    continue;
                }
                $block .= "\n" . $core . "\n";
                $block .= self::build_legacy_skill_sections($refs, $asset_list, $scripts);
            }

            $remaining = $max_chars - $used;
            if ($remaining < 500) {
                break;
            }
            if (strlen($block) > $remaining) {
                $block = substr($block, 0, $remaining - 40) . "\n[...skill truncated...]\n";
            }
            $lines[] = trim($block);
            $used += strlen($block) + 2;
            $added_skills++;
        }

        if ($added_skills === 0) {
            return "";
        }

        return trim(implode("\n\n", $lines));
    }

    /**
     * Retrieve relevant reference excerpts for a task query.
     */
    public static function get_retrieval_context(
        string $query,
        int $budget_chars = 0,
    ): string {
        $manifest = self::get_skills();
        if (empty($manifest)) {
            return "";
        }
        if (self::full_injection_enabled()) {
            // Full skill content already lives in the cached system prompt.
            return "";
        }
        if ($budget_chars <= 0) {
            $budget_chars = (int) apply_filters("naano_skill_retrieval_chars", 12000);
            if ($budget_chars < 1000) {
                $budget_chars = 1000;
            }
        }

        $active = [];
        foreach ($manifest as $id => $skill) {
            if (empty($skill["enabled"])) {
                continue;
            }
            $compiled = self::load_compiled((string) $id);
            if (!$compiled) {
                continue;
            }
            $active[] = [
                "skill_name" => (string) ($compiled["meta"]["name"] ?? ($skill["name"] ?? $id)),
                "compiled" => $compiled,
            ];
        }
        if (empty($active)) {
            return "";
        }

        return Naano_Skill_Compiler::build_retrieval_context(
            $active,
            $query,
            $budget_chars,
        );
    }

    // -------------------------------------------------------------------------
    // Provider prompt cache prewarm
    // -------------------------------------------------------------------------

    /**
     * Pre-warm the configured provider's prompt cache with the static system
     * prefix (base system prompt + skills + design rules) right after upload.
     *
     * @return array{success:bool,message:string,provider?:string,usage?:array}
     */
    public static function prewarm_cache(): array
    {
        if (!self::has_enabled_skills()) {
            return [
                "success" => false,
                "message" => __("No active skill to cache.", "naano-ai-website-builder"),
            ];
        }

        $provider = (string) get_option("naano_provider", "claude");
        $api_key = (string) get_option("naano_api_key", "");
        $model = (string) get_option("naano_model", "");
        if ($api_key === "") {
            return [
                "success" => false,
                "message" => __("No LLM API key configured. Configure it in Settings first.", "naano-ai-website-builder"),
            ];
        }

        if (
            !class_exists("Naano_Job_Runner") ||
            !method_exists("Naano_Job_Runner", "get_system_prompt_parts")
        ) {
            return [
                "success" => false,
                "message" => __("Prompt builder is unavailable.", "naano-ai-website-builder"),
            ];
        }

        $artifact_refs = null;
        if (
            class_exists("Naano_Skill_Artifacts") &&
            Naano_Skill_Artifacts::supported_provider($provider)
        ) {
            try {
                $artifact_refs = Naano_Skill_Artifacts::prepare_for_provider($provider);
            } catch (\Throwable $e) {
                $result = [
                    "success" => false,
                    "provider" => $provider,
                    "message" => $e->getMessage(),
                    "time" => time(),
                ];
                update_option(self::CACHE_STATUS_OPTION, $result);
                return $result;
            }
        }

        $builder = new Naano_Prompt_Builder();
        if (is_array($artifact_refs) && !empty($artifact_refs)) {
            $builder->set_artifact_skill_refs($artifact_refs);
        }
        $parts = Naano_Job_Runner::get_system_prompt_parts($builder);
        $static = (string) ($parts["static"] ?? "");
        if (trim($static) === "") {
            return [
                "success" => false,
                "message" => __("Could not build the cacheable system prefix.", "naano-ai-website-builder"),
            ];
        }

        try {
            Naano_LLM_Utils::prepare_long_running_request();
            $router = new Naano_LLM_Router($provider, $api_key, ["model" => $model]);
            $result = $router->prewarm_static_prompt($static, [
                "cache_ttl" => self::cache_ttl(),
            ]);
        } catch (\Throwable $e) {
            $result = [
                "success" => false,
                "provider" => $provider,
                "message" => $e->getMessage(),
            ];
        }

        $result["time"] = time();
        update_option(self::CACHE_STATUS_OPTION, $result);
        return $result;
    }

    // -------------------------------------------------------------------------
    // Admin list rendering
    // -------------------------------------------------------------------------

    /**
     * Render the uploaded skills list as HTML (used server-side and via AJAX).
     */
    public static function render_admin_list(): string
    {
        $skills = self::get_skills();
        if (empty($skills)) {
            return '<p class="description">' .
                esc_html__(
                    "No skills uploaded yet. Upload a .zip archive containing a SKILL.md file.",
                    "naano-ai-website-builder",
                ) .
                "</p>";
        }

        uasort($skills, static function ($a, $b) {
            return (int) ($b["uploaded_at"] ?? 0) <=> (int) ($a["uploaded_at"] ?? 0);
        });

        $out = '<div class="naano-skills-list">';
        foreach ($skills as $id => $skill) {
            $name = (string) ($skill["name"] ?? $id);
            $desc = (string) ($skill["description"] ?? "");
            $enabled = !empty($skill["enabled"]);
            $stats = is_array($skill["stats"] ?? null) ? $skill["stats"] : [];
            $warnings = is_array($skill["warnings"] ?? null) ? $skill["warnings"] : [];
            $ai = !empty($skill["ai_compressed"]);
            $id_attr = esc_attr((string) $id);

            $out .= '<div class="naano-skill-item" style="border:1px solid #dcdcde;border-radius:6px;padding:12px 16px;margin-bottom:12px;background:#fff;">';
            $out .= '<div style="display:flex;justify-content:space-between;gap:16px;align-items:flex-start;">';
            $out .= '<div style="min-width:0;">';
            $out .= '<strong>' . esc_html($name) . '</strong>';
            if ($ai) {
                $out .= ' <span class="naano-skill-badge" style="display:inline-block;font-size:11px;padding:1px 6px;border-radius:3px;background:#e7f1ff;color:#1d4ed8;margin-left:6px;">AI</span>';
            }
            if ($desc !== "") {
                $out .= '<div class="description" style="margin-top:4px;">' . esc_html($desc) . '</div>';
            }
            $stat_parts = [];
            $stat_parts[] = sprintf(
                __("source: %s", "naano-ai-website-builder"),
                size_format((int) ($stats["source_bytes"] ?? 0)),
            );
            $stat_parts[] = sprintf(
                __("compiled: %s chars (~%s tokens)", "naano-ai-website-builder"),
                number_format_i18n((int) ($stats["compiled_chars"] ?? 0)),
                number_format_i18n((int) ($stats["tokens_estimate"] ?? 0)),
            );
            if (!empty($stats["full_text_chars"])) {
                $stat_parts[] = sprintf(
                    __("full prompt: %s chars (~%s tokens)", "naano-ai-website-builder"),
                    number_format_i18n((int) $stats["full_text_chars"]),
                    number_format_i18n((int) ($stats["full_tokens_estimate"] ?? 0)),
                );
            }
            $stat_parts[] = sprintf(
                __("references: %d", "naano-ai-website-builder"),
                (int) ($stats["references"] ?? 0),
            );
            $stat_parts[] = sprintf(
                __("assets: %d", "naano-ai-website-builder"),
                (int) ($stats["assets"] ?? 0),
            );
            $stat_parts[] = sprintf(
                __("scripts: %d", "naano-ai-website-builder"),
                (int) ($stats["scripts"] ?? 0),
            );
            $out .= '<div class="description" style="margin-top:6px;">' . esc_html(implode(" · ", $stat_parts)) . '</div>';
            foreach ($warnings as $warning) {
                $out .= '<div class="description" style="margin-top:4px;color:#946200;">⚠ ' . esc_html((string) $warning) . '</div>';
            }
            $artifacts = is_array($skill["artifacts"] ?? null) ? $skill["artifacts"] : [];
            foreach ($artifacts as $artifact_provider => $artifact) {
                if (!is_array($artifact)) {
                    continue;
                }
                $provider_label = self::provider_label((string) $artifact_provider);
                if (($artifact["status"] ?? "") === "ready") {
                    $out .=
                        '<div class="description" style="margin-top:4px;color:#166534;">✓ ' .
                        esc_html($provider_label) .
                        ' artifact: ' .
                        esc_html((string) ($artifact["skill_id"] ?? "")) .
                        ' · version ' .
                        esc_html((string) ($artifact["version"] ?? "latest")) .
                        '</div>';
                } else {
                    $out .=
                        '<div class="description" style="margin-top:4px;color:#b91c1c;">⚠ ' .
                        esc_html($provider_label) .
                        ' artifact error: ' .
                        esc_html((string) ($artifact["error"] ?? "")) .
                        '</div>';
                }
            }
            if (empty($artifacts) && $enabled) {
                $current_provider = strtolower((string) get_option("naano_provider", "claude"));
                $is_native = class_exists("Naano_Skill_Artifacts") &&
                    Naano_Skill_Artifacts::supported_provider($current_provider);
                $out .=
                    '<div class="description" style="margin-top:4px;">Provider artifact (' .
                    esc_html(self::provider_label($current_provider)) .
                    '): not uploaded yet' .
                    ($is_native
                        ? ' — uploaded automatically at generation; generation is blocked if it fails.'
                        : ' — hybrid fallback is used for this provider.') .
                    '</div>';
            }
            $out .= '</div>';
            $out .= '<div style="display:flex;gap:10px;align-items:center;flex-shrink:0;">';
            $out .= '<label style="display:flex;align-items:center;gap:4px;">';
            $out .= '<input type="checkbox" class="naano-skill-toggle" data-skill-id="' . $id_attr . '" ' . checked($enabled, true, false) . '> ';
            $out .= esc_html__("Active", "naano-ai-website-builder");
            $out .= '</label>';
            $out .= '<button type="button" class="button naano-skill-delete" data-skill-id="' . $id_attr . '">' .
                esc_html__("Delete", "naano-ai-website-builder") .
                '</button>';
            $out .= '</div>';
            $out .= '</div>';
            $out .= '</div>';
        }
        $out .= '</div>';
        return $out;
    }

    private static function provider_label(string $provider): string
    {
        return match (strtolower($provider)) {
            "openai" => "OpenAI",
            "claude" => "Anthropic",
            "gemini" => "Gemini",
            "kimi" => "Kimi",
            "deepseek" => "DeepSeek",
            default => ucfirst($provider),
        };
    }
}

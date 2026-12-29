<?php
/**
 * Native provider skill artifacts orchestrator.
 *
 * Uploads canonical skill bundles to providers that support versioned native
 * skill artifacts (OpenAI Responses hosted shell, Anthropic Messages code
 * execution containers), records provider IDs/versions in the skill manifest,
 * and resolves the refs used by the skill-only generation path.
 *
 * @package NaanoAIWebsiteBuilder
 */

if (!defined("ABSPATH")) {
    exit();
}

class Naano_Skill_Artifacts
{
    private const SUPPORTED_PROVIDERS = ["openai", "claude"];

    /**
     * Whether the given provider supports native skill artifacts.
     */
    public static function supported_provider(string $provider): bool
    {
        return in_array(strtolower($provider), self::SUPPORTED_PROVIDERS, true);
    }

    /**
     * Whether the native artifact path should be used for this provider.
     * Hybrid providers (gemini, kimi, deepseek) always return false and keep
     * the existing full-injection fallback untouched.
     */
    public static function should_use(string $provider): bool
    {
        if (!self::supported_provider($provider)) {
            return false;
        }
        return (bool) apply_filters("naano_skill_artifacts_enabled", true);
    }

    /**
     * Stable fingerprint of the currently configured API key so artifacts are
     * re-uploaded automatically if credentials/account change.
     */
    public static function key_fingerprint(): string
    {
        $key = (string) get_option("naano_api_key", "");
        return substr(hash("sha256", $key), 0, 16);
    }

    /**
     * Ensure artifacts exist for all enabled skills for the given provider and
     * return the provider skill references. Returns null when no skills are
     * active or the provider does not support native artifacts.
     *
     * Throws a blocking RuntimeException when an artifact upload is required
     * but fails (OpenAI / Anthropic only).
     *
     * @return array<int,array{name:string,skill_id:string,version:string,provider:string,local_id:string}>|null
     */
    public static function prepare_for_provider(string $provider): ?array
    {
        $provider = strtolower($provider);
        if (!self::should_use($provider)) {
            return null;
        }
        if (
            !class_exists("Naano_Skills_Manager") ||
            !Naano_Skills_Manager::has_enabled_skills()
        ) {
            return null;
        }

        $enabled = Naano_Skills_Manager::get_enabled_skills();
        if (empty($enabled)) {
            return null;
        }

        $refs = [];
        foreach ($enabled as $id => $skill) {
            $refs[] = self::ensure_skill((string) $id, $provider, $skill);
        }
        return empty($refs) ? null : $refs;
    }

    /**
     * Upload artifacts for freshly created skills after an import. Errors are
     * collected (never thrown) so the local skill remains usable and visible
     * in the admin list with a blocking artifact error; generation will retry
     * and fail loudly if the artifact cannot be uploaded.
     *
     * @param string[] $skill_ids
     * @return array{artifacts:array<string,array>,errors:string[]}
     */
    public static function sync_uploaded_skills(array $skill_ids): array
    {
        $provider = strtolower((string) get_option("naano_provider", "claude"));
        $api_key = (string) get_option("naano_api_key", "");
        if (
            empty($skill_ids) ||
            !self::should_use($provider) ||
            $api_key === ""
        ) {
            return ["artifacts" => [], "errors" => []];
        }

        $artifacts = [];
        $errors = [];
        foreach ($skill_ids as $skill_id) {
            $skill_id = (string) $skill_id;
            $manifest = Naano_Skills_Manager::get_skills();
            if (!isset($manifest[$skill_id])) {
                continue;
            }
            try {
                $ref = self::ensure_skill($skill_id, $provider, $manifest[$skill_id]);
                $artifacts[$skill_id] = $ref;
            } catch (\Throwable $e) {
                $errors[] = $e->getMessage();
            }
        }
        return ["artifacts" => $artifacts, "errors" => $errors];
    }

    /**
     * Ensure one skill artifact exists and matches the current local skill
     * version and credentials. Returns a compact ref.
     *
     * @param array<string,mixed> $skill
     * @return array{name:string,skill_id:string,version:string,provider:string,local_id:string}
     * @throws RuntimeException When upload fails.
     */
    private static function ensure_skill(
        string $skill_id,
        string $provider,
        array $skill,
    ): array {
        $fingerprint = self::key_fingerprint();
        // uploaded_at changes only when the skill content is re-imported;
        // updated_at changes on toggle/compress and must not force re-upload.
        $skill_updated_at = (int) ($skill["uploaded_at"] ?? ($skill["updated_at"] ?? 0));
        $artifacts = is_array($skill["artifacts"] ?? null)
            ? $skill["artifacts"]
            : [];
        $existing = is_array($artifacts[$provider] ?? null)
            ? $artifacts[$provider]
            : [];

        if (
            ($existing["status"] ?? "") === "ready" &&
            !empty($existing["skill_id"]) &&
            !empty($existing["version"]) &&
            (string) ($existing["key_fingerprint"] ?? "") === $fingerprint &&
            (int) ($existing["skill_updated_at"] ?? -1) === $skill_updated_at
        ) {
            return self::ref_from_artifact($skill_id, $skill, $existing, $provider);
        }

        try {
            $bundle = self::build_bundle_zip($skill_id, $skill, $provider);
            try {
                $router = self::router_for_provider($provider);
                $uploaded = $router->upload_skill_artifact(
                    $bundle["path"],
                    $bundle["filename"],
                    $bundle["slug"],
                );
            } finally {
                if (!empty($bundle["path"]) && file_exists($bundle["path"])) {
                    wp_delete_file($bundle["path"]);
                }
            }

            $remote_id = trim((string) ($uploaded["skill_id"] ?? ""));
            $version = trim((string) ($uploaded["version"] ?? ""));
            if ($remote_id === "") {
                throw new RuntimeException(
                    "The provider did not return a skill artifact ID.",
                );
            }
            if ($version === "") {
                $version = "latest";
            }

            $artifact = [
                "skill_id" => $remote_id,
                "version" => $version,
                "bundle_hash" => (string) ($bundle["hash"] ?? ""),
                "key_fingerprint" => $fingerprint,
                "skill_updated_at" => $skill_updated_at,
                "uploaded_at" => time(),
                "status" => "ready",
                "error" => "",
            ];
            Naano_Skills_Manager::set_skill_artifact(
                $skill_id,
                $provider,
                $artifact,
            );
            return self::ref_from_artifact($skill_id, $skill, $artifact, $provider);
        } catch (\Throwable $e) {
            $message = $e->getMessage();
            Naano_Skills_Manager::set_skill_artifact($skill_id, $provider, [
                "skill_id" => (string) ($existing["skill_id"] ?? ""),
                "version" => (string) ($existing["version"] ?? ""),
                "bundle_hash" => (string) ($existing["bundle_hash"] ?? ""),
                "key_fingerprint" => $fingerprint,
                "skill_updated_at" => $skill_updated_at,
                "uploaded_at" => time(),
                "status" => "error",
                "error" => $message,
            ]);
            throw new RuntimeException(
                sprintf(
                    'Skill artifact upload failed for "%s" (%s): %s',
                    (string) ($skill["name"] ?? $skill_id),
                    $provider,
                    $message,
                ),
            );
        }
    }

    /**
     * @param array<string,mixed> $skill
     * @param array<string,mixed> $artifact
     * @return array{name:string,skill_id:string,version:string,provider:string,local_id:string}
     */
    private static function ref_from_artifact(
        string $local_id,
        array $skill,
        array $artifact,
        string $provider,
    ): array {
        return [
            "name" => (string) ($skill["name"] ?? $local_id),
            "skill_id" => (string) ($artifact["skill_id"] ?? ""),
            "version" => (string) ($artifact["version"] ?? "latest"),
            "provider" => $provider,
            "local_id" => $local_id,
        ];
    }

    /**
     * Build the canonical provider ZIP bundle for a skill.
     *
     * @param array<string,mixed> $skill
     * @return array{path:string,filename:string,slug:string,hash:string,files:int,bytes:int}
     * @throws RuntimeException On validation or bundle creation failure.
     */
    private static function build_bundle_zip(
        string $skill_id,
        array $skill,
        string $provider,
    ): array {
        if (!class_exists("ZipArchive")) {
            throw new RuntimeException(
                "The PHP ZipArchive extension is required to upload skill artifacts.",
            );
        }

        $raw_dir = Naano_Skills_Manager::get_raw_dir($skill_id);
        if (!is_dir($raw_dir)) {
            throw new RuntimeException("The skill raw directory is missing.");
        }

        $compiled = Naano_Skills_Manager::get_compiled($skill_id);
        $compiled = is_array($compiled) ? $compiled : [];
        $name =
            trim((string) ($compiled["meta"]["name"] ?? "")) ?:
            trim((string) ($skill["name"] ?? $skill_id));
        $description =
            trim((string) ($compiled["meta"]["description"] ?? "")) ?:
            trim((string) ($skill["description"] ?? ""));
        if ($name === "") {
            $name = $skill_id;
        }

        $slug = self::normalize_slug($name, $provider);
        if ($slug === "") {
            $slug = "skill";
        }
        $description = self::normalize_description($description, $name);

        $files = self::list_raw_files($raw_dir);
        $skill_md_body = "";
        $skill_md_original = null;
        foreach (array_keys($files) as $rel) {
            if (strtolower(basename((string) $rel)) === "skill.md") {
                if (
                    $skill_md_original === null ||
                    substr_count($rel, "/") < substr_count($skill_md_original, "/")
                ) {
                    $skill_md_original = (string) $rel;
                }
            }
        }
        if ($skill_md_original !== null) {
            $raw = @file_get_contents($raw_dir . "/" . $skill_md_original);
            if (is_string($raw)) {
                $parsed = Naano_Skill_Compiler::parse_frontmatter($raw);
                $body = trim((string) ($parsed["body"] ?? ""));
                $skill_md_body = $body !== "" ? $body : trim($raw);
            }
        }
        if (trim($skill_md_body) === "" && class_exists("Naano_Skill_Compiler")) {
            $instructions = Naano_Skill_Compiler::find_instruction_files($raw_dir);
            if (!empty($instructions)) {
                $raw = @file_get_contents($raw_dir . "/" . $instructions[0]);
                if (is_string($raw)) {
                    $parsed = Naano_Skill_Compiler::parse_frontmatter($raw);
                    $body = trim((string) ($parsed["body"] ?? ""));
                    $skill_md_body = $body !== "" ? $body : trim($raw);
                }
            }
        }
        if (trim($skill_md_body) === "") {
            $skill_md_body = trim((string) ($compiled["core_ai"] ?? ""));
        }
        if (trim($skill_md_body) === "") {
            $skill_md_body = trim((string) ($compiled["core"] ?? ""));
        }
        if (trim($skill_md_body) === "") {
            throw new RuntimeException(
                "No instruction content was found to build the skill artifact.",
            );
        }

        $canonical_skill_md = self::build_skill_md(
            $slug,
            $description,
            $skill_md_body,
        );
        $limits = self::provider_limits($provider);

        $temp_dir = Naano_Skills_Manager::artifact_temp_dir();
        $zip_path =
            rtrim($temp_dir, "/\\") .
            "/" .
            sanitize_file_name($skill_id) .
            "-" .
            sanitize_file_name(wp_generate_uuid4()) .
            ".zip";
        $zip = new ZipArchive();
        $opened = $zip->open($zip_path, ZipArchive::CREATE | ZipArchive::OVERWRITE);
        if ($opened !== true) {
            throw new RuntimeException("Could not create the skill artifact ZIP.");
        }

        $added_files = 0;
        $uncompressed = 0;
        $folder = $slug . "/";
        if (!$zip->addFromString($folder . "SKILL.md", $canonical_skill_md)) {
            $zip->close();
            @unlink($zip_path);
            throw new RuntimeException("Could not add SKILL.md to the skill artifact.");
        }
        $added_files++;
        $uncompressed += strlen($canonical_skill_md);

        foreach ($files as $rel => $full) {
            $rel = (string) $rel;
            $base = strtolower(basename($rel));
            if ($base === "skill.md") {
                continue;
            }
            if (str_starts_with($rel, ".") || $base === ".htaccess") {
                continue;
            }
            $ext = strtolower(pathinfo($rel, PATHINFO_EXTENSION));
            if (
                in_array($ext, Naano_Skill_Compiler::FORBIDDEN_EXTENSIONS, true)
            ) {
                continue;
            }
            $size = @filesize($full);
            $size = is_int($size) ? $size : 0;
            if (!empty($limits["max_file_bytes"]) && $size > $limits["max_file_bytes"]) {
                $zip->close();
                @unlink($zip_path);
                throw new RuntimeException(
                    sprintf(
                        "File %s exceeds the provider per-file limit (%d bytes).",
                        $rel,
                        (int) $limits["max_file_bytes"],
                    ),
                );
            }
            if (
                !empty($limits["max_uncompressed_bytes"]) &&
                $uncompressed + $size > $limits["max_uncompressed_bytes"]
            ) {
                $zip->close();
                @unlink($zip_path);
                throw new RuntimeException(
                    sprintf(
                        "Skill bundle exceeds the provider uncompressed size limit (%d bytes).",
                        (int) $limits["max_uncompressed_bytes"],
                    ),
                );
            }
            if (!$zip->addFile($full, $folder . $rel)) {
                $zip->close();
                @unlink($zip_path);
                throw new RuntimeException(
                    "Could not add " . $rel . " to the skill artifact.",
                );
            }
            $added_files++;
            $uncompressed += $size;
            if (
                !empty($limits["max_files"]) &&
                $added_files > (int) $limits["max_files"]
            ) {
                $zip->close();
                @unlink($zip_path);
                throw new RuntimeException(
                    sprintf(
                        "Skill bundle exceeds the provider file count limit (%d files).",
                        (int) $limits["max_files"],
                    ),
                );
            }
        }

        if (!$zip->close()) {
            @unlink($zip_path);
            throw new RuntimeException("Could not finalize the skill artifact ZIP.");
        }

        $zip_size = @filesize($zip_path);
        $zip_size = is_int($zip_size) ? $zip_size : 0;
        if (
            !empty($limits["max_zip_bytes"]) &&
            $zip_size > $limits["max_zip_bytes"]
        ) {
            @unlink($zip_path);
            throw new RuntimeException(
                sprintf(
                    "Skill ZIP exceeds the provider archive limit (%d bytes).",
                    (int) $limits["max_zip_bytes"],
                ),
            );
        }

        return [
            "path" => $zip_path,
            "filename" => $slug . ".zip",
            "slug" => $slug,
            "hash" => (string) hash_file("sha256", $zip_path),
            "files" => $added_files,
            "bytes" => $zip_size,
        ];
    }

    /**
     * @return array{max_zip_bytes?:int,max_uncompressed_bytes?:int,max_file_bytes?:int,max_files?:int}
     */
    private static function provider_limits(string $provider): array
    {
        if (strtolower($provider) === "openai") {
            return [
                "max_zip_bytes" => 50 * 1024 * 1024,
                "max_file_bytes" => 25 * 1024 * 1024,
                "max_files" => 500,
            ];
        }
        // Anthropic: total upload size must be under 30 MB uncompressed.
        return [
            "max_uncompressed_bytes" => 30 * 1024 * 1024,
            "max_files" => 1000,
        ];
    }

    /**
     * @return array<string,string>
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
            $files[$rel] = $full;
        }
        ksort($files);
        return $files;
    }

    private static function build_skill_md(
        string $slug,
        string $description,
        string $body,
    ): string {
        $escaped_desc = str_replace(
            ["\\", '"', "\r", "\n"],
            ["\\\\", '\\"', " ", " "],
            $description,
        );
        return "---\n" .
            "name: " .
            $slug .
            "\n" .
            'description: "' .
            $escaped_desc .
            '"' .
            "\n" .
            "---\n\n" .
            rtrim($body) .
            "\n";
    }

    private static function normalize_slug(string $name, string $provider): string
    {
        $slug = strtolower($name);
        $slug = (string) preg_replace("/[^a-z0-9-]+/", "-", $slug);
        $slug = trim((string) preg_replace("/-+/", "-", $slug), "-");
        if (strtolower($provider) === "claude") {
            $slug = (string) preg_replace("/anthropic|claude/i", "skill", $slug);
            $slug = trim((string) preg_replace("/-+/", "-", $slug), "-");
        }
        $slug = substr($slug, 0, 64);
        return trim($slug, "-");
    }

    private static function normalize_description(string $description, string $name): string
    {
        $description = function_exists("wp_strip_all_tags")
            ? wp_strip_all_tags($description)
            : strip_tags($description);
        $description = trim((string) preg_replace("/\s+/", " ", $description));
        $description = str_replace(["<", ">"], "", $description);
        if ($description === "") {
            $description = trim($name) !== ""
                ? $name . " instructions"
                : "Skill instructions";
        }
        if (strlen($description) > 1024) {
            $description = substr($description, 0, 1021) . "...";
        }
        return $description;
    }

    private static function router_for_provider(string $provider): Naano_LLM_Router
    {
        $api_key = (string) get_option("naano_api_key", "");
        if ($api_key === "") {
            throw new RuntimeException(
                "No LLM API key configured for skill artifact upload.",
            );
        }
        $model = (string) get_option("naano_model", "");
        $router = new Naano_LLM_Router($provider, $api_key, ["model" => $model]);
        if (!$router->supports_skill_artifacts()) {
            throw new RuntimeException(
                sprintf(
                    "Provider %s does not support native skill artifacts.",
                    $provider,
                ),
            );
        }
        return $router;
    }

    /**
     * Best-effort cleanup of provider-side artifacts on skill deletion.
     *
     * @param array<string,array<string,mixed>> $artifacts
     */
    public static function delete_for_skill(array $artifacts): void
    {
        if (empty($artifacts) || !class_exists("Naano_LLM_Utils")) {
            return;
        }
        $current_provider = strtolower((string) get_option("naano_provider", "claude"));
        $api_key = (string) get_option("naano_api_key", "");
        if ($api_key === "") {
            return;
        }
        foreach ($artifacts as $provider => $artifact) {
            $provider = strtolower((string) $provider);
            $remote_id = (string) ($artifact["skill_id"] ?? "");
            if (
                !self::supported_provider($provider) ||
                $provider !== $current_provider ||
                $remote_id === ""
            ) {
                continue;
            }
            $fingerprint = (string) ($artifact["key_fingerprint"] ?? "");
            if ($fingerprint !== "" && $fingerprint !== self::key_fingerprint()) {
                continue;
            }
            try {
                $router = new Naano_LLM_Router(
                    $provider,
                    $api_key,
                    ["model" => (string) get_option("naano_model", "")],
                );
                if ($router->supports_skill_artifacts()) {
                    $router->delete_skill_artifact($remote_id);
                }
            } catch (\Throwable $e) {
                // Best-effort only; local deletion must still succeed.
            }
        }
    }
}

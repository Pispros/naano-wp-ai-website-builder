<?php
/**
 * LLM Skill Artifacts Interface
 *
 * Optional contract implemented by providers that support uploaded,
 * versioned native skill artifacts (OpenAI Responses hosted shell and
 * Anthropic Messages code-execution containers).
 *
 * @package NaanoAIWebsiteBuilder
 */

if (!defined("ABSPATH")) {
    exit();
}

interface Naano_LLM_Skill_Artifacts_Interface
{
    /**
     * Whether this adapter supports native provider-side skill artifacts.
     */
    public function supports_skill_artifacts(): bool;

    /**
     * Upload a canonical ZIP skill bundle and return the provider artifact
     * reference: ['skill_id' => string, 'version' => string].
     *
     * @throws RuntimeException On upload or validation failure.
     * @return array{skill_id:string,version:string}
     */
    public function upload_skill_artifact(
        string $zip_path,
        string $filename,
        string $slug = "",
    ): array;

    /**
     * Best-effort removal of a provider-side skill artifact.
     *
     * @return array{success:bool,message:string}
     */
    public function delete_skill_artifact(string $skill_id): array;

    /**
     * Send a generation request using mounted provider skill artifacts and
     * very explicit mandatory-use instructions.
     *
     * @param string $system_prompt System/developer prompt.
     * @param array  $messages      Conversation history.
     * @param array  $skill_refs    Skill artifacts to mount.
     * @param array  $images        Optional image data arrays.
     * @param array  $options       Optional request options (static_system, cache_ttl).
     * @throws RuntimeException On API failure.
     */
    public function send_with_skill_artifacts(
        string $system_prompt,
        array $messages,
        array $skill_refs,
        array $images = [],
        array $options = [],
    ): string;
}

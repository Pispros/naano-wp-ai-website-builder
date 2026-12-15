<?php
/**
 * LLM Provider Interface
 *
 * @package NaanoAIWebsiteBuilder
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Contract that every LLM adapter must fulfill.
 */
interface Naano_LLM_Provider_Interface {

	/**
	 * Send a conversation to the LLM and return the raw text response.
	 *
	 * @param string  $system_prompt The system/context prompt.
	 * @param array   $messages      Array of ['role' => 'user|assistant', 'content' => '…'].
	 * @param array   $images        Optional array of ['data' => base64, 'mime_type' => 'image/jpeg'].
	 * @param array   $options       Optional request options (static_system, cache_ttl, …).
	 * @return string                LLM text response.
	 * @throws RuntimeException      On cURL or API errors.
	 */
	public function send( string $system_prompt, array $messages, array $images = [], array $options = [] ): string;

	/**
	 * Pre-warm the provider prompt cache with a static system prefix.
	 *
	 * @param string $system_prompt Static system prompt prefix to cache.
	 * @param array  $options       Optional options (cache_ttl).
	 * @return array{success:bool,provider?:string,message?:string,usage?:array}
	 */
	public function prewarm_prompt( string $system_prompt, array $options = [] ): array;

	/**
	 * Test the API connection.
	 *
	 * @return array{success: bool, model: string, latency_ms: int, error?: string}
	 */
	public function test_connection(): array;
}

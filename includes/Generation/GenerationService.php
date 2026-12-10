<?php
/**
 * Stage 3 single-article generation orchestrator.
 *
 * Execution invariants:
 * - Acquires a non-blocking MySQL advisory lock per (user, token) so parallel
 *   identical submissions cannot run concurrently.
 * - Verifies existing `adab_articles.idempotency_key`, recovers any orphan WP
 *   Draft matching `_adab_generation_token`, and consumes the one-time form
 *   token BEFORE making any outbound provider API call.
 * - Executes the provider HTTP POST outside any database transaction, with 0
 *   automatic retries and no fallback to another provider/model.
 * - Best-effort wipes decrypted API key material via sodium_memzero().
 * - Logs actual token usage (or SQL NULL when omitted by provider) and always
 *   keeps `cost_usd = NULL` in `adab_usage_logs`.
 * - Boundary note: if local persistence crashes after the provider completes,
 *   external API billing may still have occurred (no exactly-once claim across
 *   external provider boundaries).
 *
 * @package ArchonDigital\AutoBlog
 */

namespace ArchonDigital\AutoBlog\Generation;

use ArchonDigital\AutoBlog\Features\FeatureManager;
use ArchonDigital\AutoBlog\Logging\Logger;
use ArchonDigital\AutoBlog\Providers\ProviderConfigRepository;
use ArchonDigital\AutoBlog\Providers\ProviderException;
use ArchonDigital\AutoBlog\Providers\ProviderRegistry;
use ArchonDigital\AutoBlog\Providers\TextGenerationInterface;
use ArchonDigital\AutoBlog\Security\SecretDecryptionException;
use ArchonDigital\AutoBlog\Security\SecretManager;
use ArchonDigital\AutoBlog\Security\SecretUnavailableException;
use ArchonDigital\AutoBlog\Usage\UsageLogger;

defined( 'ABSPATH' ) || exit;

final class GenerationService {

	private const TOKEN_TTL_SECONDS = 3600;

	/** @var ProviderRegistry */
	private $registry;

	/** @var ProviderConfigRepository */
	private $config_repo;

	/** @var ArticleRepository */
	private $articles;

	/** @var FeatureManager */
	private $features;

	/** @var SecretManager|null */
	private $secrets;

	public function __construct(
		?ProviderRegistry $registry = null,
		?ProviderConfigRepository $config_repo = null,
		?ArticleRepository $articles = null,
		?FeatureManager $features = null,
		?SecretManager $secrets = null
	) {
		$this->registry    = $registry ?? new ProviderRegistry();
		$this->config_repo = $config_repo ?? new ProviderConfigRepository( $this->registry );
		$this->articles    = $articles ?? new ArticleRepository();
		$this->features    = $features ?? new FeatureManager();
		$this->secrets     = $secrets;
	}

	/**
	 * Issue a cryptographically random, single-use submission token bound to a user.
	 */
	public static function issue_token( int $user_id ): string {
		$token = bin2hex( random_bytes( 32 ) );
		if ( function_exists( 'set_transient' ) ) {
			set_transient(
				self::token_transient_key( $user_id, $token ),
				array(
					'status'    => 'pending',
					'issued_at' => time(),
				),
				self::TOKEN_TTL_SECONDS
			);
		}
		return $token;
	}

	public static function token_transient_key( int $user_id, string $token ): string {
		return 'adab_gen_tok_' . $user_id . '_' . substr( $token, 0, 32 );
	}

	/**
	 * Generate a single article via the active BYOK provider and persist as WordPress Draft.
	 *
	 * @return array{
	 *   ok:bool,
	 *   deduplicated:bool,
	 *   article_id:?int,
	 *   post_id:?int,
	 *   keyword:string,
	 *   provider:string,
	 *   model:string,
	 *   tokens_in:?int,
	 *   tokens_out:?int,
	 *   duration_ms:int,
	 *   error_code:string,
	 *   message:string
	 * }
	 */
	public function generate_and_save_draft( GenerationRequest $request, int $user_id ): array {
		global $wpdb;

		if ( ! $this->features->entitled( 'article_generation' ) || ! $this->features->is_implemented( 'article_generation' ) ) {
			return $this->failure_result(
				'feature_unavailable',
				__( 'Single-article generation is unavailable for the current edition or stage.', 'archondigital-autoblog' )
			);
		}

		$lock_name = 'adab_gen_' . sha1( $user_id . '|' . $request->idempotency_key );
		$locked    = isset( $wpdb )
			? (int) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK( %s, 0 )', $lock_name ) ) // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			: 1;

		if ( $locked !== 1 ) {
			return $this->failure_result(
				'in_progress',
				__( 'A generation request for this submission is already running. Please wait.', 'archondigital-autoblog' )
			);
		}

		try {
			// 1. Check persisted record by idempotency key before touching provider.
			$existing = $this->articles->find_by_idempotency_key( $request->idempotency_key );
			if ( $existing !== null ) {
				$existing_pid = isset( $existing['public_post_id'] ) ? (int) $existing['public_post_id'] : null;
				$existing_kw  = $existing_pid !== null ? ArticleRepository::get_primary_keyword( $existing_pid ) : '';
				return array(
					'ok'           => true,
					'deduplicated' => true,
					'article_id'   => (int) $existing['id'],
					'post_id'      => $existing_pid,
					'keyword'      => $existing_kw !== '' ? $existing_kw : $request->keyword,
					'provider'     => '',
					'model'        => '',
					'tokens_in'    => null,
					'tokens_out'   => null,
					'duration_ms'  => 0,
					'error_code'   => '',
					'message'      => __( 'This submission already generated a draft; returning the existing article without calling the provider again.', 'archondigital-autoblog' ),
				);
			}

			// 2. Check and recover any orphan WordPress Draft matching this token.
			$recovered = $this->articles->recover_orphan_draft_by_token( $request->idempotency_key, $user_id, $request->keyword );
			if ( $recovered !== null ) {
				$recovered_pid = isset( $recovered['public_post_id'] ) ? (int) $recovered['public_post_id'] : null;
				$recovered_kw  = $recovered_pid !== null ? ArticleRepository::get_primary_keyword( $recovered_pid ) : '';
				return array(
					'ok'           => true,
					'deduplicated' => true,
					'article_id'   => (int) $recovered['id'],
					'post_id'      => $recovered_pid,
					'keyword'      => $recovered_kw !== '' ? $recovered_kw : $request->keyword,
					'provider'     => '',
					'model'        => '',
					'tokens_in'    => null,
					'tokens_out'   => null,
					'duration_ms'  => 0,
					'error_code'   => '',
					'message'      => __( 'Recovered existing WordPress draft for this submission without calling the provider again.', 'archondigital-autoblog' ),
				);
			}

			// 3. Verify the one-time form token is still pending (without consuming it yet).
			$tok_key   = self::token_transient_key( $user_id, $request->idempotency_key );
			$tok_state = function_exists( 'get_transient' ) ? get_transient( $tok_key ) : false;
			if ( ! is_array( $tok_state ) || ( $tok_state['status'] ?? '' ) !== 'pending' ) {
				return $this->failure_result(
					'duplicate_or_invalid_token',
					__( 'This generation token has already been used or expired. Reload the page to submit a new request.', 'archondigital-autoblog' )
				);
			}

			// 4. Verify active provider, interface, and master key readiness BEFORE consuming token.
			$active_id = $this->config_repo->get_active_provider();
			if ( $active_id === null ) {
				return $this->failure_result(
					'no_active_provider',
					__( 'No active AI provider is configured. Select and configure Gemini or OpenAI in Providers first.', 'archondigital-autoblog' )
				);
			}

			$adapter = $this->registry->get( $active_id );
			if ( ! ( $adapter instanceof TextGenerationInterface ) ) {
				return $this->failure_result(
					'unsupported_provider',
					__( 'The active provider does not support article generation.', 'archondigital-autoblog' ),
					$active_id
				);
			}

			$cfg     = $this->config_repo->get( $active_id );
			$model   = isset( $cfg['model'] ) && is_string( $cfg['model'] ) && $cfg['model'] !== ''
				? $cfg['model']
				: $adapter->default_model();
			$timeout = ProviderConfigRepository::sanitize_timeout(
				isset( $cfg['timeout_seconds'] ) ? (int) $cfg['timeout_seconds'] : ProviderConfigRepository::DEFAULT_TIMEOUT_SECONDS
			);

			$plain_key = null;
			try {
				$plain_key = $this->config_repo->decrypt_key( $active_id, $this->secrets );
			} catch ( SecretUnavailableException $e ) {
				Logger::warning( 'generation', 'Generation aborted: master key unavailable.', array( 'provider' => $active_id ) );
				return $this->failure_result(
					'secret_unavailable',
					__( 'Master key encryption is unavailable. Configure ADAB_MASTER_KEY before generating articles.', 'archondigital-autoblog' ),
					$active_id,
					$model
				);
			} catch ( SecretDecryptionException $e ) {
				Logger::error( 'generation', 'Generation aborted: stored key decryption failed.', array( 'provider' => $active_id ) );
				return $this->failure_result(
					'secret_decryption_failed',
					__( 'Stored API key could not be decrypted. Re-save your API key on the Providers page.', 'archondigital-autoblog' ),
					$active_id,
					$model
				);
			}

			if ( ! is_string( $plain_key ) || trim( $plain_key ) === '' ) {
				if ( is_string( $plain_key ) && $plain_key !== '' && function_exists( 'sodium_memzero' ) ) {
					sodium_memzero( $plain_key );
				}
				return $this->failure_result(
					'missing_key',
					__( 'No encrypted API key is stored for the active provider.', 'archondigital-autoblog' ),
					$active_id,
					$model
				);
			}

			// 5. Consume the one-time token ONLY after all pre-flight checks succeed,
			// then execute a single non-retried API call OUTSIDE any DB transaction.
			try {
				if ( function_exists( 'set_transient' ) ) {
					set_transient(
						$tok_key,
						array(
							'status'     => 'processing',
							'started_at' => time(),
						),
						self::TOKEN_TTL_SECONDS
					);
				}

				$prompt_payload = PromptBuilder::build( $request );
				$gen            = $adapter->generate( $plain_key, $model, $prompt_payload, $timeout );
			} finally {
				if ( function_exists( 'sodium_memzero' ) ) {
					sodium_memzero( $plain_key );
				}
			}

			if ( ! $gen->ok ) {
				$err_status = $gen->error_code !== '' ? $gen->error_code : 'error';
				UsageLogger::record(
					array(
						'provider'    => $gen->provider,
						'model'       => $gen->model,
						'article_id'  => null,
						'job_id'      => null,
						'operation'   => 'article_generation',
						'tokens_in'   => $gen->tokens_in,
						'tokens_out'  => $gen->tokens_out,
						'duration_ms' => $gen->duration_ms,
						'status'      => $err_status,
						'cost_usd'    => null,
					)
				);
				Logger::warning(
					'generation',
					'Provider generation request failed.',
					array(
						'provider'    => $gen->provider,
						'model'       => $gen->model,
						'error_code'  => $err_status,
						'http_status' => $gen->http_status,
						'duration_ms' => $gen->duration_ms,
					)
				);
				return $this->failure_result(
					$err_status,
					$gen->message,
					$gen->provider,
					$gen->model,
					$gen->tokens_in,
					$gen->tokens_out,
					$gen->duration_ms
				);
			}

			// 6. Validate and sanitize generated output structure.
			try {
				$validated = ArticleValidator::validate(
					$gen->raw_text,
					$prompt_payload['available_categories'] ?? null
				);
			} catch ( ProviderException $e ) {
				UsageLogger::record(
					array(
						'provider'    => $gen->provider,
						'model'       => $gen->model,
						'article_id'  => null,
						'job_id'      => null,
						'operation'   => 'article_generation',
						'tokens_in'   => $gen->tokens_in,
						'tokens_out'  => $gen->tokens_out,
						'duration_ms' => $gen->duration_ms,
						'status'      => 'invalid_output',
						'cost_usd'    => null,
					)
				);
				Logger::warning(
					'generation',
					'Generated output failed structural validation.',
					array(
						'provider' => $gen->provider,
						'model'    => $gen->model,
					)
				);
				return $this->failure_result(
					'invalid_output',
					$e->getMessage(),
					$gen->provider,
					$gen->model,
					$gen->tokens_in,
					$gen->tokens_out,
					$gen->duration_ms
				);
			}

			// 7. Persist WordPress Draft + plugin tables with compensation.
			try {
				$saved = $this->articles->save_with_wp_draft(
					$validated + array( 'keyword' => $request->keyword ),
					$request->idempotency_key,
					$user_id
				);
			} catch ( \Throwable $e ) {
				UsageLogger::record(
					array(
						'provider'    => $gen->provider,
						'model'       => $gen->model,
						'article_id'  => null,
						'job_id'      => null,
						'operation'   => 'article_generation',
						'tokens_in'   => $gen->tokens_in,
						'tokens_out'  => $gen->tokens_out,
						'duration_ms' => $gen->duration_ms,
						'status'      => 'persist_failed',
						'cost_usd'    => null,
					)
				);
				Logger::error(
					'generation',
					'Article persistence failed after provider response; draft rolled back.',
					array(
						'provider' => $gen->provider,
						'model'    => $gen->model,
					)
				);
				return $this->failure_result(
					'persist_failed',
					__( 'Article was generated by the provider, but saving the local WordPress draft failed cleanly without leaving orphan data.', 'archondigital-autoblog' ),
					$gen->provider,
					$gen->model,
					$gen->tokens_in,
					$gen->tokens_out,
					$gen->duration_ms
				);
			}

			$article_id = (int) $saved['id'];
			$post_id    = (int) $saved['public_post_id'];

			if ( function_exists( 'set_transient' ) ) {
				set_transient(
					$tok_key,
					array(
						'status'     => 'completed',
						'article_id' => $article_id,
					),
					self::TOKEN_TTL_SECONDS
				);
			}

			UsageLogger::record(
				array(
					'provider'    => $gen->provider,
					'model'       => $gen->model,
					'article_id'  => $article_id,
					'job_id'      => null,
					'operation'   => 'article_generation',
					'tokens_in'   => $gen->tokens_in,
					'tokens_out'  => $gen->tokens_out,
					'duration_ms' => $gen->duration_ms,
					'status'      => 'success',
					'cost_usd'    => null,
				)
			);

			Logger::info(
				'generation',
				'Article draft generated.',
				array(
					'provider'    => $gen->provider,
					'model'       => $gen->model,
					'article_id'  => $article_id,
					'post_id'     => $post_id,
					'word_count'  => $validated['word_count'],
					'category_id' => $validated['category_id'],
					'tag_count'   => count( $validated['tags'] ),
					'has_keyword' => $request->keyword !== '',
				)
			);

			return array(
				'ok'           => true,
				'deduplicated' => false,
				'article_id'   => $article_id,
				'post_id'      => $post_id,
				'keyword'      => $request->keyword,
				'provider'     => $gen->provider,
				'model'        => $gen->model,
				'tokens_in'    => $gen->tokens_in,
				'tokens_out'   => $gen->tokens_out,
				'duration_ms'  => $gen->duration_ms,
				'error_code'   => '',
				'message'      => __( 'Article generated and saved as a WordPress Draft.', 'archondigital-autoblog' ),
			);
		} finally {
			if ( isset( $wpdb ) && $locked === 1 ) {
				$wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK( %s )', $lock_name ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			}
		}
	}

	/**
	 * @return array{
	 *   ok:bool,
	 *   deduplicated:bool,
	 *   article_id:?int,
	 *   post_id:?int,
	 *   keyword:string,
	 *   provider:string,
	 *   model:string,
	 *   tokens_in:?int,
	 *   tokens_out:?int,
	 *   duration_ms:int,
	 *   error_code:string,
	 *   message:string
	 * }
	 */
	private function failure_result(
		string $error_code,
		string $message,
		string $provider = '',
		string $model = '',
		?int $tokens_in = null,
		?int $tokens_out = null,
		int $duration_ms = 0
	): array {
		return array(
			'ok'           => false,
			'deduplicated' => false,
			'article_id'   => null,
			'post_id'      => null,
			'keyword'      => '',
			'provider'     => $provider,
			'model'        => $model,
			'tokens_in'    => $tokens_in,
			'tokens_out'   => $tokens_out,
			'duration_ms'  => max( 0, $duration_ms ),
			'error_code'   => $error_code,
			'message'      => $message,
		);
	}
}

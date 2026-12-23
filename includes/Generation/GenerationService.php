<?php
/**
 * Stage 3 & 4 single-article generation orchestrator (AI-only and Web Research).
 *
 * Execution invariants:
 * - Acquires a non-blocking MySQL advisory lock per (user, token) so parallel
 *   identical submissions cannot run concurrently.
 * - Verifies entitlement (Free for ai_only; Premium for web_research) and
 *   preflight provider/research readiness BEFORE consuming the one-time token.
 * - Verifies existing `adab_articles.idempotency_key`, recovers any orphan WP
 *   Draft matching `_adab_generation_token`, and prevents duplicate generation.
 * - Executes outbound Tavily search and LLM POST requests outside any DB
 *   transaction, with 0 automatic retries and zero silent fallback to AI-only
 *   when Web Research fails or yields 0 valid sources.
 * - Best-effort wipes decrypted API key material via sodium_memzero().
 * - Logs LLM usage and at most ONE Tavily `web_research` usage row per run,
 *   keeping `cost_usd = NULL`.
 *
 * @package ArchonDigital\AutoBlog
 */

namespace ArchonDigital\AutoBlog\Generation;

use ArchonDigital\AutoBlog\Features\FeatureManager;
use ArchonDigital\AutoBlog\Logging\Logger;
use ArchonDigital\AutoBlog\PromptStudio\LengthController;
use ArchonDigital\AutoBlog\PromptStudio\PromptEngine;
use ArchonDigital\AutoBlog\PromptStudio\PromptRepository;
use ArchonDigital\AutoBlog\PromptStudio\PromptStudioRequest;
use ArchonDigital\AutoBlog\PromptStudio\PromptStudioService;
use ArchonDigital\AutoBlog\Providers\ProviderConfigRepository;
use ArchonDigital\AutoBlog\Providers\ProviderException;
use ArchonDigital\AutoBlog\Providers\ProviderRegistry;
use ArchonDigital\AutoBlog\Providers\TextGenerationInterface;
use ArchonDigital\AutoBlog\Publishing\PublishingService;
use ArchonDigital\AutoBlog\Publishing\PublishingSettings;
use ArchonDigital\AutoBlog\Research\KeywordAnalyzer;
use ArchonDigital\AutoBlog\Research\ResearchConfigRepository;
use ArchonDigital\AutoBlog\Research\ResearchContextBuilder;
use ArchonDigital\AutoBlog\Research\ResearchProviderInterface;
use ArchonDigital\AutoBlog\Research\ResearchProviderRegistry;
use ArchonDigital\AutoBlog\Research\ResearchReferenceFormatter;
use ArchonDigital\AutoBlog\Research\ResearchRequest;
use ArchonDigital\AutoBlog\Research\ResearchResult;
use ArchonDigital\AutoBlog\Research\ResearchSourceRepository;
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

	/** @var ResearchProviderRegistry */
	private $research_registry;

	/** @var ResearchConfigRepository */
	private $research_config_repo;

	/** @var ResearchSourceRepository */
	private $research_sources;

	public function __construct(
		?ProviderRegistry $registry = null,
		?ProviderConfigRepository $config_repo = null,
		?ArticleRepository $articles = null,
		?FeatureManager $features = null,
		?SecretManager $secrets = null,
		?ResearchProviderRegistry $research_registry = null,
		?ResearchConfigRepository $research_config_repo = null,
		?ResearchSourceRepository $research_sources = null
	) {
		$this->registry             = $registry ?? new ProviderRegistry();
		$this->config_repo          = $config_repo ?? new ProviderConfigRepository( $this->registry );
		$this->research_sources     = $research_sources ?? new ResearchSourceRepository();
		$this->articles             = $articles ?? new ArticleRepository( null, $this->research_sources );
		$this->features             = $features ?? new FeatureManager();
		$this->secrets              = $secrets;
		$this->research_registry    = $research_registry ?? new ResearchProviderRegistry();
		$this->research_config_repo = $research_config_repo ?? new ResearchConfigRepository( $this->research_registry );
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
	 * Generate a single article via the active BYOK provider (and optional Web Research)
	 * and persist as a WordPress Draft.
	 *
	 * @return array{
	 *   ok:bool,
	 *   deduplicated:bool,
	 *   article_id:?int,
	 *   post_id:?int,
	 *   keyword:string,
	 *   research_mode:string,
	 *   source_count:int,
	 *   keyword_intent:?string,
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

		$is_web_research = $request->generation_mode === GenerationRequest::MODE_WEB_RESEARCH;
		if ( $is_web_research ) {
			if ( ! $this->features->is_available( 'source_research' ) || ! $this->features->is_available( 'keyword_research' ) ) {
				return $this->failure_result(
					'feature_unavailable',
					__( 'Web Research and Keyword Research require the Premium edition.', 'archondigital-autoblog' )
				);
			}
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
			// 1. Check persisted record by idempotency key before touching any provider.
			$existing = $this->articles->find_by_idempotency_key( $request->idempotency_key );
			if ( $existing !== null ) {
				$existing_id   = (int) $existing['id'];
				$existing_pid  = isset( $existing['public_post_id'] ) ? (int) $existing['public_post_id'] : null;
				$existing_kw   = $existing_pid !== null ? ArticleRepository::get_primary_keyword( $existing_pid ) : '';
				$existing_mode = $existing_pid !== null ? ArticleRepository::get_research_mode( $existing_pid ) : GenerationRequest::MODE_AI_ONLY;
				$source_count  = count( $this->research_sources->find_by_article_id( $existing_id ) );
				return array(
					'ok'             => true,
					'deduplicated'   => true,
					'article_id'     => $existing_id,
					'post_id'        => $existing_pid,
					'keyword'        => $existing_kw !== '' ? $existing_kw : $request->keyword,
					'research_mode'  => $existing_mode,
					'source_count'   => $source_count,
					'keyword_intent' => null,
					'provider'       => '',
					'model'          => '',
					'tokens_in'      => null,
					'tokens_out'     => null,
					'duration_ms'    => 0,
					'error_code'     => '',
					'message'        => __( 'This submission already generated a draft; returning the existing article without calling the provider again.', 'archondigital-autoblog' ),
				);
			}

			// 2. Check and recover any orphan WordPress Draft matching this token.
			$recovered = $this->articles->recover_orphan_draft_by_token( $request->idempotency_key, $user_id, $request->keyword );
			if ( $recovered !== null ) {
				$recovered_id   = (int) $recovered['id'];
				$recovered_pid  = isset( $recovered['public_post_id'] ) ? (int) $recovered['public_post_id'] : null;
				$recovered_kw   = $recovered_pid !== null ? ArticleRepository::get_primary_keyword( $recovered_pid ) : '';
				$recovered_mode = $recovered_pid !== null ? ArticleRepository::get_research_mode( $recovered_pid ) : GenerationRequest::MODE_AI_ONLY;
				$source_count   = count( $this->research_sources->find_by_article_id( $recovered_id ) );
				return array(
					'ok'             => true,
					'deduplicated'   => true,
					'article_id'     => $recovered_id,
					'post_id'        => $recovered_pid,
					'keyword'        => $recovered_kw !== '' ? $recovered_kw : $request->keyword,
					'research_mode'  => $recovered_mode,
					'source_count'   => $source_count,
					'keyword_intent' => null,
					'provider'       => '',
					'model'          => '',
					'tokens_in'      => null,
					'tokens_out'     => null,
					'duration_ms'    => 0,
					'error_code'     => '',
					'message'        => __( 'Recovered existing WordPress draft for this submission without calling the provider again.', 'archondigital-autoblog' ),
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

			// 3b. Stage 9.10: fail closed on missing/unapproved/tampered Prompt Studio snapshot BEFORE consuming token.
			$approved_snapshot      = null;
			$approved_snapshot_hash = '';
			$approved_prompt_id     = $request->approved_prompt_id;
			if ( $request->require_approved_prompt || $approved_prompt_id !== null ) {
				if ( $approved_prompt_id === null ) {
					return $this->failure_result(
						'prompt_not_approved',
						__( 'An approved Prompt Studio snapshot is required to generate this article.', 'archondigital-autoblog' )
					);
				}
				if ( is_array( $request->approved_prompt_snapshot ) ) {
					$computed_hash = PromptEngine::compute_snapshot_hash( $request->approved_prompt_snapshot );
					if ( $request->approved_snapshot_hash === '' || ! hash_equals( $request->approved_snapshot_hash, $computed_hash ) ) {
						return $this->failure_result(
							'prompt_snapshot_tampered',
							__( 'Approved prompt snapshot failed integrity verification.', 'archondigital-autoblog' )
						);
					}
					$approved_snapshot      = $request->approved_prompt_snapshot;
					$approved_snapshot_hash = $computed_hash;
				} else {
					$ps_service = new PromptStudioService( null, $this->features, $this->registry, $this->config_repo, $this->secrets );
					$resolved   = $ps_service->resolve_approved_snapshot_for_execution(
						$approved_prompt_id,
						$request->approved_snapshot_hash !== '' ? $request->approved_snapshot_hash : null,
						PromptStudioRequest::SCOPE_SINGLE,
						$user_id
					);
					if ( ! $resolved['ok'] || ! is_array( $resolved['snapshot'] ) ) {
						return $this->failure_result(
							$resolved['error_code'],
							$resolved['message']
						);
					}
					$approved_snapshot      = $resolved['snapshot'];
					$approved_snapshot_hash = $resolved['snapshot_hash'];
				}
			}

			// 4. Preflight LLM provider & master key BEFORE consuming token or calling Tavily/LLM.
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

			$plain_key    = null;
			$research_key = null;

			try {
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
					return $this->failure_result(
						'missing_key',
						__( 'No encrypted API key is stored for the active provider.', 'archondigital-autoblog' ),
						$active_id,
						$model
					);
				}

				// 4b. Preflight Research provider & key when Web Research mode is selected.
				$research_adapter = null;
				$research_timeout = ResearchConfigRepository::DEFAULT_TIMEOUT_SECONDS;
				$research_cfg     = null;
				if ( $is_web_research ) {
					$res_provider_id = $this->research_config_repo->get_active_provider();
					if ( $res_provider_id === null ) {
						return $this->failure_result(
							'no_active_research_provider',
							__( 'No active Web Research provider is configured. Configure and activate Tavily on the Providers screen first.', 'archondigital-autoblog' )
						);
					}

					$res_adapter = $this->research_registry->get( $res_provider_id );
					if ( ! ( $res_adapter instanceof ResearchProviderInterface ) ) {
						return $this->failure_result(
							'unsupported_research_provider',
							__( 'The active research provider is unsupported.', 'archondigital-autoblog' )
						);
					}
					$research_adapter = $res_adapter;
					$research_cfg     = $this->research_config_repo->get( $res_provider_id );
					$research_timeout = ResearchConfigRepository::sanitize_timeout(
						isset( $research_cfg['timeout_seconds'] )
							? (int) $research_cfg['timeout_seconds']
							: ResearchConfigRepository::DEFAULT_TIMEOUT_SECONDS
					);

					try {
						$research_key = $this->research_config_repo->decrypt_key( $res_provider_id, $this->secrets );
					} catch ( SecretUnavailableException $e ) {
						Logger::warning( 'research', 'Web Research aborted: master key unavailable.', array( 'provider' => $res_provider_id ) );
						return $this->failure_result(
							'secret_unavailable',
							__( 'Master key encryption is unavailable. Configure ADAB_MASTER_KEY before running Web Research.', 'archondigital-autoblog' )
						);
					} catch ( SecretDecryptionException $e ) {
						Logger::error( 'research', 'Web Research aborted: stored research key decryption failed.', array( 'provider' => $res_provider_id ) );
						return $this->failure_result(
							'secret_decryption_failed',
							__( 'Stored research API key could not be decrypted. Re-save your Tavily API key on the Providers page.', 'archondigital-autoblog' )
						);
					}

					if ( ! is_string( $research_key ) || trim( $research_key ) === '' ) {
						return $this->failure_result(
							'research_missing_key',
							__( 'No encrypted API key is stored for the active Web Research provider.', 'archondigital-autoblog' )
						);
					}
				}

				// 5. Consume the one-time token ONLY after all pre-flight checks succeed.
				$this->set_token_state(
					$tok_key,
					array(
						'status'     => 'processing',
						'started_at' => time(),
					)
				);

				// 5b. Run deterministic keyword analysis and Web Research (Stage 4) if requested.
				$keyword_analysis = null;
				$research_context = null;
				$research_result  = null;
				$tavily_logged    = false;

				if ( $is_web_research && $research_adapter !== null && is_string( $research_key ) ) {
					$keyword_analysis = KeywordAnalyzer::analyze( $request->keyword, $request->language );
					$research_req     = new ResearchRequest(
						$request->keyword,
						$request->search_depth,
						$keyword_analysis->suggested_topic_scope,
						$request->max_results,
						$request->time_range
					);

					try {
						$research_result = $research_adapter->search( $research_key, $research_req, $research_timeout );
					} finally {
						self::wipe_secret( $research_key );
					}

					if ( ! $research_result->ok ) {
						$res_err = $research_result->error_code !== '' ? $research_result->error_code : 'research_error';
						$this->set_token_state(
							$tok_key,
							array(
								'status'     => 'failed',
								'error_code' => $res_err,
							)
						);
						$this->log_research_usage_once( $research_result, $res_err, null, $tavily_logged );
						Logger::warning(
							'research',
							'Web Research request failed; aborting without AI-only fallback.',
							array(
								'provider'    => $research_result->provider,
								'error_code'  => $res_err,
								'http_status' => $research_result->http_status,
								'duration_ms' => $research_result->duration_ms,
							)
						);
						return $this->failure_result(
							$res_err,
							$research_result->message,
							$research_result->provider,
							'',
							null,
							null,
							$research_result->duration_ms,
							$request->generation_mode,
							$keyword_analysis->intent
						);
					}

					$research_context = ResearchContextBuilder::build(
						$research_result,
						$keyword_analysis,
						$request->idempotency_key
					);

					if ( ! $research_context->has_sources() ) {
						$this->set_token_state(
							$tok_key,
							array(
								'status'     => 'failed',
								'error_code' => 'no_valid_sources',
							)
						);
						$this->log_research_usage_once( $research_result, 'no_valid_sources', null, $tavily_logged );
						Logger::warning(
							'research',
							'Web Research returned zero valid safe sources after validation; aborting.',
							array(
								'provider'       => $research_result->provider,
								'rejected_count' => $research_context->rejected_count,
								'duration_ms'    => $research_result->duration_ms,
							)
						);
						return $this->failure_result(
							'no_valid_sources',
							__( 'Web Research returned no valid safe sources for this keyword. No draft was generated.', 'archondigital-autoblog' ),
							$research_result->provider,
							'',
							null,
							null,
							$research_result->duration_ms,
							$request->generation_mode,
							$keyword_analysis->intent
						);
					}
				}

				// 6. Execute single non-retried LLM generation OUTSIDE any DB transaction.
				$prompt_payload = $approved_snapshot !== null
					? PromptEngine::build_execution_payload( $approved_snapshot, $request, null, $research_context )
					: PromptBuilder::build( $request, null, $research_context );
				$gen            = $adapter->generate( $plain_key, $model, $prompt_payload, $timeout );

				// Optional bounded single expansion pass when approved prompt opts in and output is below min words.
				$expansion_attempts = 0;
				$expanded_raw_text  = null;
				$length_targets     = ( $approved_snapshot !== null && is_array( $approved_snapshot['length_targets'] ?? null ) )
					? $approved_snapshot['length_targets']
					: LengthController::targets_for_preset( $request->length );
				$allow_auto_expand  = $approved_snapshot !== null
					&& ! empty( $approved_snapshot['requirements']['auto_expand_once'] );
				if ( $gen->ok && $allow_auto_expand ) {
					$allowed_pre = $research_context !== null ? $research_context->allowed_urls : null;
					try {
						$first_val    = ArticleValidator::validate( $gen->raw_text, $prompt_payload['available_categories'] ?? null, $allowed_pre );
						$first_report = LengthController::evaluate( $first_val['content_html'], $length_targets, 0 );
						if ( LengthController::should_attempt_expansion( $first_report, 0 ) ) {
							$expansion_attempts = 1;
							$exp_payload        = PromptEngine::build_expansion_payload( $prompt_payload, $first_val, $first_report );
							$exp_gen            = $adapter->generate( $plain_key, $model, $exp_payload, $timeout );
							UsageLogger::record(
								array(
									'provider'    => $exp_gen->provider,
									'model'       => $exp_gen->model,
									'article_id'  => null,
									'job_id'      => null,
									'operation'   => 'article_length_expansion',
									'tokens_in'   => $exp_gen->tokens_in,
									'tokens_out'  => $exp_gen->tokens_out,
									'duration_ms' => $exp_gen->duration_ms,
									'status'      => $exp_gen->ok ? 'success' : ( $exp_gen->error_code !== '' ? $exp_gen->error_code : 'error' ),
									'cost_usd'    => null,
								)
							);
							if ( $exp_gen->ok ) {
								$exp_val    = ArticleValidator::validate( $exp_gen->raw_text, $prompt_payload['available_categories'] ?? null, $allowed_pre );
								$exp_report = LengthController::evaluate( $exp_val['content_html'], $length_targets, 1 );
								if ( $exp_report['actual_words'] > $first_report['actual_words'] ) {
									$expanded_raw_text = $exp_gen->raw_text;
								}
							}
						}
					} catch ( ProviderException $e ) {
						// Defer primary validation error handling below without infinite loops.
					}
				}
			} finally {
				self::wipe_secret( $plain_key );
				self::wipe_secret( $research_key );
			}

			if ( ! $gen->ok ) {
				$err_status = $gen->error_code !== '' ? $gen->error_code : 'error';
				$this->set_token_state(
					$tok_key,
					array(
						'status'     => 'failed',
						'error_code' => $err_status,
					)
				);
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
				$this->log_research_usage_once( $research_result, 'success', null, $tavily_logged );
				$warn_context = array(
					'provider'        => $gen->provider,
					'model'           => $gen->model,
					'error_code'      => $err_status,
					'http_status'     => $gen->http_status,
					'upstream_status' => $gen->upstream_status !== '' ? $gen->upstream_status : null,
					'duration_ms'     => $gen->duration_ms,
				);
				if ( $gen->error_detail !== '' ) {
					$warn_context['upstream_message'] = $gen->error_detail;
				}
				Logger::warning(
					'generation',
					'Provider generation request failed.',
					$warn_context
				);
				return $this->failure_result(
					$err_status,
					$gen->message,
					$gen->provider,
					$gen->model,
					$gen->tokens_in,
					$gen->tokens_out,
					$gen->duration_ms,
					$request->generation_mode,
					$keyword_analysis !== null ? $keyword_analysis->intent : null
				);
			}

			// 7. Validate and sanitize generated output structure (and disallow ungrounded URLs in Web Research mode).
			$allowed_urls = $research_context !== null ? $research_context->allowed_urls : null;
			try {
				$validated = ArticleValidator::validate(
					$expanded_raw_text !== null ? $expanded_raw_text : $gen->raw_text,
					$prompt_payload['available_categories'] ?? null,
					$allowed_urls
				);
			} catch ( ProviderException $e ) {
				$this->set_token_state(
					$tok_key,
					array(
						'status'     => 'failed',
						'error_code' => 'invalid_output',
					)
				);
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
				$this->log_research_usage_once( $research_result, 'success', null, $tavily_logged );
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
					$gen->duration_ms,
					$request->generation_mode,
					$keyword_analysis !== null ? $keyword_analysis->intent : null
				);
			}

			// 7b. Measure actual plain-text words/chars honestly against requested target BEFORE appending references.
			$length_report = LengthController::evaluate( $validated['content_html'], $length_targets, $expansion_attempts );

			// 8. Append deterministic References section strictly from validated sources (never LLM URLs).
			if ( $research_context !== null && $research_context->has_sources() ) {
				$validated['content_html'] = ResearchReferenceFormatter::append_references(
					$validated['content_html'],
					$research_context->sources,
					$request->language
				);
			}

			// 9. Persist WordPress Draft + plugin tables atomically with rollback compensation.
			try {
				$saved = $this->articles->save_with_wp_draft(
					$validated + array( 'keyword' => $request->keyword ),
					$request->idempotency_key,
					$user_id,
					null,
					$research_context,
					$request->generation_mode
				);
			} catch ( \Throwable $e ) {
				$this->set_token_state(
					$tok_key,
					array(
						'status'     => 'failed',
						'error_code' => 'persist_failed',
					)
				);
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
				$this->log_research_usage_once( $research_result, 'success', null, $tavily_logged );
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
					$gen->duration_ms,
					$request->generation_mode,
					$keyword_analysis !== null ? $keyword_analysis->intent : null
				);
			}

			$article_id   = (int) $saved['id'];
			$post_id      = (int) $saved['public_post_id'];
			$source_count = $research_context !== null ? $research_context->source_count() : 0;

			if ( $post_id > 0 && function_exists( 'update_post_meta' ) ) {
				update_post_meta( $post_id, '_adab_length_validation', $length_report );
				if ( $approved_prompt_id !== null && $approved_snapshot_hash !== '' ) {
					update_post_meta( $post_id, '_adab_prompt_id', $approved_prompt_id );
					update_post_meta( $post_id, '_adab_prompt_snapshot_hash', $approved_snapshot_hash );
				}
			}
			if ( $approved_prompt_id !== null && ! is_array( $request->approved_prompt_snapshot ) ) {
				( new PromptRepository() )->mark_used( $approved_prompt_id );
			}

			$this->set_token_state(
				$tok_key,
				array(
					'status'     => 'completed',
					'article_id' => $article_id,
				)
			);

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
			$this->log_research_usage_once( $research_result, 'success', $article_id, $tavily_logged );

			$post_status    = 'draft';
			$auto_published = false;
			if ( PublishingSettings::is_auto_publish_enabled() ) {
				$pub_res = ( new PublishingService( $this->articles, null, null, $this->features ) )
					->try_auto_publish( $article_id, $user_id, null );
				if ( ! empty( $pub_res['ok'] ) && empty( $pub_res['noop'] ) && ( $pub_res['post_status'] ?? '' ) === 'publish' ) {
					$post_status    = 'publish';
					$auto_published = true;
				}
			}

			Logger::info(
				'generation',
				'Article draft generated.',
				array(
					'provider'       => $gen->provider,
					'model'          => $gen->model,
					'article_id'     => $article_id,
					'post_id'        => $post_id,
					'post_status'    => $post_status,
					'auto_published' => $auto_published,
					'word_count'     => $validated['word_count'],
					'category_id'    => $validated['category_id'],
					'tag_count'      => count( $validated['tags'] ),
					'has_keyword'    => $request->keyword !== '',
					'research_mode'  => $request->generation_mode,
					'source_count'   => $source_count,
				)
			);

			return array(
				'ok'             => true,
				'deduplicated'   => false,
				'article_id'     => $article_id,
				'post_id'        => $post_id,
				'post_status'    => $post_status,
				'auto_published' => $auto_published,
				'keyword'        => $request->keyword,
				'research_mode'  => $request->generation_mode,
				'source_count'   => $source_count,
				'keyword_intent' => $keyword_analysis !== null ? $keyword_analysis->intent : null,
				'provider'       => $gen->provider,
				'model'          => $gen->model,
				'tokens_in'      => $gen->tokens_in,
				'tokens_out'     => $gen->tokens_out,
				'duration_ms'    => $gen->duration_ms,
				'prompt_id'            => $approved_prompt_id,
				'prompt_snapshot_hash' => $approved_snapshot_hash,
				'length_report'        => $length_report,
				'error_code'           => '',
				'message'        => $auto_published
					? __( 'Article generated, passed Quality Gate, and was auto-published.', 'archondigital-autoblog' )
					: __( 'Article generated and saved as a WordPress Draft.', 'archondigital-autoblog' ),
			);
		} finally {
			if ( isset( $wpdb ) && $locked === 1 ) {
				$wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK( %s )', $lock_name ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			}
		}
	}

	/**
	 * Record Tavily/Research search usage AT MOST ONCE per generation request.
	 * Note: 'success' means the Tavily search request itself succeeded with
	 * valid sources, independent of downstream LLM/validator/draft outcomes.
	 */
	private function log_research_usage_once(
		?ResearchResult $research_result,
		string $status,
		?int $article_id,
		bool &$already_logged
	): void {
		if ( $research_result === null || $already_logged ) {
			return;
		}
		$already_logged = true;

		UsageLogger::record(
			array(
				'provider'    => $research_result->provider,
				'model'       => null,
				'article_id'  => $article_id,
				'job_id'      => null,
				'operation'   => 'web_research',
				'tokens_in'   => null,
				'tokens_out'  => null,
				'units'       => $research_result->credits_used,
				'duration_ms' => $research_result->duration_ms,
				'status'      => $status,
				'cost_usd'    => null,
			)
		);
	}

	/**
	 * Execute the Stage 5 bulk job generation pipeline OUTSIDE any DB transaction:
	 * preflight LLM + optional Research -> Tavily search (0 fallback) -> LLM (0 retries) ->
	 * ArticleValidator -> ResearchReferenceFormatter.
	 *
	 * Does NOT write to wp_posts, adab_articles, or adab_jobs; returns the
	 * validated payload and usage telemetry so BatchWorker can run Gate B/C
	 * and commit before post-commit usage/taxonomy effects.
	 *
	 * @return array{
	 *   ok:bool,
	 *   error_code:string,
	 *   message:string,
	 *   provider:string,
	 *   model:string,
	 *   tokens_in:?int,
	 *   tokens_out:?int,
	 *   duration_ms:int,
	 *   validated:?array<string,mixed>,
	 *   research_context:?ResearchContext,
	 *   research_result:?ResearchResult,
	 *   keyword_analysis:?\ArchonDigital\AutoBlog\Research\KeywordAnalysisResult,
	 *   research_usage_status:?string,
	 *   generation_usage_status:?string
	 * }
	 */
	public function generate_payload_for_job( GenerationRequest $request, int $job_id ): array {
		if ( ! $this->features->is_available( 'bulk_generation' ) || ! $this->features->is_available( 'batch_processing' ) ) {
			return $this->bulk_pipeline_error(
				'feature_unavailable',
				__( 'Bulk generation requires the Premium edition.', 'archondigital-autoblog' )
			);
		}

		$is_web_research = $request->generation_mode === GenerationRequest::MODE_WEB_RESEARCH;
		if ( $is_web_research ) {
			if ( ! $this->features->is_available( 'source_research' ) || ! $this->features->is_available( 'keyword_research' ) ) {
				return $this->bulk_pipeline_error(
					'feature_unavailable',
					__( 'Web Research and Keyword Research require the Premium edition.', 'archondigital-autoblog' )
				);
			}
		}

		// Stage 9.10: verify frozen approved Prompt Studio snapshot integrity BEFORE calling any provider.
		$bulk_approved_snapshot = null;
		$bulk_snapshot_hash     = '';
		if ( is_array( $request->approved_prompt_snapshot ) ) {
			$computed_bulk_hash = PromptEngine::compute_snapshot_hash( $request->approved_prompt_snapshot );
			if ( $request->approved_snapshot_hash === '' || ! hash_equals( $request->approved_snapshot_hash, $computed_bulk_hash ) ) {
				return $this->bulk_pipeline_error(
					'prompt_snapshot_tampered',
					__( 'Frozen approved prompt snapshot failed integrity verification.', 'archondigital-autoblog' )
				);
			}
			$bulk_sys  = trim( (string) ( $request->approved_prompt_snapshot['system_prompt'] ?? '' ) );
			$bulk_user = trim( (string) ( $request->approved_prompt_snapshot['user_prompt'] ?? '' ) );
			if ( $bulk_sys === '' || $bulk_user === '' ) {
				return $this->bulk_pipeline_error(
					'prompt_snapshot_empty',
					__( 'Frozen approved prompt snapshot is empty.', 'archondigital-autoblog' )
				);
			}
			$bulk_approved_snapshot = $request->approved_prompt_snapshot;
			$bulk_snapshot_hash     = $computed_bulk_hash;
		}

		$active_id = $this->config_repo->get_active_provider();
		if ( $active_id === null ) {
			return $this->bulk_pipeline_error(
				'no_active_provider',
				__( 'No active AI provider is configured.', 'archondigital-autoblog' )
			);
		}

		$adapter = $this->registry->get( $active_id );
		if ( ! ( $adapter instanceof TextGenerationInterface ) ) {
			return $this->bulk_pipeline_error(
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

		$plain_key        = null;
		$research_key     = null;
		$research_adapter = null;
		$research_timeout = ResearchConfigRepository::DEFAULT_TIMEOUT_SECONDS;
		$research_result  = null;
		$research_context = null;
		$keyword_analysis = null;

		try {
			try {
				$plain_key = $this->config_repo->decrypt_key( $active_id, $this->secrets );
			} catch ( SecretUnavailableException $e ) {
				return $this->bulk_pipeline_error(
					'secret_unavailable',
					__( 'Master key encryption is unavailable.', 'archondigital-autoblog' ),
					$active_id,
					$model
				);
			} catch ( SecretDecryptionException $e ) {
				return $this->bulk_pipeline_error(
					'secret_decryption_failed',
					__( 'Stored API key could not be decrypted.', 'archondigital-autoblog' ),
					$active_id,
					$model
				);
			}

			if ( ! is_string( $plain_key ) || trim( $plain_key ) === '' ) {
				return $this->bulk_pipeline_error(
					'missing_key',
					__( 'No encrypted API key is stored for the active provider.', 'archondigital-autoblog' ),
					$active_id,
					$model
				);
			}

			if ( $is_web_research ) {
				$res_provider_id = $this->research_config_repo->get_active_provider();
				if ( $res_provider_id === null ) {
					return $this->bulk_pipeline_error(
						'no_active_research_provider',
						__( 'No active Web Research provider is configured.', 'archondigital-autoblog' )
					);
				}

				$res_adapter = $this->research_registry->get( $res_provider_id );
				if ( ! ( $res_adapter instanceof ResearchProviderInterface ) ) {
					return $this->bulk_pipeline_error(
						'unsupported_research_provider',
						__( 'The active research provider is unsupported.', 'archondigital-autoblog' )
					);
				}

				$research_adapter = $res_adapter;
				$research_cfg     = $this->research_config_repo->get( $res_provider_id );
				$research_timeout = ResearchConfigRepository::sanitize_timeout(
					isset( $research_cfg['timeout_seconds'] )
						? (int) $research_cfg['timeout_seconds']
						: ResearchConfigRepository::DEFAULT_TIMEOUT_SECONDS
				);

				try {
					$research_key = $this->research_config_repo->decrypt_key( $res_provider_id, $this->secrets );
				} catch ( SecretUnavailableException $e ) {
					return $this->bulk_pipeline_error(
						'secret_unavailable',
						__( 'Master key encryption is unavailable.', 'archondigital-autoblog' )
					);
				} catch ( SecretDecryptionException $e ) {
					return $this->bulk_pipeline_error(
						'secret_decryption_failed',
						__( 'Stored research API key could not be decrypted.', 'archondigital-autoblog' )
					);
				}

				if ( ! is_string( $research_key ) || trim( $research_key ) === '' ) {
					return $this->bulk_pipeline_error(
						'research_missing_key',
						__( 'No encrypted API key is stored for the active Web Research provider.', 'archondigital-autoblog' )
					);
				}

				$keyword_analysis = KeywordAnalyzer::analyze( $request->keyword, $request->language );
				$research_req     = new ResearchRequest(
					$request->keyword,
					$request->search_depth,
					$keyword_analysis->suggested_topic_scope,
					$request->max_results,
					$request->time_range
				);

				try {
					$research_result = $research_adapter->search( $research_key, $research_req, $research_timeout );
				} finally {
					self::wipe_secret( $research_key );
				}

				if ( ! $research_result->ok ) {
					$res_err = $research_result->error_code !== '' ? $research_result->error_code : 'research_error';
					return $this->bulk_pipeline_error(
						$res_err,
						$research_result->message,
						$research_result->provider,
						'',
						null,
						null,
						$research_result->duration_ms,
						$research_result,
						$keyword_analysis,
						$res_err,
						null
					);
				}

				$research_context = ResearchContextBuilder::build(
					$research_result,
					$keyword_analysis,
					$request->idempotency_key
				);

				if ( ! $research_context->has_sources() ) {
					return $this->bulk_pipeline_error(
						'no_valid_sources',
						__( 'Web Research returned no valid safe sources for this keyword.', 'archondigital-autoblog' ),
						$research_result->provider,
						'',
						null,
						null,
						$research_result->duration_ms,
						$research_result,
						$keyword_analysis,
						'no_valid_sources',
						null
					);
				}
			}

			$prompt_payload = $bulk_approved_snapshot !== null
				? PromptEngine::build_execution_payload( $bulk_approved_snapshot, $request, null, $research_context )
				: PromptBuilder::build( $request, null, $research_context );
			$gen            = $adapter->generate( $plain_key, $model, $prompt_payload, $timeout );
		} finally {
			self::wipe_secret( $plain_key );
			self::wipe_secret( $research_key );
		}

		if ( ! $gen->ok ) {
			$err_status = $gen->error_code !== '' ? $gen->error_code : 'error';
			return $this->bulk_pipeline_error(
				$err_status,
				$gen->message,
				$gen->provider,
				$gen->model,
				$gen->tokens_in,
				$gen->tokens_out,
				$gen->duration_ms,
				$research_result,
				$keyword_analysis,
				$research_result !== null ? 'success' : null,
				$err_status
			);
		}

		$allowed_urls = $research_context !== null ? $research_context->allowed_urls : null;
		try {
			$validated = ArticleValidator::validate(
				$gen->raw_text,
				$prompt_payload['available_categories'] ?? null,
				$allowed_urls
			);
		} catch ( ProviderException $e ) {
			return $this->bulk_pipeline_error(
				'invalid_output',
				$e->getMessage(),
				$gen->provider,
				$gen->model,
				$gen->tokens_in,
				$gen->tokens_out,
				$gen->duration_ms,
				$research_result,
				$keyword_analysis,
				$research_result !== null ? 'success' : null,
				'invalid_output'
			);
		}

		$bulk_targets = ( $bulk_approved_snapshot !== null && is_array( $bulk_approved_snapshot['length_targets'] ?? null ) )
			? $bulk_approved_snapshot['length_targets']
			: LengthController::targets_for_preset( $request->length );
		$bulk_length_report = LengthController::evaluate( $validated['content_html'], $bulk_targets, 0 );

		if ( $research_context !== null && $research_context->has_sources() ) {
			$validated['content_html'] = ResearchReferenceFormatter::append_references(
				$validated['content_html'],
				$research_context->sources,
				$request->language
			);
		}

		return array(
			'ok'                      => true,
			'error_code'              => '',
			'message'                 => __( 'Article payload generated.', 'archondigital-autoblog' ),
			'provider'                => $gen->provider,
			'model'                   => $gen->model,
			'tokens_in'               => $gen->tokens_in,
			'tokens_out'              => $gen->tokens_out,
			'duration_ms'             => $gen->duration_ms,
			'validated'               => $validated,
			'length_report'           => $bulk_length_report,
			'prompt_id'               => $request->approved_prompt_id,
			'prompt_snapshot_hash'    => $bulk_snapshot_hash,
			'research_context'        => $research_context,
			'research_result'         => $research_result,
			'keyword_analysis'        => $keyword_analysis,
			'research_usage_status'   => $research_result !== null ? 'success' : null,
			'generation_usage_status' => 'success',
		);
	}

	/**
	 * Record Stage 5 bulk job usage rows post-commit with `job_id` and `article_id`.
	 *
	 * @param array<string,mixed> $pipeline_result
	 */
	public function record_job_usage_post_commit(
		array $pipeline_result,
		int $job_id,
		?int $article_id = null,
		?string $override_gen_status = null
	): void {
		$gen_status = $override_gen_status ?? ( $pipeline_result['generation_usage_status'] ?? null );
		if ( is_string( $gen_status ) && $gen_status !== '' && ! empty( $pipeline_result['provider'] ) ) {
			UsageLogger::record(
				array(
					'provider'    => (string) $pipeline_result['provider'],
					'model'       => isset( $pipeline_result['model'] ) && $pipeline_result['model'] !== '' ? (string) $pipeline_result['model'] : null,
					'article_id'  => $article_id,
					'job_id'      => $job_id > 0 ? $job_id : null,
					'operation'   => 'article_generation',
					'tokens_in'   => isset( $pipeline_result['tokens_in'] ) ? $pipeline_result['tokens_in'] : null,
					'tokens_out'  => isset( $pipeline_result['tokens_out'] ) ? $pipeline_result['tokens_out'] : null,
					'duration_ms' => isset( $pipeline_result['duration_ms'] ) ? (int) $pipeline_result['duration_ms'] : 0,
					'status'      => $gen_status,
					'cost_usd'    => null,
				)
			);
		}

		$res_status      = $pipeline_result['research_usage_status'] ?? null;
		$research_result = $pipeline_result['research_result'] ?? null;
		if ( is_string( $res_status ) && $res_status !== '' && $research_result instanceof ResearchResult ) {
			UsageLogger::record(
				array(
					'provider'    => $research_result->provider,
					'model'       => null,
					'article_id'  => $article_id,
					'job_id'      => $job_id > 0 ? $job_id : null,
					'operation'   => 'web_research',
					'tokens_in'   => null,
					'tokens_out'  => null,
					'units'       => $research_result->credits_used,
					'duration_ms' => $research_result->duration_ms,
					'status'      => $res_status,
					'cost_usd'    => null,
				)
			);
		}
	}

	/**
	 * @return array<string,mixed>
	 */
	private function bulk_pipeline_error(
		string $error_code,
		string $message,
		string $provider = '',
		string $model = '',
		?int $tokens_in = null,
		?int $tokens_out = null,
		int $duration_ms = 0,
		?ResearchResult $research_result = null,
		?\ArchonDigital\AutoBlog\Research\KeywordAnalysisResult $keyword_analysis = null,
		?string $research_usage_status = null,
		?string $generation_usage_status = null
	): array {
		return array(
			'ok'                      => false,
			'error_code'              => $error_code,
			'message'                 => $message,
			'provider'                => $provider,
			'model'                   => $model,
			'tokens_in'               => $tokens_in,
			'tokens_out'              => $tokens_out,
			'duration_ms'             => max( 0, $duration_ms ),
			'validated'               => null,
			'research_context'        => null,
			'research_result'         => $research_result,
			'keyword_analysis'        => $keyword_analysis,
			'research_usage_status'   => $research_usage_status,
			'generation_usage_status' => $generation_usage_status,
		);
	}

	/**
	 * @param array<string,mixed> $state
	 */
	private function set_token_state( string $tok_key, array $state ): void {
		if ( function_exists( 'set_transient' ) ) {
			set_transient( $tok_key, $state, self::TOKEN_TTL_SECONDS );
		}
	}

	/**
	 * @param mixed $secret
	 */
	private static function wipe_secret( &$secret ): void {
		if ( is_string( $secret ) && $secret !== '' && function_exists( 'sodium_memzero' ) ) {
			sodium_memzero( $secret );
		}
		$secret = null;
	}

	/**
	 * @return array{
	 *   ok:bool,
	 *   deduplicated:bool,
	 *   article_id:?int,
	 *   post_id:?int,
	 *   keyword:string,
	 *   research_mode:string,
	 *   source_count:int,
	 *   keyword_intent:?string,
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
		int $duration_ms = 0,
		string $research_mode = GenerationRequest::MODE_AI_ONLY,
		?string $keyword_intent = null
	): array {
		return array(
			'ok'             => false,
			'deduplicated'   => false,
			'article_id'     => null,
			'post_id'        => null,
			'keyword'        => '',
			'research_mode'  => $research_mode,
			'source_count'   => 0,
			'keyword_intent' => $keyword_intent,
			'provider'       => $provider,
			'model'          => $model,
			'tokens_in'      => $tokens_in,
			'tokens_out'     => $tokens_out,
			'duration_ms'    => max( 0, $duration_ms ),
			'error_code'     => $error_code,
			'message'        => $message,
		);
	}
}

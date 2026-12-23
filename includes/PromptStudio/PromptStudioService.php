<?php
/**
 * Orchestration service for Stage 9.10 Prompt Studio & Approval Workflow.
 *
 * Enforces capability/ownership checks, feature availability, explicit approval
 * transitions, immutable snapshot integrity, and fail-closed error handling.
 *
 * @package ArchonDigital\AutoBlog
 */

namespace ArchonDigital\AutoBlog\PromptStudio;

use ArchonDigital\AutoBlog\Features\FeatureManager;
use ArchonDigital\AutoBlog\Logging\Logger;
use ArchonDigital\AutoBlog\Providers\ProviderConfigRepository;
use ArchonDigital\AutoBlog\Providers\ProviderRegistry;
use ArchonDigital\AutoBlog\Security\Capabilities;
use ArchonDigital\AutoBlog\Security\SecretManager;

defined( 'ABSPATH' ) || exit;

final class PromptStudioService {

	/** @var PromptRepository */
	private $repo;

	/** @var FeatureManager */
	private $features;

	/** @var ProviderRegistry */
	private $provider_reg;

	/** @var ProviderConfigRepository */
	private $provider_cfg;

	/** @var SecretManager|null */
	private $secrets;

	public function __construct(
		?PromptRepository $repo = null,
		?FeatureManager $features = null,
		?ProviderRegistry $provider_reg = null,
		?ProviderConfigRepository $provider_cfg = null,
		?SecretManager $secrets = null
	) {
		$this->repo         = $repo ?? new PromptRepository();
		$this->features     = $features ?? new FeatureManager();
		$this->provider_reg = $provider_reg ?? new ProviderRegistry();
		$this->provider_cfg = $provider_cfg ?? new ProviderConfigRepository( $this->provider_reg );
		$this->secrets      = $secrets;
	}

	/**
	 * Verify current user can access or mutate a specific prompt record.
	 *
	 * @return array{ok:bool,error_code:string,message:string,prompt:?array<string,mixed>}
	 */
	public function authorize_access( int $prompt_id, int $user_id ): array {
		if ( ! $this->features->is_available( 'prompt_studio' ) ) {
			return array(
				'ok'         => false,
				'error_code' => 'feature_unavailable',
				'message'    => __( 'Prompt Studio is currently unavailable.', 'archondigital-autoblog' ),
				'prompt'     => null,
			);
		}
		if ( $prompt_id <= 0 ) {
			return array(
				'ok'         => false,
				'error_code' => 'invalid_prompt_id',
				'message'    => __( 'Invalid prompt ID.', 'archondigital-autoblog' ),
				'prompt'     => null,
			);
		}
		$prompt = $this->repo->find_by_id( $prompt_id );
		if ( $prompt === null ) {
			return array(
				'ok'         => false,
				'error_code' => 'not_found',
				'message'    => __( 'Prompt record not found.', 'archondigital-autoblog' ),
				'prompt'     => null,
			);
		}
		$owner_id = (int) ( $prompt['user_id'] ?? 0 );
		if ( $owner_id > 0 && $user_id > 0 && $owner_id !== $user_id && ! Capabilities::can( Capabilities::MANAGE_SETTINGS ) ) {
			return array(
				'ok'         => false,
				'error_code' => 'forbidden',
				'message'    => __( 'You do not have permission to access this prompt.', 'archondigital-autoblog' ),
				'prompt'     => null,
			);
		}

		return array(
			'ok'         => true,
			'error_code' => '',
			'message'    => '',
			'prompt'     => $prompt,
		);
	}

	/**
	 * Create a new draft prompt (deterministic or AI-assisted). Never auto-approves.
	 *
	 * @return array<string,mixed>
	 */
	public function create_prompt( PromptStudioRequest $request, int $user_id ): array {
		if ( ! $this->features->is_available( 'prompt_studio' ) ) {
			return array(
				'ok'         => false,
				'error_code' => 'feature_unavailable',
				'message'    => __( 'Prompt Studio is currently unavailable.', 'archondigital-autoblog' ),
			);
		}

		if ( $request->workflow_scope === PromptStudioRequest::SCOPE_BULK
			&& ( ! $this->features->is_available( 'bulk_generation' ) || ! $this->features->is_available( 'batch_processing' ) ) ) {
			return array(
				'ok'         => false,
				'error_code' => 'feature_unavailable',
				'message'    => __( 'Bulk Prompt Studio templates require the Premium edition.', 'archondigital-autoblog' ),
			);
		}

		if ( $request->generation_method === PromptStudioRequest::METHOD_AI ) {
			$generated = PromptEngine::generate_with_ai( $request, $this->provider_reg, $this->provider_cfg, $this->secrets );
			if ( ! $generated['ok'] ) {
				return array(
					'ok'         => false,
					'error_code' => $generated['error_code'],
					'message'    => $generated['message'],
				);
			}
			$change_note = 'Initial AI-assisted prompt draft (' . $generated['provider'] . ')';
		} else {
			$generated   = PromptEngine::build_deterministic( $request );
			$change_note = 'Initial structured prompt draft';
		}

		try {
			$prompt = $this->repo->create_with_version( $request, $generated, $user_id, $change_note );
		} catch ( \Throwable $e ) {
			Logger::error( 'prompt_studio', 'Failed creating prompt record.' );
			return array(
				'ok'         => false,
				'error_code' => 'persist_failed',
				'message'    => __( 'Failed saving the prompt draft to the database.', 'archondigital-autoblog' ),
			);
		}

		Logger::info(
			'prompt_studio',
			'Prompt draft created.',
			array(
				'prompt_id' => (int) $prompt['id'],
				'scope'     => $request->workflow_scope,
				'source'    => (string) ( $generated['source'] ?? 'deterministic' ),
			)
		);

		return array(
			'ok'        => true,
			'prompt'    => $prompt,
			'prompt_id' => (int) $prompt['id'],
			'message'   => __( 'Prompt draft created. Review it carefully and click Approve Prompt before generating articles.', 'archondigital-autoblog' ),
		);
	}

	/**
	 * Save a manual edit as a new version and invalidate any previous approval.
	 *
	 * @return array<string,mixed>
	 */
	public function edit_prompt(
		int $prompt_id,
		string $system_prompt,
		string $user_prompt,
		string $change_note,
		int $user_id
	): array {
		$auth = $this->authorize_access( $prompt_id, $user_id );
		if ( ! $auth['ok'] ) {
			return $auth;
		}
		if ( (string) ( $auth['prompt']['status'] ?? '' ) === PromptRepository::STATUS_ARCHIVED ) {
			return array(
				'ok'         => false,
				'error_code' => 'archived',
				'message'    => __( 'Archived prompts cannot be edited.', 'archondigital-autoblog' ),
			);
		}

		$was_approved = in_array(
			(string) ( $auth['prompt']['status'] ?? '' ),
			array( PromptRepository::STATUS_APPROVED, PromptRepository::STATUS_USED ),
			true
		);

		try {
			$updated = $this->repo->add_new_version_and_invalidate_approval(
				$prompt_id,
				$system_prompt,
				$user_prompt,
				'manual',
				$user_id,
				$change_note !== '' ? $change_note : 'Manual prompt edit'
			);
		} catch ( \InvalidArgumentException $e ) {
			return array(
				'ok'         => false,
				'error_code' => 'invalid_input',
				'message'    => $e->getMessage(),
			);
		} catch ( \Throwable $e ) {
			Logger::error( 'prompt_studio', 'Failed saving edited prompt version.', array( 'prompt_id' => $prompt_id ) );
			return array(
				'ok'         => false,
				'error_code' => 'persist_failed',
				'message'    => __( 'Failed saving the edited prompt version.', 'archondigital-autoblog' ),
			);
		}

		return array(
			'ok'                  => true,
			'prompt'              => $updated,
			'prompt_id'           => $prompt_id,
			'approval_invalidated' => $was_approved,
			'message'             => $was_approved
				? __( 'New version saved. Previous approval was invalidated — review and approve again before generating.', 'archondigital-autoblog' )
				: __( 'New prompt version saved as draft.', 'archondigital-autoblog' ),
		);
	}

	/**
	 * Regenerate a prompt version from stored settings and invalidate prior approval.
	 *
	 * @return array<string,mixed>
	 */
	public function regenerate_prompt( int $prompt_id, string $method, int $user_id ): array {
		$auth = $this->authorize_access( $prompt_id, $user_id );
		if ( ! $auth['ok'] ) {
			return $auth;
		}
		$row = $auth['prompt'];
		if ( (string) ( $row['status'] ?? '' ) === PromptRepository::STATUS_ARCHIVED ) {
			return array(
				'ok'         => false,
				'error_code' => 'archived',
				'message'    => __( 'Archived prompts cannot be regenerated.', 'archondigital-autoblog' ),
			);
		}

		$req_arr = json_decode( (string) ( $row['requirements_json'] ?? '{}' ), true );
		$input   = array(
			'workflow_scope'         => (string) ( $row['workflow_scope'] ?? PromptStudioRequest::SCOPE_SINGLE ),
			'title'                  => (string) ( $row['title'] ?? '' ),
			'topic'                  => (string) ( $row['topic'] ?? '' ),
			'keyword'                => (string) ( $row['keyword'] ?? '' ),
			'language'               => (string) ( $row['language'] ?? 'id' ),
			'style'                  => (string) ( $row['style'] ?? 'informative' ),
			'audience'               => (string) ( $row['audience'] ?? '' ),
			'search_intent'          => (string) ( $row['search_intent'] ?? 'informational' ),
			'generation_mode'        => (string) ( $row['generation_mode'] ?? 'ai_only' ),
			'length_preset'          => (string) ( $row['length_preset'] ?? LengthController::PRESET_MEDIUM ),
			'min_words'              => (int) ( $row['min_words'] ?? 900 ),
			'max_words'              => (int) ( $row['max_words'] ?? 1200 ),
			'min_chars'              => $row['min_chars'] ?? null,
			'max_chars'              => $row['max_chars'] ?? null,
			'generation_method'      => in_array( $method, PromptStudioRequest::METHODS, true ) ? $method : PromptStudioRequest::METHOD_DETERMINISTIC,
		);
		if ( is_array( $req_arr ) ) {
			$input = array_merge( $input, $req_arr );
		}

		try {
			$request = PromptStudioRequest::from_array( $input );
		} catch ( \InvalidArgumentException $e ) {
			return array(
				'ok'         => false,
				'error_code' => 'invalid_input',
				'message'    => $e->getMessage(),
			);
		}

		if ( $request->generation_method === PromptStudioRequest::METHOD_AI ) {
			$generated = PromptEngine::generate_with_ai( $request, $this->provider_reg, $this->provider_cfg, $this->secrets );
			if ( ! $generated['ok'] ) {
				return array(
					'ok'         => false,
					'error_code' => $generated['error_code'],
					'message'    => $generated['message'],
				);
			}
			$note = 'Regenerated with AI (' . $generated['provider'] . ')';
		} else {
			$generated = PromptEngine::build_deterministic( $request );
			$note      = 'Regenerated deterministic prompt';
		}

		try {
			$updated = $this->repo->add_new_version_and_invalidate_approval(
				$prompt_id,
				$generated['system_prompt'],
				$generated['user_prompt'],
				'regenerated',
				$user_id,
				$note
			);
		} catch ( \Throwable $e ) {
			return array(
				'ok'         => false,
				'error_code' => 'persist_failed',
				'message'    => __( 'Failed saving regenerated prompt version.', 'archondigital-autoblog' ),
			);
		}

		return array(
			'ok'        => true,
			'prompt'    => $updated,
			'prompt_id' => $prompt_id,
			'message'   => __( 'Prompt regenerated as a new draft version. Any prior approval was invalidated.', 'archondigital-autoblog' ),
		);
	}

	/**
	 * Explicitly approve a prompt version and create its immutable execution snapshot.
	 *
	 * @return array<string,mixed>
	 */
	public function approve_prompt( int $prompt_id, int $version_number, int $user_id ): array {
		$auth = $this->authorize_access( $prompt_id, $user_id );
		if ( ! $auth['ok'] ) {
			return $auth;
		}
		if ( $version_number <= 0 ) {
			$version_number = (int) ( $auth['prompt']['current_version'] ?? 1 );
		}

		$res = $this->repo->approve_version( $prompt_id, $version_number, $user_id );
		if ( ! $res['ok'] ) {
			return array(
				'ok'         => false,
				'error_code' => $res['error_code'],
				'message'    => __( 'Unable to approve the selected prompt version.', 'archondigital-autoblog' ),
			);
		}

		if ( ! $res['already_approved'] ) {
			Logger::info(
				'prompt_studio',
				'Prompt version approved.',
				array(
					'prompt_id' => $prompt_id,
					'version'   => $version_number,
				)
			);
		}

		return array(
			'ok'               => true,
			'already_approved' => $res['already_approved'],
			'prompt'           => $res['prompt'],
			'prompt_id'        => $prompt_id,
			'snapshot_hash'    => $res['snapshot_hash'],
			'message'          => $res['already_approved']
				? __( 'This prompt version is already approved with an immutable snapshot.', 'archondigital-autoblog' )
				: __( 'Prompt approved and locked as an immutable snapshot for article generation.', 'archondigital-autoblog' ),
		);
	}

	/**
	 * @return array<string,mixed>
	 */
	public function archive_prompt( int $prompt_id, int $user_id ): array {
		$auth = $this->authorize_access( $prompt_id, $user_id );
		if ( ! $auth['ok'] ) {
			return $auth;
		}
		$ok = $this->repo->archive( $prompt_id );
		return array(
			'ok'         => $ok,
			'error_code' => $ok ? '' : 'archive_failed',
			'message'    => $ok
				? __( 'Prompt archived.', 'archondigital-autoblog' )
				: __( 'Failed archiving prompt.', 'archondigital-autoblog' ),
		);
	}

	/**
	 * Fail-closed snapshot resolver used by single-article and bulk creation flows.
	 *
	 * @return array{ok:bool,error_code:string,message:string,snapshot:?array<string,mixed>,snapshot_hash:string,prompt:?array<string,mixed>}
	 */
	public function resolve_approved_snapshot_for_execution(
		int $prompt_id,
		?string $expected_hash,
		string $expected_scope,
		int $user_id
	): array {
		$auth = $this->authorize_access( $prompt_id, $user_id );
		if ( ! $auth['ok'] ) {
			return array(
				'ok'            => false,
				'error_code'    => $auth['error_code'],
				'message'       => $auth['message'],
				'snapshot'      => null,
				'snapshot_hash' => '',
				'prompt'        => null,
			);
		}

		$prompt = $auth['prompt'];
		$scope  = (string) ( $prompt['workflow_scope'] ?? '' );
		if ( $expected_scope !== '' && $scope !== $expected_scope ) {
			return array(
				'ok'            => false,
				'error_code'    => 'prompt_scope_mismatch',
				'message'       => __( 'Selected prompt belongs to a different workflow scope (Single vs Bulk).', 'archondigital-autoblog' ),
				'snapshot'      => null,
				'snapshot_hash' => '',
				'prompt'        => $prompt,
			);
		}

		$verified = PromptRepository::verify_snapshot_integrity( $prompt, $expected_hash );
		if ( ! $verified['ok'] ) {
			$messages = array(
				'prompt_not_approved'      => __( 'This prompt has not been explicitly approved yet. Approve it in Prompt Studio before generating.', 'archondigital-autoblog' ),
				'prompt_snapshot_missing'  => __( 'Approved prompt snapshot is missing. Re-approve in Prompt Studio.', 'archondigital-autoblog' ),
				'prompt_snapshot_corrupt'  => __( 'Approved prompt snapshot is unreadable. Re-approve in Prompt Studio.', 'archondigital-autoblog' ),
				'prompt_snapshot_tampered' => __( 'Approved prompt snapshot failed integrity verification. Re-approve in Prompt Studio.', 'archondigital-autoblog' ),
				'prompt_hash_mismatch'     => __( 'The prompt changed since you selected it. Reload and confirm the approved snapshot.', 'archondigital-autoblog' ),
				'prompt_snapshot_empty'    => __( 'Approved prompt snapshot is empty.', 'archondigital-autoblog' ),
			);
			return array(
				'ok'            => false,
				'error_code'    => $verified['error_code'],
				'message'       => $messages[ $verified['error_code'] ] ?? __( 'Approved prompt verification failed.', 'archondigital-autoblog' ),
				'snapshot'      => null,
				'snapshot_hash' => '',
				'prompt'        => $prompt,
			);
		}

		return array(
			'ok'            => true,
			'error_code'    => '',
			'message'       => '',
			'snapshot'      => $verified['snapshot'],
			'snapshot_hash' => $verified['snapshot_hash'],
			'prompt'        => $prompt,
		);
	}
}

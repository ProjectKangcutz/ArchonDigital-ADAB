# ArchonDigital AutoBlog — Architecture

## 1. System overview

ArchonDigital AutoBlog is a modular PHP WordPress plugin using the namespace `ArchonDigital\AutoBlog`. It integrates with WordPress posts, options, capabilities, HTTP APIs, database migrations, and WP-Cron.

The architecture is a modular monolith: modules have explicit responsibilities and communicate through PHP services, repositories, interfaces, and WordPress hooks. The plugin does not require a Node.js or Composer runtime.

## 2. Runtime requirements and entry point

- PHP 8.2+.
- WordPress 6.8+.
- Entry point: `archondigital-autoblog.php`.
- Autoloader: `includes/Autoloader.php`.
- Namespace root: `ArchonDigital\AutoBlog`.
- Plugin version constant: `ADAB_VERSION` (`0.1.1` in the current source).
- Distribution channel constant: `ADAB_DISTRIBUTION_CHANNEL`.

The entry point loads the autoloader, registers activation/deactivation hooks, boots `FreemiusBootstrap`, then boots the main `Core\Plugin` class.

**Configuration observation:** the current entry point falls back to `global_pro` if `ADAB_DISTRIBUTION_CHANNEL` is not defined. Production packaging should define the intended channel explicitly. Do not assume the fallback is `wp_org_free`.

The plugin header description still contains Foundation Stage 1 wording. This is stale metadata in the source file and is not a description of the current feature set.

## 3. Directory map

```text
archondigital-autoblog/
├── archondigital-autoblog.php
├── uninstall.php
├── readme.txt
├── assets/
│   ├── css/admin.css
│   └── js/admin.js
├── includes/
│   ├── Admin/
│   ├── Bulk/
│   ├── Core/
│   ├── Database/
│   ├── Features/
│   ├── Generation/
│   ├── License/
│   ├── Logging/
│   ├── PromptStudio/
│   ├── Providers/
│   ├── Publishing/
│   ├── Research/
│   ├── SEO/
│   ├── Security/
│   └── Usage/
├── vendor/freemius/
├── tests/
└── docs/
```

The production distribution rules in `.distignore` exclude `tests/`, `docs/`, Git metadata, and selected development files.

## 4. Lifecycle

```mermaid
flowchart TD
    A[WordPress loads plugin entry point] --> B[Register constants and version guards]
    B --> C[Register AutoBlog autoloader]
    C --> D[Register activation and deactivation hooks]
    D --> E[FreemiusBootstrap boot]
    E --> F[Core Plugin boot]
    F --> G[Register admin, cron, publishing and update hooks]
    H[Plugin activation] --> I[Grant capabilities]
    I --> J[Run pending schema migrations]
    J --> K[Re-arm eligible batch processing]
```

The plugin activation routine does not automatically start a Freemius trial. Trial enrollment is a separate explicit user action in the Global channel.

## 5. Database architecture

`Database\Database` builds table names from the active `$wpdb->prefix`. The schema manager targets version 8 (14 tables). Migrations are ordered and idempotent; the stored schema version advances only after successful migration and table verification.

All plugin tables use InnoDB and WordPress charset/collation. Application-managed relationships are used; the schema does not rely on foreign-key constraints.

See [DATABASE.md](DATABASE.md).

## 6. Security architecture

- WordPress capability checks authorize privileged operations.
- State-changing admin actions use dedicated nonces.
- Input is sanitized and output escaped.
- External HTTP requests use bounded timeouts, HTTPS verification, redirect restrictions, and response-size limits.
- Provider API keys are encrypted by `Security\SecretManager`.
- The Logger redacts secret-bearing context keys.
- Entitlements are resolved server-side and fail closed.
- The Indonesia license provider requires signed responses.
- Freemius is initialized through a singleton bootstrap.
- Distribution channels are isolated by `License\UpdateGuard`.

See [SECURITY.md](SECURITY.md).

## 7. AI provider architecture

`Providers\ProviderRegistry` currently registers:
- `OpenAiProvider`
- `GeminiProvider`

The provider configuration repository stores encrypted credentials and maintains the active provider selection. `HttpTransport` centralizes outbound WordPress HTTP API requests.

The user supplies their own provider key. The plugin does not bundle provider usage or guarantee provider availability.

## 8. Article generation pipeline

```mermaid
flowchart TD
    A[Admin Generate form] --> B[Validate GenerationRequest]
    B --> C[Resolve feature entitlement]
    C --> D[Check active provider and SecretManager]
    D --> E{Generation mode}
    E -->|AI Only| F[Build prompt]
    E -->|Web Research| G[Research provider and source validation]
    G --> F
    F --> H[Call active LLM provider]
    H --> I[Validate and sanitize generated content]
    I --> J[Persist AutoBlog article and WordPress Draft]
    J --> K[Record usage and research references]
    K --> L[Return Draft preview]
```

The generation flow is designed to create a WordPress Draft. AI output must be reviewed by an editor.

## 9. Web Research architecture

The research provider interface is separate from the LLM provider interface. `ResearchProviderRegistry` currently registers `TavilyProvider`.

Research components include:
- `KeywordAnalyzer` — local intent/time-sensitivity classification.
- `ResearchRequest` — validated search request.
- `ResearchContextBuilder` — validates and normalizes source URLs, strips tracking/fragment data, deduplicates sources, and sanitizes prompt context.
- `ResearchSourceRepository` — persists research source metadata and associations.
- `ResearchReferenceFormatter` — formats validated source references.

The plugin does not fetch arbitrary source URLs from Tavily in PHP. Web Research is Premium-gated; AI-Only mode does not require Tavily.

## 10. Bulk generation architecture

Bulk Generation uses:
- `BulkRequest`
- `BatchRepository`
- `JobRepository`
- `BatchService`
- `BatchTxExecutor`
- `BatchWorker`
- `BatchCronDispatcher`
- `PreflightChecker`

The request validator allows up to 50 unique keywords. Jobs use idempotency keys and transactional state handling. The current bulk policy is draft-only and does not perform automatic provider retries or automatic publication.

```mermaid
flowchart TD
    A[Keyword list] --> B[Normalize and deduplicate]
    B --> C[Validate maximum 50 unique keywords]
    C --> D[Create batch and jobs]
    D --> E[Worker claims job]
    E --> F[Generate article]
    F --> G{Persisted draft reconciled?}
    G -->|Yes| H[Complete job]
    G -->|No| I[Record failure or quarantine]
    H --> J[Batch summary]
```

## 11. Publishing architecture

Publishing components include:
- `PublishingService`
- `PublishingSettings`
- `QualityGate`
- `ScheduleCalculator`
- `PublicationEventRepository`
- `PublishingHooks`

The Quality Gate evaluates 12 mandatory technical and policy checks. It does not externally fact-check article content. Auto-Publish defaults to `false`. Scheduling uses WordPress post status and the site's timezone, with UTC timestamps used for persisted event data.

## 12. SEO architecture

SEO components include:
- `SEOAnalyzer` — deterministic on-page and linking checks.
- `ReadabilityAnalyzer` — language-aware readability analysis.
- `ContentScorer` — category/overall scoring.
- `InternalLinkAnalyzer` — suggestions for existing published content.
- `RecommendationEngine` — optional AI recommendations.
- `SEOService` and repositories — orchestration and history.
- `YoastSEOAdapter` and `RankMathAdapter` — metadata integration.

The deterministic analyzer runs 12 checks and uses five categories: On-Page SEO, Content Structure, Readability, Content Completeness, and Internal Linking. Metadata application is explicit. Internal links are suggestions and are not inserted automatically.

## 13. Admin architecture

The Admin module registers nine pages:

| Page | Class |
|---|---|
| Dashboard | `Admin\Dashboard` |
| Prompt Studio | `Admin\PromptStudioPage` |
| Generate | `Admin\GeneratePage` |
| Bulk | `Admin\BulkPage` |
| Articles | `Admin\ArticlesPage` |
| Publishing | `Admin\PublishingPage` |
| SEO | `Admin\SEOPage` |
| Providers | `Admin\ProvidersPage` |
| License | `Admin\LicensePage` |

The main `Admin\Admin` class wires menus, assets, admin-post handlers, AJAX handlers, and the capability/nonce-protected actions. Assets are scoped to plugin screens.

## 13A. Prompt Studio architecture (Stage 9.10)

Prompt Studio components under `includes/PromptStudio/`:
- `LengthController` — validates word/character targets, measures actual plain-text output, enforces `MAX_EXPANSION_ATTEMPTS = 1`.
- `PromptStudioRequest` — validated immutable DTO for `single` and `bulk` workflows.
- `PromptEngine` — deterministic builder, AI-assisted prompt generation (zero fallback), execution payload assembly, and canonical SHA-256 snapshot hashing.
- `PromptRepository` — atomic InnoDB persistence for `adab_prompts` and `adab_prompt_versions`, automatic approval invalidation on edit/regenerate, fail-closed `verify_snapshot_integrity()`.
- `PromptStudioService` — capability/ownership enforcement, edition gating (`prompt_studio` Free; Bulk Prompt Studio Premium), explicit approval, and snapshot resolution for single and bulk execution.

See [PROMPT-STUDIO.md](PROMPT-STUDIO.md).

## 14. License architecture

### Core components
- `LicenseRepository` persists normalized non-secret license metadata in `adab_license_state` with autoload disabled.
- `LicenseManager` coordinates provider activation, validation, refresh, deactivation, and provider switching.
- `EntitlementResolver` is the single source of truth for Free/Premium decisions.
- `LicenseSignatureVerifier` verifies Ed25519-attested Indonesia-channel responses.
- `LicenseCronScheduler` schedules bounded background validation.
- `FreemiusBootstrap` owns the single Freemius SDK instance.
- `FreemiusSyncListener` maps relevant SDK lifecycle hooks into verified synchronization.
- `FreemiusTrialService` owns explicit native cardless trial eligibility and start lifecycle.
- `UpdateGuard` isolates WordPress.org update behavior by distribution channel.

### Providers and channels

| Channel | Provider | Notes |
|---|---|---|
| `global_pro` | Freemius | Native SDK account, license, and trial integration |
| `indonesia_pro` | ArchonDigital | Signed server-side license API |
| `wp_org_free` | Free behavior | No Premium entitlement from a local override |

Legacy WooCommerce LMFWC state is preserved read-only and does not automatically grant Premium or migrate into the current ArchonDigital provider.

### Trial and offline policy
- Freemius cardless trial duration: 30 days (`2,592,000` seconds).
- Trial starts only after explicit user action and successful verification.
- Offline TTL hard cap: 7 days (`604,800` seconds).
- Grace-period hard cap: 7 days (`604,800` seconds).
- Unknown, invalid, or unverified states fail closed to Free.

## 15. External integration boundaries

- OpenAI and Gemini: outbound AI text-generation requests using user-supplied API keys.
- Tavily: outbound research search requests using a separately configured key.
- Freemius: Global-channel SDK integration.
- ArchonDigital License Server: Indonesia-channel signed license API.

The plugin does not embed provider secret keys or the license server's private signing key.

# ArchonDigital AutoBlog

ArchonDigital AutoBlog is a WordPress plugin for AI-assisted article drafting, optional web research, draft queue processing, editorial publishing controls, and on-page SEO analysis.

> **Project status:** Prepared for the `1.0.0` release (feature-complete through Stage 9.10 — Prompt Studio & Approval Workflow). This documentation does not declare a WordPress.org listing or published public release; confirm release-gate verification, ZIP packaging, and Git tag status before deployment.

## What it does

- Generate a single WordPress Draft using a configured AI text provider.
- Optionally enrich a generation request with Tavily web research when the active edition permits it.
- Create Premium bulk batches containing up to 50 unique keywords. Bulk jobs create drafts; they do not automatically publish them.
- Review AutoBlog-managed articles alongside their linked WordPress posts.
- Apply a configurable publishing Quality Gate before scheduling or immediate publication.
- Schedule supported articles using WordPress scheduling and the site's configured timezone.
- Run deterministic on-page SEO and readability analysis.
- Store provider credentials encrypted on the server when `ADAB_MASTER_KEY` and a supported cryptographic algorithm are available.
- Resolve Free/Premium access from verified licensing state rather than a client-side edition switch.

## Feature overview

| Area | Free | Premium / channel-dependent |
|---|---|---|
| Dashboard | Available | Available |
| Single AI article generation | Available, subject to provider setup and usage | Available |
| Prompt Studio (single-article drafts, versioning, approval, length measurement) | Available (Stage 9.10) | Available |
| Bulk Prompt Studio templates & shared snapshots | Locked | Available with Bulk Generation |
| AI providers | OpenAI and Google Gemini adapters are implemented | Same provider adapters |
| Tavily web research | Locked | Available when configured and entitled |
| Bulk generation and batch processing | Locked | Available; up to 50 unique keywords per batch |
| Publishing workflow and scheduling | Locked | Available |
| Basic SEO and readability analysis | Available | Available |
| AI SEO recommendations and advanced SEO history features | Limited by entitlement | Premium features where implemented |
| Image retrieval / AI image generation | Not implemented | Not implemented |

Feature availability is the conjunction of two checks: the feature must be implemented in the installed build and the current license must entitle the site to use it. A Premium-labelled plugin build does not, by itself, prove that the site has a valid Premium entitlement.

## Requirements

- WordPress 6.8 or newer.
- PHP 8.2 or newer.
- A working HTTPS-capable WordPress HTTP API environment for external providers.
- A valid `ADAB_MASTER_KEY` before storing encrypted provider credentials.
- An API key for the AI provider selected by the site administrator.
- A Tavily API key only when Web Research is used.

The repository's current WordPress readme metadata says `Tested up to: 7.2`. Check compatibility against the target WordPress release before production deployment.

## Installation

1. Back up the WordPress site and database.
2. Install the supplied plugin ZIP through **Plugins → Add New → Upload Plugin**, or place the plugin folder at `wp-content/plugins/archondigital-autoblog/`.
3. Activate **ArchonDigital AutoBlog**.
4. Configure `ADAB_MASTER_KEY` in `wp-config.php` before saving provider API keys. See [Security](docs/SECURITY.md).
5. Open **AutoBlog → Providers**, configure an AI provider, and test the connection.
6. Follow [Quick Start](docs/QUICK-START.md) to generate the first Draft.

Do not copy development-only repository files into a production server unless the release package explicitly includes them.

## Admin workspace

The plugin provides nine admin areas:

1. Dashboard
2. Prompt Studio
3. Generate
4. Bulk
5. Articles
6. Publishing
7. SEO
8. Providers
9. License

Access to settings and content screens is capability-based. The default activation flow grants the plugin capabilities to the WordPress Administrator role. Custom roles must be granted the appropriate capabilities by a site administrator.

## Architecture and security

The plugin uses a modular PHP architecture under the `ArchonDigital\AutoBlog` namespace. Database tables use the active WordPress table prefix and schema migrations are versioned through schema version 8 (14 tables).

See:
- [Architecture](docs/ARCHITECTURE.md)
- [Database](docs/DATABASE.md)
- [Security](docs/SECURITY.md)
- [Testing](docs/TESTING.md)
- [Software Versioning & Release Management](docs/SOFTWARE-VERSIONING-RELEASE-MANAGEMENT.md)

## Licensing

The code supports distribution-channel isolation:

- `global_pro`: Freemius SDK integration.
- `indonesia_pro`: ArchonDigital License Server integration.
- `wp_org_free`: WordPress.org/free distribution behavior.

The current plugin entry point defines `global_pro` as its fallback when `ADAB_DISTRIBUTION_CHANNEL` is not defined. Production builds should set the intended channel explicitly. Do not change channel constants on a live installation without a documented deployment plan.

Freemius native cardless trial enrollment is user-initiated and available only in the Global channel when Freemius reports the site as eligible. Trial enrollment is not triggered merely by plugin activation or by opening the License page. See [User Guide — License & Plan](docs/USER-GUIDE.md#11-license--plan).

## Testing

The repository contains 27 numbered test-suite files under `tests/unit/` and a standalone runner at `tests/run.php`. See [Testing](docs/TESTING.md) for local commands and safety notes.

**Latest owner-reported local result (prior to the v1.0.0 version metadata bump):** `2265 PASS / 0 FAIL` across all 27 suites, including Suite 18, Suite 26, and Suite 27 (`tests/unit/27-prompt-studio.php`). Re-run `php -l`, `tests/standalone/secure-key-manager.php`, and `tests/run.php` in a PHP 8.2+ / WordPress 6.8+ environment after pulling the v1.0.0 metadata changes and before creating the `v1.0.0` tag.

## Project limitations and cautions

- AI output must be reviewed and fact-checked by a human before publication.
- SEO analysis is not a ranking guarantee.
- The Quality Gate checks technical integrity and configured editorial policies; it does not externally fact-check claims.
- Bulk Generation is draft-only; do not describe it as automatic publishing.
- Image retrieval and AI image generation are registered as unimplemented capabilities.
- No public support SLA, public documentation portal, or WordPress.org listing is asserted here.

## Documentation index

- [Quick Start](docs/QUICK-START.md)
- [User Guide](docs/USER-GUIDE.md)
- [Administrator Operations](docs/ADMIN-OPERATIONS.md)
- [FAQ](docs/FAQ.md)
- [Prompt Studio](docs/PROMPT-STUDIO.md)
- [Architecture](docs/ARCHITECTURE.md)
- [Database](docs/DATABASE.md)
- [Security](docs/SECURITY.md)
- [Testing](docs/TESTING.md)

## Distribution note

The root `.distignore` file is an exclusion manifest for packaging tools that explicitly support and apply that format. It lists repository-only documentation, tests, diagnostics, temporary probes, and AI Studio prototype assets as files that should not be included in a plugin ZIP.

**Important:** The presence of `.distignore` does not create a ZIP and does not prove that a particular packager honors the file. Before publishing or uploading a release, generate the archive with the chosen release tool and inspect its contents. Confirm that required runtime files (including `vendor/freemius/`, `includes/`, `assets/`, `languages/`, the plugin entry point, `readme.txt`, and `uninstall.php`) are present, and that repository-only files are absent. No automated release archive is currently certified by this repository.

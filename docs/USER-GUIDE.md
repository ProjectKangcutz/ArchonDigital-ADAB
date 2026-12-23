# ArchonDigital AutoBlog — User Guide

This guide is for WordPress site owners, administrators, and editors using the ArchonDigital AutoBlog workspace. Menu visibility and available actions depend on the WordPress capabilities assigned to the current user and the site's resolved license entitlement.

## 1. Introduction

ArchonDigital AutoBlog helps create and manage AI-assisted WordPress article drafts. Its workflow separates content generation from editorial approval and publication.

Main capabilities:
- Single article generation through a configured AI provider.
- Optional web research through Tavily for eligible Premium sites.
- Bulk draft creation from a keyword list.
- Article Library for reviewing AutoBlog-managed articles and linked WordPress posts.
- Publishing controls, Quality Gate checks, and WordPress scheduling.
- On-page SEO and readability analysis.

AI output is a starting point, not an approved final article. A human editor must check facts, sources, tone, copyright, privacy, and suitability before publication.

## 2. Requirements and installation

### Requirements
- WordPress 6.8 or newer.
- PHP 8.2 or newer.
- Administrator access for initial setup.
- A valid `ADAB_MASTER_KEY` before saving encrypted provider credentials.
- An API key for OpenAI or Google Gemini.
- A Tavily API key only if Web Research is required.

### Install
1. Back up WordPress files and the database.
2. Upload the supplied plugin ZIP under **Plugins → Add New → Upload Plugin**, or copy the plugin directory to `wp-content/plugins/archondigital-autoblog/`.
3. Activate the plugin.
4. Open **AutoBlog** in the WordPress admin menu.
5. Complete the setup steps in [Quick Start](QUICK-START.md).

The repository prepares the plugin as version `1.0.0` (feature-complete through Stage 9.10 — Prompt Studio & Approval Workflow). Confirm the package checksum and release notes before installing on a production site.

## 3. Dashboard

Open **AutoBlog → Dashboard**.

The Dashboard is an operational overview. Depending on the site's current data and configuration, it can show:
- Generated article counts and WordPress status summaries.
- AI provider readiness.
- SEO analysis snapshot counts.
- Active edition and license summary.
- Database/schema status.
- Secret Manager readiness.
- Web Research, Bulk, Publishing, and SEO feature readiness.
- Quick links to common actions.
- Diagnostics re-check controls.

A “Ready” indicator is a configuration or subsystem status, not a guarantee that an external provider will always be available. If the Dashboard reports that encryption is unavailable, configure `ADAB_MASTER_KEY` before saving provider credentials.

## 4. Provider Settings

Open **AutoBlog → Providers**.

### AI provider configuration
The implemented AI provider adapters are:
- OpenAI.
- Google Gemini.

To configure a provider:

1. Select the provider.
2. Select a model preset or enter a supported custom model ID if the interface offers that option.
3. Enter the provider API key.
4. Set a request timeout within the range displayed by the page.
5. Save Provider Settings.
6. Use **Test Connection**.
7. Select the provider as active when the connection test is successful.

The key field is intentionally blank when the page is rendered. The plugin does not return stored plaintext credentials to the browser. Leaving the field blank is intended to keep the stored key unchanged; use the explicit clear-key action when you want to remove it.

### Web Research provider
Tavily is implemented as a separate research provider, not as an AI text-generation provider.

1. Configure Tavily in the Web Research Providers section.
2. Enter the Tavily API key.
3. Choose the default search depth and maximum results within the limits displayed.
4. Save Research Settings.
5. Test the research connection.

Web Research requires the relevant Premium entitlement. AI-Only generation remains the appropriate mode when Tavily is not configured or not available.

### Credential safety
Never share API keys. Do not put them in screenshots, logs, support messages, or public source repositories. Keep `ADAB_MASTER_KEY` backed up separately from the WordPress database.

## 5. Web Research

Web Research adds Tavily search results to the article-generation context.

- **AI-Only:** Sends the generation request to the configured AI provider without Tavily research. This mode is available on Free.
- **Web Research:** Uses the configured Tavily provider and is Premium-gated.

The generation form exposes search depth, maximum source count (1–8), and optional time range. Basic and Advanced search depth have different Tavily credit costs; check your Tavily account's current usage and pricing.

The plugin validates and filters source URLs before they are attached to the generation context. It does not independently guarantee that a source is authoritative or that the generated article accurately represents it. Open and review important sources yourself.

## 6. AI Article Generator

Open **AutoBlog → Generate**.

### Generate a single draft

1. Enter a **Primary Keyword** (the central search phrase).
2. Enter an **Article Topic** describing the angle or question the article should address.
3. Select **Language**: Indonesian or English.
4. Select **Target Length**: Short, Medium, or Long.
5. Select a **Writing Style**: Informative, Editorial, Conversational, or Technical.
6. Optionally describe the **Target Audience**.
7. Select **AI-Only** or, if entitled and configured, **Web Research**.
8. If using Web Research, choose search depth, maximum sources, and an optional time range.
9. Select **Generate Draft**.
10. Wait for the server-side request to complete.

The interface checks whether an AI provider is active and has an encrypted key. Generation is unavailable if required configuration or encryption is missing.

### Review the result

The page may display a Draft Preview containing the title, article content, excerpt, category, tags, SEO title/description, and research references when applicable.

Use **Edit Draft in WordPress** to review the saved post. The page may also provide shortcuts to schedule/publish or analyze SEO.

Generated articles are WordPress drafts. Review:
- Names, dates, quotations, statistics, and factual claims.
- Source quality and whether sources support the claims.
- Copyright and quotation length.
- Medical, legal, financial, or other high-impact claims.
- Brand voice, readability, and internal editorial requirements.
- Metadata, categories, and tags.

## 7. Bulk Generation

Open **AutoBlog → Bulk**.

Bulk Generation is a Premium feature. It creates a batch of draft-generation jobs; it is not an automatic publishing system.

### Create a batch
1. Confirm the AI provider and Secret Manager preflight indicators are ready.
2. Optionally enter a Batch Name.
3. Paste one keyword per line in **Primary Keywords**.
4. Keep each keyword within the validation limits shown by the form.
5. Use up to 50 unique keywords per batch.
6. Choose language, target length, writing style, and optional audience.
7. Choose AI-Only or Web Research if the latter is configured and entitled.
8. Set the research options if applicable.
9. Select **Create Batch & Queue Jobs**.

Duplicate keywords are normalized and deduplicated. The first occurrence is retained. Invalid input can cause the batch submission to be rejected; correct the list and submit again.

### Monitor a batch
The page can show batch totals and job statuses such as queued, processing, completed, failed, quarantined, and cancelled. Available actions may include:
- Pause Batch.
- Resume Batch.
- Cancel Batch.
- Process Next Job Now.
- Refresh Batch View.
- Inspect a batch or job.
- Edit a resulting Draft.
- Analyze SEO.
- Retry a failed job when the interface and job state permit it.

Use the action displayed for the relevant state. A retry is a user action; do not assume that failed jobs retry automatically. The bulk engine is designed with no automatic provider retries.

### Schedule completed drafts
The Bulk page may expose **Schedule Completed Articles** for eligible completed draft jobs. This is a separate scheduling action and is subject to the Publishing workflow and Quality Gate. Review the schedule preview before applying it.

## 8. Article Library

Open **AutoBlog → Articles**.

The Article Library combines AutoBlog-managed article records with their linked WordPress posts. It is not a separate replacement for the WordPress Posts screen.

Available controls include:
- Search by title or keyword.
- Filter by WordPress status.
- Filter by generation mode.
- Filter by created month.
- Reset filters.
- Navigate result pages.
- Preview, edit, view, inspect SEO, or publish where the row and current entitlement allow the action.

Status summaries may include Draft, Scheduled, and Published. “Not analyzed” means there is no available SEO snapshot for that item; it does not mean the article has failed SEO.

If an article does not appear, clear filters and confirm that the current user can access the relevant content.

## 9. Publishing Workflow

Open **AutoBlog → Publishing**.

Publishing and scheduling are Premium-gated. The workflow provides controls for individual articles and supported completed bulk articles.

### Quality Gate

Before scheduling or immediate publication, the Quality Gate evaluates technical integrity and configured publishing policies. Current settings include requirements such as:
- Non-empty excerpt.
- SEO title and description.
- Valid WordPress category.
- Linked research sources for Web Research mode.
- Minimum word count.
- Minimum title length.
- Maximum tag count.

The Quality Gate does not fact-check article claims, verify citations externally, or guarantee editorial quality.

### Publish or schedule an article

1. Select an article and choose **Load Article**.
2. Review its current WordPress publication status.
3. Review the Quality Gate result and any warnings.
4. For immediate publication, choose **Publish Article Now / Publish Now** when available and confirm the action.
5. For scheduling, choose a publication date and time in the displayed site timezone, then select **Schedule Article**.
6. For an already scheduled article, use the available reschedule or cancel/revert controls.
7. Confirm the final WordPress status in the Article Library or WordPress editor.

### Bulk scheduling

For eligible completed Stage 5 articles:
1. Choose the start date/time.
2. Set the interval between articles (the form accepts 5–10,080 minutes).
3. Preview the schedule.
4. Review the number passed by the Quality Gate and the number blocked/skipped.
5. Apply the schedule only after reviewing the preview.

### Auto-Publish

Auto-Publish is disabled by default. If an administrator enables it, the configured workflow may publish eligible content automatically after its checks. Understand the operational risk before enabling it, and test the workflow on a staging site first.

## 10. SEO Intelligence

Open **AutoBlog → SEO**.

### Run analysis
1. Select a WordPress post or page.
2. Optionally enter a Target Keyword Override. Leave it blank to use the stored SEO plugin or AutoBlog focus keyword where available.
3. Select English or Indonesian analysis language.
4. Optionally enable AI SEO Recommendations if the current edition permits it.
5. Select **Analyze Content Now**.
6. Review the report.

The deterministic analyzer evaluates 12 on-page, structural, completeness, and linking signals. Results are grouped into categories such as On-Page SEO, Content Structure, Readability, Content Completeness, and Internal Linking.

English analysis includes Flesch-based readability metrics where sufficient text exists. Indonesian mode uses structural readability metrics rather than English Flesch scoring.

### Recommendations and metadata
- AI recommendations are advisory and depend on the active LLM provider.
- Internal link suggestions identify potential links; they are not inserted automatically.
- Use **Apply Recommended SEO Metadata** only after reviewing the proposed SEO title, focus keyword, and meta description.
- The integration settings allow a target SEO plugin selection for Yoast SEO or Rank Math, or a disabled/read-only mode. If both SEO plugins are active, the auto-detect mode safely refuses an ambiguous target.

SEO analysis does not guarantee search-engine rankings. Scores are diagnostic signals, not promises.

## 11. License & Plan

Open **AutoBlog → License**.

The page displays the resolved edition, current status, distribution channel, provider, license type, plan, activation information, verification timestamps, and feature entitlements where available.

### Distribution channels
- **Global (`global_pro`):** Freemius native SDK integration.
- **Indonesia (`indonesia_pro`):** ArchonDigital License Server integration.
- **WordPress.org Free (`wp_org_free`):** Free distribution behavior.

The available controls differ by channel. Do not switch the distribution channel on a production site unless the deployment owner has prepared the correct build and configuration.

### Freemius Global
Freemius Connect and account synchronization are handled through the native SDK flow. Do not paste a Freemius Secret Key or private credential into the plugin.

A 30-day cardless Premium trial:
- Is available only in the Global channel when Freemius reports eligibility.
- Requires the site's Freemius opt-in/registration prerequisites.
- Starts only after the user explicitly selects **Start 30-Day Premium Trial** and the service verifies the successful SDK result.
- Does not start on plugin activation, page render, or background synchronization.
- Cannot be assumed reusable after it has been used or expired.

If email confirmation or account synchronization is pending, complete the Freemius account flow and refresh the License page.

### Indonesia channel
The Indonesia channel uses an ArchonDigital license key and the ArchonDigital License Server adapter. Enter the ArchonDigital license key only in the dedicated field shown for this channel. The key is not displayed back after submission.

Do not enter a Freemius key into the ArchonDigital field, or vice versa.

### Status meanings

| Status | General meaning |
|---|---|
| Free | No verified Premium entitlement is currently resolved. |
| Trial Pending | Trial setup or verification is incomplete. |
| Trial Active | A verified trial currently grants the trial entitlement. |
| Trial Expired | The trial period has ended. |
| Active | A paid entitlement is verified and active. |
| Grace | A bounded grace period is in effect, subject to provider policy. |
| Expired | The paid license has expired. |
| Suspended / Revoked | The provider has suspended or revoked the entitlement. |
| Pending | Provider activation or synchronization is incomplete. |
| Deactivated | The local/provider state is deactivated. |
| Deactivation Pending | A remote deactivation has not yet been confirmed. |
| Unknown | The state could not be safely classified; Premium access fails closed. |

The License page is the authoritative place to inspect the site's resolved status. A “Premium” label in a plugin build or provider account screen is not, on its own, proof of an active entitlement.

## 12. Troubleshooting

| Symptom | Likely cause | What to do |
|---|---|---|
| Secret Manager unavailable | Missing or invalid `ADAB_MASTER_KEY`, or no supported crypto algorithm | Configure a valid key, check PHP Sodium/OpenSSL support, and reload the page. |
| Provider cannot be saved | Secret encryption unavailable or invalid settings | Confirm the master key and provider fields. |
| Provider test fails | Incorrect key/model, provider outage, quota, network, or timeout | Check the provider dashboard and key permissions; test again after correcting the issue. |
| Generation unavailable | No active AI provider or no encrypted key | Configure and test OpenAI or Gemini. |
| Tavily unavailable | Missing key, provider issue, or Free edition | Use AI-Only or configure Tavily and verify Premium entitlement. |
| Bulk page locked | Current entitlement is Free or unverified | Inspect License & Plan; do not attempt to bypass feature checks. |
| Batch is not progressing | WP-Cron disabled, runtime budget too short, provider error, or job state issue | Review the Bulk preflight indicators and WordPress cron configuration; inspect the batch state. |
| Quality Gate blocks an article | A required field or policy check failed | Read the failed checks, edit the WordPress post, then re-run the action. |
| Schedule time looks wrong | WordPress timezone or daylight-saving interpretation | Check **Settings → General → Timezone** and review the displayed UTC/local time. |
| SEO analysis unavailable | Invalid post selection, permission issue, or service error | Confirm the post exists and the user has access, then retry. |
| License shows Pending / Unverified | Opt-in, email confirmation, provider sync, or remote verification is incomplete | Complete the provider account flow and use the channel-appropriate refresh/sync control. |
| License is Unknown | The state failed validation or could not be safely verified | Treat the site as Free until the provider state is verified. Do not manually edit license options. |

## 13. Frequently asked questions

See [FAQ](FAQ.md) for concise answers about provider setup, publishing, SEO, licensing, and data preservation.

## 14. Best practices

- Review AI output before publication.
- Verify every important factual statement and external reference.
- Use a focused primary keyword and a clear article angle.
- Avoid keyword stuffing and repetitive content.
- Edit drafts to match your brand voice.
- Check images, permissions, citations, and accessibility in the WordPress editor.
- Use scheduling only after reviewing the schedule preview.
- Keep Auto-Publish disabled until the workflow is understood and tested.
- Protect API keys and the master key.
- Back up the site and database before upgrades or operational changes.
- Monitor provider usage and external API billing independently.

# Quick Start

This guide walks a WordPress administrator through the first safe article draft. Allow approximately 5–10 minutes after you have a provider API key and have configured the site's master key.

## Before you begin

You need:
- WordPress 6.8+ and PHP 8.2+.
- Administrator access to WordPress.
- An OpenAI or Google Gemini API key.
- A secure `ADAB_MASTER_KEY` configured in `wp-config.php`.

Do not paste API keys or master keys into support requests, chat messages, screenshots, or source control.

## 1. Install the plugin

1. Back up your WordPress site and database.
2. In WordPress, open **Plugins → Add New → Upload Plugin**.
3. Select the ArchonDigital AutoBlog ZIP supplied by the project.
4. Select **Install Now**, then **Activate Plugin**.
5. Open the new **AutoBlog** menu.

If the plugin reports an unsupported PHP or WordPress version, resolve the requirement before continuing.

## 2. Configure the master key

Provider credentials are encrypted on the server. The plugin does not fall back to WordPress salts or plaintext storage.

Generate a random 32-byte key on your own server or trusted local machine. Example using the PHP executable:

```powershell
& "C:\path\to\php.exe" -r "echo base64_encode(random_bytes(32)), PHP_EOL;"
```

Copy the generated value directly into `wp-config.php` as `ADAB_MASTER_KEY`, above the “That's all, stop editing” line:

```php
define( 'ADAB_MASTER_KEY', 'YOUR_GENERATED_BASE64_KEY' );
```

Use your own generated value; the example is a placeholder. Keep a secure backup of the key. Losing or changing the key can make previously encrypted provider credentials unreadable.

## 3. Connect an AI provider

1. Open **AutoBlog → Providers**.
2. Find the AI provider section.
3. Select OpenAI or Google Gemini.
4. Enter the provider API key and select an available model preset. Use a custom model ID only if you know the provider supports it.
5. Save the provider settings.
6. Select **Test Connection**.
7. Confirm that the connection test succeeds.
8. Confirm that the intended provider is marked Active.

The API key is sent to the provider from the WordPress server. The plugin does not display the stored key again. Leaving the key field blank is intended to preserve an existing stored key when saving other settings.

## 4. Generate your first draft

1. Open **AutoBlog → Generate**.
2. Enter a Primary Keyword.
3. Enter an Article Topic that explains the intended angle.
4. Select the article language.
5. Choose Short, Medium, or Long.
6. Choose a writing style.
7. Leave Target Audience blank or enter a concise audience description.
8. Select **AI-Only** for your first run.
9. Select **Generate Draft**.
10. Wait for the request to finish.

AI-Only generation does not require Tavily. Web Research is a separate Premium option and requires a configured Tavily provider.

## 5. Review the WordPress draft

1. Open the generated Draft Preview or **AutoBlog → Articles**.
2. Select **Edit** to open the WordPress editor.
3. Review the title, content, excerpt, category, tags, and metadata.
4. Check all factual claims, dates, numbers, names, and references.
5. Edit the content to match your site's editorial standards.
6. Save the WordPress draft.

The plugin does not guarantee that AI output is accurate, original, legally suitable, or ready to publish without review.

## 6. Optional: run SEO analysis

1. Open **AutoBlog → SEO**.
2. Select the WordPress post or page.
3. Optionally provide a Target Keyword Override.
4. Select the analysis language.
5. Select **Analyze Content Now**.
6. Review critical failures, category scores, readability metrics, and recommendations.

SEO recommendations are advisory. Metadata is applied only through the explicit metadata action; internal-link suggestions are not inserted automatically.

## First-draft checklist

- [ ] WordPress and PHP meet the minimum requirements.
- [ ] `ADAB_MASTER_KEY` is configured and backed up securely.
- [ ] AI provider settings are saved.
- [ ] Provider connection test succeeds.
- [ ] First article is generated as a WordPress Draft.
- [ ] Draft is reviewed and edited before publication.

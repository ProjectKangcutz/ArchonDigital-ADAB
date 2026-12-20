# Testing and Verification

## 1. Test architecture

The repository uses a standalone PHP test runner rather than PHPUnit. The runner is:

`tests/run.php`

The repository contains 27 numbered suite files:

`tests/unit/01-autoloader.php` through `tests/unit/27-prompt-studio.php`

The runner bootstraps the local WordPress installation. Run it against a disposable local/staging site, not a production site.

## 2. Environment

Project reference environment:
- Windows with Laragon.
- PHP 8.3.36.
- WordPress local installation.
- PHP CLI executable:

```powershell
$PHP = "C:\laragon\bin\php\php-8.3.36-Win32-vs16-x64\php.exe"
```

Confirm the path exists on the machine before running commands.

## 3. PHP lint

From the plugin directory:

```powershell
Set-Location "C:\laragon\www\PluginAutoBlog\wp-content\plugins\archondigital-autoblog"
& $PHP -l .\archondigital-autoblog.php
& $PHP -l .\tests\run.php
```

To lint all PHP files:

```powershell
Get-ChildItem -Recurse -Filter *.php | ForEach-Object {
    & $PHP -l $_.FullName
    if ($LASTEXITCODE -ne 0) { throw "PHP lint failed: $($_.FullName)" }
}
```

## 4. Full regression

```powershell
Set-Location "C:\laragon\www\PluginAutoBlog\wp-content\plugins\archondigital-autoblog"
& $PHP .\tests\run.php
if ($LASTEXITCODE -ne 0) { throw "AutoBlog regression suite failed." }
```

Exit codes documented by the runner:
- `0`: all tests passed.
- `1`: one or more tests failed.
- `2`: environment unusable.

The runner and suites may create test rows/options, invoke WordPress lifecycle code, and leave the plugin activated. Use a backed-up local/staging environment. Do not assume that running tests is a read-only operation.

## 5. Individual suites

Run a specific suite by invoking the runner's supported suite mechanism only if that mechanism exists in the checked-out version. The current runner's primary documented interface is the full `php tests/run.php` command; do not invent unsupported `--suite` arguments.

The 27 suite files cover:
1. Autoloader.
2. Feature Manager.
3. Secret Manager.
4. Logger.
5. Capabilities.
6. Database schema (14 tables, v8).
7. Lifecycle.
8. Admin and nonce behavior.
9. Direct access.
10. PHP lint.
11. BYOK providers.
12. Article generation.
13. Web Research.
14. Bulk Generation.
15. Publishing.
16. SEO.
17. License Core.
18. Dual-channel licensing.
19. Stage 8 lifecycle/security.
20. Freemius bootstrap.
21. Freemius provider.
22. Freemius trial.
23. Freemius activation.
24. Freemius Sandbox readiness.
25. Stage 8C-3E E2E validation.
26. Secure Key Manager (with standalone checks in `tests/standalone/secure-key-manager.php`).
27. Stage 9.10 Prompt Studio & Approval Workflow.

Consult each suite source for the exact assertions in the checked-out commit.

## 6. Probes

The runner supports internal probes through `--probe=<name>`. Probe names are defined in `tests/run.php`; use only names present in the current source.

Examples of real-SDK probe names present in the current runner include:

```powershell
& $PHP .\tests\run.php --probe=freemius-single-init
& $PHP .\tests\run.php --probe=freemius-provider-real-sdk
& $PHP .\tests\run.php --probe=freemius-trial-real-sdk
& $PHP .\tests\run.php --probe=freemius-sync-listener-real-sdk
```

Real-SDK probes must use the project's intended isolated test setup. Do not use production credentials or run a live transaction as part of routine regression testing.

## 7. Sandbox validation

Sandbox E2E scenarios are separate from unit/regression tests. The project owner has reported successful manual Sandbox scenarios E2E-01 through E2E-06. This document author has not independently repeated those actions.

Never run a Live checkout, paid license purchase, refund, or live trial operation as part of this documentation task.

## 8. Latest reported result

**Latest project-owner-reported regression result (prior to the v1.0.0 metadata-only bump):**

`2265 PASS / 0 FAIL` across all 27 test suites (following the Suite 18 LicensePage heading fix, Suite 26 Secure Key Manager `normalize_key()` fix, Schema v8 assertions across suites `06`, `08`, `16`, `17`, `18`, `19`, and Stage 9.10 Suite 27 `tests/unit/27-prompt-studio.php`).

Because PHP CLI is unavailable in the release-preparation container, this result was **not independently re-executed** after updating version metadata to `1.0.0`. Re-run `php -l`, `tests/standalone/secure-key-manager.php`, and `tests/run.php` in Laragon or CI before tagging `v1.0.0`.

## 9. Test isolation and known cautions

- Test suites may touch WordPress options, cron events, plugin tables, and plugin activation state.
- Real Freemius SDK probes use an isolated test setup; verify probe output before assuming isolation.
- Do not run tests against a production WordPress database.
- Keep the full test output and exact commit SHA with QA evidence.
- A green regression suite does not replace browser-based verification of all Admin UI controls.
- A green regression suite does not replace a clean-install, upgrade, ZIP packaging, or production compatibility test.

## 10. Recommended release verification

1. Record the tested commit SHA.
2. Run PHP lint.
3. Run the full regression suite.
4. Run the real-SDK probes required by the changed licensing code.
5. Verify all nine Admin pages in a browser.
6. Test the plugin ZIP on a clean WordPress install.
7. Test an upgrade from the previous supported version.
8. Verify the correct distribution channel is explicitly configured.
9. Verify license and provider behavior without exposing credentials.
10. Archive the logs and QA evidence.

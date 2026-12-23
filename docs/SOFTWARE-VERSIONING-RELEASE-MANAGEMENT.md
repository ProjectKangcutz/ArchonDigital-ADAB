# Software Versioning & Release Management

This document defines software version numbering, feature-stage tracking, Git workflow, changelog policy, release candidates, validation gates, and release tagging for ArchonDigital AutoBlog.

It is a development and release policy. A version number, successful CI job, or merged feature branch does not independently certify production readiness.

## 1. Versioning Model

ArchonDigital AutoBlog uses three separate identifiers:

1. **Product version** — the version of the installable plugin, following Semantic Versioning.
2. **Feature Stage / Substage ID** — the project tracking identifier for a planned or implemented capability.
3. **Build or release-candidate identifier** — a temporary identifier for a specific pre-release build.

Do not use Feature Stage IDs as plugin versions.

### 1.1 Product Version: Semantic Versioning

Format:

`MAJOR.MINOR.PATCH`

| Component | Increment when | Examples |
|---|---|---|
| MAJOR | A released version introduces incompatible public behavior, data/API changes, or a migration that cannot be handled compatibly | `1.0.0` → `2.0.0` |
| MINOR | A backward-compatible user-facing feature or capability is added | `1.0.0` → `1.1.0` |
| PATCH | A backward-compatible bug fix, security fix, reliability fix, or documentation correction is released | `1.0.0` → `1.0.1` |

Rules:

- A release must not increment more than one component.
- When MINOR increments, PATCH resets to zero.
- When MAJOR increments, MINOR and PATCH reset to zero.
- Internal refactoring alone does not require a version bump until it is included in a release.
- Breaking changes before `1.0.0` must still be documented clearly; the `0.x.y` series indicates development instability, not permission to ignore migration or compatibility risks.
- After `1.0.0`, use MAJOR for incompatible changes according to SemVer.
- Never assign a version based only on a Stage number or commit count.

### 1.2 Current Version Baseline

The repository's stable baseline is ArchonDigital AutoBlog `1.0.0` (Master Release v1.0.0). Preserve this baseline. Future roadmap items are planned work and must not be represented as implemented until verified. A repository tag or release record should be checked before making any claim about publication or production certification.

Before assigning the next version:

1. Inspect the plugin header and version constants.
2. Inspect package/build metadata and update mechanisms.
3. Inspect the latest tag and release records.
4. Confirm whether the proposed change is a feature, fix, or breaking change.
5. Keep all version-bearing metadata consistent in the same release commit.

Do not claim a release has shipped unless the release artifact and publication status are verified.

## 2. Feature Stage and Substage Tracking

Feature Stage IDs are planning and traceability identifiers. They do not map one-to-one to product versions.

| Stage | Capability area |
|---|---|
| 1–4 | Core Plugin Foundation |
| 5 | Bulk Generation and Batch Processing |
| 6 | Publishing Workflow and Scheduling |
| 7 | SEO Analysis |
| 8 | Licensing and Entitlements |
| 9 | Production Readiness, Integration, Packaging, and Hardening |
| 9.10 | AI Prompt Studio and Prompt Approval Workflow (approved scope; implementation status must be tracked separately) |

Stage 9.10 work packages:

- **9.10A** — Prompt Manager and data schema
- **9.10B** — Prompt Studio administration UI
- **9.10C** — AI Prompt Generation Engine
- **9.10D** — Prompt Review, Editing, Approval, and Version History
- **9.10E** — Article Length Controller (word/character targets and actual-output measurement)
- **9.10F** — Single Generation and Article Modification integration
- **9.10G** — Bulk Generation, pause/resume, and job consistency integration
- **9.10H** — Quality validation, security review, and regression testing

A substage is complete only when its acceptance criteria, implementation evidence, tests, and documentation are recorded. A proposed or approved scope is not an implemented feature.

## 3. Mapping Feature Work to Product Versions

Use this policy as a release-planning guide:

| Change type | Product version impact |
|---|---|
| New backward-compatible feature set, such as Prompt Studio | MINOR |
| Small correction within an existing feature | PATCH |
| Security or reliability fix without compatibility break | PATCH |
| New optional API or extension point that remains compatible | MINOR |
| Removed/renamed public API, incompatible settings/data format, or mandatory breaking migration | MAJOR after `1.0.0` |
| Documentation-only update | Normally no plugin version bump unless shipped as part of a planned release |
| Stage completed but not packaged/released | No automatic version bump |

Example only: from the stable `1.0.0` baseline, a future backward-compatible feature release could use `1.1.0`; a backward-compatible fix could use `1.0.1`; an incompatible change may require `2.0.0`. These are examples, not assigned release versions. Verify the actual scope, release metadata, and intervening changes before selecting a version.

## 4. Git Branch Policy

Use short-lived, purpose-specific branches:

- `main` — integrated, reviewable baseline; no direct feature development.
- `feature/stage-<id>-<short-name>` — new feature work.
- `fix/<short-name>` — targeted bug fixes.
- `security/<short-name>` — security-sensitive fixes.
- `docs/<short-name>` — documentation-only changes.
- `release/<version>` — release stabilization, only when preparing a release.

Examples:

- `feature/stage-9-10-prompt-studio`
- `fix/license-page-warning`
- `fix/key-manager-test-contract`
- `docs/software-versioning-release-management`
- `release/0.2.0`

Branch rules:

1. Branch from a verified, up-to-date base.
2. Keep each branch focused and avoid combining unrelated features, security fixes, and documentation changes.
3. Open a PR with scope, changed files, risks, test evidence, and known limitations.
4. Do not merge duplicate PRs or branches containing the same commits.
5. Do not delete an unmerged branch until its work is preserved or explicitly abandoned.
6. Do not force-push shared branches without an agreed recovery plan.
7. Recheck the head SHA and PR state immediately before merge.

## 5. Commit Message Convention

Use a concise Conventional Commits-inspired format:

`<type>(<scope>): <summary>`

Recommended types:

- `feat` — new feature
- `fix` — bug fix
- `security` — security improvement
- `refactor` — behavior-preserving code restructuring
- `test` — tests or test infrastructure
- `docs` — documentation
- `build` — packaging or build process
- `ci` — continuous integration
- `chore` — maintenance

Examples:

- `feat(prompt-studio): add editable prompt approval workflow`
- `fix(key-manager): validate decoded key length`
- `security(provider): redact transport diagnostics`
- `test(bulk): cover paused batch resume state`
- `docs(release): define semantic versioning policy`

A commit message is descriptive metadata; it does not replace the PR's test evidence.

## 6. Changelog Policy

Maintain a root `CHANGELOG.md` using an `Unreleased` section and release headings.

Recommended categories:

- Added
- Changed
- Fixed
- Security
- Deprecated
- Removed
- Compatibility
- Known Issues

Each entry should describe user-visible or operational impact. Reference the Stage/Substage ID and PR/issue when available.

Example:

```markdown
## [Unreleased]

### Added
- [Stage 9.10D] Editable prompt review and explicit approval before article generation.

### Changed
- [Stage 9.10E] Article generation accepts target length and unit settings.

### Fixed
- [Stage 5] Corrected batch resume status handling.

### Security
- [Stage 9.9] Hardened key initialization and failure handling.
```

Do not place secrets, API keys, private customer information, or unverified release claims in the changelog.

## 7. Release Candidate and Release Workflow

### 7.1 Development

1. Create a scoped branch from the verified base.
2. Implement the stage/substage and its acceptance criteria.
3. Add or update automated tests.
4. Run PHP lint, focused tests, and the full available regression suite.
5. Update relevant documentation and changelog.
6. Open a PR and report exact test results, environment, and any exclusions.

### 7.2 Integration Gate

Before merging to `main`, require:

- Review of the full diff and changed-file list.
- PHP syntax checks for changed PHP files and the project-wide lint where practical.
- Focused tests for the changed behavior.
- Full regression suite with a recorded PASS/FAIL summary.
- Security checks appropriate to credentials, licensing, cryptography, HTTP, authorization, and data migrations.
- No unresolved high-impact failures; any exception must be explicitly reviewed and documented.
- Confirmation that no secrets, temporary probes, local configuration, or generated development assets entered the repository/package.
- Confirmation that user documentation accurately reflects implemented behavior.

A passing standalone test does not replace the full regression suite. Do not merge a release-critical change while unexplained failures remain.

### 7.3 Release Candidate

When the integrated scope is frozen:

1. Create a release branch, for example `release/0.2.0`.
2. Update all version metadata consistently.
3. Update `CHANGELOG.md` and release notes.
4. Run clean-install, upgrade, migration, licensing, provider, packaging, and regression checks appropriate to the release.
5. Build the ZIP using the documented packaging process.
6. Inspect the ZIP contents and verify required runtime files and exclusions.
7. Test installation and upgrade on a non-production WordPress site.
8. Mark the candidate `0.2.0-rc.1` only after the candidate build is identifiable and test evidence is recorded.

If a release-blocking issue is found, fix it on the release branch, rerun affected and required regression checks, and increment the RC suffix: `rc.2`, `rc.3`, etc. Do not silently replace an already shared candidate artifact.

### 7.4 Stable Release

A stable release requires explicit release approval and evidence that:

- Required acceptance criteria are complete.
- Regression and packaging gates pass.
- Known limitations are documented.
- Version metadata, changelog, and tag agree.
- The release ZIP is reproducible or its build procedure is recorded.
- Installation and upgrade paths have been verified.
- No unsupported production, customer, performance, or SEO guarantees are stated.

After approval:

1. Merge the release branch according to the repository's PR policy.
2. Create an annotated Git tag such as `v0.2.0` or `v1.0.0`.
3. Publish release notes and the verified artifact.
4. Record the artifact checksum and release date.
5. Do not move or reuse a published version tag. If a release is defective, issue a new version.

## 8. Hotfix Policy

For a critical defect in a released version:

1. Branch from the exact release tag.
2. Make the smallest safe correction.
3. Add a regression test reproducing the defect.
4. Run focused tests and the release regression gate.
5. Increment PATCH, for example `1.2.3` → `1.2.4`.
6. Merge or forward-port the fix to the active development baseline.
7. Record the security or operational impact without exposing exploit details or secrets.

## 9. Version Metadata Consistency

For every release, check all version-bearing locations used by the plugin, packaging, update, and documentation systems. At minimum inspect:

- Main plugin header `Version`
- Plugin constants or runtime version accessor
- Readme/package metadata where a version is stated
- Release ZIP filename and release notes
- Git tag
- Changelog heading

Use one authoritative version value where architecture permits. Avoid independently maintained version strings that can drift.

## 10. Test and Release Evidence

Every PR or release record should state:

- Stage/Substage ID
- Product version target (or “no version bump”)
- Base branch and exact head commit SHA
- Changed files and migration impact
- PHP/WP environment used
- PHP lint result
- Focused test result
- Full regression result
- Packaging result and archive inspection status
- Manual test results and untested scenarios
- Known issues and release-blocking status

Never label a test suite “PASS” if it contains failures, skipped tests, or unexecuted checks without clearly reporting those exceptions.

## 11. Policy Summary

- Product version follows SemVer; feature work follows Stage/Substage IDs.
- Stage completion does not automatically create a software release.
- New compatible features normally increment MINOR; fixes normally increment PATCH; breaking changes increment MAJOR after `1.0.0`.
- The stable baseline is `1.0.0`; verify the current main branch, plugin metadata, tags, and release records before assigning the next version.
- Merge and release decisions require actual validation evidence, not assumptions.
- Release tags are immutable identifiers for verified artifacts.

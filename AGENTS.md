# Joomla External Login Developer Guidelines

Joomla 5/6 extension package providing external authentication (CAS, OIDC) and user synchronization.

Toolchain SSOT: `mise.toml` — run `mise install` for Bun. PHP and Composer run in a container through `bin/php` and `bin/composer`, which mise puts on the `PATH`, so the container engine must be running; where mise is not activated, call them as `bin/composer test`.

## Pointers

- Before running or reporting verification, read `docs/agents/verification.md`
- When opening a pull or merge request, read `docs/agents/pull-request.md`
- When filing or triaging an issue, read `docs/agents/issue-tracker.md`
- Dev stack & extension lifecycle: `.devcontainer/AGENTS.md`
- E2E tests (Playwright / `bun`): `e2e/AGENTS.md`
- Domain model & ADRs: `docs/agents/domain.md`
- Triage labels: `docs/agents/triage-labels.md`
- Code style rules: `.php-cs-fixer.dist.php`
- Static analysis: `phpstan.neon`
- Known limitations: `docs/known-limitations.md`

## Code Style

Non-derivable conventions:

- Import order: `Joomla\CMS` → other Joomla → project namespaces (alphabetical within groups)
- PHP entry points: `defined('_JEXEC') or die;`
- User-facing copy: Joomla `Text`; failures: Joomla exceptions

# Verification

How an agent exercises a change in this repo before it reaches review.
Human setup narrative lives in `README.md` and `.devcontainer/README.md`; this file
holds only what an agent needs.

## Starting the environment

```sh
composer run lint && composer run phpstan && composer test
```

<!-- drift:forge github -->
<!-- drift:entrypoint-cmd composer run lint && composer run phpstan && composer test -->

It never prompts. A step needing a human aborts non-zero naming the
prerequisite — see Human prerequisites below.

**Proof it ran**: PHPUnit exits 0 with all tests passing (`OK (57 tests, 120 assertions)`), PHPStan reports `[OK] No errors`, and PHP CS Fixer reports no fixable files.

Entry point: `https://www.dev.localhost:8443`. Test account: admin / credentials in `.devcontainer/README.md`. The host resolves `*.dev.localhost` to loopback, so no `/etc/hosts` entry is required.

## Checks

Task runner commands are defined in `composer.json`.

| What | Command |
| --- | --- |
| Gate (lint, static analysis, unit tests) | `composer run lint && composer run phpstan && composer test` |
| Code style check (dry-run) | `composer run lint` |
| Code style fix | `composer run fix` |
| Static analysis | `composer run phpstan` |
| Unit tests (all) | `composer test` |
| Single test | `composer test -- --filter <pattern>` |
| Extension package build | `./bundle.sh` |
| E2E environment check | `scripts/setup.sh --check` |
| E2E tests (headless) | `cd e2e && bun run --bun test` |
| E2E against Apereo CAS | `CAS_E2E_SERVERS=apereo` stack (`.devcontainer/AGENTS.md`), then `cd e2e && bun run --bun test -- --project=apereo` |

**A flaky test gets its cause fixed.** A sleep, a retry until green, or a
skip only hides it. Where the cause cannot be found, delete the test and say
why in the request, so the gap is on the record rather than in the suite.

## Human prerequisites

Run once, by a person. The start command fails until they are done.
`scripts/setup.sh` walks through the E2E ones; an agent confirms them with
`scripts/setup.sh --check`, which never prompts and prints one ✓/✗ line per check.

- [ ] Install a container engine and start it: `bin/php` and `bin/composer` run PHP and Composer in it (the engine of `CONTAINER_COMPOSE`, else Docker)
- [ ] Install toolchain via `mise install` (Bun, and `bin/` on the `PATH`)
- [ ] Run `composer install` in repository root
- [ ] For E2E / dev stack: generate TLS materials without `sudo` (`.devcontainer/generate-certs.sh .secrets`). Trusting the CA in a browser, including macOS without `sudo`, is in `.devcontainer/README.md`. `*.dev.localhost` needs no `/etc/hosts` entry.

## Ports

Traefik binds host ports `8080` (HTTP) and `8443` (HTTPS) on loopback (`127.0.0.1`), avoiding collisions with host-level services and rootless container engines (such as Podman). This stack is reached by hostname with port 8443. When another stack holds these ports, set `DEV_HTTPS_PORT`, `DEV_HTTP_PORT`, `DEV_MYSQL_PORT`, and `DEV_DASHBOARD_PORT` in `.devcontainer/.env` before the first start, and export the same `DEV_HTTPS_PORT` for E2E (`.devcontainer/README.md`, "Running next to another stack"). **Only one
agent runs the environment at a time.** Nothing enforces this: check
`docker compose -f .devcontainer/compose.yml ps` shows it down before starting.

## Changes that need a deployed environment

None: this repo has no deployed environment. Live external IdPs are
listed under Not verified.

## Capturing evidence

- Recording: `record-walkthrough` or `tcut` — fallback: Playwright video recordings in `e2e/test-results/`
- Screenshots: Playwright screenshots or terminal output captures
- UI locale: **`en`**. The extension ships `en-GB` language files only.
  Browser automation defaults to `en-US`, which matches. Captions follow
  English.

**This document is where the capture rules live**, and the request
document points here rather than restating them. A capture taken on the
developer's own machine carries their account's data, username, and home
paths as readily as a shared environment does. Assert on the frame, a
marker, or fixture data, and crop or mask what the tool happened to be
showing.

For a change behind a mode switch or feature flag, confirm the far end
received the call. A healthy container and a green build are not
evidence that an integration is wired up.

## Not verified

- Live external enterprise IdPs (Azure AD, Okta): verified locally against Keycloak mock/realm fixtures; live SaaS IdP end-to-end authentication cannot be executed without external tenant credentials.

A gap you could have closed is not a gap. Run the check whose dependency
you have already seen running, and report a check you skipped as untried,
rather than recording it here as one this repo cannot run.

<!-- drift:file bundle.sh -->
<!-- drift:file composer.json -->
<!-- drift:file .devcontainer/compose.yml -->

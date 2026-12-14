# E2E Tests — Agent Guidelines

**Context-offloaded SOP** for Playwright E2E. Root index: `AGENTS.md`.

Use **`bun` only** (not npm/pnpm/yarn). Runner command is `bun run --bun test`.

## Prerequisites

- Compose stack up with HTTPS (`.devcontainer/AGENTS.md`)
- Toolchain: `mise install` (SSOT: `mise.toml`)

## Projects

- `chromium`: every spec except `tests/apereo/`, against Keycloak.
- `apereo`: `tests/apereo/`, against the native Apereo CAS. Listed only when `CAS_E2E_SERVERS` names `apereo` and the stack runs with that profile (`.devcontainer/AGENTS.md`); CI runs both.

`DEV_HTTPS_PORT` comes from the shell, else `.devcontainer/.env`.

## Commands

```sh
cd e2e

bun install                     # install dependencies
bun run --bun test              # headless
bun run test:headed             # headed browser
bun run --bun test -- --grep <pattern>   # single test / filter
bun run --bun test -- --project=apereo   # Apereo CAS only
bun run test:debug              # debug
bun run test:ui                 # interactive UI
bun run report                  # HTML report
```

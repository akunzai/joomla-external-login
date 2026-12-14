import { readFileSync } from 'node:fs';
import { join } from 'node:path';
import { defineConfig, devices } from '@playwright/test';

// The stack's ports live in .devcontainer/.env (scripts/setup.sh writes them there). Take
// DEV_HTTPS_PORT from it unless the shell sets one, so the suite follows the stack without
// a second copy. Workers load this file too, so every fixture sees the same value.
if (!process.env.DEV_HTTPS_PORT) {
  try {
    const env = readFileSync(join(__dirname, '..', '.devcontainer', '.env'), 'utf8');
    const port = env.match(/^DEV_HTTPS_PORT=['"]?(\d+)['"]?\s*$/m)?.[1];
    if (port) {
      process.env.DEV_HTTPS_PORT = port;
    }
  } catch {
    // No .devcontainer/.env: the default port.
  }
}

const isCI = !!process.env.CI;
// Opt-in CAS servers next to Keycloak's, matching the compose profiles started
// (.devcontainer/README.md). Space- or comma-separated, e.g. CAS_E2E_SERVERS=apereo.
const casServers = (process.env.CAS_E2E_SERVERS ?? '').split(/[\s,]+/).filter(Boolean);

export default defineConfig({
  testDir: './tests',
  fullyParallel: false,
  forbidOnly: isCI,
  retries: isCI ? 2 : 0,
  workers: 1,
  reporter: isCI ? [['html'], ['github']] : [['html'], ['list']],
  timeout: 60000,
  expect: {
    timeout: 10000,
  },
  use: {
    baseURL: process.env.BASE_URL || `https://www.dev.localhost:${process.env.DEV_HTTPS_PORT || '8443'}`,
    trace: 'on-first-retry',
    screenshot: 'only-on-failure',
    video: 'on-first-retry',
    ignoreHTTPSErrors: true,
    launchOptions: {
      args: [
        '--host-resolver-rules=MAP *dev.localhost 127.0.0.1',
        '--disable-gpu',
        '--disable-dev-shm-usage',
        '--disable-background-networking',
      ],
    },
  },
  projects: [
    {
      name: 'chromium',
      testIgnore: 'apereo/**',
      use: { ...devices['Desktop Chrome'] },
    },
    // Listed only when its server runs, so a missing server fails the run instead of skipping.
    ...(casServers.includes('apereo')
      ? [{ name: 'apereo', testMatch: 'apereo/**/*.spec.ts', use: { ...devices['Desktop Chrome'] } }]
      : []),
  ],
  globalSetup: './global-setup.ts',
});

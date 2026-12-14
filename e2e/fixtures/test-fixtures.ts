import { test as base } from '@playwright/test';
import { AdminLoginPage } from '../pages/admin/login.page';
import { AdminDashboardPage } from '../pages/admin/dashboard.page';
import { ServersPage } from '../pages/admin/servers.page';
import { ServerEditPage } from '../pages/admin/server-edit.page';
import { UsersPage } from '../pages/admin/users.page';
import { CoreUsersPage } from '../pages/admin/core-users.page';
import { LogsPage } from '../pages/admin/logs.page';
import { PluginsPage } from '../pages/admin/plugins.page';
import { SiteHomePage } from '../pages/site/home.page';
import { KeycloakLoginPage } from '../pages/keycloak/login.page';
import { ApereoLoginPage } from '../pages/apereo/login.page';

// Test credentials
export const ADMIN_USERNAME = 'admin';
export const ADMIN_PASSWORD = 'ChangeTheP@ssw0rd';
export const KEYCLOAK_USERNAME = 'test';
export const KEYCLOAK_PASSWORD = 'test';
export const KEYCLOAK_USER_EMAIL = 'test@example.com';
export const KEYCLOAK_USER_DISPLAY_NAME = 'Foo Bar';
// A second Keycloak identity, not inherently tied to OIDC: the externallogin bridge plugin
// binds a Joomla account to whichever server first logs it in, so reusing KEYCLOAK_USERNAME
// here would make the OIDC suite's login attempt get rejected as "not activated for this
// server" once the CAS suite has already registered that identity against the CAS server.
export const OIDC_KEYCLOAK_USERNAME = 'test2';
export const OIDC_KEYCLOAK_PASSWORD = 'test2';
export const OIDC_KEYCLOAK_USER_EMAIL = 'test2@example.com';
// Apereo CAS fixture (.devcontainer/cas/config/cas.properties), for the opt-in apereo project.
export const APEREO_USERNAME = 'test';
export const APEREO_PASSWORD = 'test';
export const APEREO_USER_EMAIL = 'apereo@example.org';
export const APEREO_USER_DISPLAY_NAME = 'Apereo Test User';

// Define fixture types
type Fixtures = {
  adminLoginPage: AdminLoginPage;
  adminDashboardPage: AdminDashboardPage;
  serversPage: ServersPage;
  serverEditPage: ServerEditPage;
  usersPage: UsersPage;
  coreUsersPage: CoreUsersPage;
  logsPage: LogsPage;
  pluginsPage: PluginsPage;
  siteHomePage: SiteHomePage;
  keycloakLoginPage: KeycloakLoginPage;
  apereoLoginPage: ApereoLoginPage;
  authenticatedAdminPage: void;
};

// Extend the base test with custom fixtures
export const test = base.extend<Fixtures>({
  adminLoginPage: async ({ page }, use) => {
    await use(new AdminLoginPage(page));
  },

  adminDashboardPage: async ({ page }, use) => {
    await use(new AdminDashboardPage(page));
  },

  serversPage: async ({ page }, use) => {
    await use(new ServersPage(page));
  },

  serverEditPage: async ({ page }, use) => {
    await use(new ServerEditPage(page));
  },

  usersPage: async ({ page }, use) => {
    await use(new UsersPage(page));
  },

  coreUsersPage: async ({ page }, use) => {
    await use(new CoreUsersPage(page));
  },

  logsPage: async ({ page }, use) => {
    await use(new LogsPage(page));
  },

  pluginsPage: async ({ page }, use) => {
    await use(new PluginsPage(page));
  },

  siteHomePage: async ({ page }, use) => {
    await use(new SiteHomePage(page));
  },

  keycloakLoginPage: async ({ page }, use) => {
    await use(new KeycloakLoginPage(page));
  },

  apereoLoginPage: async ({ page }, use) => {
    await use(new ApereoLoginPage(page));
  },

  authenticatedAdminPage: async ({ page, adminLoginPage }, use) => {
    await adminLoginPage.goto();
    await adminLoginPage.login(ADMIN_USERNAME, ADMIN_PASSWORD);
    await page.waitForURL(/\/administrator\/index\.php/);

    // Wait for page to fully load
    await page.waitForLoadState('domcontentloaded');

    // Handle first-time welcome tour if it appears
    const shepherdModal = page.locator('.shepherd-modal-is-visible');
    if (await shepherdModal.isVisible().catch(() => false)) {
      // Try to click Skip/Cancel button
      const skipButton = page.locator('.shepherd-cancel-icon, .shepherd-button-secondary');
      if (await skipButton.first().isVisible().catch(() => false)) {
        await skipButton.first().click({ force: true });
      }
      // If still visible, remove via JavaScript
      if (await shepherdModal.isVisible().catch(() => false)) {
        await page.evaluate(() => {
          document.querySelectorAll('.shepherd-modal-overlay-container, .shepherd-element, svg.shepherd-modal-is-visible').forEach(el => el.remove());
        });
      }
    }

    // Handle Joomla Statistics opt-in dialog if it appears
    const statisticsDialog = page.locator('joomla-dialog, .joomla-modal').filter({ hasText: /statistics/i });
    if (await statisticsDialog.isVisible().catch(() => false)) {
      const noButton = statisticsDialog.getByRole('button', { name: 'No' });
      if (await noButton.isVisible().catch(() => false)) {
        await noButton.click({ force: true });
        await noButton.waitFor({ state: 'hidden', timeout: 2000 }).catch(() => {});
      }
    }

    await use();
  },
});

export { expect } from '@playwright/test';

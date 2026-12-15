import { type Browser, type Page } from '@playwright/test';
import {
  test,
  expect,
  ADMIN_USERNAME,
  ADMIN_PASSWORD,
  OIDC_KEYCLOAK_USERNAME,
  OIDC_KEYCLOAK_PASSWORD,
} from '../../fixtures/test-fixtures';
import { AdminLoginPage } from '../../pages/admin/login.page';
import { ServerEditPage } from '../../pages/admin/server-edit.page';
import { KeycloakLoginPage } from '../../pages/keycloak/login.page';
import { SiteHomePage } from '../../pages/site/home.page';

const OIDC_SERVER_ID = 2;
const OIDC_SERVER_TITLE = 'Keycloak OIDC';

// Logs the local super user in, in a browser context of its own so the visitor's session in the
// test's page is left alone. Log in before enabling autologin, which also applies to this login.
async function adminSession(browser: Browser, baseURL: string | undefined) {
  const context = await browser.newContext({ baseURL, ignoreHTTPSErrors: true });
  const page = await context.newPage();
  await new AdminLoginPage(page).goto();
  await new AdminLoginPage(page).login(ADMIN_USERNAME, ADMIN_PASSWORD);
  await page.waitForURL(/\/administrator\/index\.php/);
  const server = new ServerEditPage(page);

  return {
    async configure(change: (server: ServerEditPage) => Promise<void>) {
      await server.goto(OIDC_SERVER_ID);
      await change(server);
      await server.save();
    },
    close: () => context.close(),
  };
}

function redirectUriOf(page: Page) {
  return page
    .waitForRequest((request) => request.url().includes('/protocol/openid-connect/auth'))
    .then((request) => new URL(request.url()).searchParams.get('redirect_uri'));
}

// #327: with a fixed callback, every login on a client sends the same redirect_uri, and the
// page the login started from is restored from the login transaction.
test.describe('OIDC fixed callback', () => {
  let admin: Awaited<ReturnType<typeof adminSession>>;

  test.beforeEach(async ({ browser, baseURL }) => {
    admin = await adminSession(browser, baseURL);
    await admin.configure((server) => server.setFixedCallback(true));
  });

  test.afterEach(async () => {
    await admin.configure(async (server) => {
      await server.setFixedCallback(false);
      await server.setAutologin(false);
    });
    await admin.close();
  });

  test('an administrator login from a component page returns to that page', async ({ page, baseURL }) => {
    await page.goto('/administrator/index.php?option=com_content&view=articles');
    const redirectUri = redirectUriOf(page);
    await new AdminLoginPage(page).clickExternalLogin(OIDC_SERVER_TITLE);

    expect(await redirectUri).toBe(`${baseURL}/administrator/index.php?server=${OIDC_SERVER_ID}`);
    const keycloakLoginPage = new KeycloakLoginPage(page);
    await keycloakLoginPage.waitForKeycloakPage();
    await keycloakLoginPage.login(OIDC_KEYCLOAK_USERNAME, OIDC_KEYCLOAK_PASSWORD);

    await expect(page).toHaveURL(/\/administrator\/index\.php\?option=com_content&view=articles$/);
    // The start page is also where a failed login returns to: prove this one logged in.
    await expect(page.locator('#form-login')).toHaveCount(0);
    await expect(page.getByRole('heading', { name: 'Articles', exact: true })).toBeVisible();
  });

  test('a site login uses the site root as its callback', async ({ page, baseURL }) => {
    const siteHomePage = new SiteHomePage(page);
    await siteHomePage.goto();
    const redirectUri = redirectUriOf(page);
    await siteHomePage.clickExternalLogin(OIDC_SERVER_TITLE);

    expect(await redirectUri).toBe(`${baseURL}/`);
    const keycloakLoginPage = new KeycloakLoginPage(page);
    await keycloakLoginPage.waitForKeycloakPage();
    await keycloakLoginPage.login(OIDC_KEYCLOAK_USERNAME, OIDC_KEYCLOAK_PASSWORD);

    await expect(siteHomePage.logoutButton).toBeVisible();
  });

  test('a failed autologin returns to the page it started from', async ({ browser, baseURL }) => {
    await admin.configure((server) => server.setAutologin(true));
    const context = await browser.newContext({ baseURL, ignoreHTTPSErrors: true });

    try {
      const page = await context.newPage();
      const redirectUri = redirectUriOf(page);
      await page.goto('/index.php?option=com_users&view=login&search=a%20b', { waitUntil: 'commit' });

      expect(await redirectUri).toBe(`${baseURL}/`);
      await page.waitForURL(/view=login/, { timeout: 15000 });
      expect(page.url()).toContain('search=a%20b');
      expect(page.url()).not.toContain('error=');
    } finally {
      await context.close();
    }
  });
});

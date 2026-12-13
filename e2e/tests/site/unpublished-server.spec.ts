import { type Browser } from '@playwright/test';
import {
  test,
  expect,
  ADMIN_USERNAME,
  ADMIN_PASSWORD,
  KEYCLOAK_USERNAME,
  KEYCLOAK_PASSWORD,
} from '../../fixtures/test-fixtures';
import { AdminLoginPage } from '../../pages/admin/login.page';
import { ServersPage } from '../../pages/admin/servers.page';

const CAS_SERVER_TITLE = 'Keycloak CAS';

// Publishes or unpublishes a server as the local super user, in a browser context of its own so
// the visitor's session in the test's page is left alone.
async function setServerPublished(browser: Browser, baseURL: string | undefined, title: string, published: boolean) {
  const context = await browser.newContext({ baseURL, ignoreHTTPSErrors: true });

  try {
    const page = await context.newPage();
    const adminLoginPage = new AdminLoginPage(page);
    const serversPage = new ServersPage(page);

    await adminLoginPage.goto();
    await adminLoginPage.login(ADMIN_USERNAME, ADMIN_PASSWORD);
    await page.waitForURL(/\/administrator\/index\.php/);
    await serversPage.goto();

    if (published) {
      await serversPage.publishServer(title);
    } else {
      await serversPage.unpublishServer(title);
    }

    await expect(page.locator('joomla-alert[type="success"], .alert-success').first()).toBeVisible();
  } finally {
    await context.close();
  }
}

test.describe('Unpublished server', () => {
  test.afterEach(async ({ browser, baseURL }) => {
    await setServerPublished(browser, baseURL, CAS_SERVER_TITLE, true);
  });

  // The callback takes its server from session state that was set while the server was still
  // published. Unpublishing is how an administrator cuts an IdP off, so the ticket that comes
  // back afterwards must not log anyone in.
  test('a CAS login that returns after its server was unpublished is refused', async ({
    siteHomePage,
    keycloakLoginPage,
    browser,
    baseURL,
    page,
  }) => {
    await siteHomePage.goto();
    await siteHomePage.clickExternalLogin(CAS_SERVER_TITLE);
    await keycloakLoginPage.waitForKeycloakPage();

    await setServerPublished(browser, baseURL, CAS_SERVER_TITLE, false);

    await keycloakLoginPage.login(KEYCLOAK_USERNAME, KEYCLOAK_PASSWORD);
    await page.waitForURL(/^https:\/\/www\.dev\.localhost/);

    await expect(siteHomePage.externalLoginButton).toBeVisible();
    await expect(siteHomePage.logoutButton).toBeHidden();
  });
});

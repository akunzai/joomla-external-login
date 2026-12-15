import { type Browser, type BrowserContext, type Page } from '@playwright/test';
import {
  test,
  expect,
  ADMIN_USERNAME,
  ADMIN_PASSWORD,
  KEYCLOAK_USERNAME,
  KEYCLOAK_PASSWORD,
  KEYCLOAK_USER_EMAIL,
} from '../../fixtures/test-fixtures';
import { AdminLoginPage } from '../../pages/admin/login.page';
import { KeycloakLoginPage } from '../../pages/keycloak/login.page';
import { SiteHomePage } from '../../pages/site/home.page';

const CAS_SERVER_TITLE = 'Keycloak CAS';

async function newContext(browser: Browser, baseURL: string | undefined): Promise<BrowserContext> {
  return browser.newContext({ baseURL, ignoreHTTPSErrors: true });
}

// Submits the Keycloak credentials on `page`, which must show the Keycloak login form, and returns
// the URL Keycloak redirects back to (carrying the CAS ticket) without the browser following it.
// The ticket is left unused.
async function captureTicketUrl(page: Page): Promise<string> {
  let ticketUrl: string | undefined;

  // Intercept the credential POST itself: the redirect it answers with is read here and never
  // followed, so the ticket reaches Joomla only when the test sends it.
  await page.route('**/login-actions/authenticate**', async (route) => {
    const response = await route.fetch({ maxRedirects: 0 });
    const location = response.headers()['location'];

    if (location && new URL(location).searchParams.has('ticket')) {
      ticketUrl = location;
      await route.fulfill({ status: 200, contentType: 'text/plain', body: 'ticket captured' });
    } else {
      await route.fulfill({ response });
    }
  });

  const keycloakLoginPage = new KeycloakLoginPage(page);
  await keycloakLoginPage.login(KEYCLOAK_USERNAME, KEYCLOAK_PASSWORD);
  await expect(page.getByText('ticket captured')).toBeVisible();
  await page.unrouteAll();

  expect(ticketUrl).toBeDefined();
  return ticketUrl!;
}

// The Keycloak identity needs a Joomla account bound to the CAS server with administrator access,
// so that a ticket for it would log in to the administrator if accepted.
async function ensureCasAccountIsManager(browser: Browser, baseURL: string | undefined) {
  const context = await newContext(browser, baseURL);

  try {
    const page = await context.newPage();
    const siteHomePage = new SiteHomePage(page);
    const adminLoginPage = new AdminLoginPage(page);

    await siteHomePage.goto();
    await siteHomePage.clickExternalLogin(CAS_SERVER_TITLE);
    await new KeycloakLoginPage(page).completeLoginIfPrompted(KEYCLOAK_USERNAME, KEYCLOAK_PASSWORD);
    expect(await siteHomePage.isLoggedIn()).toBe(true);
    await siteHomePage.logoutAndWaitForGuest();

    await adminLoginPage.goto();
    await adminLoginPage.login(ADMIN_USERNAME, ADMIN_PASSWORD);
    await page.waitForURL(/\/administrator\/index\.php/);
    await page.goto(
      `/administrator/index.php?option=com_users&view=users&filter[search]=${encodeURIComponent(KEYCLOAK_USER_EMAIL)}`,
    );
    await page.locator('table tbody tr').filter({ hasText: KEYCLOAK_USER_EMAIL }).getByRole('link').first().click();
    await page.getByRole('tab', { name: 'Assigned User Groups' }).click();
    await page.getByLabel('Manager').check();
    await page.getByRole('button', { name: 'Save & Close' }).click();
    await expect(page.locator('joomla-alert[type="success"], .alert-success').first()).toBeVisible();
  } finally {
    await context.close();
  }
}

// A CAS ticket is bound only to its service URL. These tests hand a ticket issued for a login
// started in one browser session to another session, which must not be logged in by it; the
// session that started the login still is.
test.describe('CAS login bound to the session that started it', () => {
  test('administrator: a ticket from another session does not log in', async ({ browser, baseURL }) => {
    await ensureCasAccountIsManager(browser, baseURL);

    const starter = await newContext(browser, baseURL);
    const other = await newContext(browser, baseURL);

    try {
      const starterPage = await starter.newPage();
      const starterAdmin = new AdminLoginPage(starterPage);
      await starterAdmin.goto();
      await starterAdmin.clickExternalLogin(CAS_SERVER_TITLE);
      await new KeycloakLoginPage(starterPage).waitForKeycloakPage();
      const ticketUrl = await captureTicketUrl(starterPage);
      expect(new URL(ticketUrl).pathname).toMatch(/\/administrator\//);

      const otherPage = await other.newPage();
      await otherPage.goto(ticketUrl);
      await expect(otherPage.locator('#form-login')).toBeVisible();
      await expect(otherPage.locator('.com-cpanel')).toHaveCount(0);

      // The refused ticket was never redeemed: the session that started the login completes it.
      await starterPage.goto(ticketUrl);
      await expect(starterPage.getByRole('heading', { name: /Home Dashboard/i })).toBeVisible();
      expect(new URL(starterPage.url()).searchParams.has('cas_nonce')).toBe(false);
    } finally {
      await starter.close();
      await other.close();
    }
  });

  test('site: a ticket from another session does not log in', async ({ browser, baseURL }) => {
    const starter = await newContext(browser, baseURL);
    const other = await newContext(browser, baseURL);

    try {
      const starterPage = await starter.newPage();
      const starterHome = new SiteHomePage(starterPage);
      await starterHome.goto();
      await starterHome.clickExternalLogin(CAS_SERVER_TITLE);
      await new KeycloakLoginPage(starterPage).waitForKeycloakPage();
      const ticketUrl = await captureTicketUrl(starterPage);

      // The site callback takes its server from the session, so the other session has started
      // (and abandoned) a CAS login of its own before it receives the ticket.
      const otherPage = await other.newPage();
      const otherHome = new SiteHomePage(otherPage);
      await otherHome.goto();
      await otherHome.clickExternalLogin(CAS_SERVER_TITLE);
      await new KeycloakLoginPage(otherPage).waitForKeycloakPage();
      await otherPage.goto(ticketUrl);
      await expect(otherHome.externalLoginButton).toBeVisible();
      await expect(otherHome.logoutButton).toBeHidden();

      await starterPage.goto(ticketUrl);
      await expect(starterHome.logoutButton).toBeVisible();
      expect(new URL(starterPage.url()).searchParams.has('cas_nonce')).toBe(false);
    } finally {
      await starter.close();
      await other.close();
    }
  });
});

import { type Page } from '@playwright/test';
import {
  test,
  expect,
  APEREO_USERNAME,
  APEREO_PASSWORD,
  APEREO_USER_EMAIL,
  APEREO_USER_DISPLAY_NAME,
} from '../../fixtures/test-fixtures';
import { type ServersPage } from '../../pages/admin/servers.page';
import { type ServerEditPage } from '../../pages/admin/server-edit.page';

// Native Apereo CAS (compose profile apereo), next to Keycloak's CAS extension. This project
// runs only when CAS_E2E_SERVERS names apereo (playwright.config.ts). Both protocol versions the
// plugin speaks run against the one server, so each test starts without the Joomla account:
// otherwise the first version would register it and the second would only log it in.
const SERVER_TITLE = 'Apereo CAS';
const SITE_URL = /^https:\/\/www\.dev\.localhost(:\d+)?\//;

test.describe.configure({ mode: 'serial' });

async function setProtocol(serversPage: ServersPage, serverEditPage: ServerEditPage, casV3: boolean) {
  await serversPage.goto();
  await serverEditPage.goto(await serversPage.getServerId(SERVER_TITLE));
  await serverEditPage.setCasV3(casV3);
  // Save & Close checks the server back in, so later edits find it unlocked.
  await serverEditPage.saveAndClose();
  await expect(serversPage.heading).toBeVisible();
}

async function expectRegisteredFromAttributes(page: Page) {
  await page.goto(`/administrator/index.php?option=com_users&view=users&filter[search]=${encodeURIComponent(APEREO_USER_EMAIL)}`);
  // username_xpath and email_xpath read the email attribute, name_xpath the cn attribute.
  const row = page.locator('table tbody tr').filter({ hasText: APEREO_USER_EMAIL });
  await expect(row).toHaveCount(1);
  await expect(row).toContainText(APEREO_USER_DISPLAY_NAME);
}

for (const { version, casV3 } of [
  { version: '3.0', casV3: true },
  { version: '2.0', casV3: false },
]) {
  test(`CAS ${version} login registers the account from the released attributes`, async ({
    page,
    authenticatedAdminPage,
    serversPage,
    serverEditPage,
    coreUsersPage,
    siteHomePage,
    apereoLoginPage,
  }) => {
    void authenticatedAdminPage;
    await coreUsersPage.deleteUsers(APEREO_USER_EMAIL);
    await setProtocol(serversPage, serverEditPage, casV3);

    try {
      await siteHomePage.goto();
      await siteHomePage.clickExternalLogin(SERVER_TITLE);
      await apereoLoginPage.login(APEREO_USERNAME, APEREO_PASSWORD);
      await page.waitForURL(SITE_URL, { timeout: 15000 });
      expect(await siteHomePage.isLoggedIn()).toBe(true);

      await expectRegisteredFromAttributes(page);
    } finally {
      // The server is installed as CAS 3.0; leave it so for the tests that follow.
      if (!casV3) {
        await setProtocol(serversPage, serverEditPage, true);
      }
    }
  });
}

test('logout also ends the Apereo CAS session (autologout)', async ({ page, siteHomePage, apereoLoginPage }) => {
  await siteHomePage.goto();
  await siteHomePage.clickExternalLogin(SERVER_TITLE);
  await apereoLoginPage.login(APEREO_USERNAME, APEREO_PASSWORD);
  await page.waitForURL(SITE_URL, { timeout: 15000 });
  expect(await siteHomePage.isLoggedIn()).toBe(true);

  // Joomla sends the browser through /cas/logout?service=..., which Apereo follows back.
  const casLogout = page.waitForRequest((req) => /cas\.dev\.localhost(:\d+)?\/cas\/logout/.test(req.url()));
  await siteHomePage.logoutAndWaitForGuest();
  await casLogout;

  // Without a CAS session, the next login asks for credentials again instead of returning
  // straight to the site with a new ticket.
  await siteHomePage.clickExternalLogin(SERVER_TITLE);
  await apereoLoginPage.waitForLoginForm();
  await expect(apereoLoginPage.usernameInput).toBeVisible();
});

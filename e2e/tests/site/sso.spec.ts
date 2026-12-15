import { test, expect, KEYCLOAK_USERNAME, KEYCLOAK_PASSWORD, KEYCLOAK_USER_EMAIL } from '../../fixtures/test-fixtures';

test.describe('SSO with Keycloak', () => {
  test('should display External Login module on home page', async ({ siteHomePage }) => {
    await siteHomePage.goto();

    const isVisible = await siteHomePage.isExternalLoginModuleVisible();
    expect(isVisible).toBe(true);
  });

  test('should show login button in External Login module', async ({ siteHomePage }) => {
    await siteHomePage.goto();

    await expect(siteHomePage.externalLoginButton).toBeVisible();
  });

  test('should redirect to Keycloak on login click', async ({ siteHomePage, keycloakLoginPage, page }) => {
    await siteHomePage.goto();
    await siteHomePage.clickExternalLogin();

    // Wait for redirect to Keycloak
    await keycloakLoginPage.waitForKeycloakPage();

    // Verify we're on Keycloak login page
    await expect(keycloakLoginPage.usernameInput).toBeVisible();
    await expect(keycloakLoginPage.passwordInput).toBeVisible();
  });

  test('should login via Keycloak and redirect back to Joomla', async ({
    siteHomePage,
    keycloakLoginPage,
    page,
  }) => {
    await siteHomePage.goto();
    await siteHomePage.clickExternalLogin();

    // Wait for Keycloak page
    await keycloakLoginPage.waitForKeycloakPage();

    // Login with Keycloak credentials
    await keycloakLoginPage.login(KEYCLOAK_USERNAME, KEYCLOAK_PASSWORD);

    // Wait for redirect back to Joomla
    await page.waitForURL(/^https:\/\/www\.dev\.local\/?/, { timeout: 15000 });

    // Verify user is logged in
    const isLoggedIn = await siteHomePage.isLoggedIn();
    expect(isLoggedIn).toBe(true);
  });

  test('should show logout button after SSO login', async ({
    siteHomePage,
    keycloakLoginPage,
    page,
  }) => {
    await siteHomePage.goto();
    await siteHomePage.clickExternalLogin();

    await keycloakLoginPage.waitForKeycloakPage();
    await keycloakLoginPage.login(KEYCLOAK_USERNAME, KEYCLOAK_PASSWORD);

    await page.waitForURL(/^https:\/\/www\.dev\.local\/?/, { timeout: 15000 });

    await expect(siteHomePage.logoutButton).toBeVisible();
  });

  test('should logout from SSO session', async ({
    siteHomePage,
    keycloakLoginPage,
    page,
  }) => {
    // Login first
    await siteHomePage.goto();
    await siteHomePage.clickExternalLogin();

    await keycloakLoginPage.waitForKeycloakPage();
    await keycloakLoginPage.login(KEYCLOAK_USERNAME, KEYCLOAK_PASSWORD);

    await page.waitForURL(/^https:\/\/www\.dev\.local\/?/, { timeout: 15000 });

    // Verify logged in
    expect(await siteHomePage.isLoggedIn()).toBe(true);

    // Logout
    await siteHomePage.clickLogout();

    // Wait for logout to complete
    await page.waitForTimeout(2000);

    // Verify logged out - login button should be visible again
    await siteHomePage.goto();
    await expect(siteHomePage.externalLoginButton).toBeVisible();
  });

  test('should create user on first SSO login (auto-register)', async ({
    siteHomePage,
    keycloakLoginPage,
    usersPage,
    authenticatedAdminPage,
    page,
  }) => {
    // First, do SSO login to create user
    await siteHomePage.goto();
    await siteHomePage.clickExternalLogin();

    await keycloakLoginPage.waitForKeycloakPage();
    await keycloakLoginPage.login(KEYCLOAK_USERNAME, KEYCLOAK_PASSWORD);

    await page.waitForURL(/^https:\/\/www\.dev\.local\/?/, { timeout: 15000 });

    // Logout from site
    await siteHomePage.clickLogout();
    await page.waitForTimeout(2000);

    // Now check admin for the user
    void authenticatedAdminPage;
    await usersPage.goto();

    // Search for the user by email
    await usersPage.searchUser(KEYCLOAK_USER_EMAIL);

    // User should be visible (was auto-registered)
    const isVisible = await usersPage.isUserVisible(KEYCLOAK_USER_EMAIL);
    expect(isVisible).toBe(true);
  });

  test('should deny login when user matches blocked user regex pattern', async ({
    siteHomePage,
    keycloakLoginPage,
    serverEditPage,
    authenticatedAdminPage,
    page,
  }) => {
    void authenticatedAdminPage;

    // Ensure site user is logged out first
    await siteHomePage.goto();
    if (await siteHomePage.isLoggedIn()) {
      await siteHomePage.clickLogout();
    }

    // Configure server regex_user to block the test user (pattern that does not match 'test')
    await serverEditPage.goto(1);
    await serverEditPage.setRegexUser('^blocked_user_only.*$');
    await serverEditPage.save();
    expect(await serverEditPage.regexUserInput.inputValue()).toBe('^blocked_user_only.*$');

    try {
      // Attempt SSO login
      await siteHomePage.goto();
      await siteHomePage.clickExternalLogin();

      await keycloakLoginPage.waitForKeycloakPage();
      await keycloakLoginPage.login(KEYCLOAK_USERNAME, KEYCLOAK_PASSWORD);

      // Wait for navigation back to Joomla
      await page.waitForTimeout(2000);

      // Verify user is NOT logged in (blocked)
      const isLoggedIn = await siteHomePage.isLoggedIn();
      expect(isLoggedIn).toBe(false);
    } finally {
      // Reset server regex_user to allow all users (.*)
      await serverEditPage.goto(1);
      await serverEditPage.setRegexUser('.*');
      await serverEditPage.save();
    }
  });

  test('should deny login when email_verified_xpath resolves to false', async ({
    siteHomePage,
    keycloakLoginPage,
    serverEditPage,
    authenticatedAdminPage,
    page,
  }) => {
    void authenticatedAdminPage;

    // Ensure site user is logged out first
    await siteHomePage.goto();
    if (await siteHomePage.isLoggedIn()) {
      await siteHomePage.clickLogout();
    }

    // Force the check to false() regardless of the actual emailVerified attribute, so this
    // exercises the deny path without depending on a dedicated unverified Keycloak fixture user.
    await serverEditPage.goto(1);
    await serverEditPage.clickTab(/Attributes/i);
    const originalXpath = await serverEditPage.emailVerifiedXpathInput.inputValue();
    await serverEditPage.setEmailVerifiedXpath('false()');
    await serverEditPage.save();
    expect(await serverEditPage.emailVerifiedXpathInput.inputValue()).toBe('false()');

    try {
      // Attempt SSO login
      await siteHomePage.goto();
      await siteHomePage.clickExternalLogin();

      await keycloakLoginPage.waitForKeycloakPage();
      await keycloakLoginPage.login(KEYCLOAK_USERNAME, KEYCLOAK_PASSWORD);

      // Wait for navigation back to Joomla
      await page.waitForTimeout(2000);

      // Verify user is NOT logged in (denied)
      const isLoggedIn = await siteHomePage.isLoggedIn();
      expect(isLoggedIn).toBe(false);

      // Protocol-level denials must claim the auth attempt so core authentication/joomla
      // cannot clobber the real reason with its empty-credentials fallback (#249-class bug).
      await expect(page.getByText(/Empty password not allowed/i)).toHaveCount(0);
      await expect(page.getByText(/email address is not verified/i)).toBeVisible();

      // #262: after a failed SSO, core leaves the user on /component/users/login. Retrying
      // External Login from that SEF path must not resolve a relative index.php?... into a 404.
      // Keycloak still holds an SSO session from the first attempt, so #username often never
      // appears — wait for a request to the IdP instead of waitForKeycloakPage().
      const idpRequest = page.waitForRequest(
        (req) => req.url().includes('auth.dev.localhost'),
        { timeout: 15000 },
      );
      await siteHomePage.clickExternalLogin();
      await idpRequest;
      await expect(page).not.toHaveURL(/\/component\/users\/index\.php/);
      await expect(page.getByText(/The requested page can't be found|404 Page not found/i)).toHaveCount(0);
    } finally {
      // Restore the seeded email_verified_xpath (rather than clearing it), so the demo server
      // keeps demonstrating the pass-path with the check active for later runs/tests.
      await serverEditPage.goto(1);
      await serverEditPage.setEmailVerifiedXpath(originalXpath);
      await serverEditPage.save();
    }
  });

  test('should map user groups from CAS attributes during SSO login', async ({
    siteHomePage,
    keycloakLoginPage,
    serverEditPage,
    usersPage,
    authenticatedAdminPage,
    page,
  }) => {
    void authenticatedAdminPage;

    // Ensure site user is logged out first
    await siteHomePage.goto();
    if (await siteHomePage.isLoggedIn()) {
      await siteHomePage.clickLogout();
    }

    // Configure CAS server group attribute mapping (e.g. cas:attributes/cas:display_name)
    await serverEditPage.goto(1);
    await serverEditPage.setGroupXpath('cas:attributes/cas:display_name');
    await serverEditPage.setGroupSeparator(' ');
    await serverEditPage.save();
    expect(await serverEditPage.groupXpathInput.inputValue()).toBe('cas:attributes/cas:display_name');

    try {
      // Perform SSO login
      await siteHomePage.goto();
      await siteHomePage.clickExternalLogin();

      await keycloakLoginPage.waitForKeycloakPage();
      await keycloakLoginPage.login(KEYCLOAK_USERNAME, KEYCLOAK_PASSWORD);

      await page.waitForURL(/^https:\/\/www\.dev\.local\/?/, { timeout: 15000 });

      // Verify logged in on site
      expect(await siteHomePage.isLoggedIn()).toBe(true);

      // Check user in com_externallogin admin users list
      await usersPage.goto();
      await usersPage.searchUser(KEYCLOAK_USER_EMAIL);
      expect(await usersPage.isUserVisible(KEYCLOAK_USER_EMAIL)).toBe(true);
    } finally {
      // Reset server group mapping settings
      await serverEditPage.goto(1);
      await serverEditPage.setGroupXpath('');
      await serverEditPage.setGroupSeparator('');
      await serverEditPage.save();
    }
  });

  // #334: Keycloak answers the CAS base URL with 405, which the reachability check used to
  // read as "server down", so autologin never sent a guest through the CAS gateway.
  test('should send a guest through the CAS gateway when autologin is enabled', async ({
    serverEditPage,
    authenticatedAdminPage,
    browser,
  }) => {
    void authenticatedAdminPage;
    const CAS_SERVER_ID = 1;
    await serverEditPage.goto(CAS_SERVER_ID);
    await serverEditPage.setAutologin(true);
    await serverEditPage.save();

    const guestContext = await browser.newContext({ ignoreHTTPSErrors: true });
    const guestPage = await guestContext.newPage();

    try {
      const gatewayRequest = guestPage.waitForRequest(
        (request) => request.url().includes('/protocol/cas/login') && request.url().includes('gateway=true'),
        { timeout: 15000 },
      );
      await guestPage.goto('/', { waitUntil: 'commit' });
      await gatewayRequest;

      // No Keycloak session: the gateway returns without a ticket and the guest stays a guest,
      // on a URL that no longer carries the login nonce.
      await guestPage.waitForURL((url) => url.hostname === 'www.dev.localhost' && !url.searchParams.has('cas_nonce'), { timeout: 15000 });
      await expect(guestPage.locator('.externallogin').getByText(/Log out/i)).toHaveCount(0);
    } finally {
      await guestContext.close();
      await serverEditPage.goto(CAS_SERVER_ID);
      await serverEditPage.setAutologin(false);
      await serverEditPage.save();
    }
  });
});

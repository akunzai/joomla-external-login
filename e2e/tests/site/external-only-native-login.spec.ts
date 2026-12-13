import { test, expect, KEYCLOAK_USERNAME, KEYCLOAK_PASSWORD } from '../../fixtures/test-fixtures';

const CAS_SERVER_TITLE = 'Keycloak CAS';
const REMEMBER_ME_COOKIE = /^joomla_remember_me_/;

test.describe('Native login of an external-only account', () => {
  // An auto-registered account has no Joomla password: it answers to its identity provider
  // only. A visitor can still ask Joomla for a remember-me cookie by carrying remember=1 through
  // the CAS service URL. That cookie checks neither the IdP nor the server's block lists, so it
  // must not start a session on its own.
  test('a remember-me cookie alone does not log an external-only account in', async ({
    siteHomePage,
    keycloakLoginPage,
    page,
  }) => {
    // The module takes the page it was submitted from as the CAS service URL.
    await page.goto('/?remember=1');
    await siteHomePage.clickExternalLogin(CAS_SERVER_TITLE);
    await keycloakLoginPage.completeLoginIfPrompted(KEYCLOAK_USERNAME, KEYCLOAK_PASSWORD);
    expect(await siteHomePage.isLoggedIn()).toBe(true);

    // Keep nothing but the remember-me cookie: no Joomla session, no Keycloak session.
    const context = page.context();
    const rememberMe = (await context.cookies()).filter((cookie) => REMEMBER_ME_COOKIE.test(cookie.name));
    expect(rememberMe, 'Joomla issued a remember-me cookie for the CAS login').toHaveLength(1);
    await context.clearCookies();
    await context.addCookies(rememberMe);

    await siteHomePage.goto();

    await expect(siteHomePage.externalLoginButton).toBeVisible();
    await expect(siteHomePage.logoutButton).toBeHidden();
  });
});

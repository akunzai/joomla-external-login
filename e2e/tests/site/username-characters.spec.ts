import { test, expect, KEYCLOAK_USERNAME, KEYCLOAK_PASSWORD } from '../../fixtures/test-fixtures';

const CAS_SERVER_ID = 1;
const CAS_SERVER_TITLE = 'Keycloak CAS';

test.describe('Username with characters Joomla does not accept', () => {
  // Joomla rejects ; in a username. Removing it would let the identity "te;st" log in to the
  // account of the identity "test", so the login is denied.
  test('a CAS username that only differs by such a character does not reach the other account', async ({
    siteHomePage,
    keycloakLoginPage,
    serverEditPage,
    authenticatedAdminPage,
    page,
  }) => {
    void authenticatedAdminPage;

    // Make the fixture identity "test" present itself as "te;st", without a dedicated Keycloak user.
    const usernameXpath = page.locator(
      'textarea[name="jform[params][username_xpath]"], input[name="jform[params][username_xpath]"]',
    );
    await serverEditPage.goto(CAS_SERVER_ID);
    await serverEditPage.clickTab(/Attributes/i);
    const originalXpath = await usernameXpath.inputValue();
    await usernameXpath.fill('concat(substring(cas:user, 1, 2), ";", substring(cas:user, 3))');
    await serverEditPage.save();

    try {
      await siteHomePage.goto();
      await siteHomePage.clickExternalLogin(CAS_SERVER_TITLE);
      await keycloakLoginPage.completeLoginIfPrompted(KEYCLOAK_USERNAME, KEYCLOAK_PASSWORD);

      await expect(page.getByText(/contains characters that this site does not accept/i)).toBeVisible();
      await expect(siteHomePage.logoutButton).toBeHidden();
    } finally {
      await serverEditPage.goto(CAS_SERVER_ID);
      await serverEditPage.clickTab(/Attributes/i);
      await usernameXpath.fill(originalXpath);
      await serverEditPage.save();
    }
  });
});

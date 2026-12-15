import { type Page } from '@playwright/test';
import { test, expect } from '../../fixtures/test-fixtures';

// "Disable for all users" unbinds a server's accounts, but like the per-account action it must keep
// the accounts that have no Joomla password: unbound, nothing would stop a remember-me cookie or a
// passkey from logging them in without the identity provider.
const CAS_SERVER_ID = 1;
const CAS_SERVER_TITLE = 'Keycloak CAS';

async function token(page: Page): Promise<string> {
  return page.evaluate(() => (window as unknown as { Joomla: { getOptions: (key: string) => string } }).Joomla.getOptions('csrf.token'));
}

async function usersTask(page: Page, task: string, fields: Record<string, string>) {
  await page.goto('/administrator/index.php?option=com_externallogin&view=users');
  const response = await page.request.post('/administrator/index.php?option=com_externallogin&view=users', {
    form: { task, [await token(page)]: '1', ...fields },
  });
  expect(response.ok()).toBe(true);
}

async function createAccount(page: Page, username: string): Promise<string> {
  await page.goto('/administrator/index.php?option=com_users&task=user.add');
  await page.locator('#jform_name').fill(username);
  await page.locator('#jform_username').fill(username);
  await page.locator('#jform_password').fill('AccountP@ssw0rd1');
  await page.locator('#jform_password2').fill('AccountP@ssw0rd1');
  await page.locator('#jform_email').fill(`${username}@example.com`);
  await page.getByRole('button', { name: 'Save & Close' }).click();
  await expect(page.locator('joomla-alert[type="success"], .alert-success').first()).toBeVisible();

  await page.goto(`/administrator/index.php?option=com_externallogin&view=users&filter[search]=${username}`);
  return page.locator('table tbody tr').filter({ hasText: username }).first().locator('input[name="cid[]"]').inputValue();
}

async function boundServer(page: Page, username: string): Promise<string> {
  await page.goto(`/administrator/index.php?option=com_externallogin&view=users&filter[search]=${username}`);
  return (await page.locator('table tbody tr').filter({ hasText: username }).first().innerText()).trim();
}

test.describe('Disable for all users', () => {
  test('keeps accounts without a Joomla password bound and unbinds the others', async ({ page, authenticatedAdminPage }) => {
    void authenticatedAdminPage;
    const stamp = Date.now();
    const externalOnly = `el-extonly-${stamp}`;
    const withPassword = `el-withpw-${stamp}`;

    const externalOnlyId = await createAccount(page, externalOnly);
    const withPasswordId = await createAccount(page, withPassword);
    await usersTask(page, 'users.enableExternallogin', { 'cid[]': externalOnlyId, server: String(CAS_SERVER_ID) });
    await usersTask(page, 'users.enableExternallogin', { 'cid[]': withPasswordId, server: String(CAS_SERVER_ID) });
    await usersTask(page, 'users.disableJoomla', { 'cid[]': externalOnlyId });
    expect(await boundServer(page, externalOnly)).toContain(CAS_SERVER_TITLE);
    expect(await boundServer(page, withPassword)).toContain(CAS_SERVER_TITLE);

    await usersTask(page, 'users.disableExternalloginGlobal', { server: String(CAS_SERVER_ID) });

    expect(await boundServer(page, externalOnly)).toContain(CAS_SERVER_TITLE);
    expect(await boundServer(page, withPassword)).not.toContain(CAS_SERVER_TITLE);
  });
});

import { type Page } from '@playwright/test';
import { test, expect, ADMIN_USERNAME, ADMIN_PASSWORD } from '../../fixtures/test-fixtures';
import { AdminLoginPage } from '../../pages/admin/login.page';

// A Manager given only core.manage on External Login: it may use the component, but changing
// accounts or servers follows com_users, where the default Manager group has no edit rights.
const MANAGER_USERNAME = 'el-manager';
const MANAGER_PASSWORD = 'ManagerP@ssw0rd1';
const MANAGER_GROUP_ID = 6;

async function login(page: Page, username: string, password: string) {
  const loginPage = new AdminLoginPage(page);
  await loginPage.goto();
  await loginPage.login(username, password);
  await page.waitForURL(/\/administrator\/index\.php/);
}

test.describe('External Login delegated to a Manager', () => {
  test.beforeAll(async ({ browser }) => {
    test.setTimeout(60_000);
    const page = await browser.newPage();
    await login(page, ADMIN_USERNAME, ADMIN_PASSWORD);

    // Create the Manager account once per stack.
    await page.goto(`/administrator/index.php?option=com_users&view=users&filter[search]=${MANAGER_USERNAME}`);
    if (!(await page.locator('table tbody tr').filter({ hasText: MANAGER_USERNAME }).count())) {
      await page.goto('/administrator/index.php?option=com_users&task=user.add');
      await page.locator('#jform_name').fill('External Login Manager');
      await page.locator('#jform_username').fill(MANAGER_USERNAME);
      await page.locator('#jform_password').fill(MANAGER_PASSWORD);
      await page.locator('#jform_password2').fill(MANAGER_PASSWORD);
      await page.locator('#jform_email').fill('el-manager@example.com');
      await page.getByRole('tab', { name: 'Assigned User Groups' }).click();
      await page.getByRole('checkbox', { name: /^– Manager$/ }).check();
      await page.getByRole('button', { name: 'Save & Close' }).click();
      await expect(page.locator('joomla-alert[type="success"], .alert-success').first()).toBeVisible();
    }

    // Grant the Manager group core.manage on External Login (Options > Permissions).
    await page.goto('/administrator/index.php?option=com_config&view=component&component=com_externallogin');
    await page.getByRole('tab', { name: 'Permissions' }).click();
    await page.locator('#permissions-sliders').getByRole('tab', { name: /Manager/ }).click();
    const manage = page.locator(`[id="jform_rules_core.manage_${MANAGER_GROUP_ID}"]`);
    await manage.selectOption('1');
    await page.getByRole('button', { name: 'Save & Close' }).click();
    await expect(page.locator('joomla-alert[type="success"], .alert-success').first()).toBeVisible();

    await page.close();
  });

  test.beforeEach(async ({ page }) => {
    await login(page, MANAGER_USERNAME, MANAGER_PASSWORD);
  });

  test('can still open the component', async ({ page }) => {
    await page.goto('/administrator/index.php?option=com_externallogin&view=users');

    await expect(page.getByRole('heading', { name: /Users/i })).toBeVisible();
  });

  test('cannot disable the Joomla login of an account', async ({ page }) => {
    await page.goto(`/administrator/index.php?option=com_externallogin&view=users&filter[search]=${ADMIN_USERNAME}`);
    const row = page.locator('table tbody tr').filter({ hasText: ADMIN_USERNAME }).first();
    await row.locator('input[type="checkbox"]').check();
    await page.getByRole('button', { name: 'Disable Joomla' }).click();
    await page.getByRole('button', { name: 'Yes' }).click();

    await expect(page.getByText(/don't have permission/i).first()).toBeVisible();
  });

  test('cannot create or edit a server', async ({ page }) => {
    await page.goto('/administrator/index.php?option=com_externallogin&task=server.edit&id=1');

    await expect(page).toHaveURL(/view=servers/);
    await expect(page.locator('joomla-alert[type="danger"], .alert-danger').first()).toBeVisible();
  });

  test('cannot import users', async ({ page }) => {
    // Unique per run, so a row left by an earlier run cannot mask or fake the result.
    const intruder = `intruder-${Date.now()}`;
    // The upload modal posts here; a token is needed to reach the permission check. The row asks
    // for an ordinary group, so only the com_users rights can refuse it.
    await page.goto('/administrator/index.php?option=com_externallogin&view=upload&tmpl=component&id=1');
    const token = await page.evaluate(() => (window as unknown as { Joomla: { getOptions: (key: string) => string } }).Joomla.getOptions('csrf.token'));
    const response = await page.request.post('/administrator/index.php?option=com_externallogin&task=server.upload', {
      multipart: {
        'jform[id]': '1',
        [token]: '1',
        'jform[file]': { name: 'users.csv', mimeType: 'text/csv', buffer: Buffer.from(`${intruder},Intruder,${intruder}@example.com,2\n`) },
      },
    });
    expect(response.url()).toContain('view=upload');
    expect(response.url()).not.toContain('view=success');
    await page.goto(`/administrator/index.php?option=com_externallogin&view=users&filter[search]=${intruder}`);
    await expect(page.locator('table tbody tr').filter({ hasText: `${intruder}@example.com` })).toHaveCount(0);
  });
});

// Joomla's default Administrator group holds core.admin on com_users, but it is kept from becoming
// a Super User. A server decides which identity logs in to its bound accounts and which groups they
// get, so only a Super User may configure one.
const ADMINISTRATOR_USERNAME = 'el-administrator';
const ADMINISTRATOR_PASSWORD = 'AdministratorP@ssw0rd1';

test.describe('External Login servers and the default Administrator group', () => {
  test.beforeAll(async ({ browser }) => {
    test.setTimeout(60_000);
    const page = await browser.newPage();
    await login(page, ADMIN_USERNAME, ADMIN_PASSWORD);

    // Create the Administrator account once per stack; no permission is changed.
    await page.goto(`/administrator/index.php?option=com_users&view=users&filter[search]=${ADMINISTRATOR_USERNAME}`);
    if (!(await page.locator('table tbody tr').filter({ hasText: ADMINISTRATOR_USERNAME }).count())) {
      await page.goto('/administrator/index.php?option=com_users&task=user.add');
      await page.locator('#jform_name').fill('External Login Administrator');
      await page.locator('#jform_username').fill(ADMINISTRATOR_USERNAME);
      await page.locator('#jform_password').fill(ADMINISTRATOR_PASSWORD);
      await page.locator('#jform_password2').fill(ADMINISTRATOR_PASSWORD);
      await page.locator('#jform_email').fill('el-administrator@example.com');
      await page.getByRole('tab', { name: 'Assigned User Groups' }).click();
      await page.getByRole('checkbox', { name: /^⋮ – Administrator$/ }).check();
      await page.getByRole('button', { name: 'Save & Close' }).click();
      await expect(page.locator('joomla-alert[type="success"], .alert-success').first()).toBeVisible();
    }

    await page.close();
  });

  test.beforeEach(async ({ page }) => {
    await login(page, ADMINISTRATOR_USERNAME, ADMINISTRATOR_PASSWORD);
  });

  test('can open the servers list', async ({ page }) => {
    await page.goto('/administrator/index.php?option=com_externallogin&view=servers');

    await expect(page.locator('table tbody tr').first()).toBeVisible();
  });

  test('cannot edit a server', async ({ page }) => {
    await page.goto('/administrator/index.php?option=com_externallogin&task=server.edit&id=1');

    await expect(page).toHaveURL(/view=servers/);
    await expect(page.locator('joomla-alert[type="danger"], .alert-danger').first()).toBeVisible();
    await expect(page.locator('#jform_title')).toHaveCount(0);
  });

  test('cannot save a server by posting the form directly', async ({ page }) => {
    // What an attacker would send: the edit form's fields, posted straight to server.apply.
    await page.goto('/administrator/index.php?option=com_externallogin&view=servers');
    const token = await page.evaluate(() => (window as unknown as { Joomla: { getOptions: (key: string) => string } }).Joomla.getOptions('csrf.token'));
    const title = `Hijacked ${Date.now()}`;
    const response = await page.request.post('/administrator/index.php?option=com_externallogin&task=server.apply&id=1', {
      form: { 'jform[id]': '1', 'jform[title]': title, [token]: '1' },
    });
    expect(response.url()).not.toContain('layout=edit');

    await page.goto('/administrator/index.php?option=com_externallogin&view=servers');
    await expect(page.locator('table tbody').getByText(title)).toHaveCount(0);
  });

  test('cannot unpublish a server', async ({ page }) => {
    await page.goto('/administrator/index.php?option=com_externallogin&view=servers');
    const row = page.locator('table tbody tr').first();
    await row.locator('input[type="checkbox"]').check();
    await page.getByRole('button', { name: 'Unpublish' }).click();

    await expect(page.getByText(/not permitted|don't have permission/i).first()).toBeVisible();
    await expect(row.locator('.icon-publish, .icon-check').first()).toBeVisible();
  });
});

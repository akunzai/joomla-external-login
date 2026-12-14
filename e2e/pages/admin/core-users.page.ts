import { type Dialog, type Page, type Locator } from '@playwright/test';

// Joomla core's own Users manager (com_users), distinct from com_externallogin's bridge
// Users list (see users.page.ts) — used to verify actual Joomla user-group assignment.
export class CoreUsersPage {
  readonly page: Page;

  constructor(page: Page) {
    this.page = page;
  }

  // Mirrors the "view users in this group" link Joomla's own Groups manager renders
  // (administrator/components/com_users/tmpl/groups/default.php).
  async gotoFilteredByGroup(groupId: number) {
    await this.page.goto(`/administrator/index.php?option=com_users&view=users&filter[group_id]=${groupId}`);
    await this.page.waitForLoadState('networkidle');
  }

  /**
   * Delete every account whose row matches `search` (Joomla's own search box), so a spec can
   * start from an account that does not exist yet. Does nothing when there is none.
   */
  async deleteUsers(search: string) {
    await this.page.goto(`/administrator/index.php?option=com_users&view=users&filter[search]=${encodeURIComponent(search)}`);
    const rows = this.page.locator('table tbody tr').filter({ hasText: search });
    if (await rows.count() === 0) {
      return;
    }
    await this.page.locator('input[name="checkall-toggle"]').check();
    await this.page.getByRole('button', { name: 'Actions' }).click();
    // Joomla asks with its own dialog; accept a native window.confirm too, should one appear.
    const acceptNative = (dialog: Dialog) => dialog.accept();
    this.page.once('dialog', acceptNative);
    await this.page.locator('button.button-delete').first().click();
    const yes = this.page.getByRole('dialog').getByRole('button', { name: 'Yes', exact: true });
    // isVisible() does not wait; the dialog opens a moment after the click.
    if (await yes.waitFor({ timeout: 5000 }).then(() => true, () => false)) {
      await yes.click();
    }
    this.page.off('dialog', acceptNative);
    await this.page.locator('.alert-success, joomla-alert[type="success"]').waitFor({ timeout: 10000 });
  }

  async getUserRow(identifier: string): Promise<Locator> {
    return this.page.locator('table tbody tr, table tr').filter({ hasText: identifier });
  }

  async isUserVisible(identifier: string): Promise<boolean> {
    const row = await this.getUserRow(identifier);
    try {
      await row.first().waitFor({ state: 'visible', timeout: 5000 });
      return true;
    } catch {
      return false;
    }
  }
}

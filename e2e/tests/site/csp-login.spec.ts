import { test, expect } from '../../fixtures/test-fixtures';

// #328: the login modules must start an external login under `script-src 'self'`, which blocks
// inline handlers, and must still work when the module script itself cannot load.
for (const client of ['site', 'administrator'] as const) {
  for (const blockScript of [false, true]) {
    test(`${client} login navigation with strict CSP${blockScript ? ' and blocked module script' : ''}`, async ({ page }) => {
      const path = client === 'site' ? '/' : '/administrator/';
      await page.route('**/*', async (route) => {
        const request = route.request();
        if (blockScript && request.url().includes('/media/com_externallogin/js/login')) {
          await route.abort();
        } else if (request.isNavigationRequest() && new URL(request.url()).pathname === path) {
          const response = await route.fetch();
          await route.fulfill({
            response,
            headers: { ...response.headers(), 'content-security-policy': "script-src 'self'" },
          });
        } else {
          await route.continue();
        }
      });

      await page.goto(path);
      const module = page.locator('[data-external-login]').first();
      const selector = module.locator('[data-external-login-selector]');
      const fallback = module.locator('[data-external-login-fallback]');
      let target: string;

      await expect(page.locator('#external-login [onclick]')).toHaveCount(0);

      if (blockScript) {
        await expect(fallback).toBeVisible();
        await expect(selector).toBeHidden();
        const link = fallback.locator('a').first();
        target = await link.evaluate((element: HTMLAnchorElement) => element.href);
        const navigation = page.waitForRequest((request) => request.isNavigationRequest() && request.url() === target);
        await link.focus();
        await page.keyboard.press('Enter');
        await navigation;
      } else {
        await expect(selector).toBeVisible();
        await expect(fallback).toBeHidden();
        const select = selector.locator('select');
        const value = await select.locator('option').nth(1).getAttribute('value');
        expect(value).toBeTruthy();
        await select.selectOption(value!);
        target = new URL(value!, page.url()).href;
        const navigation = page.waitForRequest((request) => request.isNavigationRequest() && request.url() === target);
        await selector.getByRole('button').focus();
        await page.keyboard.press('Enter');
        await navigation;
      }

      // The routed URL reaches the browser unescaped: an HTML entity left in it breaks the query.
      expect(target).not.toContain('&amp;');
    });
  }
}

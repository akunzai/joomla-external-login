import { test, expect } from '../../fixtures/test-fixtures';

for (const client of ['site', 'administrator'] as const) {
  for (const blockScript of [false, true]) {
    test(`${client} login navigation with strict CSP${blockScript ? ' and blocked module script' : ''}`, async ({ page }) => {
      const path = client === 'site' ? '/' : '/administrator/';
      await page.route('**/*', async (route) => {
        const request = route.request();
        if (blockScript && request.url().includes('/js/login.js')) {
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

      if (blockScript) {
        await expect(fallback).toBeVisible();
        const link = fallback.locator('a').first();
        target = await link.evaluate((element: HTMLAnchorElement) => element.href);
        const navigation = page.waitForRequest((request) => request.isNavigationRequest() && request.url() === target);
        await link.click();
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
        await selector.getByRole('button').click();
        await navigation;
      }
    });
  }
}

import { type Page, type Locator } from '@playwright/test';

/** The stock Apereo CAS login form (compose profile apereo, https://cas.dev.localhost). */
export class ApereoLoginPage {
  readonly page: Page;
  readonly usernameInput: Locator;
  readonly passwordInput: Locator;
  readonly loginButton: Locator;

  constructor(page: Page) {
    this.page = page;
    this.usernameInput = page.locator('#username');
    this.passwordInput = page.locator('#password');
    this.loginButton = page.locator('button[name="submitBtn"]');
  }

  async waitForLoginForm() {
    await this.page.waitForURL(/^https:\/\/cas\.dev\.localhost(:\d+)?\/cas\/login/, { timeout: 30000 });
    await this.usernameInput.waitFor({ state: 'visible', timeout: 30000 });
  }

  async login(username: string, password: string) {
    await this.waitForLoginForm();
    await this.usernameInput.fill(username);
    await this.passwordInput.fill(password);
    await this.loginButton.click();
  }
}

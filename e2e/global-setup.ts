import { chromium, type FullConfig } from '@playwright/test';

async function globalSetup(config: FullConfig) {
  const baseURL = config.projects[0].use.baseURL || `https://www.dev.localhost:${process.env.DEV_HTTPS_PORT || '8443'}`;

  console.log('Waiting for Joomla to be ready...');

  const browser = await chromium.launch();
  const context = await browser.newContext({ ignoreHTTPSErrors: true });
  const page = await context.newPage();

  const maxRetries = 30;
  let retries = 0;

  while (retries < maxRetries) {
    try {
      const response = await page.goto(baseURL, { timeout: 5000 });
      if (response && response.ok()) {
        console.log('Joomla is ready!');
        break;
      }
    } catch {
      retries++;
      console.log(`Waiting for Joomla... (${retries}/${maxRetries})`);
      await page.waitForTimeout(2000);
    }
  }

  if (retries >= maxRetries) {
    throw new Error('Joomla did not become ready in time');
  }

  // Apereo CAS (a Spring Boot app) starts well after Joomla; wait for its login page too.
  if ((process.env.CAS_E2E_SERVERS ?? '').split(/[\s,]+/).includes('apereo')) {
    const casURL = `https://cas.dev.localhost:${process.env.DEV_HTTPS_PORT || '8443'}/cas/login`;
    console.log('Waiting for Apereo CAS to be ready...');
    const deadline = Date.now() + 180_000;
    for (;;) {
      const response = await page.goto(casURL, { timeout: 5000 }).catch(() => null);
      if (response?.ok()) {
        console.log('Apereo CAS is ready!');
        break;
      }
      if (Date.now() > deadline) {
        await browser.close();
        throw new Error(`Apereo CAS did not become ready in time (${casURL})`);
      }
      await page.waitForTimeout(2000);
    }
  }

  await browser.close();
}

export default globalSetup;

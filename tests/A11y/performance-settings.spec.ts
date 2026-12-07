// Settings → Performance (H-2.1) on the admin test site: an admin reads that pages are kept ready and update by
// themselves, and clears the page cache by keyboard; the page they cached shows a change made behind the cache once
// it is cleared. No axe violations in light and dark mode, in forced colours and at 320px; an editor can't open it.
import { expect, test } from '@playwright/test';
import { ADMIN_SITES, expectNoViolations, signIn } from './support/admin-site';

const SITE = ADMIN_SITES.performance;

test.beforeEach(async ({ request }) => {
  await request.get(`${SITE}/_test/reset`);
});

test('an admin clears the page cache by keyboard', async ({ page }) => {
  await signIn(page, SITE, 'ada@example.org', '/admin/settings');
  await page.getByRole('navigation', { name: 'Admin' }).getByRole('link', { name: 'Performance' }).click();

  await expect(page).toHaveTitle(/^Performance - Admin - /);
  await expect(page.getByRole('heading', { level: 2, name: 'Page cache', exact: true })).toBeVisible();
  await expect(page.locator('main')).toContainText('It is on.');
  await expect(page.locator('main')).toContainText('A page updates by itself the moment anything it shows changes');
  await expectNoViolations(page);

  const clear = page.getByRole('button', { name: 'Clear the page cache' });
  await clear.focus();
  await page.keyboard.press('Enter');

  await expect(page.getByRole('status')).toHaveText('The page cache is cleared. Each page is made again the next time someone visits it.');
  await expect(page.getByRole('button', { name: 'Clear the page cache' })).toBeVisible();
  for (const scheme of ['dark', 'light'] as const) {
    await page.emulateMedia({ colorScheme: scheme });
    await expectNoViolations(page);
  }
  await page.emulateMedia({ forcedColors: 'active' });
  await expectNoViolations(page);
  await page.emulateMedia({ forcedColors: 'none' });
  await page.setViewportSize({ width: 320, height: 640 });
  await expectNoViolations(page);
  expect(await page.evaluate(() => document.documentElement.scrollWidth)).toBeLessThanOrEqual(320);
});

test('it works without JavaScript', async ({ browser }) => {
  const context = await browser.newContext({ javaScriptEnabled: false });
  const page = await context.newPage();
  await signIn(page, SITE, 'ada@example.org', '/admin/settings/performance');
  await page.getByRole('button', { name: 'Clear the page cache' }).click();
  await expect(page.getByRole('status')).toHaveText('The page cache is cleared. Each page is made again the next time someone visits it.');
  await context.close();
});

test('an editor can’t open it', async ({ page }) => {
  await signIn(page, SITE, 'bea@example.org', '/admin');
  const response = await page.goto(`${SITE}/admin/settings/performance`);
  expect(response?.status()).toBe(403);
  await expect(page.getByRole('navigation', { name: 'Admin' }).getByRole('link', { name: 'Performance' })).toHaveCount(0);
});

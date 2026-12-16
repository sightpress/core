// The maintenance page (H-4.2): what every address of a site in maintenance mode answers while it is being updated.
// A copy of the starter site put in maintenance with a message (tests/A11y/starter/index.php, port 8035). Checks the
// status and headers crawlers and caches read, the page's structure, and that axe finds no WCAG 2.2 AA violation in
// light and dark mode, in forced colours and at 320 px, where it reflows without scrolling sideways.
import { expect, test } from '@playwright/test';
import AxeBuilder from '@axe-core/playwright';

const SITE = 'http://127.0.0.1:8035';
const WCAG_22_AA = ['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa', 'wcag22aa'];

for (const path of ['/', '/about', '/login', '/admin']) {
  test(`${path} answers 503 with the maintenance page, not kept and not indexed`, async ({ page }) => {
    const response = await page.goto(SITE + path);

    expect(response?.status()).toBe(503);
    const headers = response?.headers() ?? {};
    expect(headers['retry-after']).toBe('300');
    expect(headers['cache-control']).toBe('no-store');
    expect(headers['x-robots-tag']).toBe('noindex');
    expect(headers['set-cookie']).toBeUndefined();
    await expect(page.locator('html')).toHaveAttribute('lang', 'en-GB');
    await expect(page).toHaveTitle('Riverside Library is being updated - SightPress');
    await expect(page.getByRole('main')).toHaveCount(1);
    await expect(page.getByRole('heading', { level: 1 })).toHaveText('Riverside Library is being updated');
    await expect(page.getByRole('main')).toContainText('This website is being updated and will be back shortly.');
    await expect(page.getByRole('main')).toContainText('We expect to be back by 14:00.');
    await expect(page.getByRole('main')).toContainText('Try again in 5 minutes.');
    await expect(page.locator('meta[name="robots"]')).toHaveAttribute('content', 'noindex');
  });
}

test('the maintenance page has no WCAG 2.2 AA violations in light, dark and forced colours, or at 320 px', async ({ page }) => {
  for (const colorScheme of ['light', 'dark'] as const) {
    await page.emulateMedia({ colorScheme, forcedColors: 'none' });
    await page.goto(SITE + '/');
    expect((await new AxeBuilder({ page }).withTags(WCAG_22_AA).analyze()).violations, `${colorScheme} mode`).toEqual([]);
  }

  await page.emulateMedia({ colorScheme: 'light', forcedColors: 'active' });
  await page.goto(SITE + '/');
  expect((await new AxeBuilder({ page }).withTags(WCAG_22_AA).analyze()).violations, 'forced colours').toEqual([]);

  await page.emulateMedia({ forcedColors: 'none' });
  await page.setViewportSize({ width: 320, height: 640 });
  await page.goto(SITE + '/');
  expect((await new AxeBuilder({ page }).withTags(WCAG_22_AA).analyze()).violations, '320 px').toEqual([]);
  const overflow = await page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth);
  expect(overflow, 'no sideways scrolling at 320 px').toBeLessThanOrEqual(0);
});

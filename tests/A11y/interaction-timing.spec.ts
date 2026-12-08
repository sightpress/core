// How fast pages answer people (H-2.7, gap 9). INP needs real interactions, which a Lighthouse lab run doesn't make,
// so this spec makes them and measures what INP measures: the browser's Event Timing entries, from the input to the
// next paint, for each interaction. The slowest one must stay under 200 ms on the CI runner ("good" INP), on the
// public site (the main menu's submenu button, typing a search) and in the admin page editor (adding, moving and
// removing blocks, typing). Lighthouse's Total Blocking Time budget covers loading (lighthouse-budgets.spec.ts).
// Field INP is left to operators: no analytics script measures it (D49, D51).
import { expect, test, type Page } from '@playwright/test';
import { ADMIN_SITES, signIn } from './support/admin-site';

const PUBLIC = 'http://127.0.0.1:8036';
const ADMIN = ADMIN_SITES.timing;
const BUDGET_MS = 200;

/** Starts recording every interaction's duration (Event Timing entries with an interaction id). */
async function record(page: Page): Promise<void> {
  await page.evaluate(() => {
    const timings: Array<{ name: string; duration: number }> = [];
    (window as unknown as { timings: typeof timings }).timings = timings;
    new PerformanceObserver((list) => {
      for (const entry of list.getEntries() as Array<PerformanceEntry & { interactionId?: number }>) {
        if ((entry.interactionId ?? 0) > 0) {
          timings.push({ name: entry.name, duration: entry.duration });
        }
      }
    }).observe({ type: 'event', durationThreshold: 16, buffered: true } as PerformanceObserverInit);
  });
}

/** The slowest interaction since record(), once the browser has painted and reported it. */
async function slowest(page: Page): Promise<{ name: string; duration: number }> {
  return page.evaluate(async () => {
    await new Promise((resolve) => requestAnimationFrame(() => setTimeout(resolve, 100)));
    const timings = (window as unknown as { timings: Array<{ name: string; duration: number }> }).timings;

    return timings.reduce((worst, timing) => (timing.duration > worst.duration ? timing : worst), { name: 'none', duration: 0 });
  });
}

test.beforeAll(async ({ request }) => {
  test.setTimeout(240_000);
  await request.get(`${PUBLIC}/_test/reset`, { timeout: 240_000 });
});

test('the main menu and the search answer within 200 ms', async ({ page }) => {
  await page.setViewportSize({ width: 412, height: 823 });
  await page.goto(`${PUBLIC}/`);
  await page.waitForLoadState('load');
  await record(page);

  const submenu = page.getByRole('button', { name: 'Show the pages under Every kind of block' });
  await submenu.click();
  await expect(submenu).toHaveAttribute('aria-expanded', 'true');
  await submenu.click();
  await expect(submenu).toHaveAttribute('aria-expanded', 'false');
  await page.keyboard.press('Enter');
  await expect(submenu).toHaveAttribute('aria-expanded', 'true');

  const search = page.getByRole('searchbox').first();
  await search.click();
  await search.pressSequentially('library garden', { delay: 30 });
  await expect(search).toHaveValue('library garden');

  const worst = await slowest(page);
  expect(worst.duration, `slowest interaction: ${worst.name}`).toBeLessThan(BUDGET_MS);
});

test('the page editor answers within 200 ms', async ({ page }) => {
  await signIn(page, ADMIN, 'bea@example.org', '/admin/pages');
  await page.getByRole('link', { name: 'Volunteer with us' }).click();
  await expect(page).toHaveTitle('Edit “Volunteer with us” - Admin - Riverside Library');
  // Adding, moving and removing a block are sent to the server and come back as a new page (they work without
  // JavaScript), so their speed is the page's own (its query budget, H-2.4). What happens in the page is measured.
  await page.getByLabel('Type of block to add').selectOption({ label: 'Heading' });
  await page.getByRole('button', { name: 'Add block' }).click();
  await expect(page.getByRole('group', { name: 'Block 1 of 1: Heading' })).toBeFocused();
  await page.waitForLoadState('load');
  await record(page);

  await page.getByLabel('Heading text').pressSequentially('How to help', { delay: 30 });
  await expect(page.getByLabel('Heading text')).toHaveValue('How to help');
  const description = page.getByLabel('Description for search engines');
  await description.click();
  await description.pressSequentially('Help us run reading groups.', { delay: 30 });
  await expect(page.locator('#en-gb-description-count')).toHaveText('27 characters. Search engines show about 160.');
  await page.getByLabel('Type of block to add').selectOption({ label: 'Text' });
  await page.getByLabel('Type of block to add').focus();
  await page.keyboard.press('Tab');
  await expect(page.getByRole('button', { name: 'Add block' })).toBeFocused();

  const worst = await slowest(page);
  expect(worst.duration, `slowest interaction: ${worst.name}`).toBeLessThan(BUDGET_MS);
});

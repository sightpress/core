// The admin at scale (H-2.9) on its own copy of the admin test site, with "Events" (60 pages under it) and "A very
// long page" (200 blocks): the page list shows one level at a time with a breadcrumb and plain links to the next
// screenful; a new page and a move find their place by its title; the editor of the 200-block page has one status
// message, not one per block, announces each change once and keeps focus where it was. All by keyboard, with no axe
// violations in light, dark and forced colours, and no sideways scrolling at 320px.
import { expect, test, type Page } from '@playwright/test';
import AxeBuilder from '@axe-core/playwright';
import { ADMIN_SITES, expectNoViolations, signIn } from './support/admin-site';

const SITE = ADMIN_SITES.scale;

let ids: { events: number; long: number };

// A page of 200 blocks is a big page for axe and for the browser.
test.describe.configure({ timeout: 240_000 });
// After each button the browser loads the 200 blocks again; wait for it longer than for a small page.
const slow = expect.configure({ timeout: 60_000 });

test.beforeEach(async ({ request }) => {
  await request.get(`${SITE}/_test/reset`);
  // The first request after a reset makes the site; the second adds the long page and the events.
  await request.get(`${SITE}/login`);
  ids = await (await request.get(`${SITE}/_test/scale`)).json();
});

async function expectNoForcedColourViolations(page: Page): Promise<void> {
  await page.emulateMedia({ forcedColors: 'active' });
  const results = await new AxeBuilder({ page }).withTags(['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa', 'wcag22aa']).analyze();
  expect(results.violations, 'forced colours').toEqual([]);
  await page.emulateMedia({ forcedColors: 'none' });
}

async function expectNoSidewaysScrolling(page: Page): Promise<void> {
  await page.setViewportSize({ width: 320, height: 640 });
  expect(await page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth)).toBeLessThanOrEqual(0);
  await page.setViewportSize({ width: 1280, height: 720 });
}

test('the page list shows one level at a time, a screenful at a time, by keyboard', async ({ page }) => {
  await signIn(page, SITE, 'bea@example.org', '/admin/pages');
  await expect(page.getByRole('heading', { level: 2, name: /^Pages at the top level \(\d+\)$/ })).toBeVisible();
  await expect(page.getByRole('link', { name: 'Event 01' })).toHaveCount(0);
  await expectNoViolations(page);

  await page.getByRole('link', { name: 'Pages under “Events” (60)' }).focus();
  await page.keyboard.press('Enter');
  await expect(page).toHaveURL(`${SITE}/admin/pages?under=${ids.events}`);
  await expect(page.getByRole('heading', { level: 2, name: 'Pages under “Events” (60)' })).toBeVisible();
  const where = page.getByRole('navigation', { name: 'Where you are in the site' });
  await expect(where.getByRole('link')).toHaveText(['Top level', 'Events']);
  await expect(where.getByRole('link', { name: 'Events' })).toHaveAttribute('aria-current', 'page');
  await expect(page.getByText('Showing 1 to 50 of 60.')).toBeVisible();
  await expect(page.getByRole('link', { name: 'Event 50' })).toBeVisible();
  await expect(page.getByRole('link', { name: 'Event 51' })).toHaveCount(0);
  await expectNoViolations(page);
  await expectNoForcedColourViolations(page);
  await expectNoSidewaysScrolling(page);

  await page.getByRole('navigation', { name: 'Pages of the list' }).getByRole('link', { name: 'Next page' }).focus();
  await page.keyboard.press('Enter');
  await expect(page.getByText('Showing 51 to 60 of 60.')).toBeVisible();
  await expect(page.getByRole('link', { name: 'Event 60' })).toBeVisible();
  await expect(page.getByRole('navigation', { name: 'Pages of the list' }).getByRole('link', { name: 'Page 2' })).toHaveAttribute('aria-current', 'page');
  await expectNoViolations(page);

  // Filters give a flat list that says where each page is, a screenful at a time too.
  await page.getByLabel('Title contains (optional)').fill('Event');
  await page.getByLabel('Sort the pages found by').selectOption('changed');
  await page.getByLabel('Title contains (optional)').press('Enter');
  await expect(page.getByRole('heading', { level: 2, name: '61 pages match' })).toBeVisible();
  await expect(page.getByText('Showing 1 to 50 of 61.')).toBeVisible();
  await expect(page.getByText('Under: Events').first()).toBeVisible();
  await expectNoViolations(page);

  // Back up the breadcrumb, then start a page under Events: it is chosen already.
  await page.goto(`${SITE}/admin/pages?under=${ids.events}`);
  await page.getByRole('link', { name: 'Start a new page under “Events”' }).focus();
  await page.keyboard.press('Enter');
  await expect(page.getByLabel('Put it under')).toHaveValue(`page-${ids.events}`);
  await page.getByLabel('Title', { exact: true }).fill('Book fair');
  await page.getByRole('button', { name: 'Start the page' }).press('Enter');
  await expect(page.getByRole('status')).toHaveText('“Book fair” has been started as a draft. Add its content, then save it.');
  await expect(page.getByText('Address: /events/book-fair')).toBeVisible();
});

test('a new page finds the page it goes under by its title', async ({ page }) => {
  await signIn(page, SITE, 'bea@example.org', '/admin/pages/new');
  const under = page.getByLabel('Put it under');
  await expect(under.locator('option', { hasText: 'Event 42' })).toHaveCount(0);
  await expectNoViolations(page);

  await page.getByRole('searchbox', { name: 'Title contains' }).fill('Event 4');
  await page.getByRole('searchbox', { name: 'Title contains' }).press('Enter');
  await expect(page.getByRole('searchbox', { name: 'Title contains' })).toHaveValue('Event 4');
  await expect(under).toHaveAccessibleDescription(/The pages with “Event 4” in their title, up to 20\./);
  await under.selectOption({ label: 'Event 42 (/events/event-42)' });
  await page.getByLabel('Title', { exact: true }).fill('Stalls');
  await page.getByRole('button', { name: 'Start the page' }).press('Enter');
  await expect(page.getByText('Address: /events/event-42/stalls')).toBeVisible();
  await expectNoViolations(page);
});

test('the editor of a page with 200 blocks keeps focus, announces each change once and moves the page by keyboard', async ({ page }) => {
  await signIn(page, SITE, 'bea@example.org', '/admin/pages');
  const started = Date.now();
  await page.goto(`${SITE}/admin/pages/${ids.long}`);
  expect(Date.now() - started, 'the editor of 200 blocks opens in reasonable time').toBeLessThan(15_000);
  await slow(page).toHaveTitle('Edit “A very long page” - Admin - Riverside Library');
  await slow(page.getByRole('group', { name: /^Block \d+ of 200: / })).toHaveCount(200);
  // One status message for the whole page, the description's count and what "Insert detail" did: nothing per block
  // that could flood a screen reader.
  const live = page.locator('[aria-live], [role="status"], [role="alert"], [role="log"]');
  await slow(live).toHaveCount(3);
  await expectNoViolations(page);
  await expectNoForcedColourViolations(page);

  const status = page.getByRole('status');
  await page.getByRole('button', { name: 'Move up: block 150, Text' }).focus();
  await page.keyboard.press('Enter');
  await slow(status).toHaveText('Moved block 150 (Text) up. It is now block 149 of 200. Save the page to keep this change.');
  await slow(page.getByRole('button', { name: 'Move up: block 149, Text' })).toBeFocused();
  await slow(live).toHaveCount(3);

  await page.getByRole('button', { name: 'Remove: block 200, Text' }).focus();
  await page.keyboard.press('Enter');
  await slow(status).toHaveText('Removed block 200 (Text). Save the page to keep this change.');
  await slow(page.locator('#en-gb-blocks')).toBeFocused();
  await slow(page.getByRole('group', { name: /^Block \d+ of 199: / })).toHaveCount(199);

  await page.getByRole('button', { name: 'Save page' }).first().focus();
  await page.keyboard.press('Enter');
  await slow(status).toHaveText('Saved “A very long page”.');
  await slow(page.getByRole('group', { name: 'Block 149 of 199: Text' })).toBeVisible();

  // Find where to move it by title, then move it there.
  const find = page.getByRole('search', { name: 'Find where to move it' });
  await find.getByRole('searchbox', { name: 'Title contains' }).fill('Event 03');
  await find.getByRole('searchbox', { name: 'Title contains' }).press('Enter');
  await slow(page).toHaveURL(/move_q=Event\+03#move-parent$/);
  const to = page.getByLabel('Move to');
  await slow(to).toBeFocused();
  await slow(to).toHaveAccessibleDescription(/The pages with “Event 03” in their title, up to 20\./);
  await to.selectOption({ label: 'Under “Event 03” (/events/event-03)' });
  await page.getByRole('button', { name: 'Move the page' }).press('Enter');
  await slow(status).toHaveText('Moved the page. Its address is now /events/event-03/a-very-long-page; links to its old address still lead to it.');
  await expectNoViolations(page);
});

test('the screens of a large site reflow at 320px', async ({ page }) => {
  await signIn(page, SITE, 'bea@example.org', '/admin/pages');
  for (const path of [`/admin/pages?under=${ids.events}`, '/admin/pages?q=Event&page=2', '/admin/pages/new?parent_q=Event', `/admin/pages/${ids.long}?move_q=Event`]) {
    await page.goto(`${SITE}${path}`);
    await expectNoSidewaysScrolling(page);
  }
  await page.setViewportSize({ width: 320, height: 640 });
  await expectNoViolations(page);
});

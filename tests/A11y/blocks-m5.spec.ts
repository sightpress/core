// The M5 blocks (BL-3, BL-4, BL-5, BL-6, BL-7). On the demo site (the `blocks5` copy): quotes, lists, callouts, accordions, questions
// and answers, dividers, spaces and tables have no axe violations in light, dark, forced-colors and more-contrast mode, reflow
// at 320 px, and open by keyboard, also without JavaScript. In the page editor (the `blocktypes` copy of the admin
// site): every new type is added and moved by keyboard, with each change announced and no violations.
import { expect, test, type Page } from '@playwright/test';
import AxeBuilder from '@axe-core/playwright';
import { ADMIN_SITES, PASSWORD, expectNoViolations, signIn } from './support/admin-site';

const SITE = 'http://127.0.0.1:8049';
const EDITOR = ADMIN_SITES.blocktypes;
const WCAG_22_AA = ['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa', 'wcag22aa'];
/** The label of each type in the editor, and how many items a new block of it starts with. */
const TYPES = ['Quote', 'List', 'Callout', 'Accordion', 'Questions and answers', 'Divider', 'Space', 'Hero', 'Buttons in a row', 'Contact details', 'Links to social networks', 'Code', 'Table'];

test.describe.configure({ mode: 'serial' });

async function expectNoViolationsInAnyMode(page: Page): Promise<void> {
  for (const media of [{ colorScheme: 'light' }, { colorScheme: 'dark' }, { forcedColors: 'active' }, { contrast: 'more' }] as const) {
    await page.emulateMedia({ colorScheme: null, forcedColors: null, contrast: null, ...media });
    const results = await new AxeBuilder({ page }).withTags(WCAG_22_AA).analyze();
    expect(results.violations, JSON.stringify(media)).toEqual([]);
  }
  await page.emulateMedia({ colorScheme: null, forcedColors: null, contrast: null });
}

test.beforeAll(async ({ request }) => {
  test.setTimeout(180_000);
  expect((await request.get(`${SITE}/every-block`, { timeout: 170_000 })).status()).toBe(200);
});

test('the new blocks have no violations in any mode and reflow at 320 px', async ({ page }) => {
  test.setTimeout(120_000);
  await page.goto(`${SITE}/every-block`);
  for (const details of await page.locator('details.block-accordion__item').all()) {
    await details.locator('summary').click();
    await expect(details).toHaveAttribute('open', '');
  }
  await expectNoViolationsInAnyMode(page);

  await page.setViewportSize({ width: 320, height: 640 });
  expect(await page.evaluate(() => document.documentElement.scrollWidth)).toBeLessThanOrEqual(320);
  await expectNoViolations(page);
});

test('callouts, lists and quotes say in words what they are', async ({ page }) => {
  await page.goto(`${SITE}/every-block`);

  const notes = page.getByRole('note');
  await expect(notes).toHaveCount(4);
  for (const [index, word] of ['Info:', 'Tip:', 'Warning: The lift is closed', 'Success:'].entries()) {
    await expect(notes.nth(index).locator('strong').first()).toHaveText(word);
    await expect(notes.nth(index).locator('svg')).toHaveAttribute('aria-hidden', 'true');
  }
  await expect(page.locator('ol.block-list')).toHaveAttribute('start', '3');
  await expect(page.locator('ul.block-list--checklist').getByRole('listitem')).toHaveText(['Done: Open the site', 'To do: Write the first page']);
  await expect(page.locator('figure.block-quote figcaption')).toHaveText('Amina Yusuf, Reader The visitors’ book');
  await expect(page.getByRole('separator')).toHaveCount(1);
});

test('questions open by keyboard without JavaScript, and search engines get them as one FAQPage', async ({ browser, request }) => {
  const context = await browser.newContext({ javaScriptEnabled: false });
  const page = await context.newPage();
  await page.goto(`${SITE}/every-block`);
  const answer = page.getByText('there is a water bowl by the door');
  await expect(answer).toBeHidden();
  await page.locator('.block-faq summary').focus();
  await page.keyboard.press('Enter');
  await expect(answer).toBeVisible();
  await page.keyboard.press('Space');
  await expect(answer).toBeHidden();
  await context.close();

  const html = await (await request.get(`${SITE}/every-block`)).text();
  const nodes = [...html.matchAll(/<script type="application\/ld\+json"[^>]*>([\s\S]*?)<\/script>/g)].flatMap((match) => JSON.parse(match[1])['@graph'] ?? []);
  const faq = nodes.filter((node: { '@type': string }) => node['@type'] === 'FAQPage');
  expect(faq).toHaveLength(1);
  expect(faq[0].mainEntity).toEqual([{ '@type': 'Question', name: 'Can I bring my guide dog?', acceptedAnswer: { '@type': 'Answer', text: 'Yes, and there is a water bowl by the door.' } }]);
  const markdown = await (await request.get(`${SITE}/every-block.md`)).text();
  expect(markdown).toContain('**Can I bring my guide dog?**\n\nYes, and there is a water bowl by the door.');
});

test('code tabs work by keyboard, the choice is kept, and the copy button says what happened', async ({ browser }) => {
  const context = await browser.newContext({ permissions: ['clipboard-read', 'clipboard-write'] });
  const page = await context.newPage();
  await page.goto(`${SITE}/every-block`);
  await page.waitForLoadState('load');
  const first = page.getByRole('tablist', { name: 'Versions of this code' }).first();
  const tab = (name: string) => first.getByRole('tab', { name, exact: true });
  await expect(tab('JavaScript')).toHaveAttribute('aria-selected', 'true');
  await expect(page.getByRole('tabpanel', { name: 'JavaScript' })).toBeVisible();
  await expect(page.getByText('file_get_contents')).toBeHidden();
  await expect(page.locator('.block-code script:not([src])')).toHaveCount(0);

  await tab('JavaScript').focus();
  await page.keyboard.press('End');
  await expect(tab('cURL')).toBeFocused();
  await page.keyboard.press('ArrowRight');
  await expect(tab('JavaScript')).toBeFocused();
  await page.keyboard.press('ArrowRight');
  await expect(tab('PHP')).toBeFocused();
  await expect(tab('PHP')).toHaveAttribute('aria-selected', 'true');
  await expect(page.locator('.block-code').nth(1).getByRole('tab', { name: 'PHP' })).toHaveAttribute('aria-selected', 'true');

  // Tab goes to the code (which scrolls), then to the copy button, and is never trapped.
  await page.keyboard.press('Tab');
  await expect(page.getByRole('region', { name: 'PHP code: Ask the site for a page as text.' })).toBeFocused();
  await page.keyboard.press('Tab');
  const copy = page.locator('.block-code').first().getByRole('button', { name: 'Copy PHP code' });
  await expect(copy).toBeFocused();
  await page.keyboard.press('Enter');
  await expect(page.locator('.block-code').first().getByRole('status').filter({ visible: true })).toHaveText('Copied');
  expect(await page.evaluate(() => navigator.clipboard.readText())).toBe("<?php\n\necho file_get_contents('https://example.org/every-block.md');");

  // Another page, later: the choice is kept in the browser only.
  await page.reload();
  await expect(tab('PHP')).toHaveAttribute('aria-selected', 'true');
  expect(await context.cookies()).toEqual([]);
  expect(await page.evaluate(() => Object.keys(localStorage))).toEqual(['sightpress_code_language']);

  await tab('JavaScript').click();
  await page.locator('.block-code').first().getByRole('button', { name: 'Copy JavaScript code' }).click();
  await expect(page.locator('.block-code').first().getByRole('status').filter({ visible: true })).toHaveText('Copied');
  expect(await page.evaluate(() => navigator.clipboard.readText())).toBe("const page = await fetch('/every-block.md');\nconsole.log(await page.text()); // <style> is only text here");
  await page.locator('.block-code').nth(1).getByRole('tab', { name: 'Terminal' }).click();
  await page.locator('.block-code').nth(1).getByRole('button', { name: 'Copy Terminal code' }).click();
  await expect(page.locator('.block-code').nth(1).getByRole('status').filter({ visible: true })).toHaveText('Copied');
  expect(await page.evaluate(() => navigator.clipboard.readText())).toBe('bin/sightpress site:list\nbin/sightpress schedule:run');
  await context.close();
});

test('without JavaScript every version of the code is on the page after its name', async ({ browser }) => {
  const context = await browser.newContext({ javaScriptEnabled: false });
  const page = await context.newPage();
  await page.goto(`${SITE}/every-block`);
  const code = page.locator('.block-code').first();
  await expect(code.locator('.block-code__label')).toHaveText(['JavaScript', 'PHP', 'cURL']);
  for (const version of await code.locator('.block-code__variant').all()) {
    await expect(version).toBeVisible();
  }
  await expect(code.getByRole('button')).toHaveCount(0);
  await context.close();
});

test('tables are real tables in a region named by their caption, which scrolls instead of the page', async ({ page, request }) => {
  await page.goto(`${SITE}/every-block`);
  const hours = page.getByRole('table', { name: 'Opening hours' });
  await expect(page.getByRole('region', { name: 'Opening hours' })).toContainText('Monday to Friday');
  await expect(hours.getByRole('columnheader')).toHaveText(['Day', 'Opens', 'Closes']);
  await expect(hours.getByRole('rowheader')).toHaveText(['Monday to Friday', 'Saturday', 'Sunday']);
  expect(await hours.locator('td, th').first().evaluate((cell) => getComputedStyle(cell).display)).toBe('table-cell');

  // Two tables and a table in a column: every caption has its own id, and names its region.
  const ids = await page.locator('.block-table caption').evaluateAll((captions) => captions.map((caption) => caption.id));
  expect(ids).toHaveLength(3);
  expect(new Set(ids).size).toBe(3);
  for (const id of ids) {
    await expect(page.locator(`.block-table[aria-labelledby="${id}"]`)).toHaveCount(1);
  }

  // At 320 px (400 % zoom) the wide table scrolls inside its region, which the keyboard reaches; the page doesn't.
  await page.setViewportSize({ width: 320, height: 640 });
  const rooms = page.getByRole('region', { name: 'Rooms and what is in them' });
  expect(await page.evaluate(() => document.documentElement.scrollWidth)).toBeLessThanOrEqual(320);
  expect(await rooms.evaluate((region) => region.scrollWidth > region.clientWidth)).toBe(true);
  await page.getByRole('link', { name: 'Book the reading room' }).focus();
  await page.keyboard.press('Shift+Tab');
  await expect(rooms).toBeFocused();
  await page.keyboard.press('ArrowRight');
  await expect.poll(() => rooms.evaluate((region) => Math.abs(region.scrollLeft))).toBeGreaterThan(0);
  await expectNoViolations(page);

  // Alignment is logical: in a right-to-left page, the end of a line is on the left.
  await page.setViewportSize({ width: 1280, height: 800 });
  const sides = () => hours.getByRole('cell', { name: '18:00' }).evaluate((cell) => {
    const range = document.createRange();
    range.selectNodeContents(cell);
    const text = range.getBoundingClientRect();
    const box = cell.getBoundingClientRect();
    return { left: text.left - box.left, right: box.right - text.right };
  });
  const ltr = await sides();
  expect(ltr.right).toBeLessThan(ltr.left);
  await page.evaluate(() => document.documentElement.setAttribute('dir', 'rtl'));
  const rtl = await sides();
  expect(rtl.left).toBeLessThan(rtl.right);

  const markdown = await (await request.get(`${SITE}/every-block.md`)).text();
  expect(markdown).toContain('Opening hours\n\n| Day | Opens | Closes |\n| --- | ---: | ---: |\n| Monday to Friday | 10:00 | 18:00 |');
  expect(markdown).toContain('| Sunday | **Closed** |  |');
});

/** Adds a table to "Volunteer with us" in the editor and returns the page, with the grid's 2 × 2 cells empty. */
async function newTable(page: Page, request: import('@playwright/test').APIRequestContext): Promise<void> {
  await request.get(`${EDITOR}/_test/reset`);
  await signIn(page, EDITOR, 'bea@example.org', '/admin/pages');
  await page.getByRole('link', { name: 'Volunteer with us' }).click();
  await page.getByLabel('Type of block to add', { exact: true }).selectOption({ label: 'Table' });
  await page.getByRole('button', { name: 'Add block' }).last().focus();
  await page.keyboard.press('Enter');
  await page.waitForLoadState('load');
  await expect(page.getByRole('textbox', { name: /^Row \d+, / })).toHaveCount(4);
}

test('a table is built by keyboard in the editor: rows and columns are added, moved and removed, and every change is said', async ({ page, request }) => {
  test.setTimeout(180_000);
  await newTable(page, request);
  const status = page.getByRole('status');
  await expect(page.getByRole('table', { name: /Cells \(2 columns and 2 rows\)/ })).toBeVisible();
  await page.getByRole('textbox', { name: 'Table caption' }).fill('Opening hours');
  await page.getByRole('textbox', { name: 'Heading of column 1' }).fill('Day');
  await page.getByRole('textbox', { name: 'Heading of column 2' }).fill('Opens');
  await page.getByRole('textbox', { name: 'Row 1, column 1' }).fill('Monday');
  await page.getByRole('textbox', { name: 'Row 1, column 2' }).fill('09:00');

  await page.getByRole('button', { name: 'Add a row' }).focus();
  await page.keyboard.press('Enter');
  await expect(status).toHaveText('Added row 3 of 3. Save the page to keep this change.');
  // The labels follow the headings once the form has been sent.
  await expect(page.getByRole('textbox', { name: 'Row 3, Day' })).toBeFocused();
  await page.keyboard.type('Sunday');

  await page.getByRole('button', { name: 'Move up: row 3' }).focus();
  await page.keyboard.press('Enter');
  await expect(status).toHaveText('Moved row 3 up. It is now row 2 of 3. Save the page to keep this change.');
  await expect(page.getByRole('button', { name: 'Move up: row 2' })).toBeFocused();
  await expect(page.getByRole('textbox', { name: 'Row 2, Day' })).toHaveValue('Sunday');

  await page.getByRole('button', { name: 'Add a column' }).focus();
  await page.keyboard.press('Enter');
  await expect(status).toHaveText('Added column 3 of 3. Save the page to keep this change.');
  await expect(page.getByRole('group', { name: 'Column 3 of 3' })).toBeFocused();
  await page.getByRole('button', { name: 'Move right: column Day' }).focus();
  await page.keyboard.press('Enter');
  await expect(status).toHaveText('Moved column Day right. It is now column 2 of 3. Save the page to keep this change.');
  await expect(page.getByRole('button', { name: 'Move right: column Day' })).toBeFocused();
  await expect(page.getByRole('textbox', { name: 'Row 1, Day' })).toHaveValue('Monday');

  // Removing text asks first; keeping it goes back to the button.
  await page.getByRole('button', { name: 'Remove: row 1' }).focus();
  await page.keyboard.press('Enter');
  const question = page.getByRole('group', { name: 'There is text in row 1: “09:00, Monday”. Remove it?' });
  await expect(question).toBeFocused();
  await expectNoViolations(page);
  await question.getByRole('button', { name: 'Keep row 1' }).click();
  await expect(status).toHaveText('Kept row 1. Save the page to keep this change.');
  await expect(page.getByRole('button', { name: 'Remove: row 1' })).toBeFocused();
  await page.keyboard.press('Enter');
  await page.getByRole('button', { name: 'Remove row 1' }).click();
  await expect(status).toHaveText('Removed row 1. The table has 2 rows now. Save the page to keep this change.');
  await page.getByRole('button', { name: 'Remove: column 3' }).click();
  await expect(status).toHaveText('Removed column 3. The table has 2 columns now. Save the page to keep this change.');

  await expectNoViolationsInAnyMode(page);
  await page.setViewportSize({ width: 320, height: 640 });
  expect(await page.evaluate(() => document.documentElement.scrollWidth)).toBeLessThanOrEqual(320);
  await expectNoViolations(page);
  await page.setViewportSize({ width: 1280, height: 800 });

  await page.getByRole('button', { name: 'Save page' }).first().click();
  await page.waitForLoadState('load');
  await expect(page.getByRole('textbox', { name: 'Row 1, Day' })).toHaveValue('Sunday');
  await expect(page.getByRole('table', { name: /Cells \(2 columns and 2 rows\)/ })).toBeVisible();
});

test('without JavaScript the table buttons work the same, and nothing is kept until the page is saved', async ({ browser, request }) => {
  test.setTimeout(120_000);
  const context = await browser.newContext({ javaScriptEnabled: false });
  const page = await context.newPage();
  await newTable(page, request);
  const status = page.getByRole('status');
  await page.getByRole('textbox', { name: 'Heading of column 1' }).fill('Day');
  await page.getByRole('textbox', { name: 'Row 2, column 1' }).fill('Friday');
  await page.getByRole('button', { name: 'Move up: row 2' }).click();
  await expect(status).toHaveText('Moved row 2 up. It is now row 1 of 2. Save the page to keep this change.');
  await expect(page.getByRole('textbox', { name: 'Row 1, Day' })).toHaveValue('Friday');
  await page.getByRole('button', { name: 'Move left: column 2' }).click();
  await expect(page.getByRole('textbox', { name: 'Row 1, Day' })).toHaveValue('Friday');
  await expect(page.getByRole('textbox', { name: 'Heading of column 2' })).toHaveValue('Day');
  await page.getByRole('button', { name: 'Remove: column Day' }).click();
  await page.getByRole('button', { name: 'Remove column Day' }).click();
  await expect(status).toHaveText('Removed column Day. The table has 1 column now. Save the page to keep this change.');
  await expect(page.getByRole('textbox', { name: /^Row \d+, / })).toHaveCount(2);
  await context.close();
});

test('code in the editor keeps its spaces, and Tab leaves the field', async ({ page, request }) => {
  await request.get(`${EDITOR}/_test/reset`);
  await signIn(page, EDITOR, 'bea@example.org', '/admin/pages');
  await page.getByRole('link', { name: 'Volunteer with us' }).click();
  await page.getByLabel('Type of block to add', { exact: true }).selectOption({ label: 'Code' });
  await page.getByRole('button', { name: 'Add block' }).last().click();
  const field = page.getByRole('textbox', { name: 'Code', exact: true });
  await page.getByLabel('Programming language').selectOption({ label: 'PHP' });
  await field.fill('\n\t$a = 1;  \n');
  await field.focus();
  await page.keyboard.press('Tab');
  await expect(field).not.toBeFocused();
  await page.getByRole('button', { name: 'Save', exact: false }).first().click();
  await page.waitForLoadState('load');
  await expect(page.getByRole('textbox', { name: 'Code', exact: true })).toHaveValue('\n\t$a = 1;  \n');
  expect(await field.evaluate((el) => getComputedStyle(el).fontFamily)).toMatch(/monospace/);
  await expectNoViolations(page);
});

test('a detail is inserted by keyboard, its value is shown, and the page fills it in', async ({ page, request }) => {
  test.setTimeout(120_000);
  await request.get(`${EDITOR}/_test/reset`);
  await signIn(page, EDITOR, 'bea@example.org', '/admin/pages');
  await page.getByRole('link', { name: 'Volunteer with us' }).click();
  await page.getByLabel('Type of block to add', { exact: true }).selectOption({ label: 'Heading' });
  await page.getByRole('button', { name: 'Add block' }).last().click();
  await page.waitForLoadState('load');
  const field = page.getByRole('textbox', { name: 'Heading text' });
  await field.fill('Help  today');
  await field.evaluate((el: HTMLInputElement) => el.setSelectionRange(5, 5));
  await field.focus();
  await page.keyboard.press('Tab');
  const button = page.getByRole('button', { name: /^Insert detail ?: Heading text/ });
  await expect(button).toBeFocused();
  await expect(button).toHaveAttribute('aria-expanded', 'false');
  await page.keyboard.press('ArrowDown');
  const menu = page.getByRole('menu', { name: /^Insert detail ?: Heading text/ });
  await expect(button).toHaveAttribute('aria-expanded', 'true');
  await expect(menu.getByRole('menuitem').first()).toBeFocused();
  await expectNoViolations(page);
  await page.keyboard.press('End');
  await expect(menu.getByRole('menuitem', { name: 'Name of the reader', exact: true })).toBeFocused();
  await page.keyboard.press('Escape');
  await expect(button).toBeFocused();
  await expect(menu).toHaveCount(0);
  await page.keyboard.press('Enter');
  await page.keyboard.press('ArrowDown');
  await page.keyboard.press('Home');
  await expect(menu.getByRole('menuitem', { name: 'Name of the site: Riverside Library' })).toBeFocused();
  await page.keyboard.press('Enter');
  await expect(field).toBeFocused();
  await expect(field).toHaveValue('Help {{ site.name }} today');
  await expect(page.getByText('Inserted: Name of the site')).toBeAttached();
  await expect(page.getByRole('listitem').filter({ hasText: /^Name of the site: Riverside Library$/ })).toBeVisible();
  await page.keyboard.type('!');
  await expect(field).toHaveValue('Help {{ site.name }}! today');
  await page.setViewportSize({ width: 320, height: 640 });
  await button.click();
  expect(await page.evaluate(() => document.documentElement.scrollWidth)).toBeLessThanOrEqual(320);
  await expectNoViolations(page);
  await page.keyboard.press('Escape');
  await page.setViewportSize({ width: 1280, height: 800 });

  // An unknown name is refused, with the reason; texts for search engines offer nothing personal.
  await page.getByRole('textbox', { name: 'Heading text' }).fill('{{ site.fax }}');
  await page.getByRole('button', { name: 'Save page' }).first().click();
  await expect(page.locator('.field-error').filter({ hasText: '{{ site.fax }} isn’t a known detail.' }).first()).toBeVisible();
  await page.getByRole('button', { name: /^Insert detail ?: Title in search results/ }).click();
  await expect(page.getByRole('menuitem', { name: /reader/ })).toHaveCount(0);
  await page.keyboard.press('Escape');
  await page.getByRole('textbox', { name: 'Heading text' }).fill('Help {{ site.name }}');
  await page.getByRole('button', { name: 'Save page' }).first().click();
  await page.waitForLoadState('load');
  await expect(page.getByRole('textbox', { name: 'Heading text' })).toHaveValue('Help {{ site.name }}');
});

test('contact details and social links follow the site settings, in every colour mode', async ({ page }) => {
  test.setTimeout(120_000);
  await page.goto(`${SITE}/login?return=/admin/settings`);
  await page.getByLabel('Email address').fill('ada@example.org');
  await page.getByLabel('Password', { exact: true }).fill(PASSWORD);
  await page.getByRole('button', { name: 'Sign in' }).click();
  await page.getByLabel('Contact phone number').fill('+44 20 7946 0018');
  await page.getByLabel('Contact email address').fill('hello@example.org');
  await page.getByLabel('Postal address').fill('12 Example Street\nLondon');
  await page.getByLabel('Profiles on other sites').fill('https://www.facebook.com/library\nhttps://www.snapchat.com/add/library\nhttps://social.example.org/@library');
  await page.getByRole('button', { name: 'Save settings' }).click();
  await expect(page.getByRole('status')).toHaveText('The settings have been saved.');

  await page.goto(`${SITE}/every-block`);
  const address = page.locator('.block-contact-details address');
  await expect(address.getByRole('link', { name: '+44 20 7946 0018' })).toHaveAttribute('href', 'tel:+442079460018');
  await expect(address.getByRole('link', { name: 'hello@example.org' })).toHaveAttribute('href', 'mailto:hello@example.org');
  const lists = page.locator('ul.block-social-links');
  await expect(lists).toHaveCount(2);
  for (const list of await lists.all()) {
    await expect(list.getByRole('link')).toHaveText(['Facebook', 'Snapchat', 'social.example.org']);
    await expect(list.locator('a > svg:not([aria-hidden="true"])')).toHaveCount(0);
  }
  // Snapchat's yellow can't be seen on white, so its icon takes the text colour there, and keeps it on a dark page.
  const snapchat = lists.first().getByRole('link', { name: 'Snapchat' });
  const colours = () => snapchat.evaluate((link) => [getComputedStyle(link.querySelector('svg')!).color, getComputedStyle(link).color]);
  await page.emulateMedia({ colorScheme: 'light' });
  const [icon, text] = await colours();
  expect(icon).toBe(text);
  await page.emulateMedia({ colorScheme: 'dark' });
  expect((await colours())[0]).toBe('rgb(255, 252, 0)');
  await expectNoViolationsInAnyMode(page);

  await page.goto(`${SITE}/admin/settings`);
  await page.getByLabel('Contact phone number').fill('+44 20 7946 0999');
  await page.getByRole('button', { name: 'Save settings' }).click();
  await page.goto(`${SITE}/every-block`);
  await expect(address.getByRole('link', { name: '+44 20 7946 0999' })).toBeVisible();
});

test('every page has one level 1 heading, and text on a picture has 4.5:1 in every colour mode', async ({ page }) => {
  for (const path of ['/every-block', '/landing-page']) {
    await page.goto(`${SITE}${path}`);
    await expect(page.getByRole('heading', { level: 1 })).toHaveCount(1);
  }
  await expect(page.getByRole('heading', { level: 1 })).toHaveText('A hero that is the page’s title');
  await expectNoViolationsInAnyMode(page);

  await page.goto(`${SITE}/every-block`);
  for (const media of [{ colorScheme: 'light' }, { colorScheme: 'dark' }, { colorScheme: 'light', contrast: 'more' }, { colorScheme: 'dark', contrast: 'more' }] as const) {
    await page.emulateMedia({ contrast: null, ...media });
    const worst = await page.locator('.block-hero--image-background').evaluate((hero) => {
      const rgb = (value: string) => (value.match(/[\d.]+/g) ?? []).slice(0, 3).map(Number);
      const luminance = (c: number[]) => c.map((v) => v / 255).map((v) => (v <= 0.04045 ? v / 12.92 : ((v + 0.055) / 1.055) ** 2.4)).reduce((sum, v, i) => sum + v * [0.2126, 0.7152, 0.0722][i], 0);
      const scrim = getComputedStyle(hero.querySelector('.block-hero__scrim')!);
      const below = [0, 255].map((picture) => rgb(scrim.backgroundColor).map((v) => v * Number(scrim.opacity) + picture * (1 - Number(scrim.opacity))));
      return Math.min(...['.block-hero__heading', '.block-hero__lead'].flatMap((selector) => below.map((background) => {
        const [a, b] = [luminance(rgb(getComputedStyle(hero.querySelector(selector)!).color)), luminance(background)];
        return (Math.max(a, b) + 0.05) / (Math.min(a, b) + 0.05);
      })));
    });
    expect(worst, JSON.stringify(media)).toBeGreaterThanOrEqual(4.5);
  }
  const picture = page.locator('.block-hero--image-background img');
  await expect(picture).toHaveAttribute('alt', '');
  // Far down the page with every kind of block, so it waits until the reader scrolls near it (ADR-0099).
  await expect(picture).toHaveAttribute('loading', 'lazy');
});

test('every new type is added and moved by keyboard in the editor, with each change announced', async ({ page, request }) => {
  test.setTimeout(240_000);
  await request.get(`${EDITOR}/_test/reset`);
  await signIn(page, EDITOR, 'bea@example.org', '/admin/pages');
  await page.getByRole('link', { name: 'Volunteer with us' }).click();
  const status = page.getByRole('status');
  for (const [index, type] of TYPES.entries()) {
    const number = index + 1;
    await page.getByLabel('Type of block to add', { exact: true }).selectOption({ label: type });
    await page.getByRole('button', { name: 'Add block' }).last().focus();
    await page.keyboard.press('Enter');
    await expect(status).toHaveText(`Added a ${type} block. It is block ${number} of ${number}. Save the page to keep this change.`);
    await expect(page.getByRole('group', { name: `Block ${number} of ${number}: ${type}` })).toBeFocused();
  }
  await expectNoViolations(page);
  for (const [index, type] of TYPES.entries()) {
    // The last type added is always at the end: move it up past the one before, and back down.
    if (index === 0) {
      continue;
    }
    await page.getByRole('button', { name: `Move up: block ${index + 1}, ${type}`, exact: true }).focus();
    await page.keyboard.press('Enter');
    await expect(status).toHaveText(`Moved block ${index + 1} (${type}) up. It is now block ${index} of ${TYPES.length}. Save the page to keep this change.`);
    await page.getByRole('button', { name: `Move down: block ${index}, ${type}`, exact: true }).focus();
    await page.keyboard.press('Enter');
    await expect(status).toContainText(`It is now block ${index + 1} of ${TYPES.length}.`);
  }
  await page.setViewportSize({ width: 320, height: 640 });
  expect(await page.evaluate(() => document.documentElement.scrollWidth)).toBeLessThanOrEqual(320);
  await expectNoViolations(page);
});

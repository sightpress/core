// The 0.7 journeys (Q-2), from start to finish on the `sevenjourney` copy of the demo site (tests/A11y/demo): in British
// English and Spanish, set up like the 0.6 journeys' copy, with a second theme installed and the page cache keeping
// pages as long as it may (12.5 hours). Each journey goes on from where the one before stopped.
// - Bea publishes a page: its address, kept as "not found", shows it at once. Signed in, she never gets a kept page.
// - Ada changes the site name, a menu, the theme, and turns site search off and on: every kept page follows at once.
// - Ada clears the page cache from Settings → Performance.
// - A visitor sends the contact form from a page kept since the very start of its life, hours later.
// - Cleo changes her password: her other sign-in ends.
// - Bea writes a page with a table in Markdown, puts the table first in HTML, corrects a word in text only (warned and
//   asked first), restores the earlier version; replaces the page with a document without notation (asked first);
//   and Ada turns the HTML editor off while Bea writes: nothing is lost.
// With SIGHTPRESS_MULTI_URL set to the skeleton's two web servers (docker-compose.multi.yml, see the PR), a page
// published through one is shown at once by both; the skeleton's tests/multi-server.sh checks sign-ins and sign-in
// limits across them, with the stores in the database and in Redis.
import { expect, test, type Browser, type Page } from '@playwright/test';
import { expectNoViolations } from './support/admin-site';

const SITE = 'http://127.0.0.1:8041';
const MULTI = process.env.SIGHTPRESS_MULTI_URL;
const PASSWORD = 'Correct horse battery staple 7!';
const NEW_PASSWORD = 'A brand new passphrase 8!';
// Pages a visitor reads, kept in the cache before each change.
const PAGES = ['/every-block', '/contact', '/es/every-block'];

test.describe.configure({ mode: 'serial' });

async function signIn(page: Page, email: string, password: string = PASSWORD, site: string = SITE): Promise<void> {
  await page.goto(`${site}/login`);
  await page.locator('input[name="email"]').fill(email);
  await page.locator('input[name="password"]').fill(password);
  await page.locator('input[name="password"]').press('Enter');
  await page.waitForLoadState('load');
}

async function kept(page: Page, path: string): Promise<boolean> {
  return (await (await page.request.get(`${SITE}/_test/cache/kept?path=${encodeURIComponent(path)}`)).json()).kept === true;
}

/** What an anonymous visitor gets at each address, every page kept in the cache first. */
async function asVisitor(browser: Browser, paths: string[], check: (page: Page, path: string) => Promise<void>): Promise<void> {
  const context = await browser.newContext();
  const page = await context.newPage();
  for (const path of paths) {
    const response = await page.goto(`${SITE}${path}`);
    expect(response?.status(), path).toBe(200);
    expect(await kept(page, path), `${path} is kept`).toBe(true);
    await check(page, path);
  }
  expect(await context.cookies(), 'the visitor has no cookie').toEqual([]);
  await context.close();
}

test.describe('on one web server', () => {
  test.beforeAll(async ({ request }) => {
    test.setTimeout(300_000);
    await request.get(`${SITE}/_test/reset`);
    expect((await request.get(`${SITE}/robots.txt`, { timeout: 280_000 })).status()).toBe(200);
  });

  test('Bea publishes a page and its address shows it at once; signed in, she never gets a kept page', async ({ page, browser }) => {
    test.setTimeout(240_000);
    // A visitor tried the address before: "not found" is kept.
    const visitor = await browser.newContext();
    const before = await visitor.newPage();
    expect((await before.goto(`${SITE}/reading-groups`))?.status()).toBe(404);
    expect(await kept(before, '/reading-groups'), 'the 404 is kept').toBe(true);

    await signIn(page, 'bea@example.org');
    await page.goto(`${SITE}/admin/pages/new`);
    await page.getByRole('textbox', { name: 'Title' }).fill('Reading groups');
    await page.getByRole('button', { name: 'Start the page' }).click();
    await page.waitForLoadState('load');
    for (const step of ['Submit for review', 'Approve', 'Publish']) {
      await page.getByRole('button', { name: step, exact: true }).first().click();
      await page.waitForLoadState('load');
    }
    await expect(page.getByRole('status')).toBeVisible();

    // At once, for the visitor: no waiting for the cache.
    const now = await before.goto(`${SITE}/reading-groups`);
    expect(now?.status(), 'published: no longer the kept 404').toBe(200);
    await expect(before.getByRole('heading', { level: 1 })).toHaveText('Reading groups');
    expect(await kept(before, '/reading-groups'), 'kept again').toBe(true);
    const keptBody = await now?.text();
    await visitor.close();

    // Bea, signed in, gets the page made for her, never the kept one, and her visit changes nothing that is kept.
    const signedIn = await page.goto(`${SITE}/reading-groups`);
    expect(signedIn?.headers()['cache-control'] ?? '', 'never kept by a browser or a shared cache').toMatch(/private|no-store/);
    const again = await page.request.get(`${SITE}/reading-groups`, { headers: { Cookie: '' } });
    expect((await again.text()).replace(/nonce="[^"]*"/g, ''), 'the kept page is the visitor’s').toBe((keptBody ?? '').replace(/nonce="[^"]*"/g, ''));
  });

  test('Ada changes the site name, a menu, the theme and site search: every kept page follows at once', async ({ page, browser }) => {
    test.setTimeout(420_000);
    await asVisitor(browser, PAGES, async () => {});
    await signIn(page, 'ada@example.org');

    // The site name.
    await page.goto(`${SITE}/admin/settings`);
    await page.getByLabel('Site name').fill('Riverside Reading Room');
    await page.getByRole('button', { name: 'Save settings' }).click();
    await expect(page.getByRole('status')).toHaveText('The settings have been saved.');
    await asVisitor(browser, PAGES, async (visitor, path) => {
      await expect(visitor, path).toHaveTitle(/Riverside Reading Room/);
    });

    // A menu: a new link in the footer.
    await page.goto(`${SITE}/admin/menus`);
    const addLink = page.getByRole('region', { name: 'Add a link' });
    await addLink.getByRole('radio', { name: 'Footer menu' }).check();
    await addLink.getByLabel('Link text').fill('Catalogue');
    await addLink.getByLabel('Address').fill('https://catalogue.example.org/');
    await addLink.getByRole('button', { name: 'Add link' }).click();
    await expect(page.getByRole('status')).toContainText('Catalogue');
    await asVisitor(browser, PAGES, async (visitor, path) => {
      await expect(visitor.locator('footer').getByRole('link', { name: 'Catalogue' }), path).toBeVisible();
    });

    // The theme: Harbour, then the default theme again.
    const themeOf = async (visitor: Page): Promise<string> => (await visitor.locator('link[rel="stylesheet"]').evaluateAll((links) => links.map((link) => link.getAttribute('href') ?? ''))).join(' ');
    await page.goto(`${SITE}/admin/appearance`);
    await page.getByRole('button', { name: 'Use Harbour' }).click();
    await page.getByRole('button', { name: 'Use Harbour' }).click();
    await expect(page.getByRole('status')).toHaveText('Harbour is now the site’s theme.');
    await asVisitor(browser, PAGES, async (visitor, path) => {
      expect(await themeOf(visitor), `${path} in Harbour`).toContain('harbour');
    });
    await page.goto(`${SITE}/admin/appearance`);
    await page.getByRole('button', { name: 'Use SightPress Default' }).click();
    if (await page.getByRole('heading', { level: 1, name: 'Use SightPress Default?' }).count() > 0) {
      await page.getByRole('button', { name: 'Use SightPress Default' }).click();
    }
    await expect(page.getByRole('status')).toHaveText('SightPress Default is now the site’s theme.');
    await asVisitor(browser, PAGES, async (visitor, path) => {
      expect(await themeOf(visitor), `${path} back in the default theme`).not.toContain('harbour');
    });

    // A module: site search off, then on again.
    await page.goto(`${SITE}/admin/features`);
    await page.getByRole('button', { name: 'Turn off Site search' }).click();
    await page.getByRole('button', { name: 'Turn off Site search' }).click();
    await expect(page.getByRole('status')).toContainText('Site search is off.');
    await asVisitor(browser, PAGES, async (visitor, path) => {
      await expect(visitor.getByRole('search'), `${path} has no search box`).toHaveCount(0);
    });
    await page.goto(`${SITE}/admin/features`);
    await page.getByRole('button', { name: 'Turn on Site search' }).click();
    await expect(page.getByRole('status')).toHaveText('Site search is on.');
    await asVisitor(browser, PAGES, async (visitor, path) => {
      await expect(visitor.getByRole('search'), `${path} has its search box again`).toHaveCount(1);
    });
  });

  test('Ada clears the page cache from Settings → Performance', async ({ page, browser }) => {
    test.setTimeout(180_000);
    await asVisitor(browser, PAGES, async () => {});
    await signIn(page, 'ada@example.org');
    await page.goto(`${SITE}/admin/settings/performance`);
    await page.getByRole('button', { name: 'Clear the page cache' }).click();
    await expect(page.getByRole('status')).toHaveText('The page cache is cleared. Each page is made again the next time someone visits it.');
    await expectNoViolations(page);
    for (const path of PAGES) {
      expect(await kept(page, path), `${path} is no longer kept`).toBe(false);
    }
    await page.goto(`${SITE}/admin/audit`);
    await expect(page.locator('main')).toContainText(/page cache/i);
  });

  test('a visitor sends the contact form from a page kept since the start of its life, hours later', async ({ browser, request }) => {
    test.setTimeout(180_000);
    await request.get(`${SITE}/_test/cache/clear`);
    const context = await browser.newContext();
    const page = await context.newPage();
    await page.goto(`${SITE}/contact`);
    const token = await page.locator('input[name="form_token"]').getAttribute('value');
    expect(await kept(page, '/contact')).toBe(true);
    try {
      // A minute before the kept page may be thrown away (cache.ttl = 45,000 seconds): the site's clock moves on.
      expect((await request.get(`${SITE}/_test/clock?seconds=${45_000 - 60}`)).status()).toBe(204);
      await page.goto(`${SITE}/contact`);
      expect(await page.locator('input[name="form_token"]').getAttribute('value'), 'the kept page, with the token it was made with').toBe(token);
      await page.getByLabel('Your name').fill('Dee Visitor');
      await page.getByLabel('Your email address').fill('dee@example.org');
      await page.getByLabel('Your message').fill('Do you have large-print books?');
      await page.getByRole('button', { name: 'Send message' }).click();
      await page.waitForLoadState('load');
      await expect(page.getByRole('status')).toContainText(/sent|thank/i);
      await expectNoViolations(page);
    } finally {
      await request.get(`${SITE}/_test/clock?seconds=0`);
    }
    await context.close();
  });

  test('Cleo changes her password, and her other sign-in ends', async ({ browser }) => {
    test.setTimeout(120_000);
    const laptop = await (await browser.newContext()).newPage();
    const phone = await (await browser.newContext()).newPage();
    await signIn(laptop, 'cleo@example.org');
    await signIn(phone, 'cleo@example.org');
    expect((await phone.goto(`${SITE}/account`))?.url()).toBe(`${SITE}/account`);

    await laptop.goto(`${SITE}/account`);
    await laptop.getByRole('link', { name: 'Change your password' }).click();
    await laptop.getByLabel('Current password').fill(PASSWORD);
    await laptop.getByLabel('New password').fill(NEW_PASSWORD);
    await laptop.getByRole('button', { name: 'Change password' }).click();
    await expect(laptop.getByRole('status')).toHaveText('Your password has been changed. You are still signed in here, and signed out everywhere else.');

    await phone.goto(`${SITE}/account`);
    await expect(phone, 'signed out on the phone').toHaveURL(/\/login/);
    await laptop.goto(`${SITE}/account`);
    await expect(laptop).toHaveURL(`${SITE}/account`);
    await laptop.context().close();
    await phone.context().close();
  });

  test('Bea writes a page in Markdown, reorders it in HTML, corrects it in text only, and restores the earlier version', async ({ page, browser }) => {
    test.setTimeout(420_000);
    await signIn(page, 'bea@example.org');
    await page.goto(`${SITE}/admin/pages/new`);
    await page.getByRole('textbox', { name: 'Title' }).fill('Opening hours');
    await page.getByRole('button', { name: 'Start the page' }).click();
    await page.waitForLoadState('load');
    const editor = page.url().replace(/[?#].*$/, '');
    const editAs = async (name: string): Promise<void> => {
      await page.goto(editor);
      await page.getByRole('group', { name: 'Edit as' }).getByRole('button', { name }).click();
      await page.waitForLoadState('load');
    };
    const save = async (): Promise<void> => {
      await page.getByRole('button', { name: 'Save page' }).first().click();
      await page.waitForLoadState('load');
    };

    // Markdown: a heading, a paragraph with bold words, a table.
    await editAs('Markdown');
    const markdown = page.getByRole('textbox', { name: 'The page as Markdown' });
    await markdown.fill('## When we are open\n\nWe open **every day** of the year.\n\n| Day | Opens |\n| --- | --- |\n| Monday | 9:00 |\n| Saturday | 10:00 |');
    await save();
    await expect(page.getByRole('status')).toHaveText('Saved “Opening hours”.');
    await expect(markdown).toHaveValue(/::: block table b3/);

    // HTML: the table goes before the paragraph.
    await editAs('HTML');
    const html = page.getByRole('textbox', { name: 'The page as HTML' });
    const parts = (await html.inputValue()).split(/(?=<sp-block )/);
    expect(parts, 'heading, text and table').toHaveLength(3);
    await html.fill([parts[0], parts[2].trimEnd() + '\n', parts[1]].join(''));
    await save();
    await expect(page.getByRole('status')).toHaveText('Saved “Opening hours”. 1 block was moved.');
    expect((await html.inputValue()).indexOf('type="table"'), 'the table first').toBeLessThan((await html.inputValue()).indexOf('type="rich_text"'));
    await expectNoViolations(page);

    // Text only: warned when it opens, and asked before the bold words lose their formatting.
    await editAs('Text only (no formatting)');
    const text = page.getByRole('textbox', { name: 'The page as Text only (no formatting)' });
    await expect(text).toHaveAccessibleDescription(/^The text-only editor doesn’t support text formats/);
    await text.fill((await text.inputValue()).replace('every day of the year', 'every day of the year except 25 December'));
    await save();
    const question = page.getByRole('group', { name: 'Save without the formatting?' });
    await expect(question).toBeFocused();
    await expect(question.getByRole('listitem').first()).toContainText('bold');
    await expectNoViolations(page);
    await question.getByRole('button', { name: 'Save without the formatting' }).click();
    await expect(page.getByRole('status')).toHaveText('Saved “Opening hours”.');
    await expect(text).toHaveValue(/except 25 December/);

    // The version saved from HTML comes back, bold words and all.
    await page.goto(editor);
    await page.getByRole('link', { name: 'Older versions' }).click();
    const versions = page.getByRole('table', { name: 'Versions, newest first' });
    const newest = Number((await versions.getByRole('link', { name: /^Version \d+$/ }).first().innerText()).replace(/\D/g, ''));
    await versions.getByRole('link', { name: `Version ${newest - 1}`, exact: true }).click();
    await page.getByRole('button', { name: `Restore version ${newest - 1}` }).click();
    await expect(page.getByRole('status')).toContainText(`Restored version ${newest - 1} as version ${newest + 1}.`);
    await editAs('Markdown');
    await expect(markdown).toHaveValue(/\*\*every day\*\* of the year\./);
    await expect(markdown).not.toHaveValue(/25 December/);

    // A document without notation over the whole page: asked first.
    await markdown.fill('We are closed for the holidays.');
    await save();
    const replace = page.getByRole('group', { name: 'Replace every block of the page?' });
    await expect(replace).toBeFocused();
    await expectNoViolations(page);
    await replace.getByRole('button').first().click();
    await expect(page.getByRole('status')).toHaveText('Saved “Opening hours”.');
    await expect(markdown).toHaveValue(/^::: block rich_text b1\nWe are closed for the holidays\.\n:::\s*$/);

    // Ada turns the HTML editor off while Bea writes: nothing is saved, nothing is lost, and Bea is told what to do.
    await editAs('HTML');
    await html.fill('<p>We are open again on 2 January.</p>');
    const ada = await (await browser.newContext()).newPage();
    await signIn(ada, 'ada@example.org');
    await ada.goto(`${SITE}/admin/settings`);
    await ada.getByLabel('Let people edit pages as HTML').uncheck();
    await ada.getByRole('button', { name: 'Save settings' }).click();
    await expect(ada.getByRole('status')).toHaveText('The settings have been saved.');
    const refused = page.waitForResponse((response) => response.request().method() === 'POST');
    await page.getByRole('button', { name: 'Save page' }).first().click();
    expect((await refused).status()).toBe(409);
    await expect(page.locator('main')).toContainText('Nothing was saved: this editor was turned off while you were writing. Copy your text from the box below, then open the page in another editor.');
    await expect(page.getByRole('textbox', { name: 'The page as HTML' })).toHaveValue('<p>We are open again on 2 January.</p>');
    await expectNoViolations(page);
    await page.goto(`${editor}/as/html`);
    await expect(page.locator('main')).toContainText('That editor is turned off on this site, so the page is shown as blocks.');
    await ada.getByLabel('Let people edit pages as HTML').check();
    await ada.getByRole('button', { name: 'Save settings' }).click();
    await ada.context().close();
  });
});

test.describe('on two web servers', () => {
  test.skip(MULTI === undefined, 'needs SIGHTPRESS_MULTI_URL, the skeleton’s two web servers');

  test('a page published through one server is shown at once by both', async ({ page, browser }) => {
    test.setTimeout(300_000);
    const base = (MULTI as string).replace(/\/$/, '');
    const title = `Story time ${Date.now()}`;
    const slug = title.toLowerCase().replace(/\s+/g, '-');
    // Each request goes to the next server, so four are two on each: the 404 is kept on both.
    const visitor = await browser.newContext();
    const reader = await visitor.newPage();
    for (let request = 0; request < 4; ++request) {
      expect((await reader.goto(`${base}/${slug}`))?.status(), `try ${request + 1}`).toBe(404);
    }

    await signIn(page, 'ada@example.org', PASSWORD, base);
    await page.goto(`${base}/admin/pages/new`);
    await page.getByRole('textbox', { name: 'Title' }).fill(title);
    await page.getByRole('button', { name: 'Start the page' }).click();
    await page.waitForLoadState('load');
    for (const step of ['Submit for review', 'Approve', 'Publish']) {
      await page.getByRole('button', { name: step, exact: true }).first().click();
      await page.waitForLoadState('load');
    }

    for (let request = 0; request < 6; ++request) {
      expect((await reader.goto(`${base}/${slug}`))?.status(), `published, request ${request + 1}`).toBe(200);
      await expect(reader.getByRole('heading', { level: 1 })).toHaveText(title);
    }
    expect(await visitor.cookies()).toEqual([]);
    await visitor.close();
  });
});

// The 0.6 crawl (Q-1), on the `sixcrawl` copy of the demo site (tests/A11y/demo), in British English and French, with
// sign-up open, text messages through a pretend provider, and the interface languages nobody has reviewed yet offered
// as to a reviewer. Bea's download of her data is ready and Max's account waits to be deleted. A second copy,
// `onelocale`, was made in British English and European Portuguese and then turned to one language.
// - Every public page in both languages, the generated Privacy Policy and the page with every block (every new block
//   and placeholders) included, has no axe violations and is ready for search engines and AI readers.
// - Nobody who only reads gets a cookie, and nothing is asked of another server: every public page, search, the
//   contact form's pages included; sign-in and sign-up set only the session cookie (GD-6, ADR-0082).
// - Every form that asks for personal data says what it is for, links to the Privacy Policy from its button, and has
//   nothing ticked already (GD-7).
// - Your data, the download and its data.html, Delete your account and what it says once asked, the admin's Data and
//   Delete screens, Settings → Privacy, the policy review and the record of processing: no axe violations, in forced
//   colours and at 320px.
// - Every admin screen an admin reaches by following links, in en-GB and again in de-DE, fr-CA, es-AR and pt-BR.
// - The one-language copy shows nothing about languages anywhere (I-10).
import { expect, test, type Browser, type Page } from '@playwright/test';
import AxeBuilder from '@axe-core/playwright';
import { writeFileSync } from 'node:fs';
import { inflateRawSync } from 'node:zlib';
import { expectNoViolations } from './support/admin-site';

const SITE = 'http://127.0.0.1:8047';
const ONE = 'http://127.0.0.1:8045';
const PASSWORD = 'Correct horse battery staple 7!';
const TAGS = ['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa', 'wcag22aa'];

test.describe.configure({ mode: 'serial' });

test.beforeAll(async ({ request }) => {
  test.setTimeout(300_000);
  await Promise.all([SITE, ONE].map(async (site) => {
    await request.get(`${site}/_test/reset`);
    expect((await request.get(`${site}/`, { timeout: 280_000 })).status(), site).toBe(200);
  }));
});

async function signIn(page: Page, email: string, site: string = SITE): Promise<void> {
  await page.goto(`${site}/login`);
  await page.locator('input[name="email"]').fill(email);
  await page.locator('input[name="password"]').fill(PASSWORD);
  await page.locator('input[name="password"]').press('Enter');
  await page.waitForLoadState('load');
}

/** Waits until the page is drawn with the media just emulated: axe could otherwise read a colour from before. */
async function settle(page: Page): Promise<void> {
  await page.evaluate(() => new Promise((resolve) => requestAnimationFrame(() => requestAnimationFrame(resolve))));
}

/** No axe violations in light and dark mode and in forced colours, and no sideways scrolling at 320px. */
async function checkEverywhere(page: Page, what: string): Promise<void> {
  await expectNoViolations(page);
  await page.emulateMedia({ forcedColors: 'active' });
  await settle(page);
  const results = await new AxeBuilder({ page }).withTags(TAGS).analyze();
  expect(results.violations, `${what} in forced colours`).toEqual([]);
  await page.emulateMedia({ forcedColors: 'none' });
  await page.setViewportSize({ width: 320, height: 640 });
  await page.waitForLoadState('load');
  expect(await page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth), `${what} at 320px`).toBeLessThanOrEqual(0);
  await page.setViewportSize({ width: 1280, height: 720 });
}

/** Every page of the per-language sitemaps. */
async function publicPages(page: Page, site: string): Promise<string[]> {
  const index = await (await page.request.get(`${site}/sitemap.xml`)).text();
  const sitemaps = [...index.matchAll(/<loc>([^<]+\.xml)<\/loc>/g)].map((match) => match[1]);
  const urls: string[] = [];
  for (const sitemap of sitemaps.length > 0 ? sitemaps : [`${site}/sitemap.xml`]) {
    const xml = sitemap === `${site}/sitemap.xml` ? index : await (await page.request.get(sitemap)).text();
    urls.push(...[...xml.matchAll(/<url>\s*<loc>([^<]+)<\/loc>/g)].map((match) => match[1]));
  }

  return urls;
}

test('every public page in both languages is accessible and ready for search engines and AI readers', async ({ page }) => {
  test.setTimeout(420_000);
  const urls = await publicPages(page, SITE);
  for (const path of ['/every-block', '/privacy', '/fr/every-block', '/fr/confidentialite']) {
    expect(urls, path).toContain(`${SITE}${path}`);
  }
  const llms = await (await page.request.get(`${SITE}/llms.txt`)).text();

  for (const url of urls) {
    const response = await page.goto(url);
    expect(response?.status(), url).toBe(200);
    expect(response?.headers()['x-robots-tag'] ?? '', url).not.toContain('noindex');
    await expectNoViolations(page);
    await expect(page.locator('h1'), url).toHaveCount(1);
    expect((await page.title()).trim(), url).not.toBe('');
    expect((await page.locator('meta[name="description"]').getAttribute('content'))?.trim() ?? '', `${url} has a description`).not.toBe('');
    expect(await page.locator('link[rel="canonical"]').getAttribute('href'), url).toBe(url);
    expect(await page.locator('link[rel="alternate"][hreflang]').count(), `${url} names its other language`).toBeGreaterThan(0);
    for (const script of await page.locator('script[type="application/ld+json"]').allTextContents()) {
      expect(() => JSON.parse(script), `${url} has valid JSON-LD`).not.toThrow();
    }
    const markdown = await page.locator('head link[rel="alternate"][type="text/markdown"]:not([hreflang])').getAttribute('href');
    expect(markdown, `${url} has a Markdown version`).not.toBeNull();
    expect(llms, `${url} is in llms.txt`).toContain(`(${markdown})`);
    const text = await page.request.get(markdown as string);
    expect(text.status(), `${markdown}`).toBe(200);
    expect(await text.text(), `${markdown} has no placeholder left`).not.toMatch(/\{\{/);
    expect(await page.locator('main').innerText(), `${url} has no placeholder left`).not.toMatch(/\{\{/);
  }
});

test('the page with every block has every new block, its placeholders filled in, in every mode and at 320px', async ({ page }) => {
  test.setTimeout(180_000);
  for (const path of ['/every-block', '/fr/every-block']) {
    await page.goto(`${SITE}${path}`);
    const main = page.locator('main');
    await expect(main.locator('blockquote'), path).toHaveCount(1);
    expect(await main.locator('details').count(), `${path}: accordion and FAQ`).toBeGreaterThanOrEqual(3);
    await expect(main.locator('table'), path).toHaveCount(3);
    await expect(main.locator('hr'), path).not.toHaveCount(0);
    await expect(main.getByRole('tablist').first(), `${path}: code tabs`).toBeVisible();
    await expect(main.locator('pre code').first(), path).toBeVisible();
    await expect(main.getByText('Riverside Library', { exact: false }).first(), path).toBeVisible();
    await checkEverywhere(page, path);
  }
  const graphs = (await page.locator('script[type="application/ld+json"]').allTextContents()).join('\n');
  expect(graphs, 'the questions are a FAQPage').toContain('"FAQPage"');

  // The members' page greets the reader by name.
  await signIn(page, 'bea@example.org');
  await page.goto(`${SITE}/for-members`);
  await expect(page.locator('main')).toContainText('Welcome, Bea.');
  await expectNoViolations(page);
});

test('the generated Privacy Policy is the site’s page, in both languages', async ({ page }) => {
  for (const path of ['/privacy', '/fr/confidentialite']) {
    await page.goto(`${SITE}${path}`);
    await expect(page.locator('main'), path).toContainText('Riverside Library');
    await checkEverywhere(page, path);
  }
});

test('nobody who only reads gets a cookie, and nothing is asked of another server', async ({ browser }) => {
  test.setTimeout(300_000);
  const context = await browser.newContext();
  const page = await context.newPage();
  const elsewhere: string[] = [];
  page.on('request', (request) => {
    const url = new URL(request.url());
    if (!['127.0.0.1', 'localhost'].includes(url.hostname) && !url.protocol.startsWith('data') && !url.protocol.startsWith('blob')) {
      elsewhere.push(request.url());
    }
  });
  const paths = [
    ...(await publicPages(page, SITE)).map((url) => new URL(url).pathname),
    '/search?q=library', '/sitemap.xml', '/llms.txt', '/every-block.md', '/robots.txt',
  ];
  for (const path of paths) {
    const response = await page.goto(`${SITE}${path}`);
    expect(response?.status(), path).toBe(200);
    expect(await response?.headerValue('set-cookie'), `${path} sets no cookie`).toBeNull();
    await page.waitForLoadState('load');
  }
  expect(await context.cookies(), 'no cookie after reading every page').toEqual([]);

  // Signing in and registering start a session (ADR-0082): one strictly necessary cookie, for this site only.
  for (const path of ['/login', '/login/forgot', '/register']) {
    await page.goto(`${SITE}${path}`);
    const cookies = await context.cookies();
    expect(cookies.map((cookie) => cookie.name), path).toEqual(['sightpress_session']);
    expect(cookies[0], path).toMatchObject({ httpOnly: true, sameSite: 'Lax', domain: '127.0.0.1' });
    expect(cookies[0].expires, `${path}: the cookie ends with the browser session`).toBe(-1);
    await context.clearCookies();
  }
  expect(elsewhere, 'nothing asked of another server').toEqual([]);
  await context.close();
});

test('every form that asks for personal data says what it is for and has nothing ticked already', async ({ page }) => {
  test.setTimeout(240_000);
  // [path, the form's id or a selector inside it, signed in as]
  const forms: [string, string, string | null][] = [
    ['/contact', 'form:has(textarea)', null],
    ['/every-block', 'form:has(textarea)', null],
    ['/register', 'main form', null],
    ['/account', 'form:has(input[name="first_name"])', 'cleo@example.org'],
    ['/account', 'form:has(input[type="file"])', 'cleo@example.org'],
    ['/account/phone', 'main form:has(input[type="tel"])', 'bea@example.org'],
  ];
  let signedIn: string | null = null;
  for (const [path, selector, who] of forms) {
    if (who !== signedIn) {
      await page.context().clearCookies();
      if (who !== null) {
        await signIn(page, who);
      }
      signedIn = who;
    }
    await page.goto(`${SITE}${path}`);
    const form = page.locator(selector).first();
    await expect(form, `${path} ${selector}`).toBeVisible();
    const button = form.locator('button[type="submit"]').last();
    const notice = (await button.getAttribute('aria-describedby')) ?? '';
    const id = notice.split(' ').find((part) => part.endsWith('-privacy'));
    expect(id, `${path}: the button is described by the notice`).toBeTruthy();
    const text = page.locator(`[id="${id}"]`);
    expect((await text.innerText()).replace('Read our Privacy Policy', '').trim(), `${path}: what the answers are for`).not.toBe('');
    expect(await text.getByRole('link', { name: 'Read our Privacy Policy' }).getAttribute('href'), path).toMatch(/\/privacy$/);
    for (const box of await page.locator('main input[type="checkbox"], main input[type="radio"][name*="consent"]').all()) {
      await expect(box, `${path}: nothing ticked already`).not.toBeChecked();
    }
    await expectNoViolations(page);
  }
});

/** The files of a ZIP, by name. */
function unzip(zip: Buffer): Record<string, string> {
  const files: Record<string, string> = {};
  let at = 0;
  while (zip.readUInt32LE(at) === 0x04034b50) {
    const size = zip.readUInt32LE(at + 18);
    const nameLength = zip.readUInt16LE(at + 26);
    const name = zip.toString('utf8', at + 30, at + 30 + nameLength);
    const start = at + 30 + nameLength;
    files[name] = inflateRawSync(zip.subarray(start, start + size)).toString('utf8');
    at = start + size;
  }

  return files;
}

async function openOffline(browser: Browser, html: string, file: string): Promise<void> {
  const path = test.info().outputPath(file);
  writeFileSync(path, html);
  const context = await browser.newContext({ offline: true });
  const offline = await context.newPage();
  await offline.goto(`file://${path}`);
  await expect(offline.getByRole('heading', { level: 1 })).toHaveText('Your data from Riverside Library');
  await checkEverywhere(offline, 'data.html');
  await context.close();
}

test('Your data, the download and data.html are accessible', async ({ page, browser }) => {
  test.setTimeout(180_000);
  await signIn(page, 'bea@example.org');
  await page.goto(`${SITE}/account/data`);
  await expect(page.getByRole('heading', { level: 1 })).toHaveText('Your data');
  expect((await page.request.get(`${SITE}/account/data`)).headers()['x-robots-tag'] ?? '').toContain('noindex');
  await checkEverywhere(page, '/account/data');
  const link = await page.getByRole('link', { name: 'Download your data (ZIP file)' }).getAttribute('href');
  const response = await page.request.get(`${SITE}${link}`);
  expect(response.status()).toBe(200);
  const files = unzip(await response.body());
  expect(JSON.parse(files['data.json']).data['user.account'].records[0].email).toBe('bea@example.org');
  await openOffline(browser, files['data.html'], 'data.html');

  // Nobody else can open it.
  await page.context().clearCookies();
  expect((await page.request.get(`${SITE}${link}`, { maxRedirects: 0 })).status()).not.toBe(200);
  await signIn(page, 'cleo@example.org');
  expect((await page.request.get(`${SITE}${link}`)).status()).toBe(404);
});

test('Delete your account and what it says once asked, and the admin’s view of an account waiting to be deleted', async ({ page }) => {
  test.setTimeout(240_000);
  // Ada sees Max's account, which waits to be deleted, and its Data and Delete screens.
  await signIn(page, 'ada@example.org');
  await page.goto(`${SITE}/admin/users`);
  await page.getByRole('link', { name: /Max/ }).first().click();
  const max = new URL(page.url()).pathname;
  for (const path of [max, `${max}/data`, `${max}/delete`]) {
    expect((await page.goto(`${SITE}${path}`))?.status(), path).toBe(200);
    await checkEverywhere(page, path);
    if (path.endsWith('/data')) {
      await expect(page.getByRole('button', { name: /^Don’t delete the account of Max/ })).toBeVisible();
    }
  }
  await expect(page.locator('main')).toContainText('The account will be deleted on');

  // Cleo opens Delete your account, then asks for it: she is signed out and told how to keep it.
  await page.context().clearCookies();
  await signIn(page, 'cleo@example.org');
  expect((await page.goto(`${SITE}/account/delete`))?.status()).toBe(200);
  await expect(page.getByRole('heading', { level: 1 })).toHaveText('Delete your account');
  await checkEverywhere(page, '/account/delete');
  await page.getByRole('button', { name: 'Delete my account' }).click();
  await expect(page.locator('#delete-account-errors')).toBeFocused();
  await expectNoViolations(page);
  await page.getByLabel('Current password').fill(PASSWORD);
  await page.getByRole('button', { name: 'Delete my account' }).click();
  await expect(page).toHaveURL(`${SITE}/login`);
  await expect(page.getByRole('status')).toContainText('To keep it, sign in before then.');
  await checkEverywhere(page, 'the sign-in page after deleting');
});

test('Settings → Privacy, the policy review and the record of processing are accessible', async ({ page }) => {
  test.setTimeout(180_000);
  await signIn(page, 'ada@example.org');
  for (const path of ['/admin/settings/privacy', '/admin/settings/privacy/policy', '/admin/settings/privacy/record']) {
    const response = await page.goto(`${SITE}${path}`);
    expect(response?.status(), path).toBe(200);
    expect(response?.headers()['x-robots-tag'] ?? '', path).toContain('noindex');
    await checkEverywhere(page, path);
  }
  await expect(page.getByRole('table', { name: 'What is kept' })).toBeVisible();
});

// Every kind of admin screen an admin reaches by following links; a screen that drops out of the crawl fails here.
const ADMIN_SCREENS = [
  '/account', '/account/data', '/account/delete', '/account/phone', '/admin', '/admin/analytics', '/admin/analytics/delete', '/admin/appearance', '/admin/appearance/colours',
  '/admin/audit', '/admin/features', '/admin/media', '/admin/media/{id}', '/admin/media/{id}/delete', '/admin/menus', '/admin/menus/{id}',
  '/admin/pages', '/admin/pages?under={id}', '/admin/pages/new', '/admin/pages/new?under={id}', '/admin/pages/{id}', '/admin/pages/{id}/revisions', '/admin/pages/{id}/revisions/{id}', '/admin/redirects',
  '/admin/roles', '/admin/roles/new', '/admin/roles/{name}', '/admin/roles/{name}/delete', '/admin/settings', '/admin/settings/branding', '/admin/settings/languages', '/admin/settings/performance', '/admin/settings/privacy',
  '/admin/settings/privacy/policy', '/admin/settings/privacy/record', '/admin/settings/security', '/admin/settings/sign-up', '/admin/settings/storage',
  '/admin/sms', '/admin/users', '/admin/users/invite', '/admin/users/{id}', '/admin/users/{id}/data', '/admin/users/{id}/delete',
];

async function crawl(page: Page, lang: string): Promise<Set<string>> {
  const seen = new Set<string>();
  // Account pages aren't linked from the admin, so they are named.
  const queue = ['/admin', '/account', '/account/data', '/account/delete', '/account/phone'];
  while (queue.length > 0 && seen.size < 60) {
    const path = queue.shift() as string;
    const kind = path.replace(/\/\d+/g, '/{id}').replace(/=\d+/g, '={id}').replace(/^\/admin\/roles\/(?!new$)[a-z][a-z0-9_]*/, '/admin/roles/{name}');
    if (seen.has(kind)) {
      continue;
    }
    seen.add(kind);
    const response = await page.goto(`${SITE}${path}`);
    expect(response?.status(), `${path} in ${lang}`).toBe(200);
    expect(response?.headers()['x-robots-tag'] ?? '', path).toContain('noindex');
    await expect(page.locator('html'), `${path} in ${lang}`).toHaveAttribute('lang', lang);
    await expectNoViolations(page);
    for (const href of await page.locator('main a[href^="/admin"], nav[aria-label] a[href^="/admin"]').evaluateAll(
      (links) => links.map((link) => link.getAttribute('href') ?? ''),
    )) {
      const target = href.split('#')[0];
      if (/^\/admin\/users\/\d+$/.test(target)) {
        queue.push(`${target}/data`);
        // Nobody deletes their own account there: the first account is Ada, who crawls.
        if (target !== '/admin/users/1') {
          queue.push(`${target}/delete`);
        }
      }
      // Every role has a delete screen, which says why a built-in role can't be deleted; whichever role page is
      // opened first may not link to it.
      if (/^\/admin\/roles\/(?!new$)[a-z][a-z0-9_]*$/.test(target)) {
        queue.push(`${target}/delete`);
      }
      if (target !== '' && !target.endsWith('.csv') && (!target.includes('?') || /^\/admin\/pages(\/new)?\?under=\d+$/.test(target))) {
        queue.push(target);
      }
    }
  }

  return seen;
}

for (const lang of ['en-GB', 'de-DE', 'fr-CA', 'es-AR', 'pt-BR']) {
  test(`every admin screen an admin reaches is accessible and never indexable, in ${lang}`, async ({ page }) => {
    test.setTimeout(480_000);
    await signIn(page, 'ada@example.org');
    await page.goto(`${SITE}/admin`);
    await page.locator('#admin-language').selectOption(lang);
    await page.locator('form:has(#admin-language) button[type="submit"]').click();
    await expect(page.locator('html')).toHaveAttribute('lang', lang);
    expect([...(await crawl(page, lang))].sort()).toEqual([...ADMIN_SCREENS].sort());
  });
}

test('a site in one language shows nothing about languages anywhere', async ({ page }) => {
  test.setTimeout(300_000);
  const urls = await publicPages(page, ONE);
  expect(urls).toContain(`${ONE}/every-block`);
  const sitemap = await (await page.request.get(`${ONE}/sitemap.xml`)).text();
  expect(sitemap, 'no alternates in the sitemap').not.toContain('xhtml:link');
  expect(await (await page.request.get(`${ONE}/llms.txt`)).text(), 'no language sections in llms.txt').not.toMatch(/Português|pt-PT/);
  for (const url of urls) {
    const response = await page.goto(url);
    expect(response?.status(), url).toBe(200);
    expect(response?.headers().vary ?? '', url).not.toContain('Accept-Language');
    await expect(page.locator('link[rel="alternate"][hreflang]'), url).toHaveCount(0);
    await expect(page.locator('meta[property="og:locale:alternate"]'), url).toHaveCount(0);
    await expect(page.locator('[lang="pt-PT"], [hreflang="pt-PT"]'), `${url} has no language switcher`).toHaveCount(0);
    await expectNoViolations(page);
  }
  // The removed language's addresses go to the same page in the site's language, while its translation is kept.
  const moved = await page.request.get(`${ONE}/pt-PT/every-block`, { maxRedirects: 0 });
  expect(moved.status()).toBe(301);
  expect(moved.headers().location).toMatch(/\/every-block$/);

  await signIn(page, 'ada@example.org', ONE);
  await page.goto(`${ONE}/admin/pages`);
  await expect(page.locator('main'), 'no language column').not.toContainText('Português');
  await expect(page.locator('main th', { hasText: /^Language/ })).toHaveCount(0);
  await expectNoViolations(page);
  await page.getByRole('link', { name: 'Every kind of block' }).first().click();
  await expect(page.getByRole('heading', { name: 'Translations' })).toHaveCount(0);
  await expect(page.getByRole('link', { name: /Translate/ })).toHaveCount(0);
  await expectNoViolations(page);
  for (const path of ['/admin/redirects', '/admin/menus', '/admin/settings', '/admin/analytics']) {
    await page.goto(`${ONE}${path}`);
    await expect(page.locator('main'), path).not.toContainText('Português');
    await expectNoViolations(page);
  }
});

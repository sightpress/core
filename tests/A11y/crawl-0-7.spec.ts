// The 0.7 crawl (Q-1), on the `sevencrawl` copy of the demo site (tests/A11y/demo), in British English and German, set
// up like the 0.6 crawl's copy, and on `sevenone`, made in British English and European Portuguese and then turned to
// one language. Both serve their public pages from the page cache, as every site does.
// - Every public page in both languages is crawled twice, first with the page cache cleared and then from it: no axe
//   violations and ready for search engines and AI readers both times, kept in the cache after the first visit, and
//   the same markup and headers both times (only the CSP nonce differs, as it must).
// - "Not found" (404) and "gone" (410) pages are kept and come from the cache the same, and accessible.
// - Nobody who only reads gets a cookie or asks another server for anything, with every page from the cache.
// - The three page editors on the page with every block, with their error summaries and confirmation questions, and
//   Settings (its Page editors section) and Settings → Performance: no axe violations in light and dark mode, in
//   forced colours and at 320px.
// - Every admin screen an admin reaches by following links, in en-GB and de-DE (crawl-0-6.spec.ts keeps the other
//   interface languages).
// - The one-language copy, cold and from the cache, shows nothing about languages anywhere.
// - With SIGHTPRESS_DOCS_URL set to a build of the docs site (`zensical serve`), the security pages and their how-tos.
import { expect, test, type APIResponse, type Page } from '@playwright/test';
import AxeBuilder from '@axe-core/playwright';
import { expectNoViolations } from './support/admin-site';

const SITE = 'http://127.0.0.1:8043';
const ONE = 'http://127.0.0.1:8042';
const DOCS = process.env.SIGHTPRESS_DOCS_URL;
const PASSWORD = 'Correct horse battery staple 7!';
const TAGS = ['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa', 'wcag22aa'];

test.describe.configure({ mode: 'serial' });

test.beforeAll(async ({ request }) => {
  test.setTimeout(300_000);
  await Promise.all([SITE, ONE].map(async (site) => {
    await request.get(`${site}/_test/reset`);
    expect((await request.get(`${site}/robots.txt`, { timeout: 280_000 })).status(), site).toBe(200);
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
  await page.emulateMedia({ colorScheme: 'light' });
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

async function clearCache(page: Page, site: string): Promise<void> {
  const response = await page.request.get(`${site}/_test/cache/clear`);
  expect(response.status(), await response.text()).toBe(200);
}

/** Whether the page a browser gets at this address is in the page cache. */
async function kept(page: Page, site: string, path: string): Promise<boolean> {
  return (await (await page.request.get(`${site}/_test/cache/kept?path=${encodeURIComponent(path)}`)).json()).kept === true;
}

/**
 * Whether a response may be kept: the home page of a site in several languages chooses one by `Accept-Language`, so it
 * is made for each visit (ADR-0096); every other public page is kept.
 */
function keepable(response: APIResponse | { headers(): Record<string, string> } | null | undefined): boolean {
  return !(response?.headers().vary ?? '').includes('Accept-Language');
}

/** The markup without the CSP nonce, which every response gets afresh. */
function withoutNonce(html: string): string {
  return html.replace(/nonce="[^"]*"/g, 'nonce=""').replace(/'nonce-[^']*'/g, "'nonce-'");
}

/** The headers a cached response must give exactly as a fresh one does. */
function headersOf(response: APIResponse | null | undefined): Record<string, string> {
  const headers = response?.headers() ?? {};
  const kept: Record<string, string> = {};
  for (const name of ['content-type', 'content-language', 'cache-control', 'etag', 'vary', 'link', 'x-robots-tag', 'referrer-policy', 'x-content-type-options', 'permissions-policy']) {
    kept[name] = headers[name] ?? '';
  }
  kept['content-security-policy'] = withoutNonce(headers['content-security-policy'] ?? '');

  return kept;
}

/** What a visit to the page must show, every time: the checks of the 0.6 crawl. */
async function checkPublicPage(page: Page, url: string, llms: string, pass: string): Promise<void> {
  const what = `${url} (${pass})`;
  await expectNoViolations(page);
  await expect(page.locator('h1'), what).toHaveCount(1);
  expect((await page.title()).trim(), what).not.toBe('');
  expect((await page.locator('meta[name="description"]').getAttribute('content'))?.trim() ?? '', `${what} has a description`).not.toBe('');
  expect(await page.locator('link[rel="canonical"]').getAttribute('href'), what).toBe(url);
  expect(await page.locator('link[rel="alternate"][hreflang]').count(), `${what} names its other language`).toBeGreaterThan(0);
  for (const script of await page.locator('script[type="application/ld+json"]').allTextContents()) {
    expect(() => JSON.parse(script), `${what} has valid JSON-LD`).not.toThrow();
  }
  const markdown = await page.locator('head link[rel="alternate"][type="text/markdown"]:not([hreflang])').getAttribute('href');
  expect(markdown, `${what} has a Markdown version`).not.toBeNull();
  expect(llms, `${what} is in llms.txt`).toContain(`(${markdown})`);
  const text = await page.request.get(markdown as string);
  expect(text.status(), `${markdown}`).toBe(200);
  expect(await text.text(), `${markdown} has no placeholder left`).not.toMatch(/\{\{/);
  expect(await page.locator('main').innerText(), `${what} has no placeholder left`).not.toMatch(/\{\{/);
}

test('every public page in both languages is the same, accessible and ready for search engines, cold and from the cache', async ({ page }) => {
  test.setTimeout(600_000);
  const urls = await publicPages(page, SITE);
  for (const path of ['/every-block', '/privacy', '/de/every-block']) {
    expect(urls, path).toContain(`${SITE}${path}`);
  }
  const llms = await (await page.request.get(`${SITE}/llms.txt`)).text();
  await clearCache(page, SITE);

  const cold = new Map<string, { body: string; headers: Record<string, string> }>();
  for (const url of urls) {
    const path = new URL(url).pathname;
    expect(await kept(page, SITE, path), `${path} isn't kept before its first visit`).toBe(false);
    const response = await page.goto(url);
    expect(response?.status(), url).toBe(200);
    expect(response?.headers()['x-robots-tag'] ?? '', url).not.toContain('noindex');
    expect(response?.headers()['set-cookie'], `${url} sets no cookie`).toBeUndefined();
    cold.set(url, { body: withoutNonce(await response?.text() ?? ''), headers: headersOf(response) });
    await checkPublicPage(page, url, llms, 'cold');
    expect(await kept(page, SITE, path), `${path} is kept after its first visit`).toBe(keepable(response));
  }

  for (const url of urls) {
    const response = await page.goto(url);
    expect(response?.status(), `${url} from the cache`).toBe(200);
    expect(response?.headers()['set-cookie'], `${url} from the cache sets no cookie`).toBeUndefined();
    const fresh = cold.get(url);
    expect(withoutNonce(await response?.text() ?? ''), `${url}: the same markup from the cache`).toBe(fresh?.body);
    expect(headersOf(response), `${url}: the same headers from the cache`).toEqual(fresh?.headers);
    await checkPublicPage(page, url, llms, 'from the cache');
  }
});

test('the page with every block, from the cache, in every mode and at 320px', async ({ page }) => {
  test.setTimeout(180_000);
  for (const path of ['/every-block', '/de/every-block']) {
    await page.goto(`${SITE}${path}`);
    expect(await kept(page, SITE, path), path).toBe(true);
    await page.goto(`${SITE}${path}`);
    await expect(page.locator('main table'), path).toHaveCount(3);
    await checkEverywhere(page, `${path} from the cache`);
  }
});

test('“not found” and “gone” pages are kept, and the same and accessible from the cache', async ({ page }) => {
  test.setTimeout(180_000);
  await clearCache(page, SITE);
  for (const [path, status] of [['/no-such-page', 404], ['/de/keine-solche-seite', 404], ['/old-news', 410]] as const) {
    const first = await page.goto(`${SITE}${path}`);
    expect(first?.status(), path).toBe(status);
    const body = withoutNonce(await first?.text() ?? '');
    const headers = headersOf(first);
    expect(await kept(page, SITE, path), `${path} is kept`).toBe(true);
    const second = await page.goto(`${SITE}${path}`);
    expect(second?.status(), `${path} from the cache`).toBe(status);
    expect(second?.headers()['set-cookie'], path).toBeUndefined();
    expect(withoutNonce(await second?.text() ?? ''), `${path}: the same markup from the cache`).toBe(body);
    expect(headersOf(second), `${path}: the same headers from the cache`).toEqual(headers);
    await expect(page.locator('h1'), path).toHaveCount(1);
    await checkEverywhere(page, `${path} from the cache`);
  }
});

test('nobody who only reads gets a cookie or asks another server for anything, with every page from the cache', async ({ browser }) => {
  test.setTimeout(300_000);
  const context = await browser.newContext();
  const page = await context.newPage();
  const urls = await publicPages(page, SITE);
  // Every page in the cache first.
  for (const url of urls) {
    const response = await page.request.get(url, { headers: { Accept: 'text/html,application/xhtml+xml' } });
    expect(await kept(page, SITE, new URL(url).pathname), url).toBe(keepable(response));
  }
  const elsewhere: string[] = [];
  page.on('request', (request) => {
    const url = new URL(request.url());
    if (!['127.0.0.1', 'localhost'].includes(url.hostname) && !url.protocol.startsWith('data') && !url.protocol.startsWith('blob')) {
      elsewhere.push(request.url());
    }
  });
  const paths = [
    ...urls.map((url) => new URL(url).pathname),
    '/search?q=library', '/sitemap.xml', '/llms.txt', '/every-block.md', '/robots.txt', '/old-news', '/no-such-page',
  ];
  for (const path of paths) {
    const response = await page.goto(`${SITE}${path}`);
    expect([200, 404, 410], path).toContain(response?.status());
    expect(await response?.headerValue('set-cookie'), `${path} sets no cookie`).toBeNull();
    await page.waitForLoadState('load');
  }
  expect(await context.cookies(), 'no cookie after reading every page').toEqual([]);
  expect(elsewhere, 'nothing asked of another server').toEqual([]);
  await context.close();
});

test('the three page editors, their mistakes and their questions are accessible', async ({ page }) => {
  test.setTimeout(420_000);
  await signIn(page, 'ada@example.org');
  await page.goto(`${SITE}/admin/pages`);
  await page.getByRole('link', { name: 'Every kind of block' }).first().click();
  await page.waitForLoadState('load');
  const editor = page.url().replace(/[?#].*$/, '');
  expect(editor).toMatch(/\/admin\/pages\/\d+$/);

  // [the editor's address, its button in "Edit as", a mistake, the error it names, a change that asks first, the question]
  const editors: [string, string, (value: string) => string, RegExp, (value: string) => string, string][] = [
    ['markdown', 'Markdown',
      (value) => `${value}\n\n| Day | Opens |\n| --- | --- |\n| Monday |`, /This row has 1 cell, but the table has 2 columns/,
      () => 'Plain words, no notation.', 'Replace every block of the page?'],
    ['html', 'HTML',
      (value) => `${value}\n<table><tr><th>Bus</th><th>Every</th></tr><tr><td colspan="2">17</td></tr></table>`, /is merged with other cells \(colspan\)/,
      (value) => `${value}\n<p onclick="go()">Take bus 17.</p>`, 'Save without what can’t be kept?'],
    ['text', 'Text only (no formatting)',
      (value) => value.replace(/\[End of block 1\]\n?/, ''), /A block can’t start inside this one/,
      (value) => {
        // A few words in the first Text block, which has formatting (bold, links) the text-only editor can't keep.
        const block = /\[Block (\d+): Text\]/.exec(value)?.[1];
        expect(block, 'the page has a Text block').toBeDefined();

        return value.replace(`\n[End of block ${block}]`, ` And more.\n[End of block ${block}]`);
      }, 'Save without the formatting?'],
  ];
  for (const [path, name, mistake, error, change, question] of editors) {
    await page.goto(editor);
    await page.getByRole('group', { name: 'Edit as' }).getByRole('button', { name }).click();
    await expect(page).toHaveURL(new RegExp(`/as/${path}$`));
    const text = page.getByRole('textbox', { name: `The page as ${name}` });
    const value = await text.inputValue();
    expect(value, `${name} opens the page`).not.toBe('');
    await checkEverywhere(page, `the ${name} editor`);

    await text.fill(mistake(value));
    await page.getByRole('button', { name: 'Save page' }).first().click();
    const summary = page.getByRole('region', { name: 'There is a problem' });
    await expect(summary, `${name}: the mistake is named`).toBeFocused();
    await expect(summary.getByRole('link').first()).toHaveText(error);
    await expect(text).toHaveAttribute('aria-invalid', 'true');
    await checkEverywhere(page, `the ${name} editor with a mistake`);

    // The question is asked and answered with "no": nothing is saved, so the page stays as it is for the other tests.
    await page.goto(`${editor}/as/${path}`);
    await text.fill(change(await text.inputValue()));
    await page.getByRole('button', { name: 'Save page' }).first().click();
    const asked = page.getByRole('group', { name: question });
    await expect(asked, `${name} asks first`).toBeFocused();
    await checkEverywhere(page, `the ${name} editor asking “${question}”`);
  }
  // Nothing was saved: the page still has every block.
  await page.goto(`${SITE}/every-block`);
  await expect(page.locator('main table')).toHaveCount(3);
});

test('Settings, with its Page editors section, and Settings → Performance are accessible', async ({ page }) => {
  test.setTimeout(180_000);
  await signIn(page, 'ada@example.org');
  await page.goto(`${SITE}/admin/settings`);
  for (const label of ['Let people edit pages as HTML', 'Let people edit pages as Markdown', 'Let people edit pages as text only']) {
    await expect(page.getByLabel(label), label).toBeChecked();
  }
  await checkEverywhere(page, '/admin/settings');
  await page.goto(`${SITE}/admin/settings/performance`);
  await expect(page.getByRole('heading', { level: 2, name: 'Page cache', exact: true })).toBeVisible();
  await checkEverywhere(page, '/admin/settings/performance');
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
    expect(response?.headers()['cache-control'] ?? '', `${path} is never kept by anyone`).toMatch(/no-store/);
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
      if (/^\/admin\/roles\/(?!new$)[a-z][a-z0-9_]*$/.test(target)) {
        queue.push(`${target}/delete`);
      }
      // The page editors (`/as/…`) are checked on their own above.
      if (target !== '' && !target.endsWith('.csv') && !/\/as\/[a-z]+$/.test(target) && (!target.includes('?') || /^\/admin\/pages(\/new)?\?under=\d+$/.test(target))) {
        queue.push(target);
      }
    }
  }

  return seen;
}

for (const lang of ['en-GB', 'de-DE']) {
  test(`every admin screen an admin reaches is accessible, never indexable and never cached, in ${lang}`, async ({ page }) => {
    test.setTimeout(480_000);
    await signIn(page, 'ada@example.org');
    await page.goto(`${SITE}/admin`);
    await page.locator('#admin-language').selectOption(lang);
    await page.locator('form:has(#admin-language) button[type="submit"]').click();
    await expect(page.locator('html')).toHaveAttribute('lang', lang);
    expect([...(await crawl(page, lang))].sort()).toEqual([...ADMIN_SCREENS].sort());
  });
}

test('a site in one language shows nothing about languages anywhere, cold and from the cache', async ({ page }) => {
  test.setTimeout(300_000);
  const urls = await publicPages(page, ONE);
  expect(urls).toContain(`${ONE}/every-block`);
  const sitemap = await (await page.request.get(`${ONE}/sitemap.xml`)).text();
  expect(sitemap, 'no alternates in the sitemap').not.toContain('xhtml:link');
  expect(await (await page.request.get(`${ONE}/llms.txt`)).text(), 'no language sections in llms.txt').not.toMatch(/Português|pt-PT/);
  await clearCache(page, ONE);
  const cold = new Map<string, string>();
  for (const pass of ['cold', 'from the cache']) {
    for (const url of urls) {
      const response = await page.goto(url);
      expect(response?.status(), `${url} ${pass}`).toBe(200);
      expect(response?.headers().vary ?? '', url).not.toContain('Accept-Language');
      const body = withoutNonce(await response?.text() ?? '');
      if (pass === 'cold') {
        cold.set(url, body);
        expect(await kept(page, ONE, new URL(url).pathname), `${url} is kept`).toBe(keepable(response));
        expect(keepable(response), `${url}: a site in one language keeps every page, its home page too`).toBe(true);
      } else {
        expect(body, `${url}: the same markup from the cache`).toBe(cold.get(url));
      }
      await expect(page.locator('link[rel="alternate"][hreflang]'), url).toHaveCount(0);
      await expect(page.locator('meta[property="og:locale:alternate"]'), url).toHaveCount(0);
      await expect(page.locator('[lang="pt-PT"], [hreflang="pt-PT"]'), `${url} has no language switcher`).toHaveCount(0);
      await expectNoViolations(page);
    }
  }
  // The removed language's addresses go to the same page in the site's language, from the cache too.
  for (const pass of ['cold', 'from the cache']) {
    const moved = await page.request.get(`${ONE}/pt-PT/every-block`, { maxRedirects: 0 });
    expect(moved.status(), pass).toBe(301);
    expect(moved.headers().location, pass).toMatch(/\/every-block$/);
  }
});

test('the security pages of the docs and their how-tos are accessible', async ({ page }) => {
  test.skip(DOCS === undefined, 'needs SIGHTPRESS_DOCS_URL, a build of the docs site');
  test.setTimeout(240_000);
  const base = (DOCS as string).replace(/\/$/, '');
  for (const path of ['/security/', '/security/operators/', '/security/report-a-vulnerability/', '/security/supported-versions/', '/security/scope/', '/how-to/keep-your-site-secure/', '/how-to/report-a-security-problem/']) {
    const response = await page.goto(`${base}${path}`);
    expect(response?.status(), path).toBe(200);
    await expect(page.locator('h1'), path).toHaveCount(1);
    await expectNoViolations(page);
    // Forced colours in light mode: with dark mode as well, axe reads every text of the docs theme with the colours
    // from before they were forced (in Chromium), which no visitor sees.
    await page.emulateMedia({ colorScheme: 'light', forcedColors: 'active' });
    await settle(page);
    expect((await new AxeBuilder({ page }).withTags(TAGS).analyze()).violations, `${path} in forced colours`).toEqual([]);
    await page.emulateMedia({ forcedColors: 'none' });
    await page.setViewportSize({ width: 320, height: 640 });
    await page.waitForLoadState('load');
    expect(await page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth), `${path} at 320px`).toBeLessThanOrEqual(0);
    await page.setViewportSize({ width: 1280, height: 720 });
  }
});

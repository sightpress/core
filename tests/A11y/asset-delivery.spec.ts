// Asset delivery (H-2.8, ADR-0100) on the demo site served through the skeleton's nginx. The a11y workflow makes it
// with `site:create --with-demo-content` in the skeleton's PHP container, for the domain 127.0.0.1, after the main
// run (a site replaces the skeleton's "No site configured" page), and runs this spec on its own:
// `npx playwright test -c playwright.skeleton.config.ts`. SIGHTPRESS_SKELETON_SITE_URL changes the address
// (default http://127.0.0.1:8080).
//
// Lighthouse 13 replaced the "render-blocking resources" and "text compression" audits with insights:
// - render-blocking-insight lists every stylesheet in <head>, so it can only pass with all CSS inlined. What it may
//   list here is the theme's own two versioned stylesheets, never a script, with a small estimated saving;
// - document-latency-insight checks the page itself is compressed; every other text response is checked here, as
//   the old audit did, from its Content-Encoding.
// The default theme has no build step: these pages are what any theme without one gets.
import { chromium, expect, test, type Page, type Response } from '@playwright/test';
import lighthouse from 'lighthouse';

const SITE = process.env.SIGHTPRESS_SKELETON_SITE_URL ?? 'http://127.0.0.1:8080';
const PAGES = ['/', '/every-block'];
const TEXT = /^(text\/|application\/(javascript|json|ld\+json|manifest\+json|xml|rss\+xml|atom\+xml)|image\/svg\+xml)/;
const YEAR = 'public, max-age=31536000, immutable';
/** Most a theme's stylesheets may hold up the first paint by, in Lighthouse's simulated mobile network. */
const RENDER_BLOCKING_BUDGET_MS = 300;

async function sameOriginResponses(page: Page, path: string): Promise<Response[]> {
  const responses: Response[] = [];
  page.on('response', (response) => {
    if (response.url().startsWith(SITE) && response.status() === 200) {
      responses.push(response);
    }
  });
  expect((await page.goto(`${SITE}${path}`))?.status()).toBe(200);
  await page.waitForLoadState('networkidle');

  return responses;
}

test('scripts never block rendering, and stylesheets and scripts are versioned and kept for a year', async ({ page }) => {
  for (const path of PAGES) {
    await page.goto(`${SITE}${path}`);
    const scripts = await page.locator('script[src]').evaluateAll((elements) =>
      elements.map((element) => ({ src: element.getAttribute('src') ?? '', defer: element.hasAttribute('defer'), async: element.hasAttribute('async'), module: element.getAttribute('type') === 'module' })),
    );
    expect(scripts.length, path).toBeGreaterThan(0);
    for (const script of scripts) {
      expect(script.defer || script.async || script.module, `${path}: ${script.src}`).toBe(true);
    }
    expect(await page.locator('link[rel="preload"]:not([as="font"]):not([as="image"])').count(), `${path}: only fonts and the LCP image are preloaded`).toBe(0);

    const assets = await page.locator('link[rel="stylesheet"], script[src]').evaluateAll((elements) =>
      elements.map((element) => element.getAttribute('href') ?? element.getAttribute('src') ?? ''),
    );
    for (const asset of new Set(assets)) {
      expect(asset, path).toMatch(/^\/assets\/.+\?v=[0-9a-f]+$/);
      const response = await page.request.get(`${SITE}${asset}`);
      expect(response.status(), asset).toBe(200);
      expect(response.headers()['cache-control'], asset).toBe(YEAR);
    }
  }
});

test('every text response is compressed', async ({ page }) => {
  for (const path of PAGES) {
    for (const response of await sameOriginResponses(page, path)) {
      const headers = await response.allHeaders();
      const type = headers['content-type'] ?? '';
      if (!TEXT.test(type) || (await response.body()).length < 1400) {
        continue;
      }
      expect(headers['content-encoding'], `${response.url()} (${type})`).toMatch(/^(gzip|br|zstd)$/);
      expect(headers['vary'] ?? '', response.url()).toContain('Accept-Encoding');
    }
  }
});

test('Lighthouse: no script blocks rendering and the page is compressed', async () => {
  test.setTimeout(180_000);
  const port = 9400 + test.info().workerIndex;
  const browser = await chromium.launch({ args: [`--remote-debugging-port=${port}`] });
  try {
    for (const path of PAGES) {
      const result = await lighthouse(`${SITE}${path}`, { port, onlyCategories: ['performance'], logLevel: 'error', output: 'json' });
      const audits = result?.lhr.audits ?? {};

      const blocking = audits['render-blocking-insight'];
      const items = ((blocking?.details as { items?: { url: string }[] } | undefined)?.items ?? []).map((item) => new URL(item.url));
      for (const url of items) {
        expect(url.origin + url.pathname, `${path}: only the theme's stylesheets may block rendering`).toMatch(/^.+\/assets\/(tokens\.css|css\/[^/]+\.css)$/);
        expect(url.searchParams.get('v'), `${path}: ${url}`).toMatch(/^[0-9a-f]+$/);
      }
      expect(blocking?.metricSavings?.FCP ?? 0, `${path}: estimated saving from render-blocking requests`).toBeLessThanOrEqual(RENDER_BLOCKING_BUDGET_MS);

      const latency = audits['document-latency-insight'];
      const checklist = (latency?.details as { items?: Record<string, { value: boolean }> } | undefined)?.items ?? {};
      expect(checklist.usesCompression?.value, `${path}: the page is compressed`).toBe(true);

      test.info().annotations.push({ type: 'performance', description: `${path}: ${Math.round((result?.lhr.categories.performance.score ?? 0) * 100)}` });
    }
  } finally {
    await browser.close();
  }
});

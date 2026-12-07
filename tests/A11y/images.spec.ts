// Pictures load in the right order and never move the page (H-2.6, ADR-0099), on a copy of the demo site
// (tests/A11y/demo, copy `images`): on every kind of public page, in Lighthouse's mobile and desktop settings, the
// page's main picture is never lazy-loaded and is fetched first, no picture is fetched much larger than it is shown
// (nor too small to be sharp), every picture has its size, and the layout shifts less than 0.1. Lighthouse 13 has no "offscreen images" audit any
// more, so the spec checks what it checked: a picture that isn't lazy-loaded must not lie mostly below the first
// screen (with the 200 px Lighthouse allowed).
import { chromium, expect, test } from '@playwright/test';
import lighthouse from 'lighthouse';
import desktopConfig from 'lighthouse/core/config/desktop-config.js';

const SITE = 'http://127.0.0.1:8040';

// One page of each kind the demo site has: the home page, a page with every kind of block (pictures, two heroes and a
// gallery), a page under it, the three standard layouts (the landing page opens with a hero), search results and the
// contact page.
const PAGES = ['/', '/every-block', '/every-block/under', '/landing-page', '/sidebar-page', '/full-width-page', '/search?q=block', '/contact'];

// Lighthouse's own screens: a phone (412 × 823) and a desktop (1350 × 940).
const SCREENS = [
  { name: 'mobile', width: 412, height: 823 },
  { name: 'desktop', width: 1350, height: 940 },
] as const;

const AUDITS = ['lcp-discovery-insight', 'image-delivery-insight', 'image-size-responsive', 'unsized-images', 'cumulative-layout-shift'];

type Details = { items?: Array<{ url?: string; items?: Record<string, { label: string; value: boolean }>; subItems?: { items: Array<{ reason?: string }> } }> };

test.beforeAll(async ({ request }) => {
  test.setTimeout(240_000);
  await request.get(`${SITE}/_test/reset`, { timeout: 240_000 });
});

test('no picture that loads at once lies below the first screen', async ({ page }) => {
  test.setTimeout(120_000);
  for (const screen of SCREENS) {
    await page.setViewportSize({ width: screen.width, height: screen.height });
    for (const path of PAGES) {
      expect((await page.goto(`${SITE}${path}`))?.status(), path).toBe(200);
      const offscreen = await page.locator('img').evaluateAll((images) => images
        .filter((image) => image.getAttribute('loading') !== 'lazy')
        .filter((image) => {
          const box = image.getBoundingClientRect();
          const visible = Math.max(0, Math.min(box.bottom, window.innerHeight + 200) - Math.max(box.top, 0));
          return box.height > 0 && visible / box.height < 0.25;
        })
        .map((image) => image.outerHTML.slice(0, 160)));
      expect(offscreen, `${screen.name} ${path}`).toEqual([]);
      const unsized = await page.locator('img:not([width][height])').count();
      expect(unsized, `${screen.name} ${path}: pictures without width and height`).toBe(0);
    }
  }
});

test('Lighthouse finds no lazy main picture, no oversized picture and no layout shift', async () => {
  test.setTimeout(600_000);
  const port = 9350 + test.info().workerIndex;
  const browser = await chromium.launch({ args: [`--remote-debugging-port=${port}`] });
  try {
    for (const screen of SCREENS) {
      for (const path of PAGES) {
        const flags = { port, onlyAudits: AUDITS, logLevel: 'error' as const, output: 'json' as const };
        const result = screen.name === 'desktop' ? await lighthouse(`${SITE}${path}`, flags, desktopConfig) : await lighthouse(`${SITE}${path}`, flags);
        const audits = result?.lhr.audits ?? {};
        const where = `${screen.name} ${path}`;

        // "LCP request discovery": the main picture is never lazy-loaded and has fetchpriority=high.
        const discovery = audits['lcp-discovery-insight'];
        const checks = ((discovery?.details as Details | undefined)?.items ?? []).flatMap((item) => Object.values(item.items ?? {}));
        expect(checks.filter((check) => !check.value).map((check) => check.label), `${where}: the main picture`).toEqual([]);

        // "Improve image delivery": nothing bigger than it is shown ("properly size images"). Other formats (WebP,
        // AVIF) are left for later (ADR-0099), so only the size counts here.
        const delivery = (audits['image-delivery-insight']?.details as Details | undefined)?.items ?? [];
        const oversized = delivery.filter((item) => (item.subItems?.items ?? []).some((sub) => sub.reason?.includes('larger than it needs to be'))).map((item) => item.url);
        expect(oversized, `${where}: pictures larger than they are shown`).toEqual([]);

        // Nor so small that it looks blurred: `sizes` may round down to the next smaller copy (ADR-0099).
        expect(audits['image-size-responsive']?.score ?? 1, `${where}: pictures with too few pixels`).toBe(1);
        expect(audits['unsized-images']?.score ?? 1, `${where}: pictures without a size`).toBe(1);
        expect(audits['cumulative-layout-shift']?.numericValue ?? 1, `${where}: layout shift`).toBeLessThan(0.1);
      }
    }
  } finally {
    await browser.close();
  }
});

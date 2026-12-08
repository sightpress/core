// Lighthouse budgets (H-2.7, ADR-0096): every kind of public page of the demo site, served by the skeleton's nginx
// as an operator runs it, in Lighthouse's mobile and desktop settings. Each page runs three times per screen and the
// median run (Lighthouse's own choice) must meet the budgets: performance at least 90, accessibility and SEO 100,
// best practices at least 95; LCP under 2.5 s, CLS under 0.1 and Total Blocking Time under 200 ms, which stands in
// for INP in a lab run (gap 9: INP needs real interactions, see interaction-timing.spec.ts); and a budget per kind of
// file the page downloads.
//
// The a11y workflow runs it after the main scan with `npx playwright test -c playwright.skeleton.config.ts`, on the
// demo site it makes for 127.0.0.1 (SIGHTPRESS_SKELETON_SITE_URL changes the address). Each page's median report
// (JSON and HTML) and a summary of every page go to test-results/lighthouse/, which the workflow uploads.
//
// Raising a budget needs a reason in the PR and a note in ADR-0096.
import { chromium, expect, test } from '@playwright/test';
import { mkdirSync, writeFileSync } from 'node:fs';
import lighthouse from 'lighthouse';
import desktopConfig from 'lighthouse/core/config/desktop-config.js';
import { computeMedianRun } from 'lighthouse/core/lib/median-run.js';

const SITE = process.env.SIGHTPRESS_SKELETON_SITE_URL ?? 'http://127.0.0.1:8080';
const OUT = 'test-results/lighthouse';
const RUNS = 3;

// One page of each kind the demo site has: the home page, a page with every kind of block (pictures, two heroes, a
// gallery, code, tables), a page under it, the three standard layouts, search results and the contact form.
const PAGES = ['/', '/every-block', '/every-block/under', '/landing-page', '/sidebar-page', '/full-width-page', '/search?q=block', '/contact'];

const SCREENS = ['mobile', 'desktop'] as const;

/** Lowest scores (0 to 100) of each category. */
const SCORES = { performance: 90, accessibility: 100, 'best-practices': 95, seo: 100 } as const;

/**
 * SEO audits a page may fail on purpose: search results ask search engines not to index them (`noindex, follow`) and
 * have no description of their own. Every other SEO audit must still pass there.
 */
const SEO_EXCEPTIONS: Record<string, string[]> = { '/search?q=block': ['is-crawlable', 'meta-description'] };

/** Highest values of the lab metrics. */
const METRICS = {
  'largest-contentful-paint': { most: 2500, unit: 'ms' },
  'cumulative-layout-shift': { most: 0.1, unit: '' },
  'total-blocking-time': { most: 200, unit: 'ms' },
} as const;

/**
 * Most bytes (as sent, so compressed) a page may download of each kind, in KB: about three times what the default
 * theme's largest page, the one with every block, downloads (8 KB of HTML, 13 KB of CSS, 8 KB of scripts, 35 KB of
 * pictures, no font), with room for a theme's own fonts. A picture of 2 MB never fits (the canary of H-2.7).
 */
const RESOURCES = {
  document: 30,
  stylesheet: 40,
  script: 30,
  font: 150,
  image: 300,
  total: 500,
} as const;

type Lhr = {
  categories: Record<string, { score: number | null; auditRefs: Array<{ id: string; weight: number }> }>;
  audits: Record<string, { score: number | null; numericValue?: number; details?: { items?: Array<{ resourceType?: string; transferSize?: number }> } }>;
};

const summary: Array<Record<string, string | number>> = [];

test.describe.configure({ mode: 'serial' });

test.afterAll(() => {
  mkdirSync(OUT, { recursive: true });
  writeFileSync(`${OUT}/summary.json`, JSON.stringify(summary, null, 2) + '\n');
  const columns = Object.keys(summary[0] ?? {});
  const table = [`| ${columns.join(' | ')} |`, `|${columns.map(() => '---').join('|')}|`, ...summary.map((row) => `| ${columns.map((column) => row[column]).join(' | ')} |`)];
  writeFileSync(`${OUT}/summary.md`, table.join('\n') + '\n');
});

for (const screen of SCREENS) {
  test(`Lighthouse budgets on every kind of page, ${screen}`, async () => {
    test.setTimeout(900_000);
    const port = 9450 + test.info().workerIndex;
    const browser = await chromium.launch({ args: [`--remote-debugging-port=${port}`] });
    const failures: string[] = [];
    try {
      for (const path of PAGES) {
        const runs: Array<{ lhr: Lhr; report: string[] }> = [];
        for (let run = 0; run < RUNS; ++run) {
          const flags = { port, logLevel: 'error' as const, output: ['json', 'html'] as ('json' | 'html')[] };
          const result = screen === 'desktop' ? await lighthouse(`${SITE}${path}`, flags, desktopConfig) : await lighthouse(`${SITE}${path}`, flags);
          expect(result, `${screen} ${path}`).toBeDefined();
          runs.push({ lhr: result!.lhr as unknown as Lhr, report: result!.report as string[] });
        }
        const median = computeMedianRun(runs.map((run) => run.lhr) as never) as unknown as Lhr;
        const chosen = runs.find((run) => run.lhr === median) ?? runs[0];
        const name = `${screen}-${path.replace(/[^a-z0-9]+/gi, '-').replace(/^-|-$/g, '') || 'home'}`;
        mkdirSync(OUT, { recursive: true });
        writeFileSync(`${OUT}/${name}.json`, chosen.report[0]);
        writeFileSync(`${OUT}/${name}.html`, chosen.report[1]);

        const where = `${screen} ${path}`;
        const row: Record<string, string | number> = { screen, page: path };
        for (const [category, least] of Object.entries(SCORES)) {
          const score = Math.round((median.categories[category]?.score ?? 0) * 100);
          row[category] = score;
          const allowed = category === 'seo' ? (SEO_EXCEPTIONS[path] ?? []) : [];
          if (allowed.length > 0) {
            const failed = (median.categories[category]?.auditRefs ?? [])
              .filter((ref) => ref.weight > 0 && !allowed.includes(ref.id) && (median.audits[ref.id]?.score ?? 1) < 1)
              .map((ref) => ref.id);
            if (failed.length > 0) {
              failures.push(`${where}: ${category} audits ${failed.join(', ')} fail`);
            }
          } else if (score < least) {
            failures.push(`${where}: ${category} ${score}, at least ${least}`);
          }
        }
        for (const [audit, { most, unit }] of Object.entries(METRICS)) {
          const value = median.audits[audit]?.numericValue ?? Infinity;
          row[audit] = Math.round(value * (unit === '' ? 1000 : 1)) / (unit === '' ? 1000 : 1);
          if (value >= most) {
            failures.push(`${where}: ${audit} ${row[audit]}${unit}, under ${most}${unit}`);
          }
        }
        const sizes = new Map((median.audits['resource-summary']?.details?.items ?? []).map((item) => [item.resourceType ?? '', item.transferSize ?? 0]));
        for (const [kind, kb] of Object.entries(RESOURCES)) {
          const size = Math.round((sizes.get(kind) ?? 0) / 1024);
          row[`${kind} KB`] = size;
          if (size > kb) {
            failures.push(`${where}: ${kind} ${size} KB, at most ${kb} KB`);
          }
        }
        summary.push(row);
      }
    } finally {
      await browser.close();
    }
    expect(failures, 'Lighthouse budgets (ADR-0096)').toEqual([]);
  });
}

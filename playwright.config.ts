// Accessibility tests: Playwright drives the browser and axe-core checks every page against WCAG 2.2 AA.
// They need a running skeleton: `docker compose up` in ../skeleton, then `composer a11y` here.
// SIGHTPRESS_BASE_URL changes the address (default http://localhost:8080).
// The component gallery (tests/A11y/gallery) and real sites for the sign-in pages (tests/A11y/sign-in), the content
// blocks (tests/A11y/blocks), the admin panel (tests/A11y/admin) and the demo site the crawl checks (tests/A11y/demo,
// made with site:create --with-demo-content; a second copy runs the journeys of journeys.spec.ts) run on PHP's
// built-in web server; Playwright starts them. asset-delivery.spec.ts runs on its own (playwright.skeleton.config.ts).
import { defineConfig, devices } from '@playwright/test';

export default defineConfig({
  testDir: './tests/A11y',
  // Needs a site made in the skeleton, which would replace its "No site configured" page: run it afterwards with
  // playwright.skeleton.config.ts (see .github/workflows/a11y.yml).
  testIgnore: ['**/asset-delivery.spec.ts', '**/lighthouse-budgets.spec.ts'],
  forbidOnly: !!process.env.CI,
  retries: 0,
  reporter: process.env.CI ? [['list'], ['html', { open: 'never' }]] : 'list',
  use: {
    baseURL: process.env.SIGHTPRESS_BASE_URL ?? 'http://localhost:8080',
    trace: 'retain-on-failure',
  },
  webServer: [
    {
      command: 'php -S 127.0.0.1:8099 tests/A11y/gallery/index.php',
      url: 'http://127.0.0.1:8099/form',
      reuseExistingServer: !process.env.CI,
      stdout: 'ignore',
      stderr: 'ignore',
    },
    {
      command: 'php -S 127.0.0.1:8098 tests/A11y/sign-in/index.php',
      url: 'http://127.0.0.1:8098/login',
      reuseExistingServer: !process.env.CI,
      stdout: 'ignore',
      stderr: 'ignore',
    },
    {
      command: 'php -S 127.0.0.1:8097 tests/A11y/blocks/index.php',
      url: 'http://127.0.0.1:8097/visit',
      reuseExistingServer: !process.env.CI,
      stdout: 'ignore',
      stderr: 'ignore',
    },
    {
      command: 'php -S 127.0.0.1:8087 tests/A11y/demo/index.php',
      url: 'http://127.0.0.1:8087/',
      reuseExistingServer: !process.env.CI,
      stdout: 'ignore',
      stderr: 'ignore',
    },
    // A copy of the demo site for site search (search.spec.ts), so its rate limit never touches the other specs.
    {
      command: 'SIGHTPRESS_A11Y_SITE=search php -S 127.0.0.1:8074 tests/A11y/demo/index.php',
      url: 'http://127.0.0.1:8074/',
      reuseExistingServer: !process.env.CI,
      stdout: 'ignore',
      stderr: 'ignore',
    },
    // A members-only copy of the demo site, for the crawl (crawl.spec.ts): nothing is reachable or indexable signed out.
    {
      command: 'SIGHTPRESS_A11Y_SITE=members php -S 127.0.0.1:8073 tests/A11y/demo/index.php',
      url: 'http://127.0.0.1:8073/robots.txt',
      reuseExistingServer: !process.env.CI,
      stdout: 'ignore',
      stderr: 'ignore',
    },
    // Demo copies for the M3 crawl (crawl-themes-storage.spec.ts): one on a second theme, one with its files in the
    // skeleton's MinIO and a CDN address.
    ...Object.entries({ themed: 8064, cloud: 8063 }).map(([copy, port]) => ({
      command: `SIGHTPRESS_A11Y_SITE=${copy} php -S 127.0.0.1:${port} tests/A11y/demo/index.php`,
      url: `http://127.0.0.1:${port}/robots.txt`,
      reuseExistingServer: !process.env.CI,
      timeout: 180_000,
      stdout: 'ignore' as const,
      stderr: 'ignore' as const,
    })),
    // The themes and media journeys (journeys-themes-media.spec.ts). Several workers, because the page keeps asking
    // about an upload while the scheduler checks it; no opcode cache, because the journey rewrites the site registry.
    {
      command: 'SIGHTPRESS_A11Y_SITE=mediajourney PHP_CLI_SERVER_WORKERS=4 php -d opcache.enable_cli=0 -d opcache.enable=0 -S 127.0.0.1:8062 tests/A11y/demo/index.php',
      url: 'http://127.0.0.1:8062/robots.txt',
      reuseExistingServer: !process.env.CI,
      timeout: 180_000,
      stdout: 'ignore',
      stderr: 'ignore',
    },
    // A copy of the demo site for the M4 blocks (blocks-m4.spec.ts): the embed must load nothing from its provider
    // before the reader asks, and the list of pages must never show the members-only page.
    {
      command: 'SIGHTPRESS_A11Y_SITE=embeds php -S 127.0.0.1:8056 tests/A11y/demo/index.php',
      url: 'http://127.0.0.1:8056/robots.txt',
      reuseExistingServer: !process.env.CI,
      timeout: 180_000,
      stdout: 'ignore',
      stderr: 'ignore',
    },
    // A copy of the demo site for the M5 blocks (blocks-m5.spec.ts), whose settings the spec changes.
    {
      command: 'SIGHTPRESS_A11Y_SITE=blocks5 php -S 127.0.0.1:8049 tests/A11y/demo/index.php',
      url: 'http://127.0.0.1:8049/robots.txt',
      reuseExistingServer: !process.env.CI,
      timeout: 180_000,
      stdout: 'ignore',
      stderr: 'ignore',
    },
    // Two copies of the demo site for M4 (Q-1, Q-2): a tenant with external modules, a custom role, a members-only
    // site with domain registration and text messages through a pretend provider. `extended` for the crawl
    // (crawl-m4.spec.ts), `extjourney` for the journeys (journeys-m4.spec.ts). No opcode cache, because the journey
    // installs and removes a package.
    ...Object.entries({ extended: 8055, extjourney: 8054 }).map(([copy, port]) => ({
      command: `SIGHTPRESS_A11Y_SITE=${copy} php -d opcache.enable_cli=0 -d opcache.enable=0 -S 127.0.0.1:${port} tests/A11y/demo/index.php`,
      url: `http://127.0.0.1:${port}/robots.txt`,
      reuseExistingServer: !process.env.CI,
      timeout: 180_000,
      stdout: 'ignore' as const,
      stderr: 'ignore' as const,
    })),
    // Three copies of the demo site for 0.6 (Q-1, Q-2): `sixcrawl` (in en-GB and fr) for the crawl (crawl-0-6.spec.ts),
    // `sixjourney` (in en-GB and fr-CA) for the journeys (journeys-0-6.spec.ts), and `onelocale`, made in two languages
    // and turned to one. No opcode cache, because the journeys change the site registry.
    ...Object.entries({ sixcrawl: 8047, sixjourney: 8046, onelocale: 8045 }).map(([copy, port]) => ({
      command: `SIGHTPRESS_A11Y_SITE=${copy} php -d opcache.enable_cli=0 -d opcache.enable=0 -S 127.0.0.1:${port} tests/A11y/demo/index.php`,
      url: `http://127.0.0.1:${port}/robots.txt`,
      reuseExistingServer: !process.env.CI,
      timeout: 300_000,
      stdout: 'ignore' as const,
      stderr: 'ignore' as const,
    })),
    // Three copies of the demo site for 0.7 (Q-1, Q-2), set up like the 0.6 ones: `sevencrawl` (in en-GB and de) for
    // the crawl (crawl-0-7.spec.ts), `sevenjourney` (in en-GB and es) for the journeys (journeys-0-7.spec.ts), and
    // `sevenone`, made in two languages and turned to one. No opcode cache, as for the 0.6 copies.
    ...Object.entries({ sevencrawl: 8043, sevenjourney: 8041, sevenone: 8042 }).map(([copy, port]) => ({
      command: `SIGHTPRESS_A11Y_SITE=${copy} php -d opcache.enable_cli=0 -d opcache.enable=0 -S 127.0.0.1:${port} tests/A11y/demo/index.php`,
      url: `http://127.0.0.1:${port}/robots.txt`,
      reuseExistingServer: !process.env.CI,
      timeout: 300_000,
      stdout: 'ignore' as const,
      stderr: 'ignore' as const,
    })),
    // A copy of the demo site for the pictures (images.spec.ts): Lighthouse measures it, so no other spec may load it.
    {
      command: 'SIGHTPRESS_A11Y_SITE=images php -S 127.0.0.1:8040 tests/A11y/demo/index.php',
      url: 'http://127.0.0.1:8040/robots.txt',
      reuseExistingServer: !process.env.CI,
      timeout: 180_000,
      stdout: 'ignore',
      stderr: 'ignore',
    },
    // A second copy of the demo site, with its test mailbox, for the journeys from start to finish (journeys.spec.ts).
    {
      command: 'SIGHTPRESS_A11Y_SITE=journeys php -S 127.0.0.1:8086 tests/A11y/demo/index.php',
      url: 'http://127.0.0.1:8086/',
      reuseExistingServer: !process.env.CI,
      stdout: 'ignore',
      stderr: 'ignore',
    },
    {
      command: 'php -S 127.0.0.1:8091 tests/A11y/starter/index.php',
      url: 'http://127.0.0.1:8091/',
      reuseExistingServer: !process.env.CI,
      stdout: 'ignore',
      stderr: 'ignore',
    },
    // A second copy of the starter site, also in Portuguese and Hebrew, for the translations (translations.spec.ts).
    {
      command: 'SIGHTPRESS_A11Y_SITE=translated php -S 127.0.0.1:8084 tests/A11y/starter/index.php',
      url: 'http://127.0.0.1:8084/',
      reuseExistingServer: !process.env.CI,
      stdout: 'ignore',
      stderr: 'ignore',
    },
    // A copy of the starter site in maintenance mode (H-4.2, maintenance.spec.ts): every address answers 503.
    {
      command: 'SIGHTPRESS_A11Y_SITE=maintenance php -S 127.0.0.1:8035 tests/A11y/starter/index.php',
      url: 'http://127.0.0.1:8035/_test/ready',
      reuseExistingServer: !process.env.CI,
      stdout: 'ignore',
      stderr: 'ignore',
    },
    // How fast the public site answers interactions (H-2.7, interaction-timing.spec.ts): a copy of the demo site.
    {
      command: 'SIGHTPRESS_A11Y_SITE=publictiming php -S 127.0.0.1:8036 tests/A11y/demo/index.php',
      url: 'http://127.0.0.1:8036/',
      reuseExistingServer: !process.env.CI,
      stdout: 'ignore',
      stderr: 'ignore',
    },
    // The admin at scale (H-2.9): a page of 200 blocks has more fields than PHP's default max_input_vars (1000) takes,
    // so this copy runs with the skeleton's 5000, as a real server does.
    {
      command: 'SIGHTPRESS_A11Y_SITE=scale php -d max_input_vars=5000 -S 127.0.0.1:8038 tests/A11y/admin/index.php',
      url: 'http://127.0.0.1:8038/login',
      reuseExistingServer: !process.env.CI,
      stdout: 'ignore',
      stderr: 'ignore',
    },
    // One copy of the admin test site per spec file (tests/A11y/support/admin-site.ts), so specs never reset each
    // other's site.
    ...Object.entries({ admin: 8096, account: 8095, people: 8094, media: 8093, menus: 8092, pages: 8089, settings: 8088, languages: 8085, operations: 8083, revisions: 8082, schedule: 8081, signup: 8079, visibility: 8078, menuentries: 8077, profile: 8076, features: 8075, analytics: 8072, assistant: 8071, translate: 8070, appearance: 8069, limits: 8068, provisioning: 8067, chunked: 8066, captions: 8065, roles: 8061, domains: 8060, phone: 8059, phonesignin: 8058, twostep: 8057, privacy: 8053, yourdata: 8052, deletion: 8051, blocktypes: 8050, regions: 8048, pageeditors: 8044, performance: 8039, timing: 8037 }).map(([copy, port]) => ({
      command: `SIGHTPRESS_A11Y_SITE=${copy} php -S 127.0.0.1:${port} tests/A11y/admin/index.php`,
      url: `http://127.0.0.1:${port}/login`,
      reuseExistingServer: !process.env.CI,
      stdout: 'ignore' as const,
      stderr: 'ignore' as const,
    })),
  ],
  projects: [
    { name: 'chromium', use: { ...devices['Desktop Chrome'] } },
  ],
});

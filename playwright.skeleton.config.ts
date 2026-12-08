// Asset delivery and the Lighthouse budgets through the skeleton's nginx (tests/A11y/asset-delivery.spec.ts,
// tests/A11y/lighthouse-budgets.spec.ts): run after a demo site has been made in the skeleton for 127.0.0.1 (see
// .github/workflows/a11y.yml), with `npx playwright test -c playwright.skeleton.config.ts`. It needs none of the PHP
// test sites the main config starts.
import config from './playwright.config';
import { defineConfig } from '@playwright/test';

export default defineConfig({
  ...config,
  testIgnore: undefined,
  testMatch: ['**/asset-delivery.spec.ts', '**/lighthouse-budgets.spec.ts'],
  webServer: undefined,
});

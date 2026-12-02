// The admin panel in its languages and regions (I-6, I-7), drafts included, as a reviewer sees them: the language select groups the regions
// under their language and gives each its own `lang`, it works by keyboard, and no screen is wider than 320 px or has
// axe violations in the region's wording.
import { expect, test } from '@playwright/test';
import { ADMIN_SITES, expectNoViolations, signIn } from './support/admin-site';

const SITE = ADMIN_SITES.regions;

const REGIONS = ['pt-BR', 'es-AR', 'de-DE', 'fr-CA', 'it-IT'];

const SCREENS = [
  '/admin', '/admin/pages', '/admin/pages/new', '/admin/media', '/admin/menus', '/admin/users', '/admin/users/invite', '/admin/roles',
  '/admin/roles/new', '/admin/appearance', '/admin/settings', '/admin/settings/languages', '/admin/settings/privacy',
  '/admin/settings/security', '/admin/settings/sign-up', '/admin/features', '/admin/audit', '/admin/redirects', '/account', '/account/data',
];

test.beforeEach(async ({ request }) => {
  await request.get(`${SITE}/_test/reset`);
});

test('the languages are grouped, each in its own language, and change by keyboard', async ({ page }) => {
  await signIn(page, SITE, 'ada@example.org', '/admin/pages');
  const language = page.getByLabel('Language', { exact: true });
  await expect(language.locator('optgroup[label="Português"]')).toHaveAttribute('lang', 'pt');
  await expect(language.locator('optgroup[label="Português"] option')).toHaveText(['Português (Brasil)', 'Português europeu']);
  for (const option of await language.locator('option').all()) {
    expect(await option.getAttribute('lang')).toBe(await option.getAttribute('value'));
  }
  await expectNoViolations(page);

  await language.focus();
  await language.selectOption('pt-BR');
  await page.keyboard.press('Tab');
  await page.keyboard.press('Enter');
  await expect(page.locator('html')).toHaveAttribute('lang', 'pt-BR');
  await expect(page.getByRole('status')).toContainText('Português (Brasil)');
  await expect(page.getByRole('link', { name: 'Mídia' })).toBeVisible();
});

for (const region of REGIONS) {
  test(`the screens reflow at 320px and pass axe in ${region}`, async ({ page }) => {
    test.setTimeout(240_000);
    await signIn(page, SITE, 'ada@example.org', '/admin');
    await page.getByLabel('Language', { exact: true }).selectOption(region);
    await page.getByRole('button', { name: 'Change language' }).click();
    await expect(page.locator('html')).toHaveAttribute('lang', region);
    for (const screen of SCREENS) {
      await page.setViewportSize({ width: 1280, height: 800 });
      expect((await page.goto(`${SITE}${screen}`))?.status(), screen).toBe(200);
      await expect(page.locator('html'), screen).toHaveAttribute('lang', region);
      await expectNoViolations(page);
      await page.setViewportSize({ width: 320, height: 640 });
      const wide = await page.evaluate(() => document.documentElement.scrollWidth);
      expect(wide, `${screen} in ${region}`).toBeLessThanOrEqual(320);
    }
  });
}

// Settings → Privacy (GD-2) on the admin test site: an admin chooses how long each kind of personal data is kept,
// by keyboard, and hears that it was saved; every choice says what it does. No axe violations in light and dark
// mode, in forced colours and at 320px; an editor can't open it.
import { expect, test } from '@playwright/test';
import { ADMIN_SITES, expectNoViolations, signIn } from './support/admin-site';

const SITE = ADMIN_SITES.privacy;

test.beforeEach(async ({ request }) => {
  await request.get(`${SITE}/_test/reset`);
});

test('an admin chooses how long text messages are kept, by keyboard', async ({ page }) => {
  await signIn(page, SITE, 'ada@example.org', '/admin/settings');
  await page.getByRole('navigation', { name: 'Admin' }).getByRole('link', { name: 'Privacy' }).click();

  await expect(page).toHaveTitle('Privacy - Admin - Riverside Library');
  await expect(page.getByRole('heading', { level: 2, name: 'How long personal data is kept' })).toBeVisible();
  const sms = page.getByLabel('Text messages sent');
  await expect(sms).toHaveAccessibleDescription('The record of each text message, with its text and the masked number, is deleted after this.');
  await expect(sms.locator('option:checked')).toHaveText('90 days (suggested)');
  await expectNoViolations(page);

  await sms.focus();
  await sms.selectOption('30');
  await page.getByRole('button', { name: 'Save', exact: true }).focus();
  await page.keyboard.press('Enter');

  await expect(page.getByRole('status')).toHaveText('How long personal data is kept has been saved. Older records are deleted within a day.');
  await expect(page.getByLabel('Text messages sent').locator('option:checked')).toHaveText('30 days');

  for (const scheme of ['dark', 'light'] as const) {
    await page.emulateMedia({ colorScheme: scheme });
    await expectNoViolations(page);
  }
  await page.emulateMedia({ forcedColors: 'active' });
  await expectNoViolations(page);
  await page.emulateMedia({ forcedColors: 'none' });
  await page.setViewportSize({ width: 320, height: 640 });
  await expectNoViolations(page);
  expect(await page.evaluate(() => document.documentElement.scrollWidth)).toBeLessThanOrEqual(320);
});

test('an admin chooses the Privacy Policy page by keyboard', async ({ page }) => {
  await signIn(page, SITE, 'ada@example.org', '/admin/settings/privacy');
  const policy = page.getByLabel('Privacy Policy page');
  await policy.focus();
  await policy.selectOption({ index: 1 });
  await page.getByRole('button', { name: 'Save the Privacy Policy page' }).focus();
  await page.keyboard.press('Enter');
  await expect(page.getByRole('status')).toHaveText('The Privacy Policy page has been saved. Forms that ask for personal data link to it.');
  await expectNoViolations(page);
});

test('an admin reviews the policy by keyboard, and it changes only when they save it', async ({ page, request }) => {
  await request.get(`${SITE}/_test/starter`);
  await signIn(page, SITE, 'ada@example.org', '/admin/settings/privacy');
  await page.getByLabel('Audit log').selectOption('36');
  await page.getByRole('button', { name: 'Save', exact: true }).click();
  await page.goto(`${SITE}/admin`);
  await expect(page.getByRole('heading', { name: 'The Privacy Policy needs a review' })).toBeVisible();
  await expectNoViolations(page);
  await page.getByRole('link', { name: 'Review the Privacy Policy' }).focus();
  await page.keyboard.press('Enter');
  await expect(page.getByRole('heading', { level: 1 })).toHaveText('Review the Privacy Policy');
  await expect(page.getByText('Changed: The audit log')).toBeVisible();
  await expectNoViolations(page);
  await page.emulateMedia({ colorScheme: 'dark' });
  await expectNoViolations(page);
  await page.emulateMedia({ colorScheme: 'light', forcedColors: 'active' });
  await expectNoViolations(page);
  await page.emulateMedia({ forcedColors: 'none' });
  await page.setViewportSize({ width: 320, height: 640 });
  expect(await page.evaluate(() => document.documentElement.scrollWidth)).toBeLessThanOrEqual(320);
  await page.setViewportSize({ width: 1280, height: 720 });

  await page.getByRole('button', { name: 'Put the text below in the page’s history, to compare it' }).focus();
  await page.keyboard.press('Enter');
  await expect(page.getByRole('status')).toContainText('Visitors don’t see it');
  await expectNoViolations(page);
  await page.goto(`${SITE}/privacy`);
  await expect(page.locator('main')).not.toContainText('36 months');
});

test('the record of processing has accessible tables and a CSV file', async ({ page }) => {
  await signIn(page, SITE, 'ada@example.org', '/admin/settings/privacy/record');
  await expect(page.getByRole('table', { name: 'What is kept' }).getByRole('rowheader', { name: 'Your account' })).toBeVisible();
  await expectNoViolations(page);
  await page.emulateMedia({ forcedColors: 'active' });
  await expectNoViolations(page);
  await page.emulateMedia({ forcedColors: 'none' });
  await page.setViewportSize({ width: 320, height: 640 });
  await expectNoViolations(page);
  expect(await page.evaluate(() => document.documentElement.scrollWidth)).toBeLessThanOrEqual(320);
  const download = page.waitForEvent('download');
  await page.getByRole('link', { name: 'Download the record as a CSV file' }).click();
  expect((await download).suggestedFilename()).toMatch(/^record-of-processing-.*\.csv$/);
});

test('an editor can\'t open it', async ({ page }) => {
  await signIn(page, SITE, 'bea@example.org', '/admin/settings/privacy');

  await expect(page.getByRole('heading', { level: 1 })).not.toHaveText('Privacy');
});

test.describe('without JavaScript', () => {
  test.use({ javaScriptEnabled: false });

  test('the choices are saved with a plain form', async ({ page }) => {
    await signIn(page, SITE, 'ada@example.org', '/admin/settings/privacy');
    await page.getByLabel('Audit log').selectOption('36');
    await page.getByRole('button', { name: 'Save', exact: true }).click();

    await expect(page.getByRole('status')).toHaveText('How long personal data is kept has been saved. Older records are deleted within a day.');
    await expect(page.getByLabel('Audit log').locator('option:checked')).toHaveText('36 months');
  });
});

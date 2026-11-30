// Deleting an account (GD-4) on the admin test site: someone deletes theirs with the keyboard alone, gets an email
// without a link and keeps it by signing in; after the waiting time it is gone and shows as "Former user"; an admin
// deletes someone's account. No axe violations in light and dark mode, in forced colours and at 320px.
import { expect, test, type Page } from '@playwright/test';
import { ADMIN_SITES, PASSWORD, expectNoViolations, signIn } from './support/admin-site';

const SITE = ADMIN_SITES.deletion;

test.beforeEach(async ({ request }) => {
  await request.get(`${SITE}/_test/reset`);
});

async function checkEverywhere(page: Page): Promise<void> {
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
  await page.setViewportSize({ width: 1280, height: 720 });
}

test('someone deletes their account by keyboard and keeps it by signing in', async ({ page, request }) => {
  await signIn(page, SITE, 'bea@example.org', '/account');
  await page.getByRole('link', { name: 'Delete your account' }).focus();
  await page.keyboard.press('Enter');
  await expect(page.getByRole('heading', { level: 1 })).toHaveText('Delete your account');
  await expect(page.getByRole('heading', { level: 2, name: 'What is deleted' })).toBeVisible();
  await checkEverywhere(page);

  await page.getByRole('button', { name: 'Delete my account' }).focus();
  await page.keyboard.press('Enter');
  await page.waitForLoadState('load');
  await expect(page.locator('#delete-account-errors')).toBeFocused();
  await expectNoViolations(page);

  await page.getByLabel('Current password').focus();
  await page.keyboard.type(PASSWORD);
  await page.keyboard.press('Enter');
  await expect(page).toHaveURL(`${SITE}/login`);
  await expect(page.getByRole('status')).toContainText('It will be deleted in 7 days. To keep it, sign in before then.');
  await expectNoViolations(page);
  const mail = await (await request.get(`${SITE}/_test/mail?to=bea@example.org`)).json() as { subject: string; text: string };
  expect(mail.subject).toBe('Your account on Riverside Library will be deleted');
  expect(mail.text).not.toContain('http');

  await page.getByLabel('Email address').fill('bea@example.org');
  await page.getByLabel('Password', { exact: true }).fill(PASSWORD);
  await page.keyboard.press('Enter');
  await expect(page).not.toHaveURL(/\/login/);
  await page.waitForLoadState('load');
  await page.goto(`${SITE}/account`);
  await expect(page.getByRole('heading', { level: 1 })).toHaveText('My account');
});

test('after the waiting time the account is gone', async ({ page, request }) => {
  await signIn(page, SITE, 'bea@example.org', '/account/delete');
  await page.getByLabel('Current password').fill(PASSWORD);
  await page.getByRole('button', { name: 'Delete my account' }).click();
  await expect(page).toHaveURL(`${SITE}/login`);
  await request.get(`${SITE}/_test/privacy?days=8`);

  await page.getByLabel('Email address').fill('bea@example.org');
  await page.getByLabel('Password', { exact: true }).fill(PASSWORD);
  await page.keyboard.press('Enter');
  await page.waitForLoadState('load');
  await expect(page.locator('#sign-in-errors')).toBeVisible();
});

test('an admin deletes an account by keyboard', async ({ page }) => {
  await signIn(page, SITE, 'ada@example.org', '/admin/users');
  await page.getByRole('link', { name: /Bea/ }).first().click();
  await page.getByRole('link', { name: /^Data the site keeps about/ }).click();
  await page.getByRole('link', { name: /^See what is deleted and delete the account of Bea/ }).focus();
  await page.keyboard.press('Enter');
  await expect(page.getByRole('heading', { level: 1 })).toHaveText(/^Delete the account of Bea/);
  await expect(page.getByRole('checkbox')).not.toBeChecked();
  await checkEverywhere(page);

  await page.getByRole('button', { name: 'Delete this account' }).focus();
  await page.keyboard.press('Enter');
  await page.waitForLoadState('load');
  await expect(page.locator('#delete-user-errors')).toContainText('Tick the box to say that you want to delete this account');
  await expectNoViolations(page);

  await page.getByRole('checkbox').focus();
  await page.keyboard.press('Space');
  await page.getByRole('button', { name: 'Delete this account' }).focus();
  await page.keyboard.press('Enter');
  await expect(page.getByRole('status')).toContainText('can’t sign in any more.');
  await checkEverywhere(page);
  await page.getByRole('button', { name: /^Don’t delete the account of Bea/ }).focus();
  await page.keyboard.press('Enter');
  await expect(page.getByRole('status')).toContainText('won’t be deleted.');

  await page.getByRole('link', { name: /^See what is deleted/ }).click();
  await page.getByLabel('Now. This can’t be undone').check();
  await page.getByRole('checkbox').check();
  await page.getByRole('button', { name: 'Delete this account' }).click();
  await expect(page.getByRole('status')).toContainText('The account is deleted.');
  await expect(page.getByRole('link', { name: /Bea/ })).toHaveCount(0);
  await page.goto(`${SITE}/admin/audit`);
  await expect(page.getByRole('cell', { name: 'Former user' }).first()).toBeVisible();
  await expectNoViolations(page);
});

test.describe('without JavaScript', () => {
  test.use({ javaScriptEnabled: false });

  test('deleting works with a plain form', async ({ page }) => {
    await signIn(page, SITE, 'cleo@example.org', '/account/delete');
    await page.getByLabel('Current password').fill(PASSWORD);
    await page.getByRole('button', { name: 'Delete my account' }).click();
    await expect(page).toHaveURL(`${SITE}/login`);
  });
});

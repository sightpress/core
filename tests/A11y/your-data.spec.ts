// My account → Your data and the admin's Data screen (GD-3) on the admin test site: a person reads what the site
// keeps, asks for a download by keyboard, gets an email without a link, and downloads the ZIP, whose data.html opens
// offline; nobody else can open it. No axe violations in light and dark mode, in forced colours and at 320px.
import { expect, test } from '@playwright/test';
import { writeFileSync } from 'node:fs';
import { inflateRawSync } from 'node:zlib';
import { ADMIN_SITES, expectNoViolations, signIn } from './support/admin-site';

const SITE = ADMIN_SITES.yourdata;

test.beforeEach(async ({ request }) => {
  await request.get(`${SITE}/_test/reset`);
});

// The files of a ZIP, by name.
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

test('a person reads what is kept and downloads it', async ({ page, request, browser }) => {
  await signIn(page, SITE, 'bea@example.org', '/account');
  await page.getByRole('link', { name: 'See and download your data' }).click();

  await expect(page).toHaveTitle(/^Your data/);
  await expect(page.getByRole('heading', { level: 3, name: 'Your account' })).toBeVisible();
  await expectNoViolations(page);
  for (const scheme of ['dark', 'light'] as const) {
    await page.emulateMedia({ colorScheme: scheme });
    await expectNoViolations(page);
  }
  await page.emulateMedia({ forcedColors: 'active' });
  await expectNoViolations(page);
  await page.emulateMedia({ forcedColors: 'none' });

  await page.getByRole('button', { name: 'Ask for a download of your data' }).focus();
  await page.keyboard.press('Enter');
  await expect(page.getByRole('status')).toContainText('We are preparing your download.');
  await request.get(`${SITE}/_test/privacy`);
  const mail = await (await request.get(`${SITE}/_test/mail?to=bea@example.org`)).json();
  expect(mail.subject).toBe('Your download from Riverside Library is ready');
  expect(mail.text).not.toContain('http');

  await page.reload();
  const download = page.waitForEvent('download');
  await page.getByRole('link', { name: 'Download your data (ZIP file)' }).click();
  const file = await download;
  expect(file.suggestedFilename()).toMatch(/-data\.zip$/);
  const link = await page.getByRole('link', { name: 'Download your data (ZIP file)' }).getAttribute('href');
  const response = await page.request.get(`${SITE}${link}`);
  const files = unzip(await response.body());
  expect(JSON.parse(files['data.json']).data['user.account'].records[0].email).toBe('bea@example.org');
  expect(files['data.html']).not.toContain('http');

  // Opened from disk and offline, as the person would. Not with setContent() on a page of the site: that keeps the
  // site's CSP, which blocks the file's own styles, so the checks would run on an unstyled page.
  const path = test.info().outputPath('data.html');
  writeFileSync(path, files['data.html']);
  const context = await browser.newContext({ offline: true });
  const offline = await context.newPage();
  await offline.goto(`file://${path}`);
  await expect(offline.getByRole('heading', { level: 1 })).toHaveText('Your data from Riverside Library');
  await expect(offline.locator('dl').first()).toHaveCSS('display', 'grid');
  await expectNoViolations(offline);
  await offline.emulateMedia({ colorScheme: 'dark' });
  await expect(offline.locator('body')).toHaveCSS('background-color', 'rgb(18, 18, 18)');
  await expectNoViolations(offline);
  await offline.emulateMedia({ colorScheme: 'light', forcedColors: 'active' });
  await expectNoViolations(offline);
  await offline.emulateMedia({ forcedColors: 'none' });
  await offline.setViewportSize({ width: 320, height: 640 });
  await expectNoViolations(offline);
  expect(await offline.evaluate(() => document.documentElement.scrollWidth)).toBeLessThanOrEqual(320);
  await context.close();
});

test('nobody else can open the download, and an admin answers a request', async ({ page, request, browser }) => {
  await signIn(page, SITE, 'bea@example.org', '/account/data');
  await page.getByRole('button', { name: 'Ask for a download of your data' }).click();
  await request.get(`${SITE}/_test/privacy`);
  await page.reload();
  const link = await page.getByRole('link', { name: 'Download your data (ZIP file)' }).getAttribute('href');

  page = await (await browser.newContext()).newPage();
  await signIn(page, SITE, 'ada@example.org', '/admin/users');
  expect((await page.request.get(`${SITE}${link}`)).status()).toBe(404);
  await page.getByRole('link', { name: /Bea/ }).first().click();
  await page.getByRole('link', { name: /^Data the site keeps about/ }).click();
  await expect(page.getByRole('heading', { level: 1 })).toHaveText(/^Data of Bea/);
  await expectNoViolations(page);
  await page.setViewportSize({ width: 320, height: 640 });
  await expectNoViolations(page);
  await page.setViewportSize({ width: 1280, height: 720 });
  await page.getByRole('button', { name: /^Prepare a download of the data of Bea/ }).click();
  await expect(page.getByRole('status')).toContainText('We are preparing the download of the data of Bea');
  await request.get(`${SITE}/_test/privacy`);
  await page.reload();
  await expect(page.getByRole('link', { name: /^Download the data of Bea/ })).toBeVisible();
});

test.describe('without JavaScript', () => {
  test.use({ javaScriptEnabled: false });

  test('asking works with a plain form', async ({ page, request }) => {
    await signIn(page, SITE, 'cleo@example.org', '/account/data');
    await page.getByRole('button', { name: 'Ask for a download of your data' }).click();
    await expect(page.getByRole('status')).toContainText('We are preparing your download.');
  });
});

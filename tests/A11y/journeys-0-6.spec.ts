// The 0.6 journeys (Q-2), from start to finish on the `sixjourney` copy of the demo site (tests/A11y/demo): in British
// English and Canadian French, with sign-up open, text messages through a pretend provider, and the interface
// languages nobody has reviewed yet offered as to a reviewer. Each journey goes on from where the one before stopped.
// - Bea downloads her data and opens data.html; she withdraws her consent to text messages and they stop.
// - Cleo deletes her account, keeps it by signing in, deletes it again, and is gone after the waiting time; her page
//   stays, by "Former user".
// - Ada erases Max at once; an older backup of the database brings both back, and reapply-erasures removes them again.
// - Ada turns analytics off; the dashboard says the Privacy Policy needs a review; she puts the new text in the page's
//   history, publishes it and says it is right.
// - Ada shortens how long text messages are kept, and the next purge removes the old ones.
// - Bea builds a page with a hero, questions, a table and code, publishes it and reads it as Markdown.
// - Ada works in de-CH and es-MX; Noé signs up in Canadian French and gets the email, the code by text message, dates
//   and numbers in French as written in Canada.
// - Ada turns the site to one language and back: the switcher, hreflang and Translations go, then come back with the
//   translations.
// The two web servers sharing a sign-in (sessions in the database and in Redis) are the skeleton's tests/multi-server.sh.
import { expect, test, type APIRequestContext, type Page } from '@playwright/test';
import { inflateRawSync } from 'node:zlib';
import { writeFileSync } from 'node:fs';
import { expectNoViolations } from './support/admin-site';

const SITE = 'http://127.0.0.1:8046';
const PASSWORD = 'Correct horse battery staple 7!';

test.describe.configure({ mode: 'serial' });

test.beforeAll(async ({ request }) => {
  test.setTimeout(300_000);
  await request.get(`${SITE}/_test/reset`);
  expect((await request.get(`${SITE}/`, { timeout: 280_000 })).status()).toBe(200);
});

async function signIn(page: Page, email: string, password: string = PASSWORD): Promise<void> {
  await page.goto(`${SITE}/login`);
  await page.locator('input[name="email"]').fill(email);
  await page.locator('input[name="password"]').fill(password);
  await page.locator('input[name="password"]').press('Enter');
  await page.waitForLoadState('load');
}

async function signOut(page: Page): Promise<void> {
  await page.context().clearCookies();
}

async function mail(request: APIRequestContext, to: string): Promise<{ subject: string; text: string; html: string }> {
  const response = await request.get(`${SITE}/_test/mail?to=${encodeURIComponent(to)}`);
  expect(response.status(), `an email to ${to}`).toBe(200);

  return response.json();
}

/** The latest text message to a number, once there are more than `after`. */
async function textAfter(request: APIRequestContext, to: string, after: number): Promise<string> {
  let found: { text: string; count: number } | null = null;
  await expect.poll(async () => {
    const response = await request.get(`${SITE}/_test/texts?to=${encodeURIComponent(to)}`);
    found = response.status() === 200 ? await response.json() : null;

    return found?.count ?? 0;
  }, { message: `a new text to ${to}` }).toBeGreaterThan(after);

  return (found as unknown as { text: string }).text;
}

async function textCount(request: APIRequestContext, to: string): Promise<number> {
  const response = await request.get(`${SITE}/_test/texts?to=${encodeURIComponent(to)}`);

  return response.status() === 200 ? ((await response.json()) as { count: number }).count : 0;
}

function code(text: string): string {
  const found = /(\d{3}) ?(\d{3})/.exec(text);
  expect(found, text).not.toBeNull();

  return `${found?.[1]}${found?.[2]}`;
}

/** Adds a mobile number on /account/phone and confirms it with the code sent by text. */
async function addPhone(page: Page, request: APIRequestContext, national: string, e164: string): Promise<string> {
  await page.goto(`${SITE}/account/phone`);
  const before = await textCount(request, e164);
  await page.locator('input[type="tel"]').fill(national);
  await page.locator('input[type="tel"]').press('Enter');
  const text = await textAfter(request, e164, before);
  await page.locator('input[autocomplete="one-time-code"]').fill(code(text));
  await page.locator('input[autocomplete="one-time-code"]').press('Enter');
  // Opened directly (not from the prompt after signing in): it stays on the phone page and says "Your mobile number
  // is now …", in the person's language.
  await expect(page).toHaveURL(`${SITE}/account/phone`);
  await expect(page.getByRole('status')).toContainText(national);
  await expect(page.locator('main')).toContainText(national);

  return text;
}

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

test('Bea downloads her data and opens data.html, then withdraws her consent to text messages', async ({ page, request, browser }) => {
  test.setTimeout(180_000);
  await signIn(page, 'bea@example.org');
  await page.goto(`${SITE}/account`);
  await page.getByRole('link', { name: 'See and download your data' }).click();
  await page.getByRole('button', { name: 'Ask for a download of your data' }).click();
  await expect(page.getByRole('status')).toContainText('We are preparing your download.');
  await request.get(`${SITE}/_test/privacy`);
  const ready = await mail(request, 'bea@example.org');
  expect(ready.subject).toBe('Your download from Riverside Library is ready');
  expect(ready.text).not.toContain('http');
  await page.reload();
  const link = await page.getByRole('link', { name: 'Download your data (ZIP file)' }).getAttribute('href');
  const files = unzip(await (await page.request.get(`${SITE}${link}`)).body());
  expect(Object.keys(files).sort()).toEqual(['data.html', 'data.json']);
  const path = test.info().outputPath('data.html');
  writeFileSync(path, files['data.html']);
  const offline = await browser.newContext({ offline: true });
  const opened = await offline.newPage();
  await opened.goto(`file://${path}`);
  await expect(opened.getByRole('heading', { level: 1 })).toHaveText('Your data from Riverside Library');
  await expect(opened.locator('body')).toContainText('bea@example.org');
  await expectNoViolations(opened);
  await offline.close();

  // Text messages: she adds her number, chooses them, and withdraws her consent on Your data.
  await addPhone(page, request, '07400 123412', '+447400123412');
  await page.getByLabel('Send me text messages').check();
  await page.getByLabel('When a page is sent to you for review').check();
  await page.getByRole('button', { name: 'Save my choices' }).click();
  await expect(page.getByRole('status')).toHaveText('You will get the text messages you chose.');
  await page.goto(`${SITE}/account/data`);
  await expect(page.getByRole('heading', { level: 2, name: 'What you agreed to' })).toBeVisible();
  await page.getByRole('button', { name: 'Withdraw your consent' }).click();
  await expect(page.getByRole('status')).toHaveText('You have withdrawn your consent. It stopped at once.');
  await expect(page.locator('main')).toContainText('You withdrew it on');
  await page.goto(`${SITE}/account/phone`);
  await expect(page.getByLabel('Send me text messages')).not.toBeChecked();
  await expectNoViolations(page);
});

test('Cleo deletes her account, keeps it by signing in, deletes it again and is gone after the waiting time', async ({ page, request }) => {
  test.setTimeout(180_000);
  const remove = async (): Promise<void> => {
    await signIn(page, 'cleo@example.org');
    await page.goto(`${SITE}/account`);
    await page.getByRole('link', { name: 'Delete your account' }).click();
    await page.getByLabel('Current password').fill(PASSWORD);
    await page.getByRole('button', { name: 'Delete my account' }).click();
    await expect(page).toHaveURL(`${SITE}/login`);
    await expect(page.getByRole('status')).toContainText('To keep it, sign in before then.');
  };
  await remove();
  expect((await mail(request, 'cleo@example.org')).subject).toBe('Your account on Riverside Library will be deleted');

  // Signing in during the waiting time keeps the account.
  await signIn(page, 'cleo@example.org');
  await page.goto(`${SITE}/account`);
  await expect(page.getByRole('heading', { level: 1 })).toHaveText('My account');
  await request.get(`${SITE}/_test/privacy?days=8`);
  await signOut(page);
  await signIn(page, 'cleo@example.org');
  await expect(page).not.toHaveURL(/\/login/);
  await signOut(page);

  // Asked again and left alone, it is erased once the waiting time is over.
  await remove();
  await request.get(`${SITE}/_test/privacy?days=8`);
  await signIn(page, 'cleo@example.org');
  await expect(page.locator('#sign-in-errors')).toBeVisible();

  // Her page stays, by "Former user".
  expect((await page.request.get(`${SITE}/every-block/under`)).status()).toBe(200);
  await signIn(page, 'ada@example.org');
  await page.goto(`${SITE}/admin/users`);
  await expect(page.getByRole('link', { name: /Cleo/ })).toHaveCount(0);
  await page.goto(`${SITE}/admin/audit`);
  await expect(page.getByRole('cell', { name: 'Former user' }).first()).toBeVisible();
});

test('Ada erases Max at once; an older backup brings him back and reapply-erasures removes him again', async ({ page, request }) => {
  test.setTimeout(180_000);
  await request.get(`${SITE}/_test/backup`);
  await signIn(page, 'ada@example.org');
  await page.goto(`${SITE}/admin/users`);
  await page.getByRole('link', { name: /Max/ }).first().click();
  await page.getByRole('link', { name: /^Data the site keeps about/ }).click();
  await page.getByRole('link', { name: /^See what is deleted and delete the account of Max/ }).click();
  await page.getByLabel('Now. This can’t be undone').check();
  await page.getByRole('checkbox').check();
  await page.getByRole('button', { name: 'Delete this account' }).click();
  await expect(page.getByRole('status')).toContainText('The account is deleted.');
  await expect(page.getByRole('link', { name: /Max/ })).toHaveCount(0);

  // The backup was made before: Max (and Cleo) are back. Sign-ins are kept in the database too, so Ada signs in again.
  await request.get(`${SITE}/_test/restore`);
  await signIn(page, 'ada@example.org');
  await page.goto(`${SITE}/admin/users`);
  await expect(page.getByRole('link', { name: /Max/ })).toHaveCount(1);

  const reapplied = await (await request.get(`${SITE}/_test/reapply-erasures`)).json() as { status: number; output: string };
  expect(reapplied.status, reapplied.output).toBe(0);
  expect(reapplied.output).not.toContain('@');
  await page.goto(`${SITE}/admin/users`);
  await expect(page.getByRole('link', { name: /Max/ })).toHaveCount(0);
  await expect(page.getByRole('link', { name: /Cleo/ })).toHaveCount(0);
  await signOut(page);
  await signIn(page, 'max@example.org');
  await expect(page.locator('#sign-in-errors')).toBeVisible();
});

test('Ada turns analytics off, is told the Privacy Policy needs a review, and publishes the new text', async ({ page }) => {
  test.setTimeout(180_000);
  await signIn(page, 'ada@example.org');
  await page.goto(`${SITE}/privacy`);
  const before = await page.locator('main').innerText();
  expect(before).toContain('Visitor statistics');

  await page.goto(`${SITE}/admin/features`);
  await page.getByRole('button', { name: 'Turn off Analytics' }).click();
  await page.getByRole('button', { name: 'Turn off Analytics' }).click();
  await expect(page.getByRole('status')).toContainText('Analytics is off.');

  await page.goto(`${SITE}/admin`);
  await expect(page.getByRole('heading', { name: 'The Privacy Policy needs a review' })).toBeVisible();
  await page.getByRole('link', { name: 'Review the Privacy Policy' }).click();
  await expect(page.getByRole('heading', { level: 1 })).toHaveText('Review the Privacy Policy');
  await expect(page.locator('main')).toContainText('No longer there: Visitor statistics');
  await expectNoViolations(page);
  await page.getByRole('button', { name: 'Put the text below in the page’s history, to compare it' }).click();
  await expect(page.getByRole('status')).toContainText('Visitors don’t see it');
  await expectNoViolations(page);
  // The page's version with the new text: open it in the editor and save it.
  await page.getByRole('link', { name: 'Open this version in the editor' }).click();
  await page.getByRole('button', { name: 'Save page' }).first().click();
  await page.waitForLoadState('load');
  await page.goto(`${SITE}/privacy`);
  expect(await page.locator('main').innerText(), 'the published policy no longer names visitor statistics').not.toContain('Visitor statistics');

  await page.goto(`${SITE}/admin/settings/privacy/policy`);
  await page.getByRole('button', { name: 'I have checked the page: it is right' }).click();
  await expect(page.getByRole('status')).toHaveText('Thank you. You’ll be told when what the site keeps changes again.');
  await page.goto(`${SITE}/admin`);
  await expect(page.getByRole('heading', { name: 'The Privacy Policy needs a review' })).toHaveCount(0);
});

test('Ada shortens how long text messages are kept, and the next purge removes the old ones', async ({ page, request }) => {
  test.setTimeout(120_000);
  await signIn(page, 'ada@example.org');
  await page.goto(`${SITE}/admin/sms`);
  const logged = page.locator('main table tbody tr');
  expect(await logged.count(), 'Bea’s code was sent').toBeGreaterThan(0);

  // 31 days later, with the suggested 90 days, they are still kept.
  await request.get(`${SITE}/_test/privacy?days=31&purge=1`);
  await page.reload();
  expect(await logged.count()).toBeGreaterThan(0);

  await page.goto(`${SITE}/admin/settings/privacy`);
  await page.getByLabel('Text messages sent').selectOption('30');
  await page.getByRole('button', { name: 'Save', exact: true }).click();
  await expect(page.getByRole('status')).toHaveText('How long personal data is kept has been saved. Older records are deleted within a day.');
  await request.get(`${SITE}/_test/privacy?days=31&purge=1`);
  await page.goto(`${SITE}/admin/sms`);
  await expect(logged).toHaveCount(0);
});

test('Bea builds a page with a hero, questions, a table and code, and reads it as Markdown', async ({ page }) => {
  test.setTimeout(180_000);
  await signIn(page, 'bea@example.org');
  await page.goto(`${SITE}/admin/pages/new`);
  await page.getByRole('textbox', { name: 'Title' }).fill('Visiting the library');
  await page.getByRole('button', { name: 'Start the page' }).click();
  await page.waitForLoadState('load');
  for (const type of ['Hero', 'Questions and answers', 'Table', 'Code']) {
    await page.getByLabel('Type of block to add', { exact: true }).selectOption({ label: type });
    await page.getByRole('button', { name: 'Add block' }).last().click();
    await page.waitForLoadState('load');
  }
  const hero = page.getByRole('group', { name: /^Block 1 of 4: Hero/ });
  await hero.getByRole('textbox', { name: 'Heading', exact: true }).fill('Welcome to the reading room');
  const faq = page.getByRole('group', { name: /^Block 2 of 4: Questions and answers/ });
  await faq.getByRole('textbox', { name: /^Question/ }).first().fill('Is there step-free access?');
  await faq.getByRole('textbox', { name: /^Answer/ }).first().fill('Yes, through the main door.');
  await page.getByRole('textbox', { name: 'Table caption' }).fill('Opening hours');
  await page.getByRole('textbox', { name: 'Heading of column 1' }).fill('Day');
  await page.getByRole('textbox', { name: 'Heading of column 2' }).fill('Opens');
  await page.getByRole('textbox', { name: 'Row 1, column 1' }).fill('Monday');
  await page.getByRole('textbox', { name: 'Row 1, column 2' }).fill('09:00');
  await page.getByRole('textbox', { name: 'Row 2, column 1' }).fill('Saturday');
  await page.getByRole('textbox', { name: 'Row 2, column 2' }).fill('10:00');
  await page.getByLabel('Programming language').selectOption({ label: 'Shell session' });
  await page.getByRole('textbox', { name: 'Code', exact: true }).fill('$ curl https://example.org/visiting-the-library.md');
  await page.getByRole('button', { name: 'Save page' }).first().click();
  await page.waitForLoadState('load');
  await expectNoViolations(page);
  // Through the workflow, as an editor does: submitted, approved, published.
  for (const step of ['Submit for review', 'Approve', 'Publish']) {
    await page.getByRole('button', { name: step, exact: true }).first().click();
    await page.waitForLoadState('load');
  }
  await expect(page.getByRole('status')).toBeVisible();

  const html = await page.request.get(`${SITE}/visiting-the-library`);
  expect(html.status()).toBe(200);
  const markdown = await (await page.request.get(`${SITE}/visiting-the-library.md`)).text();
  expect(markdown).toContain('Welcome to the reading room');
  expect(markdown).toContain('Is there step-free access?');
  expect(markdown).toMatch(/\| *Day *\| *Opens *\|/);
  expect(markdown).toMatch(/\| *Monday *\| *09:00 *\|/);
  expect(markdown).toContain('```');
  expect(markdown).toContain('$ curl https://example.org/visiting-the-library.md');
  await page.goto(`${SITE}/visiting-the-library`);
  await expectNoViolations(page);
});

async function adminLanguage(page: Page, locale: string): Promise<void> {
  await page.goto(`${SITE}/admin`);
  await page.locator('#admin-language').selectOption(locale);
  await page.locator('form:has(#admin-language) button[type="submit"]').click();
  await expect(page.locator('html')).toHaveAttribute('lang', locale);
}

test('Ada works in de-CH and es-MX, and Noé signs up in Canadian French', async ({ page, request }) => {
  test.setTimeout(240_000);
  await signIn(page, 'ada@example.org');
  await adminLanguage(page, 'de-CH');
  await page.goto(`${SITE}/admin/pages`);
  // Swiss German writes ss for ß.
  expect(await page.locator('body').innerText()).not.toContain('ß');
  await expectNoViolations(page);
  await adminLanguage(page, 'es-MX');
  await page.goto(`${SITE}/admin/pages`);
  await expect(page.getByRole('navigation').first()).toContainText('Páginas');
  await expectNoViolations(page);
  await adminLanguage(page, 'en-GB');
  await signOut(page);

  // Noé signs up from the Canadian French pages, in Canadian French.
  await page.goto(`${SITE}/fr-ca`);
  await page.goto(`${SITE}/register`);
  await page.locator('select[name="locale"]').selectOption('fr-CA');
  await page.locator('input[name="first_name"]').fill('Noé');
  await page.locator('input[name="last_name"]').fill('Tremblay');
  await page.locator('input[name="email"]').fill('noe@example.org');
  await page.locator('input[name="password"]').fill(PASSWORD);
  await page.locator('input[name="password"]').press('Enter');
  await page.waitForLoadState('load');
  const email = await mail(request, 'noe@example.org');
  expect(email.subject).toContain('Riverside Library');
  expect(email.subject, 'the email is in French').not.toMatch(/\bYour code\b/);
  expect(email.text).not.toContain('http');
  await page.locator('input[autocomplete="one-time-code"]').fill(code(email.text));
  await page.locator('input[autocomplete="one-time-code"]').press('Enter');
  await page.waitForLoadState('load');
  await signIn(page, 'noe@example.org');
  await page.goto(`${SITE}/account`);
  await expect(page.locator('html')).toHaveAttribute('lang', 'fr-CA');
  await expectNoViolations(page);

  // The code by text message is in French too.
  const text = await addPhone(page, request, '07400 123415', '+447400123415');
  expect(text, 'the text is in French').not.toMatch(/\bYour code\b/);
  expect(text).toMatch(/[Cc]ode/);

  // Dates and numbers as written in Canadian French: the day Noé agreed to text messages.
  const choices = page.locator('main form:has(input[name="texts"])');
  for (const box of await choices.locator('input[type="checkbox"]').all()) {
    await box.check();
  }
  await choices.locator('button[type="submit"]').click();
  await page.waitForLoadState('load');
  await expect(page.locator('input[name="texts"]')).toBeChecked();
  await page.goto(`${SITE}/account/data`);
  const main = await page.locator('main').innerText();
  expect(main, 'a date in Canadian French').toMatch(/\d{1,2} (janv\.?|févr\.?|mars|avr\.?|mai|juin|juil\.?|août|sept\.?|oct\.?|nov\.?|déc\.?|janvier|février|avril|juillet|septembre|octobre|novembre|décembre) \d{4}/);
  await expectNoViolations(page);
});

test('Ada turns the site to one language and back: the language parts go, then come back with the translations', async ({ page, request }) => {
  test.setTimeout(240_000);
  // The `hreflang` alternates, the public language switcher and `Vary: Accept-Language`, on or off.
  const languageParts = async (on: boolean): Promise<void> => {
    await page.goto(`${SITE}/every-block`);
    await expect(page.locator('link[rel="alternate"][hreflang]:not([type])'), 'hreflang').toHaveCount(on ? 3 : 0);
    await expect(page.locator('body a[hreflang]'), 'the language switcher').toHaveCount(on ? 2 : 0);
    const home = await page.request.get(`${SITE}/`, { maxRedirects: 0 });
    expect((home.headers().vary ?? '').includes('Accept-Language'), 'Vary: Accept-Language').toBe(on);
  };
  await languageParts(true);

  await signIn(page, 'ada@example.org');
  await page.goto(`${SITE}/admin/settings/languages`);
  await page.getByRole('link', { name: 'Remove Canadian French' }).click();
  await expect(page.locator('main')).toContainText('The translations are kept.');
  await expectNoViolations(page);
  await page.getByRole('button', { name: 'Remove Canadian French' }).click();
  await expect(page.getByRole('status')).toContainText('Its translations are kept');
  await signOut(page);
  await languageParts(false);
  expect((await page.request.get(`${SITE}/fr-ca/every-block`, { maxRedirects: 0 })).status()).toBe(301);

  await signIn(page, 'ada@example.org');
  await page.goto(`${SITE}/admin/pages`);
  await page.getByRole('link', { name: 'Every kind of block' }).first().click();
  await expect(page.getByRole('heading', { name: 'Translations' })).toHaveCount(0);
  await expectNoViolations(page);

  await page.goto(`${SITE}/admin/settings/languages`);
  await page.getByLabel('Language to add').selectOption('fr-CA');
  await page.getByRole('button', { name: 'Add language' }).click();
  await page.waitForLoadState('load');
  await page.goto(`${SITE}/admin/pages`);
  await page.getByRole('link', { name: 'Every kind of block' }).first().click();
  await expect(page.getByRole('heading', { name: 'Translations' })).toBeVisible();
  await signOut(page);
  await languageParts(true);
  expect((await request.get(`${SITE}/fr-ca/every-block`)).status(), 'the French page is back').toBe(200);
});

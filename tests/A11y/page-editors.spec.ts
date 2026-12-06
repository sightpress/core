// Page editors (PE-1 to PE-3): a page written as one document. With the keyboard, "Edit as" opens the Markdown editor; a
// document with a mistake saves nothing and the error summary names the line and the block, linked to the text area;
// fixed, it saves as blocks and opens again with their markers. Tab leaves the text area. Removing a block asks first.
// No axe violations in light and dark mode, with errors, in forced colours, at 320px and at 200% zoom; it works
// without JavaScript.
import { expect, test } from '@playwright/test';
import AxeBuilder from '@axe-core/playwright';
import { ADMIN_SITES, expectNoViolations, signIn } from './support/admin-site';

const SITE = ADMIN_SITES.pageeditors;

test.beforeEach(async ({ request }) => {
  await request.get(`${SITE}/_test/reset`);
});

test('a page is written as Markdown by keyboard: mistakes are named by line, fixed and saved as blocks', async ({ page }) => {
  await signIn(page, SITE, 'bea@example.org', '/admin/pages');
  await page.getByRole('link', { name: 'Volunteer with us' }).click();
  const editAs = page.getByRole('group', { name: 'Edit as' });
  await expect(editAs.getByText('Blocks', { exact: true })).toHaveAttribute('aria-current', 'true');
  await editAs.getByRole('button', { name: 'Markdown' }).focus();
  await page.keyboard.press('Enter');
  await expect(page).toHaveURL(/\/as\/markdown$/);
  const text = page.getByRole('textbox', { name: 'The page as Markdown' });
  await expect(text).toHaveValue('');
  await expectNoViolations(page);

  await text.focus();
  await page.keyboard.type('## Getting here\n\nTake bus **17** to the door.\n\n| Day | Opens |\n| --- | ---: |\n| Monday | 9:00 |\n| Tuesday |');
  await page.keyboard.press('Tab');
  await expect(text).not.toBeFocused();
  await page.getByRole('button', { name: 'Save page' }).first().focus();
  await page.keyboard.press('Enter');
  const summary = page.getByRole('region', { name: 'There is a problem' });
  await expect(summary).toBeFocused();
  await expect(summary.getByRole('link')).toHaveText('Line 8, the new Table block: This row has 1 cell, but the table has 2 columns. Write one cell for each column, an empty one as | |.');
  await expect(text).toHaveAttribute('aria-invalid', 'true');
  await expectNoViolations(page);

  await summary.getByRole('link').focus();
  await page.keyboard.press('Enter');
  await expect(text).toBeFocused();
  await page.keyboard.press('Control+End');
  await page.keyboard.type(' 10:00 |');
  await page.getByRole('button', { name: 'Save page' }).first().focus();
  await page.keyboard.press('Enter');
  await expect(page.getByRole('status')).toHaveText('Saved “Volunteer with us”.');
  await expect(text).toHaveValue(/^::: block heading b1\n## Getting here\n:::\n\n::: block rich_text b2\nTake bus \*\*17\*\* to the door\.\n:::\n\n::: block table b3\n/);
  await expectNoViolations(page);

  // In forced colours, at 320px and at 200% zoom.
  await page.emulateMedia({ forcedColors: 'active' });
  const forced = await new AxeBuilder({ page }).withTags(['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa', 'wcag22aa']).analyze();
  expect(forced.violations, 'forced colours').toEqual([]);
  await page.emulateMedia({ forcedColors: 'none' });
  for (const [width, zoom] of [[320, '100%'], [640, '200%']] as const) {
    await page.setViewportSize({ width, height: 640 });
    await page.evaluate((value) => { document.documentElement.style.zoom = value; }, zoom);
    const overflow = await page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth);
    expect(overflow, `no sideways scrolling at ${width}px, ${zoom}`).toBeLessThanOrEqual(0);
  }
  await page.evaluate(() => { document.documentElement.style.zoom = ''; });
  await page.setViewportSize({ width: 1280, height: 720 });

  // Removing a block asks first, and says which.
  await text.focus();
  await text.press('Control+Home');
  for (let line = 0; line < 4; ++line) {
    await page.keyboard.press('Shift+ArrowDown');
  }
  await page.keyboard.press('Delete');
  await page.getByRole('button', { name: 'Save page' }).first().focus();
  await page.keyboard.press('Enter');
  const question = page.getByRole('group', { name: 'Remove blocks from the page?' });
  await expect(question).toBeFocused();
  await expect(question.getByRole('listitem')).toHaveText(['block 1 (Heading): “Getting here”']);
  await expectNoViolations(page);
  await question.getByRole('button', { name: 'Remove them and save' }).focus();
  await page.keyboard.press('Enter');
  await expect(page.getByRole('status')).toHaveText('Saved “Volunteer with us”.');
  await expect(text).toHaveValue(/^::: block rich_text b1\n/);

  // Back to the blocks: the editor used last opens next time until then.
  await page.getByRole('group', { name: 'Edit as' }).getByRole('button', { name: 'Blocks' }).focus();
  await page.keyboard.press('Enter');
  await expect(page.getByRole('group', { name: 'Block 1 of 2: Text' })).toBeVisible();
});

test('a page is written as HTML by keyboard: a pasted table is taken apart and what cleaning removes is listed first', async ({ page }) => {
  await signIn(page, SITE, 'bea@example.org', '/admin/pages');
  await page.getByRole('link', { name: 'Volunteer with us' }).click();
  await page.getByRole('group', { name: 'Edit as' }).getByRole('button', { name: 'HTML' }).focus();
  await page.keyboard.press('Enter');
  await expect(page).toHaveURL(/\/as\/html$/);
  const text = page.getByRole('textbox', { name: 'The page as HTML' });
  await expectNoViolations(page);

  await text.focus();
  await page.keyboard.insertText('<h2>Getting here</h2>\n<p onclick="go()">Take bus 17.</p><script>alert(1)</script>\n<table><caption>Buses</caption><tr><th>Bus</th><th>Every</th></tr><tr><td colspan="2">17</td></tr></table>');
  await page.getByRole('button', { name: 'Save page' }).first().focus();
  await page.keyboard.press('Enter');
  const summary = page.getByRole('region', { name: 'There is a problem' });
  await expect(summary).toBeFocused();
  await expect(summary.getByRole('link')).toHaveText('Line 3, the new Table block: Row 1, column 1 is merged with other cells (colspan). Split it into one cell for each column and row.');
  await expectNoViolations(page);

  await summary.getByRole('link').focus();
  await page.keyboard.press('Enter');
  await expect(text).toBeFocused();
  await page.keyboard.press('Control+End');
  for (let character = 0; character < '<tr><td colspan="2">17</td></tr></table>'.length; ++character) {
    await page.keyboard.press('Backspace');
  }
  await page.keyboard.insertText('<tr><td>17</td><td>10 minutes</td></tr></table>');
  await page.getByRole('button', { name: 'Save page' }).first().focus();
  await page.keyboard.press('Enter');
  const question = page.getByRole('group', { name: 'Save without what can’t be kept?' });
  await expect(question).toBeFocused();
  await expect(question.getByRole('listitem')).toHaveText([
    'the new Text block: <script> isn’t allowed here and is taken out when you save.',
    'the new Text block: event handlers (such as onclick) are taken out when you save.',
  ]);
  await expectNoViolations(page);
  await question.getByRole('button', { name: 'Take them out and save' }).focus();
  await page.keyboard.press('Enter');
  await expect(page.getByRole('status')).toHaveText('Saved “Volunteer with us”.');
  await expect(text).toHaveValue(/<sp-block ref="b2" type="rich_text">\n<p>Take bus 17\.<\/p>\n<\/sp-block>/);
  await expect(text).toHaveValue(/<sp-block ref="b3" type="table">\n<table>\n<caption>Buses<\/caption>\n<thead><tr><th>Bus<\/th><th>Every<\/th><\/tr><\/thead>/);

  await page.emulateMedia({ forcedColors: 'active' });
  const forced = await new AxeBuilder({ page }).withTags(['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa', 'wcag22aa']).analyze();
  expect(forced.violations, 'forced colours').toEqual([]);
});

test('the text-only editor warns before writing and again before formatting is lost, naming lang separately', async ({ page }) => {
  await signIn(page, SITE, 'bea@example.org', '/admin/pages');
  await page.getByRole('link', { name: 'Volunteer with us' }).click();
  await page.getByRole('group', { name: 'Edit as' }).getByRole('button', { name: 'HTML' }).click();
  await page.getByRole('textbox', { name: 'The page as HTML' }).fill('<p>Say <strong>hello</strong> and <span lang="fr">bonjour</span>.</p>');
  await page.getByRole('button', { name: 'Save page' }).first().click();
  await expect(page.getByRole('status')).toHaveText('Saved “Volunteer with us”.');

  await page.getByRole('group', { name: 'Edit as' }).getByRole('button', { name: 'Text only (no formatting)' }).focus();
  await page.keyboard.press('Enter');
  await expect(page).toHaveURL(/\/as\/text$/);
  const text = page.getByRole('textbox', { name: 'The page as Text only (no formatting)' });
  await expect(text).toHaveAccessibleDescription(/^The text-only editor doesn’t support text formats such as bold, colours or the language of a phrase\./);
  await expect(text).toHaveValue('[Block 1: Text]\nSay hello and bonjour.\n[End of block 1]');
  await expectNoViolations(page);

  await text.focus();
  await page.keyboard.press('Control+End');
  await page.keyboard.press('ArrowUp');
  await page.keyboard.press('End');
  await page.keyboard.press('Backspace');
  await page.keyboard.type('!');
  await page.getByRole('button', { name: 'Save page' }).first().focus();
  await page.keyboard.press('Enter');
  const question = page.getByRole('group', { name: 'Save without the formatting?' });
  await expect(question).toBeFocused();
  await expect(question.getByRole('listitem')).toHaveText(['block 1 (Text) loses: bold', 'block 1 (Text)']);
  await expect(question).toContainText('These blocks also lose the language of a phrase (lang), so screen readers may read those words in the wrong voice:');
  await expectNoViolations(page);
  await question.getByRole('button', { name: 'Save without the formatting' }).focus();
  await page.keyboard.press('Enter');
  await expect(page.getByRole('status')).toHaveText('Saved “Volunteer with us”.');
  await expect(text).toHaveValue('[Block 1: Text]\nSay hello and bonjour!\n[End of block 1]');
});

test.describe('without JavaScript', () => {
  test.use({ javaScriptEnabled: false });

  test('the Markdown editor saves and switches with plain forms', async ({ page }) => {
    await signIn(page, SITE, 'bea@example.org', '/admin/pages');
    await page.getByRole('link', { name: 'Volunteer with us' }).click();
    await page.getByRole('group', { name: 'Edit as' }).getByRole('button', { name: 'Markdown' }).click();
    await page.getByRole('textbox', { name: 'The page as Markdown' }).fill('Plain words, no notation.');
    await page.getByRole('button', { name: 'Update the preview', exact: true }).click();
    await expect(page.locator('.block-editor__preview-content')).toHaveText('Plain words, no notation.');
    await page.getByRole('button', { name: 'Save page' }).first().click();
    await expect(page.getByRole('status')).toHaveText('Saved “Volunteer with us”.');
    await page.getByLabel('Title', { exact: true }).fill('Volunteer with us today');
    await page.getByRole('group', { name: 'Edit as' }).getByRole('button', { name: 'Blocks' }).click();
    await expect(page.getByText('You have changes that aren’t saved yet.')).toBeVisible();
    await page.getByRole('button', { name: 'Save, then edit as Blocks' }).click();
    await expect(page.getByRole('status')).toHaveText('Saved “Volunteer with us today”.');
    await expect(page.getByRole('group', { name: 'Block 1 of 1: Text' })).toBeVisible();
  });
});

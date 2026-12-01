// Code blocks (BL-4), loaded as a module, so it runs once however many the page has.
// - Versions become tabs (WAI-ARIA tabs pattern: arrow keys, Home and End move between them). Without JavaScript every
//   version is on the page after its name.
// - The language the reader picks is shown in every code block that has it, here and on the site's other pages: it is
//   kept in the browser (local storage, no cookie, never sent anywhere) for a year.
// - Copy buttons copy the code without line numbers and notes; in a shell session, the commands without their prompts
//   and without what they print. What happened is said in a status next to the button.
const KEY = 'sightpress_code_language';
const YEAR = 365 * 86_400_000;

const remembered = () => {
  try {
    const { language, at } = JSON.parse(localStorage.getItem(KEY) ?? '{}');
    if (typeof at === 'number' && Date.now() - at < YEAR) {
      return language;
    }
    localStorage.removeItem(KEY);
  } catch { /* storage is off, or holds something else */ }
  return null;
};
const remember = (language) => {
  try {
    localStorage.setItem(KEY, JSON.stringify({ language, at: Date.now() }));
  } catch { /* storage is off or full */ }
};

const groups = [];

const makeTabs = (figure, number) => {
  const variants = [...figure.querySelectorAll(':scope > .block-code__variant')];
  const list = document.createElement('div');
  list.className = 'block-code__tabs';
  list.setAttribute('role', 'tablist');
  list.setAttribute('aria-label', figure.dataset.codeTabs);
  const tabs = variants.map((variant, index) => {
    const tab = document.createElement('button');
    tab.type = 'button';
    tab.id = `code-${number}-tab-${index}`;
    tab.className = 'block-code__tab';
    tab.setAttribute('role', 'tab');
    tab.setAttribute('aria-controls', `code-${number}-panel-${index}`);
    tab.textContent = variant.dataset.codeName;
    variant.id = `code-${number}-panel-${index}`;
    variant.setAttribute('role', 'tabpanel');
    variant.setAttribute('aria-labelledby', tab.id);
    variant.querySelector('[data-code-label]').hidden = true;
    list.append(tab);
    return tab;
  });
  const select = (index, focus = false) => {
    tabs.forEach((tab, i) => {
      tab.setAttribute('aria-selected', String(i === index));
      tab.tabIndex = i === index ? 0 : -1;
      variants[i].hidden = i !== index;
    });
    if (focus) {
      tabs[index].focus();
    }
  };
  const show = (language) => {
    const index = variants.findIndex((variant) => variant.dataset.codeLanguage === language);
    if (index >= 0 && variants[tabs.findIndex((tab) => tab.tabIndex === 0)]?.dataset.codeLanguage !== language) {
      select(index);
    }
  };
  const pick = (index, focus) => {
    // The other blocks may be above this one: keep this one where the reader sees it.
    const top = figure.getBoundingClientRect().top;
    select(index, focus);
    const { codeLanguage } = variants[index].dataset;
    remember(codeLanguage);
    groups.filter((group) => group.figure !== figure).forEach((group) => group.show(codeLanguage));
    window.scrollBy(0, figure.getBoundingClientRect().top - top);
  };
  tabs.forEach((tab, index) => {
    tab.addEventListener('click', () => pick(index, false));
    tab.addEventListener('keydown', (event) => {
      const forward = getComputedStyle(list).direction === 'rtl' ? 'ArrowLeft' : 'ArrowRight';
      const back = forward === 'ArrowRight' ? 'ArrowLeft' : 'ArrowRight';
      const to = { [forward]: (index + 1) % tabs.length, [back]: (index - 1 + tabs.length) % tabs.length, Home: 0, End: tabs.length - 1 }[event.key];
      if (to !== undefined && !event.ctrlKey && !event.altKey && !event.metaKey) {
        event.preventDefault();
        pick(to, true);
      }
    });
  });
  figure.prepend(list);
  select(0);
  groups.push({ figure, show });
};

const text = (variant) => {
  const code = variant.querySelector('pre code').cloneNode(true);
  code.querySelectorAll('[data-code-note]').forEach((note) => note.remove());
  const all = code.textContent.replace(/\n$/, '');
  if (variant.dataset.codeLanguage !== 'shell-session') {
    return all;
  }
  const commands = all.split('\n').filter((line) => /^[$#%>] /.test(line)).map((line) => line.slice(2));
  return commands.length > 0 ? commands.join('\n') : all;
};

const copy = async (button) => {
  const status = button.parentElement.querySelector('[data-code-status]');
  status.textContent = '';
  let said = button.dataset.codeFailed;
  try {
    await navigator.clipboard.writeText(text(button.closest('.block-code__variant')));
    said = button.dataset.codeCopied;
  } catch { /* no clipboard (an insecure address), or not allowed */ }
  // After a moment, so a screen reader says it again when the button is pressed twice.
  setTimeout(() => { status.textContent = said; }, 100);
};

document.querySelectorAll('[data-code]').forEach((figure, number) => {
  if (figure.dataset.codeTabs) {
    makeTabs(figure, number);
  }
  figure.querySelectorAll('[data-code-copy]').forEach((button) => {
    button.hidden = false;
    button.addEventListener('click', () => copy(button));
  });
});
const language = remembered();
if (language) {
  groups.forEach((group) => group.show(language));
}

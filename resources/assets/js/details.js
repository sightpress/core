// "Insert detail" in the page editor (BL-6). Each text field that can hold details gets a menu button (WAI-ARIA menu
// button pattern: Enter, Space or the down arrow open it; arrow keys, Home, End and letters move; Escape and Tab close
// it). Choosing one puts it where the cursor was and goes back to the field, right after it. Under the field, what each
// detail in it says now. Without this script the details are written by hand, from the list on the page.
(() => {
  'use strict';

  const source = document.querySelector('[data-details]');
  if (!source) {
    return;
  }
  const details = [...source.querySelectorAll('[data-detail]')].map((item) => ({
    name: item.dataset.detail,
    label: item.dataset.detailLabel,
    value: item.dataset.detailValue,
    personal: 'detailPersonal' in item.dataset,
  }));
  const words = source.dataset;
  const status = document.createElement('p');
  status.className = 'visually-hidden';
  status.setAttribute('aria-live', 'polite');
  source.after(status);
  const PATTERN = /\{\{\s*([a-z][a-z0-9_]*(?:\.[a-z][a-z0-9_]*)*)\s*(?:\|[^{}]*)?\}\}/g;
  let open = null;

  const add = (field, offered) => {
    const name = document.querySelector(`label[for="${CSS.escape(field.id)}"]`)?.textContent.trim() ?? '';
    const box = document.createElement('div');
    box.className = 'detail-insert';
    const button = document.createElement('button');
    button.type = 'button';
    button.className = 'button button--secondary detail-insert__button';
    const of = document.createElement('span');
    of.className = 'visually-hidden';
    of.textContent = `: ${name}`;
    button.append(words.detailsButton, of);
    button.setAttribute('aria-haspopup', 'menu');
    button.setAttribute('aria-expanded', 'false');
    const values = document.createElement('ul');
    values.className = 'detail-insert__values';
    let at = null;
    let menu = null;

    const keep = () => { at = [field.selectionStart ?? field.value.length, field.selectionEnd ?? field.value.length]; };
    field.addEventListener('blur', keep);
    const close = (focus) => {
      menu?.remove();
      menu = null;
      open = null;
      button.setAttribute('aria-expanded', 'false');
      if (focus) {
        button.focus();
      }
    };
    const choose = (detail) => {
      const text = `{{ ${detail.name} }}`;
      const [start, end] = at ?? [field.value.length, field.value.length];
      close(false);
      field.focus();
      field.setRangeText(text, start, end, 'end');
      field.dispatchEvent(new Event('input', { bubbles: true }));
      status.textContent = '';
      setTimeout(() => { status.textContent = `${words.detailsInserted} ${detail.label}`; }, 100);
    };
    const show = (index) => {
      open?.();
      menu = document.createElement('ul');
      menu.className = 'detail-insert__menu';
      menu.setAttribute('role', 'menu');
      menu.setAttribute('aria-label', `${words.detailsButton}: ${name}`);
      const items = offered.map((detail) => {
        const row = document.createElement('li');
        row.setAttribute('role', 'none');
        const item = document.createElement('button');
        item.type = 'button';
        item.tabIndex = -1;
        item.setAttribute('role', 'menuitem');
        item.textContent = detail.value ? `${detail.label}: ${detail.value}` : detail.label;
        item.addEventListener('click', () => choose(detail));
        row.append(item);
        menu.append(row);
        return item;
      });
      menu.addEventListener('keydown', (event) => {
        const now = items.indexOf(document.activeElement);
        const to = { ArrowDown: (now + 1) % items.length, ArrowUp: (now - 1 + items.length) % items.length, Home: 0, End: items.length - 1 }[event.key];
        if (to !== undefined) {
          event.preventDefault();
          items[to].focus();
        } else if (event.key === 'Escape') {
          event.preventDefault();
          close(true);
        } else if (event.key === 'Tab') {
          close(true);
        } else if (event.key.length === 1 && event.key !== ' ' && !event.ctrlKey && !event.metaKey && !event.altKey) {
          const letter = event.key.toLowerCase();
          [...items.slice(now + 1), ...items.slice(0, now + 1)].find((item) => item.textContent.toLowerCase().startsWith(letter))?.focus();
        }
      });
      box.append(menu);
      open = () => close(false);
      button.setAttribute('aria-expanded', 'true');
      items[index < 0 ? items.length - 1 : index].focus();
    };
    button.addEventListener('click', () => (menu ? close(true) : show(0)));
    button.addEventListener('keydown', (event) => {
      if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
        event.preventDefault();
        show(event.key === 'ArrowDown' ? 0 : -1);
      }
    });
    box.addEventListener('focusout', (event) => {
      if (menu && event.relatedTarget && !box.contains(event.relatedTarget)) {
        close(false);
      }
    });

    const say = () => {
      const used = new Set([...field.value.matchAll(PATTERN)].map((match) => match[1]));
      values.replaceChildren(...details.filter((detail) => used.has(detail.name)).map((detail) => {
        const item = document.createElement('li');
        item.textContent = `${detail.label}: ${detail.personal ? words.detailsPersonal : detail.value || words.detailsEmpty}`;
        return item;
      }));
      values.hidden = used.size === 0 || values.childElementCount === 0;
    };
    field.addEventListener('input', say);
    box.append(button);
    field.after(box, values);
    say();
  };

  document.addEventListener('pointerdown', (event) => {
    if (open && !event.target.closest?.('.detail-insert')) {
      open();
    }
  });
  document.querySelectorAll('[data-details-field]').forEach((field) => add(field, details));
  (words.detailsShared ?? '').split(' ').forEach((id) => {
    const field = document.getElementById(id);
    if (field) {
      add(field, details.filter((detail) => !detail.personal));
    }
  });
})();

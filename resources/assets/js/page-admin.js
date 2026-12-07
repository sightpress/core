// The page editor works without this script; it only adds to it: the character count of the description is kept up
// to date while typing. It sits in a polite live region and changes only after a short pause, so screen readers
// aren't interrupted at every key.
(() => {
  'use strict';

  document.querySelectorAll('[data-count-for]').forEach((count) => {
    const field = document.getElementById(count.getAttribute('data-count-for') ?? '');
    const max = Number(count.getAttribute('data-count-max') ?? '0');
    if (!(field instanceof HTMLTextAreaElement || field instanceof HTMLInputElement)) {
      return;
    }
    let timer = 0;
    field.addEventListener('input', () => {
      window.clearTimeout(timer);
      timer = window.setTimeout(() => {
        const length = [...field.value].length;
        const over = max > 0 && length > max ? ` That is ${length - max} more than search engines show.` : '';
        count.textContent = `${length} characters. Search engines show about ${max}.${over}`;
      }, 750);
    });
  });
})();

// Small helpers for every page.
'use strict';

// Language pulldown: switch as soon as a language is chosen.
document.querySelectorAll('.lang-picker select').forEach((sel) => {
  sel.addEventListener('change', () => sel.form.submit());
});

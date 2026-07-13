(function (Drupal, once) {
  'use strict';

  function flavourId(input) {
    const match = input.value.match(/\((\d+)\)\s*$/);
    return match ? match[1] : input.value.trim().toLocaleLowerCase();
  }

  function validateEditor(editor) {
    const seen = new Map();
    let duplicate = false;

    editor.querySelectorAll('.lautering-flavour-search').forEach((input) => {
      input.setCustomValidity('');
      input.classList.remove('error');
      const id = flavourId(input);
      if (!id) return;
      if (seen.has(id)) {
        duplicate = true;
        input.setCustomValidity(Drupal.t('Each flavour may be selected only once.'));
        input.classList.add('error');
        seen.get(id).classList.add('error');
      }
      else {
        seen.set(id, input);
      }
    });

    let message = editor.querySelector('.lautering-flavour-duplicate-message');
    if (duplicate && !message) {
      message = document.createElement('div');
      message.className = 'lautering-flavour-duplicate-message messages messages--error';
      message.textContent = Drupal.t('A flavour has been selected more than once.');
      editor.prepend(message);
    }
    else if (!duplicate && message) {
      message.remove();
    }
  }

  Drupal.behaviors.lauteringFlavourEditor = {
    attach(context) {
      once('lautering-flavour-slider', '[data-lautering-flavour-intensity]', context).forEach((slider) => {
        const output = document.createElement('output');
        output.className = 'lautering-flavour-intensity-value';
        output.setAttribute('for', slider.id);
        slider.insertAdjacentElement('afterend', output);
        const update = () => { output.value = `${slider.value}/10`; };
        slider.addEventListener('input', update);
        update();
      });

      once('lautering-flavour-search', '.lautering-flavour-search', context).forEach((input) => {
        const editor = input.closest('.lautering-flavour-editor');
        if (!editor) return;
        input.addEventListener('change', () => validateEditor(editor));
        input.addEventListener('autocompleteclose', () => validateEditor(editor));
        input.addEventListener('input', () => validateEditor(editor));
        validateEditor(editor);
      });
    }
  };
})(Drupal, once);

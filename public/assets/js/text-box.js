// A text box with bold, italic, underline and subscript, for a short note that is
// printed with its formatting. The page holds a .text-box and, right after it, the
// textarea that is saved. The textarea always has the same HTML as the box.
//
// The server decides which tags are kept: InputSanitizer::richText().

document.querySelectorAll('.text-box').forEach(function (box) {
    'use strict';

    const textarea = box.nextElementSibling;
    const text = box.querySelector('.text-box-text');
    const buttons = [...box.querySelectorAll('[data-command]')];

    function save() {
        const empty = text.textContent.trim() === '' && !text.querySelector('li');
        text.classList.toggle('is-empty', empty);
        textarea.value = empty ? '' : text.innerHTML;
    }

    function showPressed() {
        const here = text.contains(document.getSelection().anchorNode);
        buttons.forEach(function (button) {
            button.setAttribute('aria-pressed', here && document.queryCommandState(button.dataset.command));
        });
    }

    function run(command, value) {
        text.focus();
        document.execCommand('styleWithCSS', false, false);  // <b>, not a style: styles are not printed
        document.execCommand(command, false, value);
        save();
        showPressed();
    }

    text.innerHTML = textarea.value || '<p><br></p>';  // so the first line is a paragraph too
    save();
    textarea.style.display = 'none';  // "hidden" loses to Bootstrap's form-control
    box.hidden = false;

    text.addEventListener('input', save);
    // A line is a paragraph, in every browser
    text.addEventListener('focus', () => document.execCommand('defaultParagraphSeparator', false, 'p'));
    // Only the words of what is pasted: the formatting of another program is not printed
    text.addEventListener('paste', function (event) {
        event.preventDefault();
        run('insertText', event.clipboardData.getData('text/plain'));
    });
    text.addEventListener('drop', event => event.preventDefault());
    document.addEventListener('selectionchange', showPressed);
    buttons.forEach(function (button) {
        button.addEventListener('mousedown', event => event.preventDefault());  // the selection stays
        button.addEventListener('click', () => run(button.dataset.command));
    });
    document.querySelector(`label[for="${textarea.id}"]`)?.addEventListener('click', () => text.focus());
});

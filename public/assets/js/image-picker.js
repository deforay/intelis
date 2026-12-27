/**
 * Shows the image that a user picks, before the form is saved.
 *
 *   <div class="image-picker">
 *       <div class="image-picker-preview thumbnail">the saved image, if there is one</div>
 *       <span class="btn btn-default btn-file">
 *           <span class="if-empty">Select image</span><span class="if-chosen">Change</span>
 *           <input type="file" name="logo">
 *       </span>
 *       <button type="button" class="btn btn-default if-chosen" data-image-remove>Remove</button>
 *   </div>
 *
 * clearImagePicker('.logo') empties the picker from a script.
 */
(function () {
    'use strict';

    const SHOWN = ['image/png', 'image/jpeg', 'image/gif'];

    function clear(picker) {
        picker.querySelector('input[type="file"]').value = '';
        picker.querySelector('.image-picker-preview').replaceChildren();
        picker.classList.remove('has-image');
    }

    function show(picker, input) {
        const file = input.files[0];
        if (!file) {
            clear(picker);
            return;
        }
        const preview = picker.querySelector('.image-picker-preview');
        picker.classList.add('has-image');
        preview.replaceChildren(file.name);
        if (!SHOWN.includes(file.type)) {
            return;
        }
        const reader = new FileReader();
        reader.addEventListener('load', function () {
            // The user may have picked another file, or removed this one, in the meantime.
            if (input.files[0] !== file) {
                return;
            }
            const image = document.createElement('img');
            image.src = reader.result;
            image.alt = file.name;
            preview.replaceChildren(image);
        });
        reader.readAsDataURL(file);
    }

    document.addEventListener('change', function (event) {
        const picker = event.target.closest('.image-picker');
        if (picker && event.target.type === 'file') {
            show(picker, event.target);
        }
    });

    document.addEventListener('click', function (event) {
        const picker = event.target.closest('.image-picker');
        if (!picker) {
            return;
        }
        if (event.target.closest('[data-image-remove]')) {
            clear(picker);
        } else if (event.target.closest('.image-picker-preview')) {
            picker.querySelector('input[type="file"]').click();
        }
    });

    window.clearImagePicker = function (selector) {
        // Another part of the page can have the same class, as the logo in the header does.
        document.querySelectorAll(selector).forEach(function (element) {
            if (element.classList.contains('image-picker')) {
                clear(element);
            }
        });
    };
})();

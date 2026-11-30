(function () {
    'use strict';

    const pickers = document.querySelector('.tickloom-pb-color-pickers');
    if (!pickers) return;

    const preset = pickers.form.elements.preset;
    const custom = pickers.querySelector('[name="use_custom_colors"]');
    const colors = pickers.querySelectorAll('input[type="color"]');
    const palettes = JSON.parse(pickers.dataset.palettes);

    function showPresetColors() {
        if (custom.checked) return;
        const palette = palettes[preset.value] || palettes.midnight;
        colors.forEach((picker, index) => { picker.value = palette[index]; });
    }

    preset.addEventListener('change', showPresetColors);
    custom.addEventListener('change', showPresetColors);
    colors.forEach(picker => picker.addEventListener('input', () => { custom.checked = true; }));
}());

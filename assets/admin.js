(function () {
    'use strict';

    const pickers = document.querySelector('.tickloom-pb-color-pickers');
    if (!pickers) return;

    const fields = pickers.form.elements;
    const preset = fields.preset;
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

    const dates = [fields.starts_at, fields.ends_at];
    dates.forEach(date => date.addEventListener('input', () => {
        if (date.value && fields.schedule.value === 'always') fields.schedule.value = 'once';
    }));
    fields.schedule.addEventListener('change', () => {
        if (fields.schedule.value !== 'always') return;
        dates.forEach(date => { date.value = ''; });
        fields.start_fold.value = '';
        fields.end_fold.value = '';
    });
}());

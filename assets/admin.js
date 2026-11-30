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
    pickers.form.querySelectorAll('[data-tickloom-button-color]').forEach(control => {
        const picker = control.querySelector('input[type="color"]');
        const enabled = control.querySelector('input[type="checkbox"]');
        picker.addEventListener('input', () => { enabled.checked = true; });
    });

    const dates = [fields.starts_at, fields.ends_at];
    const weekdays = pickers.form.querySelectorAll('.tickloom-pb-weekdays input[type="checkbox"]');
    const weeklyTimes = [fields.weekly_from, fields.weekly_to];
    dates.forEach(date => date.addEventListener('input', () => {
        if (date.value && fields.schedule.value === 'always') fields.schedule.value = 'once';
    }));
    weekdays.forEach(day => day.addEventListener('change', () => {
        if (day.checked) fields.schedule.value = 'weekly';
    }));
    weeklyTimes.forEach(time => time.addEventListener('input', () => {
        if (time.value) fields.schedule.value = 'weekly';
    }));
    fields.schedule.addEventListener('change', () => {
        if (fields.schedule.value !== 'weekly') {
            weekdays.forEach(day => { day.checked = false; });
            weeklyTimes.forEach(time => { time.value = ''; });
        }
        if (fields.schedule.value !== 'always') return;
        dates.forEach(date => { date.value = ''; });
        fields.start_fold.value = '';
        fields.end_fold.value = '';
    });
}());

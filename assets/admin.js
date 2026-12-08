(function () {
    'use strict';

    const pickers = document.querySelector('.tickloom-pb-color-pickers');
    if (!pickers) return;

    const fields = pickers.form.elements;
    const preset = fields.preset;
    const custom = pickers.querySelector('[name="use_custom_colors"]');
    const colors = pickers.querySelectorAll('[data-tickloom-color]');
    const palettes = JSON.parse(pickers.dataset.palettes);
    const hexPattern = '#?([a-fA-F0-9]{3}|[a-fA-F0-9]{6})';

    function syncPicker(control) {
        const value = control.querySelector('input[type="text"]').value;
        const digits = value.startsWith('#') ? value.slice(1) : value;
        if (/^[a-f0-9]{3}$/i.test(digits)) {
            control.querySelector('input[type="color"]').value = '#' + Array.from(digits, c => c + c).join('');
        } else if (/^[a-f0-9]{6}$/i.test(digits)) {
            control.querySelector('input[type="color"]').value = '#' + digits;
        }
    }

    function showPresetColors() {
        if (custom.checked) return;
        const palette = palettes[preset.value] || palettes.midnight;
        colors.forEach((control, index) => {
            control.querySelector('input[type="text"]').value = palette[index];
            syncPicker(control);
        });
    }

    preset.addEventListener('change', showPresetColors);
    custom.addEventListener('change', showPresetColors);
    pickers.form.querySelectorAll('[data-tickloom-color]').forEach(control => {
        const text = control.querySelector('input[type="text"]');
        const pickerLabel = control.querySelector('[data-tickloom-picker]');
        const picker = pickerLabel.querySelector('input');
        const enabled = pickers.contains(control) ? custom : control.closest('[data-tickloom-button-color]')?.querySelector('input[type="checkbox"]');
        function updatePattern() {
            if (!enabled || enabled.checked) text.pattern = hexPattern;
            else text.removeAttribute('pattern');
        }
        text.addEventListener('input', () => {
            if (enabled && !enabled.checked) {
                enabled.checked = true;
                enabled.dispatchEvent(new Event('change', { bubbles: true }));
            }
            syncPicker(control);
        });
        picker.addEventListener('input', () => {
            text.value = picker.value.toUpperCase();
            text.dispatchEvent(new Event('input', { bubbles: true }));
        });
        enabled?.addEventListener('change', updatePattern);
        pickers.form.addEventListener('tickloom-pb-preset-applied', () => {
            updatePattern();
            syncPicker(control);
        });
        updatePattern();
        syncPicker(control);
        pickerLabel.hidden = false;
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

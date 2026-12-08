(() => {
    'use strict';

    const form = document.getElementById('tickloom-pb-editor');
    const controls = document.getElementById('tickloom-pb-preset-controls');
    const footer = document.getElementById('tickloom-pb-preset-save-controls');
    if (!form || !controls || !footer || typeof window.fetch !== 'function') return;

    const choose = document.getElementById('tickloom-pb-saved-preset');
    const apply = document.getElementById('tickloom-pb-apply-preset');
    const remove = document.getElementById('tickloom-pb-delete-preset');
    const save = document.getElementById('tickloom-pb-save-preset');
    const name = document.getElementById('tickloom-pb-preset-name');
    const status = document.getElementById('tickloom-pb-preset-status');
    const saveStatus = document.getElementById('tickloom-pb-preset-save-status');
    const fields = new Set(JSON.parse(controls.dataset.fields));
    const message = document.getElementById('tickloom_pb_message');
    const css = document.getElementById('tickloom-pb-css');
    const editor = () => window.tinymce?.get('tickloom_pb_message');
    const codeMirror = () => css?.nextElementSibling?.CodeMirror;
    let busy = false;

    function buttons() {
        apply.disabled = remove.disabled = busy || !choose.value;
        save.disabled = choose.disabled = busy;
    }

    async function request(operation, output, done) {
        if (busy) return;
        busy = true;
        buttons();
        output.textContent = '';
        output.classList.remove('tickloom-pb-field-error');
        const body = new FormData();
        body.set('action', 'tickloom_pb_preset');
        body.set('preset_nonce', controls.dataset.nonce);
        body.set('preset_operation', operation);
        if (operation === 'save') {
            for (const [key, value] of new FormData(form)) {
                if (fields.has(key)) body.set(key, value);
            }
            const visual = editor();
            if (visual && !visual.isHidden()) body.set('message_html', visual.getContent());
            const code = codeMirror();
            if (code) body.set('custom_css', code.getValue());
            body.set('preset_name', name.value);
        } else {
            body.set('preset_id', choose.value);
        }
        try {
            const endpoint = new URL(controls.dataset.url, window.location.href);
            if (endpoint.origin !== window.location.origin) throw new Error('Invalid preset endpoint');
            const response = await window.fetch(endpoint, { method: 'POST', credentials: 'same-origin', redirect: 'error', body });
            const result = await response.json();
            if (!response.ok || !result.success) {
                output.classList.add('tickloom-pb-field-error');
                output.textContent = result.data?.message || controls.dataset.error;
            } else {
                done(result.data);
            }
        } catch {
            output.classList.add('tickloom-pb-field-error');
            output.textContent = controls.dataset.error;
        } finally {
            busy = false;
            buttons();
        }
    }

    save.addEventListener('click', () => request('save', saveStatus, ({ id, name: label }) => {
        choose.add(new Option(label, id));
        choose.value = id;
        name.value = '';
        saveStatus.textContent = controls.dataset.saved;
    }));
    name.addEventListener('keydown', event => {
        if (event.key === 'Enter' && !event.isComposing) {
            event.preventDefault();
            save.click();
        }
    });
    apply.addEventListener('click', () => request('read', status, data => {
        for (const [key, value] of Object.entries(data)) {
            if (!fields.has(key) || typeof value !== 'string') continue;
            const field = form.elements.namedItem(key);
            if (!field) continue;
            if (field.type === 'checkbox') field.checked = value === '1';
            else field.value = value;
        }
        if (message) editor()?.setContent(message.value);
        if (css) codeMirror()?.setValue(css.value);
        form.dispatchEvent(new Event('tickloom-pb-preset-applied'));
        status.textContent = controls.dataset.applied;
    }));
    remove.addEventListener('click', () => {
        if (!choose.value || !window.confirm(controls.dataset.confirm)) return;
        request('delete', status, () => {
            choose.remove(choose.selectedIndex);
            choose.value = '';
            status.textContent = controls.dataset.deleted;
        });
    });
    choose.addEventListener('change', buttons);
    controls.hidden = footer.hidden = false;
    buttons();
})();

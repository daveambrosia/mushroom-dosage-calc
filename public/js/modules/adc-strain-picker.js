/**
 * Searchable strain picker — part of calculator.js.
 * Keep the select as the source of grouped options and the native fallback.
 */
    function updateStrainTrigger() {
        const { strainTrigger, strainSelect } = elements;
        if (!strainTrigger) return;
        const option = strainSelect.selectedOptions[0] || strainSelect.options[0];
        const code = option.dataset.code;
        strainTrigger.textContent = option.text + (code ? ' · ' + code : '');
        strainTrigger.disabled = !state._strainsLoaded && !state.strains.length;
    }

    function initStrainPicker() {
        const select = elements.strainSelect;
        const dialog = document.createElement('dialog');
        if (!select || !dialog.showModal) return;

        const trigger = document.createElement('button');
        trigger.type = 'button';
        trigger.id = 'adc-strain-trigger';
        trigger.className = 'adc-select';
        trigger.setAttribute('aria-haspopup', 'dialog');
        const label = select.labels[0];
        label.id = 'adc-strain-label';
        label.htmlFor = trigger.id;
        trigger.setAttribute('aria-labelledby', label.id + ' ' + trigger.id);
        select.hidden = true;
        select.after(trigger);
        elements.strainTrigger = trigger;
        updateStrainTrigger();

        dialog.id = 'adc-strain-picker';
        dialog.setAttribute('aria-labelledby', 'adc-picker-title');
        dialog.innerHTML = `
            <div class="adc-picker-header">
                <strong id="adc-picker-title">Choose a strain</strong>
                <button type="button" aria-label="Close strain picker">×</button>
            </div>
            <div class="adc-picker-search">
                <input type="search" aria-label="Search by name or code" placeholder="Search by name or code" autocomplete="off" autofocus>
                <button type="button" aria-label="Clear search" hidden>Clear</button>
            </div>
            <div role="status"></div>
            <div class="adc-picker-list" role="region" aria-label="Strains"></div>`;
        elements.calculator.append(dialog);
        const search = dialog.querySelector('input');
        const clear = dialog.querySelector('.adc-picker-search button');
        const status = dialog.querySelector('[role="status"]');
        const list = dialog.querySelector('.adc-picker-list');

        function render() {
            const query = search.value.trim().toLowerCase();
            clear.hidden = !search.value;
            const results = document.createDocumentFragment();
            let group;
            let heading;
            let count = 0;
            for (const option of select.options) {
                const code = option.dataset.code || '';
                if (option.disabled || ![option.text, code].some(text => text.toLowerCase().includes(query))) continue;
                if (option.parentElement !== select && option.parentElement !== group) {
                    group = option.parentElement;
                    heading = document.createElement('div');
                    heading.id = 'adc-picker-group-' + count;
                    heading.className = 'adc-picker-group';
                    heading.textContent = group.label;
                    results.append(heading);
                }
                const row = document.createElement('button');
                row.type = 'button';
                row.value = option.value;
                row.textContent = option.text;
                if (heading) row.setAttribute('aria-describedby', heading.id);
                if (option.selected) row.setAttribute('aria-current', 'true');
                if (code) {
                    const badge = document.createElement('span');
                    badge.textContent = code;
                    row.append(badge);
                }
                results.append(row);
                count++;
            }
            list.replaceChildren(results);
            list.scrollTop = 0;
            status.textContent = count ? count + (count === 1 ? ' result' : ' results')
                : query ? 'No matches. Try another name or code.' : 'No strains available.';
        }

        trigger.addEventListener('click', () => {
            search.value = '';
            render();
            dialog.showModal();
            list.querySelector('[aria-current]')?.scrollIntoView({ block: 'center' });
        });
        dialog.querySelector('.adc-picker-header button').addEventListener('click', () => dialog.close());
        dialog.addEventListener('click', e => {
            if (e.target !== dialog) return;
            const rect = dialog.getBoundingClientRect();
            if (e.clientX < rect.left || e.clientX > rect.right || e.clientY < rect.top || e.clientY > rect.bottom) dialog.close();
        });
        search.addEventListener('input', render);
        clear.addEventListener('click', () => {
            search.value = '';
            render();
            search.focus();
        });
        list.addEventListener('click', e => {
            const row = e.target.closest('button');
            if (!row) return;
            select.value = row.value;
            dialog.close();
            select.dispatchEvent(new window.Event('change', { bubbles: true }));
        });
        dialog.addEventListener('keydown', e => {
            if (e.isComposing || (e.target !== search && !list.contains(e.target))) return;
            if (e.key === 'Enter' && e.target === search) {
                e.preventDefault();
                const matches = list.querySelectorAll('button');
                if (matches.length === 1) matches[0].click();
                else matches[0]?.focus();
                return;
            }
            if (e.key !== 'ArrowDown' && e.key !== 'ArrowUp') return;
            e.preventDefault();
            const rows = Array.from(list.querySelectorAll('button'));
            const index = rows.indexOf(e.target);
            if (e.key === 'ArrowDown') rows[index + 1]?.focus();
            else if (index === 0) search.focus();
            else rows[index < 0 ? rows.length - 1 : index - 1]?.focus();
        });
    }

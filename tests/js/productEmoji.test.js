import { expect, it } from 'vitest';
import fs from 'node:fs';
import path from 'node:path';

const source = ['constants', 'state', 'math', 'render', 'product-picker'].map(name =>
    fs.readFileSync(path.resolve(__dirname, '../../public/js/modules/adc-' + name + '.js'), 'utf8')).join('\n');
const calculator = new Function('elements', source + '\nreturn {state, initProductPicker, populateStrainSelect, populateEdibleSelect};');

// WordPress scans the children of each inserted node, skipping excluded subtrees.
// Checking synchronously after rendering misses this delayed image substitution.
function scan(root) {
    for (const child of [...root.childNodes]) {
        if (child.nodeType === 3 && child.data.includes('🍄')) {
            child.replaceWith(document.createElement('img'));
        } else if (child.nodeType === 1 && !child.classList.contains('wp-exclude-emoji')) {
            scan(child);
        }
    }
}

it.each(['strain', 'edible'])('keeps %s names searchable after emoji fallback', async type => {
    const container = document.createElement('div');
    container.innerHTML = '<label for="product">Product</label><select id="product"></select>';
    document.body.replaceChildren(container);
    const select = container.querySelector('select');
    const elements = { calculator: container, [type + 'Select']: select };
    const { state, initProductPicker, populateStrainSelect, populateEdibleSelect } = calculator(elements);
    const name = '🍄 👩🏽‍🍳 &copy; %20 <test>';
    const plural = type === 'strain' ? 'Strains' : 'Edibles';
    state[type + 's'] = [{ name, shortCode: 'CAT' }];
    state[type + 'Id'] = 'CAT';
    state['scanned' + plural] = { scan: { name } };
    state['custom' + plural] = { user: { name } };
    const observer = new MutationObserver(records => {
        for (const record of records) for (const node of record.addedNodes) {
            const root = node.nodeType === 3 ? node.parentElement : node;
            if (root) scan(root);
        }
    });
    observer.observe(container, { childList: true, subtree: true });
    const original = HTMLDialogElement.prototype.showModal;
    const scroll = HTMLElement.prototype.scrollIntoView;
    HTMLElement.prototype.scrollIntoView = () => {};
    HTMLDialogElement.prototype.showModal = () => {};
    try {
        (type === 'strain' ? populateStrainSelect : populateEdibleSelect)();
        const update = initProductPicker(select, type, 'Select', 'name', 'Products', () => false);
        await Promise.resolve();
        expect([...select.querySelectorAll('optgroup option')].map(o => o.text)).toEqual([name, name, name]);
        update();
        await Promise.resolve();
        const trigger = container.querySelector('.adc-product-trigger');
        expect(trigger.textContent).toBe(name);
        expect(select.value).toBe('CAT');
        trigger.click();
        const search = container.querySelector('input');
        search.value = '🍄';
        search.dispatchEvent(new Event('input'));
        await Promise.resolve();
        const rows = container.querySelectorAll('.adc-picker-list button');
        expect(rows).toHaveLength(3);
        expect(rows[0].textContent).toBe(name);
    } finally {
        observer.disconnect();
        HTMLDialogElement.prototype.showModal = original;
        HTMLElement.prototype.scrollIntoView = scroll;
        container.remove();
    }
});

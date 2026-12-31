const { test, expect } = require('./fixture.cjs');

const saved = '[data-adc-maker-saved-list] li';
const submit = '[data-adc-maker-submit]';
const feedback = '[data-adc-maker-feedback]';

async function generate(page, name, potency) {
    await page.getByLabel('Product name').fill(name);
    await page.getByLabel(/^Psilocybin/).fill(potency);
    await page.locator('[data-adc-maker-generate]').click();
    await expect(page.locator('[data-adc-maker-url]')).toHaveValue(new RegExp('n_' + name + '~pb_' + potency));
}

async function download(page, button, filename) {
    const pending = page.waitForEvent('download');
    await button.click();
    const file = await pending;
    expect(file.suggestedFilename()).toBe(filename);
    expect(await file.failure()).toBeNull();
    await file.delete();
}

test('BUG-008 showing A after generating B submits and marks only A, including after retry', async ({ page, baseURL }) => {
    await page.goto(new URL('/?pagename=maker', baseURL).href);
    const bodies = [];
    page.on('dialog', dialog => dialog.accept('fixture@example.org'));
    await page.route(/submit/i, route => {
        bodies.push(route.request().postDataJSON());
        return route.fulfill({ status: bodies.length === 1 ? 500 : 200, json: { success: bodies.length > 1 } });
    });
    await generate(page, 'First', '5000');
    await generate(page, 'Second', '6000');
    const first = page.locator(saved).filter({ hasText: 'First' });
    const second = page.locator(saved).filter({ hasText: 'Second' });
    await first.getByText('Show QR').click();
    await expect(page.locator('[data-adc-maker-url]')).toHaveValue(/n_First~pb_5000/);
    await page.locator(submit).click();
    await expect(page.locator(feedback)).toContainText(/error|try again/i);
    expect(bodies[0].data).toMatchObject({ name: 'First', psilocybin: 5000 });
    await expect(first).toContainText('Local only');
    await page.locator(submit).click();
    await expect(first).toContainText('Submitted');
    expect(bodies[1].data).toEqual(bodies[0].data);
    await expect(second).toContainText('Local only');
    await page.reload();
    await expect(first).toContainText('Submitted');
    await expect(second).toContainText('Local only');
    await second.getByText('Show QR').click();
    await page.getByLabel('Product name').fill('Changed');
    await expect(page.locator(submit)).toBeHidden();
    await expect(page.locator('[data-adc-maker-download]')).toBeHidden();
});

test('BUG-008 saved downloads leave the selected preview and filename intact', async ({ page, baseURL }) => {
    await page.goto(new URL('/?pagename=maker', baseURL).href);
    await generate(page, 'First', '5000');
    await generate(page, 'Second', '6000');
    const pixels = () => page.locator('[data-adc-maker-canvas]').evaluate(canvas => canvas.toDataURL());
    const original = await pixels();
    const first = page.locator(saved).filter({ hasText: 'First' });
    await download(page, first.getByText('Download PNG'), 'qr-first.png');
    expect((await pixels()) === original).toBe(true);
    await first.getByText('Show QR').click();
    await download(page, page.locator('[data-adc-maker-download]'), 'qr-first.png');
});

for (const problem of ['getter', 'quota', 'mixed']) {
    test('BUG-021 maker preview and download survive ' + problem + ' storage', async ({ page, baseURL }) => {
        await page.addInitScript(mode => {
            if (mode === 'getter') Object.defineProperty(window, 'localStorage', { get() { throw new Error('blocked'); } });
            if (mode === 'quota') Storage.prototype.setItem = () => { throw new DOMException('full', 'QuotaExceededError'); };
            if (mode === 'mixed') localStorage.setItem('adc_maker_qr_v1', JSON.stringify({ records: [null, {
                id: 'ok', type: 'strain', status: 'local', fields: { name: 'Existing', psilocybin: 1000 }, url: '/?d=t_s~n_Existing~pb_1000',
            }] }));
        }, problem);
        await page.goto(new URL('/?pagename=maker', baseURL).href);
        await generate(page, 'Offline', '5000');
        if (problem === 'mixed') {
            await expect(page.locator(saved)).toHaveCount(2);
            await expect(page.locator(saved).first()).toContainText('Existing');
        } else {
            await expect(page.locator(feedback)).toContainText(/not saved/i);
            await expect(page.locator(saved)).toHaveCount(0);
        }
        await download(page, page.locator('[data-adc-maker-download]'), 'qr-offline.png');
    });
}

test('BUG-027 duplicate maker submission hides the existing code and keeps the draft local', async ({ page, baseURL }) => {
    await page.goto(new URL('/?pagename=maker', baseURL).href);
    page.on('dialog', dialog => dialog.accept('fixture@example.org'));
    await page.route(/submit/i, route => route.fulfill({
        status: 409,
        json: { code: 'duplicate_product', message: 'This product is already in the catalog. Search for it by name under Mushroom Strain.', data: { short_code: 'TEST-001' } },
    }));
    await generate(page, 'Sample', '5000');
    await page.locator(submit).click();
    await expect(page.locator(feedback)).toHaveText('This product is already in the catalog. Search for it by name under Mushroom Strain.');
    await expect(page.locator(submit)).toBeEnabled();
    await expect(page.locator(saved).first()).toContainText('Local only');
    await page.reload();
    await expect(page.locator(saved).first()).toContainText('Local only');
});

test('BUG-031 pending maker duplicate shows only the review message and keeps the draft local', async ({ page, baseURL }) => {
    await page.goto(new URL('/?pagename=maker', baseURL).href);
    page.on('dialog', dialog => dialog.accept('fixture@example.org'));
    const message = 'This product is already awaiting review.';
    await page.route(/submit/i, route => route.fulfill({
        status: 409,
        json: { code: 'duplicate_pending', message, data: { status: 409 } },
    }));
    await generate(page, 'Sample', '5000');
    await page.locator(submit).click();
    await expect(page.locator(feedback)).toHaveText(message);
    await expect(page.locator(submit)).toBeEnabled();
    await expect(page.locator(saved).first()).toContainText('Local only');
    await page.reload();
    await expect(page.locator(saved).first()).toContainText('Local only');
});

test('BUG-008 an unsuccessful response cannot mark a record as submitted', async ({ page, baseURL }) => {
    await page.goto(new URL('/?pagename=maker', baseURL).href);
    page.on('dialog', dialog => dialog.accept('fixture@example.org'));
    await page.route(/submit/i, route => route.fulfill({ json: { success: false } }));
    await generate(page, 'Rejected', '5000');
    await page.locator(submit).click();
    await expect(page.locator(feedback)).toContainText(/error|try again/i);
    await expect(page.locator(submit)).toBeEnabled();
    await page.reload();
    await expect(page.locator(saved)).toContainText('Local only');
});

test('BUG-008 switching preview while a submission is pending updates the original badge only', async ({ page, baseURL }) => {
    await page.goto(new URL('/?pagename=maker', baseURL).href);
    page.on('dialog', dialog => dialog.accept('fixture@example.org'));
    let accept;
    const response = new Promise(resolve => { accept = resolve; });
    await page.route(/submit/i, async route => {
        await response;
        return route.fulfill({ json: { success: true, id: 7 } });
    });
    await generate(page, 'First', '5000');
    await generate(page, 'Second', '6000');
    const first = page.locator(saved).filter({ hasText: 'First' });
    const second = page.locator(saved).filter({ hasText: 'Second' });
    const pending = page.waitForRequest(/submit/i);
    await page.locator(submit).click();
    try {
        expect((await pending).postDataJSON().data).toMatchObject({ name: 'Second', psilocybin: 6000 });
        await first.getByText('Show QR').click();
        await expect(page.locator('[data-adc-maker-url]')).toHaveValue(/n_First~pb_5000/);
        await expect(page.locator(submit)).toBeDisabled();
    } finally {
        accept();
    }
    await expect(second).toContainText('Submitted');
    await expect(first).toContainText('Local only');
    await expect(page.locator(submit)).toBeEnabled();
    await expect(page.locator('[data-adc-maker-url]')).toHaveValue(/n_First~pb_5000/);
});

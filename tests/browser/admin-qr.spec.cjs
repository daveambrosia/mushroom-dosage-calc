const { test, expect, loginAdmin } = require('./fixture.cjs');

test.use({ trace: 'off' });

test('admin generator draws a QR with the public maker library', async ({ page, baseURL }) => {
    const password = process.env.ADC_TEST_ADMIN_PASSWORD;
    const { origin, hostname } = new URL(baseURL);
    test.skip(!process.env.ADC_TEST_URL || !password || !['127.0.0.1', 'localhost', '[::1]'].includes(hostname),
        'Requires the disposable loopback WordPress admin fixture.');
    const libraries = [];
    page.on('request', request => {
        const path = new URL(request.url()).pathname;
        if (path.endsWith('/qrcode.min.js')) libraries.push(path);
    });
    await loginAdmin(page, origin, password);
    await page.goto(origin + '/wp-admin/admin.php?page=dosage-calculator-qr-generator');
    expect(libraries).toEqual(['/wp-content/plugins/ambrosia-dosage-calculator/public/js/vendor/qrcode.min.js']);
    const choose = page.getByRole('button', { name: 'Choose strains' });
    await choose.click({ timeout: 5000 });
    const dialog = page.getByRole('dialog', { name: 'Choose strains' });
    const search = dialog.getByRole('searchbox');
    await search.fill('qa-strain');
    await dialog.getByRole('checkbox', { name: /Fixture strain/ }).check();
    await search.fill('Reserved strain');
    await dialog.getByRole('checkbox', { name: /scan-123/ }).check();
    await dialog.getByRole('button', { name: 'Done' }).click();
    await expect(page.locator('#adc-qr-strain-summary')).toContainText('Fixture strain');
    await choose.click();
    const other = dialog.getByRole('checkbox', { name: /scan-123/ });
    await other.uncheck();
    await dialog.getByRole('button', { name: 'Cancel' }).click();
    await choose.click();
    await expect(other).toBeChecked();
    await other.uncheck();
    await dialog.getByRole('button', { name: 'Done' }).click();
    await expect(page.locator('#adc-qr-strain-summary')).not.toContainText('scan-123');
    await page.locator('#adc-generate-qr').click();
    const canvas = page.locator('#adc-qr-preview-area canvas');
    await expect(canvas).toBeVisible();
    // A missing library still leaves a blank canvas in the preview.
    expect(await canvas.evaluate(element => {
        const { data } = element.getContext('2d').getImageData(0, 0, element.width, element.height);
        return new Set(new Uint32Array(data.buffer)).size;
    })).toBeGreaterThan(1);

    await page.locator('.adc-qr-tab[data-tab="edibles"]').click();
    const edibles = page.getByRole('button', { name: 'Choose edibles' });
    await edibles.click({ timeout: 3000 });
    const batch = page.getByRole('dialog', { name: 'Choose edibles' });
    const filter = batch.getByRole('searchbox');
    await expect(filter).toBeFocused();
    const list = batch.locator('.adc-qr-list');
    await expect(list).not.toContainText('SAMPLE-0');
    await list.getByRole('checkbox').last().scrollIntoViewIfNeeded();
    expect(await list.evaluate(el => el.scrollTop)).toBeGreaterThan(0);
    await expect(filter).toBeInViewport();
    await filter.fill(' north FARM ');
    await expect(batch.getByRole('status')).toHaveText('10 results');
    await filter.fill(' qa-EDI ');
    const fixture = batch.getByRole('checkbox', { name: /Fixture edible/ });
    await fixture.check();
    await filter.fill('Reserved edible');
    const reserved = batch.getByRole('checkbox', { name: /user-456/ });
    await reserved.check();
    await batch.getByRole('button', { name: 'Done' }).click();
    const summary = page.locator('#adc-qr-edible-summary');
    await expect(summary).toContainText('Fixture edible (QA-EDIBLE)');
    await expect(summary).toContainText('user-456');
    for (const action of ['Cancel', 'Escape']) {
        await edibles.click();
        await expect(fixture).toBeChecked();
        await expect(reserved).toBeChecked();
        await fixture.uncheck();
        await filter.fill('no match');
        await expect(batch.getByRole('status')).toContainText('No matches');
        if (action === 'Escape') await filter.press('Escape');
        else await batch.getByRole('button', { name: action }).click();
        await expect(edibles).toBeFocused();
    }
    // Observe the actual text sent to the QR library, including the hidden tab.
    await page.evaluate(() => {
        const draw = window.QRCode.toCanvas;
        window.printed = [];
        window.QRCode.toCanvas = function (canvas, url, ...args) {
            window.printed.push(url);
            return draw.call(this, canvas, url, ...args);
        };
    });
    await page.locator('#adc-generate-qr').click();
    await expect(canvas).toHaveCount(3);
    const codes = ['QA-STRAIN', 'QA-EDIBLE', 'user-456'];
    expect(await page.evaluate(() => window.printed)).toEqual(codes.map(code => origin + '/?adc_code=' + code));
    await page.locator('#qr-format').selectOption('legacy');
    await page.locator('#adc-generate-qr').click();
    expect(await page.evaluate(() => window.printed.slice(3))).toEqual(codes.map((code, index) =>
        baseURL + '&code=' + code + '&type=' + (index ? 'edible' : 'strain')));
});

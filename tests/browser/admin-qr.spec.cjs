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
});

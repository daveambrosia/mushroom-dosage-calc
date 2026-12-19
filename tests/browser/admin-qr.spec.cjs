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
    await page.locator('#adc-strain-list input[value="QA-STRAIN"]').check();
    await page.locator('#adc-generate-qr').click();
    const canvas = page.locator('#adc-qr-preview-area canvas');
    await expect(canvas).toBeVisible();
    // A missing library still leaves a blank canvas in the preview.
    expect(await canvas.evaluate(element => {
        const { data } = element.getContext('2d').getImageData(0, 0, element.width, element.height);
        return new Set(new Uint32Array(data.buffer)).size;
    })).toBeGreaterThan(1);
});

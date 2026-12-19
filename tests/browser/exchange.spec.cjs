const { test, expect, loginAdmin } = require('./fixture.cjs');

test.use({ trace: 'off' });

test('authenticated CSV and JSON downloads agree across AJAX and REST', async ({ page, baseURL }) => {
    const password = process.env.ADC_TEST_ADMIN_PASSWORD;
    const { origin, hostname } = new URL(baseURL);
    test.skip(!process.env.ADC_TEST_URL || !password || !['127.0.0.1', 'localhost', '[::1]'].includes(hostname),
        'Requires the disposable loopback WordPress admin fixture.');
    await loginAdmin(page, origin, password);
    const ajax = origin + '/wp-admin/admin-ajax.php';
    const api = origin + '/?rest_route=/adc/v1/admin/';
    const nonce = await (await page.request.get(ajax + '?action=rest-nonce')).text();
    for (const token of ['', 'invalid']) {
        for (const action of ['adc_delete_strain', 'adc_delete_edible', 'adc_set_active_template', 'adc_export']) {
            const result = await page.request.post(ajax, { form: { action, nonce: token, _wpnonce: token } });
            expect(result.status()).toBe(403);
        }
        const response = await page.request.get(api + 'submissions', { headers: token ? { 'X-WP-Nonce': token } : {} });
        expect([401, 403]).toContain(response.status());
    }
    for (const type of ['strains', 'edibles']) {
        await page.goto(origin + '/wp-admin/admin.php?page=dosage-calculator-' + type);
        for (const format of ['csv', 'json']) {
            const href = await page.locator('a[href*="action=adc_export"][href*="format=' + format + '"]').first().getAttribute('href');
            const admin = await page.request.get(href);
            const rest = await page.request.get(api + type + '/export&format=' + format, { headers: { 'X-WP-Nonce': nonce } });
            for (const response of [admin, rest]) {
                expect(response.status()).toBe(200);
                expect(response.headers()['cache-control']).toContain('no-store');
                expect(response.headers()['content-disposition']).toContain('attachment');
            }
            if (format === 'json') {
                const rows = await rest.json();
                expect(Array.isArray(rows)).toBe(true);
                expect(rows).toEqual(await admin.json());
            } else {
                expect(await rest.text()).toEqual(await admin.text());
            }
        }
    }
});

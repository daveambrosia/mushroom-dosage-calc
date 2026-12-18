const { defineConfig } = require('@playwright/test');
const { execFileSync } = require('node:child_process');
const { tmpdir } = require('node:os');
const { join } = require('node:path');

const url = process.env.ADC_TEST_URL ||
    execFileSync('wp', ['option', 'get', 'home'], { encoding: 'utf8' }).trim().replace(/\/$/, '') + '/calculator/';

const target = new URL(url);
if (!['localhost', '127.0.0.1', '[::1]'].includes(target.hostname) && !target.hostname.endsWith('.ts.net')) {
    throw new Error('Only loopback and private Tailscale test sites are allowed');
}

module.exports = defineConfig({
    testDir: __dirname,
    outputDir: join(tmpdir(), 'adc-playwright-' + process.getuid()),
    reporter: 'dot',
    workers: 1,
    forbidOnly: true,
    projects: [
        { name: 'desktop' },
        { name: 'mobile', use: { viewport: { width: 390, height: 844 }, isMobile: true, hasTouch: true } },
    ],
    use: {
        baseURL: url,
        screenshot: 'only-on-failure',
        trace: 'retain-on-failure',
    },
});

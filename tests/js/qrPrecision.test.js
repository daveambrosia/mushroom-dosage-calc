import { describe, expect, it } from 'vitest';
import fs from 'node:fs';
import path from 'node:path';

const dir = path.resolve(__dirname, '../../public/js/modules');
const qr = require(path.join(dir, 'adc-maker-qr.js'));
// Exercise the scanner itself. Builder-only tests missed parseInt truncation.
const source = ['constants', 'state', 'modals'].map(name =>
    fs.readFileSync(path.join(dir, 'adc-' + name + '.js'), 'utf8')).join('\n');
const scanner = new Function(source + '\nreturn {parseCompactData, compactToStrain, compactToEdible, parseLegacyData, parseEdibleLegacyParams};')();

// The server counts a failed scan without sending any client-side diagnostics.
// Use one set of inputs to keep that classification aligned with the real scanner.
const samples = JSON.parse(fs.readFileSync(path.resolve(__dirname, '../fixtures/qr-scans.json'), 'utf8'));
it.each(samples)('IMP-006 scanner verdict for %s', (query, failure) => {
    const params = new URLSearchParams(query);
    let product;
    if (params.has('d')) {
        const parsed = scanner.parseCompactData(params.get('d'));
        product = parsed && (parsed.type === 'strain' ? scanner.compactToStrain(parsed) : scanner.compactToEdible(parsed));
    } else if (params.has('data')) {
        product = scanner.parseLegacyData(params.get('data'));
    } else if (params.has('strain') && (params.get('type') || params.get('t')) !== 'edible') {
        product = params.get('strain') && scanner.compactToStrain(Object.fromEntries(params));
    } else {
        product = scanner.parseEdibleLegacyParams(params);
    }
    expect(Boolean(product)).toBe(failure === null);
});

for (const [type, maximum] of [['strain', 50000], ['edible', 500000]]) {
    describe('BUG-004 ' + type + ' QR precision', () => {
        const product = { name: 'Sample', total_mg: 10, pieces_per_package: 10 };
        const scan = d => {
            const parsed = scanner.parseCompactData(d);
            return type === 'strain' ? scanner.compactToStrain(parsed) : scanner.compactToEdible(parsed);
        };
        it.each([1, maximum])('keeps %i exactly', amount => {
            const fields = { ...product, psilocybin: amount };
            expect(qr.validate(type, fields).valid).toBe(true);
            const url = qr.buildCompactUrl(type, fields, 'https://example.org/?page_id=2');
            expect(scan(new URL(url).searchParams.get('d')).psilocybin).toBe(amount);
        });
        it.each([0.9, 1.9, -1, maximum + 1, Infinity])('rejects %s including as a secondary compound', value => {
            const fields = { ...product, psilocybin: 1, psilocin: value };
            expect.soft(qr.validate(type, fields).valid).toBe(false);
            expect.soft(() => qr.buildCompactUrl(type, fields, '/')).toThrow();
            const prefix = type === 'edible' ? 't_e~pp_10' : 't_s';
            expect(scan(prefix + '~n_Test~pb_1~pc_' + value)).toBeNull();
        });
    });
}

it('BUG-004 legacy data rejects fractional mcg and preserves decimal mg with whole mcg', () => {
    expect.soft(scanner.parseLegacyData('name:Legacy,psilocybin:1.9')).toBeNull();
    expect(scanner.parseLegacyData('name:Legacy,psilocybin:1').psilocybin).toBe(1);
    const legacy = params => scanner.parseEdibleLegacyParams(new URLSearchParams('pname=Legacy&' + params));
    expect.soft(legacy('total_mg=1&pieces=2&pieces_per_package=10')).toBeNull();
    expect.soft(legacy('total_mg=1&pieces=2&pieces_per_package=2').psilocybin).toBe(500);
    expect.soft(legacy('total_mg=1.9&pieces=2').psilocybin).toBe(950);
    expect.soft(legacy('total_mg=1&pieces=1.5')).toBeNull();
    expect.soft(legacy('total_mg=0.0009&pieces=1')).toBeNull();
});

it('BUG-004 maker rejects conflicting piece counts in either URL format', () => {
    const data = { name: 'Alias', psilocybin: 1000, total_mg: 10, pieces: 2, pieces_per_package: 10 };
    expect.soft(qr.validate('edible', data).valid).toBe(false);
    for (const build of [qr.buildCompactUrl, qr.buildLegacyUrl]) {
        expect.soft(() => build('edible', data, '/')).toThrow();
        expect(() => build('edible', { ...data, pieces: 10 }, '/')).not.toThrow();
    }
});

import { describe, it, expect } from 'vitest';
import equivalents from '../fixtures/equivalents.json';
import fs from 'node:fs';
import path from 'node:path';

// adc-math.js is an IIFE fragment of calculator.js, not a module, so build a
// harness: evaluate constants + a state stub + the math module inside a
// Function scope and return the pure functions under test. getUnitName reads
// state/getCurrentEdible, so the stub keeps edible selection empty (unit
// falls back to 'piece'/'pieces').
const MODULES = path.resolve(__dirname, '../../public/js/modules');
const src = [
	fs.readFileSync(path.join(MODULES, 'adc-constants.js'), 'utf8'),
	'const state = { unitMap: {}, edibleId: null, strainId: null };',
	fs.readFileSync(path.join(MODULES, 'adc-math.js'), 'utf8'),
	`return { getToleranceMultiplier, formatPieces, formatGrams,
		getTotalPsilocybin, validateCustomProduct, calculateMushroomDose, calculateEdibleDose,
		EXPERIENCE_LEVELS, escapeHtml, clamp, singularizeUnit };`
].join('\n');
// eslint-disable-next-line no-new-func
const M = new Function(src)();

describe('getToleranceMultiplier', () => {
	// The published contract (readme.txt): 28+ days = 100%, 1 day = 200%,
	// linear in between. These are the exact shipped values.
	it('pins the documented endpoints', () => {
		expect(M.getToleranceMultiplier(28)).toBe(100);
		expect(M.getToleranceMultiplier(100)).toBe(100);
		expect(M.getToleranceMultiplier(1)).toBe(200);
		expect(M.getToleranceMultiplier(0)).toBe(200);
	});
	it('pins the linear interior values', () => {
		expect(M.getToleranceMultiplier(27)).toBe(101);
		expect(M.getToleranceMultiplier(14)).toBe(151);
		expect(M.getToleranceMultiplier(7)).toBe(177);
		expect(M.getToleranceMultiplier(2)).toBe(196);
	});
	it('never returns below 100 or above 200', () => {
		for (let d = 0; d <= 60; d++) {
			const m = M.getToleranceMultiplier(d);
			expect(m).toBeGreaterThanOrEqual(100);
			expect(m).toBeLessThanOrEqual(200);
		}
	});
	it('is monotonically non-increasing over days', () => {
		for (let d = 1; d < 40; d++) {
			expect(M.getToleranceMultiplier(d + 1)).toBeLessThanOrEqual(M.getToleranceMultiplier(d));
		}
	});
});

describe('dose math', () => {
	it('mushroom dose = target mcg / equivalent per gram', () => {
		// 150 lb at Intense minimum (50 mcg/lb) = 7500 mcg target.
		// 6200 psilocybin + 800 × 1.4 = 7320 mcg/g
		const strain = { psilocybin: 6200, psilocin: 800 };
		expect(M.calculateMushroomDose(7500, strain)).toBeCloseTo(7500 / 7320, 10);
	});
	it('guards divide-by-zero: zero-potency product yields 0, not Infinity', () => {
		expect(M.calculateMushroomDose(7500, { psilocybin: 0, psilocin: 0 })).toBe(0);
		expect(M.calculateEdibleDose(7500, {})).toBe(0);
	});
	it('edible dose = target mcg / per-piece total', () => {
		// 5000 mcg/piece: 7500 mcg target -> 1.5 pieces
		expect(M.calculateEdibleDose(7500, { psilocybin: 5000 })).toBeCloseTo(1.5, 10);
	});
	it.each(equivalents)('weights %s and %s without ceiling drift', (psilocybin, psilocin, expected, whole) => {
		const raw = { psilocybin, psilocin, baeocystin: 999 };
		expect(M.getTotalPsilocybin(raw)).toBe(Number(expected));
		expect(Math.ceil(M.getTotalPsilocybin(raw))).toBe(whole);
	});
	it('rounds package readings independently and never divides a saved piece twice', () => {
		const data = { psilocybin: 301, psilocin: 2, piecesPerPackage: 3 };
		const { product } = M.validateCustomProduct(data, 'package');
		expect(product).toEqual({
			psilocybin: 100, psilocin: 1, piecesPerPackage: 3,
			norpsilocin: 0, baeocystin: 0, norbaeocystin: 0, aeruginascin: 0
		});
		expect(M.validateCustomProduct(product, 'piece').product).toEqual(product);
		expect(M.calculateEdibleDose(507, product)).toBe(5);
		expect(data.psilocybin).toBe(301);
		expect(M.validateCustomProduct({ ...product, psilocin: 0.1 }, 'piece').product).toBeNull();
	});
});

describe('converter', () => {
	const convert = new Function('grams', 'strain', [
		fs.readFileSync(path.join(MODULES, 'adc-constants.js'), 'utf8'),
		'const state = { strainId: "user-1", customStrains: { "user-1": strain } };',
		'const elements = { mcgInput: {}, gramsInput: { value: grams } };',
		fs.readFileSync(path.join(MODULES, 'adc-math.js'), 'utf8'),
		fs.readFileSync(path.join(MODULES, 'adc-events.js'), 'utf8'),
		'handleConverterGrams(); return Number(elements.mcgInput.value);'
	].join('\n'));
	it('rounds true half-mcg ties up without moving adjacent results', () => {
		expect(convert('2.3', { psilocybin: 5 })).toBe(12);
		expect(convert('2.2999999999999998', { psilocybin: 5 })).toBe(11);
		expect(convert('2.5', { psilocin: 1 })).toBe(4);
		expect(convert('2.5e-2', { psilocybin: 100 })).toBe(3);
	});
});

describe('formatPieces (eighth-based rounding)', () => {
	it('formats halves and eighths', () => {
		expect(M.formatPieces(1.5)).toBe('1½ pieces');
		expect(M.formatPieces(0.125)).toBe('⅛ piece');
		expect(M.formatPieces(2)).toBe('2 pieces');
		expect(M.formatPieces(1)).toBe('1 piece');
	});
	it('rounds to the nearest eighth', () => {
		expect(M.formatPieces(0.24)).toBe('¼ piece');
		expect(M.formatPieces(1.06)).toBe('1 piece');
		expect(M.formatPieces(1.0625)).toBe('1⅛ pieces');
		expect(M.formatPieces(1.07)).toBe('1⅛ pieces');
	});
	it('reports below one eighth explicitly', () => {
		expect(M.formatPieces(0.05)).toBe('< ⅛ piece');
	});
	it('quantities of one or less are singular', () => {
		expect(M.formatPieces(0.5)).toBe('½ piece');
		expect(M.formatPieces(1)).toBe('1 piece');
		expect(M.formatPieces(1.125)).toBe('1⅛ pieces');
	});
	it('singularizes unit names correctly', () => {
		expect(M.singularizeUnit('gummies')).toBe('gummy');
		expect(M.singularizeUnit('candies')).toBe('candy');
		expect(M.singularizeUnit('capsules')).toBe('capsule');
		expect(M.singularizeUnit('pieces')).toBe('piece');
		expect(M.singularizeUnit('cups')).toBe('cup');
		expect(M.singularizeUnit('tea')).toBe('tea');
	});
});

describe('formatGrams', () => {
	it.each([
		[0, '0g'], [0.002, '0.01g'], [0.005, '0.01g'], [0.0523, '0.05g'],
		[1.005, '1.01g'], [1.234, '1.23g'], [1.236, '1.24g'], [12.6, '12.6g'], [10, '10g']
	])('rounds %s to hundredths for display only', (grams, display) => {
		expect(M.formatGrams(grams)).toBe(display);
	});
});

describe('experience level table', () => {
	it('pins the published mcg-per-lb ranges', () => {
		const byId = Object.fromEntries(M.EXPERIENCE_LEVELS.map(l => [l.id, l]));
		expect(byId.microdose.mcgPerLbMin).toBe(1);
		expect(byId.microdose.mcgPerLbMax).toBe(10);
		expect(byId.perceivable.mcgPerLbMax).toBe(50);
		expect(byId.intense.mcgPerLbMin).toBe(50);
		expect(byId.intense.mcgPerLbMax).toBe(100);
		expect(byId.profound.mcgPerLbMax).toBe(180);
		expect(byId.breakthrough.mcgPerLbMax).toBe(200);
	});
	it('levels are contiguous: each min equals the previous max', () => {
		const L = M.EXPERIENCE_LEVELS;
		for (let i = 1; i < L.length; i++) {
			expect(L[i].mcgPerLbMin).toBe(L[i - 1].mcgPerLbMax);
		}
	});
});

describe('escapeHtml', () => {
	it('escapes all HTML-significant characters', () => {
		expect(M.escapeHtml('<b>&"\'`')).toBe('&lt;b&gt;&amp;&quot;&#039;&#96;');
		expect(M.escapeHtml('')).toBe('');
		expect(M.escapeHtml(null)).toBe('');
	});
});

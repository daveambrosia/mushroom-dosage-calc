/**
 * Ambrosia Dosage Calculator — Maker QR shared module.
 *
 * Dual-mode: in the browser this attaches to window.ADC.MakerQR;
 * in Node (test runner) the module.exports object is the same API.
 */
(function (factory) {
	var api = factory();
	// eslint-disable-next-line no-undef -- CommonJS export for Node test runner; gated by typeof check.
	if (typeof module === 'object' && module.exports) {
		// eslint-disable-next-line no-undef
		module.exports = api;
	}
	if (typeof window !== 'undefined') {
		window.ADC = window.ADC || {};
		window.ADC.MakerQR = api;
	}
})(function () {
	'use strict';

	var STRAIN_COMPOUNDS = [
		'psilocybin', 'psilocin', 'norpsilocin',
		'baeocystin', 'norbaeocystin', 'aeruginascin'
	];

	// Compact URL field abbreviations. Keys are joined to values with `_`
	// and fields are separated by `~`. Both characters are forbidden in
	// text fields (see validate + FORBIDDEN_CHARS) so they cannot appear
	// inside a value and collide with the separator grammar.
	var COMPACT_KEYS = {
		type:               't',
		name:               'n',
		psilocybin:         'pb',
		psilocin:           'pc',
		norpsilocin:        'npc',
		baeocystin:         'b',
		norbaeocystin:      'nb',
		aeruginascin:       'a',
		total_mg:           'tm',
		pieces_per_package: 'pp',
		brand:              'br',
		batch:              'bn',
		lab:                'lb'
	};

	// `~` and `_` are forbidden in text fields by validate(). Strip them here
	// too so buildCompactUrl is safe even for callers that skip validation:
	// percent-encoding them would not survive the single URL-decode that
	// URLSearchParams applies to the whole `d` value before the `~` split, so
	// removal is the only way to keep the grammar unambiguous.
	function encodeCompactValue(value) {
		return encodeURIComponent(String(value).replace(FORBIDDEN_CHARS_G, ''));
	}

	var FORBIDDEN_CHARS_G = /[~_]/g;

	var FORBIDDEN_CHARS = /[~_]/;

	// Keep relative URLs and already-encoded payloads intact, including the
	// compact format's literal ~ separators. A fragment always goes last.
	function appendQuery(baseUrl, query) {
		var hash = baseUrl.indexOf('#');
		var base = hash < 0 ? baseUrl : baseUrl.slice(0, hash);
		var fragment = hash < 0 ? '' : baseUrl.slice(hash);
		var start = base.indexOf('?');
		var separator = '?';
		if (start >= 0) {
			separator = start === base.length - 1 || base.endsWith('&') ? '' : '&';
		}
		return base + separator + query + fragment;
	}

	/**
	 * Build a legacy URL for a strain or edible record.
	 *
	 * @param {string} type    'strain' or 'edible'.
	 * @param {object} fields  Record fields.
	 * @param {string} baseUrl Calculator page URL.
	 * @returns {string} Full legacy URL.
	 */
	function buildLegacyUrl(type, fields, baseUrl) {
		checkQuantities(type, fields);
		if (type === 'strain') {
			var parts = ['name:' + (fields.name || 'Unknown')];
			STRAIN_COMPOUNDS.forEach(function (key) {
				var v = Number(fields[key] || 0);
				if (v > 0) {
					parts.push(key + ':' + v);
				}
			});
			return appendQuery(baseUrl, 'data=' + encodeURIComponent(parts.join(',')));
		}

		if (type === 'edible') {
			// 'pname' (not 'name') because 'name' is a reserved WordPress public
			// query var (post slug) and would 404 the calculator page.
			var qs = new URLSearchParams();
			qs.set('type', 'edible');
			qs.set('pname', fields.name || '');
			qs.set('total_mg', String(Number(fields.total_mg || 0)));
			qs.set('pieces', String(Number(fields.pieces_per_package || fields.pieces || 1)));
			if (fields.brand) { qs.set('brand', fields.brand); }
			if (fields.batch) { qs.set('batch', fields.batch); }
			return appendQuery(baseUrl, qs.toString());
		}

		throw new Error('Unknown maker QR type: ' + type);
	}

	/**
	 * Build a compact URL for a strain or edible record.
	 *
	 * Format: `?d=t_s~n_Name~pb_10000~pc_500~br_Brand~bn_Batch~lb_Lab`
	 * Strain compound values are mcg/g; edible compound values are mcg/piece
	 * and the URL also carries `tm` (total mg) and `pp` (pieces) for context.
	 */
	function buildCompactUrl(type, fields, baseUrl) {
		if (type !== 'strain' && type !== 'edible') {
			throw new Error('Unknown maker QR type: ' + type);
		}
		checkQuantities(type, fields);
		var parts = [COMPACT_KEYS.type + '_' + (type === 'edible' ? 'e' : 's')];
		if (fields.name) {
			parts.push(COMPACT_KEYS.name + '_' + encodeCompactValue(fields.name));
		}
		if (type === 'edible') {
			var totalMg = Number(fields.total_mg || 0);
			var pieces  = Number(fields.pieces_per_package || fields.pieces || 0);
			if (totalMg > 0) { parts.push(COMPACT_KEYS.total_mg + '_' + totalMg); }
			if (pieces > 0)  { parts.push(COMPACT_KEYS.pieces_per_package + '_' + pieces); }
		}
		STRAIN_COMPOUNDS.forEach(function (key) {
			var v = Number(fields[key] || 0);
			if (v > 0) { parts.push(COMPACT_KEYS[key] + '_' + v); }
		});
		['brand', 'batch', 'lab'].forEach(function (key) {
			if (fields[key]) {
				parts.push(COMPACT_KEYS[key] + '_' + encodeCompactValue(fields[key]));
			}
		});
		return appendQuery(baseUrl, 'd=' + parts.join('~'));
	}

	var STORAGE_KEY = 'adc_maker_qr_v1';

	function getWindow(winRef) {
		return winRef || (typeof window !== 'undefined' ? window : null);
	}

	function uuidv4() {
		if (typeof globalThis.crypto !== 'undefined' && globalThis.crypto.randomUUID) {
			return globalThis.crypto.randomUUID();
		}
		return 'xxxxxxxx-xxxx-4xxx-yxxx-xxxxxxxxxxxx'.replace(/[xy]/g, function (c) {
			var r = Math.random() * 16 | 0;
			var v = c === 'x' ? r : (r & 0x3 | 0x8);
			return v.toString(16);
		});
	}

	function readStore(winRef) {
		try {
			var raw = getWindow(winRef).localStorage.getItem(STORAGE_KEY);
			if (raw === null) { return { records: [] }; }
			var parsed = JSON.parse(raw);
			if (parsed && Array.isArray(parsed.records)) { return parsed; }
		} catch (e) { /* Do not replace blocked or unparseable data with an empty list. */ }
		throw new Error('Saved QR storage is unavailable or unreadable.');
	}

	function writeStore(store, winRef) {
		try {
			getWindow(winRef).localStorage.setItem(STORAGE_KEY, JSON.stringify(store));
		} catch (e) {
			if (e && (e.name === 'QuotaExceededError' || e.code === 22)) {
				throw new Error('Browser storage is full.');
			}
			throw new Error('Browser storage is unavailable.');
		}
	}

	function isSavedRecord(record) {
		return record && typeof record.id === 'string' && record.id.length > 0 &&
			(record.type === 'strain' || record.type === 'edible') &&
			record.fields && typeof record.fields === 'object' && !Array.isArray(record.fields) &&
			typeof record.fields.name === 'string' && typeof record.url === 'string' && record.url.length > 0;
	}

	function loadLocalList(winRef) {
		try {
			return readStore(winRef).records.filter(isSavedRecord);
		} catch (e) {
			return [];
		}
	}

	function saveToLocalList(record, winRef) {
		var store = readStore(winRef);
		var id = uuidv4();
		store.records.push({
			id: id,
			type: record.type,
			fields: record.fields || {},
			url: record.url || '',
			createdAt: new Date().toISOString(),
			status: 'local'
		});
		writeStore(store, winRef);
		return id;
	}

	function deleteFromLocalList(id, winRef) {
		var store = readStore(winRef);
		store.records = store.records.filter(function (r) { return !isSavedRecord(r) || r.id !== id; });
		writeStore(store, winRef);
	}

	function markAsSubmitted(id, winRef) {
		var store = readStore(winRef);
		store.records = store.records.map(function (r) {
			if (isSavedRecord(r) && r.id === id) { r.status = 'submitted'; }
			return r;
		});
		writeStore(store, winRef);
	}

	var STRAIN_MAX = 50000;     // mcg per gram
	var EDIBLE_MAX = 500000;    // mcg per piece
	var PIECES_MAX = 500;
	var NAME_MAX   = 100;
	var BATCH_MAX  = 50;

	function checkQuantities(type, fields) {
		var errors = Object.values(quantityErrors(type, fields));
		if (errors.length) { throw new Error(errors[0]); }
	}

	// Both formats and the stored compounds use whole micrograms.
	function quantityErrors(type, fields) {
		var errors = {};
		var max = type === 'strain' ? STRAIN_MAX : EDIBLE_MAX;
		var unit = type === 'strain' ? 'mcg/g' : 'mcg/piece';
		STRAIN_COMPOUNDS.forEach(function (key) {
			var value = Number(fields[key] ?? 0);
			if (!Number.isInteger(value) || value < 0 || value > max) {
				errors[key] = 'Enter a whole number from 0 to ' + max + ' ' + unit + ' for ' + key + '.';
			}
		});
		if (type === 'edible') {
			var pieces = Number(fields.pieces_per_package ?? fields.pieces);
			if (fields.pieces != null && Number(fields.pieces) !== pieces) {
				errors.pieces_per_package = 'The two piece counts must match.';
			} else if (!Number.isInteger(pieces) || pieces < 1 || pieces > PIECES_MAX) {
				errors.pieces_per_package = 'Enter a whole number of pieces from 1 to ' + PIECES_MAX + '.';
			}
		}
		return errors;
	}

	/**
	 * Validate maker form input.
	 */
	function validate(type, fields) {
		var errors = {};
		var name = String(fields.name || '').trim();
		if (!name) {
			errors.name = 'Product name is required.';
		} else if (name.length > NAME_MAX) {
			errors.name = 'Name must be 100 characters or fewer.';
		} else if (FORBIDDEN_CHARS.test(name)) {
			errors.name = 'Name must not contain ~ or _.';
		}

		if (fields.brand) {
			if (String(fields.brand).length > NAME_MAX) {
				errors.brand = 'Brand must be 100 characters or fewer.';
			} else if (FORBIDDEN_CHARS.test(String(fields.brand))) {
				errors.brand = 'Brand must not contain ~ or _.';
			}
		}
		if (fields.batch) {
			if (String(fields.batch).length > BATCH_MAX) {
				errors.batch = 'Batch must be 50 characters or fewer.';
			} else if (FORBIDDEN_CHARS.test(String(fields.batch))) {
				errors.batch = 'Batch must not contain ~ or _.';
			}
		}
		if (fields.lab) {
			if (String(fields.lab).length > NAME_MAX) {
				errors.lab = 'Lab must be 100 characters or fewer.';
			} else if (FORBIDDEN_CHARS.test(String(fields.lab))) {
				errors.lab = 'Lab must not contain ~ or _.';
			}
		}

		var psilocybin = Number(fields.psilocybin || 0);
		if (!(psilocybin > 0)) {
			errors.psilocybin = 'Psilocybin must be greater than 0.';
		}

		Object.assign(errors, quantityErrors(type, fields));
		if (type === 'edible') {
			var totalMg = Number(fields.total_mg || 0);
			if (!Number.isFinite(totalMg) || !(totalMg > 0)) {
				errors.total_mg = 'Total mg must be greater than 0.';
			}
		} else if (type !== 'strain') {
			errors.type = 'Unknown type.';
		}

		return {
			valid: Object.keys(errors).length === 0,
			errors: errors
		};
	}

	/**
	 * Submit a record to the church via /adc/v1/submit.
	 */
	function submitToChurch(record, winRef) {
		var w = getWindow(winRef);
		if (!w) {
			return Promise.resolve({ success: false, error: 'no_window' });
		}
		var cfg = w.adcMakerQr || {};
		var url = (cfg.restUrl || '/wp-json/adc/v1/') + 'submit';
		// Normalize field names to what the strain/edible models expect on
		// approval: the form says 'batch' but the DB column is batch_number,
		// and strains have no brand/lab columns, so fold those into notes
		// rather than silently losing them when an admin approves.
		var fields = record.fields || {};
		var data = {};
		Object.keys(fields).forEach(function (k) { data[k] = fields[k]; });
		if (data.batch !== undefined) {
			data.batch_number = data.batch;
			delete data.batch;
		}
		var folded = [];
		if (record.type === 'strain' && data.brand) {
			folded.push('Brand: ' + data.brand);
			delete data.brand;
		}
		if (data.lab) {
			folded.push('Lab: ' + data.lab);
			delete data.lab;
		}
		if (folded.length) {
			data.notes = (data.notes ? data.notes + '. ' : '') + folded.join('. ');
		}
		var payload = {
			type: record.type,
			data: data,
			name: record.makerName || '',
			email: record.makerEmail || '',
			notes: record.notes || '',
			lab: record.lab || '',
			website: record.website || ''
		};
		return w.fetch(url, {
			method: 'POST',
			headers: {
				'Content-Type': 'application/json',
				'X-WP-Nonce': cfg.nonce || ''
			},
			body: JSON.stringify(payload)
		}).then(function (res) {
			if (res.ok) {
				return res.json().then(function (j) {
					if (!j || j.success !== true) { return { success: false, error: 'server_error' }; }
					return { success: true, id: j.id };
				});
			}
			if (res.status === 429) { return { success: false, error: 'rate_limited' }; }
			if (res.status === 409) {
				return res.json().then(function (j) {
					if (j && (j.code === 'duplicate_product' || j.code === 'duplicate_pending') &&
						typeof j.message === 'string' && j.message) {
						return { success: false, error: j.code, message: j.message };
					}
					return { success: false, error: 'server_error' };
				});
			}
			if (res.status === 413) { return { success: false, error: 'payload_too_large' }; }
			if (res.status === 400) { return { success: false, error: 'spam_detected' }; }
			return { success: false, error: 'server_error' };
		}).catch(function () {
			return { success: false, error: 'network_error' };
		});
	}

	/**
	 * Render a URL into a <canvas> as a QR code.
	 */
	function renderQR(canvasEl, url, sizePx, winRef) {
		var w = getWindow(winRef);
		return new Promise(function (resolve, reject) {
			if (!w || typeof w.QRCode === 'undefined' || !w.QRCode.toCanvas) {
				reject(new Error('QRCode library not loaded.'));
				return;
			}
			w.QRCode.toCanvas(canvasEl, url, { width: sizePx || 256 }, function (err) {
				if (err) { reject(err); } else { resolve(); }
			});
		});
	}

	/**
	 * Trigger a PNG download of a canvas element.
	 */
	function downloadCanvasPng(canvasEl, filename) {
		var doc = (typeof document !== 'undefined') ? document : null;
		if (!doc) { return; }
		var link = doc.createElement('a');
		link.download = filename || 'qr-code.png';
		link.href = canvasEl.toDataURL('image/png');
		doc.body.appendChild(link);
		link.click();
		doc.body.removeChild(link);
	}

	return {
		buildLegacyUrl: buildLegacyUrl,
		buildCompactUrl: buildCompactUrl,
		STRAIN_COMPOUNDS: STRAIN_COMPOUNDS,
		loadLocalList: loadLocalList,
		saveToLocalList: saveToLocalList,
		deleteFromLocalList: deleteFromLocalList,
		markAsSubmitted: markAsSubmitted,
		validate: validate,
		submitToChurch: submitToChurch,
		renderQR: renderQR,
		downloadCanvasPng: downloadCanvasPng
	};
});

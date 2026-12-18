/**
 * Ambrosia Dosage Calculator — Maker QR dedicated-page controller.
 */
(function (window, document) {
	'use strict';

	var MakerQR = (window.ADC && window.ADC.MakerQR) || null;
	var cfg     = window.adcMakerQr || {};

	if (!MakerQR) { return; }

	var STRAIN_FIELDS = [
		{ key: 'name',          label: 'Product name',  required: true,  type: 'text'   },
		{ key: 'brand',         label: 'Brand',         required: false, type: 'text'   },
		{ key: 'batch',         label: 'Batch number',  required: false, type: 'text'   },
		{ key: 'lab',           label: 'Testing lab',   required: false, type: 'text'   },
		{ key: 'psilocybin',    label: 'Psilocybin (mcg/g)',    required: true,  type: 'number' },
		{ key: 'psilocin',      label: 'Psilocin (mcg/g)',      required: false, type: 'number' },
		{ key: 'norpsilocin',   label: 'Norpsilocin (mcg/g)',   required: false, type: 'number' },
		{ key: 'baeocystin',    label: 'Baeocystin (mcg/g)',    required: false, type: 'number' },
		{ key: 'norbaeocystin', label: 'Norbaeocystin (mcg/g)', required: false, type: 'number' },
		{ key: 'aeruginascin',  label: 'Aeruginascin (mcg/g)',  required: false, type: 'number' }
	];

	var EDIBLE_FIELDS = [
		{ key: 'name',               label: 'Product name',         required: true,  type: 'text'   },
		{ key: 'brand',              label: 'Brand',                required: false, type: 'text'   },
		{ key: 'batch',              label: 'Batch number',         required: false, type: 'text'   },
		{ key: 'lab',                label: 'Testing lab',          required: false, type: 'text'   },
		{ key: 'pieces_per_package', label: 'Pieces per package',   required: true,  type: 'number' },
		{ key: 'total_mg',           label: 'Total mg per package', required: true,  type: 'number' },
		{ key: 'psilocybin',         label: 'Psilocybin (mcg/piece)',    required: true,  type: 'number' },
		{ key: 'psilocin',           label: 'Psilocin (mcg/piece)',      required: false, type: 'number' },
		{ key: 'norpsilocin',        label: 'Norpsilocin (mcg/piece)',   required: false, type: 'number' },
		{ key: 'baeocystin',         label: 'Baeocystin (mcg/piece)',    required: false, type: 'number' },
		{ key: 'norbaeocystin',      label: 'Norbaeocystin (mcg/piece)', required: false, type: 'number' },
		{ key: 'aeruginascin',       label: 'Aeruginascin (mcg/piece)',  required: false, type: 'number' }
	];

	document.addEventListener('DOMContentLoaded', function () {
		var root = document.querySelector('[data-adc-maker-qr]');
		if (!root) { return; }

		var form         = root.querySelector('[data-adc-maker-form]');
		var fieldsEl     = root.querySelector('[data-adc-maker-fields]');
		var feedbackEl   = root.querySelector('[data-adc-maker-feedback]');
		var canvas       = root.querySelector('[data-adc-maker-canvas]');
		var placeholder  = root.querySelector('[data-adc-maker-placeholder]');
		var urlRow       = root.querySelector('[data-adc-maker-url-row]');
		var urlInput     = root.querySelector('[data-adc-maker-url]');
		var copyBtn      = root.querySelector('[data-adc-maker-copy]');
		var downloadBtn  = root.querySelector('[data-adc-maker-download]');
		var submitBtn    = root.querySelector('[data-adc-maker-submit]');
		var savedListEl  = root.querySelector('[data-adc-maker-saved-list]');
		var savedEmptyEl = root.querySelector('[data-adc-maker-saved-empty]');

		var selected = null;
		var rendering = 0;
		var pending = false;

		function setFeedback(text, kind) {
			feedbackEl.replaceChildren();
			if (!text) { return; }
			feedbackEl.textContent = text;
			feedbackEl.className = 'adc-maker-qr__feedback adc-maker-qr__feedback--' + (kind || 'info');
		}

		function getCurrentType() {
			var checked = form.querySelector('input[name="type"]:checked');
			return checked ? checked.value : 'strain';
		}

		function buildField(field) {
			var wrapper = document.createElement('label');
			wrapper.className = 'adc-maker-qr__field';
			wrapper.dataset.field = field.key;

			var labelText = document.createElement('span');
			labelText.className = 'adc-maker-qr__field-label';
			labelText.textContent = field.label + (field.required ? ' *' : '');
			wrapper.appendChild(labelText);

			var input = document.createElement('input');
			input.type = field.type;
			input.name = field.key;
			input.dataset.field = field.key;
			if (field.type === 'number') {
				input.min = '0';
				input.step = field.key === 'total_mg' ? 'any' : '1';
			}
			wrapper.appendChild(input);

			var err = document.createElement('span');
			err.className = 'adc-maker-qr__field-error';
			err.dataset.errorFor = field.key;
			wrapper.appendChild(err);

			return wrapper;
		}

		function renderFields() {
			var defs = getCurrentType() === 'edible' ? EDIBLE_FIELDS : STRAIN_FIELDS;
			fieldsEl.replaceChildren();
			defs.forEach(function (def) { fieldsEl.appendChild(buildField(def)); });
		}

		function readFields() {
			var data = {};
			fieldsEl.querySelectorAll('input[data-field]').forEach(function (input) {
				var key = input.dataset.field;
				if (input.type === 'number') {
					data[key] = input.value === '' && !input.validity.badInput ? 0 : input.valueAsNumber;
				} else {
					data[key] = input.value.trim();
				}
			});
			return data;
		}

		function clearFieldErrors() {
			fieldsEl.querySelectorAll('[data-error-for]').forEach(function (el) {
				el.textContent = '';
			});
		}

		function showFieldErrors(errors) {
			clearFieldErrors();
			Object.keys(errors).forEach(function (key) {
				var slot = fieldsEl.querySelector('[data-error-for="' + key + '"]');
				if (slot) { slot.textContent = errors[key]; }
			});
		}

		function summaryFor(record) {
			var f = record.fields || {};
			var parts = [f.name || '(no name)'];
			if (f.brand) { parts.push(f.brand); }
			parts.push(record.type === 'edible' ? 'edible' : 'strain');
			return parts.join(' · ');
		}

		function slug(s) {
			return String(s || 'qr').toLowerCase().replace(/[^a-z0-9]+/g, '-').replace(/^-|-$/g, '') || 'qr';
		}

		function renderSavedList() {
			var records = MakerQR.loadLocalList();
			savedListEl.replaceChildren();
			if (records.length === 0) {
				savedEmptyEl.style.display = '';
				return;
			}
			savedEmptyEl.style.display = 'none';
			records.forEach(function (record) {
				var li = document.createElement('li');
				li.className = 'adc-maker-qr__saved-item';
				li.dataset.id = record.id;

				var title = document.createElement('span');
				title.className = 'adc-maker-qr__saved-title';
				title.textContent = summaryFor(record);
				li.appendChild(title);

				var badge = document.createElement('span');
				badge.className = 'adc-maker-qr__badge adc-maker-qr__badge--' + record.status;
				badge.textContent = record.status === 'submitted' ? 'Submitted' : 'Local only';
				li.appendChild(badge);

				var showBtn = document.createElement('button');
				showBtn.type = 'button';
				showBtn.className = 'button';
				showBtn.textContent = 'Show QR';
				showBtn.addEventListener('click', function () { showSavedRecord(record); });
				li.appendChild(showBtn);

				var dlBtn = document.createElement('button');
				dlBtn.type = 'button';
				dlBtn.className = 'button';
				dlBtn.textContent = 'Download PNG';
				dlBtn.addEventListener('click', function () { downloadSavedRecord(record); });
				li.appendChild(dlBtn);

				var delBtn = document.createElement('button');
				delBtn.type = 'button';
				delBtn.className = 'button button-link-delete';
				delBtn.textContent = 'Delete';
				delBtn.addEventListener('click', function () {
					try {
						MakerQR.deleteFromLocalList(record.id);
						if (selected && selected.id === record.id) { clearPreview(); }
						renderSavedList();
					} catch (err) {
						setFeedback('Could not delete this code. ' + err.message, 'error');
					}
				});
				li.appendChild(delBtn);

				savedListEl.appendChild(li);
			});
		}

		function clearPreview() {
			rendering++;
			selected = null;
			placeholder.style.display = '';
			canvas.style.display = 'none';
			urlRow.style.display = 'none';
			downloadBtn.style.display = 'none';
			if (submitBtn) { submitBtn.style.display = 'none'; }
			setFeedback('', 'info');
		}

		// Only a completed preview can be downloaded or submitted. A form edit
		// invalidates the selection, including any render still in progress.
		function showPreview(record, save) {
			clearPreview();
			var version = rendering;
			var next = document.createElement('canvas');
			MakerQR.renderQR(next, record.url, 256).then(function () {
				if (version !== rendering) { return; }
				canvas.width = next.width;
				canvas.height = next.height;
				canvas.getContext('2d').drawImage(next, 0, 0);
				placeholder.style.display = 'none';
				canvas.style.display = '';
				urlRow.style.display = '';
				urlInput.value = record.url;
				downloadBtn.style.display = '';

				if (save) {
					try {
						record.id = MakerQR.saveToLocalList(record);
						renderSavedList();
						setFeedback('QR generated and saved to your list.', 'success');
					} catch (err) {
						setFeedback('QR generated but not saved. ' + err.message + ' Download the PNG to keep it.', 'error');
					}
				} else {
					setFeedback('Selected saved code: ' + summaryFor(record) + '. Edit the form to start a new draft.', 'info');
				}
				selected = record;
				if (submitBtn && record.status !== 'submitted') { submitBtn.style.display = ''; }
			}).catch(function (err) {
				if (version === rendering) { setFeedback('Could not render QR: ' + err.message, 'error'); }
			});
		}

		function showSavedRecord(record) {
			showPreview(record, false);
		}

		function downloadSavedRecord(record) {
			// A list download is independent of the code currently on screen.
			var png = document.createElement('canvas');
			MakerQR.renderQR(png, record.url, 1024).then(function () {
				MakerQR.downloadCanvasPng(png, 'qr-' + slug(record.fields.name) + '.png');
			}).catch(function (err) {
				setFeedback('Could not download QR: ' + err.message, 'error');
			});
		}

		form.addEventListener('input', clearPreview);
		form.addEventListener('change', function (e) {
			if (e.target && e.target.name === 'type') {
				renderFields();
				clearFieldErrors();
			}
		});

		form.addEventListener('submit', function (e) {
			e.preventDefault();
			var type   = getCurrentType();
			var fields = readFields();

			// Honeypot check (silent block).
			var honeypot = form.querySelector('input[name="website"]');
			if (honeypot && honeypot.value) {
				setFeedback('Submission blocked.', 'error');
				return;
			}

			var result = MakerQR.validate(type, fields);
			if (!result.valid) {
				showFieldErrors(result.errors);
				setFeedback('Please correct the highlighted fields.', 'error');
				return;
			}
			clearFieldErrors();

			var url = MakerQR.buildCompactUrl(type, fields, cfg.calculatorUrl || '/');
			showPreview({ type: type, fields: fields, url: url, status: 'local' }, true);
		});

		downloadBtn.addEventListener('click', function () {
			if (selected) { downloadSavedRecord(selected); }
		});

		copyBtn.addEventListener('click', function () {
			urlInput.select();
			if (window.navigator.clipboard && window.navigator.clipboard.writeText) {
				window.navigator.clipboard.writeText(urlInput.value);
			} else {
				document.execCommand('copy');
			}
			setFeedback('URL copied.', 'info');
		});

		if (submitBtn) submitBtn.addEventListener('click', function () {
			if (!selected || pending || selected.status === 'submitted') { return; }
			var record = selected;
			if (!MakerQR.validate(record.type, record.fields).valid) {
				setFeedback('Review the saved values and generate a new code before submitting.', 'error');
				return;
			}
			var email = window.prompt('Your email (optional, used only to follow up on your submission):');
			if (email === null) { return; }
			pending = true;
			submitBtn.disabled = true;
			setFeedback('Submitting...', 'info');
			MakerQR.submitToChurch({
				type: record.type,
				fields: record.fields,
				makerEmail: email,
				lab: record.fields.lab || '',
				website: ''
			}).then(function (res) {
				pending = false;
				submitBtn.disabled = false;
				var stillSelected = selected === record || (selected && record.id && selected.id === record.id);
				if (res.success) {
					var message = 'Submitted! Thank you.';
					if (record.id) {
						try {
							MakerQR.markAsSubmitted(record.id);
							renderSavedList();
						} catch (err) {
							message = 'Submitted, but the local badge could not be saved. ' + err.message;
						}
					}
					if (stillSelected) {
						selected.status = 'submitted';
						submitBtn.style.display = 'none';
						setFeedback(message, 'success');
					}
					return;
				}
				if (!stillSelected) { return; }
				if (res.error === 'duplicate_product' || res.error === 'duplicate_pending') {
					setFeedback(res.message, 'error');
				} else if (res.error === 'rate_limited') {
					setFeedback('You have submitted recently. Please try again later.', 'error');
				} else if (res.error === 'payload_too_large') {
					setFeedback('Submission too large. Please shorten your notes.', 'error');
				} else if (res.error === 'spam_detected') {
					setFeedback('Submission blocked.', 'error');
				} else if (res.error === 'network_error') {
					setFeedback('Could not reach the server. Try again later.', 'error');
				} else {
					setFeedback('Server error. Try again later.', 'error');
				}
			});
		});

		renderFields();
		renderSavedList();
	});

})(window, document);

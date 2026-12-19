<?php
/**
 * QR Code Generator - Version 2.0
 *
 * @package Ambrosia_Dosage_Calculator
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * ADC_QR_Generator class.
 *
 * @package Ambrosia_Dosage_Calculator
 */
class ADC_QR_Generator {

	/**
	 * Build the direct link once, retaining the calculator's existing query.
	 *
	 * @param string $base Calculator URL.
	 * @param string $code Printed short code.
	 * @param string $type Product type.
	 * @return string
	 */
	private static function product_url( $base, $code, $type ) {
		return add_query_arg(
			array(
				'code' => $code,
				'type' => $type,
			),
			$base
		);
	}

	/**
	 * Render the QR generator page
	 */
	public static function render_page() {
		$calculator_url = ADC_QR_Handler::get_calculator_page_url();

		$strains = ADC_Strains::get_all(
			array(
				'active_only' => true,
				'orderby'     => 'name',
			)
		);
		$edibles = ADC_Edibles::get_all(
			array(
				'active_only' => true,
				'orderby'     => 'name',
			)
		);

		// Old databases could contain the same code in both catalogs. Use
		// the typed link for both products even when short mode is selected.
		$short_base = ADC_QR_Handler::get_short_url( '' );
		$ambiguous  = array_flip(
			array_intersect(
				array_map( 'strtolower', array_column( $strains, 'short_code' ) ),
				array_map( 'strtolower', array_column( $edibles, 'short_code' ) )
			)
		);

		?>
		<div class="wrap adc-admin adc-qr-generator">
			<h1>QR Code Generator</h1>
			
			<div class="adc-qr-layout">
				<div class="adc-qr-controls">
					<h2>Select Items</h2>
					
					<div class="adc-qr-tabs">
						<button type="button" class="adc-qr-tab active" data-tab="strains">Strains</button>
						<button type="button" class="adc-qr-tab" data-tab="edibles">Edibles</button>
					</div>
					
					<div class="adc-qr-tab-content active" id="adc-qr-strains">
						<div class="adc-qr-search">
							<input type="search" id="adc-strain-search" aria-label="Search strains by name or code" placeholder="Search by name or code" autocomplete="off">
						</div>
						<div class="adc-qr-list" id="adc-strain-list">
							<?php foreach ( $strains as $strain ) : ?>
								<?php $direct = self::product_url( $calculator_url, $strain['short_code'], 'strain' ); ?>
								<label class="adc-qr-item" data-name="<?php echo esc_attr( strtolower( $strain['name'] ) ); ?>">
									<input type="checkbox" name="strains[]" value="<?php echo esc_attr( $strain['short_code'] ); ?>" 
											data-name="<?php echo esc_attr( $strain['name'] ); ?>"
											data-url="<?php echo esc_url( $direct ); ?>"
											data-short-url="<?php echo esc_url( isset( $ambiguous[ strtolower( $strain['short_code'] ) ] ) ? $direct : $short_base . $strain['short_code'] ); ?>"
											data-code="<?php echo esc_attr( $strain['short_code'] ); ?>">
									<span class="adc-qr-item-name"><?php echo esc_html( $strain['name'] ); ?></span>
									<span class="adc-qr-item-code"><?php echo esc_html( $strain['short_code'] ); ?></span>
								</label>
							<?php endforeach; ?>
						</div>
					</div>
					
					<div class="adc-qr-tab-content" id="adc-qr-edibles" style="display: none;">
						<div class="adc-qr-search">
							<input type="search" id="adc-edible-search" aria-label="Search edibles by name, brand or code" placeholder="Search by name, brand or code" autocomplete="off">
						</div>
						<div class="adc-qr-list" id="adc-edible-list">
							<?php foreach ( $edibles as $edible ) : ?>
								<?php $direct = self::product_url( $calculator_url, $edible['short_code'], 'edible' ); ?>
								<label class="adc-qr-item" data-name="<?php echo esc_attr( strtolower( $edible['name'] ) ); ?>">
									<input type="checkbox" name="edibles[]" value="<?php echo esc_attr( $edible['short_code'] ); ?>"
											data-name="<?php echo esc_attr( $edible['name'] ); ?>"
											data-url="<?php echo esc_url( $direct ); ?>"
											data-short-url="<?php echo esc_url( isset( $ambiguous[ strtolower( $edible['short_code'] ) ] ) ? $direct : $short_base . $edible['short_code'] ); ?>"
											data-code="<?php echo esc_attr( $edible['short_code'] ); ?>">
									<span class="adc-qr-item-name"><?php echo esc_html( $edible['name'] . ( ! empty( $edible['brand'] ) ? ' (' . $edible['brand'] . ')' : '' ) ); ?></span>
									<span class="adc-qr-item-code"><?php echo esc_html( $edible['short_code'] ); ?></span>
								</label>
							<?php endforeach; ?>
						</div>
					</div>
					
					<div class="adc-qr-options">
						<h3>QR Code Options</h3>
						<table class="form-table">
							<tr>
								<th><label for="qr-size">Size</label></th>
								<td>
									<select id="qr-size">
										<option value="128">Small (128px)</option>
										<option value="256" selected>Medium (256px)</option>
										<option value="512">Large (512px)</option>
										<option value="1024">Extra Large (1024px)</option>
									</select>
								</td>
							</tr>
							<tr>
								<th><label for="qr-format">URL Format</label></th>
								<td>
									<select id="qr-format">
										<option value="short" selected>Short URL (recommended)</option>
										<option value="legacy">Legacy URL (for external producers)</option>
									</select>
									<p class="description">Short URLs create smaller QR codes.</p>
								</td>
							</tr>
							<tr>
								<th><label for="qr-include-label">Include Label</label></th>
								<td>
									<label>
										<input type="checkbox" id="qr-include-label" checked>
										Add name and code below QR
									</label>
								</td>
							</tr>
						</table>
					</div>
					
					<div class="adc-qr-actions">
						<button type="button" class="button button-primary" id="adc-generate-qr">Generate QR Codes</button>
						<button type="button" class="button" id="adc-download-all" style="display: none;">Download All (ZIP)</button>
					</div>
				</div>
				
				<div class="adc-qr-preview">
					<h2>Preview</h2>
					<div class="adc-qr-preview-area" id="adc-qr-preview-area">
						<p class="adc-qr-placeholder">Select items and click "Generate QR Codes" to preview.</p>
					</div>
				</div>
			</div>
			
			<div class="adc-qr-legacy-section">
				<h2>Generate Legacy URL for External Producers</h2>
				<p>Use this to generate QR codes for producers who aren't in your database yet. The QR will contain all the compound data directly in the URL.</p>
				
				<div class="adc-legacy-form">
					<table class="form-table">
						<tr>
							<th><label for="legacy-type">Type</label></th>
							<td>
								<select id="legacy-type">
									<option value="strain">Strain</option>
									<option value="edible">Edible</option>
								</select>
							</td>
						</tr>
						<tr>
							<th><label for="legacy-name">Name *</label></th>
							<td><input type="text" id="legacy-name" class="regular-text" placeholder="e.g., Local Golden Teacher"></td>
						</tr>
						<tr class="legacy-strain-field">
							<th><label for="legacy-psilocybin">Psilocybin (mcg/g) *</label></th>
							<td><input type="number" id="legacy-psilocybin" min="0" placeholder="e.g., 7000"></td>
						</tr>
						<tr class="legacy-strain-field">
							<th><label for="legacy-psilocin">Psilocin (mcg/g)</label></th>
							<td><input type="number" id="legacy-psilocin" min="0" placeholder="e.g., 800"></td>
						</tr>
						<tr class="legacy-edible-field" style="display: none;">
							<th><label for="legacy-total-mg">Total mg *</label></th>
							<td><input type="number" id="legacy-total-mg" min="0" placeholder="e.g., 2000"></td>
						</tr>
						<tr class="legacy-edible-field" style="display: none;">
							<th><label for="legacy-pieces">Pieces per Package *</label></th>
							<td><input type="number" id="legacy-pieces" min="1" placeholder="e.g., 4"></td>
						</tr>
					</table>
					
					<button type="button" class="button button-primary" id="adc-generate-legacy">Generate Legacy QR</button>
					
					<div class="adc-legacy-result" id="adc-legacy-result" style="display: none;">
						<div class="adc-legacy-qr" id="adc-legacy-qr"></div>
						<div class="adc-legacy-url">
							<label>URL:</label>
							<input type="text" id="adc-legacy-url" readonly class="large-text">
							<button type="button" class="button" onclick="navigator.clipboard.writeText(document.getElementById('adc-legacy-url').value)">Copy</button>
						</div>
						<button type="button" class="button" id="adc-download-legacy">Download QR</button>
					</div>
				</div>
			</div>
		</div>
		
		<script>
		jQuery(document).ready(function($) {
			const calcUrl = <?php echo wp_json_encode( $calculator_url, JSON_HEX_TAG ); ?>;
			
			// Tab switching
			$('.adc-qr-tab').on('click', function() {
				const tab = $(this).data('tab');
				$('.adc-qr-tab').removeClass('active');
				$(this).addClass('active');
				$('.adc-qr-tab-content').hide();
				$('#adc-qr-' + tab).show();
			});
			
			function initBatchPicker(kind) {
				const prefix = 'adc-qr-' + kind;
				const panel = $('#' + prefix + 's');
				const title = 'Choose ' + kind + 's';
				const field = panel.find('input[type=search]');
				const list = panel.find('.adc-qr-list');
				const status = $('<div role="status"></div>').insertBefore(list);
				field.on('input', function() {
					const search = this.value.trim().toLowerCase();
					let count = 0;
					list.find('.adc-qr-item').each(function() {
						const match = this.textContent.toLowerCase().includes(search);
						$(this).toggle(match);
						if (match) count++;
					});
					list.scrollTop(0);
					status.text(count ? count + (count === 1 ? ' result' : ' results') : 'No matches. Try another name or code.');
				});

				// Keep the original checkboxes for batch generation and older browsers.
				const picker = document.createElement('dialog');
				if (!picker.showModal) return;
				const boxes = list.find('input');
				const summary = $('<div class="adc-qr-summary"></div>').attr('id', prefix + '-summary');
				const trigger = $('<button type="button" class="button"></button>').text(title);
				const done = $('<button type="button" class="button button-primary">Done</button>');
				const cancel = $('<button type="button" class="button">Cancel</button>');
				let previous;
				picker.id = prefix + '-picker';
				picker.className = 'adc-qr-picker';
				picker.setAttribute('aria-labelledby', prefix + '-heading');
				$(picker).append($('<h2></h2>').attr('id', prefix + '-heading').text(title), panel.children(),
					$('<div class="adc-qr-actions"></div>').append(done, cancel));
				panel.append(trigger.attr('aria-haspopup', 'dialog'), summary, picker);
				trigger.on('click', function() {
					previous = boxes.filter(':checked');
					field.val('').trigger('input');
					picker.showModal();
					field.trigger('focus');
				});
				done.on('click', function() {
					const names = boxes.filter(':checked').map(function() {
						return this.dataset.name + ' (' + this.value + ')';
					}).get();
					summary.text(names.join(', '));
					picker.close();
				});
				function discardChanges() {
					boxes.prop('checked', false);
					previous.prop('checked', true);
					picker.close();
				}
				cancel.on('click', discardChanges);
				picker.addEventListener('cancel', discardChanges);
				field.on('keydown', function(event) {
					if (event.key === 'Escape' && !event.originalEvent.isComposing) {
						event.preventDefault();
						discardChanges();
					}
				});
			}
			initBatchPicker('strain');
			initBatchPicker('edible');

			// Generate QR codes
			$('#adc-generate-qr').on('click', function() {
				const selected = [];
				$('input[name="strains[]"]:checked, input[name="edibles[]"]:checked').each(function() {
					selected.push({
						code: $(this).data('code'),
						name: $(this).data('name'),
						url: $(this).attr('data-url'),
						shortUrl: $(this).attr('data-short-url')
					});
				});
				
				if (selected.length === 0) {
					adcError('Please select at least one item.');
					return;
				}
				
				const size = parseInt($('#qr-size').val());
				const format = $('#qr-format').val();
				const includeLabel = $('#qr-include-label').is(':checked');
				
				const $preview = $('#adc-qr-preview-area');
				$preview.html('');
				
				selected.forEach(function(item) {
					const url = format === 'short' ? item.shortUrl : item.url;
					
					const sizeLabel = $('#qr-size option:selected').text();
					const $container = $('<div class="adc-qr-item-preview"></div>');
					const $canvas = $('<canvas></canvas>');
					$container.append($canvas);
					
					$container.append('<div class="adc-qr-size-label">' + sizeLabel + '</div>');
					
					if (includeLabel) {
						$container.append($('<div class="adc-qr-label"></div>').append(
							$('<strong></strong>').text(item.name), $('<br>'), document.createTextNode(item.code)
						));
					}
					
					$preview.append($container);
					
					if (typeof QRCode !== 'undefined') {
						QRCode.toCanvas($canvas[0], url, { width: size }, function(error) {
							if (error) console.error(error);
						});
					}
					
					// Add download button
					const $download = $('<button class="button">Download</button>');
					$download.on('click', function() {
						const link = document.createElement('a');
						link.download = item.code + '.png';
						link.href = $canvas[0].toDataURL();
						link.click();
					});
					$container.append($download);
				});
				
				if (selected.length > 1) {
					$('#adc-download-all').show();
				}
			});
			
			// Legacy type toggle
			$('#legacy-type').on('change', function() {
				const isEdible = $(this).val() === 'edible';
				$('.legacy-strain-field').toggle(!isEdible);
				$('.legacy-edible-field').toggle(isEdible);
			});
			
			// Generate legacy QR
			$('#adc-generate-legacy').on('click', function() {
				const type = $('#legacy-type').val();
				const name = $('#legacy-name').val().trim();
				
				if (!name) {
					adcError('Please enter a name.');
					return;
				}
				
				const target = new URL(calcUrl, window.location.href);
				if (type === 'strain') {
					const psilocybin = $('#legacy-psilocybin').val();
					if (!psilocybin) {
						adcError('Please enter psilocybin value.');
						return;
					}
					const psilocin = $('#legacy-psilocin').val() || 0;
					target.searchParams.set('data', 'name:' + name + ',psilocybin:' + psilocybin + ',psilocin:' + psilocin);
				} else {
					const totalMg = $('#legacy-total-mg').val();
					const pieces = $('#legacy-pieces').val();
					if (!totalMg || !pieces) {
						adcError('Please enter total mg and pieces.');
						return;
					}
					target.searchParams.set('type', 'edible');
					target.searchParams.set('pname', name);
					target.searchParams.set('total_mg', totalMg);
					target.searchParams.set('pieces', pieces);
				}
				const url = target.href;
				
				$('#adc-legacy-url').val(url);
				$('#adc-legacy-result').show();
				
				const $qrContainer = $('#adc-legacy-qr');
				$qrContainer.html('<canvas id="legacy-canvas"></canvas>');
				
				if (typeof QRCode !== 'undefined') {
					QRCode.toCanvas(document.getElementById('legacy-canvas'), url, { width: 256 }, function(error) {
						if (error) console.error(error);
					});
				}
			});
			
			// Download legacy QR
			$('#adc-download-legacy').on('click', function() {
				const canvas = document.getElementById('legacy-canvas');
				const link = document.createElement('a');
				link.download = 'qr-' + $('#legacy-name').val().replace(/\s+/g, '-').toLowerCase() + '.png';
				link.href = canvas.toDataURL();
				link.click();
			});
		});
		</script>
		
		<?php
	}
}

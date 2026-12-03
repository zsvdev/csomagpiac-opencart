/**
 * Csomagpiac – átvételi pont választása az OpenCart pénztárban.
 *
 * A szállítási mód blokk alatt megjelenő kártya a választott Csomagpiac pontos módhoz mutatja / kéri a pontot.
 * Választás után a pénztár „Megerősítés” blokkja újratöltődik (pont nélkül a rendelés nem véglegesíthető).
 *
 * Konfiguráció: window.cspCheckout = { stateUrl, selectUrl, pointsUrl, confirmUrl, i18n }.
 */
(function (window, document) {
	'use strict';

	var config = function () { return window.cspCheckout || {}; };
	var t = function (key, fallback) { var i18n = (window.cspPicker || {}).i18n || {}; return i18n[key] || fallback || ''; };
	var state = null;
	var loading = null;

	function box() { return document.getElementById('csomagpiac-point-box'); }

	function request(url, body) {
		var options = { credentials: 'same-origin', headers: { Accept: 'application/json' } };

		if (body) {
			options.method = 'POST';
			options.headers['Content-Type'] = 'application/x-www-form-urlencoded';
			options.body = new URLSearchParams(body).toString();
		}

		return window.fetch(url, options).then(function (response) {
			return response.json().catch(function () { throw new Error('HTTP ' + response.status); });
		});
	}

	function reloadConfirm() {
		var target = document.getElementById('checkout-confirm');

		if (target && config().confirmUrl && window.jQuery) {
			window.jQuery(target).load(config().confirmUrl);
		}
	}

	function render() {
		var container = box();

		if (!container) { return; }

		container.replaceChildren();

		if (!state || !state.point_method) {
			container.hidden = true;
			return;
		}

		container.hidden = false;

		var label = document.createElement('label');
		label.className = 'form-label csp-checkout__label';
		label.textContent = t('fieldLabel', 'Pickup point');
		container.append(label);

		container.append(window.CsomagpiacPicker.renderPointCard(state.point, { onChange: open }));

		if (!state.point) {
			var hint = document.createElement('div');
			hint.className = 'form-text text-danger csp-checkout__required';
			hint.textContent = t('required', 'Please choose a pickup point for the selected shipping method.');
			container.append(hint);
		}
	}

	function open() {
		if (!state || !state.point_method) { return; }

		window.CsomagpiacPicker.open({
			url: config().pointsUrl + '&method=' + encodeURIComponent(state.key),
			carrier: state.label,
			selectedId: state.point ? state.point.id : null,
			postcode: state.postcode || '',
			onSelect: function (point) {
				return request(config().selectUrl, { method: state.key, point_id: point.id }).then(function (json) {
					if (!json || json.error) {
						throw new Error((json && json.error) || t('saveError', 'The pickup point could not be saved. Please try again.'));
					}

					state.point = json.point;
					render();
					reloadConfirm();
				});
			}
		});
	}

	function refresh() {
		if (!box() || !config().stateUrl) { return; }

		var current = loading = request(config().stateUrl).then(function (json) {
			if (current === loading) {
				state = json || null;
				render();
			}
		}, function () {
			state = null;
			render();
		});
	}

	function init() {
		refresh();

		if (window.jQuery) {
			window.jQuery(document).ajaxComplete(function (event, xhr, settings) {
				var url = String(settings && settings.url || '');

				if (/checkout\/(shipping_address|payment_address|register|login)/.test(url)) {
					window.CsomagpiacPicker.clearCache();
					refresh();
				} else if (/checkout\/shipping_method\.save/.test(url)) {
					refresh();
				}
			});
		}
	}

	if (document.readyState === 'loading') {
		document.addEventListener('DOMContentLoaded', init);
	} else {
		init();
	}
})(window, document);

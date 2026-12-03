/**
 * Csomagpiac – térképes csomagpontválasztó (keretrendszer nélkül; a pénztár és az admin is ezt használja).
 *
 * Asztali nézet: balra a térkép, jobbra a kereső és a lista. Mobilon alulról felcsúszó lap.
 * Ha a térkép nem tölthető be, a kereső és a lista akkor is működik. A Leaflet csak megnyitáskor töltődik be.
 *
 * Konfiguráció: window.cspPicker = { assetBase, tileUrl, attribution, i18n }.
 * Egy pont: [id, lat, lng, typeId, name, zip, city, address, openHours].
 */
(function (window, document) {
	'use strict';

	var ID = 0, LAT = 1, LNG = 2, TYPE = 3, NAME = 4, ZIP = 5, CITY = 6, ADDRESS = 7, HOURS = 8;
	var LIST_LIMIT = 60;
	var HUNGARY_CENTER = [47.16, 19.5];
	var cache = {};

	var config = function () { return window.cspPicker || {}; };
	var t = function (key, fallback) { var i18n = config().i18n || {}; return i18n[key] || fallback || ''; };
	var sprintf = function (text) {
		var values = Array.prototype.slice.call(arguments, 1);
		return values.reduce(function (result, value) { return result.replace(/%(\d\$)?[sd]/, value); }, text);
	};

	/* ---------- adatok ---------- */

	function loadPoints(url) {
		if (!cache[url]) {
			cache[url] = window.fetch(url, { credentials: 'same-origin', headers: { Accept: 'application/json' } })
				.then(function (response) {
					if (!response.ok) { throw new Error('HTTP ' + response.status); }
					return response.json();
				})
				.then(function (json) {
					if (json && json.error) { throw new Error(json.error); }
					return { types: json.types || {}, points: Array.isArray(json.points) ? json.points : [], postcode: json.postcode || '' };
				});
			cache[url].catch(function () { delete cache[url]; });
		}
		return cache[url];
	}

	function clearCache() { cache = {}; }

	function normalize(value) {
		return String(value == null ? '' : value).toLocaleLowerCase('hu-HU').normalize('NFD').replace(/[̀-ͯ]/g, '').trim();
	}

	function hasCoordinates(point) { return point[LAT] !== null && point[LNG] !== null; }

	function formatAddress(point) { return (point[ZIP] + ' ' + point[CITY] + ', ' + point[ADDRESS]).trim(); }

	function search(points, query) {
		var needle = normalize(query);
		if (needle === '') { return points; }
		var words = needle.split(/\s+/).filter(Boolean);

		return points.filter(function (point) {
			var haystack = point._search || (point._search = normalize(point[ZIP] + ' ' + point[CITY] + ' ' + point[NAME] + ' ' + point[ADDRESS]));
			if (normalize(point[ID]) === needle) { return true; }
			return words.every(function (word) {
				if (/^\d+$/.test(word)) { return String(point[ZIP]).indexOf(word) === 0 || haystack.indexOf(word) !== -1; }
				return haystack.indexOf(word) !== -1;
			});
		});
	}

	function nearPostcode(points, postcode) {
		var zip = String(postcode || '').replace(/\s+/g, '');
		if (zip.length < 2) { return null; }
		var steps = [
			[function (p) { return p[ZIP] === zip; }, 14],
			[function (p) { return String(p[ZIP]).indexOf(zip.slice(0, 3)) === 0; }, 13],
			[function (p) { return String(p[ZIP]).indexOf(zip.slice(0, 2)) === 0; }, 12]
		];
		for (var i = 0; i < steps.length; i++) {
			var found = points.filter(steps[i][0]);
			if (found.length) { return { points: found, maxZoom: steps[i][1] }; }
		}
		return null;
	}

	function openingHours(value, dayLabels, closedLabel) {
		if (!value) { return []; }
		return String(value).split(/\r?\n/).map(function (line) { return line.trim(); }).filter(Boolean).map(function (line) {
			var match = line.match(/^([^:]+):\s*(.*)$/);
			if (!match) { return ['', line]; }
			var day = normalize(match[1]);
			return [dayLabels[day] || match[1], match[2] || closedLabel];
		});
	}

	/* ---------- DOM segédek ---------- */

	function el(tag, attributes, children) {
		var node = document.createElement(tag);
		Object.keys(attributes || {}).forEach(function (key) {
			var value = attributes[key];
			if (value === null || value === undefined || value === false) { return; }
			if (key === 'className') { node.className = value; }
			else if (key === 'text') { node.textContent = value; }
			else if (key.indexOf('on') === 0 && typeof value === 'function') { node.addEventListener(key.slice(2).toLowerCase(), value); }
			else { node.setAttribute(key, value === true ? '' : value); }
		});
		(Array.isArray(children) ? children : [children]).filter(Boolean).forEach(function (child) {
			node.append(typeof child === 'string' ? document.createTextNode(child) : child);
		});
		return node;
	}

	function icon(name) {
		var paths = {
			close: '<path d="M18 6 6 18M6 6l12 12"/>',
			search: '<circle cx="11" cy="11" r="7"/><path d="m21 21-4.3-4.3"/>',
			locate: '<circle cx="12" cy="12" r="3"/><path d="M12 2v3M12 19v3M2 12h3M19 12h3"/><circle cx="12" cy="12" r="8"/>',
			pin: '<path d="M20 10c0 6-8 12-8 12S4 16 4 10a8 8 0 0 1 16 0Z"/><circle cx="12" cy="10" r="3"/>',
			clock: '<circle cx="12" cy="12" r="9"/><path d="M12 7v5l3 2"/>'
		};
		var span = el('span', { className: 'csp-icon', 'aria-hidden': 'true' });
		span.innerHTML = '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" focusable="false">' + paths[name] + '</svg>';
		return span;
	}

	function toPublicPoint(point, types) {
		return {
			id: point[ID], typeId: point[TYPE], typeName: types[point[TYPE]] || '', name: point[NAME],
			zip: point[ZIP], city: point[CITY], address: point[ADDRESS], lat: point[LAT], lng: point[LNG], openHours: point[HOURS]
		};
	}

	/* ---------- Leaflet betöltése ---------- */

	var leafletPromise = null;

	function loadAsset(tag, attributes) {
		return new Promise(function (resolve, reject) {
			var node = document.createElement(tag);
			Object.keys(attributes).forEach(function (key) { node[key] = attributes[key]; });
			node.onload = function () { resolve(); };
			node.onerror = function () { reject(new Error('Asset failed: ' + (attributes.src || attributes.href))); };
			document.head.appendChild(node);
		});
	}

	function loadLeaflet() {
		if (!leafletPromise) {
			var base = (config().assetBase || '').replace(/\/?$/, '/');
			leafletPromise = Promise.all([
				loadAsset('link', { rel: 'stylesheet', href: base + 'leaflet/leaflet.css' }),
				loadAsset('link', { rel: 'stylesheet', href: base + 'leaflet/MarkerCluster.css' }),
				window.L ? Promise.resolve() : loadAsset('script', { src: base + 'leaflet/leaflet.js' })
			]).then(function () {
				return window.L && window.L.markerClusterGroup ? null : loadAsset('script', { src: base + 'leaflet/leaflet.markercluster.js' });
			});
			leafletPromise.catch(function () { leafletPromise = null; });
		}
		return leafletPromise;
	}

	function createMap(options) {
		return loadLeaflet().then(function () {
			var L = window.L;
			var pinIcon = function (selected) {
				return L.divIcon({
					className: 'csp-map-pin' + (selected ? ' is-selected' : ''),
					html: '<svg viewBox="0 0 24 24" aria-hidden="true" focusable="false"><path d="M20 10c0 6-8 12-8 12S4 16 4 10a8 8 0 0 1 16 0Z"/><circle cx="12" cy="10" r="3"/></svg>',
					iconSize: [32, 32], iconAnchor: [16, 31], popupAnchor: [0, -28]
				});
			};
			var clusterIcon = function (cluster) {
				var count = cluster.getChildCount();
				var size = count < 10 ? 34 : count < 100 ? 40 : 48;
				return L.divIcon({ className: 'csp-map-cluster', html: '<span>' + count + '</span>', iconSize: [size, size] });
			};

			var map = L.map(options.element, { zoomControl: true, attributionControl: true }).setView(HUNGARY_CENTER, 7);
			L.tileLayer(options.tileUrl, { maxZoom: 19, attribution: options.attribution }).addTo(map);

			var cluster = L.markerClusterGroup({ showCoverageOnHover: false, maxClusterRadius: 50, disableClusteringAtZoom: 16, chunkedLoading: true, iconCreateFunction: clusterIcon });
			map.addLayer(cluster);

			var markers = {};

			var fitTo = function (list, maxZoom) {
				var located = list.filter(hasCoordinates);
				if (located.length === 0) { return false; }
				map.fitBounds(L.latLngBounds(located.map(function (p) { return [p[LAT], p[LNG]]; })), { padding: [30, 30], maxZoom: maxZoom || 14 });
				return true;
			};

			return {
				setPoints: function (points, selected) {
					cluster.clearLayers();
					markers = {};
					cluster.addLayers(points.filter(hasCoordinates).map(function (point) {
						var marker = L.marker([point[LAT], point[LNG]], { icon: pinIcon(point[ID] === selected), title: point[NAME], alt: point[NAME], keyboard: true });
						marker.bindPopup(function () { return options.popup(point); }, { minWidth: 220, maxWidth: 300, autoPanPadding: [20, 20] });
						markers[point[ID]] = marker;
						return marker;
					}));
				},
				fitTo: fitTo,
				focus: function (id) {
					var marker = markers[id];
					if (marker) { cluster.zoomToShowLayer(marker, function () { marker.openPopup(); }); return true; }
					return false;
				},
				visible: function (points) {
					var bounds = map.getBounds();
					var center = map.getCenter();
					return points.filter(function (p) { return hasCoordinates(p) && bounds.contains([p[LAT], p[LNG]]); })
						.map(function (p) { return [center.distanceTo([p[LAT], p[LNG]]), p]; })
						.sort(function (a, b) { return a[0] - b[0]; })
						.map(function (entry) { return entry[1]; });
				},
				reset: function () { map.setView(HUNGARY_CENTER, 7); },
				locate: function () {
					return new Promise(function (resolve, reject) {
						if (!window.navigator.geolocation) { reject(new Error('unsupported')); return; }
						window.navigator.geolocation.getCurrentPosition(function (position) {
							map.setView([position.coords.latitude, position.coords.longitude], 14);
							resolve();
						}, reject, { enableHighAccuracy: false, timeout: 10000, maximumAge: 300000 });
					});
				},
				onMove: function (callback) { map.on('moveend', callback); },
				closePopup: function () { map.closePopup(); },
				invalidateSize: function () { map.invalidateSize(); }
			};
		});
	}

	/* ---------- a választó ---------- */

	function PointPicker() {
		this.root = null;
		this.map = null;
		this.mapFailed = false;
		this.points = [];
		this.types = {};
		this.options = {};
		this.searchTimer = null;
		this.opener = null;
		this.busy = false;
		this.onKeyDown = this.onKeyDown.bind(this);
	}

	PointPicker.prototype.build = function () {
		var self = this;
		if (this.root) { return; }

		this.searchInput = el('input', {
			type: 'search', className: 'csp-picker__search-input', placeholder: t('searchPlaceholder', 'Postcode, city or address'),
			'aria-label': t('searchLabel', 'Search pickup points'), autocomplete: 'off',
			onInput: function () { self.onSearch(false); },
			onKeydown: function (event) { if (event.key === 'Enter') { event.preventDefault(); self.onSearch(true); } }
		});

		this.locateButton = el('button', { type: 'button', className: 'csp-picker__locate', onClick: function () { self.locate(); } }, [icon('locate'), el('span', { text: t('locate', 'My location') })]);
		this.count = el('p', { className: 'csp-picker__count', 'aria-live': 'polite' });
		this.message = el('p', { className: 'csp-picker__message', role: 'alert', hidden: true });
		this.list = el('ul', { className: 'csp-picker__list', role: 'list' });
		this.mapElement = el('div', { className: 'csp-picker__map' });
		this.overlay = el('div', { className: 'csp-picker__overlay' });
		this.title = el('h2', { className: 'csp-picker__title', id: 'csp-picker-title', text: t('title', 'Choose a pickup point') });
		this.subtitle = el('p', { className: 'csp-picker__eyebrow' });

		this.dialog = el('div', { className: 'csp-picker__dialog', role: 'dialog', 'aria-modal': 'true', 'aria-labelledby': 'csp-picker-title' }, [
			el('header', { className: 'csp-picker__header' }, [
				el('div', {}, [this.subtitle, this.title]),
				el('button', { type: 'button', className: 'csp-picker__close', 'aria-label': t('close', 'Close'), onClick: function () { self.close(); } }, [icon('close')])
			]),
			el('div', { className: 'csp-picker__body' }, [
				el('div', { className: 'csp-picker__search' }, [el('label', { className: 'csp-picker__search-field' }, [icon('search'), this.searchInput]), this.locateButton]),
				el('div', { className: 'csp-picker__map-wrap' }, [this.mapElement, this.overlay]),
				el('div', { className: 'csp-picker__results' }, [this.count, this.message, this.list])
			])
		]);

		this.root = el('div', { className: 'csp-picker', hidden: true }, [el('div', { className: 'csp-picker__backdrop', onClick: function () { self.close(); } }), this.dialog]);
		document.body.append(this.root);
	};

	PointPicker.prototype.open = function (options) {
		var self = this;
		this.build();
		this.options = options;
		this.opener = document.activeElement;
		this.busy = false;
		this.subtitle.textContent = options.carrier || '';
		this.searchInput.value = '';
		this.showMessage('');
		this.setOverlay('loading', t('loading', 'Loading pickup points…'));
		this.list.replaceChildren();
		this.count.textContent = '';

		this.root.hidden = false;
		document.documentElement.classList.add('csp-picker-open');
		document.addEventListener('keydown', this.onKeyDown);
		window.requestAnimationFrame(function () { self.root.classList.add('is-open'); });
		window.setTimeout(function () { self.searchInput.focus({ preventScroll: true }); }, 50);

		return loadPoints(options.url).then(function (data) {
			self.points = data.points;
			self.types = data.types;

			if (!self.options.postcode && data.postcode) { self.options.postcode = data.postcode; }

			if (self.points.length === 0) {
				self.setOverlay('empty', t('empty', 'No pickup points are available for this shipping method yet.'));
				return;
			}

			return self.ensureMap().then(function () {
				self.setOverlay(null);
				if (self.map) {
					self.map.setPoints(self.points, options.selectedId);
					window.setTimeout(function () { self.map.invalidateSize(); self.initialView(); }, 300);
				} else {
					self.initialView();
				}
			});
		}, function () {
			self.setOverlay('error', t('loadError', 'The pickup points could not be loaded. Please try again.'));
		});
	};

	PointPicker.prototype.ensureMap = function () {
		var self = this;
		if (this.map || this.mapFailed) { return Promise.resolve(); }

		return createMap({
			element: this.mapElement, tileUrl: config().tileUrl, attribution: config().attribution,
			popup: function (point) { return self.popup(point); }
		}).then(function (map) {
			self.map = map;
			self.map.onMove(function () { if (self.searchInput.value.trim() === '') { self.renderList(); } });
		}, function (error) {
			if (window.console) { window.console.warn('Csomagpiac: map unavailable', error); }
			self.mapFailed = true;
			self.root.classList.add('is-map-less');
		});
	};

	PointPicker.prototype.initialView = function () {
		var selectedId = this.options.selectedId;
		var selected = selectedId && this.points.find(function (p) { return p[ID] === selectedId; });

		if (selected && this.map && this.map.focus(selected[ID])) { this.renderList(); return; }

		var near = nearPostcode(this.points, this.options.postcode);
		if (this.map && (!near || !this.map.fitTo(near.points, near.maxZoom))) { this.map.reset(); }
		this.renderList(near ? near.points : null);
	};

	PointPicker.prototype.onSearch = function (immediate) {
		var self = this;
		window.clearTimeout(this.searchTimer);
		this.searchTimer = window.setTimeout(function () {
			var query = self.searchInput.value;
			var results = self.renderList();
			if (self.map && query.trim().length >= 2 && results.length) { self.map.fitTo(results.slice(0, 500), 13); }
		}, immediate ? 0 : 250);
	};

	PointPicker.prototype.renderList = function (fallback) {
		var self = this;
		var query = this.searchInput.value.trim();
		var results;

		if (query !== '') { results = search(this.points, query); }
		else if (this.map) { results = this.map.visible(this.points); }
		else { results = fallback || this.points; }

		this.count.textContent = this.countText(results.length, query !== '');
		this.list.replaceChildren.apply(this.list, results.slice(0, LIST_LIMIT).map(function (p) { return self.listItem(p); }));
		return results;
	};

	PointPicker.prototype.countText = function (total, searching) {
		if (total === 0) {
			return searching ? t('noResults', 'No pickup point matches your search.') : t('noneInView', 'No pickup points in this area. Zoom out or search.');
		}
		var text = searching ? t('resultsCount', '%d results') : t('inViewCount', '%d pickup points in this area');
		var suffix = total > LIST_LIMIT ? ' ' + sprintf(t('firstShown', '(first %d shown)'), LIST_LIMIT) : '';
		return sprintf(text, total) + suffix;
	};

	PointPicker.prototype.listItem = function (point) {
		var self = this;
		var isSelected = point[ID] === this.options.selectedId;
		var type = this.types[point[TYPE]] || '';

		var chooseButton = el('button', {
			type: 'button', className: 'csp-picker__choose' + (isSelected ? ' is-selected' : ''),
			onClick: function (event) { self.choose(point, event.currentTarget); },
			'aria-label': sprintf(t('chooseNamed', 'Choose %s'), point[NAME])
		}, isSelected ? t('selected', 'Selected') : t('choose', 'Choose'));

		var details = el('button', {
			type: 'button', className: 'csp-picker__item-main', onClick: function () { self.focusPoint(point); },
			'aria-label': sprintf(t('showOnMap', 'Show %s on the map'), point[NAME])
		}, [
			type ? el('span', { className: 'csp-picker__badge', text: type }) : null,
			el('span', { className: 'csp-picker__item-name', text: point[NAME] }),
			el('span', { className: 'csp-picker__item-address', text: formatAddress(point) })
		]);

		return el('li', { className: 'csp-picker__item' + (isSelected ? ' is-selected' : '') }, [details, chooseButton]);
	};

	PointPicker.prototype.focusPoint = function (point) {
		if (!this.map) { return; }
		if (window.matchMedia('(max-width: 781px)').matches) { this.mapElement.scrollIntoView({ block: 'nearest', behavior: 'smooth' }); }
		this.map.focus(point[ID]);
	};

	PointPicker.prototype.popup = function (point) {
		var self = this;
		var hours = openingHours(point[HOURS], t('days', {}), t('closed', 'closed'));
		var button = el('button', {
			type: 'button', className: 'csp-picker__popup-choose', onClick: function (event) { self.choose(point, event.currentTarget); }
		}, point[ID] === this.options.selectedId ? t('selected', 'Selected') : t('chooseThis', 'Choose this point'));

		var dl = [];
		hours.forEach(function (row) { dl.push(el('dt', { text: row[0] })); dl.push(el('dd', { text: row[1] })); });

		return el('div', { className: 'csp-picker__popup' }, [
			el('p', { className: 'csp-picker__popup-type', text: this.types[point[TYPE]] || '' }),
			el('p', { className: 'csp-picker__popup-name', text: point[NAME] }),
			el('p', { className: 'csp-picker__popup-address', text: formatAddress(point) }),
			hours.length ? el('details', { className: 'csp-picker__hours' }, [el('summary', {}, [icon('clock'), t('openingHours', 'Opening hours')]), el('dl', {}, dl)]) : null,
			button
		]);
	};

	PointPicker.prototype.choose = function (point, button) {
		var self = this;
		if (this.busy) { return; }
		this.busy = true;
		this.showMessage('');
		var label = button ? button.textContent : '';

		if (button) { button.disabled = true; button.textContent = t('saving', 'Saving…'); }

		Promise.resolve(this.options.onSelect ? this.options.onSelect(toPublicPoint(point, this.types)) : null).then(function () {
			self.options.selectedId = point[ID];
			self.busy = false;
			self.close();
		}, function (error) {
			self.showMessage((error && error.message) || t('saveError', 'The pickup point could not be saved. Please try again.'));
			if (button) { button.disabled = false; button.textContent = label; }
			self.busy = false;
		});
	};

	PointPicker.prototype.locate = function () {
		var self = this;
		if (!this.map) { return; }
		this.locateButton.disabled = true;
		this.showMessage('');
		this.map.locate().then(function () {
			self.searchInput.value = '';
			self.renderList();
		}, function () {
			self.showMessage(t('locateError', 'Your location could not be determined. Search by postcode or city instead.'));
		}).then(function () { self.locateButton.disabled = false; });
	};

	PointPicker.prototype.setOverlay = function (state, text) {
		this.overlay.dataset.state = state || '';
		this.overlay.hidden = !state;
		this.overlay.textContent = text || '';
	};

	PointPicker.prototype.showMessage = function (text) {
		this.message.textContent = text;
		this.message.hidden = !text;
	};

	PointPicker.prototype.onKeyDown = function (event) {
		if (event.key === 'Escape') { event.preventDefault(); this.close(); return; }
		if (event.key !== 'Tab') { return; }

		var focusable = Array.prototype.slice.call(this.dialog.querySelectorAll('button:not([disabled]), input, summary, a[href], [tabindex]:not([tabindex="-1"])'))
			.filter(function (node) { return node.offsetParent !== null; });
		if (focusable.length === 0) { return; }

		var first = focusable[0];
		var last = focusable[focusable.length - 1];
		if (event.shiftKey && document.activeElement === first) { event.preventDefault(); last.focus(); }
		else if (!event.shiftKey && document.activeElement === last) { event.preventDefault(); first.focus(); }
	};

	PointPicker.prototype.close = function () {
		if (!this.root || this.root.hidden) { return; }
		window.clearTimeout(this.searchTimer);
		if (this.map) { this.map.closePopup(); }
		this.root.classList.remove('is-open');
		this.root.hidden = true;
		document.documentElement.classList.remove('csp-picker-open');
		document.removeEventListener('keydown', this.onKeyDown);
		if (this.opener && typeof this.opener.focus === 'function' && document.contains(this.opener)) { this.opener.focus({ preventScroll: true }); }
		if (this.options.onClose) { this.options.onClose(); }
	};

	var instance = null;

	/**
	 * Kiválasztott pont kártyája (pénztár, admin).
	 */
	function renderPointCard(point, options) {
		options = options || {};
		if (!point) {
			return el('button', { type: 'button', className: 'csp-point-card__open btn btn-primary', onClick: options.onChange, disabled: !!options.disabled },
				[icon('pin'), el('span', { text: t('chooseCta', 'Choose a pickup point') })]);
		}
		return el('div', { className: 'csp-point-card' }, [
			el('span', { className: 'csp-point-card__icon' }, [icon('pin')]),
			el('span', { className: 'csp-point-card__body' }, [
				point.typeName ? el('span', { className: 'csp-point-card__type', text: point.typeName }) : null,
				el('strong', { className: 'csp-point-card__name', text: point.name }),
				el('span', { className: 'csp-point-card__address', text: point.zip + ' ' + point.city + ', ' + point.address })
			]),
			options.disabled ? null : el('button', { type: 'button', className: 'csp-point-card__change', onClick: options.onChange }, t('change', 'Change'))
		]);
	}

	window.CsomagpiacPicker = {
		open: function (options) {
			if (!instance) { instance = new PointPicker(); }
			return instance.open(options);
		},
		renderPointCard: renderPointCard,
		clearCache: clearCache
	};
})(window, document);

/*!
 * WP Instagram Feed — builder.js
 * Gerador de shortcode: monta o código a partir do formulário e mostra a
 * pré-visualização real (HTML do servidor + feed.css/feed.js) num iframe srcdoc.
 */
(function () {
	'use strict';

	var cfg = window.wpigBuilder || {};
	var i18n = cfg.i18n || {};
	var root = document.querySelector('[data-wpig-builder]');
	if (!root) {
		return;
	}

	var form = root.querySelector('[data-wpig-builder-form]');
	var output = root.querySelector('[data-wpig-shortcode]');
	var mirror = root.querySelector('[data-wpig-shortcode-mirror]');
	var preview = root.querySelector('[data-wpig-preview]');
	var stage = root.querySelector('[data-wpig-stage]');
	var frame = root.querySelector('[data-wpig-frame]');
	var iframe = root.querySelector('[data-wpig-iframe]');
	var status = root.querySelector('[data-wpig-preview-status]');
	var openBtn = root.querySelector('[data-wpig-preview-open]');
	var closeBtn = root.querySelector('[data-wpig-preview-close]');

	var DESKTOP_WIDTH = 1100;
	var MOBILE_WIDTH = 390;
	var MOBILE_HEIGHT = 760;
	var PHONE_BORDER = 12;
	var STORAGE_KEY = 'wpigPreviewHidden';
	var ORDER = ['conta', 'posts', 'colunas', 'layout', 'tempo', 'cabecalho', 'seguir', 'stories', 'legenda', 'curtidas', 'comentarios', 'lightbox', 'carregar_mais', 'ver_mais'];
	var DEFAULT_TEMPO = 5;

	var defaults = cfg.defaults || {};
	var device = 'desktop';
	var requestId = 0;
	var timer = 0;
	var contentHeight = 400;
	var previousHeight = 0;
	var observer = null;

	function t(key, fallback) {
		return Object.prototype.hasOwnProperty.call(i18n, key) ? i18n[key] : fallback;
	}

	function isYes(value) {
		return ['sim', 's', 'yes', 'y', '1', 'true', 'on'].indexOf(String(value).toLowerCase()) !== -1;
	}

	/* ------------------------------------------------------------------ */
	/* Estado do formulário → atributos                                     */
	/* ------------------------------------------------------------------ */

	function field(name) {
		return form.elements[name];
	}

	function readState() {
		var state = {};
		ORDER.forEach(function (name) {
			var el = field(name);
			if (!el) {
				return;
			}
			if (el.type === 'checkbox') {
				state[name] = el.checked ? 'sim' : 'nao';
			} else if (el.length !== undefined && el.tagName !== 'SELECT') {
				var checked = Array.prototype.filter.call(el, function (r) {
					return r.checked;
				})[0];
				state[name] = checked ? checked.value : String(defaults[name] || '');
			} else {
				state[name] = String(el.value);
			}
		});
		var posts = parseInt(state.posts, 10);
		state.posts = String(Math.max(1, Math.min(50, isNaN(posts) ? 9 : posts)));
		if (state.tempo !== undefined) {
			var tempo = parseInt(state.tempo, 10);
			state.tempo = String(Math.max(0, Math.min(60, isNaN(tempo) ? DEFAULT_TEMPO : tempo)));
			if (state.layout === 'grid') {
				delete state.tempo;
			}
		}
		return state;
	}

	function isDefault(name, value, state) {
		var def = defaults[name] !== undefined ? String(defaults[name]) : '';
		if (name === 'layout') {
			return (value === 'grid' ? 'grid' : 'carrossel') === (def === 'grid' || def === '' ? 'grid' : 'carrossel');
		}
		if (name === 'tempo') {
			return String(value) === String(DEFAULT_TEMPO);
		}
		if (name === 'seguir') {
			// Sem `seguir`, o botão acompanha o cabeçalho do perfil.
			return isYes(value) === isYes(state && state.cabecalho !== undefined ? state.cabecalho : 'sim');
		}
		if (['cabecalho', 'stories', 'legenda', 'curtidas', 'comentarios', 'lightbox', 'carregar_mais', 'ver_mais'].indexOf(name) !== -1) {
			return isYes(value) === isYes(def || 'sim');
		}
		return String(value) === def;
	}

	function buildShortcode(state) {
		var parts = ['[' + (cfg.tag || 'wp_instagram_feed')];
		ORDER.forEach(function (name) {
			if (state[name] === undefined || isDefault(name, state[name], state)) {
				return;
			}
			var value = String(state[name]).replace(/"/g, '');
			if (name === 'conta' && value === '') {
				return;
			}
			parts.push(name + '="' + value + '"');
		});
		return parts.join(' ') + ']';
	}

	function updateShortcode() {
		var state = readState();
		var code = buildShortcode(state);
		Array.prototype.forEach.call(form.querySelectorAll('[data-wpig-show-for]'), function (box) {
			box.hidden = box.getAttribute('data-wpig-show-for') !== state.layout;
		});
		if (output) {
			output.value = code;
		}
		if (mirror) {
			mirror.textContent = code;
		}
	}

	/* ------------------------------------------------------------------ */
	/* Pré-visualização                                                     */
	/* ------------------------------------------------------------------ */

	function escapeHtml(s) {
		return String(s).replace(/[&<>"']/g, function (c) {
			return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
		});
	}

	function scriptJson(obj) {
		return JSON.stringify(obj).replace(/</g, '\\u003c').replace(/>/g, '\\u003e').replace(/&/g, '\\u0026');
	}

	function buildDoc(html, message) {
		var pad = device === 'mobile' ? 12 : 24;
		var hasStories = !message && String(html).indexOf('data-wpig-stories') !== -1;
		var body = message
			? '<div class="wpig-preview-empty"><p>' + escapeHtml(message) + '</p></div>'
			: html;
		return '<!DOCTYPE html><html lang="pt-BR"><head><meta charset="utf-8">' +
			'<meta name="viewport" content="width=device-width, initial-scale=1">' +
			'<link rel="stylesheet" href="' + escapeHtml(cfg.feedCss || '') + '">' +
			(hasStories ? '<link rel="stylesheet" href="' + escapeHtml(cfg.storiesCss || '') + '">' : '') +
			'<style>html{background:#fff' + (device === 'desktop' ? ';overflow:hidden' : '') + '}body{margin:0;padding:' + (device === 'mobile' ? 26 : pad) + 'px ' + pad + 'px ' + pad + 'px;font-family:-apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,Oxygen-Sans,Ubuntu,sans-serif;font-size:15px;line-height:1.5;color:#1d2327}' +
			'.wpig-preview-empty{border:1px dashed #c3c4c7;border-radius:8px;padding:32px 20px;text-align:center;color:#50575e;background:#f6f7f7}.wpig-preview-empty p{margin:0}</style>' +
			'</head><body>' + body +
			'<script>window.wpigFeed=' + scriptJson(cfg.feedData || {}) + ';<\/script>' +
			(message ? '' : '<script src="' + escapeHtml(cfg.feedJs || '') + '"><\/script>') +
			(hasStories ? '<script src="' + escapeHtml(cfg.storiesJs || '') + '"><\/script>' : '') +
			'</body></html>';
	}

	function setStatus(text) {
		if (status) {
			status.textContent = text || '';
		}
	}

	function layout() {
		if (!stage || !frame || !iframe) {
			return;
		}
		var avail = Math.max(200, stage.clientWidth);
		var scale;
		if (device === 'mobile') {
			scale = Math.min(1, (avail - PHONE_BORDER * 2) / MOBILE_WIDTH);
			iframe.style.width = MOBILE_WIDTH + 'px';
			iframe.style.height = MOBILE_HEIGHT + 'px';
			frame.style.width = Math.round(MOBILE_WIDTH * scale + PHONE_BORDER * 2) + 'px';
			frame.style.height = Math.round(MOBILE_HEIGHT * scale + PHONE_BORDER * 2) + 'px';
		} else {
			scale = Math.min(1, (avail - 2) / DESKTOP_WIDTH);
			iframe.style.width = DESKTOP_WIDTH + 'px';
			iframe.style.height = contentHeight + 'px';
			frame.style.width = Math.round(DESKTOP_WIDTH * scale + 2) + 'px';
			frame.style.height = Math.round(contentHeight * scale + 2) + 'px';
		}
		iframe.style.transform = scale < 1 ? 'scale(' + scale + ')' : '';
		frame.setAttribute('data-scale', scale.toFixed(3));
	}

	function measure() {
		var doc = iframe.contentDocument;
		if (!doc || !doc.body) {
			return;
		}
		var h = Math.max(200, Math.ceil(doc.documentElement.scrollHeight));
		if (device === 'desktop') {
			// Com o iframe na altura do conteúdo, mede pelo corpo para não "travar" numa altura maior.
			h = Math.max(200, Math.ceil(doc.body.getBoundingClientRect().height));
		}
		// Ignora oscilação entre duas alturas (A → B → A) causada pelo próprio redimensionamento.
		if (Math.abs(h - contentHeight) > 8 && Math.abs(h - previousHeight) > 8) {
			previousHeight = contentHeight;
			contentHeight = h;
			layout();
		}
	}

	function onFrameLoad() {
		if (observer) {
			observer.disconnect();
			observer = null;
		}
		var win = iframe.contentWindow;
		var doc = iframe.contentDocument;
		if (!win || !doc || !doc.body) {
			return;
		}
		measure();
		if (win.ResizeObserver) {
			observer = new win.ResizeObserver(function () {
				measure();
			});
			observer.observe(doc.body);
		}
		frame.classList.remove('is-loading');
	}

	function render(html, message) {
		if (!iframe) {
			return;
		}
		previousHeight = 0;
		iframe.srcdoc = buildDoc(html, message);
	}

	function refresh() {
		if (!iframe || !cfg.ajaxUrl) {
			return;
		}
		var id = ++requestId;
		var state = readState();
		var body = new URLSearchParams();
		body.append('action', 'wpig_builder_preview');
		body.append('nonce', cfg.nonce || '');
		Object.keys(state).forEach(function (k) {
			body.append('atts[' + k + ']', state[k]);
		});

		frame.classList.add('is-loading');
		setStatus(t('loading', 'Atualizando…'));

		fetch(cfg.ajaxUrl, {
			method: 'POST',
			credentials: 'same-origin',
			headers: { 'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8' },
			body: body.toString()
		}).then(function (res) {
			return res.json();
		}).then(function (json) {
			if (id !== requestId) {
				return;
			}
			if (!json || !json.success) {
				throw new Error('preview');
			}
			var d = json.data || {};
			render(d.html || '', d.empty ? (d.message || '') : '');
			setStatus(t('ready', 'Atualizado'));
		}).catch(function () {
			if (id !== requestId) {
				return;
			}
			frame.classList.remove('is-loading');
			render('', t('error', 'Não foi possível atualizar a pré-visualização.'));
			setStatus('');
		});
	}

	function schedule() {
		window.clearTimeout(timer);
		timer = window.setTimeout(refresh, 400);
	}

	function setDevice(next) {
		if (next === device) {
			return;
		}
		device = next;
		preview.classList.toggle('is-mobile', device === 'mobile');
		Array.prototype.forEach.call(preview.querySelectorAll('[data-device]'), function (btn) {
			var on = btn.getAttribute('data-device') === device;
			btn.classList.toggle('is-current', on);
			btn.setAttribute('aria-pressed', on ? 'true' : 'false');
		});
		layout();
		refresh();
	}

	function setPreviewOpen(open, focus) {
		preview.hidden = !open;
		if (openBtn) {
			openBtn.hidden = open;
		}
		root.classList.toggle('is-preview-closed', !open);
		try {
			window.localStorage.setItem(STORAGE_KEY, open ? '0' : '1');
		} catch (err) {
			// Armazenamento indisponível.
		}
		if (open) {
			layout();
			refresh();
			if (focus && closeBtn) {
				closeBtn.focus();
			}
		} else if (focus && openBtn) {
			openBtn.focus();
		}
	}

	/* ------------------------------------------------------------------ */
	/* Eventos                                                              */
	/* ------------------------------------------------------------------ */

	form.addEventListener('input', function (e) {
		var target = e.target;
		if (target && target.getAttribute('data-wpig-mirror')) {
			var dest = field(target.getAttribute('data-wpig-mirror'));
			if (dest) {
				dest.value = target.value;
			}
		} else if (target && target.name === 'posts') {
			var range = form.querySelector('[data-wpig-mirror="posts"]');
			if (range) {
				range.value = target.value;
			}
		}
		updateShortcode();
		if (!preview.hidden) {
			schedule();
		}
	});
	form.addEventListener('change', function () {
		updateShortcode();
		if (!preview.hidden) {
			schedule();
		}
	});

	var reset = form.querySelector('[data-wpig-reset]');
	if (reset) {
		reset.addEventListener('click', function () {
			Array.prototype.forEach.call(form.elements, function (el) {
				if (!el.name && !el.getAttribute('data-wpig-mirror')) {
					return;
				}
				var def = el.getAttribute('data-default');
				if (el.getAttribute('data-wpig-mirror')) {
					el.value = String(defaults.posts || 9);
				} else if (def === null) {
					return;
				} else if (el.type === 'checkbox') {
					el.checked = isYes(def);
				} else if (el.type === 'radio') {
					el.checked = el.value === def;
				} else {
					el.value = def;
				}
			});
			updateShortcode();
			schedule();
		});
	}

	Array.prototype.forEach.call(preview.querySelectorAll('[data-device]'), function (btn) {
		btn.addEventListener('click', function () {
			setDevice(btn.getAttribute('data-device'));
		});
	});

	if (closeBtn) {
		closeBtn.addEventListener('click', function () {
			setPreviewOpen(false, true);
		});
	}
	if (openBtn) {
		openBtn.addEventListener('click', function () {
			setPreviewOpen(true, true);
		});
	}

	if (iframe) {
		iframe.addEventListener('load', onFrameLoad);
	}
	if (window.ResizeObserver && stage) {
		// Só reage a mudanças reais de largura: a altura do quadro muda a altura da página,
		// a barra de rolagem aparece/some e isso criava um ciclo (pré-visualização piscando).
		var lastWidth = 0;
		var widthTimer = null;
		new ResizeObserver(function () {
			var w = stage.clientWidth;
			if (Math.abs(w - lastWidth) < 24) {
				return;
			}
			lastWidth = w;
			clearTimeout(widthTimer);
			widthTimer = setTimeout(layout, 120);
		}).observe(stage);
	} else {
		window.addEventListener('resize', layout);
	}

	updateShortcode();
	var hidden = false;
	try {
		hidden = window.localStorage.getItem(STORAGE_KEY) === '1';
	} catch (err) {
		hidden = false;
	}
	if (hidden) {
		setPreviewOpen(false, false);
	} else {
		layout();
		refresh();
	}
}());

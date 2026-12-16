/*!
 * WP Instagram Feed — admin.js
 * Comportamentos comuns do painel: confirmações, copiar, alterações não salvas,
 * seções laterais, contagem da moderação e gráfico SVG (sem bibliotecas).
 */
(function () {
	'use strict';

	var data = window.wpigAdmin || {};
	var i18n = data.i18n || {};
	var SVG = 'http://www.w3.org/2000/svg';
	var numberFormat = (window.Intl && Intl.NumberFormat) ? new Intl.NumberFormat('pt-BR') : null;

	function t(key, fallback) {
		return Object.prototype.hasOwnProperty.call(i18n, key) ? i18n[key] : fallback;
	}

	function each(selector, fn, scope) {
		Array.prototype.forEach.call((scope || document).querySelectorAll(selector), fn);
	}

	function num(n) {
		return numberFormat ? numberFormat.format(n) : String(n);
	}

	/* ------------------------------------------------------------------ */
	/* Confirmações e envio automático                                      */
	/* ------------------------------------------------------------------ */

	document.addEventListener('submit', function (e) {
		var form = e.target;
		if (!form || !form.getAttribute) {
			return;
		}
		var msg = form.getAttribute('data-wpig-confirm');
		if (msg && !window.confirm(msg)) {
			e.preventDefault();
		}
	}, true);

	each('[data-wpig-autosubmit] select', function (select) {
		select.addEventListener('change', function () {
			select.form.submit();
		});
	});

	/* ------------------------------------------------------------------ */
	/* Copiar                                                               */
	/* ------------------------------------------------------------------ */

	function copyText(text, input) {
		if (navigator.clipboard && window.isSecureContext) {
			return navigator.clipboard.writeText(text);
		}
		return new Promise(function (resolve, reject) {
			var field = input;
			var temp = null;
			if (!field) {
				temp = document.createElement('textarea');
				temp.value = text;
				temp.setAttribute('readonly', '');
				temp.style.position = 'fixed';
				temp.style.opacity = '0';
				document.body.appendChild(temp);
				field = temp;
			}
			field.focus();
			field.select();
			var ok = false;
			try {
				ok = document.execCommand('copy');
			} catch (err) {
				ok = false;
			}
			if (temp) {
				document.body.removeChild(temp);
			}
			if (ok) {
				resolve();
			} else {
				reject(new Error('copy'));
			}
		});
	}

	document.addEventListener('click', function (e) {
		var btn = e.target && e.target.closest ? e.target.closest('[data-wpig-copy]') : null;
		if (!btn) {
			return;
		}
		e.preventDefault();
		var source = document.querySelector(btn.getAttribute('data-wpig-copy'));
		if (!source) {
			return;
		}
		var text = 'value' in source ? source.value : source.textContent;
		var label = btn.querySelector('[data-wpig-copy-label]') || btn;
		var original = label.getAttribute('data-original') || label.textContent;
		label.setAttribute('data-original', original);
		copyText(text, 'value' in source ? source : null).then(function () {
			label.textContent = t('copied', 'Copiado!');
			btn.classList.add('is-done');
		}).catch(function () {
			label.textContent = original;
			window.alert(t('copyFail', 'Não foi possível copiar. Selecione o texto e use Ctrl+C.'));
		}).then(function () {
			window.clearTimeout(btn._wpigTimer);
			btn._wpigTimer = window.setTimeout(function () {
				label.textContent = original;
				btn.classList.remove('is-done');
			}, 2000);
		});
	});

	/* ------------------------------------------------------------------ */
	/* Alterações não salvas                                                */
	/* ------------------------------------------------------------------ */

	var dirtyForms = [];
	each('[data-wpig-dirty-form]', function (form) {
		var chip = form.querySelector('[data-wpig-dirty]');
		form._wpigDirty = false;
		function mark() {
			form._wpigDirty = true;
			if (chip) {
				chip.hidden = false;
			}
		}
		form.addEventListener('input', mark);
		form.addEventListener('change', mark);
		form.addEventListener('submit', function () {
			form._wpigDirty = false;
		});
		dirtyForms.push(form);
	});
	if (dirtyForms.length) {
		window.addEventListener('beforeunload', function (e) {
			var dirty = dirtyForms.some(function (f) {
				return f._wpigDirty;
			});
			if (dirty) {
				e.preventDefault();
				e.returnValue = '';
			}
		});
	}

	/* ------------------------------------------------------------------ */
	/* Moderação: contador de ocultas                                       */
	/* ------------------------------------------------------------------ */

	each('[data-wpig-hidden-count]', function (counter) {
		var form = counter.closest('form');
		if (!form) {
			return;
		}
		function update() {
			var hidden = form.querySelectorAll('[data-wpig-hide]:checked').length;
			var total = counter.getAttribute('data-total') || '0';
			var tpl = counter.getAttribute('data-template') || '%d / %d';
			var i = 0;
			counter.textContent = tpl.replace(/%d/g, function () {
				return i++ === 0 ? String(hidden) : String(total);
			});
			each('[data-wpig-hide]', function (input) {
				var item = input.closest('.wpig-mod-item');
				if (item) {
					item.classList.toggle('is-hidden', input.checked);
				}
			}, form);
		}
		form.addEventListener('change', update);
	});

	/* ------------------------------------------------------------------ */
	/* Seções laterais (Configurações / Ajuda)                              */
	/* ------------------------------------------------------------------ */

	each('[data-wpig-sections]', function (root) {
		var links = root.querySelectorAll('.wpig-sidenav a[data-section]');
		var savebar = root.querySelector('[data-wpig-savebar]');
		var referer = root.querySelector('[data-wpig-referer]');

		function show(slug, push) {
			var found = false;
			each('[data-section-panel]', function (panel) {
				var on = panel.getAttribute('data-section-panel') === slug;
				panel.hidden = !on;
				found = found || on;
			}, root);
			if (!found) {
				return false;
			}
			Array.prototype.forEach.call(links, function (a) {
				var on = a.getAttribute('data-section') === slug;
				a.classList.toggle('is-current', on);
				if (on) {
					a.setAttribute('aria-current', 'true');
				} else {
					a.removeAttribute('aria-current');
				}
			});
			if (savebar) {
				savebar.hidden = slug === 'manutencao';
			}
			if (push && window.history && window.history.replaceState) {
				var url = new URL(window.location.href);
				url.searchParams.set('secao', slug);
				url.searchParams.delete('settings-updated');
				window.history.replaceState(null, '', url.toString());
				if (referer) {
					referer.value = url.pathname + url.search;
				}
			}
			return true;
		}

		Array.prototype.forEach.call(links, function (a) {
			a.addEventListener('click', function (e) {
				if (show(a.getAttribute('data-section'), true)) {
					e.preventDefault();
				}
			});
		});
		var current = root.querySelector('.wpig-sidenav a.is-current');
		if (current) {
			show(current.getAttribute('data-section'), false);
		}
	});

	each('.wpig-help-page', function (page) {
		var nav = page.parentNode.querySelector('.wpig-sidenav');
		if (!nav) {
			return;
		}
		nav.addEventListener('click', function (e) {
			var a = e.target.closest('a');
			if (!a) {
				return;
			}
			each('a', function (link) {
				link.classList.toggle('is-current', link === a);
			}, nav);
		});
	});

	/* ------------------------------------------------------------------ */
	/* Gráfico de linha em SVG                                              */
	/* ------------------------------------------------------------------ */

	function svg(tag, attrs, parent) {
		var node = document.createElementNS(SVG, tag);
		Object.keys(attrs || {}).forEach(function (k) {
			node.setAttribute(k, attrs[k]);
		});
		if (parent) {
			parent.appendChild(node);
		}
		return node;
	}

	function shortDate(iso) {
		var p = String(iso).split('-');
		return p.length === 3 ? p[2] + '/' + p[1] : String(iso);
	}

	function fullDate(iso) {
		var p = String(iso).split('-');
		return p.length === 3 ? p[2] + '/' + p[1] + '/' + p[0] : String(iso);
	}

	function niceStep(range, ticks) {
		var raw = range / Math.max(1, ticks);
		var pow = Math.pow(10, Math.floor(Math.log10(raw || 1)));
		var n = raw / pow;
		var nice = n <= 1 ? 1 : n <= 2 ? 2 : n <= 5 ? 5 : 10;
		return Math.max(1, nice * pow);
	}

	function finite(v) {
		return typeof v === 'number' && isFinite(v);
	}

	/**
	 * Gráfico de linha com uma ou mais séries (lines: [{label, data}]).
	 */
	function drawChart(canvas, labels, lines, label) {
		canvas.textContent = '';
		var all = [];
		lines.forEach(function (line) {
			(line.data || []).forEach(function (v) {
				if (finite(v)) {
					all.push(v);
				}
			});
		});
		if (!all.length) {
			var empty = document.createElement('div');
			empty.className = 'wpig-chart__empty';
			empty.textContent = t('noData', 'Ainda não há dados suficientes para o gráfico.');
			canvas.appendChild(empty);
			return;
		}

		var width = Math.max(320, canvas.clientWidth || 600);
		var height = 260;
		var pad = { l: 56, r: 16, t: 14, b: 30 };
		var w = width - pad.l - pad.r;
		var h = height - pad.t - pad.b;

		var min = Math.min.apply(null, all);
		var max = Math.max.apply(null, all);
		if (min === max) {
			min = Math.max(0, min - Math.max(1, Math.round(min * 0.05)));
			max = max + Math.max(1, Math.round(max * 0.05));
		}
		var step = niceStep(max - min, 4);
		var lo = Math.floor(min / step) * step;
		var hi = Math.ceil(max / step) * step;
		if (hi === lo) {
			hi = lo + step;
		}

		var n = Math.max(1, labels.length - 1);
		function x(i) {
			return pad.l + (labels.length < 2 ? w / 2 : (i / n) * w);
		}
		function y(v) {
			return pad.t + h - ((v - lo) / (hi - lo)) * h;
		}

		var summary = lines.map(function (line) {
			var pts = (line.data || []).map(function (v, i) { return { i: i, v: v }; }).filter(function (p) { return finite(p.v); });
			if (!pts.length) {
				return line.label + ': —';
			}
			return line.label + ': ' + fullDate(labels[pts[0].i]) + ' ' + num(pts[0].v) + ' → ' + fullDate(labels[pts[pts.length - 1].i]) + ' ' + num(pts[pts.length - 1].v);
		}).join('; ');

		var root = svg('svg', {
			viewBox: '0 0 ' + width + ' ' + height,
			width: width,
			height: height,
			role: 'img',
			'aria-label': (label ? label + '. ' : '') + summary
		});

		for (var g = lo; g <= hi + step / 2; g += step) {
			svg('line', { class: 'tia-grid', x1: pad.l, x2: pad.l + w, y1: y(g), y2: y(g) }, root);
			var ty = svg('text', { class: 'tia-axis', x: pad.l - 8, y: y(g) + 4, 'text-anchor': 'end' }, root);
			ty.textContent = num(g);
		}

		var every = Math.max(1, Math.ceil(labels.length / 7));
		labels.forEach(function (d, i) {
			if (i % every === 0 || i === labels.length - 1) {
				if (i !== labels.length - 1 && labels.length - 1 - i < every / 2) {
					return;
				}
				var tx = svg('text', { class: 'tia-axis', x: x(i), y: height - 8, 'text-anchor': 'middle' }, root);
				tx.textContent = shortDate(d);
			}
		});

		var showDots = labels.length <= 45;
		var dots = [];
		lines.forEach(function (line, li) {
			var values = line.data || [];
			// Segmentos contínuos (dias sem dado interrompem a linha).
			var segments = [];
			var current = [];
			values.forEach(function (v, i) {
				if (finite(v)) {
					current.push({ i: i, v: v });
				} else if (current.length) {
					segments.push(current);
					current = [];
				}
			});
			if (current.length) {
				segments.push(current);
			}
			segments.forEach(function (seg) {
				var d = seg.map(function (p, k) {
					return (k ? 'L' : 'M') + x(p.i).toFixed(1) + ' ' + y(p.v).toFixed(1);
				}).join(' ');
				if (seg.length > 1 && lines.length === 1) {
					svg('path', { class: 'tia-area', d: d + ' L' + x(seg[seg.length - 1].i).toFixed(1) + ' ' + (pad.t + h) + ' L' + x(seg[0].i).toFixed(1) + ' ' + (pad.t + h) + ' Z' }, root);
				}
				svg('path', { class: 'tia-line tia-line--' + li, d: d }, root);
			});
			dots[li] = [];
			values.forEach(function (v, i) {
				if (finite(v)) {
					dots[li][i] = svg('circle', { class: 'tia-dot tia-dot--' + li, cx: x(i), cy: y(v), r: showDots ? 3.5 : 0.01 }, root);
				}
			});
		});

		var tip = document.createElement('div');
		tip.className = 'wpig-chart__tip';
		tip.hidden = true;
		var colW = labels.length < 2 ? w : w / n;
		labels.forEach(function (d, i) {
			var parts = [];
			var topV = null;
			lines.forEach(function (line) {
				var v = (line.data || [])[i];
				if (finite(v)) {
					parts.push((lines.length > 1 ? line.label + ': ' : '') + num(v));
					topV = topV === null ? v : Math.max(topV, v);
				}
			});
			if (!parts.length) {
				return;
			}
			var hover = svg('rect', { class: 'tia-hover', x: x(i) - colW / 2, y: pad.t, width: colW, height: h }, root);
			var title = svg('title', {}, hover);
			title.textContent = fullDate(d) + ' · ' + parts.join(' · ');
			hover.addEventListener('mouseenter', function () {
				dots.forEach(function (set) {
					if (set[i]) {
						set[i].classList.add('is-active');
						set[i].setAttribute('r', 4.5);
					}
				});
				tip.textContent = fullDate(d) + ' · ' + parts.join(' · ');
				var scale = canvas.clientWidth / width;
				tip.style.left = (x(i) * scale) + 'px';
				tip.style.top = (y(topV) * scale) + 'px';
				tip.hidden = false;
			});
			hover.addEventListener('mouseleave', function () {
				dots.forEach(function (set) {
					if (set[i]) {
						set[i].classList.remove('is-active');
						set[i].setAttribute('r', showDots ? 3.5 : 0.01);
					}
				});
				tip.hidden = true;
			});
		});

		canvas.appendChild(root);
		canvas.appendChild(tip);
	}

	each('[data-wpig-chart]', function (chart) {
		var cfg;
		try {
			cfg = JSON.parse(chart.getAttribute('data-wpig-chart') || '{}');
		} catch (err) {
			cfg = {};
		}
		var labels = cfg.labels || [];
		var series = cfg.series || {};
		var keys = Object.keys(series);
		var canvas = chart.querySelector('[data-wpig-chart-canvas]');
		var help = chart.querySelector('[data-wpig-chart-help]');
		var legend = chart.querySelector('[data-wpig-chart-legend]');
		var card = chart.closest('.wpig-card') || document;
		var active = keys[0];
		if (!canvas || !active) {
			return;
		}

		function render() {
			var s = series[active];
			var lines = s.lines || [{ label: s.label || '', data: s.data || [] }];
			if (help) {
				help.textContent = s.help || '';
			}
			if (legend) {
				legend.textContent = '';
				legend.hidden = lines.length < 2;
				lines.forEach(function (line, li) {
					var item = document.createElement('span');
					item.className = 'wpig-chart__key wpig-chart__key--' + li;
					item.textContent = line.label;
					legend.appendChild(item);
				});
			}
			drawChart(canvas, labels, lines, s.label || '');
		}

		each('[data-series]', function (btn) {
			btn.addEventListener('click', function () {
				active = btn.getAttribute('data-series');
				each('[data-series]', function (b) {
					var on = b === btn;
					b.classList.toggle('is-current', on);
					b.setAttribute('aria-pressed', on ? 'true' : 'false');
				}, card);
				render();
			});
		}, card);

		var timer = 0;
		window.addEventListener('resize', function () {
			window.clearTimeout(timer);
			timer = window.setTimeout(render, 150);
		});
		render();
	});

	/* ------------------------------------------------------------------ */
	/* Gráfico de barras agrupadas (atual × anterior) em SVG                */
	/* ------------------------------------------------------------------ */

	function drawBars(canvas, cfg) {
		var labels = cfg.labels || [];
		var cur = cfg.current || [];
		var prev = cfg.previous || [];
		var values = cur.concat(prev).filter(finite);
		if (!values.length) {
			return;
		}
		canvas.textContent = '';
		var hasPrev = prev.some(finite);
		var width = Math.max(260, canvas.clientWidth || 320);
		var height = 240;
		var pad = { l: 40, r: 8, t: 22, b: 28 };
		var w = width - pad.l - pad.r;
		var h = height - pad.t - pad.b;
		var max = Math.max.apply(null, values.concat([1]));
		var step = niceStep(max, 4);
		var hi = Math.ceil(max / step) * step;
		function y(v) {
			return pad.t + h - (v / hi) * h;
		}

		var root = svg('svg', { viewBox: '0 0 ' + width + ' ' + height, width: width, height: height, 'aria-hidden': 'true', focusable: 'false' });
		for (var g = 0; g <= hi + step / 2; g += step) {
			svg('line', { class: 'tia-grid', x1: pad.l, x2: pad.l + w, y1: y(g), y2: y(g) }, root);
			var ty = svg('text', { class: 'tia-axis', x: pad.l - 6, y: y(g) + 4, 'text-anchor': 'end' }, root);
			ty.textContent = num(g);
		}
		var group = w / Math.max(1, labels.length);
		var bw = Math.min(34, (group - 14) / (hasPrev ? 2 : 1));
		labels.forEach(function (label, i) {
			var cx = pad.l + group * i + group / 2;
			var bars = hasPrev ? [[prev[i], 'tia-bar tia-bar--prev', cx - bw - 1], [cur[i], 'tia-bar', cx + 1]] : [[cur[i], 'tia-bar', cx - bw / 2]];
			bars.forEach(function (b) {
				if (!finite(b[0])) {
					return;
				}
				var top = y(b[0]);
				var rect = svg('rect', { class: b[1], x: b[2], y: top, width: bw, height: Math.max(0, pad.t + h - top), rx: 3 }, root);
				var title = svg('title', {}, rect);
				title.textContent = label + ': ' + num(b[0]);
				if (b[1] === 'tia-bar') {
					var tv = svg('text', { class: 'tia-value', x: b[2] + bw / 2, y: top - 5, 'text-anchor': 'middle' }, root);
					tv.textContent = num(b[0]);
				}
			});
			var tx = svg('text', { class: 'tia-axis', x: cx, y: height - 8, 'text-anchor': 'middle' }, root);
			tx.textContent = label;
		});
		canvas.appendChild(root);
		if (hasPrev) {
			var legend = document.createElement('div');
			legend.className = 'wpig-chart__legend';
			[[cfg.curLabel, 0], [cfg.prevLabel, 'prev']].forEach(function (k) {
				var item = document.createElement('span');
				item.className = 'wpig-chart__key wpig-chart__key--' + k[1];
				item.textContent = k[0] || '';
				legend.appendChild(item);
			});
			canvas.appendChild(legend);
		}
	}

	each('[data-wpig-bars]', function (chart) {
		var cfg;
		try {
			cfg = JSON.parse(chart.getAttribute('data-wpig-bars') || '{}');
		} catch (err) {
			cfg = {};
		}
		var canvas = chart.querySelector('[data-wpig-bars-canvas]');
		if (!canvas) {
			return;
		}
		var timer = 0;
		drawBars(canvas, cfg);
		window.addEventListener('resize', function () {
			window.clearTimeout(timer);
			timer = window.setTimeout(function () {
				drawBars(canvas, cfg);
			}, 150);
		});
	});

	/* ------------------------------------------------------------------ */
	/* Tabelas ordenáveis                                                   */
	/* ------------------------------------------------------------------ */

	each('[data-wpig-sortable]', function (table) {
		var tbody = table.tBodies[0];
		if (!tbody) {
			return;
		}
		var headers = table.querySelectorAll('thead th');
		each('.wpig-sort', function (btn) {
			btn.addEventListener('click', function () {
				var col = parseInt(btn.getAttribute('data-sort-col'), 10);
				var type = btn.getAttribute('data-sort-type');
				var th = btn.closest('th');
				var dir = th.getAttribute('aria-sort') === 'descending' ? 'ascending' : 'descending';
				if (!th.hasAttribute('aria-sort') && type === 'text') {
					dir = 'ascending';
				}
				Array.prototype.forEach.call(headers, function (h) {
					h.removeAttribute('aria-sort');
				});
				th.setAttribute('aria-sort', dir);
				var rows = Array.prototype.slice.call(tbody.rows);
				rows.sort(function (a, b) {
					var va = a.cells[col] ? a.cells[col].getAttribute('data-value') || '' : '';
					var vb = b.cells[col] ? b.cells[col].getAttribute('data-value') || '' : '';
					var r;
					if (type === 'num') {
						r = (parseFloat(va) || 0) - (parseFloat(vb) || 0);
					} else {
						r = va.localeCompare(vb, 'pt-BR', { sensitivity: 'base' });
					}
					return dir === 'ascending' ? r : -r;
				});
				rows.forEach(function (row) {
					tbody.appendChild(row);
				});
			});
		}, table);
	});

	/* ------------------------------------------------------------------ */
	/* Moderação: buscar e ocultar comentários                              */
	/* ------------------------------------------------------------------ */

	each('[data-wpig-comment-search]', function (box) {
		var input = box.querySelector('[data-wpig-csearch-input]');
		var status = box.querySelector('[data-wpig-csearch-status]');
		var results = box.querySelector('[data-wpig-csearch-results]');
		var hiddenList = box.querySelector('[data-wpig-hidden-list]');
		var hiddenCount = box.querySelector('[data-wpig-hidden-comments-count]');
		var hiddenEmpty = box.querySelector('[data-wpig-hidden-empty]');
		var timer = null;
		var seq = 0;

		function post(params) {
			var body = new FormData();
			body.append('nonce', box.getAttribute('data-nonce'));
			body.append('account', box.getAttribute('data-account'));
			Object.keys(params).forEach(function (k) {
				body.append(k, params[k]);
			});
			return fetch(box.getAttribute('data-ajax'), { method: 'POST', credentials: 'same-origin', body: body })
				.then(function (r) {
					return r.json();
				})
				.then(function (json) {
					if (!json || !json.success) {
						throw new Error(json && json.data && json.data.message ? json.data.message : '');
					}
					return json.data;
				});
		}

		function say(msg) {
			status.textContent = msg;
		}

		function row(item) {
			var li = document.createElement('li');
			li.className = 'wpig-citem' + (item.hidden ? ' is-hidden' : '');
			li.setAttribute('data-cid', item.id);
			var thumb;
			if (item.thumb) {
				thumb = document.createElement('img');
				thumb.src = item.thumb;
				thumb.alt = '';
				thumb.loading = 'lazy';
				thumb.width = 48;
				thumb.height = 48;
			} else {
				thumb = document.createElement('span');
				thumb.setAttribute('aria-hidden', 'true');
			}
			thumb.className = 'wpig-citem__thumb';
			li.appendChild(thumb);

			var body = document.createElement('div');
			body.className = 'wpig-citem__body';
			var p = document.createElement('p');
			p.className = 'wpig-citem__text';
			if (item.username) {
				var who = document.createElement('strong');
				who.textContent = '@' + item.username;
				p.appendChild(who);
				p.appendChild(document.createTextNode(' '));
			}
			var text = document.createElement('span');
			text.innerHTML = item.html; // Já escapado no servidor (só <mark>).
			p.appendChild(text);
			body.appendChild(p);
			if (item.date) {
				var meta = document.createElement('p');
				meta.className = 'wpig-citem__meta';
				meta.textContent = item.date;
				body.appendChild(meta);
			}
			li.appendChild(body);

			var btn = document.createElement('button');
			btn.type = 'button';
			btn.className = 'wpig-btn wpig-btn--sm';
			btn.setAttribute('data-wpig-ctoggle', '');
			li.appendChild(btn);
			setState(li, !!item.hidden);
			return li;
		}

		function setState(li, hidden) {
			li.classList.toggle('is-hidden', hidden);
			var btn = li.querySelector('[data-wpig-ctoggle]');
			btn.setAttribute('data-hide', hidden ? '0' : '1');
			btn.textContent = hidden ? t('cShow', 'Mostrar') : t('cHide', 'Ocultar');
		}

		function search() {
			var q = input.value.trim();
			var mine = ++seq;
			if (q.length < 2) {
				results.textContent = '';
				say(q.length ? t('cMin', 'Digite ao menos 2 caracteres para buscar.') : '');
				return;
			}
			say(t('cSearching', 'Buscando…'));
			post({ action: 'wpig_comment_search', q: q }).then(function (data) {
				if (mine !== seq) {
					return;
				}
				results.textContent = '';
				data.items.forEach(function (item) {
					results.appendChild(row(item));
				});
				if (!data.total) {
					say(t('cNone', 'Nenhum comentário encontrado.'));
				} else if (data.more) {
					say(t('cMore', 'Mostrando os 50 primeiros de %d. Refine a busca.').replace('%d', num(data.total)));
				} else {
					say(t('cFound', '%d comentário(s) encontrado(s).').replace('%d', num(data.total)));
				}
			}).catch(function (err) {
				if (mine === seq) {
					say(err.message || t('cError', 'Não foi possível concluir. Tente novamente.'));
				}
			});
		}

		input.addEventListener('input', function () {
			clearTimeout(timer);
			timer = setTimeout(search, 300);
		});
		input.addEventListener('keydown', function (e) {
			if (e.key === 'Enter') {
				e.preventDefault();
				clearTimeout(timer);
				search();
			}
		});

		box.addEventListener('click', function (e) {
			var btn = e.target.closest ? e.target.closest('[data-wpig-ctoggle]') : null;
			if (!btn || btn.disabled) {
				return;
			}
			var li = btn.closest('[data-cid]');
			var cid = li.getAttribute('data-cid');
			var hide = btn.getAttribute('data-hide') === '1';
			btn.disabled = true;
			post({ action: 'wpig_comment_toggle', comment: cid, hide: hide ? '1' : '0' }).then(function (data) {
				each('[data-cid]', function (el) {
					if (el.getAttribute('data-cid') === cid && el.parentNode === results) {
						setState(el, data.hidden);
					}
				}, results);
				var existing = null;
				each('[data-cid]', function (el) {
					if (el.getAttribute('data-cid') === cid) {
						existing = el;
					}
				}, hiddenList);
				if (data.hidden && !existing && data.item) {
					hiddenList.insertBefore(row(data.item), hiddenList.firstChild);
				} else if (!data.hidden && existing) {
					existing.parentNode.removeChild(existing);
				}
				hiddenCount.textContent = num(data.hidden_count);
				hiddenEmpty.hidden = data.hidden_count > 0;
				say(data.message);
			}).catch(function (err) {
				say(err.message || t('cError', 'Não foi possível concluir. Tente novamente.'));
			}).then(function () {
				btn.disabled = false;
			});
		});
	});

	// Modo "Automático pelas visitas": uma chamada em segundo plano por carregamento, só com tarefa vencida.
	if (data.tick && data.ajaxUrl) {
		var tickBody = new URLSearchParams();
		tickBody.append('action', 'wpig_tick');
		var sent = false;
		try {
			sent = !!(navigator.sendBeacon && navigator.sendBeacon(data.ajaxUrl, tickBody));
		} catch (e) {
			sent = false;
		}
		if (!sent && window.fetch) {
			fetch(data.ajaxUrl, {
				method: 'POST',
				credentials: 'same-origin',
				keepalive: true,
				headers: { 'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8' },
				body: tickBody.toString()
			}).catch(function () {});
		}
	}
}());
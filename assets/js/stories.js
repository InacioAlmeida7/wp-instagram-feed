/*!
 * WP Instagram Feed — stories.js
 * Visualizador de stories em tela cheia (dialog acessível): barras de progresso,
 * 5 s por imagem / duração do vídeo, ←/→, toque à esquerda/direita, segurar ou
 * espaço para pausar, ESC para fechar. Sem dependências.
 */
(function () {
	'use strict';

	var IMAGE_MS = 5000;
	var HOLD_MS = 220;
	var SEEN_KEY = 'wpigStoriesSeen';
	var FOCUSABLE = 'a[href], button:not([disabled]), [tabindex]:not([tabindex="-1"])';
	var active = null;
	var muted = true;

	function toArray(list) {
		return Array.prototype.slice.call(list || []);
	}

	function parseJSON(text, fallback) {
		try {
			var v = JSON.parse(text);
			return v === null || v === undefined ? fallback : v;
		} catch (e) {
			return fallback;
		}
	}

	function sprintf(str) {
		var args = Array.prototype.slice.call(arguments, 1);
		var i = 0;
		return String(str).replace(/%(\d+\$)?s/g, function (m, pos) {
			var idx = pos ? parseInt(pos, 10) - 1 : i++;
			return args[idx] !== undefined ? String(args[idx]) : '';
		});
	}

	function now() {
		return Date.now ? Date.now() : new Date().getTime();
	}

	function seenList() {
		try {
			var list = parseJSON(window.localStorage.getItem(SEEN_KEY) || '[]', []);
			return Array.isArray(list) ? list : [];
		} catch (e) {
			return [];
		}
	}

	function markSeen(id) {
		var list = seenList();
		if (list.indexOf(id) !== -1) {
			return;
		}
		list.push(id);
		try {
			window.localStorage.setItem(SEEN_KEY, JSON.stringify(list.slice(-100)));
		} catch (e) {
			// Armazenamento indisponível.
		}
	}

	function isVisible(n) {
		return !!(n.offsetWidth || n.offsetHeight || n.getClientRects().length);
	}

	/** Estatística anônima (mesmo endpoint do feed.js): só tipo do evento e conta. */
	function track(config) {
		if (!config || !config.stats || !config.account || !config.ajaxUrl) {
			return;
		}
		var body = new URLSearchParams();
		body.append('action', 'wpig_track');
		body.append('account', String(config.account));
		body.append('event', 'story');
		body.append('media_id', '');
		try {
			if (navigator.sendBeacon && navigator.sendBeacon(config.ajaxUrl, body)) {
				return;
			}
		} catch (e) {
			// Continua com fetch.
		}
		if (window.fetch) {
			fetch(config.ajaxUrl, {
				method: 'POST',
				credentials: 'omit',
				keepalive: true,
				headers: { 'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8' },
				body: body.toString()
			}).catch(function () {});
		}
	}

	/* ------------------------------------------------------------------ */
	/* Visualizador                                                         */
	/* ------------------------------------------------------------------ */

	function Viewer(node, opener) {
		var self = this;
		var data = parseJSON(node.getAttribute('data-wpig-stories') || '{}', {});
		var feedRoot = opener.closest('.wpig-feed');

		this.node = node;
		this.opener = opener;
		this.i18n = data.i18n || {};
		this.allItems = Array.isArray(data.items) ? data.items : [];
		this.items = [];
		this.config = feedRoot ? parseJSON(feedRoot.getAttribute('data-wpig-config') || '{}', {}) : {};
		this.index = 0;
		this.paused = false;
		this.held = false;
		this.hiddenPause = false;
		this.ended = false;
		this.elapsed = 0;
		this.duration = IMAGE_MS;
		this.media = null;
		this.ready = false;
		this.raf = 0;
		this.last = 0;
		this.tracked = false;
		this.holdTimer = 0;
		this.down = null;

		if (node.parentNode !== document.body) {
			document.body.appendChild(node);
		}

		function q(attr) {
			return node.querySelector('[' + attr + ']');
		}

		this.els = {
			frame: q('data-wpig-st-frame'),
			stage: q('data-wpig-st-stage'),
			bars: q('data-wpig-st-bars'),
			time: q('data-wpig-st-time'),
			notice: q('data-wpig-st-notice'),
			link: q('data-wpig-st-link'),
			status: q('data-wpig-st-status'),
			pause: q('data-wpig-st-pause'),
			pauseLabel: q('data-wpig-st-pause-label'),
			sound: q('data-wpig-st-sound'),
			soundLabel: q('data-wpig-st-sound-label'),
			prev: q('data-wpig-st-prev'),
			next: q('data-wpig-st-next')
		};

		node.addEventListener('click', function (e) {
			var t = e.target;
			if (!t || !t.closest) {
				return;
			}
			if (t.closest('[data-wpig-st-close]')) {
				self.close();
			} else if (t.closest('[data-wpig-st-prev]')) {
				self.prev();
			} else if (t.closest('[data-wpig-st-next]')) {
				self.next();
			} else if (t.closest('[data-wpig-st-pause]')) {
				self.togglePause();
			} else if (t.closest('[data-wpig-st-sound]')) {
				self.toggleSound();
			} else if (t.closest('[data-wpig-st-link]')) {
				self.setPaused(true);
			}
		});

		var stage = this.els.stage;
		stage.addEventListener('pointerdown', function (e) {
			if (e.button > 0) {
				return;
			}
			self.down = { x: e.clientX, y: e.clientY, t: now() };
			window.clearTimeout(self.holdTimer);
			self.holdTimer = window.setTimeout(function () {
				self.held = true;
				self.applyPlayback();
			}, HOLD_MS);
		});
		stage.addEventListener('pointerup', function (e) {
			window.clearTimeout(self.holdTimer);
			var down = self.down;
			self.down = null;
			if (self.held) {
				self.held = false;
				self.applyPlayback();
				return;
			}
			if (!down || Math.abs(e.clientX - down.x) > 30 || Math.abs(e.clientY - down.y) > 30) {
				return;
			}
			var rect = self.els.frame.getBoundingClientRect();
			if (e.clientX < rect.left + rect.width * 0.33) {
				self.prev();
			} else {
				self.next();
			}
		});
		function release() {
			window.clearTimeout(self.holdTimer);
			self.down = null;
			if (self.held) {
				self.held = false;
				self.applyPlayback();
			}
		}
		stage.addEventListener('pointercancel', release);
		stage.addEventListener('pointerleave', release);
		stage.addEventListener('contextmenu', function (e) {
			e.preventDefault();
		});

		document.addEventListener('visibilitychange', function () {
			if (active === self) {
				self.hiddenPause = document.hidden;
				self.applyPlayback();
			}
		});

		this.refreshOpener();
	}

	Viewer.prototype.t = function (key, fallback) {
		return Object.prototype.hasOwnProperty.call(this.i18n, key) ? this.i18n[key] : fallback;
	};

	/** Remove os stories expirados (página servida por cache) e atualiza o anel. */
	Viewer.prototype.refreshItems = function () {
		var limit = now() / 1000;
		this.items = this.allItems.filter(function (it) {
			return it && it.src && (!it.expires || it.expires > limit);
		});
		return this.items.length;
	};

	Viewer.prototype.refreshOpener = function () {
		var opener = this.opener;
		if (!opener) {
			this.refreshItems();
			return;
		}
		if (!this.refreshItems()) {
			// Nenhum story válido: volta ao cabeçalho normal.
			var span = document.createElement('span');
			span.className = 'wpig-header__avatar';
			span.setAttribute('aria-hidden', 'true');
			toArray(opener.childNodes).forEach(function (child) {
				if (!(child.classList && child.classList.contains('wpig-sr'))) {
					span.appendChild(child);
				}
			});
			if (opener.parentNode) {
				opener.parentNode.replaceChild(span, opener);
			}
			this.opener = null;
			return;
		}
		var seen = seenList();
		var all = this.items.every(function (it) {
			return seen.indexOf(String(it.id)) !== -1;
		});
		opener.classList.toggle('is-seen', all);
	};

	Viewer.prototype.open = function () {
		if (!this.refreshItems()) {
			this.refreshOpener();
			return;
		}
		if (active && active !== this) {
			active.close(true);
		}
		active = this;
		this.ended = false;
		this.paused = false;
		this.held = false;
		this.hiddenPause = false;
		this.buildBars();

		var seen = seenList();
		var start = 0;
		for (var i = 0; i < this.items.length; i++) {
			if (seen.indexOf(String(this.items[i].id)) === -1) {
				start = i;
				break;
			}
		}

		this.node.hidden = false;
		document.documentElement.classList.add('wpig-lock');
		this.updatePauseButton();
		this.updateSoundButton();
		this.show(start);

		// Reflow + classe direto (sem depender de requestAnimationFrame, que não roda em abas em segundo plano).
		void this.node.offsetWidth;
		this.node.classList.add('is-open');
		if (this.els.frame) {
			this.els.frame.focus();
		}

		if (!this.tracked) {
			this.tracked = true;
			track(this.config);
		}
	};

	Viewer.prototype.close = function (silent) {
		if (this.node.hidden) {
			return;
		}
		this.stopLoop();
		this.clearMedia();
		this.node.classList.remove('is-open');
		this.node.hidden = true;
		if (active === this) {
			active = null;
		}
		document.documentElement.classList.remove('wpig-lock');
		if (this.opener) {
			this.refreshOpener();
		}
		if (!silent && this.opener && document.contains(this.opener)) {
			this.opener.focus();
		}
	};

	Viewer.prototype.buildBars = function () {
		var bars = this.els.bars;
		bars.textContent = '';
		this.fills = this.items.map(function () {
			var bar = document.createElement('span');
			bar.className = 'wpig-stories__bar';
			var fill = document.createElement('span');
			fill.className = 'wpig-stories__fill';
			bar.appendChild(fill);
			bars.appendChild(bar);
			return fill;
		});
	};

	Viewer.prototype.setFill = function (idx, value) {
		var fill = this.fills && this.fills[idx];
		if (fill) {
			fill.style.transform = 'scaleX(' + Math.max(0, Math.min(1, value)).toFixed(4) + ')';
		}
	};

	Viewer.prototype.relTime = function (ts) {
		var diff = Math.max(0, Math.floor(now() / 1000) - (parseInt(ts, 10) || 0));
		if (diff < 60) {
			return this.t('now', 'agora');
		}
		if (diff < 3600) {
			return sprintf(this.t('minutes', 'há %s min'), Math.floor(diff / 60));
		}
		return sprintf(this.t('hours', 'há %s h'), Math.floor(diff / 3600));
	};

	Viewer.prototype.clearMedia = function () {
		if (this.media && this.media.tagName === 'VIDEO') {
			try {
				this.media.pause();
				this.media.removeAttribute('src');
				this.media.load();
			} catch (e) {
				// Ignora.
			}
		}
		this.media = null;
		this.els.stage.textContent = '';
	};

	Viewer.prototype.show = function (idx) {
		var self = this;
		var item = this.items[idx];
		if (!item) {
			return;
		}
		this.stopLoop();
		this.clearMedia();
		this.index = idx;
		this.ended = false;
		this.elapsed = 0;
		this.duration = IMAGE_MS;
		this.ready = false;

		for (var i = 0; i < this.items.length; i++) {
			this.setFill(i, i < idx ? 1 : 0);
		}

		if (this.els.time) {
			this.els.time.textContent = this.relTime(item.ts);
			this.els.time.setAttribute('datetime', new Date((parseInt(item.ts, 10) || 0) * 1000).toISOString());
		}
		if (this.els.link && item.permalink) {
			this.els.link.href = item.permalink;
		}
		if (this.els.notice) {
			this.els.notice.hidden = !item.noMedia;
			this.els.notice.textContent = item.noMedia ? this.t('noMedia', '') : '';
		}
		this.els.prev.disabled = false;
		this.els.next.disabled = idx >= this.items.length - 1;

		var isVideo = item.type === 'VIDEO';
		this.els.sound.hidden = !isVideo;
		this.announce(sprintf(this.t('storyOf', 'Story %1$s de %2$s'), idx + 1, this.items.length) + '. ' + (isVideo ? this.t('video', '') : this.t('image', '')));

		if (isVideo) {
			var video = document.createElement('video');
			video.className = 'wpig-stories__media';
			video.muted = muted;
			video.defaultMuted = muted;
			video.playsInline = true;
			video.setAttribute('playsinline', '');
			video.setAttribute('webkit-playsinline', '');
			video.setAttribute('preload', 'auto');
			if (item.poster) {
				video.poster = item.poster;
			}
			video.setAttribute('aria-label', item.alt || this.t('video', ''));
			video.addEventListener('loadedmetadata', function () {
				if (isFinite(video.duration) && video.duration > 0) {
					self.duration = video.duration * 1000;
				}
				self.ready = true;
			});
			video.addEventListener('ended', function () {
				self.next(true);
			});
			video.addEventListener('error', function () {
				if (self.media === video) {
					self.fallbackImage(item);
				}
			});
			video.src = item.src;
			this.media = video;
			this.els.stage.appendChild(video);
		} else {
			this.appendImage(item.src, item.alt || this.t('image', ''));
		}

		markSeen(String(item.id));
		this.applyPlayback();
		this.startLoop();
	};

	Viewer.prototype.appendImage = function (src, alt) {
		var self = this;
		var img = document.createElement('img');
		img.className = 'wpig-stories__media';
		img.alt = alt;
		img.decoding = 'async';
		img.addEventListener('load', function () {
			self.ready = true;
		});
		img.addEventListener('error', function () {
			self.ready = true;
		});
		img.src = src;
		if (img.complete) {
			this.ready = true;
		}
		this.media = img;
		this.els.stage.appendChild(img);
	};

	/** Vídeo que não carregou: mostra a capa por 5 s. */
	Viewer.prototype.fallbackImage = function (item) {
		this.media = null;
		this.els.stage.textContent = '';
		this.els.sound.hidden = true;
		this.duration = IMAGE_MS;
		this.elapsed = 0;
		if (item.poster) {
			this.appendImage(item.poster, item.alt || this.t('image', ''));
		} else {
			this.ready = true;
		}
	};

	Viewer.prototype.running = function () {
		return !this.paused && !this.held && !this.hiddenPause && !this.ended;
	};

	Viewer.prototype.applyPlayback = function () {
		var run = this.running();
		this.node.classList.toggle('is-paused', !run);
		if (this.media && this.media.tagName === 'VIDEO') {
			if (run) {
				var p = this.media.play();
				if (p && p.catch) {
					p.catch(function () {});
				}
			} else {
				this.media.pause();
			}
		}
		this.last = now();
	};

	Viewer.prototype.startLoop = function () {
		var self = this;
		this.last = now();
		function frame() {
			self.raf = window.requestAnimationFrame(frame);
			self.tick();
		}
		this.raf = window.requestAnimationFrame(frame);
	};

	Viewer.prototype.stopLoop = function () {
		if (this.raf) {
			window.cancelAnimationFrame(this.raf);
			this.raf = 0;
		}
	};

	Viewer.prototype.tick = function () {
		var t = now();
		var dt = Math.min(100, t - this.last);
		this.last = t;
		if (!this.running()) {
			return;
		}
		var media = this.media;
		if (media && media.tagName === 'VIDEO') {
			if (media.duration && isFinite(media.duration)) {
				this.setFill(this.index, media.currentTime / media.duration);
			} else if (!media.paused) {
				// Duração desconhecida (stream sem metadados): progresso estimado até o "ended".
				this.elapsed += dt;
				this.setFill(this.index, Math.min(0.95, this.elapsed / 15000));
			}
			return;
		}
		if (!this.ready) {
			return;
		}
		this.elapsed += dt;
		this.setFill(this.index, this.elapsed / this.duration);
		if (this.elapsed >= this.duration) {
			this.next(true);
		}
	};

	Viewer.prototype.next = function (auto) {
		if (this.index < this.items.length - 1) {
			this.show(this.index + 1);
			return;
		}
		if (auto || !this.ended) {
			this.finish();
		}
	};

	/** Fim: para no último story (não fecha nem recomeça sozinho). */
	Viewer.prototype.finish = function () {
		this.setFill(this.index, 1);
		this.ended = true;
		this.paused = true;
		this.applyPlayback();
		this.updatePauseButton();
		this.announce(this.t('end', 'Fim dos stories.'));
	};

	Viewer.prototype.prev = function () {
		if (this.index > 0) {
			this.show(this.index - 1);
			return;
		}
		this.paused = false;
		this.updatePauseButton();
		this.show(0);
	};

	Viewer.prototype.setPaused = function (value) {
		this.paused = !!value;
		this.applyPlayback();
		this.updatePauseButton();
	};

	Viewer.prototype.togglePause = function () {
		if (this.ended) {
			this.paused = false;
			this.updatePauseButton();
			this.show(0);
			return;
		}
		this.setPaused(!this.paused);
		this.announce(this.paused ? this.t('paused', 'Pausado') : '');
	};

	Viewer.prototype.updatePauseButton = function () {
		var btn = this.els.pause;
		if (!btn) {
			return;
		}
		btn.setAttribute('aria-pressed', this.paused ? 'true' : 'false');
		if (this.els.pauseLabel) {
			this.els.pauseLabel.textContent = this.paused ? this.t('play', 'Continuar') : this.t('pause', 'Pausar');
		}
	};

	Viewer.prototype.toggleSound = function () {
		muted = !muted;
		if (this.media && this.media.tagName === 'VIDEO') {
			this.media.muted = muted;
		}
		this.updateSoundButton();
	};

	Viewer.prototype.updateSoundButton = function () {
		var btn = this.els.sound;
		if (!btn) {
			return;
		}
		btn.setAttribute('aria-pressed', muted ? 'false' : 'true');
		if (this.els.soundLabel) {
			this.els.soundLabel.textContent = muted ? this.t('soundOn', 'Ativar som') : this.t('soundOff', 'Desativar som');
		}
	};

	Viewer.prototype.announce = function (msg) {
		var live = this.els.status;
		if (!live) {
			return;
		}
		live.textContent = '';
		window.setTimeout(function () {
			live.textContent = msg;
		}, 50);
	};

	Viewer.prototype.onKey = function (e) {
		var key = e.key;
		if (key === 'Escape' || key === 'Esc') {
			e.preventDefault();
			this.close();
			return;
		}
		if (e.altKey || e.ctrlKey || e.metaKey) {
			return;
		}
		if (key === 'ArrowLeft' || key === 'Left') {
			e.preventDefault();
			this.prev();
			return;
		}
		if (key === 'ArrowRight' || key === 'Right') {
			e.preventDefault();
			this.next();
			return;
		}
		if (key === ' ' || key === 'Spacebar') {
			var target = e.target;
			if (target && target.closest && target.closest('button, a')) {
				return;
			}
			e.preventDefault();
			this.togglePause();
			return;
		}
		if (key === 'Tab') {
			var items = toArray(this.node.querySelectorAll(FOCUSABLE)).filter(function (n) {
				return !n.hidden && !n.closest('[hidden]') && isVisible(n);
			});
			if (!items.length) {
				e.preventDefault();
				return;
			}
			var first = items[0];
			var last = items[items.length - 1];
			var current = document.activeElement;
			if (e.shiftKey && (current === first || !this.node.contains(current) || current === this.els.frame)) {
				e.preventDefault();
				last.focus();
			} else if (!e.shiftKey && (current === last || !this.node.contains(current))) {
				e.preventDefault();
				first.focus();
			}
		}
	};

	document.addEventListener('keydown', function (e) {
		if (active) {
			active.onKey(e);
		}
	});

	document.addEventListener('focusin', function (e) {
		if (active && !active.node.contains(e.target) && active.els.frame) {
			active.els.frame.focus();
		}
	});

	/* ------------------------------------------------------------------ */
	/* Inicialização                                                        */
	/* ------------------------------------------------------------------ */

	function initAll(scope) {
		toArray((scope || document).querySelectorAll('[data-wpig-stories-open]')).forEach(function (opener) {
			if (opener._wpigStories) {
				return;
			}
			var node = document.getElementById(opener.getAttribute('aria-controls') || '');
			if (!node || !node.hasAttribute('data-wpig-stories')) {
				return;
			}
			var viewer = node._wpigViewer || new Viewer(node, opener);
			node._wpigViewer = viewer;
			opener._wpigStories = viewer;
			opener.addEventListener('click', function (e) {
				e.preventDefault();
				viewer.open();
			});
		});
	}

	window.wpigStoriesInit = initAll;

	if (document.readyState === 'loading') {
		document.addEventListener('DOMContentLoaded', function () {
			initAll();
		});
	} else {
		initAll();
	}
}());

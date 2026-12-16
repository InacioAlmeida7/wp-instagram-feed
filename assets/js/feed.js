/*!
 * WP Instagram Feed — feed.js
 * Lightbox acessível, "ver mais", "Carregar mais", carrossel e estatísticas anônimas.
 * Vanilla ES2017, sem dependências. Conteúdo do Instagram é inserido
 * apenas via textContent/createTextNode (nunca innerHTML).
 */
(function () {
	'use strict';

	var activeLightbox = null;
	var reduceMotion = !!(window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches);
	var numberFormat = (window.Intl && Intl.NumberFormat) ? new Intl.NumberFormat('pt-BR') : null;

	var FOCUSABLE = 'a[href], button:not([disabled]), [tabindex]:not([tabindex="-1"])';
	var TOKEN_RE = /(https?:\/\/[^\s<>"']+)|(#[^\s#@.,;:!?()[\]{}"'<>]+)|(@[A-Za-z0-9._]+)/g;

	// Lidos sob demanda: com Autoptimize/defer o script localizado pode ser avaliado depois deste arquivo.
	function settings() {
		return window.wpigFeed || {};
	}

	function t(key, fallback) {
		var i18n = settings().i18n || {};
		return Object.prototype.hasOwnProperty.call(i18n, key) ? i18n[key] : fallback;
	}

	function sprintf(str) {
		var args = Array.prototype.slice.call(arguments, 1);
		var i = 0;
		return String(str).replace(/%(\d+\$)?s/g, function (m, pos) {
			var idx = pos ? parseInt(pos, 10) - 1 : i++;
			return args[idx] !== undefined ? String(args[idx]) : '';
		});
	}

	function num(n) {
		return numberFormat ? numberFormat.format(n) : String(n);
	}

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

	function el(tag, className, text) {
		var node = document.createElement(tag);
		if (className) {
			node.className = className;
		}
		if (text !== undefined && text !== null) {
			node.textContent = String(text);
		}
		return node;
	}

	function isVisible(node) {
		return !!(node.offsetWidth || node.offsetHeight || node.getClientRects().length);
	}

	/**
	 * Escreve texto em `container` transformando URLs, #hashtags e @menções em links,
	 * sempre por createTextNode/textContent.
	 */
	function appendRichText(container, text) {
		container.textContent = '';
		text = String(text || '');
		var re = new RegExp(TOKEN_RE.source, 'g');
		var last = 0;
		var m;
		while ((m = re.exec(text)) !== null) {
			var token = m[0];
			var idx = m.index;
			var prev = idx > 0 ? text.charAt(idx - 1) : '';
			var trail = '';
			var href;
			if (/[A-Za-z0-9_&\/]/.test(prev)) {
				continue;
			}
			if (m[1]) {
				var tm = token.match(/[.,;:!?)\]}]+$/);
				if (tm) {
					trail = tm[0];
					token = token.slice(0, -trail.length);
				}
				href = token;
			} else if (m[2]) {
				href = 'https://www.instagram.com/explore/tags/' + encodeURIComponent(token.slice(1)) + '/';
			} else {
				var user = token.slice(1).replace(/\.+$/, '');
				if (!user) {
					continue;
				}
				trail = token.slice(1 + user.length);
				token = '@' + user;
				href = 'https://www.instagram.com/' + encodeURIComponent(user) + '/';
			}
			if (idx > last) {
				container.appendChild(document.createTextNode(text.slice(last, idx)));
			}
			var a = el('a', null, token);
			a.href = href;
			a.target = '_blank';
			a.rel = 'noopener noreferrer nofollow';
			container.appendChild(a);
			if (trail) {
				container.appendChild(document.createTextNode(trail));
			}
			last = idx + m[0].length;
		}
		if (last < text.length) {
			container.appendChild(document.createTextNode(text.slice(last)));
		}
	}

	function ajax(url, params) {
		url = url || settings().ajaxUrl;
		if (!url || !window.fetch) {
			return Promise.reject(new Error('unavailable'));
		}
		var body = new URLSearchParams();
		Object.keys(params).forEach(function (k) {
			body.append(k, params[k]);
		});
		return fetch(url, {
			method: 'POST',
			credentials: 'same-origin',
			headers: { 'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8' },
			body: body.toString()
		}).then(function (res) {
			return res.json().catch(function () {
				return null;
			}).then(function (json) {
				if (!res.ok || !json || !json.success) {
					throw new Error((json && json.data && json.data.message) || 'error');
				}
				return json.data;
			});
		});
	}

	/**
	 * Estatística anônima e agregada (sem cookies nem identificação): só o tipo do
	 * evento, a conta e, quando houver, a publicação. Falhas são ignoradas.
	 */
	function track(config, event, mediaId) {
		if (!config || !config.stats || !config.account) {
			return;
		}
		var url = config.ajaxUrl || settings().ajaxUrl;
		if (!url) {
			return;
		}
		var body = new URLSearchParams();
		body.append('action', 'wpig_track');
		body.append('account', String(config.account));
		body.append('event', event);
		body.append('media_id', mediaId ? String(mediaId) : '');
		try {
			if (navigator.sendBeacon && navigator.sendBeacon(url, body)) {
				return;
			}
		} catch (e) {
			// Continua com fetch.
		}
		if (window.fetch) {
			fetch(url, {
				method: 'POST',
				credentials: 'omit',
				keepalive: true,
				headers: { 'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8' },
				body: body.toString()
			}).catch(function () {});
		}
	}

	function cardData(card) {
		if (card._wpigData !== undefined) {
			return card._wpigData;
		}
		var script = card.querySelector('script.wpig-card__data');
		card._wpigData = script ? parseJSON(script.textContent, null) : null;
		return card._wpigData;
	}

	function revealJs(scope, ajaxUrl) {
		toArray(scope.querySelectorAll('[data-wpig-js]')).forEach(function (node) {
			if (node.hasAttribute('data-wpig-load-more') && !(ajaxUrl || settings().ajaxUrl)) {
				return;
			}
			node.hidden = false;
		});
	}

	/* ------------------------------------------------------------------ */
	/* Feed                                                                 */
	/* ------------------------------------------------------------------ */

	function Feed(root) {
		this.root = root;
		this.config = parseJSON(root.getAttribute('data-wpig-config') || '{}', {});
		this.grid = root.querySelector('.wpig-grid');
		this.live = root.querySelector('[data-wpig-live]');
		this.loading = false;
		this.lightbox = null;
		this.opened = {};

		if (!this.grid) {
			return;
		}

		if (this.config.lightbox && this.config.lightboxId) {
			var lbNode = document.getElementById(this.config.lightboxId);
			if (lbNode) {
				this.lightbox = new Lightbox(lbNode, this);
			}
		}

		root.classList.add('wpig--js');
		revealJs(root, this.config.ajaxUrl);
		this.enhance(root);
		root.addEventListener('click', this.onClick.bind(this));

		if (root.classList.contains('wpig--carousel')) {
			this.setupCarousel();
		}
		this.observeImpression();
	}

	Feed.prototype.pauseAutoplay = function () {};
	Feed.prototype.restartAutoplay = function () {};

	Feed.prototype.track = function (event, mediaId) {
		track(this.config, event, mediaId);
	};

	/** Abertura de publicação no lightbox: conta uma vez por publicação a cada carregamento. */
	Feed.prototype.trackOpen = function (mediaId) {
		if (!mediaId || this.opened[mediaId]) {
			return;
		}
		this.opened[mediaId] = true;
		this.track('open', mediaId);
	};

	Feed.prototype.enhance = function (scope) {
		if (!this.lightbox) {
			return;
		}
		toArray(scope.querySelectorAll('[data-wpig-open]')).forEach(function (link) {
			link.setAttribute('aria-haspopup', 'dialog');
		});
	};

	Feed.prototype.announce = function (msg) {
		if (this.live) {
			this.live.textContent = '';
			var live = this.live;
			window.setTimeout(function () {
				live.textContent = msg;
			}, 50);
		}
	};

	Feed.prototype.onClick = function (e) {
		var target = e.target;
		if (!target || !target.closest) {
			return;
		}

		var more = target.closest('[data-wpig-more]');
		if (more && this.root.contains(more)) {
			this.toggleCaption(more);
			return;
		}

		var open = target.closest('[data-wpig-open]');
		if (open && !this.lightbox) {
			var plainCard = open.closest('.wpig-card');
			this.track('instagram', plainCard ? plainCard.getAttribute('data-wpig-id') : '');
			return;
		}
		if (open && this.lightbox) {
			if (e.defaultPrevented || e.button > 0 || e.ctrlKey || e.metaKey || e.shiftKey || e.altKey) {
				return;
			}
			var card = open.closest('.wpig-card');
			if (card && cardData(card)) {
				e.preventDefault();
				this.lightbox.open(card, open);
			}
			return;
		}

		var loadMore = target.closest('[data-wpig-load-more]');
		if (loadMore) {
			if (!this.loading) {
				this.track('more', '');
			}
			this.loadMore(loadMore);
			return;
		}

		if (target.closest('.wpig-header__follow')) {
			this.track('follow', '');
			return;
		}
		if (target.closest('.wpig-view-more')) {
			this.track('instagram', '');
			return;
		}

		var scroll = target.closest('[data-wpig-scroll]');
		if (scroll) {
			this.scrollBy(parseInt(scroll.getAttribute('data-wpig-scroll'), 10) || 1);
		}
	};

	Feed.prototype.toggleCaption = function (btn) {
		var caption = btn.closest('.wpig-card__caption');
		if (!caption) {
			return;
		}
		var short = caption.querySelector('.wpig-card__caption-short');
		var full = caption.querySelector('.wpig-card__caption-full');
		var expanded = btn.getAttribute('aria-expanded') === 'true';
		if (short) {
			short.hidden = !expanded;
		}
		if (full) {
			full.hidden = expanded;
		}
		btn.setAttribute('aria-expanded', expanded ? 'false' : 'true');
		btn.textContent = expanded ? t('seeMore', 'ver mais') : t('seeLess', 'ver menos');
	};

	Feed.prototype.loadMore = function (btn) {
		if (this.loading) {
			return;
		}
		var self = this;
		var label = t('loadMore', 'Carregar mais');
		var hadFocus = document.activeElement === btn;
		this.loading = true;
		btn.disabled = true;
		btn.setAttribute('aria-busy', 'true');
		btn.textContent = t('loading', 'Carregando…');

		ajax(this.config.ajaxUrl, {
			action: 'wpig_load_more',
			account: this.config.account || '',
			offset: this.config.offset || 0,
			limit: this.config.limit || 9,
			atts: JSON.stringify(this.config.atts || {}),
			sig: this.config.sig || ''
		}).then(function (data) {
			// HTML gerado e escapado pelo servidor; parse inerte via DOMParser.
			var doc = new DOMParser().parseFromString('<ul>' + (data.html || '') + '</ul>', 'text/html');
			var items = toArray(doc.body.querySelectorAll('ul > li.wpig-item'));
			var firstLink = null;
			items.forEach(function (item) {
				var node = document.importNode(item, true);
				self.grid.appendChild(node);
				revealJs(node, self.config.ajaxUrl);
				self.enhance(node);
				if (!firstLink) {
					firstLink = node.querySelector('[data-wpig-open]');
				}
			});
			self.config.offset = data.next_offset || ((self.config.offset || 0) + items.length);
			self.announce(sprintf(t('loaded', '%s publicações carregadas.'), num(items.length)));
			if (!data.has_more || !items.length) {
				btn.hidden = true;
				if (hadFocus && firstLink) {
					firstLink.focus();
				}
			} else if (hadFocus && firstLink) {
				firstLink.focus();
			}
			if (self.updateCarousel) {
				self.updateCarousel();
			}
		}).catch(function () {
			self.announce(t('loadError', 'Não foi possível carregar.'));
			var err = self.root.querySelector('.wpig-footer__error');
			if (!err) {
				err = el('p', 'wpig-footer__error');
				btn.parentNode.appendChild(err);
			}
			err.textContent = t('loadError', 'Não foi possível carregar.');
		}).then(function () {
			self.loading = false;
			btn.disabled = false;
			btn.removeAttribute('aria-busy');
			btn.textContent = label;
		});
	};

	Feed.prototype.setupCarousel = function () {
		var self = this;
		var track = this.grid;
		var prev = this.root.querySelector('[data-wpig-scroll="-1"]');
		var next = this.root.querySelector('[data-wpig-scroll="1"]');
		var ticking = false;

		this.updateCarousel = function () {
			var max = track.scrollWidth - track.clientWidth;
			// Centraliza as setas na altura da área das imagens (não do card com legenda).
			var firstMedia = track.querySelector('.wpig-card__media');
			var box = track.parentNode;
			if (firstMedia && box && firstMedia.offsetHeight) {
				var top = firstMedia.getBoundingClientRect().top - box.getBoundingClientRect().top + firstMedia.offsetHeight / 2;
				self.root.style.setProperty('--wpig-arrow-top', Math.round(top) + 'px');
			}
			if (prev) {
				prev.disabled = track.scrollLeft <= 2;
			}
			if (next) {
				next.disabled = track.scrollLeft >= max - 2;
			}
		};
		track.addEventListener('scroll', function () {
			if (!ticking) {
				ticking = true;
				window.requestAnimationFrame(function () {
					ticking = false;
					self.updateCarousel();
				});
			}
		}, { passive: true });
		window.addEventListener('resize', this.updateCarousel);
		toArray(this.root.querySelectorAll('.wpig-card__media img')).forEach(function (img) {
			if (!img.complete) {
				img.addEventListener('load', self.updateCarousel);
			}
		});
		track.addEventListener('keydown', function (e) {
			if (e.target !== track) {
				return;
			}
			if (e.key === 'ArrowRight' || e.key === 'ArrowLeft') {
				e.preventDefault();
				self.scrollBy(e.key === 'ArrowRight' ? 1 : -1);
			}
		});
		this.setupDrag();
		this.setupAutoplay();
		this.updateCarousel();
	};

	/** Posições de parada (início de cada card), independentes da rolagem atual. */
	Feed.prototype.snapPositions = function () {
		var track = this.grid;
		var items = toArray(track.children);
		var max = Math.max(0, track.scrollWidth - track.clientWidth);
		var out = [0];
		if (!items.length) {
			return out;
		}
		var base = items[0].getBoundingClientRect().left;
		items.forEach(function (item) {
			var p = Math.min(max, Math.max(0, Math.round(item.getBoundingClientRect().left - base)));
			if (p - out[out.length - 1] > 1) {
				out.push(p);
			}
		});
		return out;
	};

	Feed.prototype.scrollToPos = function (left) {
		var track = this.grid;
		if (track.scrollTo) {
			track.scrollTo({ left: left, behavior: reduceMotion ? 'auto' : 'smooth' });
		} else {
			track.scrollLeft = left;
		}
	};

	/** Arrastar com mouse/caneta; no toque a rolagem nativa (com snap) já faz o gesto. */
	Feed.prototype.setupDrag = function () {
		var self = this;
		var track = this.grid;
		var THRESHOLD = 6;
		var drag = null;
		var suppressClick = false;
		var suppressTimer = 0;
		var snapTimer = 0;

		if (!window.PointerEvent) {
			return;
		}

		function finishSnap() {
			window.clearTimeout(snapTimer);
			track.classList.remove('is-dragging');
		}

		function endDrag(e) {
			self.pauseAutoplay('drag', false);
			if (!drag || e.pointerId !== drag.id) {
				return;
			}
			var d = drag;
			drag = null;
			if (!d.moved) {
				return;
			}
			try {
				track.releasePointerCapture(e.pointerId);
			} catch (err) {
				// Já liberado.
			}
			// O clique que encerra o arrasto não deve abrir o lightbox.
			suppressClick = true;
			window.clearTimeout(suppressTimer);
			suppressTimer = window.setTimeout(function () {
				suppressClick = false;
			}, 350);

			var dx = e.clientX - d.x;
			var list = self.snapPositions();
			var cur = track.scrollLeft;
			var target = list[0];
			var i;
			if (dx < -30) {
				target = list[list.length - 1];
				for (i = 0; i < list.length; i++) {
					if (list[i] > cur + 1) {
						target = list[i];
						break;
					}
				}
			} else if (dx > 30) {
				for (i = list.length - 1; i >= 0; i--) {
					if (list[i] < cur - 1) {
						target = list[i];
						break;
					}
				}
			} else {
				list.forEach(function (p) {
					if (Math.abs(p - cur) < Math.abs(target - cur)) {
						target = p;
					}
				});
			}
			self.scrollToPos(target);
			if (reduceMotion) {
				finishSnap();
			} else {
				// Reativa o scroll-snap só quando a animação termina (já parada num card).
				if ('onscrollend' in track) {
					track.addEventListener('scrollend', finishSnap, { once: true });
				}
				snapTimer = window.setTimeout(finishSnap, 700);
			}
		}

		track.addEventListener('pointerdown', function (e) {
			self.pauseAutoplay('drag', true);
			if (e.pointerType === 'touch' || e.button !== 0) {
				return;
			}
			suppressClick = false;
			drag = { id: e.pointerId, x: e.clientX, left: track.scrollLeft, moved: false };
		});

		track.addEventListener('pointermove', function (e) {
			if (!drag || e.pointerId !== drag.id) {
				return;
			}
			var dx = e.clientX - drag.x;
			if (!drag.moved) {
				if (Math.abs(dx) < THRESHOLD) {
					return;
				}
				drag.moved = true;
				finishSnap();
				track.classList.add('is-dragging');
				try {
					track.setPointerCapture(e.pointerId);
				} catch (err) {
					// Sem captura: o arrasto continua enquanto o ponteiro estiver sobre a faixa.
				}
			}
			e.preventDefault();
			track.scrollLeft = drag.left - dx;
		});

		track.addEventListener('pointerup', endDrag);
		track.addEventListener('pointercancel', endDrag);

		track.addEventListener('click', function (e) {
			if (suppressClick) {
				suppressClick = false;
				e.preventDefault();
				e.stopPropagation();
			}
		}, true);

		// Impede o "arrastar imagem/link" nativo do navegador.
		track.addEventListener('dragstart', function (e) {
			e.preventDefault();
		});
	};

	/**
	 * Avanço automático (atributo `tempo`, em segundos). Pausa com mouse por cima,
	 * foco pelo teclado, arrasto, aba oculta, lightbox aberto ou feed fora da tela.
	 * Desligado para quem prefere menos movimento.
	 */
	Feed.prototype.setupAutoplay = function () {
		var self = this;
		var track = this.grid;
		var body = track.parentNode || this.root;
		var delay = Math.min(60, Math.max(0, parseInt(this.config.autoplay, 10) || 0)) * 1000;
		var paused = {};
		var timer = 0;
		var inView = true;

		this.pauseAutoplay = function () {};
		this.restartAutoplay = function () {};

		if (!delay || reduceMotion) {
			return;
		}

		function isPaused() {
			for (var k in paused) {
				if (paused[k]) {
					return true;
				}
			}
			return document.hidden || !inView || !!activeLightbox;
		}

		function restart() {
			window.clearTimeout(timer);
			timer = window.setTimeout(step, delay);
		}

		function step() {
			var max = track.scrollWidth - track.clientWidth;
			if (!isPaused() && max > 2) {
				var cur = track.scrollLeft;
				var target = 0;
				if (cur < max - 2) {
					var list = self.snapPositions();
					target = max;
					for (var i = 0; i < list.length; i++) {
						if (list[i] > cur + 2) {
							target = list[i];
							break;
						}
					}
				}
				self.scrollToPos(target);
			}
			restart();
		}

		this.pauseAutoplay = function (reason, on) {
			paused[reason] = !!on;
			if (!on) {
				restart();
			}
		};
		this.restartAutoplay = restart;

		body.addEventListener('mouseenter', function () {
			self.pauseAutoplay('hover', true);
		});
		body.addEventListener('mouseleave', function () {
			self.pauseAutoplay('hover', false);
		});
		body.addEventListener('focusin', function (e) {
			var keyboard = true;
			try {
				keyboard = e.target.matches(':focus-visible');
			} catch (err) {
				keyboard = true;
			}
			if (keyboard) {
				self.pauseAutoplay('focus', true);
			}
		});
		body.addEventListener('focusout', function (e) {
			if (!e.relatedTarget || !body.contains(e.relatedTarget)) {
				self.pauseAutoplay('focus', false);
			}
		});
		document.addEventListener('visibilitychange', function () {
			if (!document.hidden) {
				restart();
			}
		});
		if ('IntersectionObserver' in window) {
			new IntersectionObserver(function (entries) {
				inView = entries[entries.length - 1].isIntersecting;
				if (inView) {
					restart();
				}
			}).observe(this.root);
		}
		restart();
	};

	/**
	 * Impressão: conta uma vez por carregamento quando ao menos 25% do feed
	 * (ou meia tela, em feeds muito altos) aparece na tela. Nunca na pré-visualização.
	 */
	Feed.prototype.observeImpression = function () {
		var self = this;
		var config = this.config;
		if (!config.stats || config.preview || !config.account || !('IntersectionObserver' in window)) {
			return;
		}
		var done = false;
		var io = new IntersectionObserver(function (entries) {
			entries.forEach(function (entry) {
				if (done || !entry.isIntersecting) {
					return;
				}
				var vh = window.innerHeight || document.documentElement.clientHeight || 0;
				if (entry.intersectionRatio >= 0.25 || (vh && entry.intersectionRect.height >= vh * 0.5)) {
					done = true;
					io.disconnect();
					self.track('impression', '');
				}
			});
		}, { threshold: [0, 0.05, 0.1, 0.15, 0.2, 0.25] });
		io.observe(this.root);
	};

	Feed.prototype.scrollBy = function (dir) {
		var track = this.grid;
		var amount = Math.max(track.clientWidth * 0.9, 100) * dir;
		if (track.scrollBy) {
			track.scrollBy({ left: amount, behavior: reduceMotion ? 'auto' : 'smooth' });
		} else {
			track.scrollLeft += amount;
		}
		if (this.restartAutoplay) {
			this.restartAutoplay();
		}
	};

	/* ------------------------------------------------------------------ */
	/* Lightbox                                                             */
	/* ------------------------------------------------------------------ */

	function Lightbox(node, feed) {
		var self = this;
		this.node = node;
		this.feed = feed;
		this.cards = [];
		this.index = 0;
		this.child = 0;
		this.data = null;
		this.opener = null;
		this.token = 0;

		// Move para o <body> para escapar de overflow/transform/z-index do tema.
		if (node.parentNode !== document.body) {
			document.body.appendChild(node);
		}

		function q(attr) {
			return node.querySelector('[' + attr + ']');
		}

		this.els = {
			dialog: node.querySelector('.wpig-lightbox__dialog'),
			media: q('data-wpig-lb-media'),
			panel: node.querySelector('.wpig-lightbox__panel'),
			stage: q('data-wpig-lb-stage'),
			childPrev: q('data-wpig-lb-child-prev'),
			childNext: q('data-wpig-lb-child-next'),
			dots: q('data-wpig-lb-dots'),
			childStatus: q('data-wpig-lb-child-status'),
			watch: q('data-wpig-lb-watch'),
			titleExtra: q('data-wpig-lb-title-extra'),
			close: node.querySelector('.wpig-lightbox__close'),
			scroll: q('data-wpig-lb-scroll'),
			caption: q('data-wpig-lb-caption'),
			time: q('data-wpig-lb-time'),
			comments: q('data-wpig-lb-comments'),
			status: q('data-wpig-lb-status'),
			likes: q('data-wpig-lb-likes'),
			likesText: q('data-wpig-lb-likes-text'),
			commentsCount: q('data-wpig-lb-comments-count'),
			commentsText: q('data-wpig-lb-comments-text'),
			counter: q('data-wpig-lb-counter'),
			permalink: q('data-wpig-lb-permalink'),
			prev: q('data-wpig-lb-prev'),
			next: q('data-wpig-lb-next')
		};

		node.addEventListener('click', function (e) {
			var target = e.target;
			if (!target || !target.closest) {
				return;
			}
			if (target.closest('[data-wpig-lb-close]')) {
				self.close();
			} else if (target.closest('[data-wpig-lb-prev]')) {
				self.go(-1);
			} else if (target.closest('[data-wpig-lb-next]')) {
				self.go(1);
			} else if (target.closest('[data-wpig-lb-child-prev]')) {
				self.goChild(-1);
			} else if (target.closest('[data-wpig-lb-child-next]')) {
				self.goChild(1);
			} else if (target.closest('[data-wpig-lb-permalink], [data-wpig-lb-watch]')) {
				self.feed.track('instagram', self.data ? self.data.id : '');
			} else if (target.closest('.wpig-lightbox__follow')) {
				self.feed.track('follow', '');
			}
		});

		window.addEventListener('resize', function () {
			self.fitMedia();
		});

		var startX = 0;
		var startY = 0;
		if (this.els.media) {
			this.els.media.addEventListener('touchstart', function (e) {
				if (e.touches.length === 1) {
					startX = e.touches[0].clientX;
					startY = e.touches[0].clientY;
				}
			}, { passive: true });
			this.els.media.addEventListener('touchend', function (e) {
				if (!e.changedTouches.length) {
					return;
				}
				var dx = e.changedTouches[0].clientX - startX;
				var dy = e.changedTouches[0].clientY - startY;
				if (Math.abs(dx) < 50 || Math.abs(dx) < Math.abs(dy)) {
					return;
				}
				var dir = dx < 0 ? 1 : -1;
				var count = self.data && self.data.media ? self.data.media.length : 0;
				var target = self.child + dir;
				if (count > 1 && target >= 0 && target < count) {
					self.goChild(dir);
				} else {
					self.go(dir);
				}
			}, { passive: true });
		}
	}

	// Dimensiona a área da mídia pela proporção da imagem (sem barras/letterbox).
	Lightbox.prototype.fitMedia = function () {
		var media = this.els.media;
		if (!media || this.node.hidden) {
			return;
		}
		var img = this.els.stage ? this.els.stage.querySelector('img') : null;
		var ratio = img && img.naturalWidth && img.naturalHeight ? img.naturalWidth / img.naturalHeight : (this.ratio || 1);
		var vw = window.innerWidth || document.documentElement.clientWidth;
		var vh = window.innerHeight || document.documentElement.clientHeight;
		var maxW;
		var maxH;
		if (window.matchMedia && window.matchMedia('(max-width: 768px)').matches) {
			maxW = vw;
			maxH = vh * 0.7;
		} else {
			var cs = window.getComputedStyle(this.node);
			var panelW = this.els.panel ? this.els.panel.offsetWidth : 340;
			// Setas entre publicações ficam ao lado da janela (no fluxo flex): desconta o espaço delas.
			var gap = parseFloat(cs.columnGap) || 0;
			var navW = 0;
			[this.els.prev, this.els.next].forEach(function (nav) {
				if (nav && !nav.hidden && window.getComputedStyle(nav).position !== 'fixed') {
					navW += nav.offsetWidth + gap;
				}
			});
			maxW = Math.min(vw - (parseFloat(cs.paddingLeft) || 0) - (parseFloat(cs.paddingRight) || 0) - panelW - navW, 840);
			maxH = Math.min(vh * 0.88, 820);
		}
		var w = Math.max(160, maxW);
		var h = w / ratio;
		if (h > maxH) {
			h = maxH;
			w = h * ratio;
		}
		media.style.width = Math.round(w) + 'px';
		media.style.height = Math.round(h) + 'px';
	};

	Lightbox.prototype.open = function (card, opener) {
		this.cards = toArray(this.feed.grid.querySelectorAll('.wpig-card'));
		var idx = this.cards.indexOf(card);
		if (idx < 0) {
			return;
		}
		if (activeLightbox && activeLightbox !== this) {
			activeLightbox.close(true);
		}
		this.opener = opener || document.activeElement;
		this.node.hidden = false;
		document.documentElement.classList.add('wpig-lock');
		activeLightbox = this;
		this.show(idx);
		var self = this;
		window.requestAnimationFrame(function () {
			self.node.classList.add('is-open');
			if (self.els.close) {
				self.els.close.focus();
			}
		});
	};

	Lightbox.prototype.close = function (silent) {
		if (this.node.hidden) {
			return;
		}
		this.node.classList.remove('is-open');
		this.node.hidden = true;
		this.token++;
		if (activeLightbox === this) {
			activeLightbox = null;
		}
		document.documentElement.classList.remove('wpig-lock');
		if (this.els.stage) {
			this.els.stage.textContent = '';
		}
		if (!silent && this.opener && document.contains(this.opener) && this.opener.focus) {
			this.opener.focus();
		}
	};

	Lightbox.prototype.go = function (dir) {
		var idx = this.index + dir;
		if (idx >= 0 && idx < this.cards.length) {
			this.show(idx);
			this.opener = this.cards[idx].querySelector('[data-wpig-open]') || this.opener;
		}
	};

	Lightbox.prototype.goChild = function (dir) {
		var count = this.data && this.data.media ? this.data.media.length : 0;
		var idx = this.child + dir;
		if (idx >= 0 && idx < count) {
			this.child = idx;
			this.renderMedia();
			if (this.els.childStatus) {
				this.els.childStatus.textContent = sprintf(t('imageOf', 'Imagem %1$s de %2$s'), idx + 1, count);
			}
		}
	};

	Lightbox.prototype.show = function (idx) {
		var card = this.cards[idx];
		var data = card ? cardData(card) : null;
		if (!data) {
			return;
		}
		var els = this.els;
		var total = this.cards.length;
		this.index = idx;
		this.child = 0;
		this.data = data;
		this.token++;
		this.feed.trackOpen(data.id);

		this.renderMedia();

		if (els.caption) {
			appendRichText(els.caption, data.caption || '');
			els.caption.hidden = !data.caption;
		}
		if (els.time) {
			els.time.textContent = data.time || '';
			if (data.datetime) {
				els.time.setAttribute('datetime', data.datetime);
			} else {
				els.time.removeAttribute('datetime');
			}
		}

		if (els.likes) {
			var hasLikes = typeof data.likes === 'number';
			els.likes.hidden = !hasLikes;
			if (hasLikes && els.likesText) {
				els.likesText.textContent = data.likes === 1 ? t('oneLike', '1 curtida') : sprintf(t('likes', '%s curtidas'), num(data.likes));
			}
		}
		if (els.commentsText) {
			var cc = parseInt(data.comments_count, 10) || 0;
			els.commentsText.textContent = cc === 1 ? t('oneComment', '1 comentário') : sprintf(t('commentsCount', '%s comentários'), num(cc));
		}

		if (els.permalink) {
			if (data.permalink) {
				els.permalink.href = data.permalink;
				els.permalink.hidden = false;
			} else {
				els.permalink.hidden = true;
			}
		}

		if (els.counter) {
			els.counter.textContent = (idx + 1) + '/' + total;
		}
		if (els.titleExtra) {
			els.titleExtra.textContent = ' — ' + sprintf(t('postOf', 'Publicação %1$s de %2$s'), idx + 1, total);
		}
		if (els.prev) {
			els.prev.disabled = idx <= 0;
			els.prev.hidden = total < 2;
		}
		if (els.next) {
			els.next.disabled = idx >= total - 1;
			els.next.hidden = total < 2;
		}
		this.fitMedia();

		if (els.scroll) {
			els.scroll.scrollTop = 0;
		}
		if (els.dialog) {
			els.dialog.scrollTop = 0;
		}
		this.loadComments();

		// Se o foco estava num botão que ficou desabilitado, mantém o foco no diálogo.
		if (document.activeElement && document.activeElement.disabled && els.close) {
			els.close.focus();
		}
	};

	Lightbox.prototype.altText = function () {
		var caption = String((this.data && this.data.caption) || '').replace(/\s+/g, ' ').trim();
		if (caption) {
			return caption.length > 100 ? caption.slice(0, 100) + '…' : caption;
		}
		return sprintf(t('imageAlt', 'Publicação do Instagram de @%s'), this.feed.config.username || '');
	};

	Lightbox.prototype.renderMedia = function () {
		var els = this.els;
		var data = this.data;
		var media = (data && data.media) || [];
		var count = media.length;
		var item = media[this.child] || null;
		var isVideo = !!item && (item.type === 'VIDEO' || (data.type === 'VIDEO' && count <= 1));
		var self = this;
		this.ratio = item && item.width && item.height ? item.width / item.height : 0;

		if (els.stage) {
			els.stage.textContent = '';
			if (item && item.src) {
				var picture = document.createElement('picture');
				if (item.webp) {
					var source = document.createElement('source');
					source.type = 'image/webp';
					source.srcset = item.webp;
					picture.appendChild(source);
				}
				var img = document.createElement('img');
				if (item.srcset) {
					img.srcset = item.srcset;
					img.sizes = '(max-width: 768px) 100vw, 60vw';
				}
				img.src = item.src;
				if (item.width && item.height) {
					img.width = item.width;
					img.height = item.height;
				}
				img.alt = count > 1 ? this.altText() + ' (' + sprintf(t('imageOf', 'Imagem %1$s de %2$s'), this.child + 1, count) + ')' : this.altText();
				img.decoding = 'async';
				img.addEventListener('load', function () {
					self.fitMedia();
				});
				picture.appendChild(img);
				els.stage.appendChild(picture);
			}
		}
		if (els.media) {
			els.media.classList.toggle('is-video', isVideo);
		}
		this.fitMedia();
		if (els.watch) {
			els.watch.hidden = !isVideo || !data.permalink;
			if (data && data.permalink) {
				els.watch.href = data.permalink;
			}
		}

		var multi = count > 1;
		if (els.childPrev) {
			els.childPrev.hidden = !multi || this.child <= 0;
		}
		if (els.childNext) {
			els.childNext.hidden = !multi || this.child >= count - 1;
		}
		if (els.dots) {
			els.dots.textContent = '';
			els.dots.hidden = !multi;
			if (multi) {
				for (var i = 0; i < count; i++) {
					els.dots.appendChild(el('span', i === this.child ? 'is-active' : ''));
				}
			}
		}
		if (els.childStatus && this.child === 0) {
			els.childStatus.textContent = '';
		}
		// Se o botão filho focado sumiu, move o foco para o irmão visível.
		var active = document.activeElement;
		if (active && (active === els.childPrev || active === els.childNext) && active.hidden) {
			var other = active === els.childPrev ? els.childNext : els.childPrev;
			(other && !other.hidden ? other : els.close).focus();
		}
	};

	Lightbox.prototype.loadComments = function () {
		var els = this.els;
		var data = this.data;
		if (!els.comments) {
			return;
		}
		els.comments.textContent = '';
		if (els.status) {
			els.status.textContent = '';
		}

		if (Array.isArray(data.comments)) {
			this.renderComments(data.comments);
			return;
		}
		if (!(parseInt(data.comments_count, 10) > 0)) {
			this.renderComments([]);
			return;
		}

		var self = this;
		var token = this.token;
		if (els.status) {
			els.status.textContent = t('loading', 'Carregando…');
		}
		ajax(this.feed.config.ajaxUrl, {
			action: 'wpig_comments',
			account: this.feed.config.account || '',
			media_id: data.id,
			atts: JSON.stringify(this.feed.config.atts || {}),
			sig: this.feed.config.sig || ''
		}).then(function (res) {
			data.comments = Array.isArray(res.comments) ? res.comments : [];
			if (token === self.token) {
				self.renderComments(data.comments);
			}
		}).catch(function () {
			if (token === self.token && els.status) {
				els.status.textContent = t('commentsError', 'Não foi possível carregar os comentários.');
			}
		});
	};

	Lightbox.prototype.renderComments = function (list) {
		var els = this.els;
		els.comments.textContent = '';
		if (!list.length) {
			if (els.status) {
				els.status.textContent = t('noComments', 'Nenhum comentário disponível.');
			}
			return;
		}
		if (els.status) {
			els.status.textContent = '';
		}
		var frag = document.createDocumentFragment();
		list.forEach(function (c) {
			frag.appendChild(buildComment(c, true));
		});
		els.comments.appendChild(frag);
	};

	function buildComment(c, withReplies) {
		var li = el('li', 'wpig-comment');
		var body = el('p', 'wpig-comment__body');
		var user = el('strong', 'wpig-comment__user', c.username || '');
		body.appendChild(user);
		body.appendChild(document.createTextNode(' '));
		var text = el('span', 'wpig-comment__text');
		appendRichText(text, c.text || '');
		body.appendChild(text);
		li.appendChild(body);

		var meta = el('p', 'wpig-comment__meta');
		if (c.time) {
			var time = el('time', null, c.time);
			if (c.datetime) {
				time.setAttribute('datetime', c.datetime);
			}
			meta.appendChild(time);
		}
		if (typeof c.likes === 'number' && c.likes > 0) {
			meta.appendChild(el('span', null, c.likes === 1 ? t('oneLike', '1 curtida') : sprintf(t('likes', '%s curtidas'), num(c.likes))));
		}
		if (meta.childNodes.length) {
			li.appendChild(meta);
		}

		if (withReplies && Array.isArray(c.replies) && c.replies.length) {
			var ul = el('ul', 'wpig-comment__replies');
			c.replies.forEach(function (r) {
				ul.appendChild(buildComment(r, false));
			});
			li.appendChild(ul);
		}
		return li;
	}

	Lightbox.prototype.onKey = function (e) {
		if (e.key === 'Escape' || e.key === 'Esc') {
			e.preventDefault();
			this.close();
			return;
		}
		if (e.key === 'ArrowLeft' || e.key === 'ArrowRight') {
			if (e.altKey || e.ctrlKey || e.metaKey) {
				return;
			}
			e.preventDefault();
			this.go(e.key === 'ArrowRight' ? 1 : -1);
			return;
		}
		if (e.key === 'Tab') {
			var items = toArray(this.node.querySelectorAll(FOCUSABLE)).filter(function (n) {
				return !n.hidden && !n.closest('[hidden]') && isVisible(n);
			});
			if (!items.length) {
				e.preventDefault();
				return;
			}
			var first = items[0];
			var last = items[items.length - 1];
			var active = document.activeElement;
			if (e.shiftKey && (active === first || !this.node.contains(active))) {
				e.preventDefault();
				last.focus();
			} else if (!e.shiftKey && (active === last || !this.node.contains(active))) {
				e.preventDefault();
				first.focus();
			}
		}
	};

	document.addEventListener('keydown', function (e) {
		if (activeLightbox) {
			activeLightbox.onKey(e);
		}
	});

	document.addEventListener('focusin', function (e) {
		if (activeLightbox && !activeLightbox.node.contains(e.target) && activeLightbox.els.close) {
			activeLightbox.els.close.focus();
		}
	});

	/* ------------------------------------------------------------------ */
	/* Inicialização                                                        */
	/* ------------------------------------------------------------------ */

	var ticked = false;

	/**
	 * Modo "Automático pelas visitas": quando o servidor indica tarefa vencida (tick:true),
	 * faz uma única chamada em segundo plano por carregamento. Nunca bloqueia a página.
	 */
	function tick(config) {
		if (ticked || !config || !config.tick) {
			return;
		}
		var url = config.ajaxUrl || settings().ajaxUrl;
		if (!url) {
			return;
		}
		ticked = true;
		var body = new URLSearchParams();
		body.append('action', 'wpig_tick');
		try {
			if (navigator.sendBeacon && navigator.sendBeacon(url, body)) {
				return;
			}
		} catch (e) {
			// Continua com fetch.
		}
		if (window.fetch) {
			try {
				fetch(url, {
					method: 'POST',
					credentials: 'omit',
					keepalive: true,
					headers: { 'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8' },
					body: body.toString()
				}).catch(function () {});
			} catch (e) {
				// Ignora.
			}
		}
	}

	function initAll(scope) {
		toArray((scope || document).querySelectorAll('.wpig-feed')).forEach(function (root) {
			if (!root._wpig) {
				root._wpig = new Feed(root);
				tick(root._wpig.config);
			}
		});
	}

	window.wpigInit = initAll;

	if (document.readyState === 'loading') {
		document.addEventListener('DOMContentLoaded', function () {
			initAll();
		});
	} else {
		initAll();
	}
}());

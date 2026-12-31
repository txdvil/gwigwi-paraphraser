/* GwiGwi Console — aplikasi HP (PWA). Tanpa library: satu halaman, rute lewat #hash. */
(function () {
	'use strict';

	var C = window.GWPC || {};
	var app = document.getElementById('app');
	var cache = { inbox: null, summary: null };
	var timers = [];
	var installEvt = null;

	/* ---------- Pembantu ---------- */

	function esc(s) {
		return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) {
			return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
		});
	}

	function api(action, data, nonce) {
		var body = new URLSearchParams();
		body.set('action', action);
		body.set('nonce', nonce || C.nonce);
		Object.keys(data || {}).forEach(function (k) {
			var v = data[k];
			if (Array.isArray(v)) { v.forEach(function (x) { body.append(k + '[]', x); }); } else if (v != null) { body.set(k, v); }
		});
		return fetch(C.ajax, { method: 'POST', body: body, credentials: 'same-origin' }).then(function (r) {
			return r.text().then(function (t) {
				var j;
				try { j = JSON.parse(t); } catch (e) {
					if (t.trim() === '-1' || t.trim() === '0') { throw new Error('Sesi login habis. Muat ulang aplikasi untuk masuk lagi.'); }
					throw new Error('Jawaban server tidak terbaca (HTTP ' + r.status + ').');
				}
				if (j && j.success) { return j.data; }
				var err = new Error((j && j.data && j.data.message) || 'Terjadi kesalahan.');
				err.code = j && j.data && j.data.code;
				throw err;
			});
		}, function () { throw new Error('Tidak ada koneksi ke ' + C.host + '.'); });
	}

	function icon(name, color) {
		var c = color || 'currentColor';
		var p = {
			home: '<path d="M3 10l9-7 9 7v10a1 1 0 0 1-1 1h-5v-6H9v6H4a1 1 0 0 1-1-1z"/>',
			inbox: '<path d="M22 12h-6l-2 3h-4l-2-3H2"/><path d="M5.5 5h13L22 12v6a2 2 0 0 1-2 2H4a2 2 0 0 1-2-2v-6z"/>',
			posts: '<path d="M4 4h16v16H4z"/><path d="M8 9h8M8 13h8M8 17h5"/>',
			sites: '<rect x="3" y="4" width="18" height="6" rx="1"/><rect x="3" y="14" width="18" height="6" rx="1"/>',
			back: '<path d="M15 18l-6-6 6-6"/>',
			down: '<path d="M6 9l6 6 6-6"/>',
			spark: '<path d="M12 3l1.9 5.1L19 10l-5.1 1.9L12 17l-1.9-5.1L5 10l5.1-1.9z"/>',
			link: '<path d="M10 13a5 5 0 0 0 7.5.5l3-3a5 5 0 0 0-7-7l-1.7 1.7"/><path d="M14 11a5 5 0 0 0-7.5-.5l-3 3a5 5 0 0 0 7 7l1.7-1.7"/>',
			clock: '<circle cx="12" cy="12" r="9"/><path d="M12 7v5l3 2"/>',
			refresh: '<path d="M21 12a9 9 0 1 1-3-6.7L21 8"/><path d="M21 3v5h-5"/>',
			ext: '<path d="M14 4h6v6"/><path d="M10 14L20 4"/><path d="M20 14v6H4V4h6"/>',
			globe: '<circle cx="12" cy="12" r="9"/><path d="M3 12h18"/><path d="M12 3a14 14 0 0 1 0 18a14 14 0 0 1 0-18z"/>',
			tune: '<path d="M4 6h10M18 6h2M4 12h4M12 12h8M4 18h12M20 18h0"/><circle cx="16" cy="6" r="2"/><circle cx="10" cy="12" r="2"/><circle cx="18" cy="18" r="2"/>',
			ideas: '<path d="M9 18h6"/><path d="M10 22h4"/><path d="M12 2a7 7 0 0 0-4 12.7V17h8v-2.3A7 7 0 0 0 12 2z"/>',
			plan: '<rect x="3" y="4" width="18" height="18" rx="2"/><path d="M16 2v4M8 2v4M3 10h18"/>'
		}[name] || '';
		return '<svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="' + c + '" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">' + p + '</svg>';
	}

	function toast(msg) {
		var t = document.createElement('div');
		t.className = 'toast';
		t.setAttribute('role', 'status');
		t.textContent = msg;
		document.body.appendChild(t);
		setTimeout(function () { t.remove(); }, 3500);
	}

	function toastAction(msg, label, href) {
		var t = document.createElement('div');
		t.className = 'toast toast-action';
		t.setAttribute('role', 'status');
		t.innerHTML = '<span>' + esc(msg) + '</span><a href="' + esc(href) + '">' + esc(label) + '</a>';
		t.querySelector('a').addEventListener('click', function () { t.remove(); });
		document.body.appendChild(t);
		setTimeout(function () { t.remove(); }, 9000);
	}

	function clearTimers() { timers.forEach(clearTimeout); timers = []; }
	function later(fn, ms) { timers.push(setTimeout(fn, ms)); }
	function go(hash) { if (location.hash === hash) { route(); } else { location.hash = hash; } }

	/* Link ke Console situs lain: bawa daftar semua situs supaya di sana tidak kosong. */
	function allHosts() {
		return [C.host].concat((C.sites || []).map(function (x) { return x.host; }));
	}
	function siteUrl(x) {
		return x.url + (x.url.indexOf('?') < 0 ? '?' : '&') + 'gwpc_sites=' + encodeURIComponent(allHosts().join(','));
	}

	/* Tampilan: auto (ikut HP) / light / dark, disimpan di HP ini. */
	function theme() { try { return localStorage.getItem('gwpc_theme') || 'auto'; } catch (e) { return 'auto'; } }
	function applyTheme(t) {
		document.documentElement.setAttribute('data-theme', t);
		var dark = t === 'dark' || (t === 'auto' && window.matchMedia && matchMedia('(prefers-color-scheme: dark)').matches);
		var m = document.querySelector('meta[name=theme-color]');
		if (m) { m.setAttribute('content', dark ? '#0F1115' : '#F6F7F9'); }
	}
	function setTheme(t) { try { localStorage.setItem('gwpc_theme', t); } catch (e) {} applyTheme(t); }
	function themeSeg() {
		var cur = theme();
		return '<div class="seg theme-seg" role="group" aria-label="Appearance">' + [['auto', 'Auto'], ['light', 'Light'], ['dark', 'Dark']].map(function (x) {
			return '<button class="chip ' + (cur === x[0] ? 'on' : '') + '" data-act="theme" data-val="' + x[0] + '" aria-pressed="' + (cur === x[0]) + '">' + x[1] + '</button>';
		}).join('') + '</div>';
	}

	/* Logo situs: Site Icon situs ini; untuk situs lain favicon-nya (WordPress mengarahkan /favicon.ico ke Site Icon). */
	function siteDot(host, logo) {
		var letter = esc(String(host || '?').charAt(0).toUpperCase());
		var src = logo !== undefined ? logo : 'https://' + host + '/favicon.ico';
		if (!src) { return '<span class="site-dot">' + letter + '</span>'; }
		return '<span class="site-dot has-logo"><img src="' + esc(src) + '" alt="" onerror="this.parentNode.classList.remove(\'has-logo\');this.parentNode.textContent=\'' + letter + '\'"></span>';
	}

	function siteBtn() {
		return '<button class="site-btn" data-act="sites">' + siteDot(C.host, C.logo) + esc(C.host) + icon('down') + '</button>';
	}

	function tabs(on, badge) {
		var t = [['home', '#home', 'Home'], ['inbox', '#inbox', 'Inbox'], ['ideas', '#ideas', 'Ideas'], ['plan', '#plan', 'Planner'], ['posts', '#posts', 'Posts']];
		return '<nav class="tabs">' + t.map(function (x) {
			var b = x[0] === 'inbox' && badge ? '<span class="badge">' + (badge > 99 ? '99+' : badge) + '</span>' : '';
			return '<a href="' + x[1] + '" class="' + (on === x[0] ? 'on' : '') + '"' + (on === x[0] ? ' aria-current="page"' : '') + '>' + icon(x[0]) + x[2] + b + '</a>';
		}).join('') + '</nav>';
	}

	// Render ulang halaman yang sama (mis. pembaruan progres parafrase tiap 4 detik) mempertahankan posisi gulir;
	// hanya pindah halaman yang kembali ke atas.
	var lastScreen = '';
	function screen(top, body, bottom) {
		var key = location.hash || '#home';
		var y = window.scrollY;
		var hasTabs = !!bottom && bottom.indexOf('class="tabs"') >= 0;
		// Tablet: halaman dengan menu tampil lebar dengan menu di samping; halaman detail (review, form) dibuat sempit agar enak dibaca.
		app.className = hasTabs ? 'has-tabs' : 'detail';
		var mcls = key === '#home' || key === '#' ? 'home' : key.indexOf('#review/') === 0 ? 'review' : '';
		if (mcls === 'review') { app.className += ' wide'; }
		app.innerHTML = '<header class="top">' + top + '</header><main class="' + mcls + '">' + body + '</main>' + (bottom || '');
		window.scrollTo(0, key === lastScreen ? y : 0);
		lastScreen = key;
	}

	function backTop(title, href, extra) {
		return '<a class="icon-btn bare" href="' + href + '" aria-label="Back">' + icon('back') + '</a><h1>' + esc(title) + '</h1>' + (extra || '');
	}

	function kindTag(kind) {
		var l = { email: 'Gmail', rss: 'RSS', youtube: 'YouTube' }[kind] || kind;
		return '<span class="tag t-' + esc(kind) + '">' + esc(l) + '</span>';
	}

	function loading(msg) { return '<div class="empty">' + esc(msg || 'Memuat…') + '</div>'; }
	function errorBox(e) { return '<div class="notice err">' + esc(e.message || e) + '</div>'; }

	/* ---------- Home ---------- */

	function viewHome() {
		var s = cache.summary;
		var greet = new Date().getHours();
		greet = greet < 11 ? 'Good morning' : greet < 15 ? 'Good afternoon' : greet < 19 ? 'Good evening' : 'Good night';
		var body = '<div class="col col-a"><div><div class="hello">' + greet + ', ' + esc(C.user) + '</div><h2 class="big">' + (s ? (s.inbox ? s.inbox + ' new item' + (s.inbox > 1 ? 's' : '') + ' to process' : 'Inbox is clear') : '…') + '</h2></div>'
			+ '<a class="btn primary" href="#inbox">' + icon('inbox', '#fff') + 'Open Inbox</a>'
			+ '<a class="btn dashed" href="#new">' + icon('link') + 'Paste URL or press release</a>';
		if (installEvt) { body += '<button class="btn small" data-act="install">Install app on this device</button>'; }
		if (s) {
			body += '<div class="grid2 stats">'
				+ '<a class="card stat" href="#posts"><span>Drafts</span><b>' + s.drafts + '</b></a>'
				+ '<a class="card stat" href="#posts"><span>Scheduled</span><b>' + s.scheduled + '</b></a>'
				+ '<a class="card stat" href="' + esc(C.admin) + 'edit-comments.php?comment_status=moderated"><span>Comments</span><b>' + s.comments + '</b></a>'
				+ '<a class="card stat" href="' + esc(C.admin) + 'plugins.php?plugin_status=upgrade"><span>Plugin updates</span><b>' + s.updates + '</b></a>'
				+ '</div>';
			body += '</div><div class="col col-b">';
			if (s.jobs.length) {
				body += '<div class="card list"><div class="label">Running</div>' + s.jobs.map(function (j) {
					var dot = j.status === 'done' ? 'ok' : j.status === 'error' ? 'err' : '';
					var right = j.status === 'done' && j.post_id ? '<a class="btn small" href="#review/' + j.post_id + '">Review</a>'
						: j.status === 'running' && j.job.indexOf('yt:') !== 0 ? '<a class="btn small" href="#job/' + esc(j.job) + '">View</a>' : '';
					var sub = j.status === 'error' ? j.message : j.status === 'running' ? (j.step || 'Running…') : 'Draft ready';
					return '<div class="job"><span class="dot ' + dot + '"></span><div class="t">' + esc(j.label) + '<div class="small muted" style="white-space:normal">' + esc(sub) + '</div></div>' + right + '</div>'
						+ (j.status === 'running' ? '<div class="progress"><i></i></div>' : '');
				}).join('') + '</div>';
			}
			if (s.ready.length) {
				body += '<div class="label">Drafts ready</div><div class="list cards">' + s.ready.map(postRow).join('') + '</div>';
			}
			if (!s.jobs.length && !s.ready.length) {
				body += '<div class="card empty small tablet-only">No running processes and no drafts waiting for review.</div>';
			}
		} else {
			body += loading() + '</div><div class="col col-b">';
		}
		var others = (C.sites || []).map(function (x) { return '<a class="site-pill" href="' + esc(siteUrl(x)) + '">' + siteDot(x.host) + esc(x.host) + '</a>'; }).join('');
		body += '<div class="grid2 shortcuts"><a class="btn" href="#ideas">' + icon('ideas') + 'Ideas</a><a class="btn" href="#plan">' + icon('plan') + 'Planner</a></div>';
		if (others) { body += '<div><div class="label" style="margin-bottom:8px">Other sites</div><div class="sites">' + others + '</div></div>'; }
		body += '</div>';

		screen(siteBtn() + '<span class="spacer"></span><button class="icon-btn" data-act="reload" aria-label="Refresh">' + icon('refresh') + '</button>', body, tabs('home', s && s.inbox));
		var running = s && s.jobs.some(function (j) { return j.status === 'running'; });
		later(loadSummary, running ? 5000 : 60000);
	}

	function postRow(p) {
		var id = p.pid || p.id;
		var thumb = p.thumb ? '<img class="thumb" src="' + esc(p.thumb) + '" alt="">' : '<span class="thumb"></span>';
		var flags = (p.cek || p.todo) ? '<span class="tag t-warn">' + ((p.cek || 0) + (p.todo || 0)) + ' to check</span> ' : '';
		var st = p.status === 'future' ? '<span class="tag t-blue">Scheduled ' + esc(p.date) + '</span> ' : '';
		return '<a class="card post-row" href="#review/' + id + '">' + thumb + '<div style="min-width:0"><div class="t">' + esc(p.title || '(untitled)') + '</div><div class="small muted" style="margin-top:4px">' + st + flags + esc(p.status === 'future' ? '' : (p.ago || p.date || '')) + '</div></div></a>';
	}

	function loadSummary() {
		return api('gwp_c_summary').then(function (s) {
			cache.summary = s;
			if (currentView() === 'home') { clearTimers(); viewHome(); }
		}, function (e) {
			if (currentView() === 'home') { toast(e.message); later(loadSummary, 30000); }
		});
	}

	/* ---------- Inbox ---------- */

	var inboxFilter = 'all', inboxFeed = '';

	function viewInbox() {
		var items = cache.inbox;
		var running = bgItems();
		var runIds = running.map(function (r) { return String(r.id); });
		var all = (items || []).filter(function (x) { return runIds.indexOf(String(x.id)) < 0; });
		var counts = { all: 0, email: 0, rss: 0, youtube: 0 };
		running.concat(all).forEach(function (x) { counts.all++; counts[x.kind] = (counts[x.kind] || 0) + 1; });
		var chips = [['all', 'All'], ['email', 'Gmail'], ['rss', 'RSS'], ['youtube', 'YouTube']].map(function (c) {
			return '<button class="chip ' + (inboxFilter === c[0] ? 'on' : '') + '" data-filter="' + c[0] + '">' + c[1] + ' ' + (items ? counts[c[0]] || 0 : '') + '</button>';
		}).join('');
		var body = '<div class="chips">' + chips + '</div>';

		// Filter per feed RSS: baris kedua berisi nama tiap feed.
		if (inboxFilter === 'rss' && items) {
			var feeds = {};
			running.concat(all).forEach(function (x) { if (x.kind === 'rss') { feeds[x.from] = (feeds[x.from] || 0) + 1; } });
			var names = Object.keys(feeds).sort(function (a, b) { return feeds[b] - feeds[a] || a.localeCompare(b); });
			if (inboxFeed && !feeds[inboxFeed]) { inboxFeed = ''; }
			if (names.length > 1) {
				body += '<div class="chips feeds"><button class="chip ' + (!inboxFeed ? 'on' : '') + '" data-feed="">All feeds</button>' + names.map(function (n) {
					return '<button class="chip ' + (inboxFeed === n ? 'on' : '') + '" data-feed="' + esc(n) + '">' + esc(n) + ' ' + feeds[n] + '</button>';
				}).join('') + '</div>';
			}
		}
		body += trBanner();
		var match = function (x) {
			if (inboxFilter !== 'all' && x.kind !== inboxFilter) { return false; }
			return !(inboxFilter === 'rss' && inboxFeed && x.from !== inboxFeed);
		};

		if (!items) {
			body += running.filter(match).map(cardHtml).join('') + loading();
		} else {
			var list = running.filter(match).concat(all.filter(match));
			body += list.length ? '<div class="list cards">' + list.map(cardHtml).join('') + '</div>' : '<div class="empty">Nothing here. New press releases from Gmail, RSS and your YouTube videos show up automatically.</div>';
		}
		screen('<h1>Inbox</h1><button class="icon-btn" data-act="reload" aria-label="Refresh">' + icon('refresh') + '</button>', body, tabs('inbox', items ? counts.all : 0));
	}

	function cardHtml(x) {
		var top = '<div class="item-top">' + kindTag(x.kind) + '<span class="from">' + esc(x.from) + '</span><span>' + esc(x.date || '') + '</span></div>'
			+ '<div class="item-title">' + esc(x.title) + '</div>'
			+ (x.orig ? '<div class="small muted" lang="ja">' + esc(x.orig) + '</div>' : '');
		if (x.job) {
			// Sedang diproses di latar: tombol Paraphrase berubah jadi ikon proses.
			return '<div class="card item running">' + top
				+ '<div class="row" style="align-items:center"><span class="icon-btn spin-btn" role="img" aria-label="Processing">' + icon('spark') + '</span>'
				+ '<div class="small muted" style="flex:1">' + esc(x.step || 'Processing in the background…') + '</div></div></div>';
		}
		return '<div class="card item" data-id="' + esc(x.id) + '">' + top
			+ (x.meta ? '<div class="small muted">' + esc(x.meta) + '</div>' : '')
			+ (x.cjk ? '<button class="btn small" data-act="tr-one" data-id="' + esc(x.id) + '" style="align-self:flex-start">' + icon('globe') + 'Translate title</button>' : '')
			+ '<div class="row"><button class="btn small" data-act="skip" data-id="' + esc(x.id) + '">Skip</button>'
			+ (x.kind === 'youtube' ? '' : '<a class="icon-btn" href="#process/' + encodeURIComponent(x.id) + '" aria-label="Paraphrase with options" style="width:40px;height:40px;border-radius:10px">' + icon('tune') + '</a>')
			+ '<button class="btn small primary grow" data-act="bg-start" data-id="' + esc(x.id) + '">' + icon('spark', '#fff') + (x.kind === 'youtube' ? 'Make article' : 'Paraphrase') + '</button></div></div>';
	}

	/* ---------- Terjemahan judul RSS (Jepang/Korea/Mandarin → Inggris), sama seperti Kotak Masuk desktop ---------- */

	var trBusy = false, trRounds = 0, trAuto = false, trMsg = '';

	function trBanner() {
		var t = cache.tr;
		if (!t) { return ''; }
		if (trBusy) { return '<div class="notice ok tr-banner">' + icon('globe') + ' Translating foreign titles… ' + esc(trMsg) + '</div>'; }
		var h = '';
		if (t.left > 0) {
			h += '<div class="notice warn tr-banner">' + icon('globe') + ' ' + t.left + ' foreign title' + (t.left > 1 ? 's' : '') + ' not translated yet. <button class="link-btn" data-act="tr-all">Translate all</button></div>';
		}
		if (t.failed > 0) {
			h += '<div class="notice err tr-banner">' + t.failed + ' title' + (t.failed > 1 ? 's' : '') + ' couldn’t be translated' + (t.error ? ' (' + esc(t.error) + ')' : '') + '. <button class="link-btn" data-act="tr-retry">Retry</button></div>';
		}
		return h;
	}

	function trRun(reset) {
		if (trBusy || trRounds > 40) { return; }
		trBusy = true;
		trRounds++;
		if (currentView() === 'inbox') { viewInbox(); }
		var left = (cache.tr && cache.tr.left) || 60;
		var n = reset ? 1 : Math.max(1, Math.min(3, Math.ceil(left / 20)));
		var reqs = [];
		for (var i = 0; i < n; i++) {
			reqs.push(api('gwp_rss_translate_now', reset ? { reset: 1 } : { slot: i }).then(function (r) { return r; }, function (e) { return { err: e.message }; }));
		}
		Promise.all(reqs).then(function (res) {
			trBusy = false;
			var ok = res.filter(function (r) { return !r.err; });
			if (!ok.length) { toast('Translation failed: ' + res[0].err); return; }
			var done = 0, remaining = null;
			ok.forEach(function (r) { done += r.done || 0; remaining = remaining === null ? r.remaining : Math.min(remaining, r.remaining); });
			if (cache.tr) { cache.tr.left = remaining; cache.tr.failed = ok[0].failed; cache.tr.error = ok[0].error; }
			if (remaining > 0 && done > 0) { trMsg = '(' + remaining + ' left)'; trRun(false); } else { trMsg = ''; loadInbox(); }
		});
	}

	function trOne(btn) {
		btn.disabled = true;
		btn.textContent = 'Translating…';
		api('gwp_rss_translate_now', { id: btn.getAttribute('data-id') }).then(function (r) {
			if (r.done) { loadInbox(); return; }
			btn.disabled = false;
			btn.textContent = 'Failed' + (r.error ? ': ' + r.error : '') + ' — retry';
		}, function (e) { btn.disabled = false; btn.textContent = 'Failed — retry'; toast(e.message); });
	}

	/* ---------- Proses di latar (Inbox) ---------- */

	var BGKEY = 'gwpc_bg_' + C.host;
	var bg = (function () { try { return JSON.parse(localStorage.getItem(BGKEY) || '{}') || {}; } catch (e) { return {}; } })();
	var bgTimer = null, bgMiss = {};
	function bgSave() { try { localStorage.setItem(BGKEY, JSON.stringify(bg)); } catch (e) {} }
	function bgItems() { return Object.keys(bg).map(function (j) { var x = bg[j]; x.job = j; return x; }); }

	function bgStart(btn) {
		var id = btn.getAttribute('data-id');
		var it = (cache.inbox || []).filter(function (x) { return String(x.id) === String(id); })[0];
		if (!it) { return; }
		// Izin notifikasi diminta saat ketukan pertama (harus dari ketukan pengguna).
		if ('Notification' in window && Notification.permission === 'default') { Notification.requestPermission(); }
		btn.disabled = true;
		btn.innerHTML = '<span class="spin-inline">' + icon('spark', '#fff') + '</span>';
		api('gwp_c_process', { src: 'inbox', id: id, tone: C.tone, length: C.length, ai_opinion: C.opinion ? 1 : '' }).then(function (r) {
			if (r.youtube) {
				cache.inbox = cache.inbox.filter(function (x) { return String(x.id) !== String(id); });
				toast('Queued — the video is being read and written up. The draft appears under Posts.');
				if (currentView() === 'inbox') { viewInbox(); }
				return;
			}
			bg[r.job] = { id: it.id, kind: it.kind, title: it.title, from: it.from, date: it.date, t: Date.now() };
			bgSave();
			if (currentView() === 'inbox') { viewInbox(); }
			bgWatch();
		}, function (e) {
			btn.disabled = false;
			btn.innerHTML = icon('spark', '#fff') + 'Paraphrase';
			toast(e.message);
		});
	}

	function bgWatch() {
		if (bgTimer || !Object.keys(bg).length) { return; }
		bgTimer = setTimeout(bgTick, 4000);
	}

	function bgTick() {
		bgTimer = null;
		var jobs = Object.keys(bg);
		Promise.all(jobs.map(function (j) {
			return api('gwp_poll', { job: j }).then(function (p) {
				bgMiss[j] = 0;
				if (p.status === 'running') {
					if (bg[j]) { bg[j].step = p.step; }
				} else if (p.status === 'error') {
					var t = bg[j] ? bg[j].title : '';
					delete bg[j];
					toast('Failed: ' + t + ' — ' + p.message);
					cache.inbox = null; // item dikembalikan ke Inbox oleh server
				} else {
					var it = bg[j] || {};
					delete bg[j];
					if (cache.inbox) { cache.inbox = cache.inbox.filter(function (x) { return String(x.id) !== String(it.id); }); }
					draftReady(p.data, it.title);
				}
			}, function (e) {
				// Job hilang (kedaluwarsa) atau koneksi putus berkali-kali: lepas dari daftar.
				bgMiss[j] = (bgMiss[j] || 0) + 1;
				if (/tidak ditemukan|kedaluwarsa/i.test(e.message) || bgMiss[j] > 8) {
					var lost = (bg[j] || {}).title || 'a job';
					delete bg[j];
					toast('Lost track of "' + lost + '". Check Posts in a few minutes.');
				}
			});
		})).then(function () {
			bgSave();
			if (currentView() === 'inbox') {
				if (cache.inbox === null) { loadInbox(); } else { viewInbox(); }
			}
			bgWatch();
		});
	}

	function draftReady(d, fallback) {
		var title = (d && d.title) || fallback || 'Draft';
		if (d && d.warn && d.warn.length) { try { sessionStorage.setItem('gwpc_warn_' + d.post_id, JSON.stringify(d.warn)); } catch (e) {} }
		toastAction('Draft ready: ' + title, 'Review', '#review/' + (d ? d.post_id : ''));
		notify('Draft ready', title, d ? d.post_id : 0);
		if (currentView() === 'home') { loadSummary(); }
	}

	function loadInbox() {
		return api('gwp_c_inbox').then(function (l) {
			cache.inbox = l.items || l;
			cache.tr = l.tr || null;
			if (cache.tr && cache.tr.left > 0 && cache.tr.mode === 'open' && !trAuto) { trAuto = true; trRun(false); } // seperti Kotak Masuk desktop
			if (currentView() === 'inbox') { viewInbox(); }
		}, function (e) { toast(e.message); });
	}

	/* ---------- Paraphrase (opsi + progres) ---------- */

	var opts = null;
	function resetOpts() { opts = { tone: C.tone || 'santai', length: C.length || 'sedang', ai_opinion: !!C.opinion, instructions: '' }; }

	function optionBlocks(showSites, src) {
		var tones = [['santai', 'Santai'], ['netral', 'Netral'], ['formal', 'Formal']];
		var lens = [['pendek', 'Short'], ['sedang', 'Medium'], ['panjang', 'Long']];
		var seg = function (key, list) {
			return '<div class="seg">' + list.map(function (t) {
				return '<button class="chip ' + (opts[key] === t[0] ? 'on' : '') + '" data-opt="' + key + '" data-val="' + t[0] + '" aria-pressed="' + (opts[key] === t[0]) + '">' + t[1] + '</button>';
			}).join('') + '</div>';
		};
		var html = '';
		if (showSites) {
			html += '<div class="list" style="gap:8px"><div class="label">Publish to</div><div class="chips"><button class="chip on" aria-pressed="true">' + esc(C.host) + '</button>'
				+ (C.sites || []).map(function (x) { return '<button class="chip" data-act="other-site" data-url="' + esc(siteUrl(x)) + '">' + esc(x.host) + '</button>'; }).join('')
				+ '</div>' + (src === 'inbox' ? '' : '<div class="small muted">Picking another site opens its Console with this source.</div>') + '</div>';
		}
		html += '<div class="list" style="gap:8px"><div class="label">Style</div>' + seg('tone', tones) + '</div>'
			+ '<div class="list" style="gap:8px"><div class="label">Length</div>' + seg('length', lens) + '</div>'
			+ '<div class="card" style="padding:4px 14px"><label class="toggle">AI closing analysis<input type="checkbox" data-opt="ai_opinion" ' + (opts.ai_opinion ? 'checked' : '') + '></label>'
			+ '<div class="toggle" style="color:var(--muted)">SEO title, meta &amp; images<span class="tag t-ok">Always on</span></div></div>'
			+ '<label class="list" style="gap:8px"><span class="label">Extra instructions (optional)</span><textarea data-opt="instructions" placeholder="Misalnya: tonjolkan harga di Indonesia" style="min-height:70px">' + esc(opts.instructions) + '</textarea></label>';
		return html;
	}

	function viewProcess(id) {
		resetOpts();
		var it = (cache.inbox || []).filter(function (x) { return String(x.id) === String(id); })[0];
		if (!it) {
			screen(backTop('Paraphrase', '#inbox'), loading());
			loadInbox().then(function () {
				if ((cache.inbox || []).some(function (x) { return String(x.id) === String(id); })) { viewProcess(id); } else { screen(backTop('Paraphrase', '#inbox'), errorBox('Item ini sudah tidak ada di Inbox.')); }
			});
			return;
		}
		if (it.kind === 'youtube') {
			screen(backTop('Make article', '#inbox'),
				'<div class="card item"><div class="item-top">' + kindTag('youtube') + '<span class="from">' + esc(it.from) + '</span></div><div class="item-title">' + esc(it.title) + '</div></div>'
				+ '<div class="notice ok">The video captions are read and the draft is written in the background (uses the YouTube settings in the plugin). It appears under Posts when done.</div>',
				'<div class="actionbar"><div class="actionbar-inner"><button class="btn primary" data-act="start" data-src="inbox" data-id="' + esc(it.id) + '">' + icon('spark', '#fff') + 'Make article</button></div></div>');
			return;
		}
		screen(backTop('Paraphrase', '#inbox'),
			'<div class="card item"><div class="item-top">' + kindTag(it.kind) + '<span class="from">' + esc(it.from) + '</span></div><div class="item-title">' + esc(it.title) + '</div>' + (it.meta ? '<div class="small muted">' + esc(it.meta) + '</div>' : '') + '</div>'
			+ optionBlocks(true, 'inbox')
			+ '<div class="small muted">Runs on the server. You can close the app — the draft will be waiting under Posts.</div>',
			'<div class="actionbar"><div class="actionbar-inner"><button class="btn primary" data-act="start" data-src="inbox" data-id="' + esc(it.id) + '">' + icon('spark', '#fff') + 'Start paraphrase</button></div></div>');
	}

	var shared = null;
	function viewNew() {
		if (!opts) { resetOpts(); }
		var s = shared || { url: '', text: '', title: '' };
		screen(backTop('New article', '#home'),
			'<label class="list" style="gap:8px"><span class="label">Page URL</span><input type="url" id="n_url" inputmode="url" placeholder="https://…" value="' + esc(s.url) + '"></label>'
			+ '<div class="small muted" style="text-align:center">or</div>'
			+ '<label class="list" style="gap:8px"><span class="label">Paste text (press release)</span><textarea id="n_text" placeholder="Tempel isi rilis di sini">' + esc(s.text) + '</textarea></label>'
			+ optionBlocks(true, 'new'),
			'<div class="actionbar"><div class="actionbar-inner"><button class="btn primary" data-act="start" data-src="new">' + icon('spark', '#fff') + 'Start paraphrase</button></div></div>');
	}

	function startJob(btn) {
		var src = btn.getAttribute('data-src');
		var data = { tone: opts.tone, length: opts.length, ai_opinion: opts.ai_opinion ? 1 : '', instructions: opts.instructions };
		if (src === 'inbox') {
			data.src = 'inbox';
			data.id = btn.getAttribute('data-id');
		} else {
			var url = (document.getElementById('n_url').value || '').trim();
			var text = (document.getElementById('n_text').value || '').trim();
			if (url) { data.src = 'url'; data.url = url; } else if (text) { data.src = 'text'; data.text = text; data.title = shared && shared.title || ''; } else { toast('Isi URL atau tempel teks dulu.'); return; }
		}
		btn.disabled = true;
		btn.textContent = 'Starting…';
		api('gwp_c_process', data).then(function (r) {
			cache.inbox = cache.inbox && data.id ? cache.inbox.filter(function (x) { return String(x.id) !== String(data.id); }) : cache.inbox;
			shared = null;
			if (r.youtube) { toast('Queued. The draft appears under Posts when done.'); go('#home'); loadSummary(); return; }
			go('#job/' + r.job);
		}, function (e) {
			btn.disabled = false;
			btn.innerHTML = icon('spark', '#fff') + 'Start paraphrase';
			toast(e.message);
		});
	}

	function viewJob(job) {
		var started = Date.now();
		var misses = 0;
		var render = function (step, secs) {
			screen(backTop('Paraphrasing', '#home'),
				'<div class="card list"><div class="job"><span class="dot"></span><div class="t" style="white-space:normal">' + esc(step || 'Working…') + '</div><span class="small muted">' + secs + 's</span></div><div class="progress"><i></i></div></div>'
				+ '<div class="small muted">Reading sources, writing, picking images and saving the draft takes 1–5 minutes. You can leave this screen; the job keeps running on ' + esc(C.host) + '.</div>'
				+ '<a class="btn" href="#home">Back to Home</a>');
		};
		render('Starting…', 0);
		(function tick() {
			later(function () {
				if (currentView() !== 'job') { return; }
				api('gwp_poll', { job: job }).then(function (p) {
					misses = 0;
					if (p.status === 'running') {
						render(p.step, p.elapsed || Math.round((Date.now() - started) / 1000));
						tick();
					} else if (p.status === 'error') {
						screen(backTop('Paraphrasing', '#home'), errorBox(p.message) + '<a class="btn" href="#inbox">Back to Inbox</a>');
					} else {
						notify('Draft ready', p.data.title, p.data.post_id);
						if (p.data.warn && p.data.warn.length) { sessionStorage.setItem('gwpc_warn_' + p.data.post_id, JSON.stringify(p.data.warn)); }
						go('#review/' + p.data.post_id);
					}
				}, function (e) {
					if (++misses < 6) { tick(); } else { screen(backTop('Paraphrasing', '#home'), errorBox(e) + '<div class="small muted">The job may still finish on the server — check Posts in a few minutes.</div>'); }
				});
			}, 3000);
		})();
	}

	/* Notifikasi sistem (saat aplikasi di latar); di layar sudah ada toast. Ketuk notifikasi → layar Review. */
	function notify(title, body, pid) {
		if (!('Notification' in window) || Notification.permission !== 'granted' || !document.hidden) { return; }
		var url = C.home + (pid ? '#review/' + pid : '#posts');
		if (navigator.serviceWorker && navigator.serviceWorker.controller) {
			navigator.serviceWorker.ready.then(function (reg) { reg.showNotification(title, { body: body, icon: C.icon, badge: C.icon, tag: 'gwpc-' + (pid || Date.now()), data: { url: url } }); });
		} else {
			try { var n = new Notification(title, { body: body, icon: C.icon }); n.onclick = function () { window.focus(); location.href = url; }; } catch (e) {}
		}
	}

	/* ---------- Review & publish ---------- */

	var rv = null;

	function viewReview(pid) {
		screen(backTop('Review draft', '#posts'), loading());
		api('gwp_c_post', { post_id: pid }).then(function (d) {
			rv = { d: d, title: d.title, featured: d.featured, tags: d.tags };
			renderReview();
		}, function (e) { screen(backTop('Review draft', '#posts'), errorBox(e)); });
	}

	function renderReview() {
		var d = rv.d;
		var st = d.status === 'publish' ? '<span class="tag t-ok">Published</span>' : d.status === 'future' ? '<span class="tag t-blue">Scheduled</span>' : '<span class="tag t-ok">Draft</span>';
		var titles = [d.title].concat(d.alts.filter(function (t) { return t && t !== d.title; }));
		var body = '';
		var warn = [];
		try { warn = JSON.parse(sessionStorage.getItem('gwpc_warn_' + d.id) || '[]'); } catch (e) { warn = []; }
		if (d.embargo) { body += '<div class="notice err"><strong>EMBARGO</strong> until ' + esc(d.embargo.label) + '. Don’t publish before then — Schedule respects it.</div>'; }
		if (d.cek || d.todo) { body += '<div class="notice warn">' + (d.cek ? d.cek + ' claim(s) marked [CEK] ' : '') + (d.cek && d.todo ? 'and ' : '') + (d.todo ? d.todo + ' [TAMBAHKAN] placeholder(s) ' : '') + 'still in the text. Fix them in the editor before publishing.</div>'; }
		if (warn.length) { body += '<div class="notice warn">' + warn.map(esc).join('<br>') + '</div>'; }

		// Tablet landscape: dua kolom (judul & artikel kiri, gambar & SEO kanan). Di HP tetap berurutan.
		body += '<div class="col col-a">';
		body += '<div class="list" style="gap:6px"><div class="label">Pick a title</div><div class="titles">' + titles.map(function (t) {
			return '<button class="title-opt ' + (rv.title === t ? 'on' : '') + '" data-title="' + esc(t) + '">' + esc(t) + ' <small>(' + t.length + ')</small></button>';
		}).join('') + '</div><label class="small muted" for="r_title">Edit title</label><input type="text" id="r_title" value="' + esc(rv.title) + '" aria-label="Title"></div>';

		body += '<div class="card list" style="gap:8px"><div class="row" style="align-items:center"><span class="label" style="flex:1">Article · ' + d.words + ' words</span>'
			+ '<a class="btn small" href="' + esc(d.edit) + '" style="flex:none">Edit text</a></div><div class="small ex-short" style="color:var(--ink2)">' + esc(d.excerpt) + '</div><div class="ex-long" style="color:var(--ink2)">' + esc(d.excerpt_long || d.excerpt) + '</div>'
			+ '<a class="small" href="' + esc(d.preview) + '" target="_blank" rel="noopener" style="color:var(--accent-text);font-weight:600">Preview on site ' + icon('ext') + '</a></div>';

		body += '</div><div class="col col-b">';
		body += '<div class="list" style="gap:6px"><div class="label">Featured image</div>' + (d.images.length ? '<div class="imgs">' + d.images.map(function (im) {
			return '<button class="img-opt ' + (rv.featured === im.id ? 'on' : '') + '" data-img="' + im.id + '" aria-label="Use image ' + im.id + '" aria-pressed="' + (rv.featured === im.id) + '"><img src="' + esc(im.url) + '" alt="" loading="lazy"></button>';
		}).join('') + '</div>' : '<div class="notice warn">No image yet. Add one in the editor.</div>') + '</div>';

		var mlen = (d.meta || '').length;
		body += '<div class="card list" style="gap:8px"><div class="label">SEO</div>'
			+ '<div class="kv"><span>Keyword:</span> ' + esc(d.keyword || '—') + '</div>'
			+ '<div class="kv"><span>Meta:</span> ' + mlen + '/160 characters ' + (mlen >= 120 && mlen <= 160 ? '<span class="tag t-ok">Good</span>' : '<span class="tag t-warn">Check</span>') + '</div>'
			+ (d.cats.length ? '<div class="kv"><span>Category:</span> ' + esc(d.cats.join(', ')) + '</div>' : '')
			+ '<label class="list" style="gap:6px"><span class="kv"><span>Tags (comma separated)</span></span><input type="text" id="r_tags" value="' + esc(rv.tags) + '"></label>'
			+ (d.source ? '<div class="kv"><span>Source:</span> ' + esc(d.source) + '</div>' : '') + '</div>';
		body += '</div>';

		var bar = d.status === 'publish'
			? '<a class="btn primary" href="' + esc(d.link) + '" target="_blank" rel="noopener">View article</a>'
			: '<div class="actionbar-row"><button class="btn" data-act="save" data-do="draft">Save draft</button>'
				+ '<button class="btn" data-act="save" data-do="schedule">' + icon('clock') + 'Masukkan Antrian</button></div>'
				+ '<button class="btn primary" data-act="save" data-do="publish">Publish</button>';
		screen(backTop('Review draft', '#posts', st), body + (d.status === 'publish' ? '' : '<div class="bar-space"></div>'), '<div class="actionbar"><div class="actionbar-inner' + (d.status === 'publish' ? '' : ' two') + '">' + bar + '</div></div>');
	}

	function save(btn, force) {
		var d = rv.d;
		var what = btn.getAttribute('data-do');
		var title = document.getElementById('r_title') ? document.getElementById('r_title').value.trim() : rv.title;
		var tags = document.getElementById('r_tags') ? document.getElementById('r_tags').value : rv.tags;
		if (what === 'publish' && !force && (d.cek || d.todo) && !window.confirm('There are still ' + (d.cek + d.todo) + ' [CEK]/[TAMBAHKAN] marker(s) in the article. Publish anyway?')) { return; }
		if (what === 'publish' && !force && !window.confirm('Publish "' + title + '" now on ' + C.host + '?')) { return; }
		var bars = document.querySelectorAll('.actionbar button');
		bars.forEach(function (b) { b.disabled = true; });
		var unlock = function () { bars.forEach(function (b) { b.disabled = false; }); };
		if (what === 'schedule' && !btn.getAttribute('data-ts')) {
			// Tampilkan dulu waktu acak yang akan dipakai, baru simpan setelah disetujui.
			api('gwp_c_slot', { post_id: d.id }).then(function (sl) {
				unlock();
				if ((d.cek || d.todo) && !window.confirm('There are still ' + (d.cek + d.todo) + ' [CEK]/[TAMBAHKAN] marker(s) in the article. Queue anyway?')) { return; }
				if (!window.confirm('Masukkan "' + title + '" ke antrian?\n\nAkan terbit otomatis: ' + sl.label + '.')) { return; }
				btn.setAttribute('data-ts', sl.ts);
				save(btn, force);
			}, function (e) { unlock(); toast(e.message); });
			return;
		}
		var ts = btn.getAttribute('data-ts') || '';
		btn.removeAttribute('data-ts');
		api('gwp_c_save', { post_id: d.id, do: what, title: title, tags: tags, featured: rv.featured || '', force: force ? 1 : '', ts: ts }).then(function (nd) {
			rv = { d: nd, title: nd.title, featured: nd.featured, tags: nd.tags };
			toast(what === 'publish' ? 'Published.' : what === 'schedule' ? 'Masuk antrian, terbit ' + nd.date + '.' : 'Draft saved.');
			if (what === 'publish' || what === 'schedule') { go('#home'); return; } // selesai: kembali ke Home
			renderReview();
		}, function (e) {
			document.querySelectorAll('.actionbar button').forEach(function (b) { b.disabled = false; });
			if (e.code === 'embargo') {
				if (window.confirm(e.message + '\n\nPublish anyway (break the embargo)?')) { save(btn, true); }
				return;
			}
			toast(e.message);
		});
	}

	/* ---------- Ide Artikel & Content Planner ---------- */

	var tomorrow = (function () { var d = new Date(Date.now() + 86400000); return d.getFullYear() + '-' + ('0' + (d.getMonth() + 1)).slice(-2) + '-' + ('0' + d.getDate()).slice(-2); })();
	var forms = {
		idea: { seed: '', format: 'campur', count: '10', gsc: !!C.gsc, trends: false, geo: C.geo || 'ID', web: true, anime: !!C.anime },
		plan: { start: tomorrow, per: '2', focus: '', gsc: !!C.gsc, trends: true, geo: C.geo || 'ID', web: false, anime: !!C.anime },
		draft: { length: 'sedang', faq: false, extra: '' }
	};
	var ideaCache = null, ideaFilter = 'all', idea = null, planCache, showPlanForm = false;
	var SRC = { gsc: 'SEO', rising: 'Rising', trend: 'Trends', web: 'Web', anime: 'Anime', update: 'Update', ai: 'Idea' };

	function fText(f, k, label, ph, type) {
		return '<label class="list" style="gap:6px"><span class="label">' + label + '</span><input type="' + (type || 'text') + '" data-form="' + f + '" data-k="' + k + '" value="' + esc(forms[f][k]) + '" placeholder="' + esc(ph || '') + '"></label>';
	}
	function fSeg(f, k, label, list) {
		return '<div class="list" style="gap:6px"><span class="label">' + label + '</span><div class="seg">' + list.map(function (x) {
			var on = String(forms[f][k]) === String(x[0]);
			return '<button class="chip ' + (on ? 'on' : '') + '" data-form="' + f + '" data-k="' + k + '" data-val="' + esc(x[0]) + '" aria-pressed="' + on + '">' + esc(x[1]) + '</button>';
		}).join('') + '</div></div>';
	}
	function fSelect(f, k, opts) {
		return '<select data-form="' + f + '" data-k="' + k + '" style="max-width:100%;min-height:40px;border:1px solid var(--line);border-radius:10px;background:var(--card);color:var(--ink);padding:0 8px">' + Object.keys(opts).map(function (v) {
			return '<option value="' + esc(v) + '"' + (String(forms[f][k]) === v ? ' selected' : '') + '>' + esc(opts[v]) + '</option>';
		}).join('') + '</select>';
	}
	function fCheck(f, k, label, disabled, extra) {
		return '<label class="toggle"><span>' + label + (extra || '') + '</span><input type="checkbox" data-form="' + f + '" data-k="' + k + '"' + (forms[f][k] && !disabled ? ' checked' : '') + (disabled ? ' disabled' : '') + '></label>';
	}
	function sources(f) {
		return '<div class="card" style="padding:4px 14px">'
			+ fCheck(f, 'gsc', 'Search Console keywords', !C.gsc, C.gsc ? '' : ' <span class="small muted">(not connected)</span>')
			+ fCheck(f, 'trends', 'Google Trends')
			+ '<div style="padding:0 0 10px"><span class="small muted">Trends region </span>' + fSelect(f, 'geo', C.geos || { ID: 'Indonesia' }) + '</div>'
			+ fCheck(f, 'web', 'Web research <span class="small muted">(small search cost)</span>')
			+ (C.anime ? fCheck(f, 'anime', 'Anime database (Autonime)') : '')
			+ '</div>';
	}
	function b(v) { return v ? 1 : 0; }

	/* Pantau job latar belakang Ide Artikel / Planner. */
	function pollJob(action, nonce, job, onTick, every) {
		return new Promise(function (resolve, reject) {
			var misses = 0, t0 = Date.now();
			(function tick() {
				setTimeout(function () {
					api(action, { job: job }, nonce).then(function (p) {
						misses = 0;
						if (p.status === 'running') { if (onTick) { onTick(Math.round((Date.now() - t0) / 1000)); } tick(); } else if (p.status === 'done') { resolve(p.data); } else if (p.status === 'error') { reject(new Error(p.message)); } else { reject(new Error('Proses tidak ditemukan (sudah lebih dari 1 jam?). Muat ulang daftar.')); }
					}, function (e) { if (++misses < 6) { tick(); } else { reject(e); } });
				}, every || 4000);
			})();
		});
	}

	function evidence(it) {
		var h = '';
		if (it.gsc && it.gsc.imp) { h += '<span class="tag t-ok">' + esc(it.gsc.imp) + ' impr · pos ' + esc(it.gsc.pos) + '</span> '; }
		if (it.trend && it.trend.title) { h += '<span class="tag t-warn">Trend: ' + esc(it.trend.title) + '</span> '; }
		if (it.anime && it.anime.length) { h += '<span class="tag t-youtube">' + esc(it.anime.length === 1 ? it.anime[0].title : it.anime.length + ' anime in DB') + '</span> '; }
		return h;
	}

	function viewIdeas() {
		var fmts = { campur: 'Mixed formats' };
		Object.keys(C.formats || {}).forEach(function (k) { fmts[k] = C.formats[k]; });
		var form = '<details class="card" ' + (ideaCache && ideaCache.items.length ? '' : 'open') + '><summary style="font-weight:600;cursor:pointer;min-height:28px">Find new ideas</summary><div class="list" style="margin-top:12px">'
			+ fText('idea', 'seed', 'Topic / keyword (optional)', 'mis. ' + (C.niche || '').slice(0, 40))
			+ '<div class="list" style="gap:6px"><span class="label">Format</span>' + fSelect('idea', 'format', fmts) + '</div>'
			+ fSeg('idea', 'count', 'How many', [['5', '5'], ['10', '10'], ['15', '15']])
			+ sources('idea')
			+ '<button class="btn primary" data-act="find-ideas">' + icon('spark', '#fff') + 'Find ideas</button><div id="ideas_status"></div></div></details>';
		var chips = [['all', 'All'], ['idea', 'Ideas'], ['outlined', 'Outline ready'], ['ready', 'Drafts ready']].map(function (c) {
			return '<button class="chip ' + (ideaFilter === c[0] ? 'on' : '') + '" data-f="' + c[0] + '">' + c[1] + '</button>';
		}).join('');
		screen('<h1>Article ideas</h1><button class="icon-btn" data-act="ideas-reload" aria-label="Refresh">' + icon('refresh') + '</button>',
			form + '<div class="chips" id="idea_chips">' + chips + '</div><div id="idea_list">' + loading() + '</div>', tabs('ideas', cache.summary && cache.summary.inbox));
		loadIdeas();
		var j = sessionStorage.getItem('gwpc_ideas_job');
		if (j) { watchIdeasJob(j); }
	}

	function loadIdeas() {
		return api('gwp_wr_list', {}, C.nonceW).then(function (d) {
			ideaCache = d;
			if (currentView() === 'ideas') { renderIdeas(); }
			if (currentView() === 'idea' && idea) {
				var fresh = d.items.filter(function (x) { return x.id === idea.id; })[0];
				if (fresh && (fresh.busy !== idea.busy || fresh.status !== idea.status || fresh.post_id !== idea.post_id || fresh.error !== idea.error)) { idea = fresh; renderIdea(); }
			}
			var busy = d.items.some(function (x) { return x.busy; });
			if (busy && (currentView() === 'ideas' || currentView() === 'idea')) { later(loadIdeas, 6000); }
		}, function (e) { var l = document.getElementById('idea_list'); if (l) { l.innerHTML = errorBox(e); } });
	}

	function renderIdeas() {
		var box = document.getElementById('idea_list');
		if (!box || !ideaCache) { return; }
		document.querySelectorAll('#idea_chips .chip').forEach(function (c) { c.classList.toggle('on', c.getAttribute('data-f') === ideaFilter); });
		if (ideaFilter === 'ready') {
			box.innerHTML = ideaCache.ready.length ? '<div class="list cards">' + ideaCache.ready.map(postRow).join('') + '</div>' : '<div class="empty">No drafts waiting.</div>';
			return;
		}
		var list = ideaCache.items.filter(function (x) {
			if (ideaFilter === 'idea') { return !x.outline && !x.post_id; }
			if (ideaFilter === 'outlined') { return x.outline && !x.post_id; }
			return true;
		});
		box.innerHTML = list.length ? '<div class="list cards">' + list.map(function (x) {
			var st = x.busy ? '<span class="tag t-blue">' + (x.busy === 'draft' ? 'Writing draft…' : 'Researching…') + '</span>'
				: x.error ? '<span class="tag t-email">Error</span>'
				: x.post_id ? '<span class="tag t-ok">Draft</span>'
				: x.outline ? '<span class="tag t-ok">Outline ready</span>' : '';
			return '<a class="card item" href="#idea/' + esc(x.id) + '"><div class="item-top"><span class="tag t-rss">' + esc((C.formats || {})[x.format] || x.format) + '</span>' + st + '<span class="from"></span><span>' + esc(x.created.split(' ').slice(0, 2).join(' ')) + '</span></div>'
				+ '<div class="item-title">' + esc(x.title) + '</div>'
				+ (x.kw ? '<div class="small muted">Keyword: ' + esc(x.kw) + '</div>' : '')
				+ (evidence(x) ? '<div>' + evidence(x) + '</div>' : '') + '</a>';
		}).join('') + '</div>' : '<div class="empty">No ideas here yet.</div>';
	}

	function findIdeas(btn) {
		var f = forms.idea;
		if (!f.seed.trim() && !(f.gsc && C.gsc) && !f.trends && !(f.anime && C.anime)) { toast('Isi topik, atau pilih Search Console / Trends / database anime.'); return; }
		btn.disabled = true;
		api('gwp_wr_ideas', { seed: f.seed.trim(), format: f.format, count: f.count, gsc: b(f.gsc && C.gsc), trends: b(f.trends), geo: f.geo, web: b(f.web), anime: b(f.anime && C.anime) }, C.nonceW).then(function (r) {
			sessionStorage.setItem('gwpc_ideas_job', r.job);
			watchIdeasJob(r.job);
		}, function (e) { btn.disabled = false; toast(e.message); });
	}

	function watchIdeasJob(job) {
		var st = function (h) { var el = document.getElementById('ideas_status'); if (el) { el.innerHTML = h; } };
		var btn = document.querySelector('[data-act="find-ideas"]');
		if (btn) { btn.disabled = true; }
		st('<div class="job" style="margin-top:4px"><span class="dot"></span><div class="t">Finding ideas… (1–3 min)</div></div><div class="progress" style="margin-top:8px"><i></i></div>');
		pollJob('gwp_wr_poll', C.nonceW, job, function (s) { st('<div class="job" style="margin-top:4px"><span class="dot"></span><div class="t">Finding ideas… ' + s + 's</div></div><div class="progress" style="margin-top:8px"><i></i></div>'); }).then(function (d) {
			sessionStorage.removeItem('gwpc_ideas_job');
			toast(d.count + ' new ideas.');
			if (btn) { btn.disabled = false; }
			st(d.warn ? '<div class="notice warn">' + esc(d.warn) + '</div>' : '');
			ideaFilter = 'idea';
			var det = document.querySelector('main details');
			if (det && !d.warn) { det.open = false; }
			loadIdeas();
		}, function (e) {
			sessionStorage.removeItem('gwpc_ideas_job');
			if (btn) { btn.disabled = false; }
			st(errorBox(e));
		});
	}

	function viewIdea(id) {
		var found = ideaCache && ideaCache.items.filter(function (x) { return x.id === id; })[0];
		if (!found) {
			screen(backTop('Idea', '#ideas'), loading());
			api('gwp_wr_list', {}, C.nonceW).then(function (d) {
				ideaCache = d;
				if (d.items.some(function (x) { return x.id === id; })) { viewIdea(id); } else { screen(backTop('Idea', '#ideas'), errorBox('Ide ini sudah tidak ada (mungkin sudah jadi draft).') + '<a class="btn" href="#posts">Open Posts</a>'); }
			}, function (e) { screen(backTop('Idea', '#ideas'), errorBox(e)); });
			return;
		}
		idea = found;
		forms.draft = { length: idea.length || 'sedang', faq: !!idea.faq, extra: '' };
		renderIdea();
		if (idea.busy) { later(loadIdeas, 5000); }
	}

	function renderIdea() {
		var x = idea;
		var body = '';
		if (x.error) { body += errorBox(x.error); }
		body += '<div class="list" style="gap:6px"><div class="item-top"><span class="tag t-rss">' + esc((C.formats || {})[x.format] || x.format) + '</span>' + (x.seed ? '<span class="from">' + esc(x.seed) + '</span>' : '') + '</div>'
			+ '<input type="text" id="i_title" value="' + esc(x.title) + '" aria-label="Title"></div>';
		body += '<div class="card list" style="gap:6px">'
			+ (x.kw ? '<div class="kv"><span>Keyword:</span> ' + esc(x.kw) + '</div>' : '')
			+ (x.angle ? '<div class="kv"><span>Angle:</span> ' + esc(x.angle) + '</div>' : '')
			+ (evidence(x) ? '<div>' + evidence(x) + '</div>' : '')
			+ (x.from ? '<div class="kv"><span>Update of:</span> <a href="' + esc(x.from.url) + '" target="_blank" rel="noopener">' + esc(x.from.title) + '</a></div>' : '')
			+ '</div>';
		if (x.similar && x.similar.length) {
			body += '<div class="notice warn"><strong>Similar articles already on the site:</strong><br>' + x.similar.slice(0, 4).map(function (s) { return esc(s.title || s); }).join('<br>') + '</div>';
		}
		var bar = '';
		if (x.busy) {
			body += '<div class="card list"><div class="job"><span class="dot"></span><div class="t" style="white-space:normal">' + (x.busy === 'draft' ? 'Writing the draft, adding images & links… (2–6 min)' : 'Researching on the web & building the outline… (1–3 min)') + '</div></div><div class="progress"><i></i></div><div class="small muted">Runs on the server — you can leave this screen.</div></div>';
		} else if (x.post_id) {
			body += '<div class="notice ok">This idea is now a draft' + (x.post_st ? ' (' + esc(x.post_st) + ')' : '') + '.</div>';
			bar = '<a class="btn primary" href="#review/' + x.post_id + '">Review draft</a>';
		} else if (x.outline) {
			body += '<label class="list" style="gap:6px"><span class="label">Outline (editable)</span><textarea id="i_outline" style="min-height:280px;font-size:14px">' + esc(x.outline) + '</textarea></label>'
				+ (x.sources && x.sources.length ? '<div class="small muted">' + x.sources.length + ' web sources researched.</div>' : '')
				+ fSeg('draft', 'length', 'Length', [['pendek', 'Short'], ['sedang', 'Medium'], ['panjang', 'Long']])
				+ '<div class="card" style="padding:4px 14px">' + fCheck('draft', 'faq', 'Include FAQ section') + '</div>'
				+ fText('draft', 'extra', 'Extra instructions (optional)', 'mis. fokus untuk pemula');
			bar = '<button class="btn" data-act="idea-outline">Re-research</button><button class="btn primary wide" data-act="idea-draft">' + icon('spark', '#fff') + 'Write draft</button>';
		} else {
			body += fText('draft', 'extra', 'Notes for the AI (optional)', 'mis. fokus untuk pemula')
				+ '<div class="small muted">The AI searches the web for facts, then builds an outline you can edit before the draft is written.</div>';
			bar = '<button class="btn primary" data-act="idea-outline">' + icon('spark', '#fff') + 'Research &amp; outline</button>';
		}
		screen(backTop('Idea', '#ideas', '<button class="icon-btn bare" data-act="idea-del" aria-label="Delete idea"><svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="M3 6h18M8 6V4h8v2M6 6l1 14h10l1-14"/></svg></button>'), body,
			bar ? '<div class="actionbar"><div class="actionbar-inner">' + bar + '</div></div>' : '');
	}

	function ideaJob(op) {
		var x = idea;
		var data = { id: x.id, extra: forms.draft.extra || '' };
		if (op === 'draft') {
			var ta = document.getElementById('i_outline');
			data.outline = ta ? ta.value : x.outline;
			data.length = forms.draft.length;
			data.faq = forms.draft.faq ? '1' : '0';
		}
		document.querySelectorAll('.actionbar button').forEach(function (bt) { bt.disabled = true; });
		api('gwp_wr_' + op, data, C.nonceW).then(function (r) {
			x.busy = op;
			x.error = '';
			if (currentView() === 'idea' && idea === x) { renderIdea(); }
			pollJob('gwp_wr_poll', C.nonceW, r.job).then(function (d) {
				if (op === 'draft' && d && d.post_id) {
					notify('Draft ready', d.title, d.post_id);
					if (currentView() === 'idea' && idea && idea.id === x.id) { go('#review/' + d.post_id); } else { toast('Draft ready: ' + d.title); }
					return;
				}
				return api('gwp_wr_list', {}, C.nonceW).then(function (l) {
					ideaCache = l;
					var fresh = l.items.filter(function (y) { return y.id === x.id; })[0];
					if (fresh && currentView() === 'idea' && idea && idea.id === x.id) { idea = fresh; renderIdea(); }
				});
			}, function (e) {
				x.busy = '';
				x.error = e.message;
				if (currentView() === 'idea' && idea === x) { renderIdea(); } else { toast(e.message); }
			});
		}, function (e) {
			document.querySelectorAll('.actionbar button').forEach(function (bt) { bt.disabled = false; });
			toast(e.message);
		});
	}

	/* Content Planner */

	function viewPlan() {
		screen('<h1>Content planner</h1><button class="icon-btn" data-act="plan-reload" aria-label="Refresh">' + icon('refresh') + '</button>', loading(), tabs('plan', cache.summary && cache.summary.inbox));
		api('gwp_c_plan').then(function (p) { planCache = p; renderPlan(); }, function (e) { document.querySelector('main').innerHTML = errorBox(e); });
		var j = sessionStorage.getItem('gwpc_plan_job');
		if (j) { watchPlanJob(j); }
	}

	function planForm() {
		return '<div class="card list">' + '<div class="label">New 7-day plan</div>'
			+ fText('plan', 'start', 'Start date', '', 'date')
			+ fSeg('plan', 'per', 'Articles per day', [['1', '1'], ['2', '2'], ['3', '3'], ['4', '4'], ['5', '5']])
			+ fText('plan', 'focus', 'Focus this week (optional)', 'mis. anime musim dingin, liburan akhir tahun')
			+ sources('plan')
			+ '<button class="btn primary" data-act="plan-start">' + icon('spark', '#fff') + 'Create 7-day plan</button><div id="plan_status"></div>'
			+ '<div class="small muted">Replaces the current plan (the old one is archived for the SEO report).</div></div>';
	}

	function renderPlan() {
		var main = document.querySelector('main');
		if (!main || currentView() !== 'plan') { return; }
		var p = planCache;
		var items = p && p.items ? Object.keys(p.items).map(function (k) { return p.items[k]; }) : [];
		if (!items.length) { main.innerHTML = planForm(); return; }
		var cnt = {}, pending = 0, st = { published: 0, scheduled: 0, drafted: 0 };
		items.forEach(function (it) {
			cnt[it.type] = (cnt[it.type] || 0) + 1;
			if (it.status === 'plan' && it.type !== 'update') { pending++; }
			if (st[it.status] !== undefined) { st[it.status]++; }
		});
		var h = '<div class="card list" style="gap:8px"><div style="font-weight:700">' + esc(p.days[0].label) + ' – ' + esc(p.days[6].label) + '</div>'
			+ '<div>' + Object.keys(C.types || {}).map(function (t) { return '<span class="tag ' + typeCls(t) + '">' + esc(C.types[t]) + ': ' + (cnt[t] || 0) + '</span>'; }).join(' ') + '</div>'
			+ (st.published + st.scheduled + st.drafted ? '<div class="small">Progress: <b>' + st.published + '</b> published · <b>' + st.scheduled + '</b> scheduled · <b>' + st.drafted + '</b> draft</div>' : '')
			+ (p.summary ? '<div class="small muted">' + esc(p.summary) + '</div>' : '')
			+ '<div class="row">' + (pending ? '<button class="btn small primary" data-act="plan-send-all">Send ' + pending + ' to Ideas</button>' : '') + '<button class="btn small" data-act="plan-new">' + (showPlanForm ? 'Hide form' : 'New plan') + '</button></div></div>';
		if (p.warn) { h += '<div class="notice warn">' + esc(p.warn) + '</div>'; }
		if (showPlanForm) { h += planForm(); }
		p.days.forEach(function (d) {
			var day = items.filter(function (it) { return it.date === d.date; }).sort(function (a, c) { return a.seq - c.seq; });
			if (!day.length) { return; }
			h += '<div class="label" style="margin-top:4px">' + esc(d.label) + '</div><div class="list cards">' + day.map(planCard).join('') + '</div>';
		});
		main.innerHTML = h;
	}

	function typeCls(t) { return { evergreen: 't-ok', timely: 't-warn', update: 't-blue' }[t] || 't-blue'; }

	function planCard(it) {
		var cat = it.cat && C.cats && C.cats[it.cat] ? C.cats[it.cat] : '';
		var act = '';
		if (it.type === 'update') {
			act = it.edit_url ? '<a class="btn small" href="' + esc(it.edit_url) + '">Edit old article</a>' : '';
		} else if (it.status === 'plan') {
			act = '<button class="btn small" data-act="plan-del" data-id="' + esc(it.id) + '">Remove</button><button class="btn small primary grow" data-act="plan-send" data-id="' + esc(it.id) + '">→ Ideas</button>';
		} else if (it.status === 'sent') {
			act = '<a class="btn small" href="#idea/' + esc(it.idea_id) + '">Open idea (outline → draft)</a>';
		} else if (it.status === 'published') {
			act = '<span class="tag t-ok">Published ' + esc(it.post_date || '') + '</span>' + (it.post_url ? ' <a class="btn small" href="' + esc(it.post_url) + '" target="_blank" rel="noopener">View</a>' : '');
		} else if (it.status === 'scheduled') {
			act = '<span class="tag t-blue">Scheduled ' + esc(it.post_date || '') + '</span>' + (it.post_id ? ' <a class="btn small" href="#review/' + it.post_id + '">Review</a>' : '');
		} else if (it.status === 'trashed') {
			act = '<span class="tag t-email">Draft deleted</span>';
		} else {
			act = it.post_id ? '<a class="btn small primary" href="#review/' + it.post_id + '">Review draft</a>' : '<span class="tag t-ok">Draft</span>';
		}
		return '<div class="card item"><div class="item-top"><span class="tag ' + typeCls(it.type) + '">' + esc((C.types || {})[it.type] || it.type) + '</span><span class="tag t-rss">' + esc((C.formats || {})[it.format] || it.format) + '</span><span class="from">' + esc(SRC[it.source] || it.source) + '</span></div>'
			+ '<div class="item-title">' + esc(it.title) + '</div>'
			+ ((it.kw || cat) ? '<div class="small muted">' + (it.kw ? 'Keyword: ' + esc(it.kw) : '') + (it.kw && cat ? ' · ' : '') + esc(cat) + '</div>' : '')
			+ (it.reason ? '<div class="small" style="color:var(--ink2)">' + esc(it.reason) + '</div>' : '')
			+ (evidence(it) ? '<div>' + evidence(it) + '</div>' : '')
			+ (act ? '<div class="row" style="align-items:center;flex-wrap:wrap">' + act + '</div>' : '') + '</div>';
	}

	function startPlan(btn) {
		var f = forms.plan;
		btn.disabled = true;
		api('gwp_plan_start', { start: f.start, per: f.per, focus: f.focus.trim(), gsc: b(f.gsc && C.gsc), trends: b(f.trends), geo: f.geo, web: b(f.web), anime: b(f.anime && C.anime) }, C.nonceP).then(function (r) {
			sessionStorage.setItem('gwpc_plan_job', r.job);
			watchPlanJob(r.job);
		}, function (e) { btn.disabled = false; toast(e.message); });
	}

	function watchPlanJob(job) {
		var st = function (h) { var el = document.getElementById('plan_status'); if (el) { el.innerHTML = h; } else if (currentView() === 'plan' && document.querySelector('main')) { /* form belum tampil */ } };
		var bar = function (s) { return '<div class="job" style="margin-top:4px"><span class="dot"></span><div class="t">Planning the week… ' + (s ? s + 's' : '(1–4 min)') + '</div></div><div class="progress" style="margin-top:8px"><i></i></div>'; };
		var btn = document.querySelector('[data-act="plan-start"]');
		if (btn) { btn.disabled = true; }
		st(bar(0));
		pollJob('gwp_plan_poll', C.nonceP, job, function (s) { st(bar(s)); }, 5000).then(function (p) {
			sessionStorage.removeItem('gwpc_plan_job');
			planCache = p;
			showPlanForm = false;
			toast('Plan ready.');
			renderPlan();
		}, function (e) {
			sessionStorage.removeItem('gwpc_plan_job');
			if (btn) { btn.disabled = false; }
			st(errorBox(e));
		});
	}

	function handleIdeaAct(act, el) {
		if (act === 'find-ideas') { findIdeas(el); } else if (act === 'ideas-reload') { loadIdeas(); } else if (act === 'idea-outline') { ideaJob('outline'); } else if (act === 'idea-draft') { ideaJob('draft'); } else if (act === 'idea-del') {
			if (!window.confirm('Delete this idea?')) { return true; }
			api('gwp_wr_delete', { id: idea.id }, C.nonceW).then(function () { ideaCache = null; go('#ideas'); }, function (e) { toast(e.message); });
		} else if (act === 'plan-reload') { viewPlan(); } else if (act === 'plan-new') { showPlanForm = !showPlanForm; renderPlan(); } else if (act === 'plan-start') { startPlan(el); } else if (act === 'plan-send' || act === 'plan-del') {
			el.disabled = true;
			api(act === 'plan-send' ? 'gwp_plan_send' : 'gwp_plan_remove', { id: el.getAttribute('data-id') }, C.nonceP).then(function (p) { planCache = p; renderPlan(); if (act === 'plan-send') { toast('Sent to Ideas.'); } }, function (e) { el.disabled = false; toast(e.message); });
		} else if (act === 'plan-send-all') {
			el.disabled = true;
			api('gwp_plan_send_all', {}, C.nonceP).then(function (r) { planCache = r.plan; toast(r.count + ' sent to Ideas.'); renderPlan(); }, function (e) { el.disabled = false; toast(e.message); });
		} else { return false; }
		return true;
	}

	/* ---------- Posts & Sites ---------- */

	function viewPosts() {
		screen('<h1>Posts</h1><a class="icon-btn" href="' + esc(C.admin) + 'edit.php" aria-label="Open posts in WordPress">' + icon('ext') + '</a>', loading(), tabs('posts', cache.summary && cache.summary.inbox));
		api('gwp_c_posts').then(function (l) {
			if (currentView() !== 'posts') { return; }
			document.querySelector('main').innerHTML = l.length ? '<div class="label">Drafts &amp; scheduled</div><div class="list cards">' + l.map(postRow).join('') + '</div>' : '<div class="empty">No drafts yet.</div>';
		}, function (e) { document.querySelector('main').innerHTML = errorBox(e); });
	}

	function viewSites() {
		var list = (C.sites || []).map(function (x) {
			return '<a class="card post-row" href="' + esc(siteUrl(x)) + '">' + siteDot(x.host) + '<div class="t" style="flex:1">' + esc(x.host) + '</div>' + icon('ext') + '</a>';
		}).join('');
		screen('<h1>Sites</h1>',
			'<div class="card post-row">' + siteDot(C.host, C.logo) + '<div style="flex:1"><div class="t">' + esc(C.host) + '</div><div class="small muted">This site · v' + esc(C.version) + '</div></div><a class="btn small" href="' + esc(C.admin) + '" style="flex:none">WP Admin</a></div>'
			+ (list ? '<div class="list">' + list + '</div>' : '')
			+ '<div class="list" style="gap:8px"><span class="label">Appearance</span>' + themeSeg() + '</div>'
			+ '<label class="list" style="gap:8px"><span class="label">Other sites with this plugin</span><textarea id="s_sites" placeholder="ryokotomo.com&#10;todaykpop.com" style="min-height:90px">' + esc((C.sites || []).map(function (x) { return x.host; }).join('\n')) + '</textarea></label>'
			+ '<button class="btn" data-act="save-sites">Save list</button>'
			+ '<div class="small muted">Each site has its own Console (log in once per site). Install each one from Chrome’s menu → Add to Home screen, then they show up in Android’s Share menu too.</div>'
			+ ('Notification' in window && Notification.permission === 'default' ? '<button class="btn small" data-act="notif">Allow notifications</button>' : ''),
			tabs('', cache.summary && cache.summary.inbox));
	}

	function siteSheet() {
		var bg = document.createElement('div');
		bg.className = 'sheet-bg';
		bg.innerHTML = '<div class="sheet" role="dialog" aria-label="Switch site"><div class="label">Switch site</div>'
			+ '<a href="#home">' + siteDot(C.host, C.logo) + esc(C.host) + ' <span class="tag t-ok">current</span></a>'
			+ (C.sites || []).map(function (x) { return '<a href="' + esc(siteUrl(x)) + '">' + siteDot(x.host) + esc(x.host) + '</a>'; }).join('')
			+ '<a href="#sites" class="muted">Manage sites…</a>'
			+ '<div class="label" style="margin-top:6px">Appearance</div>' + themeSeg() + '</div>';
		bg.addEventListener('click', function (e) { if (e.target === bg || e.target.closest('a')) { bg.remove(); } });
		document.body.appendChild(bg);
	}

	/* ---------- Rute & event ---------- */

	function currentView() { return (location.hash.replace(/^#/, '').split('/')[0]) || 'home'; }

	function route() {
		clearTimers();
		var parts = location.hash.replace(/^#/, '').split('/');
		var v = parts[0] || 'home';
		var arg = decodeURIComponent(parts.slice(1).join('/'));
		if (v === 'ideas') { viewIdeas(); return; }
		if (v === 'idea') { viewIdea(arg); return; }
		if (v === 'plan') { viewPlan(); return; }
		if (v === 'home') { viewHome(); loadSummary(); } else if (v === 'inbox') { viewInbox(); loadInbox(); } else if (v === 'process') { viewProcess(arg); } else if (v === 'new') { viewNew(); } else if (v === 'job') { viewJob(arg); } else if (v === 'review') { viewReview(arg); } else if (v === 'posts') { viewPosts(); } else if (v === 'sites') { viewSites(); } else { go('#home'); }
	}

	document.addEventListener('click', function (e) {
		var el = e.target.closest('[data-act],[data-filter],[data-feed],[data-opt],[data-title],[data-img],[data-f],[data-form]');
		if (!el) { return; }
		if (el.hasAttribute('data-filter')) { inboxFilter = el.getAttribute('data-filter'); inboxFeed = ''; lastScreen = ''; viewInbox(); return; }
		if (el.hasAttribute('data-feed')) { inboxFeed = el.getAttribute('data-feed'); lastScreen = ''; viewInbox(); return; }
		if (el.hasAttribute('data-f')) { ideaFilter = el.getAttribute('data-f'); renderIdeas(); return; }
		if (el.hasAttribute('data-form')) {
			var form = el.getAttribute('data-form');
			if (el.tagName === 'BUTTON') {
				forms[form][el.getAttribute('data-k')] = el.getAttribute('data-val');
				el.parentNode.querySelectorAll('.chip').forEach(function (c) { c.classList.toggle('on', c === el); c.setAttribute('aria-pressed', c === el); });
			}
			return;
		}
		if (el.hasAttribute('data-opt') && el.tagName === 'BUTTON') {
			opts[el.getAttribute('data-opt')] = el.getAttribute('data-val');
			el.parentNode.querySelectorAll('.chip').forEach(function (c) { c.classList.toggle('on', c === el); c.setAttribute('aria-pressed', c === el); });
			return;
		}
		if (el.hasAttribute('data-title')) {
			rv.title = el.getAttribute('data-title');
			document.getElementById('r_title').value = rv.title;
			document.querySelectorAll('.title-opt').forEach(function (b) { b.classList.toggle('on', b === el); });
			return;
		}
		if (el.hasAttribute('data-img')) {
			rv.featured = parseInt(el.getAttribute('data-img'), 10);
			document.querySelectorAll('.img-opt').forEach(function (b) { b.classList.toggle('on', b === el); b.setAttribute('aria-pressed', b === el); });
			return;
		}
		var act = el.getAttribute('data-act');
		if (handleIdeaAct(act, el)) { return; }
		if (act === 'theme') {
			setTheme(el.getAttribute('data-val'));
			el.parentNode.querySelectorAll('.chip').forEach(function (c) { c.classList.toggle('on', c === el); c.setAttribute('aria-pressed', c === el); });
			return;
		}
		if (act === 'sites') { siteSheet(); } else if (act === 'reload') {
			if (currentView() === 'inbox') { cache.inbox = null; trAuto = false; trRounds = 0; viewInbox(); loadInbox(); } else { loadSummary(); }
		} else if (act === 'skip') {
			var id = el.getAttribute('data-id');
			var card = el.closest('.card');
			card.style.opacity = '.4';
			api('gwp_c_dismiss', { id: id }).then(function () {
				cache.inbox = cache.inbox.filter(function (x) { return String(x.id) !== String(id); });
				viewInbox();
			}, function (er) { card.style.opacity = ''; toast(er.message); });
		} else if (act === 'tr-all') { trRounds = 0; trRun(false); } else if (act === 'tr-retry') { trRounds = 0; trRun(true); } else if (act === 'tr-one') { trOne(el); } else if (act === 'bg-start') { bgStart(el); } else if (act === 'start') { startJob(el); } else if (act === 'save') { save(el, false); } else if (act === 'other-site') {
			var u = new URL(el.getAttribute('data-url'));
			var nu = document.getElementById('n_url'), nt = document.getElementById('n_text');
			if (nu && nu.value.trim()) { u.searchParams.set('url', nu.value.trim()); }
			if (nt && nt.value.trim()) { u.searchParams.set('text', nt.value.trim().slice(0, 6000)); }
			location.href = u.toString();
		} else if (act === 'save-sites') {
			var lines = document.getElementById('s_sites').value.split(/\s*\n\s*/).filter(Boolean);
			api('gwp_c_sites', { sites: JSON.stringify(lines) }).then(function (l) { C.sites = l; toast('Saved.'); viewSites(); }, function (er) { toast(er.message); });
		} else if (act === 'install' && installEvt) {
			installEvt.prompt();
			installEvt = null;
		} else if (act === 'notif') {
			Notification.requestPermission().then(function () { viewSites(); });
		}
	});

	document.addEventListener('change', function (e) {
		var el = e.target;
		if (el.getAttribute && el.getAttribute('data-opt') === 'ai_opinion') { opts.ai_opinion = el.checked; }
		if (el.getAttribute && el.getAttribute('data-form')) { forms[el.getAttribute('data-form')][el.getAttribute('data-k')] = el.type === 'checkbox' ? el.checked : el.value; }
		if (el.id === 'i_outline' && idea) { idea.outline = el.value; api('gwp_wr_save', { id: idea.id, outline: el.value }, C.nonceW).catch(function () {}); }
		if (el.id === 'i_title' && idea && el.value.trim() && el.value.trim() !== idea.title) { idea.title = el.value.trim(); api('gwp_wr_save', { id: idea.id, title: idea.title }, C.nonceW).catch(function () {}); }
	});
	document.addEventListener('input', function (e) {
		var el = e.target;
		if (el.getAttribute && el.getAttribute('data-opt') === 'instructions') { opts.instructions = el.value; }
		if (el.id === 'r_title' && rv) { rv.title = el.value; }
		if (el.id === 'r_tags' && rv) { rv.tags = el.value; }
		if (el.getAttribute && el.getAttribute('data-form') && el.type !== 'checkbox' && el.tagName !== 'SELECT') { forms[el.getAttribute('data-form')][el.getAttribute('data-k')] = el.value; }
	});

	window.addEventListener('hashchange', route);
	applyTheme(theme());
	if (window.matchMedia) {
		var mq = matchMedia('(prefers-color-scheme: dark)');
		var onMq = function () { if (theme() === 'auto') { applyTheme('auto'); } };
		if (mq.addEventListener) { mq.addEventListener('change', onMq); } else if (mq.addListener) { mq.addListener(onMq); }
	}
	window.addEventListener('beforeinstallprompt', function (e) { e.preventDefault(); installEvt = e; if (currentView() === 'home') { viewHome(); } });
	document.addEventListener('visibilitychange', function () { if (!document.hidden && currentView() === 'home') { loadSummary(); } });

	if ('serviceWorker' in navigator && C.sw) {
		navigator.serviceWorker.register(C.sw, { scope: C.scope }).catch(function () {});
	}
	C.icon = (document.querySelector('link[rel=icon]') || {}).href;

	// Datang dari Console situs lain: gabungkan daftar situsnya (tanpa situs ini sendiri) lalu simpan.
	if (C.incoming && C.incoming.length) {
		var have = (C.sites || []).map(function (x) { return x.host; });
		var merged = have.slice();
		C.incoming.forEach(function (h) {
			h = String(h).toLowerCase().replace(/^https?:\/\//, '').replace(/^www\./, '').replace(/\/.*$/, '');
			if (h && h !== C.host && merged.indexOf(h) < 0) { merged.push(h); }
		});
		if (merged.length !== have.length) {
			api('gwp_c_sites', { sites: JSON.stringify(merged) }).then(function (l) { C.sites = l; if (currentView() === 'home') { viewHome(); } }, function () {});
		}
		var cu = new URL(location.href);
		cu.searchParams.delete('gwpc_sites');
		history.replaceState(null, '', cu.pathname + cu.search + location.hash);
	}

	// Dibuka dari menu "Bagikan" Android: link biasanya ada di "text", bukan "url".
	var sh = C.share || {};
	if (sh.url || sh.text) {
		var u = sh.url || ((sh.text || '').match(/https?:\/\/\S+/) || [''])[0];
		var onlyUrl = u && (sh.text || '').replace(u, '').trim().length < 200;
		shared = { url: u, text: onlyUrl ? '' : sh.text, title: sh.title || '' };
		history.replaceState(null, '', C.home + '#new');
	}
	route();
	bgWatch(); // lanjutkan memantau proses yang berjalan sebelum aplikasi ditutup
	document.addEventListener('visibilitychange', function () { if (!document.hidden) { bgWatch(); } });
})();

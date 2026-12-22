/* global jQuery, GWPW */
(function ($) {
	'use strict';

	var items = [];
	var ready = []; // draft yang sudah selesai ditulis (tab "Draft siap")
	var filter = /[?&]tab=ready\b/.test(location.search) ? 'ready' : 'all';
	var polling = {}; // id ide → job

	function post(action, data) {
		return $.ajax({
			url: GWPW.ajax,
			method: 'POST',
			timeout: 120000,
			data: $.extend({ action: action, nonce: GWPW.nonce }, data || {})
		}).then(function (res) {
			if (res && res.success) { return res.data; }
			return $.Deferred().reject({ message: (res && res.data && res.data.message) || 'Terjadi kesalahan.' }).promise();
		}, function (xhr) {
			var m = (xhr.responseJSON && xhr.responseJSON.data && xhr.responseJSON.data.message) || ('Permintaan gagal (' + (xhr.status || 'jaringan') + ').');
			return $.Deferred().reject({ message: m }).promise();
		});
	}

	/** Jalankan proses latar belakang lalu pantau sampai selesai. */
	function runJob(action, data, onTick) {
		var d = $.Deferred();
		var started = Date.now();
		var misses = 0;
		post(action, data).then(function (r) {
			(function tick() {
				setTimeout(function () {
					post('gwp_wr_poll', { job: r.job }).then(function (p) {
						misses = 0;
						if (p.status === 'running') {
							if (onTick) { onTick(Math.round((Date.now() - started) / 1000)); }
							if (Date.now() - started > 12 * 60 * 1000) { d.reject({ message: 'Proses terlalu lama (>12 menit).' }); return; }
							tick();
						} else if (p.status === 'done') {
							d.resolve(p.data || {});
						} else if (p.status === 'lost') {
							d.reject({ message: 'Status proses hilang. Muat ulang halaman.' });
						} else {
							d.reject({ message: p.message || 'Gagal.' });
						}
					}, function (e) {
						if (++misses < 5) { tick(); } else { d.reject(e); }
					});
				}, 3000);
			})();
		}, d.reject);
		return d.promise();
	}

	function esc(s) { return $('<div>').text(s == null ? '' : String(s)).html(); }

	function status(html, cls) {
		$('#gwp_wr_status').attr('class', 'gwp-wr-status' + (cls ? ' is-' + cls : '')).html(html || '');
	}

	var STATUS_LABEL = { idea: 'Ide', outlined: 'Outline siap', drafted: 'Draft dibuat' };
	var BUSY_LABEL = { outline: 'Riset web & menyusun outline… (berjalan di server, boleh tinggalkan halaman ini)', draft: 'Menulis draft… (berjalan di server, boleh tinggalkan halaman ini)', queued: 'Dalam antrian' };

	function load() {
		return post('gwp_wr_list').then(function (d) {
			items = d.items || [];
			ready = d.ready || [];
			readyCount(d.unseen);
			render();
			// Proses yang masih berjalan (mis. setelah halaman dimuat ulang): pantau daftarnya.
			if (items.some(function (x) { return x.busy && !polling[x.id]; })) {
				setTimeout(load, 5000);
			}
		}, function (e) {
			$('#gwp_wr_list').html('<p class="gwp-wr-err">' + esc(e.message) + '</p>');
		});
	}

	// Saring & urutkan berdasarkan data Search Console (impresi, posisi rata-rata).
	function num(sel) { var v = $.trim($(sel).val()); return v === '' ? null : parseFloat(v.replace(',', '.')); }
	function metricActive() {
		return num('#gwp_wr_imp_min') !== null || num('#gwp_wr_pos_min') !== null || num('#gwp_wr_pos_max') !== null || $('#gwp_wr_gsc_only').is(':checked');
	}
	function metricOk(x) {
		var g = x.gsc && x.gsc.imp ? x.gsc : null;
		var imin = num('#gwp_wr_imp_min'), pmin = num('#gwp_wr_pos_min'), pmax = num('#gwp_wr_pos_max');
		if (!g) { return !(imin !== null || pmin !== null || pmax !== null || $('#gwp_wr_gsc_only').is(':checked')); }
		var imp = Number(g.imp) || 0, pos = Number(g.pos) || 0;
		if (imin !== null && imp < imin) { return false; }
		if (pmin !== null && pos < pmin) { return false; }
		if (pmax !== null && pos > pmax) { return false; }
		return true;
	}
	function sortList(list) {
		var mode = $('#gwp_wr_sort').val() || 'new';
		if (mode === 'new') { return list; }
		var imp = function (x) { return x.gsc && x.gsc.imp ? Number(x.gsc.imp) : -1; };
		var pos = function (x) { return x.gsc && x.gsc.pos ? Number(x.gsc.pos) : 999; };
		return list.slice().sort(function (a, b) {
			if (mode === 'imp') { return imp(b) - imp(a); }
			if (mode === 'pos') { return pos(a) - pos(b); }
			var na = pos(a) >= 8 && pos(a) <= 20, nb = pos(b) >= 8 && pos(b) <= 20; // near: halaman 2 dulu, lalu impresi
			return (nb - na) || (imp(b) - imp(a));
		});
	}
	function saveMetric() {
		try { localStorage.setItem('gwp_wr_metric', JSON.stringify({ i: $('#gwp_wr_imp_min').val(), a: $('#gwp_wr_pos_min').val(), b: $('#gwp_wr_pos_max').val(), g: $('#gwp_wr_gsc_only').is(':checked'), s: $('#gwp_wr_sort').val() })); } catch (e) {}
	}
	(function loadMetric() {
		try {
			var m = JSON.parse(localStorage.getItem('gwp_wr_metric') || 'null');
			if (m) { $('#gwp_wr_imp_min').val(m.i || ''); $('#gwp_wr_pos_min').val(m.a || ''); $('#gwp_wr_pos_max').val(m.b || ''); $('#gwp_wr_gsc_only').prop('checked', !!m.g); $('#gwp_wr_sort').val(m.s || 'new'); }
		} catch (e) {}
	})();
	$('.gwp-wr-metric').on('input change', 'input, select', function () { saveMetric(); render(); });
	$('.gwp-wr-metric').on('click', '[data-p]', function () {
		var p = $(this).data('p');
		$('#gwp_wr_imp_min, #gwp_wr_pos_min, #gwp_wr_pos_max').val('');
		$('#gwp_wr_gsc_only').prop('checked', false);
		if (p === 'near') { $('#gwp_wr_pos_min').val(8); $('#gwp_wr_pos_max').val(20); $('#gwp_wr_sort').val('imp'); }
		if (p === 'big') { $('#gwp_wr_imp_min').val(100); $('#gwp_wr_sort').val('imp'); }
		if (p === 'reset') { $('#gwp_wr_sort').val('new'); }
		saveMetric(); render();
	});

	// Dibuka dari Peluang SEO ("💡 Ide artikel baru"): tampilkan hanya ide dari artikel itu.
	var batch = (window.location.search.match(/[?&]batch=([^&]+)/) || [])[1] || '';
	batch = batch ? decodeURIComponent(batch) : '';

	function batchBar() {
		$('#gwp_wr_batch').remove();
		if (!batch) { return; }
		var mine = items.filter(function (x) { return x.batch === batch; });
		var from = mine.length && mine[0].from ? mine[0].from : null;
		var $b = $('<div id="gwp_wr_batch" class="notice notice-info inline gwp-wr-batch">');
		var $p = $('<p>').append(document.createTextNode('💡 ' + mine.length + ' ide dari Peluang SEO'));
		if (from) { $p.append(document.createTextNode(' untuk artikel ')).append($('<a target="_blank" rel="noopener">').attr('href', from.url).text(from.title)); }
		$p.append(document.createTextNode('. Artikel baru ini melengkapi artikel lama; tautkan keduanya saat menulis. '));
		$p.append($('<a href="#">Tampilkan semua ide</a>').on('click', function (e) {
			e.preventDefault();
			batch = '';
			if (window.history && history.replaceState) { history.replaceState(null, '', window.location.href.replace(/([?&])batch=[^&]*&?/, '$1').replace(/[?&]$/, '')); }
			render();
		}));
		$b.append($p).insertBefore('#gwp_wr_list');
		if (!batchBar.scrolled) { batchBar.scrolled = true; $b[0].scrollIntoView({ block: 'start' }); }
	}

	function readyCount(unseen) {
		var n = ready.length;
		$('.gwp-wr-ready-n').html(n ? '(' + n + (unseen ? ', <strong>' + unseen + ' baru</strong>' : '') + ')' : '');
		if (window.GWPReadyShow) { window.GWPReadyShow([], unseen || 0); }
	}

	function markSeen() {
		if (!window.GWPReady || !ready.some(function (r) { return !r.seen; })) { return; }
		$.post(GWPW.ajax, { action: 'gwp_ready_seen', nonce: window.GWPReady.nonce }).done(function (r) {
			ready.forEach(function (x) { x.seen = true; });
			readyCount(r && r.data ? r.data.unseen : 0);
		});
	}

	function renderReady($l) {
		$('#gwp_wr_match').text('');
		if (!ready.length) {
			$l.append('<p class="description">Belum ada draft yang menunggu. Draft dari Ide Artikel, Content Planner, dan parafrase rilis (Kotak Masuk) muncul di sini setelah selesai ditulis, dan hilang dari daftar ini setelah diterbitkan atau dijadwalkan.</p>');
			return;
		}
		ready.forEach(function (r) {
			var $c = $('<div class="gwp-wr-card gwp-wr-ready">');
			var head = '<span class="gwp-wr-fmt">' + (r.status === 'draft' ? 'Draft' : esc(r.status)) + '</span> ' +
				'<span class="gwp-wr-ev' + (r.src === 'rilis' ? ' is-trend' : '') + '">' + (r.src === 'rilis' ? '📨 Dari Kotak Masuk (parafrase rilis)' : '💡 Dari Ide Artikel') + '</span> ' +
				(r.seen ? '' : '<span class="gwp-wr-new">Baru</span> ') +
				'<span class="description">selesai ' + esc(r.time) + ' · ' + esc(r.ago) + '</span>';
			$c.append('<div class="gwp-wr-head">' + head + '</div>');
			var $row = $('<div style="display:flex;gap:12px;align-items:flex-start;margin-top:6px">');
			if (r.thumb) { $row.append('<img src="' + esc(r.thumb) + '" alt="" style="width:72px;height:72px;object-fit:cover;border-radius:4px">'); }
			var info = '<div><strong style="font-size:15px">' + esc(r.title) + '</strong>';
			var flags = [];
			if (r.cek) { flags.push(r.cek + ' penanda [CEK]'); }
			if (r.todo) { flags.push(r.todo + ' penanda [TAMBAHKAN]'); }
			if (!r.thumb) { flags.push('belum ada gambar unggulan'); }
			if (flags.length) { info += '<div style="color:#996800;margin-top:4px">⚠ ' + esc(flags.join(' · ')) + '</div>'; }
			if (r.note) { info += '<div class="description" style="margin-top:4px">' + esc(r.note) + '</div>'; }
			if (r.dup) { info += '<div style="color:#b32d2e;margin-top:4px">⚠ Kemungkinan duplikat: sumber yang sama sudah ' + esc(r.dup.status) + ' sebagai <a target="_blank" href="' + esc(r.dup.url) + '">' + esc(r.dup.title) + '</a>.</div>'; }
			info += '<p style="margin:8px 0 0"><a class="button button-primary" href="' + esc(r.edit_url) + '">Buka draft</a> ' +
				(r.view_url ? '<a class="button" target="_blank" href="' + esc(r.view_url) + '">Pratinjau</a>' : '') +
				' <button type="button" class="button-link gwp-wr-trash" data-pid="' + r.pid + '" style="color:#b32d2e">' + (r.dup ? 'Buang draft duplikat' : 'Buang draft') + '</button>' +
				' <button type="button" class="button-link gwp-wr-hide" data-pid="' + r.pid + '">Sembunyikan dari daftar</button></p></div>';
			$row.append(info);
			$c.append($row);
			$l.append($c);
		});
		markSeen();
	}

	function render() {
		var $l = $('#gwp_wr_list').empty();
		if (filter === 'ready') { renderReady($l); return; }
		batchBar();
		var list = items.filter(function (x) { return (!batch || x.batch === batch) && (filter === 'all' || x.status === filter) && metricOk(x); });
		list = sortList(list);
		var nMetric = items.filter(function (x) { return filter === 'all' || x.status === filter; }).length;
		$('#gwp_wr_match').text(metricActive() ? list.length + ' dari ' + nMetric + ' ide cocok' : '');
		if (!list.length) {
			$l.append('<p class="description">' + (items.length ? 'Tidak ada ide di filter ini.' : 'Belum ada ide. Isi topik di atas lalu klik <strong>Cari ide</strong>.') + '</p>');
			return;
		}
		list.forEach(function (it) { $l.append(card(it)); });
	}

	function card(it) {
		var fmt = GWPW.formats[it.format] || it.format;
		var $c = $('<div class="gwp-wr-card">').attr('data-id', it.id).addClass('is-' + it.status);
		var busy = it.busy || polling[it.id];

		var $head = $('<div class="gwp-wr-head">');
		$head.append($('<span class="gwp-wr-badge">').text(fmt));
		$head.append($('<span class="gwp-wr-state">').text(STATUS_LABEL[it.status] || it.status));
		$head.append($('<span class="gwp-wr-date">').text(it.created + (it.seed ? ' · topik: ' + it.seed : '')));
		$head.append($('<button type="button" class="button-link gwp-wr-del" title="Hapus ide">×</button>'));
		$c.append($head);
		if (it.from && !batch) {
			$c.append($('<div class="gwp-wr-from">').append(document.createTextNode('🔗 Melengkapi artikel: ')).append($('<a target="_blank" rel="noopener">').attr('href', it.from.url).text(it.from.title)));
		}

		if (it.status === 'drafted') {
			$c.append($('<h3 class="gwp-wr-title">').text(it.title));
		} else {
			$c.append($('<input type="text" class="gwp-wr-title-in">').val(it.title));
		}
		var ev = [];
		if (it.gsc && it.gsc.imp) {
			var qs = (it.gsc.queries || []).map(function (q) { return q.q + ' (' + q.imp + ' impresi, posisi ' + q.pos + ')'; }).join('\n');
			ev.push($('<span class="gwp-wr-ev is-gsc">').attr('title', 'Kata kunci di Search Console:\n' + qs).text((it.gsc.rising ? '🔥📈 ' : '📈 ') + Number(it.gsc.imp).toLocaleString('id-ID') + ' impresi · posisi ' + it.gsc.pos + (it.gsc.rising ? ' · sedang naik' : '')));
		} else if (it.source === 'gsc' || it.source === 'rising') {
			ev.push($('<span class="gwp-wr-ev is-gsc">').text(it.source === 'rising' ? '🔥📈 Dari kata kunci yang sedang naik' : '📈 Dari Search Console'));
		}
		if (it.trend) {
			var news = (it.trend.news || []).map(function (n) { return n.title; }).join('\n');
			ev.push($('<span class="gwp-wr-ev is-trend">').attr('title', news ? 'Berita:\n' + news : '').text('🔥 Google Trends ' + ((GWPW.geos && GWPW.geos[it.trend.geo]) || it.trend.geo) + ': ' + it.trend.title + (it.trend.traffic ? ' · ' + it.trend.traffic + ' pencarian' : '')));
		} else if (it.source === 'trend') {
			ev.push($('<span class="gwp-wr-ev is-trend">').text('🔥 Dari Google Trends'));
		}
		if (it.source === 'web' && !ev.length) { ev.push($('<span class="gwp-wr-ev">').text('🌐 Dari riset web')); }
		if (it.anime && it.anime.length) {
			ev.push($('<span class="gwp-wr-ev is-anime">').attr('title', 'Ada di database anime situs:\n' + it.anime.map(function (x) { return x.title; }).join('\n'))
				.text('🎬 ' + (it.anime.length === 1 ? it.anime[0].title : it.anime.length + ' anime di database')));
		} else if (it.source === 'anime') {
			ev.push($('<span class="gwp-wr-ev is-anime">').text('🎬 Dari database anime'));
		}
		if (it.promo && GWPW.promo) {
			ev.push($('<span class="gwp-wr-ev is-promo">').attr('title', it.promo_hook ? 'Arah soft selling:\n' + it.promo_hook : 'Layanan disebut secara halus + ajakan lembut di akhir').text('💼 Soft selling ' + GWPW.promo));
		}
		if (ev.length) { $c.append($('<p class="gwp-wr-evs">').append(ev)); }

		var meta = [];
		if (it.kw) { meta.push('🔑 ' + esc(it.kw)); }
		if (it.angle) { meta.push(esc(it.angle)); }
		if (meta.length) { $c.append('<p class="gwp-wr-meta">' + meta.join(' · ') + '</p>'); }

		if (it.similar && it.similar.length && it.status !== 'drafted') {
			var $s = $('<p class="gwp-wr-similar">⚠ Mirip artikel yang sudah ada: </p>');
			it.similar.forEach(function (p, i) {
				if (i) { $s.append(', '); }
				$s.append($('<a target="_blank" rel="noopener">').attr('href', p.url).text(p.title + (p.st !== 'publish' ? ' (' + p.st + ')' : '')));
			});
			$c.append($s);
		}

		if (it.error) { $c.append($('<p class="gwp-wr-err">').text('✗ ' + it.error)); }
		if (it.note && !it.error) { $c.append($('<p class="gwp-wr-note">').text(it.note)); }

		var $act = $('<div class="gwp-wr-actions">');
		if (busy) {
			var bl = it.busy === 'queued' ? '⏳ Dalam antrian' + (it.qpos ? ' (urutan ' + it.qpos + ')' : '') + ' — riset & draft berjalan otomatis di server' : (BUSY_LABEL[it.busy] || polling[it.id] || 'Memproses…');
			$act.append((it.busy === 'queued' ? '' : '<span class="spinner is-active"></span>') + '<span class="gwp-wr-busy">' + esc(bl) + '</span>');
			if (it.busy === 'queued') { $act.append(' <button type="button" class="button-link gwp-wr-unqueue">Batal antri</button>'); }
		} else if (it.status === 'idea') {
			$act.append('<input type="text" class="gwp-wr-extra" placeholder="Catatan untuk AI (opsional), mis. fokus untuk pemula">');
			$act.append('<button type="button" class="button button-primary gwp-wr-auto" title="Riset web, outline, lalu langsung tulis draft di latar belakang. Boleh tinggalkan halaman ini; beberapa ide diproses bergiliran.">Riset → draft otomatis</button>');
			$act.append('<button type="button" class="button gwp-wr-outline">Riset &amp; buat outline</button>');
		}
		if (it.status === 'outlined' || (it.status === 'drafted' && it.outline)) {
			var $det = $('<details class="gwp-wr-outline-box">').prop('open', it.status === 'outlined');
			$det.append('<summary>Outline' + (it.sources.length ? ' · ' + it.sources.length + ' sumber riset' : '') + '</summary>');
			$det.append($('<textarea class="gwp-wr-outline-text" rows="14">').val(it.outline).prop('readonly', it.status === 'drafted'));
			if (it.sources.length) {
				var $ul = $('<ol class="gwp-wr-sources">');
				it.sources.forEach(function (s) {
					$ul.append($('<li>').append($('<a target="_blank" rel="noopener nofollow">').attr('href', s.url).text(s.title || s.url)));
				});
				$det.append('<p class="description">Sumber riset (akan dicantumkan sebagai Referensi dengan rel="nofollow"):</p>').append($ul);
			}
			$c.append($det);
		}
		if (it.status === 'outlined' && !busy) {
			$act.append('<label>Panjang <select class="gwp-wr-length"><option value="pendek">Pendek (600–800)</option><option value="sedang">Sedang (1000–1400)</option><option value="panjang">Panjang (1600–2200)</option></select></label>');
			$act.find('.gwp-wr-length').val(it.length || 'sedang');
			$act.append($('<label class="gwp-wr-faq-l" title="Tanya-jawab di akhir artikel. Bisa membantu SEO, tapi sering terasa dibuat-buat.">').append($('<input type="checkbox" class="gwp-wr-faq">').prop('checked', !!it.faq)).append(' Sertakan FAQ'));
			$act.append('<input type="text" class="gwp-wr-extra" placeholder="Instruksi tambahan (opsional)">');
			$act.append('<button type="button" class="button button-primary gwp-wr-draft">Tulis draft</button>');
			$act.append('<button type="button" class="button gwp-wr-auto" title="Masukkan ke antrian; draft ditulis di latar belakang">Antrekan draft</button>');
			$act.append('<button type="button" class="button gwp-wr-outline">Riset ulang</button>');
		}
		if (GWPW.promo && !busy && (it.status === 'idea' || it.status === 'outlined')) {
			$act.append($('<label class="gwp-wr-promo-l" title="Sebut layanan secara halus di isi + satu paragraf ajakan lembut di akhir. Ubah sebelum riset/outline agar outline ikut menyesuaikan.">')
				.append($('<input type="checkbox" class="gwp-wr-promo">').prop('checked', !!it.promo)).append(' 💼 Soft selling ' + GWPW.promo));
		}
		if (it.status === 'drafted' && it.edit_url) {
			$act.append($('<a class="button button-primary" target="_blank">').attr('href', it.edit_url).text(it.post_st === 'publish' ? 'Buka artikel' : 'Buka draft'));
		}
		$c.append($act);
		return $c;
	}

	function find(id) { return items.filter(function (x) { return x.id === id; })[0]; }

	function startStep(id, op, extra) {
		var $c = $('.gwp-wr-card[data-id="' + id + '"]');
		var data = { id: id, extra: extra || '' };
		var it = find(id);
		if (op === 'draft') {
			data.outline = $c.find('.gwp-wr-outline-text').val();
			data.length = $c.find('.gwp-wr-length').val();
			data.faq = $c.find('.gwp-wr-faq').is(':checked') ? 1 : 0;
		}
		var title = $.trim($c.find('.gwp-wr-title-in').val() || '');
		var pre = (title && it && title !== it.title) ? post('gwp_wr_save', { id: id, title: title }) : $.Deferred().resolve().promise();
		pre.then(function () {
			var label = op === 'draft' ? 'Menulis draft…' : 'Riset web & menyusun outline…';
			polling[id] = label;
			if (it) { it.error = ''; it.title = title || it.title; }
			render();
			return runJob('gwp_wr_' + op, data, function (sec) {
				polling[id] = label + ' (' + sec + ' detik)';
				$('.gwp-wr-card[data-id="' + id + '"] .gwp-wr-busy').text(polling[id]);
			});
		}).then(function (r) {
			delete polling[id];
			if (op === 'draft' && r.edit_url && document.hidden && 'Notification' in window && Notification.permission === 'granted') {
				try {
					var n = new Notification('Draft siap', { body: r.title || '', tag: 'gwp-ready-' + (r.post_id || '') });
					n.onclick = function () { window.focus(); window.location.href = r.edit_url; };
				} catch (e) {}
			}
			if (op === 'draft' && r.edit_url) {
				status('✓ Draft "' + esc(r.title || '') + '" dibuat dan dihapus dari daftar ide: ' + r.cek + ' penanda [CEK], ' + r.todo + ' penanda [TAMBAHKAN]. Tambahkan gambar unggulan sebelum terbit. <a class="button button-small" href="' + esc(r.edit_url) + '" target="_blank">Buka draft</a>' + (r.note ? ' ' + esc(r.note) : ''), 'ok');
				window.scrollTo({ top: 0, behavior: 'smooth' });
			}
			return load();
		}, function (e) {
			delete polling[id];
			status(esc(e.message), 'error');
			load();
		});
	}

	$(function () {
		if (filter === 'ready') {
			$('.gwp-wr-filter button').removeClass('is-active').filter('[data-f="ready"]').addClass('is-active');
		}
		if ('Notification' in window && Notification.permission === 'default') {
			$('#gwp_wr_notify').show().on('click', function () {
				var $b = $(this);
				Notification.requestPermission().then(function (p) {
					$b.replaceWith(p === 'granted' ? '<span class="description">Notifikasi browser aktif.</span>' : '<span class="description">Notifikasi browser ditolak; pemberitahuan tetap muncul di halaman admin.</span>');
				});
			});
		}
		load();

		$('#gwp_wr_go').on('click', function () {
			var seed = $.trim($('#gwp_wr_seed').val());
			var gsc = $('#gwp_wr_gsc').is(':checked');
			var trends = $('#gwp_wr_trends').is(':checked');
			var anime = $('#gwp_wr_anime').is(':checked');
			var promo = $('#gwp_wr_promo').is(':checked');
			if (!seed && !gsc && !trends && !anime && !promo) {
				status('Isi topik, atau centang Search Console / Google Trends / database anime / soft selling untuk ide tanpa topik.', 'error');
				$('#gwp_wr_seed').trigger('focus');
				return;
			}
			var $b = $(this).prop('disabled', true);
			var web = $('#gwp_wr_web').is(':checked') && (!!seed || promo);
			var src = [];
			if (gsc) { src.push('Search Console'); }
			if (trends) { src.push('Google Trends'); }
			if (web) { src.push('riset web'); }
			if (anime) { src.push('database anime'); }
			if (promo) { src.push('soft selling ' + GWPW.promo); }
			var label = 'Mencari ide' + (src.length ? ' (' + src.join(', ') + ')' : '') + '…';
			status('<span class="spinner is-active"></span> ' + label, 'busy');
			runJob('gwp_wr_ideas', {
				seed: seed,
				format: $('#gwp_wr_format').val(),
				count: $('#gwp_wr_count').val(),
				web: web ? 1 : 0,
				gsc: gsc ? 1 : 0,
				trends: trends ? 1 : 0,
				anime: anime ? 1 : 0,
				promo: promo ? 1 : 0,
				geo: $('#gwp_wr_geo').val()
			}, function (sec) {
				status('<span class="spinner is-active"></span> ' + label + ' ' + sec + ' detik', 'busy');
			}).then(function (r) {
				var info = [];
				if (gsc) { info.push(r.gsc + ' kata kunci Search Console'); }
				if (trends) { info.push(r.trends + ' topik Google Trends'); }
				status('✓ ' + r.count + ' ide baru' + (info.length ? ' dari ' + info.join(' & ') : '') + '.' + (r.warn ? ' ⚠ ' + esc(r.warn) : '') + (r.note ? ' ' + esc(r.note) : ''), r.warn ? 'warn' : 'ok');
				filter = 'all';
				$('.gwp-wr-filter button').removeClass('is-active').filter('[data-f="all"]').addClass('is-active');
				return load();
			}, function (e) {
				status(esc(e.message), 'error');
			}).always(function () { $b.prop('disabled', false); });
		});
		$('#gwp_wr_seed').on('keydown', function (e) {
			if (e.key === 'Enter') { e.preventDefault(); $('#gwp_wr_go').trigger('click'); }
		});

		$('.gwp-wr-filter').on('click', 'button', function () {
			filter = $(this).data('f');
			$('.gwp-wr-filter button').removeClass('is-active');
			$(this).addClass('is-active');
			render();
		});

		$('#gwp_wr_list').on('click', '.gwp-wr-outline', function () {
			var $c = $(this).closest('.gwp-wr-card');
			var id = $c.data('id');
			if ($(this).text() === 'Riset ulang' && !window.confirm('Riset ulang akan mengganti outline dan sumber yang sekarang. Lanjutkan?')) { return; }
			startStep(id, 'outline', $c.find('.gwp-wr-extra').val());
		}).on('click', '.gwp-wr-auto', function () {
			var $c = $(this).closest('.gwp-wr-card');
			var id = $c.data('id');
			var it = find(id);
			var title = $.trim($c.find('.gwp-wr-title-in').val() || '');
			var data = { 'ids[]': [id] };
			data['extra[' + id + ']'] = $c.find('.gwp-wr-extra').val() || '';
			if ($c.find('.gwp-wr-length').length) { data.length = $c.find('.gwp-wr-length').val(); }
			var pre = [];
			if (title && it && title !== it.title) { pre.push(post('gwp_wr_save', { id: id, title: title })); }
			if ($c.find('.gwp-wr-outline-text').length) { pre.push(post('gwp_wr_save', { id: id, outline: $c.find('.gwp-wr-outline-text').val() })); }
			$(this).prop('disabled', true);
			$.when.apply($, pre).then(function () { return post('gwp_wr_auto', data); }).then(function () {
				status('⏳ Masuk antrian. Riset & draft berjalan di server satu per satu; halaman ini boleh ditutup. Draft yang selesai muncul di "Draft siap".', 'ok');
				return load();
			}, function (e) { status(esc(e.message), 'error'); load(); });
		}).on('click', '.gwp-wr-trash', function () {
			if (!window.confirm('Pindahkan draft ini ke Trash?')) { return; }
			post('gwp_wr_trash_draft', { pid: $(this).data('pid') }).then(load, function (e) { status(esc(e.message), 'error'); });
		}).on('click', '.gwp-wr-hide', function () {
			post('gwp_wr_ready_hide', { pid: $(this).data('pid') }).then(load, function (e) { status(esc(e.message), 'error'); });
		}).on('click', '.gwp-wr-unqueue', function () {
			post('gwp_wr_unqueue', { id: $(this).closest('.gwp-wr-card').data('id') }).then(load);
		}).on('click', '.gwp-wr-draft', function () {
			var $c = $(this).closest('.gwp-wr-card');
			startStep($c.data('id'), 'draft', $c.find('.gwp-wr-extra').val());
		}).on('click', '.gwp-wr-del', function () {
			var $c = $(this).closest('.gwp-wr-card');
			var it = find($c.data('id'));
			if (!window.confirm('Hapus ide ini' + (it && it.post_id ? ' (draft artikelnya tidak ikut terhapus)' : '') + '?')) { return; }
			post('gwp_wr_delete', { id: $c.data('id') }).then(load);
		}).on('change', '.gwp-wr-title-in', function () {
			var $c = $(this).closest('.gwp-wr-card');
			var v = $.trim($(this).val());
			if (v) { post('gwp_wr_save', { id: $c.data('id'), title: v }).then(function () { var it = find($c.data('id')); if (it) { it.title = v; } }); }
		}).on('change', '.gwp-wr-outline-text', function () {
			var $c = $(this).closest('.gwp-wr-card');
			var v = $(this).val();
			post('gwp_wr_save', { id: $c.data('id'), outline: v }).then(function () { var it = find($c.data('id')); if (it) { it.outline = v; } });
		}).on('change', '.gwp-wr-length', function () {
			var $c = $(this).closest('.gwp-wr-card');
			post('gwp_wr_save', { id: $c.data('id'), length: $(this).val() });
		}).on('change', '.gwp-wr-promo', function () {
			var $c = $(this).closest('.gwp-wr-card');
			var on = $(this).is(':checked');
			post('gwp_wr_save', { id: $c.data('id'), promo: on ? 1 : 0 }).then(function () {
				var it = find($c.data('id'));
				if (it) { it.promo = on; render(); }
			});
		});
	});
})(jQuery);

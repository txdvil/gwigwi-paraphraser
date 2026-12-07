/* global jQuery, GWPS */
(function ($) {
	'use strict';

	var data = GWPS.data;
	var tab = 'striking';
	var focus = GWPS.focus; // artikel yang dibuka dari Content Planner (?pid=…)
	var hidden = GWPS.hidden || {}; // kunci → {act: done|dismiss, time, title}

	/** Kunci peluang: per artikel (sama di semua tab artikel) atau per kata kunci + tab. */
	function hkey(r, t) {
		t = t || tab;
		return (t === 'gap' || t === 'rising' || t === 'cannibal') ? 'q:' + t + ':' + r.q : 'p:' + r.pid;
	}
	function isHidden(r, t) { return t !== 'focus' && !!hidden[hkey(r, t)]; }
	function markBar(r) {
		var $m = $('<div class="gwp-seo-mark">');
		var h = hidden[hkey(r)];
		if (tab === 'focus' && h) {
			return $m.append($('<span class="gwp-pl-ok">').text(h.act === 'done' ? '✓ Ditandai selesai' : '✕ Disembunyikan'));
		}
		$m.append($('<button type="button" class="button button-small gwp-seo-done" title="Sudah dikerjakan: sembunyikan 30 hari dan catat di Laporan SEO">✓ Selesai</button>'));
		$m.append($('<button type="button" class="button-link gwp-seo-dismiss" title="Hapus saran ini (sembunyikan 90 hari)" aria-label="Hapus">✕</button>'));
		return $m;
	}
	var sugg = {}; // pid → saran AI

	var TABS = {
		striking: { label: 'Hampir halaman 1', help: 'Artikel di posisi 8–20 untuk kata kunci dengan impresi lumayan. Sedikit perbaikan isi bisa mendorongnya ke halaman 1.' },
		lowctr: { label: 'CTR rendah', help: 'Artikel sudah di posisi 1–7, tapi jarang diklik dibanding posisi itu. Biasanya cukup perbaiki judul SEO dan meta description.' },
		gap: { label: 'Belum ada artikel', help: 'Kata kunci yang dapat impresi, tapi yang muncul artikel yang kurang pas. Jadikan ide artikel baru yang menjawab kata kunci itu.' },
		decline: { label: 'Traffic turun', help: 'Klik 28 hari terakhir turun ≥30% dibanding 28 hari sebelumnya. Segarkan isinya (fakta, harga, tahun).' },
		rising: { label: '🔥 Sedang naik', help: 'Kata kunci yang impresinya melonjak dalam 7 hari terakhir dibanding 7 hari sebelumnya (data terbaru, termasuk yang belum final). Tulis cepat selagi ramai, atau perbarui artikel yang sudah ada.' },
		cannibal: { label: 'Kanibalisasi', help: 'Satu kata kunci diperebutkan beberapa artikel sendiri. Pilih satu artikel utama, perkuat isinya, dan tautkan artikel lain ke sana (atau gabungkan).' }
	};
	if (focus) {
		// Tab khusus di depan: artikel dari rencana "Perbarui artikel lama" di Content Planner.
		TABS = $.extend({ focus: { label: '📌 Dari Content Planner', help: 'Artikel yang direncanakan untuk diperbarui di Content Planner. Klik "Saran perbaikan artikel": AI menganalisis isinya (dan mengecek fakta terbaru di web bila dicentang), lalu memberi saran judul SEO, meta description, bagian baru, dan fakta yang mungkin usang.' } }, TABS);
		data = data || { opps: {} };
		data.opps = $.extend({}, data.opps, { focus: [focus] });
		tab = 'focus';
	}

	function post(action, d) {
		return $.ajax({ url: GWPS.ajax, method: 'POST', timeout: 120000, data: $.extend({ action: action, nonce: GWPS.nonce }, d || {}) })
			.then(function (res) {
				if (res && res.success) { return res.data; }
				return $.Deferred().reject({ message: (res && res.data && res.data.message) || 'Terjadi kesalahan.', data: res && res.data }).promise();
			}, function (xhr) {
				return $.Deferred().reject({ message: (xhr.responseJSON && xhr.responseJSON.data && xhr.responseJSON.data.message) || ('Permintaan gagal (' + (xhr.status || 'jaringan') + ').') }).promise();
			});
	}

	function runJob(action, d, onTick) {
		var def = $.Deferred();
		var t0 = Date.now();
		var miss = 0;
		post(action, d).then(function (r) {
			(function tick() {
				setTimeout(function () {
					post('gwp_gsc_poll', { job: r.job }).then(function (p) {
						miss = 0;
						if (p.status === 'running') {
							if (onTick) { onTick(Math.round((Date.now() - t0) / 1000)); }
							if (Date.now() - t0 > 10 * 60 * 1000) { def.reject({ message: 'Proses terlalu lama.' }); return; }
							tick();
						} else if (p.status === 'done') { def.resolve(p.data || {}); } else { def.reject({ message: p.message || 'Status proses hilang. Muat ulang halaman.' }); }
					}, function (e) { if (++miss < 5) { tick(); } else { def.reject(e); } });
				}, 3000);
			})();
		}, def.reject);
		return def.promise();
	}

	function esc(s) { return $('<div>').text(s == null ? '' : String(s)).html(); }
	function num(n) { return (n || 0).toLocaleString('id-ID'); }
	function st(sel, html, cls) { $(sel).attr('class', 'gwp-wr-status' + (cls ? ' is-' + cls : '')).html(html || ''); }

	/* ---------- Setup ---------- */
	$('#gwp_gsc_save').on('click', function () {
		var json = $.trim($('#gwp_gsc_json').val());
		if (!json) { $('#gwp_gsc_json').trigger('focus'); return; }
		var $b = $(this).prop('disabled', true);
		st('#gwp_gsc_setup_status', '<span class="spinner is-active"></span> Menyimpan & tes login…', 'busy');
		post('gwp_gsc_save_key', { json: json }).then(function () {
			st('#gwp_gsc_setup_status', '✓ Kunci tersimpan. Memuat ulang…', 'ok');
			window.location.reload();
		}, function (e) {
			st('#gwp_gsc_setup_status', esc(e.message), 'error');
			if (e.data && e.data.saved) { setTimeout(function () { window.location.reload(); }, 2500); }
		}).always(function () { $b.prop('disabled', false); });
	});

	$('#gwp_gsc_copy').on('click', function () {
		var t = $('#gwp_gsc_email').text();
		if (navigator.clipboard) { navigator.clipboard.writeText(t); }
		$(this).text('Tersalin ✓');
	});

	$('#gwp_gsc_forget').on('click', function () {
		if (!window.confirm('Hapus kunci service account dari plugin? Data peluang yang tersimpan juga dihapus.')) { return; }
		post('gwp_gsc_forget_key').then(function () { window.location.reload(); });
	});

	function loadSites() {
		if (!$('#gwp_gsc_site').length) { return; }
		st('#gwp_gsc_status', '<span class="spinner is-active"></span> Mengecek akses Search Console…', 'busy');
		post('gwp_gsc_sites').then(function (r) {
			var $s = $('#gwp_gsc_site').empty();
			r.sites.forEach(function (s) { $s.append($('<option>').val(s.url).text(s.url)); });
			$s.val(r.current);
			st('#gwp_gsc_status', data ? '' : '✓ Terhubung. Klik <strong>Ambil data terbaru</strong>.', data ? '' : 'ok');
			$('#gwp_gsc_refresh').prop('disabled', false);
		}, function (e) {
			st('#gwp_gsc_status', esc(e.message), 'error');
			$('#gwp_gsc_refresh').prop('disabled', true);
		});
	}

	$('#gwp_gsc_site').on('change', function () {
		post('gwp_gsc_set_site', { site: $(this).val() }).then(function () {
			data = null; render();
			st('#gwp_gsc_status', 'Properti diganti. Klik <strong>Ambil data terbaru</strong>.', 'ok');
		});
	});

	$('#gwp_gsc_refresh').on('click', function () {
		var $b = $(this).prop('disabled', true);
		st('#gwp_gsc_status', '<span class="spinner is-active"></span> Mengambil data Search Console…', 'busy');
		runJob('gwp_gsc_refresh', {}, function (s) {
			st('#gwp_gsc_status', '<span class="spinner is-active"></span> Mengambil & menganalisis data… ' + s + ' detik', 'busy');
		}).then(function (r) {
			data = r.data;
			GWPS.fetched = r.fetched;
			var c = r.counts;
			st('#gwp_gsc_status', '✓ Selesai: ' + c.striking + ' hampir halaman 1, ' + c.lowctr + ' CTR rendah, ' + c.gap + ' kata kunci tanpa artikel, ' + c.decline + ' traffic turun, ' + (c.rising || 0) + ' sedang naik, ' + c.cannibal + ' kanibalisasi.', 'ok');
			render();
		}, function (e) {
			st('#gwp_gsc_status', esc(e.message), 'error');
		}).always(function () { $b.prop('disabled', false); });
	});

	/* ---------- Tampilan peluang ---------- */
	function render() {
		var $t = $('#gwp_seo_tabs').empty();
		var $l = $('#gwp_seo_list').empty();
		if (!data || !data.opps) {
			$('#gwp_gsc_range').text('');
			$l.append('<p class="description">Belum ada data. Klik <strong>Ambil data terbaru</strong>.</p>');
			return;
		}
		var tot = data.totals || {};
		if (data.range) $('#gwp_gsc_range').text('Data ' + data.range.a[0] + ' s/d ' + data.range.a[1] + ' (dibanding ' + data.range.b[0] + ' s/d ' + data.range.b[1] + ')' + (data.range.r ? ' · sedang naik: ' + data.range.r[0] + ' s/d ' + data.range.r[1] : '') + ' · ' + num(tot.clk) + ' klik · ' + num(tot.imp) + ' impresi · ' + num(tot.queries) + ' kata kunci · diambil ' + (GWPS.fetched || ''));
		Object.keys(TABS).forEach(function (k) {
			var n = (data.opps[k] || []).filter(function (r) { return !isHidden(r, k); }).length;
			$t.append($('<button type="button" class="button">').toggleClass('button-primary', k === tab).attr('data-tab', k).text(TABS[k].label + ' (' + n + ')'));
		});
		$l.append($('<p class="description gwp-seo-help">').text(TABS[tab].help));
		var rows = data.opps[tab] || [];
		var shown = 0;
		rows.forEach(function (r, i) {
			if (isHidden(r, tab)) { return; }
			shown++;
			$l.append(card(r, i).prepend(markBar(r)));
		});
		if (!shown) { $l.append('<p class="description">Tidak ada peluang di kategori ini. 👍</p>'); }
		// Yang disembunyikan di tab ini: bisa dikembalikan.
		var hid = rows.filter(function (r) { return isHidden(r, tab); });
		if (hid.length) {
			var $d = $('<details class="gwp-seo-hidden">').append($('<summary>').text('Selesai / dihapus (' + hid.length + ')'));
			var $u = $('<ul>');
			hid.forEach(function (r) {
				var h = hidden[hkey(r)];
				var dt = new Date(h.time * 1000).toLocaleDateString('id-ID', { day: 'numeric', month: 'short' });
				$u.append($('<li>').append($('<span>').text((h.act === 'done' ? '✓ ' : '✕ ') + (r.title || r.q) + ' · ' + dt + ' '))
					.append($('<button type="button" class="button-link gwp-seo-unhide">Kembalikan</button>').attr('data-key', hkey(r)).attr('data-pid', r.pid || 0)));
			});
			$l.append($d.append($u).append('<p class="description">Selesai disembunyikan 30 hari, dihapus 90 hari. Setelah itu muncul lagi bila masih jadi peluang.</p>'));
		}
	}

	$(document).on('click', '.gwp-seo-done, .gwp-seo-dismiss', function () {
		var done = $(this).hasClass('gwp-seo-done');
		var $c = $(this).closest('.gwp-seo-card');
		var r = data.opps[tab][$c.data('i')];
		var $b = $(this).prop('disabled', true);
		post('gwp_gsc_hide', { key: hkey(r), act: done ? 'done' : 'dismiss', pid: r.pid || 0, title: r.title || r.q, tab: tab }).then(function (d) {
			hidden = d.hidden || {};
			$c.fadeOut(200, render);
		}, function (e) { $b.prop('disabled', false); window.alert(e.message); });
	});

	$(document).on('click', '.gwp-seo-unhide', function () {
		post('gwp_gsc_unhide', { key: $(this).attr('data-key'), pid: $(this).attr('data-pid') }).then(function (d) {
			hidden = d.hidden || {};
			render();
		}, function (e) { window.alert(e.message); });
	});

	function qTable(qs, showCtr) {
		var $tb = $('<table class="widefat striped gwp-seo-q"><thead><tr><th>Kata kunci</th><th>Posisi</th><th>Impresi</th><th>Klik</th>' + (showCtr ? '<th>CTR</th>' : '') + '</tr></thead><tbody></tbody></table>');
		(qs || []).forEach(function (q) {
			$tb.find('tbody').append('<tr><td>' + esc(q.q) + '</td><td>' + q.pos + '</td><td>' + num(q.imp) + '</td><td>' + num(q.clk) + '</td>' + (showCtr ? '<td>' + q.ctr + '%</td>' : '') + '</tr>');
		});
		return $tb;
	}

	function animeChip(r) {
		if (!r.anime || !r.anime.length) { return null; }
		var $p = $('<p class="gwp-wr-meta">').append('<span class="gwp-wr-ev is-anime">🎬 Ada di database anime</span> ');
		r.anime.forEach(function (a, k) {
			if (k) { $p.append(', '); }
			$p.append($('<a target="_blank" rel="noopener">').attr('href', a.url).text(a.title));
		});
		return $p;
	}

	function card(r, i) {
		var $c = $('<div class="gwp-wr-card gwp-seo-card">').attr('data-i', i);
		var _chip = animeChip(r);
		if (_chip) { setTimeout(function () { $c.children('h3').first().after(_chip); }, 0); }
		if (tab === 'gap') {
			$c.append($('<h3 class="gwp-wr-title">').text(r.q));
			$c.append('<p class="gwp-wr-meta">' + num(r.imp) + ' impresi · ' + num(r.clk) + ' klik · posisi rata-rata ' + r.pos + '</p>');
			$c.append($('<p class="gwp-wr-meta">').text('Yang muncul sekarang: ').append($('<a target="_blank" rel="noopener">').attr('href', r.page_url).text(r.page)));
			var $a = $('<div class="gwp-wr-actions">');
			if (r.idea === 'done') {
				$a.append('<span class="gwp-wr-note">✓ Sudah dibuatkan draft artikel</span>');
			} else if (r.idea) {
				$a.append($('<a class="button">').attr('href', GWPS.ideasUrl).text('✓ Sudah jadi ide — buka Ide Artikel'));
			} else {
				var $sel = $('<select class="gwp-seo-fmt">');
				$.each(GWPS.formats, function (k, v) { $sel.append($('<option>').val(k).text(v)); });
				$sel.val(r.format);
				$a.append($('<label>Format </label>').append($sel));
				$a.append('<button type="button" class="button button-primary gwp-seo-idea">Jadikan ide</button>');
			}
			$c.append($a);
			return $c;
		}
		if (tab === 'rising') {
			$c.append($('<h3 class="gwp-wr-title">').text(r.q));
			$c.append('<p class="gwp-wr-meta">' + num(r.now) + ' impresi dalam 7 hari · ' + (r.growth === null ? '<strong>baru muncul</strong> (minggu lalu 0)' : 'naik <strong>' + r.growth + '%</strong> (minggu lalu ' + num(r.prev) + ')') + ' · posisi ' + r.pos + ' · ' + num(r.clk) + ' klik</p>');
			$c.append($('<p class="gwp-wr-meta">').text(r.covered ? 'Sudah ada artikel yang pas: ' : 'Yang muncul sekarang (kurang pas): ').append($('<a target="_blank" rel="noopener">').attr('href', r.page_url).text(r.page)));
			var $ra = $('<div class="gwp-wr-actions">');
			if (r.idea === 'done') {
				$ra.append('<span class="gwp-wr-note">✓ Sudah dibuatkan draft artikel</span>');
			} else if (r.idea) {
				$ra.append($('<a class="button">').attr('href', GWPS.ideasUrl).text('✓ Sudah jadi ide — buka Ide Artikel'));
			} else {
				var $rs = $('<select class="gwp-seo-fmt">');
				$.each(GWPS.formats, function (k, v) { $rs.append($('<option>').val(k).text(v)); });
				$rs.val(r.format);
				$ra.append($('<label>Format </label>').append($rs));
				$ra.append($('<button type="button" class="button gwp-seo-idea">').addClass(r.covered ? '' : 'button-primary').text('Jadikan ide'));
			}
			if (r.covered && r.edit) { $ra.append($('<a class="button button-primary" target="_blank">').attr('href', r.edit).text('Perbarui artikel yang ada')); }
			$c.append($ra);
			return $c;
		}
		if (tab === 'cannibal') {
			$c.append($('<h3 class="gwp-wr-title">').text(r.q));
			$c.append('<p class="gwp-wr-meta">' + num(r.imp) + ' impresi dibagi ke ' + r.pages.length + ' artikel:</p>');
			var $ul = $('<ul class="gwp-seo-pages">');
			r.pages.forEach(function (p) {
				$ul.append($('<li>').append($('<a target="_blank" rel="noopener">').attr('href', p.url).text(p.title)).append(' — posisi ' + p.pos + ', ' + num(p.imp) + ' impresi, ' + num(p.clk) + ' klik · ').append($('<a target="_blank">').attr('href', p.edit).text('edit')));
			});
			$c.append($ul);
			return $c;
		}
		// striking / lowctr / decline: per artikel
		$c.append($('<h3 class="gwp-wr-title">').append($('<a target="_blank" rel="noopener">').attr('href', r.url).text(r.title)));
		var meta = [];
		if (tab === 'decline' || (tab === 'focus' && r.from === 'decline')) { meta.push('Klik ' + num(r.before) + ' → ' + num(r.after) + ' (' + r.pct + '%)'); }
		if (tab === 'focus') {
			if (r.kw) { meta.push('🔑 ' + r.kw); }
			if (r.reason) { meta.push(r.reason); }
			if (!r.queries || !r.queries.length) { meta.push('Belum ada data kata kunci untuk artikel ini di daftar peluang; AI menganalisis dari isi artikel.'); }
		}
		if (tab === 'striking') { meta.push(num(r.imp) + ' impresi di posisi 8–20 · potensi ±' + num(r.gain) + ' klik tambahan/28 hari bila naik ke posisi ±4'); }
		if (tab === 'lowctr') { meta.push(num(r.imp) + ' impresi · potensi ±' + num(r.gain) + ' klik tambahan/28 hari bila CTR normal'); }
		meta.push('diubah ' + r.date);
		$c.append('<p class="gwp-wr-meta">' + esc(meta.join(' · ')) + '</p>');
		if (tab === 'lowctr') {
			$c.append($('<p class="gwp-wr-meta">').text('Judul SEO sekarang: ' + (r.seo_title || '(otomatis = judul artikel)')));
			$c.append($('<p class="gwp-wr-meta">').text('Meta description sekarang: ' + (r.meta || '(kosong — Google memilih sendiri)')));
		}
		if (r.queries && r.queries.length) { $c.append(qTable(r.queries, tab !== 'striking')); }
		var $a2 = $('<div class="gwp-wr-actions">');
		var label = tab === 'lowctr' ? 'Saran judul & meta' : 'Saran perbaikan artikel';
		if (tab !== 'lowctr') {
			$a2.append($('<label><input type="checkbox" class="gwp-seo-web"> Cek fakta terbaru di web</label>').find('input').prop('checked', tab === 'decline' || tab === 'focus').end());
		}
		$a2.append($('<button type="button" class="button button-primary gwp-seo-suggest">').text(label));
		$a2.append($('<button type="button" class="button gwp-seo-ideas" title="AI mengusulkan artikel BARU yang melengkapi artikel ini dari kata kuncinya, lalu disimpan di Ide Artikel">💡 Ide artikel baru</button>'));
		$a2.append($('<a class="button" target="_blank">').attr('href', r.edit).text('Buka editor'));
		if (r.ideas && r.ideas.count) {
			$a2.append($('<a class="button-link gwp-seo-ideas-link">').attr('href', r.ideas.url).text('Lihat ' + r.ideas.count + ' ide dari artikel ini →'));
		}
		$c.append($a2);
		if (!sugg[r.pid] && r.sugg) { sugg[r.pid] = r.sugg; }
		if (sugg[r.pid]) { $c.append(suggBox(sugg[r.pid], r)); }
		return $c;
	}

	function suggBox(s, r) {
		var $b = $('<div class="gwp-seo-sugg">');
		$b.append($('<p><strong>Saran AI</strong> <span class="description"></span></p>').find('.description').text('(' + s.time + ')' + (s.note ? ' · ' + s.note : '')).end());
		if (s.summary) { $b.append($('<p>').text(s.summary)); }
		if (s.titles && s.titles.length) {
			$b.append('<h4>Judul SEO</h4>');
			s.titles.forEach(function (t) {
				$b.append($('<div class="gwp-seo-opt">').append($('<span>').text(t + ' (' + t.length + ' karakter)')).append($('<button type="button" class="button button-small gwp-seo-apply" data-field="seo_title">Pakai</button>').attr('data-value', t)));
			});
		}
		if (s.meta) {
			$b.append('<h4>Meta description</h4>');
			$b.append($('<div class="gwp-seo-opt">').append($('<span>').text(s.meta + ' (' + s.meta.length + ' karakter)')).append($('<button type="button" class="button button-small gwp-seo-apply" data-field="meta">Pakai</button>').attr('data-value', s.meta)));
		}
		if (s.sections && s.sections.length) {
			$b.append('<h4>Bagian yang sebaiknya ditambahkan</h4>');
			s.sections.forEach(function (x) {
				var $d = $('<details class="gwp-seo-sec">');
				$d.append($('<summary>').text(x.heading + (x.why ? ' — ' + x.why : '')));
				$d.append($('<div class="gwp-seo-html">').html(x.html));
				$d.append($('<button type="button" class="button button-small gwp-seo-copy">Salin HTML</button>').data('html', x.html));
				$b.append($d);
			});
		}
		if (s.faq && s.faq.length) {
			$b.append('<h4>FAQ</h4>');
			var html = '<h2>FAQ</h2>\n' + s.faq.map(function (f) { return '<h3>' + esc(f.q) + '</h3>\n<p>' + esc(f.a) + '</p>'; }).join('\n');
			var $f = $('<div class="gwp-seo-html">').html(html);
			$b.append($f).append($('<button type="button" class="button button-small gwp-seo-copy">Salin HTML FAQ</button>').data('html', html));
		}
		if (s.outdated && s.outdated.length) {
			$b.append('<h4>Mungkin sudah usang</h4>');
			var $u = $('<ul>');
			s.outdated.forEach(function (o) { $u.append($('<li>').append($('<strong>').text(o.claim)).append(' → ' + esc(o.fix))); });
			$b.append($u);
		}
		if (s.sources && s.sources.length) {
			var $src = $('<ol class="gwp-wr-sources">');
			s.sources.forEach(function (x) { $src.append($('<li>').append($('<a target="_blank" rel="noopener nofollow">').attr('href', x.url).text(x.title || x.url))); });
			$b.append('<h4>Sumber riset</h4>').append($src);
		}
		$b.append($('<p class="description">').html('Bagian baru tidak ditambahkan otomatis: salin HTML-nya, lalu tempel di tab <strong>Text</strong> editor pada posisi yang pas. ').append($('<a target="_blank">').attr('href', r.edit).text('Buka editor')));
		return $b;
	}

	$(document).on('click', '#gwp_seo_tabs button', function () {
		tab = $(this).data('tab');
		render();
	});

	$(document).on('click', '.gwp-seo-idea', function () {
		var $c = $(this).closest('.gwp-seo-card');
		var rise = tab === 'rising';
		var r = data.opps[tab][$c.data('i')];
		var $b = $(this).prop('disabled', true).text('Menyimpan…');
		post('gwp_gsc_idea', { q: r.q, format: $c.find('.gwp-seo-fmt').val(), imp: rise ? r.now : r.imp, pos: r.pos, page: rise && r.covered ? '' : r.page, rising: rise ? 1 : 0 }).then(function (d) {
			r.idea = d.id;
			render();
		}, function (e) { $b.prop('disabled', false).text('Jadikan ide'); window.alert(e.message); });
	});

	$(document).on('click', '.gwp-seo-suggest', function () {
		var $c = $(this).closest('.gwp-seo-card');
		var r = data.opps[tab][$c.data('i')];
		var mode = tab === 'focus' ? (r.from === 'striking' || r.from === 'lowctr' ? r.from : 'decline') : tab;
		var web = $c.find('.gwp-seo-web').is(':checked');
		var $b = $(this).prop('disabled', true);
		var orig = $b.text();
		$c.find('.gwp-seo-sugg').remove();
		var $st = $('<span class="gwp-wr-busy"><span class="spinner is-active"></span> ' + (web ? 'Riset web & menganalisis…' : 'Menganalisis…') + '</span>').insertAfter($b);
		runJob('gwp_gsc_suggest', { pid: r.pid, mode: mode, web: web ? 1 : 0, queries: r.queries }, function (s) {
			$st.html('<span class="spinner is-active"></span> ' + (web ? 'Riset web & menganalisis… ' : 'Menganalisis… ') + s + ' detik');
		}).then(function (s) {
			sugg[r.pid] = s;
			$st.remove();
			$c.append(suggBox(s, r));
		}, function (e) {
			$st.attr('class', 'gwp-wr-err').text('✗ ' + e.message);
		}).always(function () { $b.prop('disabled', false).text(orig); });
	});

	$(document).on('click', '.gwp-seo-ideas', function () {
		var $c = $(this).closest('.gwp-seo-card');
		var r = data.opps[tab][$c.data('i')];
		var web = $c.find('.gwp-seo-web').is(':checked');
		var $b = $(this).prop('disabled', true);
		var why = r.reason || (r.pct !== undefined && r.before !== undefined ? 'Klik turun ' + r.before + ' → ' + r.after + ' (' + r.pct + '%) dalam 28 hari.' : '');
		$c.find('.gwp-seo-ideas-st').remove();
		var $st = $('<span class="gwp-wr-busy gwp-seo-ideas-st"><span class="spinner is-active"></span> Mencari ide artikel baru…</span>').insertAfter($b);
		runJob('gwp_gsc_ideas', { pid: r.pid, queries: r.queries || [], why: why, web: web ? 1 : 0 }, function (s) {
			$st.html('<span class="spinner is-active"></span> Mencari ide artikel baru… ' + s + ' detik');
		}).then(function (d) {
			$st.html('✓ ' + d.count + ' ide dibuat, membuka Ide Artikel…');
			window.location = d.url;
		}, function (e) {
			$st.attr('class', 'gwp-wr-err gwp-seo-ideas-st').text('✗ ' + e.message);
			$b.prop('disabled', false);
		});
	});

	$(document).on('click', '.gwp-seo-apply', function () {
		var $c = $(this).closest('.gwp-seo-card');
		var r = data.opps[tab][$c.data('i')];
		var field = $(this).data('field');
		var val = $(this).attr('data-value');
		var what = field === 'seo_title' ? 'judul SEO' : 'meta description';
		if (!window.confirm('Ganti ' + what + ' artikel "' + r.title + '" menjadi:\n\n' + val + '\n\nJudul artikel (H1) dan URL tidak berubah.')) { return; }
		var $b = $(this).prop('disabled', true);
		post('gwp_gsc_apply', { pid: r.pid, field: field, value: val }).then(function () {
			$b.text('✓ Dipakai');
			if (field === 'seo_title') { r.seo_title = val; } else { r.meta = val; }
		}, function (e) { $b.prop('disabled', false); window.alert(e.message); });
	});

	$(document).on('click', '.gwp-seo-copy', function () {
		var html = $(this).data('html');
		if (navigator.clipboard) { navigator.clipboard.writeText(html); }
		$(this).text('Tersalin ✓');
	});

	$(function () {
		render();
		loadSites();
	});
})(jQuery);

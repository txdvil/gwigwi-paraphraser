/* Content Planner — rencana artikel 7 hari. */
(function ($) {
	'use strict';
	var P = window.GWPP || {};
	var $out = $('#gwp_pl_out');
	var SRC = { gsc: '📈 SEO', rising: '📈 Naik', trend: '🔥 Trends', web: '🌐 Web', anime: '🎬 Anime', update: '♻️ Update', ai: '💡 Ide' };

	function esc(s) { return $('<div>').text(s == null ? '' : String(s)).html(); }
	function status(msg, cls) {
		$('#gwp_pl_status').attr('class', 'gwp-wr-status' + (cls ? ' is-' + cls : '')).html(msg || '');
	}
	function post(action, data) {
		return $.post(P.ajax, $.extend({ action: action, nonce: P.nonce }, data || {}));
	}

	function evidence(it) {
		var h = '';
		if (it.gsc && it.gsc.imp) { h += '<span class="gwp-pl-ev">📈 ' + esc(it.gsc.imp) + ' impresi · posisi ' + esc(it.gsc.pos) + '</span>'; }
		if (it.anime && it.anime.length) { h += '<span class="gwp-pl-ev is-anime" title="' + esc(it.anime.map(function (x) { return x.title; }).join('\n')) + '">🎬 ' + esc(it.anime.length === 1 ? it.anime[0].title : it.anime.length + ' anime di database') + '</span>'; }
		if (it.trend) { h += '<span class="gwp-pl-ev">🔥 ' + esc(it.trend.title) + (it.trend.traffic ? ' · ' + esc(it.trend.traffic) : '') + '</span>'; }
		return h;
	}

	function card(it) {
		var fmt = P.formats[it.format] || it.format;
		var cat = it.cat && P.cats[it.cat] ? P.cats[it.cat] : '';
		var h = '<div class="gwp-pl-item is-' + esc(it.type) + ' is-st-' + esc(it.status) + '" data-id="' + esc(it.id) + '">';
		h += '<div class="gwp-pl-tags"><span class="gwp-pl-type">' + esc(P.types[it.type] || it.type) + '</span><span class="gwp-wr-badge">' + esc(fmt) + '</span>';
		h += '<span class="gwp-pl-src">' + esc(SRC[it.source] || it.source) + '</span>';
		h += '<button type="button" class="button-link gwp-pl-del" title="Hapus dari rencana" aria-label="Hapus">✕</button></div>';
		h += '<div class="gwp-pl-title">' + esc(it.title) + '</div>';
		if (it.kw) { h += '<div class="gwp-pl-meta">🔑 ' + esc(it.kw) + (cat ? ' · 📁 ' + esc(cat) : '') + '</div>'; }
		else if (cat) { h += '<div class="gwp-pl-meta">📁 ' + esc(cat) + '</div>'; }
		if (it.reason) { h += '<div class="gwp-pl-reason">' + esc(it.reason) + '</div>'; }
		var ev = evidence(it);
		if (ev) { h += '<div class="gwp-pl-evs">' + ev + '</div>'; }
		h += '<div class="gwp-pl-actions">';
		if (it.type === 'update') {
			if (it.edit_url) { h += '<a class="button button-small" href="' + esc(it.edit_url) + '" target="_blank">Edit artikel</a> '; }
			if (it.update_pid) { h += '<a class="button-link" href="' + esc(P.seoUrl + '&pid=' + it.update_pid + '&plan=' + encodeURIComponent(it.id)) + '">Saran di Peluang SEO</a>'; }
		} else if (it.status === 'plan') {
			h += '<button type="button" class="button button-small button-primary gwp-pl-send">→ Ide Artikel</button>';
		} else if (it.status === 'sent') {
			h += '<span class="gwp-pl-ok">✓ Di Ide Artikel</span> <a class="button-link" href="' + esc(P.ideasUrl) + '">buka</a>';
		} else if (it.status === 'published') {
			h += '<span class="gwp-pl-ok is-pub">✓ Sudah terbit' + (it.post_date ? ' · ' + esc(it.post_date) : '') + '</span> ';
			if (it.post_url) { h += '<a class="button-link" href="' + esc(it.post_url) + '" target="_blank">lihat</a> · '; }
			if (it.edit_url) { h += '<a class="button-link" href="' + esc(it.edit_url) + '" target="_blank">edit</a>'; }
		} else if (it.status === 'scheduled') {
			h += '<span class="gwp-pl-ok is-sched">🕒 Terjadwal' + (it.post_date ? ' · ' + esc(it.post_date) : '') + '</span> ';
			if (it.edit_url) { h += '<a class="button-link" href="' + esc(it.edit_url) + '" target="_blank">edit</a>'; }
		} else if (it.status === 'trashed') {
			h += '<span class="gwp-pl-gone">✕ Draft dihapus</span>';
		} else {
			h += '<span class="gwp-pl-ok">✓ Sudah jadi draft</span>';
			if (it.edit_url) { h += ' <a class="button-link" href="' + esc(it.edit_url) + '" target="_blank">buka draft</a>'; }
		}
		h += '</div></div>';
		return h;
	}

	function render(plan) {
		if (!plan || !plan.items || !Object.keys(plan.items).length) {
			$out.html(plan && plan.items ? '<p class="description">Rencana kosong.</p>' : '');
			return;
		}
		var items = Object.keys(plan.items).map(function (k) { return plan.items[k]; });
		var counts = { evergreen: 0, timely: 0, update: 0 }, pending = 0, st = { published: 0, scheduled: 0, drafted: 0 };
		items.forEach(function (it) {
			counts[it.type] = (counts[it.type] || 0) + 1;
			if (it.status === 'plan' && it.type !== 'update') { pending++; }
			if (st[it.status] !== undefined) { st[it.status]++; }
		});
		var h = '<div class="gwp-pl-head postbox"><div class="inside">';
		h += '<p><strong>Rencana ' + esc(plan.days[0].label) + ' – ' + esc(plan.days[6].label) + '</strong> · ' + items.length + ' artikel · ';
		h += Object.keys(P.types).map(function (t) { return '<span class="gwp-pl-type is-' + t + '">' + esc(P.types[t]) + ': ' + (counts[t] || 0) + '</span>'; }).join(' ') + '</p>';
		if (st.published || st.scheduled || st.drafted) {
			h += '<p class="gwp-pl-progress">Progres: <strong>' + st.published + '</strong> terbit · <strong>' + st.scheduled + '</strong> terjadwal · <strong>' + st.drafted + '</strong> masih draft</p>';
		}
		if (plan.summary) { h += '<p class="gwp-pl-summary">' + esc(plan.summary) + '</p>'; }
		var used = [];
		if (plan.used) {
			if (plan.used.gsc) { used.push('📈 ' + plan.used.gsc + ' kata kunci Search Console'); }
			if (plan.used.trends) { used.push('🔥 ' + plan.used.trends + ' topik Google Trends'); }
			if (plan.used.web) { used.push('🌐 riset web'); }
			if (plan.used.anime) { used.push('🎬 ' + plan.used.anime + ' anime di database'); }
		}
		if (used.length) { h += '<p class="description">Bahan: ' + used.join(' · ') + '</p>'; }
		if (plan.warn) { h += '<p class="gwp-wr-status is-warn">⚠ ' + esc(plan.warn) + '</p>'; }
		if (plan.note) { h += '<p class="description">ℹ ' + esc(plan.note) + '</p>'; }
		h += '<p><button type="button" class="button button-primary gwp-pl-sendall"' + (pending ? '' : ' disabled') + '>Kirim semua (' + pending + ') ke Ide Artikel</button> ';
		h += '<button type="button" class="button-link gwp-pl-clear">Hapus rencana</button></p>';
		h += '</div></div><div class="gwp-pl-grid">';
		plan.days.forEach(function (d, i) {
			var list = items.filter(function (it) { return it.day === i; }).sort(function (a, b) { return a.seq - b.seq; });
			h += '<div class="gwp-pl-day"><div class="gwp-pl-dayname">' + esc(d.label) + '</div>';
			h += list.length ? list.map(card).join('') : '<p class="description">—</p>';
			h += '</div>';
		});
		h += '</div>';
		$out.html(h);
	}

	function poll(job) {
		post('gwp_plan_poll', { job: job }).done(function (r) {
			var st = r && r.data ? r.data : {};
			if (st.status === 'running') { setTimeout(function () { poll(job); }, 3000); return; }
			$('#gwp_pl_go').prop('disabled', false);
			if (st.status === 'done') { status('Rencana siap.', 'ok'); render(st.data); }
			else { status(st.message || 'Proses terhenti. Coba lagi.', 'error'); }
		}).fail(function () { setTimeout(function () { poll(job); }, 5000); });
	}

	$('#gwp_pl_go').on('click', function () {
		var $b = $(this);
		if ($out.find('.gwp-pl-item').length && !window.confirm('Rencana yang ada akan diganti. Rencana yang sudah dikirim ke Ide Artikel tetap ada di sana. Lanjutkan?')) { return; }
		$b.prop('disabled', true);
		status('<span class="spinner is-active"></span>Mengumpulkan data SEO &amp; tren, lalu menyusun rencana… (±1–2 menit)');
		post('gwp_plan_start', {
			start: $('#gwp_pl_start').val(), per: $('#gwp_pl_per').val(), focus: $('#gwp_pl_focus').val(),
			gsc: $('#gwp_pl_gsc').is(':checked') ? 1 : 0, trends: $('#gwp_pl_trends').is(':checked') ? 1 : 0,
			web: $('#gwp_pl_web').is(':checked') ? 1 : 0, anime: $('#gwp_pl_anime').is(':checked') ? 1 : 0, geo: $('#gwp_pl_geo').val()
		}).done(function (r) {
			if (r && r.success && r.data && r.data.job) { poll(r.data.job); }
			else { $b.prop('disabled', false); status((r && r.data && r.data.message) || 'Gagal memulai.', 'error'); }
		}).fail(function () { $b.prop('disabled', false); status('Gagal menghubungi server.', 'error'); });
	});

	$out.on('click', '.gwp-pl-send', function () {
		var $b = $(this).prop('disabled', true).text('Mengirim…');
		post('gwp_plan_send', { id: $b.closest('.gwp-pl-item').data('id') }).done(function (r) {
			if (r && r.success) { render(r.data); } else { $b.prop('disabled', false).text('→ Ide Artikel'); alert((r && r.data && r.data.message) || 'Gagal.'); }
		});
	});
	$out.on('click', '.gwp-pl-sendall', function () {
		var $b = $(this).prop('disabled', true);
		post('gwp_plan_send_all').done(function (r) {
			if (r && r.success) { render(r.data.plan); status(r.data.count + ' rencana dikirim ke Ide Artikel. <a href="' + P.ideasUrl + '">Buka Ide Artikel</a>', 'ok'); }
			else { $b.prop('disabled', false); }
		});
	});
	$out.on('click', '.gwp-pl-del', function () {
		post('gwp_plan_remove', { id: $(this).closest('.gwp-pl-item').data('id') }).done(function (r) { if (r && r.success) { render(r.data); } });
	});
	$out.on('click', '.gwp-pl-clear', function () {
		if (!window.confirm('Hapus seluruh rencana minggu ini?')) { return; }
		post('gwp_plan_clear').done(function () { render(null); status(''); });
	});

	render(P.plan);
})(jQuery);

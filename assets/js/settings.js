/* global jQuery, GWP_SETTINGS */
(function ($) {
	'use strict';
	$(function () {
		$('.gwp-list-models').on('click', function () {
			var $btn = $(this);
			var $out = $($btn.data('out'));
			var $target = $($btn.data('target'));
			var $dl = $($btn.data('list'));
			$btn.prop('disabled', true);
			$out.text('Mengambil daftar model…');
			$.post(GWP_SETTINGS.ajax, { action: 'gwp_list_models', nonce: GWP_SETTINGS.nonce, provider: $btn.data('provider') })
				.done(function (res) {
					if (!res.success) { $out.text(res.data.message); return; }
					$dl.empty();
					var $p = $('<p>').text('Klik untuk memilih: ');
					res.data.forEach(function (m) {
						$dl.append($('<option>').attr('value', m.id).text(m.label));
						$p.append($('<a href="#" style="margin-right:10px">').text(m.id).attr('title', m.label).on('click', function (e) {
							e.preventDefault();
							$target.val(m.id);
						}));
					});
					$out.empty().append(res.data.length ? $p : 'Tidak ada model yang cocok.');
				})
				.fail(function () { $out.text('Gagal menghubungi server.'); })
				.always(function () { $btn.prop('disabled', false); });
		});
	});
})(jQuery);
(function ($) {
	'use strict';
	$(function () {
		$('#gwp_copy_script').on('click', function () {
			var ta = document.getElementById('gwp_script');
			var done = function () { $('#gwp_copy_ok').text('Tersalin ✓'); };
			if (navigator.clipboard && window.isSecureContext) {
				navigator.clipboard.writeText(ta.value).then(done, function () { ta.select(); document.execCommand('copy'); done(); });
			} else {
				ta.select(); document.execCommand('copy'); done();
			}
		});
	});
})(jQuery);
/* Sumber YouTube: kotak masuk video lama, riwayat, cek sekarang, buat draft. */
(function ($) {
	'use strict';
	$(function () {
		var $list = $('#gwp_yt_list');
		if (!$list.length) { return; }
		var timer = null;
		var ACTIVE = ['queued', 'step1', 'step2'];
		function esc(s) { return $('<div>').text(s == null ? '' : String(s)).html(); }
		function row(r) {
			var busy = ACTIVE.indexOf(r.state) > -1;
			var btn = '';
			if (r.can_make) {
				btn = '<button type="button" class="button button-small ' + (r.state === 'pending' ? 'button-primary ' : '') + 'gwp-yt-make" data-id="' + esc(r.id) + '">' +
					(r.edit ? 'Buat ulang' : (r.state === 'failed' ? 'Coba lagi' : 'Buat draft')) + '</button>';
			}
			if (r.state === 'pending') {
				btn += '<br><button type="button" class="button-link gwp-yt-skip" data-id="' + esc(r.id) + '" style="color:#b32d2e;margin-top:4px">Abaikan</button>';
			}
			return '<tr data-id="' + esc(r.id) + '">' +
				'<td style="width:130px"><a href="' + esc(r.watch) + '" target="_blank" rel="noopener"><img src="' + esc(r.thumb) + '" alt="" style="width:120px;border-radius:4px;display:block;background:#dcdcde;min-height:67px"></a></td>' +
				'<td><strong>' + esc(r.title) + '</strong>' + (r.short ? ' <span style="background:#8c1af6;color:#fff;font-size:10px;padding:0 6px;border-radius:3px;font-weight:600">Shorts</span>' : '') +
				'<br><span class="description">' + esc(r.date) + '</span> · <b style="color:' + esc(r.color) + '">' + esc(r.label) + '</b>' +
				(busy ? ' <span class="spinner is-active" style="float:none;margin:0 4px"></span>' : '') +
				(r.edit ? '<br>📝 <a href="' + esc(r.edit) + '">' + esc(r.post || 'Buka draft') + '</a>' : '') +
				(r.error ? '<br><span style="color:#b32d2e">' + esc(r.error) + '</span>' : '') +
				'</td><td style="width:110px;text-align:right">' + btn + '</td></tr>';
		}
		function render(d) {
			if (!d) { return; }
			var busy = false;
			(d.queue || []).concat(d.recent || []).forEach(function (r) { if (ACTIVE.indexOf(r.state) > -1) { busy = true; } });
			var h = '<h3 style="margin:8px 0">Video lama belum ada artikel (' + (d.queue || []).length + '/' + d.size + ')</h3>';
			h += (d.queue && d.queue.length)
				? '<table class="widefat striped"><tbody>' + d.queue.map(row).join('') + '</tbody></table>'
				: '<p class="description">Kosong. Klik "Cek sekarang" untuk mencari video lama yang belum punya artikel.</p>';
			if (d.recent && d.recent.length) {
				h += '<h3 style="margin:18px 0 8px">Diproses &amp; riwayat</h3><table class="widefat striped"><tbody>' + d.recent.map(row).join('') + '</tbody></table>';
			}
			$list.html(h);
			clearTimeout(timer);
			if (busy) { timer = setTimeout(poll, 6000); }
		}
		function poll() {
			$.post(GWP_SETTINGS.ajax, { action: 'gwp_yt_status', nonce: GWP_SETTINGS.nonce })
				.done(function (r) { if (r.success) { render(r.data.rows); } })
				.fail(function () { timer = setTimeout(poll, 15000); });
		}
		render($list.data('rows'));
		function failText(x) {
			var t = 'Gagal menghubungi server';
			if (x && x.status) { t += ' (HTTP ' + x.status + ')'; }
			var body = x && x.responseText ? $('<div>').html(x.responseText).text().replace(/\s+/g, ' ').trim() : '';
			if (body) { t += ': ' + body.slice(0, 200); }
			return t;
		}
		var checkTimer = null;
		function waitCheck(tries) {
			$.post(GWP_SETTINGS.ajax, { action: 'gwp_yt_status', nonce: GWP_SETTINGS.nonce })
				.done(function (r) {
					if (!r.success) { return; }
					render(r.data.rows);
					if (r.data.checking && tries < 100) {
						checkTimer = setTimeout(function () { waitCheck(tries + 1); }, 3000);
					} else {
						$('#gwp_yt_msg').text(r.data.message || 'Selesai.');
						$('#gwp_yt_check').prop('disabled', false);
					}
				})
				.fail(function (x) {
					if (tries < 100) { checkTimer = setTimeout(function () { waitCheck(tries + 1); }, 5000); }
					else { $('#gwp_yt_msg').text(failText(x)); $('#gwp_yt_check').prop('disabled', false); }
				});
		}
		$('#gwp_yt_check').on('click', function () {
			var $b = $(this).prop('disabled', true);
			$('#gwp_yt_msg').html('<span class="spinner is-active" style="float:none;margin:0 4px 0 0"></span>Mengecek video… (bisa sampai 1 menit)');
			clearTimeout(checkTimer);
			$.post(GWP_SETTINGS.ajax, { action: 'gwp_yt_check_now', nonce: GWP_SETTINGS.nonce })
				.done(function (r) {
					if (r && r.success) { setTimeout(function () { waitCheck(0); }, 2500); }
					else { $('#gwp_yt_msg').text(r && r.data ? r.data.message : 'Jawaban server tidak dikenali.'); $b.prop('disabled', false); }
				})
				.fail(function (x) {
					// Koneksi terputus/timeout: pengecekan mungkin tetap berjalan di server.
					if (!x.status || x.status >= 500) { setTimeout(function () { waitCheck(0); }, 3000); }
					else { $('#gwp_yt_msg').text(failText(x)); $b.prop('disabled', false); }
				});
		});
		$list.on('click', '.gwp-yt-make', function () {
			var $b = $(this);
			if ($b.text() === 'Buat ulang' && !window.confirm('Video ini sudah punya draft. Buat draft baru lagi?')) { return; }
			var label = $b.text();
			$b.prop('disabled', true).text('Mengantre…');
			$.post(GWP_SETTINGS.ajax, { action: 'gwp_yt_make', nonce: GWP_SETTINGS.nonce, id: $b.data('id') })
				.done(function (r) {
					if (r.success) { render(r.data.rows); } else { window.alert(r.data.message); $b.prop('disabled', false).text(label); }
				})
				.fail(function () { $b.prop('disabled', false).text(label); });
		});
		$list.on('click', '.gwp-yt-skip', function () {
			var $b = $(this);
			if (!window.confirm('Abaikan video ini? Video tidak akan ditawarkan lagi, dan kotak masuk diisi video lain.')) { return; }
			$b.closest('tr').css('opacity', 0.4);
			$.post(GWP_SETTINGS.ajax, { action: 'gwp_yt_forget', nonce: GWP_SETTINGS.nonce, id: $b.data('id') })
				.done(function (r) { if (r.success) { render(r.data.rows); } });
		});
	});
})(jQuery);
/* Tab halaman pengaturan. */
(function ($) {
	'use strict';
	$(function () {
		var $tabs = $('.gwp-tabs .nav-tab');
		if (!$tabs.length) { return; }
		var alias = { 'gwp-inbox': 'gmail', 'gwp-youtube': 'youtube' };
		function show(name, push) {
			if (!$tabs.filter('[data-tab="' + name + '"]').length) { name = 'ai'; }
			$tabs.removeClass('nav-tab-active').filter('[data-tab="' + name + '"]').addClass('nav-tab-active');
			$('.gwp-tab').removeClass('is-active').filter('[data-tab="' + name + '"]').addClass('is-active');
			$('.gwp-submit').toggleClass('is-hidden', name === 'riwayat' || name === 'pembaruan');
			var base = window.location.pathname + window.location.search.replace(/([?&])settings-updated=[^&]*&?/, '$1').replace(/[?&]$/, '');
			// Setelah disimpan, kembali ke tab yang sama.
			$('input[name="_wp_http_referer"]').val(base + '#tab-' + name);
			if (push && window.history.replaceState) { window.history.replaceState(null, '', '#tab-' + name); }
			try { window.localStorage.setItem('gwp_tab', name); } catch (e) {}
		}
		var h = window.location.hash.replace('#', '');
		var start = h.indexOf('tab-') === 0 ? h.slice(4) : (alias[h] || '');
		// Tab dari submenu (YouTube/RSS) atau ?tab= di URL.
		if (!start) { start = $('.wrap[data-gwp-tab]').attr('data-gwp-tab') || ''; }
		if (!start) { try { start = window.localStorage.getItem('gwp_tab') || 'ai'; } catch (e) { start = 'ai'; } }
		show(start, false);
		$tabs.on('click', function (e) { e.preventDefault(); show($(this).data('tab'), true); });
		$(window).on('hashchange', function () {
			var x = window.location.hash.replace('#', '');
			var t = x.indexOf('tab-') === 0 ? x.slice(4) : alias[x];
			if (t) { show(t, false); }
		});
		// Field wajib/tidak valid di tab tersembunyi: buka tab-nya agar pesan browser terlihat.
		$('.gwp-tab :input').on('invalid', function () { show($(this).closest('.gwp-tab').data('tab'), true); });
	});
})(jQuery);

/* Sumber RSS: tambah/hapus baris, contoh siap pakai, tombol Cek. */
(function ($) {
	'use strict';
	$(function () {
		var $tb = $('#gwp_rss_table tbody');
		if (!$tb.length) { return; }
		var seq = Date.now() % 100000;
		function addRow(v) {
			var html = $('#gwp_rss_tpl').html().replace(/__I__/g, 'n' + (seq++));
			var $r = $(html).appendTo($tb);
			if (v) {
				$r.find('.gwp-rss-name').val(v.name || '');
				$r.find('.gwp-rss-url').val(v.url || '');
				$r.find('.gwp-rss-label').val(v.label || '');
				$r.find('.gwp-rss-include').val(v.include || '');
				$r.find('.gwp-rss-exclude').val(v.exclude || '');
				$r.find('.gwp-rss-cats').val(v.cats || '');
				if (v.enabled === 0 || v.enabled === '0' || v.enabled === false) { $r.find('.gwp-rss-enabled').prop('checked', false); }
			}
			return $r;
		}

		/* ---- Impor / ekspor massal ---- */
		function currentFeeds() {
			return $tb.find('tr').map(function () {
				var $r = $(this);
				var url = $.trim($r.find('.gwp-rss-url').val() || '');
				if (!url) { return null; }
				return {
					name: $r.find('.gwp-rss-name').val(), url: url, label: $r.find('.gwp-rss-label').val(),
					include: $r.find('.gwp-rss-include').val(), exclude: $r.find('.gwp-rss-exclude').val(),
					cats: $r.find('.gwp-rss-cats').val(), enabled: $r.find('.gwp-rss-enabled').is(':checked') ? 1 : 0
				};
			}).get();
		}
		function parseBulk(text) {
			text = $.trim(text || '');
			if (!text) { return []; }
			if (text.charAt(0) === '[' || text.charAt(0) === '{') {
				var j = JSON.parse(text);
				if (!$.isArray(j)) { j = j.feeds || j.rss_feeds || [j]; }
				return j.filter(function (f) { return f && f.url; });
			}
			return text.split(/\r?\n/).map(function (line) {
				line = $.trim(line);
				if (!line || line.charAt(0) === '#') { return null; }
				var p = line.split('|').map(function (x) { return $.trim(x); });
				if (p.length === 1) { return /^https?:\/\//i.test(p[0]) ? { url: p[0] } : null; }
				var ui = /^https?:\/\//i.test(p[0]) ? 0 : 1; // boleh "URL | Nama ..." atau "Nama | URL ..."
				return { name: ui ? p[0] : (p[1] || ''), url: p[ui], label: p[2] || '', include: p[3] || '', exclude: p[4] || '', cats: p[5] || '' };
			}).filter(function (f) { return f && /^https?:\/\//i.test(f.url); });
		}
		function bulkStatus(t, err) { $('#gwp_rss_bulk_status').css('color', err ? '#b32d2e' : '#008a20').text(t); }
		function importFeeds(list, replace) {
			if (!list.length) { bulkStatus('Tidak ada feed yang bisa dibaca dari teks ini.', true); return; }
			if (replace) {
				if (!window.confirm('Ganti SEMUA feed yang ada dengan ' + list.length + ' feed ini?')) { return; }
				$tb.empty();
			}
			var have = {}, added = 0, skipped = 0;
			currentFeeds().forEach(function (f) { have[f.url.replace(/\/+$/, '').toLowerCase()] = 1; });
			list.forEach(function (f) {
				var k = String(f.url).replace(/\/+$/, '').toLowerCase();
				if (have[k]) { skipped++; return; }
				have[k] = 1;
				addRow(f).find('.gwp-rss-status').text('Diimpor.');
				added++;
			});
			if (!added) { bulkStatus('Semua feed (' + skipped + ') sudah ada di daftar — tidak ada yang ditambahkan.', true); return; }
			bulkStatus(added + ' feed ditambahkan' + (skipped ? ', ' + skipped + ' dilewati (sudah ada)' : '') + '. Menyimpan…');
			// Simpan langsung lewat tombol simpan pengaturan (halaman kembali ke tab RSS).
			setTimeout(function () { $tb.closest('form').find('[type=submit]').first().trigger('click'); }, 400);
		}
		$('.gwp-rss-pack').on('click', function () {
			var pack = (GWP_SETTINGS.rssPacks || {})[$(this).data('pack')];
			if (!pack) { return; }
			$('#gwp_rss_bulk_text').val(JSON.stringify(pack.feeds, null, 2));
			bulkStatus('Paket "' + pack.title + '" dimuat ke kotak teks (' + pack.feeds.length + ' feed). Periksa/ubah bila perlu, lalu klik Impor & simpan.');
		});
		$('#gwp_rss_import').on('click', function () {
			var list;
			try { list = parseBulk($('#gwp_rss_bulk_text').val()); } catch (e) { bulkStatus('JSON tidak valid: ' + e.message, true); return; }
			importFeeds(list, $('#gwp_rss_replace').is(':checked'));
		});
		$('#gwp_rss_file').on('change', function () {
			var f = this.files && this.files[0];
			if (!f) { return; }
			var rd = new FileReader();
			rd.onload = function () { $('#gwp_rss_bulk_text').val(rd.result); bulkStatus('File "' + f.name + '" dimuat. Klik Impor & simpan.'); };
			rd.readAsText(f);
			this.value = '';
		});
		$('#gwp_rss_export').on('click', function () {
			var list = currentFeeds();
			$('#gwp_rss_bulk_text').val(JSON.stringify(list, null, 2)).trigger('focus').select();
			bulkStatus(list.length + ' feed diekspor ke kotak teks — salin, lalu tempel di Impor pada website lain.');
		});
		$('#gwp_rss_download').on('click', function () {
			var blob = new Blob([JSON.stringify(currentFeeds(), null, 2)], { type: 'application/json' });
			var a = document.createElement('a');
			a.href = URL.createObjectURL(blob);
			a.download = 'rss-feeds-' + window.location.hostname + '.json';
			document.body.appendChild(a); a.click(); a.remove();
		});
		$('#gwp_rss_add').on('click', function () { addRow().find('.gwp-rss-name').trigger('focus'); });
		$('.gwp-rss-preset').on('click', function () {
			var d = $(this).data();
			var exists = $tb.find('.gwp-rss-url').filter(function () { return this.value === d.url; }).length;
			if (exists) { window.alert('Feed ini sudah ada di daftar.'); return; }
			var $r = addRow({ name: d.name, url: d.url, label: d.label, include: d.include, exclude: d.exclude });
			$r.find('.gwp-rss-status').text('Ditambahkan. Klik Cek untuk mencoba, lalu Simpan pengaturan.');
			$r[0].scrollIntoView({ behavior: 'smooth', block: 'center' });
		});
		$tb.on('click', '.gwp-rss-del', function () {
			if (window.confirm('Hapus feed ini? (berlaku setelah Simpan pengaturan)')) { $(this).closest('tr').remove(); }
		}).on('click', '.gwp-rss-check', function () {
			var $r = $(this).closest('tr'), $b = $(this).prop('disabled', true), $s = $r.find('.gwp-rss-status');
			var feed = {
				id: $r.find('.gwp-rss-id').val(), name: $r.find('.gwp-rss-name').val(), url: $r.find('.gwp-rss-url').val(),
				label: $r.find('.gwp-rss-label').val(), include: $r.find('.gwp-rss-include').val(),
				exclude: $r.find('.gwp-rss-exclude').val(), cats: $r.find('.gwp-rss-cats').val(), enabled: 1
			};
			$s.css('color', '').text('Mengecek feed…');
			$.post(GWP_SETTINGS.ajax, { action: 'gwp_rss_check', nonce: GWP_SETTINGS.nonce, feed: JSON.stringify(feed) })
				.done(function (r) {
					var ok = r.success && !r.data.error;
					$s.css('color', ok ? '#008a20' : '#b32d2e').text(r.success ? r.data.text : r.data.message);
					if (ok && r.data.title && !$r.find('.gwp-rss-name').val()) { $r.find('.gwp-rss-name').val(r.data.title); }
				})
				.fail(function (x) { $s.css('color', '#b32d2e').text('Gagal menghubungi server (HTTP ' + x.status + ').'); })
				.always(function () { $b.prop('disabled', false); });
		});

		$('#gwp_usage_reset').on('click', function () {
			if (!window.confirm('Hapus semua log pemakaian & perkiraan biaya?')) { return; }
			$.post(GWP_SETTINGS.ajax, { action: 'gwp_usage_reset', nonce: GWP_SETTINGS.nonce }).done(function () { location.reload(); });
		});

		// Perbaiki nama & alt gambar generik ("Auto Draft") secara bertahap.
		$('#gwp_fix_names').on('click', function () {
			var $b = $(this).prop('disabled', true), $st = $('#gwp_fix_names_status'), total = 0, scanned = 0, fixed = 0, skipped = 0;
			$st.text('Memeriksa…');
			var step = function (before) {
				$.post(GWP_SETTINGS.ajax, { action: 'gwp_fix_media_names', nonce: GWP_SETTINGS.nonce, before: before || 0 }).done(function (res) {
					if (!res.success) { $b.prop('disabled', false); $st.text((res.data && res.data.message) || 'Gagal.'); return; }
					var d = res.data;
					if (!before) { total = d.total; }
					scanned += d.scanned; fixed += d.fixed; skipped += d.skipped;
					var msg = 'Diperiksa ' + scanned + (total ? ' / ' + total : '') + ' gambar, diperbaiki ' + fixed + (skipped ? ', dilewati ' + skipped : '') + '.';
					if (d.done) { $b.prop('disabled', false); $st.text('Selesai. ' + msg); return; }
					$st.text(msg + ' …');
					step(d.before);
				}).fail(function () { $b.prop('disabled', false); $st.text('Gagal menghubungi server. Klik lagi untuk melanjutkan.'); });
			};
			step(0);
		});

		// Perbaiki featured image lama (< 1200 px) secara bertahap.
		var fixStop = false;
		$('#gwp_fix_featured_stop').on('click', function () { fixStop = true; });
		$('#gwp_fix_featured').on('click', function () {
			var $btn = $(this), $st = $('#gwp_fix_featured_status'), $log = $('#gwp_fix_featured_log'), $stop = $('#gwp_fix_featured_stop');
			var total = 0, scanned = 0, fixed = 0;
			fixStop = false;
			$btn.prop('disabled', true); $stop.prop('hidden', false); $log.empty();
			$st.text('Memeriksa…');
			var finish = function (msg) { $btn.prop('disabled', false); $stop.prop('hidden', true); $st.text(msg); };
			var step = function (before) {
				$.post(GWP_SETTINGS.ajax, { action: 'gwp_fix_featured', nonce: GWP_SETTINGS.nonce, before: before || 0 })
					.done(function (res) {
						if (!res.success) { finish(res.data.message); return; }
						var d = res.data;
						if (!before) { total = d.total; }
						scanned += d.scanned; fixed += d.fixed.length;
						d.fixed.forEach(function (f) { $log.prepend($('<li>').append($('<a target="_blank">').attr('href', f.url).text(f.title))); });
						var prog = 'Diperiksa ' + Math.min(scanned, total || scanned) + (total ? ' / ' + total : '') + ' artikel, diperbaiki ' + fixed + '.';
						if (d.done) { finish('Selesai. ' + prog); return; }
						if (fixStop) { finish('Dihentikan. ' + prog); return; }
						$st.text(prog + ' …');
						step(d.before);
					})
					.fail(function () { finish('Gagal menghubungi server (diperiksa ' + scanned + '). Klik lagi untuk melanjutkan.'); });
			};
			step(0);
		});
	});
})(jQuery);

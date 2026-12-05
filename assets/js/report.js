/* Laporan SEO — buat/perbarui laporan (job latar belakang), ringkasan AI, pengaturan email bulanan. */
(function ($) {
	'use strict';
	var R = window.GWPR || {};

	function post(action, data) {
		return $.post(R.ajax, $.extend({ action: action, nonce: R.nonce }, data || {}));
	}
	function status(id, msg, cls) {
		$(id).attr('class', 'gwp-wr-status' + (cls ? ' is-' + cls : '')).html(msg || '');
	}
	function err(r) {
		return (r && r.data && r.data.message) || 'Permintaan gagal. Coba lagi.';
	}

	/** Jalankan job lalu tunggu selesai. */
	function job(action, data, sid, busy, done) {
		status(sid, '<span class="spinner is-active"></span>' + busy);
		post(action, data).done(function (r) {
			if (!r || !r.success || !r.data || !r.data.job) { status(sid, err(r), 'error'); done(false); return; }
			var id = r.data.job, tries = 0;
			(function poll() {
				post('gwp_rep_poll', { job: id }).done(function (p) {
					var st = p && p.data ? p.data : {};
					if (st.status === 'running' && tries++ < 300) { setTimeout(poll, 3000); return; }
					if (st.status === 'done') { done(true, st.data); return; }
					status(sid, st.message || 'Proses terhenti. Coba lagi.', 'error');
					done(false);
				}).fail(function () { setTimeout(poll, 5000); });
			})();
		}).fail(function (x) { status(sid, 'Permintaan gagal (' + x.status + ').', 'error'); done(false); });
	}

	$('#gwp_rep_period').on('change', function () {
		window.location = $(this).data('base') + '&period=' + encodeURIComponent($(this).val());
	});

	function build() {
		var $b = $('#gwp_rep_build').prop('disabled', true);
		$('#gwp_rep_ai').prop('disabled', true);
		job('gwp_rep_build', { key: $b.data('key') }, '#gwp_rep_status', 'Mengambil data Search Console &amp; menghitung hasil… (±30–90 detik)', function (ok) {
			if (ok) { status('#gwp_rep_status', 'Selesai, memuat ulang…', 'ok'); window.location.reload(); return; }
			$b.prop('disabled', false);
			$('#gwp_rep_ai').prop('disabled', false);
		});
	}
	$('#gwp_rep_build').on('click', build);
	if ($('#gwp_rep_build').data('auto') === 1 || $('#gwp_rep_build').data('auto') === '1') { build(); }

	$('#gwp_rep_ai').on('click', function () {
		var $b = $(this).prop('disabled', true);
		job('gwp_rep_ai', { key: $b.data('key') }, '#gwp_rep_status', 'AI menulis ringkasan…', function (ok) {
			if (ok) { window.location.reload(); return; }
			$b.prop('disabled', false);
		});
	});

	function settings() {
		return { on: $('#gwp_rep_on').is(':checked') ? 1 : 0, to: $('#gwp_rep_to').val(), ai: $('#gwp_rep_aion').is(':checked') ? 1 : 0 };
	}
	$('#gwp_rep_save').on('click', function () {
		var $b = $(this).prop('disabled', true);
		post('gwp_rep_save_settings', settings()).done(function (r) {
			if (r && r.success) { $('#gwp_rep_to').val(r.data.to); status('#gwp_rep_set_status', r.data.message, 'ok'); }
			else { status('#gwp_rep_set_status', err(r), 'error'); }
		}).always(function () { $b.prop('disabled', false); });
	});
	$('#gwp_rep_test').on('click', function () {
		var $b = $(this).prop('disabled', true);
		post('gwp_rep_save_settings', settings()).always(function () {
			job('gwp_rep_send_test', {}, '#gwp_rep_set_status', 'Menyiapkan laporan bulan lalu &amp; mengirim email…', function (ok, data) {
				$b.prop('disabled', false);
				if (ok) { status('#gwp_rep_set_status', (data && data.message) || 'Email terkirim.', 'ok'); }
			});
		});
	});
})(jQuery);

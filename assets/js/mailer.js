/* global jQuery, GWP_MAIL */
(function ($) {
	'use strict';

	var autoChecked = null; // checkbox yang dicentang otomatis untuk pengirim rilis sebelumnya

	function parseAddr(raw) {
		raw = $.trim(raw || '');
		var m = /^\s*"?([^"<]*?)"?\s*<([^>]+)>/.exec(raw);
		return m ? { name: $.trim(m[1]), email: $.trim(m[2]).toLowerCase() } : { name: '', email: raw.toLowerCase() };
	}

	function guessCompany(email) {
		var d = (email.split('@')[1] || '').toLowerCase();
		if (!d || /^(gmail|googlemail|yahoo|ymail|hotmail|outlook|live|icloud|me|aol|proton(mail)?|gmx|zoho|mail)\./.test(d)) { return ''; }
		var p = d.split('.');
		while (p.length > 1 && (p[p.length - 1].length <= 3 || p[p.length - 1] === 'info' || p[p.length - 1] === 'asia')) { p.pop(); }
		var n = p[p.length - 1] || '';
		return n.replace(/[-_]/g, ' ').replace(/\b\w/g, function (c) { return c.toUpperCase(); });
	}

	function clearAuto() {
		if (autoChecked) {
			autoChecked.prop('checked', false).closest('li').removeClass('is-sender').find('.gwp-mail-src').remove();
			autoChecked = null;
		}
		$('#gwp_mail_sender').prop('hidden', true);
		$('#gwp_mail_new_add').prop('checked', false);
	}

	// Dipanggil saat rilis dari Kotak Masuk diproses.
	function onInbox(info) {
		clearAuto();
		var a = parseAddr(info.reply_to) ;
		if (!a.email || a.email.indexOf('@') < 0) { a = parseAddr(info.from); }
		if (!a.email || a.email.indexOf('@') < 0) { return; }
		var from = parseAddr(info.from);
		if (!a.name) { a.name = from.name; }

		var $li = $('#gwp_mail_list li').filter(function () { return $(this).data('email') === a.email; });
		if ($li.length) {
			var $cb = $li.find('input[type=checkbox]');
			if (GWP_MAIL.autoSender && !$cb.prop('checked') && !$li.hasClass('is-sent')) {
				$cb.prop('checked', true);
				autoChecked = $cb;
			}
			$li.addClass('is-sender').find('label').append('<span class="gwp-mail-src">pengirim rilis</span>');
			$li.prependTo('#gwp_mail_list');
			return;
		}
		$('#gwp_mail_new_name').val(a.name);
		$('#gwp_mail_new_company').val(guessCompany(a.email));
		$('#gwp_mail_new_email').val(a.email);
		$('#gwp_mail_new_add').prop('checked', !!GWP_MAIL.autoSender);
		$('#gwp_mail_sender').prop('hidden', false);
	}

	$(function () {
		if (!$('#gwp_mail_box').length) { return; }
		$(document).on('gwp:inbox', function (e, info) { onInbox(info || {}); });
		$(document).on('gwp:inbox-clear', clearAuto);
		$(document).on('gwp:company', function (e, company) {
			var $c = $('#gwp_mail_new_company');
			if (company && !$('#gwp_mail_sender').prop('hidden') && (!$c.val() || $c.val() === guessCompany($('#gwp_mail_new_email').val()))) {
				$c.val(company);
			}
		});

		// Centang manual = tidak lagi dianggap "otomatis".
		$('#gwp_mail_list').on('change', 'input[type=checkbox]', function () {
			if (autoChecked && this === autoChecked[0]) { autoChecked = null; }
		});

		$('#gwp_mail_filter').on('input', function () {
			var q = this.value.toLowerCase();
			$('#gwp_mail_list li').each(function () {
				var $li = $(this);
				$li.toggle(!q || $li.text().toLowerCase().indexOf(q) >= 0 || $li.find('input').prop('checked'));
			});
		});
	});
})(jQuery);

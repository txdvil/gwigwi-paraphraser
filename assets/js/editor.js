/* global jQuery, GWP, pdfjsLib, mammoth, tinymce */
(function ($) {
	'use strict';

	var state = { text: '', b64: '', file: null, hash: '', forceDupe: false, busy: false, docImages: [], extraImages: [], remoteImgs: [], sources: [], videos: [], multi: false, inboxId: 0, embargo: '', srcUrls: [] };
	var $file, $go, $status, $dupe, $result;

	function status(msg, type) {
		$status.removeClass('is-error is-ok is-busy is-warn').addClass(type ? 'is-' + type : '').html(msg || '');
	}

	function esc(s) {
		return $('<div>').text(s == null ? '' : String(s)).html();
	}

	function post(action, data) {
		return $.ajax({
			url: GWP.ajax,
			method: 'POST',
			timeout: 300000,
			data: $.extend({ action: action, nonce: GWP.nonce }, data)
		}).then(function (res) {
			if (res && res.success) { return res.data; }
			return $.Deferred().reject({ message: (res && res.data && res.data.message) || 'Terjadi kesalahan.' }).promise();
		}, function (xhr, textStatus) {
			var msg = 'Permintaan gagal (' + (xhr.status || textStatus) + ').';
			if (xhr.status === 413) { msg = 'File terlalu besar untuk server (post_max_size ' + GWP.postMaxMb + ' MB).'; }
			if (xhr.responseJSON && xhr.responseJSON.data && xhr.responseJSON.data.message) { msg = xhr.responseJSON.data.message; }
			if (textStatus === 'timeout') { msg = 'Waktu habis menunggu Gemini. Coba lagi atau pilih artikel lebih pendek.'; }
			return $.Deferred().reject({ message: msg }).promise();
		});
	}

	/* Jalankan task di server sebagai job latar belakang, lalu cek hasilnya tiap 3 detik. */
	function runJob(task, data, label) {
		var d = $.Deferred();
		var started = Date.now();
		var maxMs = 17 * 60 * 1000; // server sendiri melapor error setelah ±16 menit
		var misses = 0;

		post('gwp_start', $.extend({ task: task }, data)).then(function (r) {
			(function tick() {
				setTimeout(function () {
					post('gwp_poll', { job: r.job }).then(function (p) {
						misses = 0;
						if (p.status === 'running') {
							if (label) { status(label + ' (' + Math.round((Date.now() - started) / 1000) + ' detik)', 'busy'); }
							if (Date.now() - started > maxMs) {
								d.reject({ message: 'Proses terlalu lama (>17 menit). Coba lagi atau pilih artikel lebih pendek.' });
								return;
							}
							tick();
						} else if (p.status === 'error') {
							d.reject({ message: p.message });
						} else {
							d.resolve(p.data);
						}
					}, function (e) {
						// Gangguan jaringan sesaat saat polling: coba lagi beberapa kali.
						if (++misses < 5) { tick(); } else { d.reject(e); }
					});
				}, 3000);
			})();
		}, function (e) { d.reject(e); });

		return d.promise();
	}

	// Isi halaman RSS yang berhasil diambil → sumber teks, gambar, video.
	function applyRssPage(d, it) {

		if (d.type === 'file') {
			return extractFile(b64ToFile(d.b64, d.name, d.mime)).then(function (r) { addSource('FILE DARI ' + it.from + ': ' + d.name, r); });
		}
		if (d.via) { state.viaAI = { provider: d.via, why: d.why || '' }; }
		addSource('HALAMAN RILIS (' + it.from + '): ' + (d.title || it.subject).slice(0, 120), { text: 'Judul: ' + (d.title || it.subject) + '\nURL: ' + d.url + (d.date ? '\nTanggal terbit: ' + d.date : '') + '\n\n' + d.text, images: [], videos: d.videos || [], name: d.title });
		if (d.video_search) { state.videoFound = d.video_search; }
		// Halaman hanya terbaca sedikit: tambahkan isi dari feed bila lebih lengkap.
		if (d.thin) {
			var fb = $.trim(it.body || '');
			if (fb && fb.split(/\s+/).length > (d.words || 0) + 20) {
				state.sources.push({ label: 'ISI DARI FEED RSS (' + it.from + ')', text: 'Judul: ' + it.subject + '\nURL: ' + it.url + '\n\n' + fb });
			} else {
				state.thinWarn = d.words;
			}
		}
		return remoteImages(d.images, d.url || it.url, d.img_ctx, true).then(function (l) { state.remoteImgs = state.remoteImgs.concat(l); });
	}

	// Tombol "Coba lagi" pada peringatan halaman gagal: ambil ulang halaman dan ganti ringkasan feed.
	$(document).on('click', '.gwp-retry-page', function () {
		var it = state.retryItem;
		if (!it || !it.url) { return; }
		$go.prop('disabled', true);
		fetchPage(it.url, 'Mengambil ulang halaman dari ' + esc(it.from) + '…').then(function (d) {
			state.sources = state.sources.filter(function (x) { return !/^(RINGKASAN FEED|ISI DARI FEED RSS) \(/.test(x.label || ''); });
			return applyRssPage(d, it);
		}).then(function () {
			state.pageFail = '';
			state.weak = '';
			var warn = state.thinWarn || state.viaAI;
			status('Halaman berhasil diambil. Rilis siap: ' + sourceSummary() + thinNote(), warn ? 'warn' : 'ok');
			$go.prop('disabled', !state.sources.length);
			autoParaphrase();
		}, function (e) {
			state.pageFail = (e.message || 'gagal').replace(/\s*Simpan halaman sebagai PDF[^]*$/, '').slice(0, 400);
			status('Rilis siap: ' + sourceSummary() + thinNote(), 'warn');
			$go.prop('disabled', !state.sources.length);
		});
	});

	/*
	 * Ambil halaman sumber sebagai job latar belakang: unduh + baca lewat AI bisa >60 detik dan dulu
	 * terputus oleh batas waktu server (HTTP 500/504). Gangguan sementara dicoba ulang otomatis sekali.
	 */
	function fetchPage(url, label) {
		var attempt = function () {
			return runJob('fetch_url', { url: url }, label).then(null, function (e) {
				// Server lama/atau job gagal dimulai: pakai permintaan langsung.
				if (/Task tidak dikenal/.test(e.message || '')) { return post('gwp_fetch_url', { url: url }); }
				return $.Deferred().reject(e).promise();
			});
		};
		return attempt().then(null, function (e) {
			if (/Permintaan gagal|HTTP 5\d\d|HTTP 429|tidak ditemukan|kedaluwarsa|Waktu habis|timed? ?out|cURL error 28|Kesalahan server/i.test(e.message || '')) {
				status('Gagal mengambil halaman (' + esc(e.message) + '). Mencoba lagi…', 'busy');
				return $.Deferred(function (d) { setTimeout(function () { attempt().then(d.resolve, d.reject); }, 4000); }).promise();
			}
			return $.Deferred().reject(e).promise();
		});
	}

	/* ---------- Ekstraksi ---------- */

	function readBuffer(file) {
		return new Promise(function (resolve, reject) {
			var r = new FileReader();
			r.onload = function () { resolve(r.result); };
			r.onerror = function () { reject(new Error('Gagal membaca file.')); };
			r.readAsArrayBuffer(file);
		});
	}

	function toBase64(buf) {
		var bytes = new Uint8Array(buf), bin = '', step = 0x8000;
		for (var i = 0; i < bytes.length; i += step) {
			bin += String.fromCharCode.apply(null, bytes.subarray(i, i + step));
		}
		return btoa(bin);
	}

	function extractPdf(buf) {
		pdfjsLib.GlobalWorkerOptions.workerSrc = GWP.worker;
		return pdfjsLib.getDocument({ data: new Uint8Array(buf.slice(0)) }).promise.then(function (pdf) {
			var pages = [];
			var chain = Promise.resolve();
			for (var p = 1; p <= pdf.numPages; p++) {
				(function (n) {
					chain = chain.then(function () {
						status('Membaca PDF halaman ' + n + '/' + pdf.numPages + '…', 'busy');
						return pdf.getPage(n).then(function (page) {
							return page.getTextContent().then(function (tc) {
								var out = '';
								tc.items.forEach(function (it) {
									out += it.str + (it.hasEOL ? '\n' : ' ');
								});
								pages.push(out.replace(/[ \t]+/g, ' ').replace(/\n{3,}/g, '\n\n').trim());
							});
						});
					});
				})(p);
			}
			return chain.then(function () { return { text: pages.join('\n\n'), pdf: pdf }; });
		});
	}

	function extractDocx(buf) {
		return mammoth.extractRawText({ arrayBuffer: buf }).then(function (r) {
			return { text: r.value.replace(/\n{3,}/g, '\n\n').trim(), buf: buf };
		});
	}

	/* ---------- Ekstraksi gambar dari file ---------- */

	var MIN_W = 400, MIN_H = 250, MAX_SIDE = 1600, MAX_DOC_IMAGES = 8;

	// Gambar (img/canvas/bitmap) -> data URL JPEG, diperkecil maks. 1600 px.
	function toJpeg(source, w, h) {
		var scale = Math.min(1, MAX_SIDE / Math.max(w, h));
		var c = document.createElement('canvas');
		c.width = Math.round(w * scale);
		c.height = Math.round(h * scale);
		var ctx = c.getContext('2d');
		ctx.fillStyle = '#fff';
		ctx.fillRect(0, 0, c.width, c.height);
		ctx.drawImage(source, 0, 0, c.width, c.height);
		return { data: c.toDataURL('image/jpeg', 0.86), w: c.width, h: c.height };
	}

	function loadImg(src) {
		return new Promise(function (resolve) {
			var im = new Image(), done = false;
			var fin = function (v) { if (!done) { done = true; resolve(v); } };
			// Tanpa Referer: banyak CDN media (mis. Koreaboo) menolak gambar yang dibuka dari situs lain (anti-hotlink).
			im.referrerPolicy = 'no-referrer';
			im.onload = function () { fin(im); };
			im.onerror = function () { fin(null); };
			setTimeout(function () { fin(null); }, 15000);
			im.src = src;
		});
	}

	function pdfObjToCanvas(img) {
		if (!img || !img.width || !img.height) { return null; }
		var c = document.createElement('canvas');
		c.width = img.width;
		c.height = img.height;
		var ctx = c.getContext('2d');
		if (img.bitmap) {
			ctx.drawImage(img.bitmap, 0, 0);
			return c;
		}
		if (!img.data) { return null; }
		var id = ctx.createImageData(img.width, img.height), d = id.data, src = img.data, i, j;
		if (img.kind === 3) { // RGBA
			d.set(src.subarray ? src.subarray(0, d.length) : src);
		} else if (img.kind === 2) { // RGB
			for (i = 0, j = 0; j < d.length; i += 3, j += 4) {
				d[j] = src[i]; d[j + 1] = src[i + 1]; d[j + 2] = src[i + 2]; d[j + 3] = 255;
			}
		} else {
			return null; // 1-bit (masker/logo hitam putih): lewati.
		}
		ctx.putImageData(id, 0, 0);
		return c;
	}

	function extractPdfImages(pdf) {
		var out = [], seen = {};
		var maxPages = Math.min(pdf.numPages, 20);
		var chain = Promise.resolve();
		var OPS = pdfjsLib.OPS;
		for (var p = 1; p <= maxPages; p++) {
			(function (n) {
				chain = chain.then(function () {
					if (out.length >= MAX_DOC_IMAGES) { return; }
					return pdf.getPage(n).then(function (page) {
						return page.getOperatorList().then(function (ops) {
							var names = [];
							for (var i = 0; i < ops.fnArray.length; i++) {
								if (ops.fnArray[i] === OPS.paintImageXObject || ops.fnArray[i] === OPS.paintJpegXObject) {
									names.push(ops.argsArray[i][0]);
								}
							}
							return Promise.all(names.map(function (name) {
								return new Promise(function (resolve) {
									var store = String(name).indexOf('g_') === 0 ? page.commonObjs : page.objs;
									var done = false;
									var finish = function (v) { if (!done) { done = true; resolve(v); } };
									try { store.get(name, finish); } catch (e) { finish(null); }
									setTimeout(function () { finish(null); }, 5000);
								}).then(function (img) {
									if (!img || img.width < MIN_W || img.height < MIN_H) { return; }
									var key = img.width + 'x' + img.height;
									if (seen[key]) { return; }
									seen[key] = true;
									var c = pdfObjToCanvas(img);
									if (c && out.length < MAX_DOC_IMAGES) { out.push(toJpeg(c, c.width, c.height)); }
								});
							}));
						});
					});
				}).catch(function () {});
			})(p);
		}
		return chain.then(function () { return out; });
	}

	function extractDocxImages(buf) {
		return mammoth.convertToHtml({ arrayBuffer: buf }).then(function (r) {
			var srcs = [];
			$('<div>').html(r.value).find('img').each(function () {
				var s = this.getAttribute('src') || '';
				if (s.indexOf('data:image/') === 0) { srcs.push(s); }
			});
			return Promise.all(srcs.slice(0, 20).map(loadImg));
		}).then(function (imgs) {
			var out = [], seen = {};
			imgs.forEach(function (im) {
				if (!im || im.naturalWidth < MIN_W || im.naturalHeight < MIN_H || out.length >= MAX_DOC_IMAGES) { return; }
				var key = im.naturalWidth + 'x' + im.naturalHeight;
				if (seen[key]) { return; }
				seen[key] = true;
				out.push(toJpeg(im, im.naturalWidth, im.naturalHeight));
			});
			return out;
		});
	}

	/* ---------- Sumber: file, isi email, file tambahan (bisa gabungan) ---------- */

	var YT_RE = /(?:youtube\.com\/(?:watch\?(?:[^\s"'<>]*&)?v=|shorts\/|live\/|embed\/|v\/)|youtu\.be\/|youtube-nocookie\.com\/embed\/)([A-Za-z0-9_-]{11})/gi;

	function ytIds(text) {
		var out = [], m;
		YT_RE.lastIndex = 0;
		while ((m = YT_RE.exec(text || ''))) { if (out.indexOf(m[1]) < 0) { out.push(m[1]); } }
		return out;
	}

	// Hyperlink tersembunyi di PDF (anotasi link).
	function pdfLinks(pdf) {
		var urls = [], chain = Promise.resolve();
		for (var p = 1; p <= Math.min(pdf.numPages, 40); p++) {
			(function (n) {
				chain = chain.then(function () {
					return pdf.getPage(n).then(function (page) {
						return Promise.all([page.getAnnotations(), page.getTextContent()]);
					}).then(function (r) {
						var items = (r[1] && r[1].items) || [];
						r[0].forEach(function (a) {
							var u = a.url || a.unsafeUrl;
							if (!u) { return; }
							// Teks di baris yang sama dengan link (mis. "Watch the launch trailer here").
							var y = a.rect ? (a.rect[1] + a.rect[3]) / 2 : null;
							var label = y === null ? '' : items.filter(function (it) { return Math.abs(it.transform[5] - y) < 12; }).map(function (it) { return it.str; }).join(' ');
							urls.push({ url: String(u), label: label });
						});
					}).catch(function () {});
				});
			})(p);
		}
		return chain.then(function () { return urls; });
	}

	function decodeURIComponentSafe(u) { try { return decodeURIComponent(u); } catch (e) { return u; } }

	// Hyperlink di DOCX.
	function docxLinks(buf) {
		return mammoth.convertToHtml({ arrayBuffer: buf }).then(function (r) {
			var urls = [];
			$('<div>').html(r.value).find('a[href]').each(function () {
				var $p = $(this).closest('p, li, td, h1, h2, h3, h4');
				urls.push({ url: this.getAttribute('href'), label: $(this).text() + ' | ' + ($p.length ? $p.text() : '') });
			});
			return urls;
		});
	}

	function fileError(file) {
		var ext = file.name.toLowerCase().split('.').pop();
		if (ext === 'doc') { return 'Format .doc (Word lama) belum didukung di upload manual. Buka di Word/Google Docs lalu simpan sebagai .docx. (Lampiran .doc dari Gmail dikonversi otomatis.)'; }
		if (ext !== 'pdf' && ext !== 'docx') { return 'Hanya file PDF atau DOCX.'; }
		if (file.size > GWP.maxMb * 1048576) { return 'File lebih dari ' + GWP.maxMb + ' MB.'; }
		return '';
	}

	// Ekstrak satu file → { name, text, images, videos, b64 }.
	function extractFile(file) {
		var ext = file.name.toLowerCase().split('.').pop();
		return readBuffer(file).then(function (buf) {
			var job = ext === 'pdf' ? extractPdf(buf) : extractDocx(buf);
			return job.then(function (res) {
				var text = res.text;
				var scanned = ext === 'pdf' && text.replace(/\s/g, '').length < 200;
				status('Mencari gambar & link di ' + esc(file.name) + '…', 'busy');
				var imgJob = scanned ? Promise.resolve([]) : (ext === 'pdf' ? extractPdfImages(res.pdf) : extractDocxImages(res.buf));
				var linkJob = ext === 'pdf' ? pdfLinks(res.pdf) : docxLinks(res.buf);
				return Promise.all([imgJob.catch(function () { return []; }), linkJob.catch(function () { return []; })]).then(function (r) {
					var links = r[1] || [];
					var out = { name: file.name, text: scanned ? '' : text, images: r[0], videos: ytIds(text + '\n' + links.map(function (l) { return l.url; }).join('\n')), b64: '' };
					if (scanned) {
						var mb = (file.size * 1.37) / 1048576;
						if (GWP.postMaxMb && mb > GWP.postMaxMb) {
							throw new Error('PDF ' + file.name + ' sepertinya hasil scan (tanpa teks) dan terlalu besar untuk dikirim (batas server ' + GWP.postMaxMb + ' MB).');
						}
						out.b64 = toBase64(buf);
					}
					// Link tersembunyi ("here", "Watch trailer", bit.ly, …): cek di server apakah menuju video YouTube.
					var cands = links.filter(function (l) { return /^https?:\/\//i.test(l.url) && !ytIds(decodeURIComponentSafe(l.url)).length; }).slice(0, 20);
					if (!cands.length) { return out; }
					status('Memeriksa ' + cands.length + ' link di ' + esc(file.name) + '…', 'busy');
					return post('gwp_resolve_links', { links: JSON.stringify(cands) }).then(function (d) {
						(d.ids || []).forEach(function (v) { if (out.videos.indexOf(v) < 0) { out.videos.push(v); } });
						return out;
					}, function () { return out; });
				});
			});
		});
	}

	function addSource(label, r) {
		if (r.text) { state.sources.push({ label: label, text: r.text }); }
		if (r.b64 && !state.b64) { state.b64 = r.b64; }
		state.docImages = state.docImages.concat(r.images || []);
		(r.videos || []).forEach(function (v) { if (state.videos.indexOf(v) < 0) { state.videos.push(v); } });
		if (!state.file) { state.file = { name: r.name }; }
	}

	function composeText() {
		if (!state.multi && state.sources.length === 1) { return state.sources[0].text; }
		return state.sources.map(function (s) { return '=== ' + s.label + ' ===\n' + s.text; }).join('\n\n');
	}

	function sourceSummary() {
		var words = 0, cjk = 0;
		state.sources.forEach(function (s) {
			words += s.text.split(/\s+/).length;
			cjk += (s.text.match(/[\u3040-\u30ff\u3400-\u9fff\uac00-\ud7af]/g) || []).length;
		});
		var parts = [];
		// Teks Jepang/Korea/Mandarin tidak memakai spasi: tampilkan jumlah karakter.
		var size = cjk > words ? '±' + cjk.toLocaleString('id-ID') + ' karakter' : '±' + words.toLocaleString('id-ID') + ' kata';
		if (state.sources.length) { parts.push(state.sources.length + ' sumber teks (' + size + ')'); }
		if (state.b64) { parts.push('1 PDF hasil scan (dibaca langsung oleh ' + GWP.provider + ')'); }
		var imgs = state.docImages.length + state.extraImages.length + state.remoteImgs.length;
		if (imgs) { parts.push(imgs + ' gambar'); }
		if (state.videos.length) { parts.push(state.videos.length + ' video YouTube'); }
		var long = composeText().length > GWP.chunk ? ' Dokumen panjang: akan diproses per bagian.' : '';
		return parts.join(', ') + '.' + long;
	}

	function handleFile(file) {
		var append = !!state.inboxId; // saat rilis Kotak Masuk aktif, file tambahan digabung.
		if (!append) { reset(); }
		if (!file) { return; }
		var err = fileError(file);
		if (err) { status(err, 'error'); return; }
		if (!append) {
			$('.gwp-drop-text').html('<strong>' + esc(file.name) + '</strong> (' + fmtSize(file.size) + ')');
		}
		status('Membaca ' + esc(file.name) + '…', 'busy');
		$go.prop('disabled', true);
		extractFile(file).then(function (r) {
			addSource(append ? 'FILE TAMBAHAN: ' + r.name : 'DOKUMEN: ' + r.name, r);
			if (append) { $('#gwp_inbox_detail .gwp-added').append($('<li>').text('＋ ' + r.name)); }
			status((append ? 'Ditambahkan ke rilis. ' : 'Siap: ') + sourceSummary(), 'ok');
			$go.prop('disabled', !state.sources.length && !state.b64);
		}).catch(function (e) {
			status(esc(e.message || 'Gagal membaca file.'), 'error');
			$go.prop('disabled', !state.sources.length && !state.b64);
		});
	}

	/* ---------- Sumber dari URL ---------- */
	function b64ToFile(b64, name, mime) {
		var bin = atob(b64), len = bin.length, arr = new Uint8Array(len);
		for (var i = 0; i < len; i++) { arr[i] = bin.charCodeAt(i); }
		return new File([arr], name, { type: mime });
	}

	function setAutoSource(name) {
		var cur = $.trim($('#gwp_source').val());
		if (!cur || cur === state.autoSource || cur === lastAutoSource) {
			var val = name || 'Sumber web';
			$('#gwp_source').val(val);
			state.autoSource = val;
			lastAutoSource = val;
		}
		state.srcKind = 'web';
	}

	// Peringatan bila halaman web hanya terbaca sedikit (dimuat dengan JavaScript / dilindungi).
	// Halaman dibaca lewat AI (server diblokir / halaman JavaScript) atau terpaksa memakai ringkasan feed.
	function viaNote() {
		var out = '';
		if (state.viaAI) {
			out += '<br>ℹ Halaman dibaca lewat AI (' + esc(state.viaAI.provider) + ') karena ' + esc(state.viaAI.why.replace(/\.$/, '')) + '. Cek kembali angka & nama di draft.';
		}
		if (state.pageFail) {
			out += '<br>⚠ Halaman rilis tidak bisa dibuka (' + esc(state.pageFail) + ') — hanya memakai <strong>ringkasan dari feed RSS</strong>.'
				+ (state.retryItem ? ' <button type="button" class="button button-small gwp-retry-page">↻ Coba lagi</button>' : '')
				+ '<br>Bila tetap gagal: buka linknya, salin isi artikel ke <strong>Tempel teks</strong>, atau simpan sebagai PDF lalu upload.';
		}
		// Catatan hanya ditampilkan sekali, tapi tanda "sumber lemah" disimpan untuk parafrase otomatis.
		if (state.pageFail) { state.weak = 'fail'; }
		state.viaAI = null;
		state.pageFail = '';
		return out;
	}

	function thinNote() {
		var v = viaNote();
		if (state.videoFound && state.videoFound.length) {
			v += '<br>▶ Video di halaman tidak terbaca, dicari di YouTube: ' + state.videoFound.map(esc).join('; ') + '. Periksa videonya sebelum terbit.';
			state.videoFound = null;
		}
		if (!state.thinWarn) { return v; }
		var n = state.thinWarn;
		state.thinWarn = 0;
		if (!state.weak) { state.weak = 'thin'; }
		return v + '<br>⚠ Dari halaman web hanya terbaca ±' + n + ' kata (halaman dimuat dengan JavaScript atau dibatasi). Buka halamannya, salin isi artikel, lalu tambahkan lewat <strong>Tempel teks</strong> di atas, atau simpan sebagai PDF lalu upload.';
	}

	// URL halaman sumber → hyperlink rel="nofollow" di baris "Sumber:" artikel.
	function addSrcUrl(u) {
		u = $.trim(u || '');
		if (/^https?:\/\//i.test(u) && state.srcUrls.indexOf(u) < 0) { state.srcUrls.push(u); }
	}

	function fetchUrl() {
		var url = $.trim($('#gwp_url').val());
		if (!url) { $('#gwp_url').trigger('focus'); return; }
		// URL pertama memulai sumber baru; URL berikutnya ditambahkan (mis. rilis + halaman produk).
		var append = state.sources.length > 0 || !!state.b64;
		if (!append) { reset(); $('#gwp_file').val(''); }
		var $btn = $('#gwp_url_go').prop('disabled', true);
		status('Mengambil halaman ' + esc(url) + '…', 'busy');
		$go.prop('disabled', true);
		fetchPage(url, 'Mengambil halaman ' + esc(url) + '…').then(function (d) {
			if (d.type === 'file') {
				var file = b64ToFile(d.b64, d.name, d.mime);
				return extractFile(file).then(function (r) {
					state.multi = state.multi || append;
					addSource('FILE DARI URL: ' + d.name, r);
					addSrcUrl(d.url || url);
					if (!append) { setAutoSource(d.site); }
					return { label: '📄 ' + d.name, ok: true };
				});
			}
			var head = 'Judul halaman: ' + d.title + '\nURL: ' + d.url + (d.date ? '\nTanggal terbit halaman: ' + d.date : '');
			state.multi = state.multi || append;
			addSource('HALAMAN WEB: ' + (d.title || d.url).slice(0, 120), { text: head + '\n\n' + d.text, images: [], videos: d.videos || [], name: d.title || d.url });
			if (d.video_search) { state.videoFound = d.video_search; }
			if (d.thin) { state.thinWarn = d.words; }
			if (d.via) { state.viaAI = { provider: d.via, why: d.why || '' }; }
			addSrcUrl(d.url || url);
			if (!append) { setAutoSource(d.site); }
			if (!state.file || !state.file.name) { state.file = { name: (d.title || d.url).slice(0, 80) }; }
			return remoteImages(d.images, d.url || url).then(function (l) {
				state.remoteImgs = state.remoteImgs.concat(l);
				return { label: '🌐 ' + (d.title || d.url), ok: true };
			});
		}).then(function (row) {
			$('#gwp_url_list').prop('hidden', false).append($('<li>').text('✓ ' + row.label));
			$('#gwp_url').val('');
			var thin = !!state.thinWarn || !!state.viaAI;
			status((append ? 'Ditambahkan. ' : 'Siap: ') + sourceSummary() + thinNote(), thin ? 'warn' : 'ok');
		}, function (e) {
			$('#gwp_url_list').prop('hidden', false).append($('<li class="is-err">').text('✗ ' + url + ': ' + (e.message || 'gagal')));
			status(esc(e.message || 'Gagal mengambil URL.'), 'error');
		}).always(function () {
			$btn.prop('disabled', false);
			$go.prop('disabled', !state.sources.length && !state.b64);
		});
	}

	function reset() {
		state = { text: '', b64: '', file: null, hash: '', forceDupe: false, busy: false, docImages: [], extraImages: [], remoteImgs: [], sources: [], videos: [], multi: false, inboxId: 0, embargo: '', srcUrls: [] };
		$go.prop('disabled', true);
		$dupe.prop('hidden', true).empty();
		$('#gwp_inbox_id').val('');
		$('#gwp_inbox_list li').removeClass('is-active');
		$('#gwp_inbox_detail').remove();
		$(document).trigger('gwp:inbox-clear');
		$('.gwp-drop-text').html('Pilih atau seret file <strong>PDF / DOCX</strong>');
		$('#gwp_url_list').prop('hidden', true).empty();
	}

	/* ---------- Kotak Masuk (rilis dari Gmail) ---------- */

	var inboxItems = [];
	var lastAutoSource = ''; // isian otomatis terakhir di kolom Sumber (boleh ditimpa saat ganti rilis)

	function fileUrl(id, idx) {
		return GWP.ajax + '?action=gwp_inbox_file&nonce=' + encodeURIComponent(GWP.nonce) + '&id=' + id + '&idx=' + idx;
	}

	function fmtSize(b) { return b < 1048576 ? Math.max(1, Math.round(b / 1024)) + ' KB' : (b / 1048576).toFixed(1) + ' MB'; }

	function senderName(from) {
		var m = /^\s*"?([^"<]+?)"?\s*</.exec(from || '');
		return $.trim(m ? m[1] : (from || '').replace(/<.*>/, ''));
	}

	function isDoc(f) { return f.ext === 'pdf' || f.ext === 'docx'; }

	function addrEmail(raw) {
		var m = /<([^>]+)>/.exec(raw || '');
		return $.trim(m ? m[1] : (raw || '')).toLowerCase();
	}

	// Tebakan sementara dari domain (pr@samsung.co.id → Samsung); domain email umum diabaikan.
	function domainCompany(email) {
		var d = (email.split('@')[1] || '').toLowerCase();
		if (!d || /^(gmail|googlemail|yahoo|ymail|hotmail|outlook|live|icloud|me|aol|proton(mail)?|gmx|zoho|mail)\./.test(d)) { return ''; }
		var p = d.split('.');
		while (p.length > 1 && (p[p.length - 1].length <= 3 || p[p.length - 1] === 'info' || p[p.length - 1] === 'asia')) { p.pop(); }
		return (p[p.length - 1] || '').replace(/[-_]/g, ' ').replace(/\b\w/g, function (c) { return c.toUpperCase(); });
	}

	/**
	 * Nama perusahaan pengirim rilis: kolom "Perusahaan" di daftar kontak (pasti),
	 * atau tebakan sementara dari domain (nanti diperbaiki AI dari isi press release).
	 */
	function senderCompany(it) {
		var emails = [addrEmail(it.reply_to), addrEmail(it.from)].filter(function (e) { return e.indexOf('@') > 0; });
		var contacts = (window.GWP_MAIL && GWP_MAIL.contacts) || [];
		for (var i = 0; i < emails.length; i++) {
			for (var j = 0; j < contacts.length; j++) {
				if (contacts[j].company && contacts[j].email.toLowerCase() === emails[i]) {
					return { name: contacts[j].company, sure: !contacts[j].auto };
				}
			}
		}
		var guess = '';
		emails.forEach(function (e) { guess = guess || domainCompany(e); });
		return { name: guess, sure: false };
	}

	var inboxFilter = '';

	// Tombol filter per label (tampil bila ada lebih dari satu label).
	function renderChips() {
		$('#gwp_inbox_chips').remove();
		var counts = {}, order = [];
		inboxItems.forEach(function (it) {
			(it.labels || []).forEach(function (l) {
				if (!counts[l.name]) { counts[l.name] = { n: 0, color: l.color }; order.push(l.name); }
				counts[l.name].n++;
			});
		});
		if (order.length < 2) { inboxFilter = ''; return; }
		if (inboxFilter && !counts[inboxFilter]) { inboxFilter = ''; }
		var $c = $('<div id="gwp_inbox_chips" class="gwp-chips">');
		$c.append($('<button type="button" class="gwp-chip" data-label="">').toggleClass('is-on', !inboxFilter).html('Semua <b>' + inboxItems.length + '</b>'));
		order.forEach(function (name) {
			$c.append($('<button type="button" class="gwp-chip">').attr('data-label', name).toggleClass('is-on', inboxFilter === name)
				.append($('<i>').css('background', counts[name].color)).append(document.createTextNode(name + ' ')).append($('<b>').text(counts[name].n)));
		});
		$c.insertBefore('#gwp_inbox_list');
	}

	function renderInbox() {
		renderChips();
		var $list = $('#gwp_inbox_list').empty();
		$('#gwp_inbox_count').text(inboxItems.length).prop('hidden', !inboxItems.length);
		if (!inboxItems.length) {
			$list.append($('<li class="gwp-hint gwp-inbox-empty">').html('Tidak ada rilis baru dalam ' + esc(GWP.inboxDays) + ' hari terakhir. <a href="' + esc(GWP.inboxSettings) + '">Atur Kotak Masuk Gmail</a>'));
			return;
		}
		inboxItems.forEach(function (it) {
			var docs = it.files.filter(isDoc).length;
			var imgs = it.files.length - docs + it.img_urls.length;
			var locked = it.links.filter(function (l) { return l.locked; }).length;
			var tags = [];
			if (it.kind === 'rss') { tags.push('🌐 web'); } else if (it.has_body) { tags.push('✉'); }
			if (docs) { tags.push('📄' + docs); }
			if (imgs) { tags.push('🖼' + imgs); }
			if (it.videos.length) { tags.push('▶' + it.videos.length); }
			if (it.links.length) { tags.push('🔗' + it.links.length + (locked ? ' 🔒' + locked : '')); }
			if (it.skipped.length) { tags.push('⚠' + it.skipped.length); }

			var $li = $('<li>').attr('data-id', it.id).data('labels', (it.labels || []).map(function (l) { return l.name; }));
			if (inboxFilter && $li.data('labels').indexOf(inboxFilter) < 0) { $li.hide(); }
			(it.labels || []).forEach(function (l) {
				$li.append($('<span class="gwp-label">').css('background', l.color).text(l.name));
			});
			$li.append($('<div class="gwp-inbox-subj">').text(it.subject).attr('title', it.subject_orig ? it.subject_orig : it.subject));
			if (it.subject_orig) { $li.append($('<div class="gwp-inbox-orig">').text(it.subject_orig)); }
			$li.append($('<div class="gwp-inbox-meta">').text((it.kind === 'rss' ? it.from : senderName(it.from)) + ' · ' + it.date + (it.matched && it.matched.length ? ' · 🔎 ' + it.matched.slice(0, 3).join(', ') : '')).attr('title', it.date_full || ''));
			if (it.published) {
				$li.append($('<div class="gwp-inbox-pub">').text('⚠ Mungkin sudah ' + (it.published.status === 'future' ? 'terjadwal' : 'tayang') + ': ')
					.append($('<a target="_blank" rel="noopener">').attr('href', it.published.link).text(it.published.title)));
			}
			$li.append($('<div class="gwp-inbox-actions">')
				.append($('<button type="button" class="gwp-icon-btn gwp-icon-process gwp-inbox-process" title="Proses rilis" aria-label="Proses rilis"><span class="dashicons dashicons-edit" aria-hidden="true"></span></button>').data('id', it.id))
				.append($('<span class="gwp-inbox-tags">').text(tags.join('  ')).attr('title', 'email / dokumen / gambar / video / link cloud / lampiran bermasalah'))
				.append($('<button type="button" class="gwp-icon-btn gwp-icon-dismiss gwp-inbox-dismiss" title="Abaikan (hapus dari daftar)" aria-label="Abaikan"><span class="dashicons dashicons-trash" aria-hidden="true"></span></button>').data('id', it.id)));
			$list.append($li);
		});
	}

	function loadInbox(include) {
		$('#gwp_inbox_list').html('<li class="gwp-hint">Memuat…</li>');
		return post('gwp_inbox_list', { include: typeof include === 'number' ? include : 0 }).then(function (items) {
			inboxItems = items;
			renderInbox();
		}, function (e) {
			$('#gwp_inbox_list').html('').append($('<li class="gwp-hint">').text(e.message));
		});
	}

	function fetchBlob(url) {
		return fetch(url, { credentials: 'same-origin' }).then(function (r) {
			if (!r.ok) { throw new Error('Gagal mengambil file (' + r.status + ').'); }
			return r.blob();
		});
	}

	function blobToCandidate(blob) {
		var u = URL.createObjectURL(blob);
		return loadImg(u).then(function (im) {
			URL.revokeObjectURL(u);
			return im && im.naturalWidth >= MIN_W && im.naturalHeight >= MIN_H ? toJpeg(im, im.naturalWidth, im.naturalHeight) : null;
		});
	}

	// Gambar yang di-link di HTML email (dihosting pengirim): cek ukuran di browser.
	// Gambar dari halaman/email. Yang gagal dimuat browser (diblokir anti-hotlink) tetap dipakai:
	// server yang mengunduhnya dengan Referer halaman asli. Gambar pertama (og:image) selalu dipertahankan.
	// all = true (artikel RSS): semua gambar yang gagal dimuat browser tetap dipakai (diunduh server dengan Referer).
	function remoteImages(urls, ref, ctx, all) {
		return Promise.all((urls || []).slice(0, 12).map(function (u, i) {
			var c = ctx && ctx[i] ? String(ctx[i]) : '';
			return loadImg(u).then(function (im) {
				if (!im) { return ref && (all || i < 4) ? { url: u, w: 0, h: 0, ref: ref, ctx: c } : null; }
				return (im.naturalWidth >= MIN_W && im.naturalHeight >= MIN_H) || (i === 0 && im.naturalWidth >= 200) ? { url: u, w: im.naturalWidth, h: im.naturalHeight, ref: ref || '', ctx: c } : null;
			});
		})).then(function (l) { return l.filter(Boolean); });
	}

	// Kunci gambar tanpa ukuran/kueri (og:image sering sama dengan gambar pertama di isi).
	function imgKey(u) {
		var b = String(u || '').split('?')[0].split('#')[0].split('/').pop().toLowerCase();
		return b.replace(/-\d{2,4}x\d{2,4}(?=\.[a-z0-9]+$)/, '').replace(/-(scaled|large|medium|thumb|thumbnail)(?=\.[a-z0-9]+$)/, '') || u;
	}

	// Daftar gambar RSS yang dipakai: pertama = featured, sisanya disisipkan di artikel ([GAMBAR:n]).
	function rssList() {
		var seen = {}, out = [];
		(state.remoteImgs || []).forEach(function (im) {
			var k = imgKey(im.url);
			if (seen[k] || out.length >= 12) { return; }
			seen[k] = 1; out.push(im);
		});
		return out;
	}

	var MARK_P = /<p>\s*(?:<strong>)?\s*\[GAMBAR:\s*(\d+)\s*\]\s*(?:<\/strong>)?\s*<\/p>\s*/gi;
	function stripMarks(html) { return String(html).replace(MARK_P, '').replace(/\[GAMBAR:\s*\d+\s*\]/gi, ''); }

	// Versi editor dari GWP_Images::place_marks(): ganti [GAMBAR:n] dengan gambar; yang tidak ditandai AI
	// disebar di antara paragraf dengan urutan sumber tetap terjaga.
	function placeMarks(html, figs, total) {
		var used = {};
		html = String(html).replace(MARK_P, function (m, n) {
			n = parseInt(n, 10);
			if (!figs[n] || used[n]) { return ''; }
			used[n] = 1;
			return figs[n] + '\n';
		}).replace(/\[GAMBAR:\s*\d+\s*\]/gi, '');
		var left = Object.keys(figs).map(Number).filter(function (n) { return !used[n]; }).sort(function (a, b) { return a - b; });
		if (!left.length) { return html; }
		var slots = [], re = /<\/p>/gi, m, k = 0;
		while ((m = re.exec(html))) {
			if (k++ === 0) { continue; }
			var start = html.toLowerCase().lastIndexOf('<p', m.index);
			var para = start < 0 ? '' : html.slice(start, m.index);
			var next = html.slice(m.index + 4, m.index + 204).replace(/^\s+/, '');
			if (/<img/i.test(para) || /^(<p>\s*<img|\[caption|<figure)/i.test(next)) { continue; }
			slots.push(m.index + 4);
		}
		if (slots.length > 1 && !html.slice(slots[slots.length - 1]).trim()) { slots.pop(); } // jangan di paling bawah artikel
		var placed = {};
		Object.keys(used).forEach(function (n) { var at = html.indexOf(figs[n]); if (at >= 0) { placed[n] = at; } });
		var ins = {}, taken = {}, prev = -1;
		left.forEach(function (n) {
			var lo = prev, hi = Infinity;
			Object.keys(placed).forEach(function (pn) { pn = Number(pn); if (pn < n) { lo = Math.max(lo, placed[pn]); } else if (pn > n) { hi = Math.min(hi, placed[pn]); } });
			var want = (n - 0.5) / Math.max(1, total) * slots.length, best = -1, bd = Infinity;
			slots.forEach(function (off, i) {
				if (off <= lo || off >= hi || taken[off]) { return; }
				if (Math.abs(i - want) < bd) { bd = Math.abs(i - want); best = off; }
			});
			if (best < 0 && hi !== Infinity) { best = hi; }
			if (best < 0) { for (var j = 0; j < slots.length; j++) { if (slots[j] > lo) { best = slots[j]; break; } } }
			if (best < 0) { best = slots.length ? slots[slots.length - 1] : html.length; }
			taken[best] = 1; prev = best;
			(ins[best] = ins[best] || []).push(figs[n]);
		});
		Object.keys(ins).map(Number).sort(function (a, b) { return b - a; }).forEach(function (pos) {
			html = html.slice(0, pos) + '\n' + ins[pos].join('\n') + html.slice(pos);
		});
		return html;
	}

	function editorHtml(next) {
		var ed = window.tinymce && tinymce.get('content');
		var visual = ed && !ed.isHidden();
		if (next === undefined) { return visual ? ed.getContent() : $('#content').val(); }
		if (visual) { ed.setContent(next); ed.save(); ed.fire('change'); }
		$('#content').val(next).trigger('change');
	}

	// Panel detail rilis aktif: link cloud (+password), lampiran bermasalah, file tambahan.
	function renderInboxDetail(it) {
		$('#gwp_inbox_detail').remove();
		var $d = $('<div id="gwp_inbox_detail" class="gwp-inbox-detail">');
		if (it.url) {
			$d.append($('<p class="gwp-link-ok">').text('🌐 Halaman asli: ').append($('<a target="_blank" rel="noopener noreferrer">').attr('href', it.url).text(it.url.length > 50 ? it.url.slice(0, 48) + '…' : it.url)));
		}
		var manual = it.links.filter(function (l) { return l.status !== 'done'; });
		var auto = it.links.filter(function (l) { return l.status === 'done'; });
		auto.forEach(function (l) {
			$d.append($('<p class="gwp-link-ok">').text('✓ ' + l.host + ': ' + l.note));
		});
		manual.forEach(function (l) {
			var $row = $('<div class="gwp-link">');
			$row.append($('<div class="gwp-link-host">').text((l.locked ? '🔒 ' : '🔗 ') + l.host));
			$row.append($('<a target="_blank" rel="noopener noreferrer" class="gwp-link-url">').attr('href', l.url).text(l.url.length > 46 ? l.url.slice(0, 44) + '…' : l.url));
			if (l.password) {
				var $pw = $('<input type="text" readonly class="gwp-pw">').val(l.password);
				$row.append($('<div class="gwp-pw-row">').append('<span>Password:</span>').append($pw)
					.append($('<button type="button" class="button button-small gwp-copy-pw">Salin</button>')));
			}
			$row.append($('<div class="gwp-hint">').text(l.note));
			$d.append($row);
		});
		it.skipped.forEach(function (s) {
			$d.append($('<p class="gwp-skip">').text('⚠ ' + s.name + ': ' + s.reason));
		});
		var need = manual.length || it.skipped.length;
		$d.append($('<p class="gwp-hint">').text(need
			? 'Unduh file yang diperlukan, lalu seret ke kolom upload di bawah: file otomatis digabung ke rilis ini.'
			: 'Ada file lain? Seret ke kolom upload di bawah untuk digabung ke rilis ini.'));
		$d.append('<ul class="gwp-added"></ul>');
		$('#gwp_inbox_list li[data-id="' + it.id + '"]').append($d);
	}

	function processInbox(id) {
		var base = inboxItems.filter(function (x) { return x.id === id; })[0] || {};
		reset();
		$('#gwp_file').val('');
		status('Menyiapkan rilis' + (base.links && base.links.length ? ' (mencoba mengunduh link cloud)…' : '…'), 'busy');
		$('.gwp-inbox-process').prop('disabled', true);

		return post('gwp_inbox_fetch', { id: id }).then(function (it) {
			state.inboxId = it.id;
			state.multi = true;
			$('#gwp_inbox_id').val(it.id);
			$('#gwp_inbox_list li').removeClass('is-active').filter('[data-id="' + it.id + '"]').addClass('is-active');
			$('.gwp-drop-text').html('<strong>＋ Tambah file ke rilis ini</strong> (PDF/DOCX)');
			var isRss = it.kind === 'rss';
			var co = isRss ? { name: '', sure: false } : senderCompany(it); // RSS: AI menentukan nama perusahaan dari isi rilis.
			var cur = $.trim($('#gwp_source').val());
			if (!cur || cur === state.autoSource || cur === lastAutoSource) {
				var val = isRss ? (it.from || 'Sumber web') : 'Press release' + (co.name ? ' ' + co.name : '');
				$('#gwp_source').val(val);
				state.autoSource = val;
				lastAutoSource = val;
			}
			state.sourceSure = co.sure;
			state.srcKind = isRss ? 'web' : 'email';
			state.file = { name: (it.subject || 'rilis').slice(0, 80) };
			state.rssMode = isRss;
			if (isRss && it.url) {
				addSrcUrl(it.url);
				// Item RSS: ambil halaman aslinya utuh; ringkasan feed hanya cadangan.
				status('Mengambil halaman rilis dari ' + esc(it.from) + '… (bila situs memblokir, AI akan membacanya — bisa ±30 detik)', 'busy');
				state.retryItem = it;
				var pageJob = fetchPage(it.url, 'Mengambil halaman rilis dari ' + esc(it.from) + '…').then(function (d) {
					return applyRssPage(d, it);
				}, function (e) {
					state.pageFail = (e.message || 'gagal').replace(/\s*Simpan halaman sebagai PDF[^]*$/, '').slice(0, 400);
					it.skipped.push({ name: 'Halaman ' + it.url, reason: e.message + ' — memakai ringkasan dari feed.' });
					if ($.trim(it.body)) { state.sources.push({ label: 'RINGKASAN FEED (' + it.from + ')', text: 'Judul: ' + it.subject + '\nURL: ' + it.url + '\n\n' + it.body }); }
				});
				return pageJob.then(function () {
					return remoteImages(it.img_urls).then(function (l) { state.remoteImgs = state.remoteImgs.concat(l); });
				}).then(function () {
					it.videos.forEach(function (v) { if (state.videos.indexOf(v) < 0) { state.videos.push(v); } });
					if (it.video_search && !state.videoFound) { state.videoFound = it.video_search; }
					renderInboxDetail(it);
					var ok = state.sources.length || state.b64;
					var warn = state.thinWarn || state.viaAI || state.pageFail;
					status(ok ? 'Rilis siap: ' + sourceSummary() + thinNote() : 'Halaman rilis tidak bisa dibaca. Buka linknya, salin teksnya ke Tempel teks, atau simpan sebagai PDF lalu upload.', ok ? (warn ? 'warn' : 'ok') : 'error');
					$go.prop('disabled', !ok);
				});
			}
			if ($.trim(it.body)) {
				state.sources.push({ label: 'ISI EMAIL (subjek: ' + it.subject + ')', text: it.body });
			}
			it.videos.concat(ytIds(it.body)).forEach(function (v) { if (state.videos.indexOf(v) < 0) { state.videos.push(v); } });

			// Dokumen satu per satu (urut), gambar & gambar ber-link paralel.
			var chain = Promise.resolve();
			it.files.filter(isDoc).forEach(function (f) {
				chain = chain.then(function () {
					status('Membaca ' + esc(f.name) + '…', 'busy');
					return fetchBlob(fileUrl(it.id, f.idx)).then(function (blob) {
						var file = new File([blob], f.name, { type: f.ext === 'pdf' ? 'application/pdf' : 'application/octet-stream' });
						return extractFile(file);
					}).then(function (r) {
						addSource((f.cloud ? 'FILE DARI LINK CLOUD: ' : 'LAMPIRAN: ') + f.name, r);
					}).catch(function (e) {
						it.skipped.push({ name: f.name, reason: e.message });
					});
				});
			});
			var imgFiles = it.files.filter(function (f) { return !isDoc(f); }).slice(0, MAX_DOC_IMAGES);
			var imgJob = Promise.all(imgFiles.map(function (f) {
				return fetchBlob(fileUrl(it.id, f.idx)).then(blobToCandidate).catch(function () { return null; });
			})).then(function (l) { state.extraImages = l.filter(Boolean); });
			var remoteJob = remoteImages(it.img_urls).then(function (l) { state.remoteImgs = l; });

			return Promise.all([chain, imgJob, remoteJob]).then(function () {
				renderInboxDetail(it);
				$(document).trigger('gwp:inbox', [{ from: it.from, reply_to: it.reply_to || '', subject: it.subject }]);
				var ok = state.sources.length || state.b64;
				status(ok ? 'Rilis siap: ' + sourceSummary() : 'Belum ada teks yang bisa diproses. Unduh file dari link di atas lalu seret ke kolom upload.', ok ? 'ok' : 'error');
				$go.prop('disabled', !ok);
			});
		}).then(function () {
			$('.gwp-inbox-process').prop('disabled', false);
			autoParaphrase();
		}, function (e) {
			status(esc(e.message || 'Gagal memuat rilis.'), 'error');
			$('.gwp-inbox-process').prop('disabled', false);
		});
	}

	// Proses rilis dari Kotak Masuk → langsung parafrase begitu sumber siap (bisa dimatikan di pengaturan).
	function autoParaphrase() {
		if (!GWP.autoParaphrase || !state.inboxId || state.busy || $go.prop('disabled')) { return; }
		var $st = $status;
		// Halaman sumber gagal dibuka / hanya terbaca sedikit: jangan tulis artikel otomatis dari ringkasan feed.
		if (state.pageFail || state.weak) {
			$st.append(state.weak === 'thin'
				? '<br><strong>Parafrase otomatis ditunda</strong> karena isi halaman sumber hanya terbaca sedikit. Tambahkan isi lengkapnya lewat <strong>Tempel teks</strong> atau upload PDF, lalu klik <strong>Parafrase &amp; isi editor</strong>.'
				: '<br><strong>Parafrase otomatis ditunda</strong> karena halaman sumber gagal dibuka. Klik ↻ Coba lagi (parafrase berjalan otomatis bila berhasil) atau <strong>Parafrase &amp; isi editor</strong> untuk memakai ringkasan feed.');
			return;
		}
		$st.append('<br>▶ Memulai parafrase otomatis…');
		setTimeout(function () { if (!state.busy && !$go.prop('disabled')) { $go.trigger('click'); } }, 800);
	}

	/* ---------- Chunking ---------- */

	function splitChunks(text, size) {
		var paras = text.split(/\n{2,}/), chunks = [], cur = '';
		paras.forEach(function (p) {
			while (p.length > size) { // paragraf super panjang
				if (cur) { chunks.push(cur); cur = ''; }
				chunks.push(p.slice(0, size));
				p = p.slice(size);
			}
			if ((cur + '\n\n' + p).length > size && cur) {
				chunks.push(cur);
				cur = p;
			} else {
				cur = cur ? cur + '\n\n' + p : p;
			}
		});
		if (cur) { chunks.push(cur); }
		return chunks;
	}

	function buildNotes(text) {
		var size = Math.max(8000, Math.floor(GWP.chunk / 2));
		var chunks = splitChunks(text, size);
		var notes = [];
		var chain = $.Deferred().resolve().promise();
		chunks.forEach(function (c, i) {
			chain = chain.then(function () {
				var label = 'Meringkas bagian ' + (i + 1) + '/' + chunks.length + '…';
				status(label, 'busy');
				return runJob('notes', { chunk: c, index: i, total: chunks.length }, label).then(function (d) {
					notes.push('## Bagian ' + (i + 1) + '\n' + d.notes);
				});
			});
		});
		return chain.then(function () { return notes.join('\n\n'); });
	}

	/* ---------- Isi editor Classic ---------- */

	function editorHasContent() {
		var ed = window.tinymce && tinymce.get('content');
		var html = ed && !ed.isHidden() ? ed.getContent() : $('#content').val();
		return $.trim($('<div>').html(html || '').text()).length > 0;
	}

	// Sorot klaim [CEK: …] dengan latar kuning agar tidak terlewat saat menyunting.
	function markCek(html) {
		return String(html || '').replace(/(<mark class="gwp-cek">)?\[CEK:[^\]<]*\]/g, function (m, open) {
			return open ? m : '<mark class="gwp-cek">' + m + '</mark>';
		});
	}

	function setContent(html, mode) {
		var ed = window.tinymce && tinymce.get('content');
		var visual = ed && !ed.isHidden();
		var current = visual ? ed.getContent() : $('#content').val();
		var next = (mode === 'append' && $.trim(current)) ? current + '\n' + html : html;
		if (visual) {
			ed.setContent(next);
			ed.save();
			ed.fire('change');
		}
		$('#content').val(next).trigger('change');
	}

	// Peringatan sebelum terbit bila masih ada penanda yang belum diselesaikan.
	$(document).on('click', '#publish', function (e) {
		var ed = window.tinymce && tinymce.get('content');
		var html = ed && !ed.isHidden() ? ed.getContent() : $('#content').val();
		var cek = (String(html).match(/\[CEK:/g) || []).length;
		var todo = (String(html).match(/\[TAMBAHKAN:/g) || []).length;
		var emb = parseInt($('#gwp_embargo_ts').val(), 10) || 0;
		if (emb && emb * 1000 > Date.now()) {
			// Tanggal di kotak Terbitkan = waktu zona situs → ubah ke timestamp UTC.
			var pickTs = Date.UTC(parseInt($('#aa').val(), 10), parseInt($('#mm').val(), 10) - 1, parseInt($('#jj').val(), 10), parseInt($('#hh').val(), 10), parseInt($('#mn').val(), 10)) / 1000 - (GWP.tzOffset || 0);
			if (pickTs < emb - 60 && !window.confirm('Artikel ini masih EMBARGO sampai ' + ($('#gwp_embargo_ts').data('label') || 'waktu embargo') + '.\n\nTanggal terbit yang dipilih lebih awal dari embargo. Tetap terbitkan?')) {
				e.preventDefault();
				e.stopImmediatePropagation();
				return;
			}
		}
		if ((cek || todo) && !window.confirm('Masih ada ' + (cek ? cek + ' klaim [CEK: …]' : '') + (cek && todo ? ' dan ' : '') + (todo ? todo + ' penanda [TAMBAHKAN: …]' : '') + ' di artikel.\n\nTetap terbitkan?')) {
			e.preventDefault();
			e.stopImmediatePropagation();
		}
	});

	// Slug (URL) berisi focus keyword — dinilai Rank Math/Yoast. Hanya untuk post yang belum terbit.
	function setSlug(slug) {
		if ($('#original_post_status').val() === 'publish') { return; }
		var $pn = $('#post_name');
		if (!$pn.length) { $pn = $('<input type="hidden" name="post_name" id="post_name">').appendTo('#post'); }
		var cur = $.trim($pn.val());
		if (cur && cur !== state.autoSlug) { return; } // slug yang diketik manual tidak ditimpa
		$pn.val(slug);
		state.autoSlug = slug;
		$('#editable-post-name, #editable-post-name-full').text(slug);
		try {
			var rm = window.wp && window.wp.data && window.wp.data.select('rank-math') && window.wp.data.dispatch('rank-math');
			if (rm && rm.updatePermalink) { rm.updatePermalink(slug); }
		} catch (e) { /* abaikan */ }
	}

	function setTitle(title) {
		var $t = $('#title');
		$t.val(title).trigger('input').trigger('change');
		$('#title-prompt-text').addClass('screen-reader-text');
	}

	$(function () {
		if (GWP.titleAlts && GWP.titleAlts.length && $('#title').val()) { titleAlts($('#title').val(), GWP.titleAlts); }
	});

	// Judul alternatif dari AI: klik untuk memakai; judul semula tetap bisa dipilih lagi.
	function titleAlts(main, alts) {
		$('#gwp_title_alts').remove();
		alts = (alts || []).filter(Boolean);
		if (!alts.length || !$('#titlewrap').length) { return; }
		var all = [main].concat(alts);
		var $box = $('<div id="gwp_title_alts" style="margin:6px 0 10px;font-size:13px;line-height:2"><strong>Pilihan judul:</strong> </div>');
		all.forEach(function (t, i) {
			var $b = $('<button type="button" class="button button-small" style="margin:0 6px 4px 0;white-space:normal;text-align:left;height:auto;line-height:1.5;padding:3px 8px">')
				.text(t + ' (' + t.length + ')').attr('data-t', t).toggleClass('button-primary', i === 0);
			$box.append($b);
		});
		$box.on('click', 'button', function () {
			setTitle($(this).attr('data-t'));
			$box.find('button').removeClass('button-primary');
			$(this).addClass('button-primary');
		});
		$box.append('<span class="description" style="display:block">Angka = jumlah karakter. Pastikan judul yang dipilih tetap memuat focus keyword.</span>');
		$('#titlewrap').after($box);
	}

	// Centang kategori pilihan AI di kotak Kategori (kategori bawaan "Uncategorized" dilepas).
	function setCategories(ids, names) {
		if (!ids || !ids.length) { return; }
		var $box = $('#categorychecklist');
		if (!$box.length) { return; }
		var hit = 0;
		ids.forEach(function (id) {
			var $cb = $box.find('input[type=checkbox][value="' + parseInt(id, 10) + '"]');
			if ($cb.length) { $cb.prop('checked', true).trigger('change'); hit++; }
		});
		if (!hit) { return; }
		var def = String(GWP.defaultCat || '');
		if (def && ids.map(String).indexOf(def) === -1) {
			$box.find('input[type=checkbox][value="' + def + '"]').prop('checked', false).trigger('change');
		}
		// Kategori terpilih juga dicentang di tab "Most Used" bila ada.
		$('#categorychecklist-pop input[type=checkbox]').each(function () {
			$(this).prop('checked', ids.map(String).indexOf(this.value) > -1);
		});
		state.catNames = names || [];
	}

	function addTags(tags) {
		if (!tags || !tags.length) { return; }
		var $in = $('#new-tag-post_tag');
		if (!$in.length) { return; }
		$in.val(tags.join(', '));
		$in.closest('.tagsdiv').find('.tagadd').trigger('click');
	}

	/* Isi langsung kolom Yoast SEO / Rank Math di editor (tanpa perlu simpan dulu). */
	function syncSeoPlugins(kw, desc) {
		var done = [];
		var wpData = window.wp && window.wp.data;

		// Yoast: field tersembunyi yang dikirim saat post disimpan.
		var $ykw = $('#yoast_wpseo_focuskw'), $ydesc = $('#yoast_wpseo_metadesc');
		if ($ykw.length || $ydesc.length) {
			if (kw) { $ykw.val(kw).trigger('change'); }
			if (desc) { $ydesc.val(desc).trigger('change'); }
			done.push('Yoast');
		}
		// Yoast: store React (supaya tampilan kotak Yoast & analisis SEO ikut ter-update).
		try {
			var y = wpData && wpData.select('yoast-seo/editor') && wpData.dispatch('yoast-seo/editor');
			if (y) {
				if (kw && y.setFocusKeyword) { y.setFocusKeyword(kw); }
				if (desc && y.updateData) { y.updateData({ description: desc }); }
				if (done.indexOf('Yoast') < 0) { done.push('Yoast'); }
			}
		} catch (e) { /* versi Yoast berbeda: field tersembunyi di atas tetap dipakai */ }

		// Rank Math: kolom Focus Keyword memakai Tagify. Isi lewat Tagify agar tampilan DAN data Rank Math ikut berubah
		// (mengubah store saja tidak memperbarui kolom yang terlihat).
		var rmBox = document.getElementById('rank_math_metabox');
		var tagify = null;
		if (rmBox) {
			var els = rmBox.querySelectorAll('input, textarea');
			for (var i = 0; i < els.length; i++) { if (els[i].__tagify) { tagify = els[i].__tagify; break; } }
		}
		var rmKwDone = false;
		if (kw && tagify) {
			try {
				var cur = (tagify.value || []).map(function (t) { return t.value; }).join(',');
				if (!cur || cur === state.rmAutoKw) {
					tagify.removeAllTags();
					tagify.addTags(kw.split(/\s*,\s*/).filter(Boolean));
					state.rmAutoKw = kw.split(/\s*,\s*/).filter(Boolean).join(',');
				}
				rmKwDone = true;
			} catch (e) { rmKwDone = false; }
		}
		try {
			var rm = wpData && wpData.select('rank-math') && wpData.dispatch('rank-math');
			if (rm) {
				if (kw && !rmKwDone && rm.updateKeywords) { rm.updateKeywords(kw); }
				if (desc && rm.updateDescription) { rm.updateDescription(desc); }
				if (desc && rm.updateSerpDescription) { rm.updateSerpDescription(desc); }
				// Hitung ulang skor SEO Rank Math dengan konten & keyword baru.
				if (window.rankMathEditor && typeof window.rankMathEditor.refresh === 'function') {
					setTimeout(function () { try { window.rankMathEditor.refresh('content'); window.rankMathEditor.refresh('keyword'); } catch (e) {} }, 800);
				}
				done.push('Rank Math');
			}
		} catch (e) { /* abaikan */ }
		var $rkw = $('#rank_math_focus_keyword'), $rdesc = $('#rank_math_description');
		if (kw && $rkw.length) { $rkw.val(kw).trigger('change'); }
		if (desc && $rdesc.length) { $rdesc.val(desc).trigger('change'); }

		return done;
	}

	function fillSeo(d) {
		$('#gwp_focus_kw').val(d.focus_keyword);
		$('#gwp_meta_desc').val(d.meta_description).trigger('input');
		$result.prop('hidden', false);
		var done = syncSeoPlugins(d.focus_keyword, d.meta_description);
		$('#gwp_seo_note').text(done.length
			? 'Sudah diisi ke ' + done.join(' & ') + '. Perubahan di sini ikut dikirim ke ' + done.join(' & ') + '.'
			: 'Yoast / Rank Math tidak terdeteksi di halaman ini.');
	}

	// Ganti penanda [VIDEO:ID] dengan URL YouTube di baris sendiri (WordPress otomatis menyematkannya).
	// Video yang tidak ditempatkan AI disisipkan sebelum bagian opini / baris sumber / di akhir.
	function embedVideos(html, ids, heading) {
		var used = {};
		var line = function (id) { return '<p>https://www.youtube.com/watch?v=' + id + '</p>'; };
		html = html.replace(/<p>\s*\[VIDEO:([A-Za-z0-9_-]{11})\]\s*<\/p>/g, function (m, id) {
			if (used[id]) { return ''; }
			used[id] = true;
			return line(id);
		}).replace(/\[VIDEO:([A-Za-z0-9_-]{11})\]/g, function (m, id) {
			if (used[id]) { return ''; }
			used[id] = true;
			return '</p>' + line(id) + '<p>';
		}).replace(/<p>\s*<\/p>/g, '');
		var rest = (ids || []).filter(function (id) { return !used[id]; }).map(line).join('\n');
		if (!rest) { return html; }
		var head = heading || GWP.opinionHeading || '';
		var at = head ? html.indexOf('<h2>' + head) : -1;
		if (at < 0) { at = html.lastIndexOf('<p><em>Sumber'); }
		if (at < 0) { at = html.lastIndexOf('<p><strong>[TAMBAHKAN: sumber]'); }
		return at < 0 ? html + '\n' + rest : html.slice(0, at) + rest + '\n' + html.slice(at);
	}

	/* ---------- Embargo: peringatan + jadwal terbit otomatis ---------- */
	function setPublishDate(e) {
		if (!$('#aa').length) { return false; }
		$('#aa').val(e.aa); $('#mm').val(e.mm); $('#jj').val(e.jj); $('#hh').val(e.hh); $('#mn').val(e.mn);
		$('#ss').val('00');
		// Tombol OK bawaan WordPress: memperbarui teks "Jadwalkan untuk…" dan tombol Terbitkan → Jadwalkan.
		var $ok = $('#timestampdiv .save-timestamp');
		if ($ok.length) { $ok.trigger('click'); }
		return true;
	}

	function showEmbargo(text, e) {
		var $box = $('<div id="gwp_embargo" class="gwp-embargo">');
		var msg = '⚠ EMBARGO' + (text ? ': ' + text : '');
		if (e && e.future) {
			var ok = setPublishDate(e);
			$('#gwp_embargo_ts').val(e.ts).data('label', e.label);
			msg += '\n→ ' + (ok ? 'Tanggal terbit otomatis dijadwalkan: ' : 'Jadwalkan terbit: ') + e.label + ' (zona waktu situs).';
			if (e.assumed) { msg += '\nZona waktu tidak disebut di rilis, dianggap WIB. Periksa lagi.'; }
			msg += '\nKlik "Jadwalkan" (bukan Terbitkan) setelah artikel siap.';
		} else if (e && !e.future) {
			msg += '\n✓ Waktu embargo sudah lewat (' + e.label + '). Artikel boleh langsung diterbitkan.';
			$box.addClass('is-past');
		} else {
			msg += '\nWaktu embargo tidak bisa dibaca otomatis. Atur jadwal terbit secara manual.';
		}
		$box.text(msg).css('white-space', 'pre-line').insertBefore('#gwp_todo');
		if (e && e.future) {
			$('#submitdiv').addClass('gwp-embargo-flash');
			setTimeout(function () { $('#submitdiv').removeClass('gwp-embargo-flash'); }, 4000);
		}
	}

	function apply(d) {
		var mode = $('#gwp_mode').val();
		if (d.source && d.source_company) {
			$('#gwp_source').val(d.source);
			state.autoSource = d.source;
			lastAutoSource = d.source;
			$(document).trigger('gwp:company', [d.source_company]);
		}
		if (d.slug) { setSlug(d.slug); }
		d.content = embedVideos(d.content, d.video_ids && d.video_ids.length ? d.video_ids : state.videos, d.ai_opinion ? d.opinion_heading : '');
		d.content = markCek(d.content);
		setTitle(d.title);
		titleAlts(d.title, d.title_alts);
		setContent(d.content, mode);
		if ($('#excerpt').length && d.excerpt) { $('#excerpt').val(d.excerpt); }
		state.catNames = [];
		addTags(d.tags);
		setCategories(d.category_ids, d.category_names);
		fillSeo(d);
		$('#gwp_source_hash').val(state.hash);
		$('#gwp_source_file').val(state.file ? state.file.name : '');

		var todo = (d.content.match(/\[TAMBAHKAN:/g) || []).length;
		if (todo) {
			$('#gwp_todo').prop('hidden', false).text('Ada ' + todo + ' penanda [TAMBAHKAN: …] di konten. Isi dengan opini/hands-on sebelum terbit.');
		} else {
			$('#gwp_todo').prop('hidden', true);
		}

		var notes = [];
		if (d.provider_note) { notes.push('ℹ ' + d.provider_note); }
		if (d.ai_opinion) { notes.push((d.opinion_heading ? 'Bagian "' + d.opinion_heading + '"' : 'Bagian analisis penutup') + ' ditulis AI. Silakan edit sesuai pendapat Anda.'); }
		var cek = (d.content.match(/\[CEK:/g) || []).length;
		if (cek) { notes.push(cek + ' klaim bertanda [CEK: …] perlu diverifikasi.'); }
		if (todo) { notes.unshift('Ada ' + todo + ' penanda [TAMBAHKAN: …] untuk diisi.'); }
		var vids = (d.content.match(/youtube\.com\/watch\?v=/g) || []).length;
		if (vids) { notes.push(vids + ' video YouTube disematkan.'); }
		if (d.internal_links) { notes.push(d.internal_links + ' link internal ke artikel ' + (GWP.brand || 'situs') + ' disisipkan.'); }
		if (d.source_warn) { notes.unshift('⚠ ' + d.source_warn); }
		if (d.seo_warn && d.seo_warn.length) { notes.push('SEO: ' + d.seo_warn.join(' ')); }
		$('#gwp_todo').prop('hidden', !notes.length).text(notes.join(' '));
		$('#gwp_embargo').remove();
		$('#gwp_embargo_ts').val('');
		if (d.embargo || d.embargo_info) {
			showEmbargo(d.embargo, d.embargo_info);
		}

		status('Selesai. Judul, konten, excerpt, tag, ' + (state.catNames && state.catNames.length ? 'kategori (' + state.catNames.join(', ') + '), ' : '') + 'dan meta SEO sudah diisi. Periksa dulu sebelum terbit.', 'ok');
		if (d.server_saved) { status('Hasil juga sudah tersimpan sebagai draft di server — aman bila koneksi putus.', 'ok'); }
		Notify.send(true, 'Artikel siap diperiksa', (d.title || 'Parafrase selesai') + (d.embargo_info && d.embargo_info.future ? '\n⚠ EMBARGO: ' + d.embargo_info.label : '') + (d.auto_draft ? '\nDraft sedang disimpan.' : ''));
		var afterImages = initImages(d);
		if (d.auto_draft && $('#save-post').length) {
			afterImages.always(function () {
				status('Selesai. Menyimpan draft…', 'ok');
				$('#save-post').trigger('click');
			});
		}
	}

	/* ---------- Gambar: kandidat, upload, featured, sisip ke artikel ---------- */

	var imgState = { cands: [], meta: null, featuredIdx: -1 };

	function sourceCredit() {
		var src = $.trim($('#gwp_source').val());
		return 'Foto: ' + (src ? src : 'press release');
	}

	function renderImages() {
		var $grid = $('#gwp_img_grid').empty();
		imgState.cands.forEach(function (c, i) {
			var badge = c.origin === 'doc' ? 'file' : (c.origin === 'google' ? 'G' : (c.safe ? 'CC' : '©?'));
			var $el = $('<div class="gwp-img">')
				.toggleClass('is-featured', i === imgState.featuredIdx)
				.toggleClass('is-inserted', !!c.inserted)
				.toggleClass('is-busy', !!c.busy)
				.attr('title', (c.title ? c.title + ' — ' : '') + c.credit + (c.safe ? '' : ' (hak cipta belum diperiksa)'))
				.toggleClass('is-google', c.origin === 'google')
				.append($('<img loading="lazy" alt="" referrerpolicy="no-referrer">').attr('src', c.thumb))
				.append($('<span class="gwp-img-badge">').toggleClass('is-warn', !c.safe).text(badge))
				.append(c.width && c.height ? $('<span class="gwp-img-size">').toggleClass('is-small', c.width < 1200).attr('title', c.width < 1200 ? 'Lebar di bawah 1200 px: featured image akan diberi latar blur' : 'Ukuran asli').text(c.width + '×' + c.height) : null)
				.append($('<div class="gwp-img-actions">')
					.append($('<button type="button" class="gwp-img-feat" title="Jadikan featured image">★</button>').data('i', i))
					.append($('<button type="button" class="gwp-img-ins" title="Sisipkan ke artikel">＋</button>').data('i', i)));
			if (c.width && c.height) { $el.css('aspect-ratio', c.width + ' / ' + c.height); } // ruang sesuai rasio asli sebelum gambar dimuat
			$grid.append($el);
		});
		$('#gwp_images').prop('hidden', false);
	}

	function imgNote(msg) { $('#gwp_img_status').text(msg || ''); }

	function searchImages(q) {
		if (GWP.imageSearch === 'none' || !q) { return $.Deferred().resolve([]).promise(); }
		imgNote('mencari "' + q + '"…');
		return post('gwp_image_search', { q: q }).then(function (list) {
			// Ganti hasil pencarian lama, pertahankan gambar dari file dan yang sudah dipakai.
			imgState.cands = imgState.cands.filter(function (c) { return c.origin === 'doc' || c.att; });
			var featuredAtt = imgState.featuredIdx >= 0 ? imgState.cands.indexOf(imgState.cands[imgState.featuredIdx]) : -1;
			list.forEach(function (r) {
				// ref = halaman asal gambar: banyak situs hanya mengirim file gambar bila Referer-nya halaman mereka sendiri.
				imgState.cands.push({ origin: r.provider, thumb: r.thumb, full: r.full, fallback: r.thumb, ref: r.page || '', credit: r.credit, safe: r.safe, title: r.title, w: r.width, h: r.height });
			});
			imgState.featuredIdx = featuredAtt;
			imgNote(list.length ? list.length + ' hasil pencarian' : 'tidak ada hasil untuk "' + q + '"');
			renderImages();
			return list;
		}, function (e) {
			imgNote(e.message);
			return $.Deferred().resolve([]).promise();
		});
	}

	function uploadCand(c, featured) {
		if (c.att && !featured) { return $.Deferred().resolve(c.att).promise(); }
		var m = imgState.meta || {};
		var data = { post_id: $('#post_ID').val(), title: $('#title').val() || m.title || '', alt: m.image_alt || m.title || $('#title').val() || '', caption: c.credit, name: m.focus_keyword || m.title || $('#title').val() || 'gambar', featured: featured ? 1 : 0 };
		if (c.att) { data.attach_id = c.att.id; } else if (c.data) { data.data = c.data; } else { data.url = c.full; data.fallback = c.fallback; data.ref = c.ref || ''; }
		c.busy = true; renderImages();
		return post('gwp_image_upload', data).then(function (att) {
			c.att = att; c.busy = false; renderImages();
			return att;
		}, function (e) {
			c.busy = false; renderImages();
			return $.Deferred().reject(e).promise();
		});
	}

	function setFeatured(i) {
		var c = imgState.cands[i];
		imgNote('memasang featured image…');
		return uploadCand(c, true).then(function (att) {
			imgState.featuredIdx = i;
			var fid = att.featured_id || att.id; // bisa berupa kanvas 1200×675 bila gambar asli < 1200 px
			// Perbarui kotak "Featured image" bawaan WordPress tanpa reload.
			if (window.wp && wp.media && wp.media.featuredImage && wp.media.view && wp.media.view.settings && wp.media.view.settings.post) {
				wp.media.featuredImage.set(fid);
			} else {
				$('#_thumbnail_id').val(fid);
			}
			renderImages();
			imgNote(att.widened ? 'featured image terpasang (gambar < 1200 px, dibuatkan kanvas 1200×675 berlatar blur)' : 'featured image terpasang');
			return att;
		});
	}

	function figureHtml(att) {
		var img = '<img class="size-large wp-image-' + att.id + ' aligncenter" src="' + esc(att.url) + '" alt="' + esc(att.alt) + '"' +
			(att.width ? ' width="' + att.width + '" height="' + att.height + '"' : '') + ' />';
		return att.caption
			? '[caption id="attachment_' + att.id + '" align="aligncenter" width="' + (att.width || 1024) + '"]' + img + ' ' + esc(att.caption) + '[/caption]'
			: '<p>' + img + '</p>';
	}

	// Sisipkan setelah paragraf pertama (otomatis) atau di posisi kursor (manual).
	function insertImage(i, atCursor) {
		var c = imgState.cands[i];
		imgNote('menyisipkan gambar…');
		return uploadCand(c, false).then(function (att) {
			var html = figureHtml(att);
			var ed = window.tinymce && tinymce.get('content');
			var visual = ed && !ed.isHidden();
			if (atCursor && typeof window.send_to_editor === 'function') {
				window.wpActiveEditor = 'content';
				window.send_to_editor(html);
			} else {
				var cur = visual ? ed.getContent() : $('#content').val();
				var pos = cur.indexOf('</p>');
				var next = pos >= 0 ? cur.slice(0, pos + 4) + '\n' + html + '\n' + cur.slice(pos + 4)
					: (cur.indexOf('\n\n') >= 0 ? cur.replace('\n\n', '\n\n' + html + '\n\n') : html + '\n' + cur);
				if (visual) { ed.setContent(next); ed.save(); ed.fire('change'); }
				$('#content').val(next).trigger('change');
			}
			c.inserted = true;
			renderImages();
			imgNote('gambar disisipkan ke artikel');
			return att;
		});
	}

	function pickFeatured() {
		// Utamakan gambar dari file, lalu yang berlisensi aman, lalu hasil web; di tiap kelompok yang lebar ≥1200 px dan landscape dulu.
		var order = imgState.cands.map(function (c, i) { return i; });
		var score = function (c) { return (c.origin === 'doc' ? 0 : (c.safe ? 1 : 2)) * 10 + (c.w >= 1200 ? 0 : 4) + (c.w && c.h && c.w >= c.h ? 0 : 1); };
		order.sort(function (a, b) { return score(imgState.cands[a]) - score(imgState.cands[b]) || a - b; });
		return order;
	}

	function initImages(d) {
		imgState = { cands: [], meta: d, featuredIdx: -1 };
		(state.docImages || []).concat(state.extraImages || []).forEach(function (im) {
			imgState.cands.push({ origin: 'doc', thumb: im.data, data: im.data, credit: sourceCredit(), safe: true, w: im.w, h: im.h });
		});
		(state.remoteImgs || []).forEach(function (im) {
			imgState.cands.push({ origin: 'doc', thumb: im.url, full: im.url, fallback: im.url, ref: im.ref || '', credit: sourceCredit(), safe: true, w: im.w, h: im.h, title: im.ref ? 'Gambar dari halaman sumber' : 'Gambar dari email' });
		});
		$('#gwp_img_q').val(d.image_query || '');
		renderImages();

		var rss = state.rssImgs || [];
		if (rss.length) { return placeRssImages(rss); }
		if (/\[GAMBAR:/i.test(editorHtml() || '')) { editorHtml(stripMarks(editorHtml())); }

		var need = imgState.cands.length < 2 ? searchImages(d.image_query) : $.Deferred().resolve([]).promise();
		return need.then(function () {
			if (!GWP.imageAuto) { imgNote(imgState.cands.length ? 'pilih gambar dengan ★ / ＋' : 'tidak ada gambar'); return; }
			if (!imgState.cands.length) {
				imgNote('tidak ada gambar ditemukan, cari manual di bawah');
				return;
			}
			var order = pickFeatured();
			var fi = order[0];
			var bi = order.length > 1 ? order[1] : order[0];
			return setFeatured(fi).then(function () { return insertImage(bi, false); }).then(function () {
				var warn = !imgState.cands[fi].safe || !imgState.cands[bi].safe;
				imgNote(warn ? 'terpasang. Gambar dari web: periksa hak cipta sebelum terbit!' : 'featured + 1 gambar artikel terpasang');
			}, function (e) { imgNote('gagal: ' + e.message); });
		});
	}

	// RSS: gambar pertama jadi featured, semua gambar lain dari sumber disisipkan di bagian yang membahasnya.
	function placeRssImages(rss) {
		var idx = rss.map(function (im) {
			for (var i = 0; i < imgState.cands.length; i++) { if (imgState.cands[i].full === im.url) { return i; } }
			return -1;
		});
		var figs = {}, ok = 0, total = rss.length - 1;
		var chain = idx[0] >= 0 ? setFeatured(idx[0]).then(function () { ok++; }, function () {}) : $.Deferred().resolve().promise();
		idx.slice(1).forEach(function (ci, j) {
			if (ci < 0) { return; }
			chain = chain.then(function () {
				imgNote('menyisipkan gambar sumber ' + (j + 1) + '/' + total + '…');
				return uploadCand(imgState.cands[ci], false).then(function (att) {
					figs[j + 1] = figureHtml(att);
					imgState.cands[ci].inserted = true;
					ok++;
				}, function () {});
			});
		});
		return chain.then(function () {
			editorHtml(Object.keys(figs).length ? placeMarks(editorHtml(), figs, total) : stripMarks(editorHtml()));
			renderImages();
			var n = Object.keys(figs).length;
			imgNote(ok ? 'featured + ' + n + ' gambar dari sumber disisipkan sesuai pembahasan' + (n < total ? ' (' + (total - n) + ' gagal diunduh)' : '') : 'gambar sumber gagal diunduh, cari manual di bawah');
		});
	}

	/* ---------- Alur utama ---------- */

	function showDupes(matches) {
		var html = '<p><strong>File ini pernah diproses:</strong></p><ul>';
		matches.forEach(function (m) {
			html += '<li><a href="' + esc(m.link) + '" target="_blank">' + esc(m.title) + '</a> — ' + esc(m.status) + ', ' + esc(m.date) + '</li>';
		});
		html += '</ul><button type="button" class="button" id="gwp_force">Tetap lanjutkan</button>';
		$dupe.html(html).prop('hidden', false);
	}

	/* ---------- Notifikasi selesai: desktop + bunyi + judul tab ---------- */
	var Notify = (function () {
		var ctx = null, flashTimer = null, origTitle = document.title;
		function enabled() { try { return window.localStorage.getItem('gwp_notify') !== '0'; } catch (e) { return true; } }
		// Dipanggil saat tombol diklik (gesture pengguna): buka izin notifikasi & audio.
		function prime() {
			if (!enabled()) { return; }
			try {
				var AC = window.AudioContext || window.webkitAudioContext;
				if (AC && !ctx) { ctx = new AC(); }
				if (ctx && ctx.state === 'suspended') { ctx.resume(); }
			} catch (e) { ctx = null; }
			if ('Notification' in window && Notification.permission === 'default') {
				try { Notification.requestPermission(); } catch (e) {}
			}
		}
		function tone(ok) {
			if (!ctx) { return; }
			var notes = ok ? [880, 1318.5] : [330, 247];
			notes.forEach(function (f, i) {
				var o = ctx.createOscillator(), g = ctx.createGain(), t = ctx.currentTime + i * 0.18;
				o.type = 'sine'; o.frequency.value = f;
				g.gain.setValueAtTime(0.0001, t);
				g.gain.exponentialRampToValueAtTime(0.25, t + 0.02);
				g.gain.exponentialRampToValueAtTime(0.0001, t + 0.5);
				o.connect(g); g.connect(ctx.destination);
				o.start(t); o.stop(t + 0.55);
			});
		}
		function stopFlash() {
			if (flashTimer) { clearInterval(flashTimer); flashTimer = null; document.title = origTitle; }
		}
		function flash(text) {
			stopFlash();
			origTitle = document.title;
			var on = false;
			flashTimer = setInterval(function () { on = !on; document.title = on ? text : origTitle; }, 1000);
		}
		$(window).on('focus', stopFlash);
		$(document).on('visibilitychange', function () { if (!document.hidden) { stopFlash(); } });
		function send(ok, head, body) {
			if (!enabled()) { return; }
			tone(ok);
			var away = document.hidden || !document.hasFocus();
			if (away) { flash((ok ? '✅ ' : '⚠️ ') + head); }
			if (away && 'Notification' in window && Notification.permission === 'granted') {
				try {
					var n = new Notification(head, { body: body, tag: 'gwp-done', icon: GWP.icon || undefined, requireInteraction: ok });
					n.onclick = function () {
						window.focus();
						var box = document.getElementById('gwp_box');
						if (box) { box.scrollIntoView({ behavior: 'smooth', block: 'start' }); }
						n.close();
					};
				} catch (e) {}
			}
		}
		return { prime: prime, send: send, enabled: enabled };
	})();

	function run() {
		state.text = composeText();
		if (state.busy || (!state.text && !state.b64)) { return; }
		if (!GWP.hasKey) {
			status('API key belum diisi. <a href="' + esc(GWP.settings) + '">Buka pengaturan</a>.', 'error');
			return;
		}
		if ($('#gwp_mode').val() === 'replace' && editorHasContent() && !window.confirm('Editor sudah berisi. Ganti dengan hasil parafrase?')) {
			return;
		}

		state.busy = true;
		$go.prop('disabled', true);
		Notify.prime();
		$dupe.prop('hidden', true);
		status('Mengecek riwayat…', 'busy');

		var payload = {};
		if (state.text) { payload.text = state.text; }
		if (state.b64) { payload.file_b64 = state.b64; }

		post('gwp_check', $.extend({ post_id: $('#post_ID').val() }, payload))
			.then(function (c) {
				state.hash = c.hash;
				if (c.matches.length && !state.forceDupe) {
					showDupes(c.matches);
					return $.Deferred().reject({ message: 'Dihentikan: file sudah pernah dipakai.', soft: true }).promise();
				}
				if (state.text && state.text.length > GWP.chunk) {
					return buildNotes(state.text).then(function (notes) {
						return state.b64 ? { text: notes, is_notes: 1, file_b64: state.b64 } : { text: notes, is_notes: 1 };
					});
				}
				return payload;
			})
			.then(function (src) {
				var label = GWP.provider + ' sedang menulis artikel…';
				status(label + ' (biasanya 20–90 detik; jika server sibuk, plugin otomatis mencoba ulang)', 'busy');
				return runJob('generate', $.extend({}, src, {
					language: $('#gwp_language').val(),
					tone: $('#gwp_tone').val(),
					length: $('#gwp_length').val(),
					source: $('#gwp_source').val(),
					inbox_id: state.inboxId || 0,
					source_auto: (!state.sourceSure && state.autoSource && $.trim($('#gwp_source').val()) === state.autoSource) ? 1 : 0,
					source_kind: state.srcKind || 'file',
					post_id: parseInt($('#post_ID').val(), 10) || 0,
					topic_hint: [state.file && state.file.name, $.trim($('#title').val())].filter(Boolean).join(' | ').slice(0, 300),
					opinion: $('#gwp_opinion').val(),
					instructions: $('#gwp_instructions').val(),
					ai_opinion: $('#gwp_ai_opinion').is(':checked') ? 1 : 0,
					multi_source: state.multi || state.sources.length > 1 ? 1 : 0,
					video_ids: state.videos.slice(0, 10),
					images_ctx: (function () {
						// RSS: gambar ke-2 dst. ikut dikirim ke AI agar posisinya ditandai [GAMBAR:n] sesuai pembahasan.
						state.rssImgs = state.rssMode && GWP.imageAuto ? rssList() : [];
						return state.rssImgs.slice(1).map(function (im) { return im.ctx || ''; });
					})(),
					source_urls: state.srcUrls.slice(0, 3)
				}), label);
			})
			.then(apply)
			.fail(function (e) {
				status(esc(e.message), e.soft ? '' : 'error');
				if (!e.soft) { Notify.send(false, 'Parafrase gagal', e.message || 'Terjadi kesalahan.'); }
			})
			.always(function () {
				state.busy = false;
				$go.prop('disabled', false);
			});
	}

	$(function () {
		$file = $('#gwp_file');
		if (!$file.length) { return; }
		$go = $('#gwp_go');
		$status = $('#gwp_status');
		$dupe = $('#gwp_dupe');
		$result = $('#gwp_result');

		$file.on('change', function () { handleFile(this.files[0]); });

		var $drop = $('.gwp-drop');
		$drop.on('dragover dragenter', function (e) { e.preventDefault(); $drop.addClass('is-over'); })
			.on('dragleave drop', function () { $drop.removeClass('is-over'); })
			.on('drop', function (e) {
				e.preventDefault();
				var f = e.originalEvent.dataTransfer.files[0];
				if (f) { handleFile(f); }
			});

		$go.on('click', run);
		$('#gwp_notify').prop('checked', Notify.enabled()).on('change', function () {
			try { window.localStorage.setItem('gwp_notify', this.checked ? '1' : '0'); } catch (e) {}
			if (this.checked) { Notify.prime(); }
		});
		$('#gwp_url_go').on('click', fetchUrl);
		$('#gwp_paste_go').on('click', function () {
			var t = $.trim($('#gwp_paste').val());
			if (t.length < 40) { $('#gwp_paste').trigger('focus'); return; }
			var append = state.sources.length > 0 || !!state.b64;
			if (!append) { reset(); $('#gwp_file').val(''); }
			state.multi = state.multi || append;
			var first = t.split('\n')[0].slice(0, 80);
			addSource('TEKS TEMPELAN: ' + first, { text: t, images: [], videos: ytIds(t), name: first });
			if (!state.file || !state.file.name) { state.file = { name: first }; }
			$('#gwp_url_list').prop('hidden', false).append($('<li>').text('✓ 📋 Teks tempelan (' + t.split(/\s+/).length + ' kata)'));
			$('#gwp_paste').val('');
			$('#gwp_paste_box').prop('open', false);
			status((append ? 'Ditambahkan. ' : 'Siap: ') + sourceSummary(), 'ok');
			$go.prop('disabled', false);
		});
		$('#gwp_url').on('keydown', function (e) { if (e.key === 'Enter') { e.preventDefault(); fetchUrl(); } })
			.on('paste', function () { var el = this; setTimeout(function () { if (/^https?:\/\/\S+$/i.test($.trim(el.value))) { fetchUrl(); } }, 50); });
		// Daftar Kotak Masuk hanya di halaman plugin. Editor memuat rilis yang dipilih dari sana (?gwp_inbox=ID).
		var autoId = parseInt(GWP.autoInbox, 10) || 0;
		if (autoId) loadInbox(autoId).then(function () {
			var auto = autoId;
			inboxItems = inboxItems.filter(function (x) { return x.id === auto; });
			document.getElementById('gwp_box').scrollIntoView({ behavior: 'smooth', block: 'start' });
			if (inboxItems.length) {
				renderInbox();
				$('#gwp_inbox, #gwp_inbox_or').prop('hidden', false);
				$('#gwp_inbox_link').prop('hidden', true);
				processInbox(auto);
			} else {
				status('Rilis ini sudah diproses atau diabaikan sebelumnya. <a href="' + esc(GWP.inboxPage) + '">Pilih rilis lain di Kotak Masuk</a>.', 'warn');
			}
			if (window.history && history.replaceState) {
				history.replaceState(null, '', window.location.href.replace(/([?&])gwp_inbox=\d+&?/, '$1').replace(/[?&]$/, ''));
			}
		});
		$('#gwp_inbox').on('click', '.gwp-chip', function () {
			inboxFilter = $(this).attr('data-label') || '';
			$(this).addClass('is-on').siblings().removeClass('is-on');
			$('#gwp_inbox_list li[data-id]').each(function () {
				var ls = $(this).data('labels') || [];
				$(this).toggle(!inboxFilter || ls.indexOf(inboxFilter) >= 0);
			});
		});
		$('#gwp_inbox_list').on('click', '.gwp-inbox-process', function () {
			processInbox($(this).data('id'));
		}).on('click', '.gwp-copy-pw', function () {
			var $in = $(this).siblings('.gwp-pw');
			$in.trigger('select');
			try {
				if (navigator.clipboard && window.isSecureContext) { navigator.clipboard.writeText($in.val()); } else { document.execCommand('copy'); }
				$(this).text('Tersalin');
			} catch (e) { /* biarkan terseleksi untuk disalin manual */ }
		}).on('click', '.gwp-inbox-dismiss', function () {
			var id = $(this).data('id');
			if (!window.confirm('Abaikan rilis ini? Rilis akan hilang dari Kotak Masuk dan lampirannya dihapus.')) { return; }
			post('gwp_inbox_dismiss', { id: id }).then(function () {
				inboxItems = inboxItems.filter(function (x) { return x.id !== id; });
				var wasActive = state.inboxId === id;
				renderInbox();
				if (!inboxItems.length) { $('#gwp_inbox, #gwp_inbox_or').prop('hidden', true); $('#gwp_inbox_link').prop('hidden', false); }
				if (wasActive) { reset(); status('Rilis diabaikan.', ''); }
			}, function (e) { status(esc(e.message), 'error'); });
		});
		$('#gwp_img_grid').on('click', '.gwp-img-feat', function () {
			setFeatured($(this).data('i')).fail(function (e) { imgNote('gagal: ' + e.message); });
		}).on('click', '.gwp-img-ins', function () {
			insertImage($(this).data('i'), true).fail(function (e) { imgNote('gagal: ' + e.message); });
		});
		// Kotak kosong = cari dengan judul artikel (berguna saat menulis manual).
		var imgQuery = function () {
			var q = $.trim($('#gwp_img_q').val()) || $.trim($('#title').val());
			if (!q) { imgNote('ketik kata kunci atau isi judul dulu'); }
			return q;
		};
		$('#gwp_img_find').on('click', function () { var q = imgQuery(); if (q) { searchImages(q); } });
		$('#gwp_img_q').on('keydown', function (e) {
			if (e.key === 'Enter') { e.preventDefault(); var q = imgQuery(); if (q) { searchImages(q); } }
		});
		$dupe.on('click', '#gwp_force', function () {
			state.forceDupe = true;
			$dupe.prop('hidden', true);
			run();
		});

		$('#gwp_focus_kw, #gwp_meta_desc').on('change', function () {
			syncSeoPlugins($('#gwp_focus_kw').val(), $('#gwp_meta_desc').val());
		});

		$('#gwp_meta_desc').on('input', function () {
			var n = this.value.length;
			$('#gwp_meta_count').text('(' + n + ' karakter' + (n > 160 ? ', terlalu panjang' : '') + ')');
		});
	});
})(jQuery);
/* Kolom "Video/Audio Embed" tema: kenali nama field-nya, dan isi otomatis untuk draft dari YouTube. */
(function ($) {
	'use strict';
	$(function () {
		if (typeof GWP === 'undefined') { return; }
		var $field = $();
		$('#poststuff .postbox').each(function () {
			var title = $(this).find('.hndle, h2').first().text();
			if (/video\s*\/\s*audio\s*embed|video\s*embed/i.test(title)) {
				$field = $(this).find('textarea, input[type="text"], input[type="url"]').filter(function () { return !!this.name; }).first();
				return false;
			}
		});
		if (!$field.length) { return; }
		var name = $field.attr('name');
		if (/^[A-Za-z0-9_-]{2,64}$/.test(name) && name !== GWP.embedKey) {
			$.post(GWP.ajax, { action: 'gwp_yt_learn_key', nonce: GWP.nonce, key: name });
			GWP.embedKey = name;
		}
		if (GWP.ytEmbed && !$.trim($field.val())) {
			$field.val(GWP.ytEmbed).trigger('change').css('background', '#fffbe0');
			$('#post-format-video').prop('checked', true).trigger('change');
			$field.after('<p class="description" style="color:#996800">Diisi otomatis dari video YouTube. Klik Simpan Draft agar tersimpan.</p>');
		}
	});
})(jQuery);

/* Jadwal cepat di kotak Publish: +1 jam, +3 jam, besok pagi, atau pilih jam. */
(function ($) {
	'use strict';
	$(function () {
		var $qs = $('#gwp_qs');
		if (!$qs.length || !$('#aa').length || typeof GWP === 'undefined') { return; }
		var off = (GWP.tzOffset || 0) * 1000; // offset zona waktu situs (ms)
		function pad(n) { return (n < 10 ? '0' : '') + n; }
		// "Jam dinding" situs untuk timestamp UTC (dibaca lewat getUTC*).
		function siteClock(ts) { return new Date(ts + off); }
		function nowSite() { return siteClock(Date.now()); }
		function apply(ts, label) {
			var d = siteClock(ts);
			$('#aa').val(d.getUTCFullYear()); $('#mm').val(pad(d.getUTCMonth() + 1)); $('#jj').val(pad(d.getUTCDate()));
			$('#hh').val(pad(d.getUTCHours())); $('#mn').val(pad(d.getUTCMinutes())); $('#ss').val('00');
			$('#timestampdiv .save-timestamp').trigger('click');
			$qs.addClass('is-set');
			$('.gwp-qs-reset').prop('hidden', false);
			var emb = parseInt($('#gwp_embargo_ts').val(), 10) || 0;
			if (emb && ts < emb * 1000 - 60000) {
				window.alert('Perhatian: jadwal ' + label + ' lebih awal dari waktu EMBARGO rilis ini.');
			}
		}
		// Bulatkan ke 5 menit berikutnya.
		function roundUp(ts) { var s = 5 * 60000; return Math.ceil(ts / s) * s; }
		// Timestamp UTC untuk jam tertentu (zona situs), dayOffset hari dari hari ini.
		function atSite(dayOffset, hour) {
			var n = nowSite();
			return Date.UTC(n.getUTCFullYear(), n.getUTCMonth(), n.getUTCDate() + dayOffset, hour, 0, 0) - off;
		}
		var days = ['Min', 'Sen', 'Sel', 'Rab', 'Kam', 'Jum', 'Sab'];
		function fillPicker() {
			var $s = $('#gwp_qs_pick');
			$s.find('option:not(:first)').remove();
			var n = nowSite(), start = n.getUTCHours() + 1;
			for (var i = 0; i < 36; i++) {
				var h = start + i, day = Math.floor(h / 24), hr = h % 24;
				var ts = atSite(day, hr), d = siteClock(ts);
				var name = day === 0 ? 'Hari ini' : (day === 1 ? 'Besok' : days[d.getUTCDay()] + ' ' + d.getUTCDate());
				$s.append($('<option>').val(ts).text(name + ', ' + pad(hr) + ':00'));
			}
		}
		fillPicker();
		$('#gwp_qs_pick').on('focus mousedown', function () { if (this.selectedIndex === 0) { fillPicker(); } })
			.on('change', function () { if (this.value) { apply(parseInt(this.value, 10), $(this).find(':selected').text()); } });
		$qs.on('click', '[data-add]', function () {
			apply(roundUp(Date.now() + parseInt($(this).data('add'), 10) * 60000), $(this).text());
			$('#gwp_qs_pick').val('');
		}).on('click', '[data-at="tomorrow-08"]', function () {
			apply(atSite(1, 8), 'besok 08:00');
			$('#gwp_qs_pick').val('');
		}).on('click', '.gwp-queue-btn', function () {
			var $b = $(this), $info = $qs.find('.gwp-queue-info');
			$b.prop('disabled', true); $info.text('mencari slot…');
			$.post(GWP.ajax, { action: 'gwp_queue_slot', nonce: GWP.nonce, post_id: $('#post_ID').val() }).done(function (res) {
				if (!res || !res.success) { $b.prop('disabled', false); $info.text((res && res.data && res.data.message) || 'gagal'); return; }
				apply(res.data.ts * 1000, res.data.label);
				$('#gwp_qs_pick').val('');
				$info.text('Antrian: ' + res.data.label);
				$b.prop('disabled', false);
				$('#publish').trigger('click'); // simpan sebagai terjadwal (peringatan CEK/embargo tetap berlaku)
			}).fail(function () { $b.prop('disabled', false); $info.text('gagal menghubungi server'); });
		}).on('click', '.gwp-qs-reset', function () {
			$('#timestampdiv .cancel-timestamp').trigger('click');
			$qs.removeClass('is-set');
			$(this).prop('hidden', true);
			$('#gwp_qs_pick').val('');
		});
	});
})(jQuery);

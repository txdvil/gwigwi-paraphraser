<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Sinkron pengaturan API antar situs.
 * Satu situs menjadi "sumber"; situs lain "mengikuti" dan menyalin pengaturan API dari situs sumber
 * (tiap jam, saat halaman Pengaturan dibuka, atau lewat tombol "Sinkronkan sekarang").
 * Lewat admin-ajax (bukan REST) agar tidak terblokir plugin anti-scraper.
 */
class GWP_Sync {

	const CRON   = 'gwp_sync_pull';
	const STATUS = 'gwp_sync_status';

	/** Pengaturan yang disalin dari situs sumber. Batas biaya harian tetap per situs. */
	public static function keys() {
		return array(
			'provider', 'provider_fallback', 'api_key', 'model', 'fallback_model',
			'claude_api_key', 'claude_base_url', 'claude_model', 'claude_fallback_model', 'router_model',
			'helper_on', 'claude_helper_model', 'gemini_helper_model',
			'usd_idr', 'price_gemini_in', 'price_gemini_out', 'price_gemini_search',
			'price_claude_in', 'price_claude_out', 'price_claude_search',
			'price_claude_helper_in', 'price_claude_helper_out', 'price_gemini_helper_in', 'price_gemini_helper_out',
			'price_router_in', 'price_router_out',
			'serper_api_key', 'brave_api_key', 'jina_api_key', 'supadata_api_key',
		);
	}

	public static function init() {
		add_action( 'wp_ajax_nopriv_gwp_sync_ai', array( __CLASS__, 'serve' ) );
		add_action( 'wp_ajax_gwp_sync_ai', array( __CLASS__, 'serve' ) );
		add_action( 'wp_ajax_gwp_sync_now', array( __CLASS__, 'ajax_now' ) );
		add_action( self::CRON, array( __CLASS__, 'pull' ) );
		add_action( 'init', array( __CLASS__, 'schedule' ) );
	}

	public static function role() {
		$r = (string) GWP_Settings::get( 'sync_role' );
		return in_array( $r, array( 'source', 'follow' ), true ) ? $r : '';
	}

	/** Situs pengikut memakai API key Claude/Classai Router sendiri (tidak disalin dari situs sumber). */
	public static function own_claude_key() {
		$v = GWP_Settings::get( 'sync_own_claude_key' );
		return null === $v || '' === $v ? true : (bool) $v;
	}

	/** Situs pengikut memakai API key Serper sendiri (kuota gratis per akun). */
	public static function own_serper_key() {
		$v = GWP_Settings::get( 'sync_own_serper_key' );
		return null === $v || '' === $v ? true : (bool) $v;
	}

	public static function is_follower() {
		return 'follow' === self::role() && GWP_Settings::get( 'sync_source_url' ) && GWP_Settings::get( 'sync_key' );
	}

	public static function schedule() {
		if ( self::is_follower() ) {
			if ( ! wp_next_scheduled( self::CRON ) ) {
				wp_schedule_event( time() + 60, 'hourly', self::CRON );
			}
		} elseif ( wp_next_scheduled( self::CRON ) ) {
			wp_clear_scheduled_hook( self::CRON );
		}
	}

	/** Situs sumber: kirim pengaturan API bila kunci cocok. */
	public static function serve() {
		$key = isset( $_POST['key'] ) ? (string) wp_unslash( $_POST['key'] ) : ''; // phpcs:ignore
		$own = (string) GWP_Settings::get( 'sync_key' );
		if ( 'source' !== self::role() || '' === $own || '' === $key || ! hash_equals( $own, $key ) ) {
			status_header( 403 );
			wp_send_json_error( array( 'message' => 'Kunci sinkron salah atau situs ini bukan sumber.' ), 403 );
		}
		$all = GWP_Settings::get();
		$out = array();
		foreach ( self::keys() as $k ) {
			$out[ $k ] = $all[ $k ] ?? null;
		}
		nocache_headers();
		wp_send_json_success( array(
			'site'     => home_url(),
			'settings' => $out,
			'version'  => GWP_VERSION,
		) );
	}

	/** Endpoint situs sumber dari alamat yang diisi (boleh alamat situs biasa). */
	private static function endpoint( $url ) {
		$url = untrailingslashit( trim( (string) $url ) );
		$url = preg_replace( '~/wp-admin(/.*)?$~', '', $url );
		return $url . '/wp-admin/admin-ajax.php';
	}

	/**
	 * Situs pengikut: ambil pengaturan dari situs sumber dan simpan.
	 *
	 * @return array|WP_Error Daftar pengaturan yang berubah.
	 */
	public static function pull() {
		if ( ! self::is_follower() ) {
			return new WP_Error( 'gwp_sync_off', 'Situs ini tidak mengikuti situs lain.' );
		}
		$src = (string) GWP_Settings::get( 'sync_source_url' );
		$res = wp_remote_post( self::endpoint( $src ), array(
			'timeout' => 20,
			'body'    => array(
				'action' => 'gwp_sync_ai',
				'key'    => (string) GWP_Settings::get( 'sync_key' ),
			),
		) );
		$err = null;
		if ( is_wp_error( $res ) ) {
			$err = new WP_Error( 'gwp_sync_http', 'Gagal menghubungi ' . $src . ': ' . $res->get_error_message() );
		} else {
			$data = json_decode( wp_remote_retrieve_body( $res ), true );
			if ( empty( $data['success'] ) || empty( $data['data']['settings'] ) || ! is_array( $data['data']['settings'] ) ) {
				$msg = $data['data']['message'] ?? ( 'HTTP ' . wp_remote_retrieve_response_code( $res ) . ', jawaban tidak dikenali' );
				$err = new WP_Error( 'gwp_sync_bad', 'Sinkron dari ' . $src . ' gagal: ' . $msg );
			}
		}
		if ( $err ) {
			update_option( self::STATUS, array( 'time' => time(), 'error' => $err->get_error_message() ), false );
			return $err;
		}
		$cur     = (array) get_option( GWP_Settings::OPTION, array() );
		$changed = array();
		foreach ( self::keys() as $k ) {
			if ( ( 'claude_api_key' === $k && self::own_claude_key() ) || ( 'serper_api_key' === $k && self::own_serper_key() ) ) {
				continue; // situs ini memakai API key sendiri
			}
			if ( ! array_key_exists( $k, $data['data']['settings'] ) || null === $data['data']['settings'][ $k ] ) {
				continue;
			}
			$v = $data['data']['settings'][ $k ];
			if ( ! array_key_exists( $k, $cur ) || $cur[ $k ] !== $v ) {
				$changed[] = $k;
				$cur[ $k ]  = $v;
			}
		}
		if ( $changed ) {
			self::save_raw( $cur );
		}
		update_option( self::STATUS, array( 'time' => time(), 'error' => '', 'site' => (string) ( $data['data']['site'] ?? $src ), 'changed' => count( $changed ) ), false );
		return $changed;
	}

	/** Simpan tanpa lewat sanitize formulir (yang mengharapkan isian form Pengaturan). */
	private static function save_raw( $opts ) {
		$cb  = array( 'GWP_Settings', 'sanitize' );
		$had = has_filter( 'sanitize_option_' . GWP_Settings::OPTION, $cb );
		if ( false !== $had ) {
			remove_filter( 'sanitize_option_' . GWP_Settings::OPTION, $cb, $had );
		}
		update_option( GWP_Settings::OPTION, $opts );
		if ( false !== $had ) {
			add_filter( 'sanitize_option_' . GWP_Settings::OPTION, $cb, $had );
		}
	}

	/** Dipanggil saat halaman Pengaturan dibuka: tarik ulang bila terakhir > 5 menit lalu. */
	public static function maybe_pull() {
		if ( ! self::is_follower() ) {
			return;
		}
		$st = get_option( self::STATUS, array() );
		if ( empty( $st['time'] ) || time() - (int) $st['time'] > 5 * MINUTE_IN_SECONDS ) {
			self::pull();
		}
	}

	public static function ajax_now() {
		check_ajax_referer( 'gwp_nonce', 'nonce' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => 'Tidak diizinkan.' ), 403 );
		}
		$r = self::pull();
		if ( is_wp_error( $r ) ) {
			wp_send_json_error( array( 'message' => $r->get_error_message() ) );
		}
		wp_send_json_success( array( 'message' => $r ? count( $r ) . ' pengaturan diperbarui dari situs sumber. Memuat ulang…' : 'Sudah sama dengan situs sumber.', 'changed' => count( $r ) ) );
	}

	/** Bagian pengaturan di tab AI. */
	public static function render( $o, $n ) {
		$role = self::role();
		$st   = get_option( self::STATUS, array() );
		?>
		<h2>Sinkron pengaturan API antar situs</h2>
		<?php if ( self::is_follower() ) : ?>
			<div class="notice notice-info inline"><p>Pengaturan API di halaman ini (penyedia, API key <?php echo esc_html( implode( '/', array_filter( array( self::own_claude_key() ? '' : 'Claude', 'Gemini', self::own_serper_key() ? '' : 'Serper', 'Brave' ) ) ) ); ?>, Base URL, model, harga, kurs) <strong>mengikuti <?php echo esc_html( $st['site'] ?? $o['sync_source_url'] ); ?></strong>. Ubah di situs sumber; perubahan di sini akan tertimpa saat sinkron berikutnya. Batas biaya harian tetap per situs.<?php
				$own = array_filter( array( self::own_claude_key() ? 'Claude/Classai Router' : '', self::own_serper_key() ? 'Serper' : '' ) );
				echo $own ? ' <strong>API key ' . esc_html( implode( ' dan ', $own ) ) . ' tidak ikut disinkron</strong>: isi key milik situs ini sendiri.' : '';
				?></p></div>
		<?php endif; ?>
		<table class="form-table" role="presentation">
			<tr>
				<th scope="row">Peran situs ini</th>
				<td>
					<input type="hidden" name="<?php echo esc_attr( $n ); ?>[sync_form]" value="1">
					<label style="margin-right:16px"><input type="radio" name="<?php echo esc_attr( $n ); ?>[sync_role]" value="" <?php checked( $role, '' ); ?>> Tidak disinkron</label>
					<label style="margin-right:16px"><input type="radio" name="<?php echo esc_attr( $n ); ?>[sync_role]" value="source" <?php checked( $role, 'source' ); ?>> Sumber (situs lain menyalin dari sini)</label>
					<label><input type="radio" name="<?php echo esc_attr( $n ); ?>[sync_role]" value="follow" <?php checked( $role, 'follow' ); ?>> Ikuti situs sumber</label>
					<p class="description">Jadikan satu situs (mis. gwigwi.com) sebagai <strong>Sumber</strong>, situs lain <strong>Ikuti</strong>. Situs pengikut menyalin pengaturan API tiap jam dan setiap kali halaman Pengaturan dibuka.</p>
				</td>
			</tr>
			<?php if ( 'source' === $role ) : ?>
			<tr>
				<th scope="row">Data untuk situs pengikut</th>
				<td>
					<p>Alamat situs sumber: <code><?php echo esc_html( home_url() ); ?></code></p>
					<p>Kunci sinkron: <input type="text" readonly value="<?php echo esc_attr( $o['sync_key'] ); ?>" class="regular-text code" onclick="this.select()"></p>
					<p class="description">Isi kedua data ini di situs pengikut. Kunci ini memberi akses ke API key Anda; jangan dibagikan. Centang untuk membuat kunci baru (situs pengikut harus diisi ulang): <label><input type="checkbox" name="<?php echo esc_attr( $n ); ?>[sync_key_new]" value="1"> Buat kunci baru</label></p>
				</td>
			</tr>
			<?php elseif ( 'follow' === $role ) : ?>
			<tr>
				<th scope="row"><label for="gwp_sync_src">Alamat situs sumber</label></th>
				<td><input type="url" id="gwp_sync_src" name="<?php echo esc_attr( $n ); ?>[sync_source_url]" value="<?php echo esc_attr( $o['sync_source_url'] ); ?>" class="regular-text" placeholder="https://gwigwi.com"></td>
			</tr>
			<tr>
				<th scope="row">API key milik situs ini</th>
				<td><label><input type="checkbox" name="<?php echo esc_attr( $n ); ?>[sync_own_claude_key]" value="1" <?php checked( self::own_claude_key() ); ?>> Claude / Classai Router: pakai key sendiri (pemakaian tiap situs terlihat terpisah di dasbor Classai)</label><br>
				<label><input type="checkbox" name="<?php echo esc_attr( $n ); ?>[sync_own_serper_key]" value="1" <?php checked( self::own_serper_key() ); ?>> Serper: pakai key sendiri (kuota gratis dihitung per akun)</label>
				<p class="description">Key yang dicentang tidak disalin dari situs sumber; isi key milik situs ini di Pengaturan. Base URL, model, harga, dan key lain tetap mengikuti situs sumber.</p></td>
			</tr>
			<tr>
				<th scope="row"><label for="gwp_sync_key">Kunci sinkron</label></th>
				<td>
					<input type="password" id="gwp_sync_key" name="<?php echo esc_attr( $n ); ?>[sync_key]" class="regular-text" autocomplete="new-password" placeholder="<?php echo $o['sync_key'] ? esc_attr( 'Tersimpan (…' . substr( $o['sync_key'], -4 ) . '). Kosongkan untuk tetap memakai kunci ini' ) : 'Salin dari situs sumber'; ?>">
					<?php if ( self::is_follower() ) : ?>
						<button type="button" class="button" id="gwp_sync_now">Sinkronkan sekarang</button> <span id="gwp_sync_msg"></span>
					<?php endif; ?>
					<p class="description">
						<?php
						if ( ! empty( $st['time'] ) ) {
							echo esc_html( 'Sinkron terakhir: ' . wp_date( 'd M Y H:i', (int) $st['time'] ) . ( $st['error'] ? ' — gagal: ' . $st['error'] : ' — berhasil' ) );
						} else {
							echo 'Simpan, lalu klik Sinkronkan sekarang.';
						}
						?>
					</p>
					<script>
					jQuery(function ($) {
						$('#gwp_sync_now').on('click', function () {
							var $b = $(this).prop('disabled', true), $m = $('#gwp_sync_msg').text('Menyinkronkan…');
							$.post(ajaxurl, { action: 'gwp_sync_now', nonce: '<?php echo esc_js( wp_create_nonce( 'gwp_nonce' ) ); ?>' }).done(function (r) {
								$m.text((r && r.data && r.data.message) || 'Gagal.');
								if (r && r.success && r.data.changed) { setTimeout(function () { location.reload(); }, 1200); } else { $b.prop('disabled', false); }
							}).fail(function () { $m.text('Gagal menghubungi server.'); $b.prop('disabled', false); });
						});
					});
					</script>
				</td>
			</tr>
			<?php endif; ?>
		</table>
		<?php
	}
}

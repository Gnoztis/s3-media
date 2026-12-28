<?php
declare(strict_types=1);

namespace S3Media;

if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * Settings page, connection test and the small REST surface.
 */
final class Admin {

	public const PAGE = 's3-media';
	public const NS   = 's3-media/v1';

	public static function register(): void {
		add_action( 'admin_menu', array( self::class, 'menu' ) );
		add_action( 'admin_post_s3m_test', array( self::class, 'handle_test' ) );
		add_action( 'admin_post_s3m_diag', array( self::class, 'handle_diag' ) );
		add_action( 'rest_api_init', array( self::class, 'routes' ) );
	}

	public static function menu(): void {
		add_options_page(
			__( 'S3 Media', 's3-media' ),
			__( 'S3 Media', 's3-media' ),
			'manage_options',
			self::PAGE,
			array( self::class, 'render' )
		);
	}

	public static function render(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Недостаточно прав.', 's3-media' ), '', array( 'response' => 403 ) );
		}

		$tab = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( (string) $_GET['tab'] ) ) : 'status'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display only.
		if ( ! in_array( $tab, array( 'status', 'integrations', 'diag' ), true ) ) {
			$tab = 'status';
		}

		$notice = get_transient( 's3m_test_notice' );
		if ( is_array( $notice ) ) {
			delete_transient( 's3m_test_notice' );
		}

		$counts = Queue::counts();
		$base   = admin_url( 'options-general.php?page=' . self::PAGE );
		$stats  = Backfill::stats();
		?>
		<div class="wrap s3m-wrap">
			<h1>S3 Media <span style="font-size:13px;color:#646970;font-weight:400">v<?php echo esc_html( S3M_VERSION ); ?></span></h1>
			<style>
			.s3m-wrap .nav-tab-wrapper{margin-bottom:18px}
			.s3m-card{background:#fff;border:1px solid #dcdcde;border-radius:8px;padding:20px 24px;margin:0 0 18px;max-width:980px;box-shadow:0 1px 2px rgba(0,0,0,.04)}
			.s3m-card h2{margin:0 0 14px;font-size:16px}
			.s3m-actions{display:flex;flex-wrap:wrap;gap:12px;align-items:center;margin-top:16px}
			.s3m-stats{display:flex;gap:14px;flex-wrap:wrap;margin:4px 0 14px}
			.s3m-stat{flex:1 1 150px;background:#f6f7f7;border:1px solid #dcdcde;border-radius:8px;padding:12px 16px}
			.s3m-stat b{display:block;font-size:24px;line-height:1.2}
			.s3m-stat span{color:#50575e}
			.s3m-badge{display:inline-block;padding:2px 9px;border-radius:10px;font-size:12px;font-weight:600}
			.s3m-badge.on{background:#e7f6e9;color:#007017}
			.s3m-badge.off{background:#fcf0e3;color:#8a4b00}
			.s3m-integrations td,.s3m-integrations th{padding:10px 8px}
			</style>

			<nav class="nav-tab-wrapper">
				<a class="nav-tab <?php echo 'status' === $tab ? 'nav-tab-active' : ''; ?>" href="<?php echo esc_url( $base . '&tab=status' ); ?>"><?php echo esc_html__( 'Статус', 's3-media' ); ?></a>
				<a class="nav-tab <?php echo 'integrations' === $tab ? 'nav-tab-active' : ''; ?>" href="<?php echo esc_url( $base . '&tab=integrations' ); ?>"><?php echo esc_html__( 'Интеграции', 's3-media' ); ?></a>
				<a class="nav-tab <?php echo 'diag' === $tab ? 'nav-tab-active' : ''; ?>" href="<?php echo esc_url( $base . '&tab=diag' ); ?>"><?php echo esc_html__( 'Диагностика', 's3-media' ); ?></a>
			</nav>

			<?php if ( is_array( $notice ) ) : ?>
				<div class="notice notice-<?php echo ! empty( $notice['ok'] ) ? 'success' : 'warning'; ?>"><p><?php echo esc_html( (string) ( $notice['text'] ?? '' ) ); ?></p></div>
			<?php endif; ?>

			<?php if ( 'status' === $tab ) : ?>
				<div class="s3m-card">
					<h2><?php echo esc_html__( 'Очередь', 's3-media' ); ?></h2>
					<div class="s3m-stats">
						<div class="s3m-stat"><b><?php echo (int) $counts['queued']; ?></b><span><?php echo esc_html__( 'в очереди', 's3-media' ); ?></span></div>
						<div class="s3m-stat"><b><?php echo (int) $counts['running']; ?></b><span><?php echo esc_html__( 'выполняется', 's3-media' ); ?></span></div>
						<div class="s3m-stat"><b><?php echo (int) $counts['failed']; ?></b><span><?php echo esc_html__( 'с ошибкой', 's3-media' ); ?></span></div>
					</div>
				</div>

				<div class="s3m-card">
					<h2><?php echo esc_html__( 'Миграция существующих изображений', 's3-media' ); ?></h2>
					<div class="s3m-stats">
						<div class="s3m-stat"><b><?php echo (int) $stats['registered']; ?></b><span><?php echo esc_html__( 'Из галереи', 's3-media' ); ?></span></div>
						<div class="s3m-stat"><b><?php echo (int) get_option( 's3m_filescan_done', 0 ); ?></b><span><?php echo esc_html__( 'Сканирование', 's3-media' ); ?></span></div>
					</div>
				</div>
			<?php elseif ( 'integrations' === $tab ) : ?>
				<div class="s3m-card">
					<h2><?php echo esc_html__( 'Статус интеграций', 's3-media' ); ?></h2>
					<table class="widefat striped s3m-integrations">
						<thead><tr><th>Интеграция</th><th>Статус</th><th>Детали</th></tr></thead>
						<tbody>
						<?php foreach ( self::integration_rows() as $row ) : ?>
							<tr>
								<td><strong><?php echo esc_html( (string) $row['name'] ); ?></strong></td>
								<td><span class="s3m-badge <?php echo ! empty( $row['active'] ) ? 'on' : 'off'; ?>"><?php echo ! empty( $row['active'] ) ? esc_html__( 'активна', 's3-media' ) : esc_html__( 'не активна', 's3-media' ); ?></span></td>
								<td><?php echo esc_html( (string) $row['detail'] ); ?></td>
							</tr>
						<?php endforeach; ?>
						</tbody>
					</table>
				</div>
			<?php else : ?>
				<div class="s3m-card">
					<h2><?php echo esc_html__( 'Проверка соединения', 's3-media' ); ?></h2>
					<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
						<input type="hidden" name="action" value="s3m_test" />
						<?php wp_nonce_field( 's3m_test' ); ?>
						<?php submit_button( __( 'Проверить соединение', 's3-media' ), 'secondary', 'submit', false ); ?>
					</form>
				</div>
				<div class="s3m-card">
					<h2><?php echo esc_html__( 'Диагностика', 's3-media' ); ?></h2>
					<textarea class="large-text code" rows="30" readonly onclick="this.select()"><?php echo esc_textarea( (string) wp_json_encode( self::build_diag(), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) ); ?></textarea>
				</div>
			<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * Every integration the plugin knows about and whether it is active now.
	 *
	 * @return array<int,array{name:string,active:bool,detail:string}>
	 */
	public static function integration_rows(): array {
		$s3   = Config::enabled() && Config::is_configured();
		$avat = class_exists( '\\S3Media\\Avatars' ) ? Avatars::enabled() : false;

		return array(
			array( 'name' => 'S3 хранилище', 'active' => $s3, 'detail' => $s3 ? Config::endpoint() . '/' . Config::bucket() : 'S3M_ENABLED выключен или не все константы заданы' ),
			array( 'name' => 'Clearfy Pro', 'active' => Avatars::clearfy_active(), 'detail' => Avatars::clearfy_active() ? 'плагин активен' : 'плагин не активен' ),
			array( 'name' => 'Clearfy: Локальные аватары', 'active' => $avat, 'detail' => $avat ? 'опция clearfy_option[local_avatars] = on' : 'опция выключена' ),
			array( 'name' => 'Аватары в S3', 'active' => $avat && $s3, 'detail' => $avat && $s3 ? 'новые и существующие аватары загружаются в S3 (WebP)' : 'ждёт включения локальных аватаров и S3' ),
			array( 'name' => 'Modern Minify', 'active' => class_exists( 'MMF_Cache' ), 'detail' => class_exists( 'MMF_Cache' ) ? 'кэш, sidecar, шрифты, аватары могут отдаваться с S3' : 'плагин не активен' ),
			array( 'name' => 'Expert Review', 'active' => false !== get_option( 'expert-review-settings', false ), 'detail' => false !== get_option( 'expert-review-settings', false ) ? 'аватары экспертов отдаются с S3 (фильтр опции)' : 'плагин не активен' ),
			array( 'name' => 'WP-Cron', 'active' => (bool) wp_next_scheduled( 's3m_worker' ), 'detail' => 'события s3m_worker и s3m_backfill_tick' ),
		);
	}

	/** Why an avatar attachment is/ isn't repairable: meta and file state per user. */
	public static function probe_avatars(): array {
		global $wpdb;
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT user_id, meta_value FROM {$wpdb->usermeta} WHERE meta_key=%s LIMIT 5", 'clearfy_local_avatar_id' ) );
		$out = array();
		$storage = Plugin::instance()->storage();
		$up = wp_get_upload_dir();

		foreach ( (array) $rows as $row ) {
			$id = (int) $row->meta_value;
			$file = (string) get_post_meta( $id, '_wp_attached_file', true );
			$meta = get_post_meta( $id, Config::META_KEY, true );
			$gen = is_array( $meta ) ? (string) ( $meta['active_generation'] ?? '' ) : '';
			$rec = is_array( $meta ) ? ( $meta['generations'][ $gen ] ?? null ) : null;
			$objs = is_array( $rec ) && is_array( $rec['objects'] ?? null ) ? $rec['objects'] : array();
			$full = 'absent';
			foreach ( $objs as $o ) {
				if ( (string) ( $o['relative'] ?? '' ) === $file ) {
					$full = ! empty( $o['uploaded'] ) ? 'uploaded' : 'unuploaded';
				}
			}
			$abs = trailingslashit( (string) $up['basedir'] ) . $file;
			$out[] = array( 'user_id' => (int) $row->user_id, 'id' => $id, 'file' => $file, 'status' => is_array( $meta ) ? ( $meta['status'] ?? null ) : null, 'gen' => $gen, 'gen_status' => is_array( $rec ) ? ( $rec['status'] ?? null ) : null, 'objects' => count( $objs ), 'full' => $full, 'file_exists' => is_file( $abs ), 'readable' => is_readable( $abs ), 'remote_full' => (string) $storage->get_remote_url( $id, 'full' ) );
		}

		return $out;
	}

	/** Non-S3 attachments: why they are still local/missing. */
	public static function probe_attachments(): array {
		global $wpdb;
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT pm.post_id FROM {$wpdb->postmeta} pm INNER JOIN {$wpdb->posts} p ON p.ID = pm.post_id AND p.post_type='attachment' WHERE pm.meta_key = %s AND ( pm.meta_value LIKE %s OR pm.meta_value LIKE %s OR pm.meta_value LIKE %s ) ORDER BY pm.post_id DESC LIMIT 12", Config::META_KEY, '%"status";s:7:\"missing\";%', '%"status";s:10:\"local_only\";%', '%"status";s:8:\"failed\";%' ) );
		$storage = Plugin::instance()->storage();
		$up = wp_get_upload_dir();
		$out = array();

		foreach ( (array) $rows as $row ) {
			$id = (int) $row->post_id;
			$file = (string) get_post_meta( $id, '_wp_attached_file', true );
			$meta = get_post_meta( $id, Config::META_KEY, true );
			$gen = is_array( $meta ) ? (string) ( $meta['active_generation'] ?? '' ) : '';
			$rec = is_array( $meta ) ? ( $meta['generations'][ $gen ] ?? null ) : null;
			$objs = is_array( $rec ) && is_array( $rec['objects'] ?? null ) ? $rec['objects'] : array();
			$full = 'absent';
			foreach ( $objs as $o ) {
				if ( (string) ( $o['relative'] ?? '' ) === $file ) {
					$full = ! empty( $o['uploaded'] ) ? 'uploaded' : 'unuploaded';
				}
			}
			$abs = trailingslashit( (string) $up['basedir'] ) . $file;
			$out[] = array( 'id' => $id, 'file' => $file, 'status' => is_array( $meta ) ? ( $meta['status'] ?? null ) : null, 'gen' => $gen, 'gen_status' => is_array( $rec ) ? ( $rec['status'] ?? null ) : null, 'objects' => count( $objs ), 'full' => $full, 'file_exists' => is_file( $abs ), 'readable' => is_readable( $abs ), 'remote_full' => (string) $storage->get_remote_url( $id, 'full' ) );
		}

		return $out;
	}

	/** Failed queue jobs with their error and (for file jobs) the uploads path. */
	public static function failed_jobs(): array {
		global $wpdb;
		$t = Queue::table();
		$rows = $wpdb->get_results( "SELECT id, attachment_id, operation, generation, attempts, last_error, updated_at FROM {$t} WHERE status='failed' ORDER BY id DESC LIMIT 30", ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table name from prefix.
		$map = get_option( 's3m_file_jobs', array() );
		$map = is_array( $map ) ? $map : array();

		foreach ( (array) $rows as $i => $row ) {
			if ( 'file' === ( $row['operation'] ?? '' ) ) {
				$rows[ $i ]['file'] = (string) ( $map[ $row['generation'] ] ?? '' );
			}
			unset( $rows[ $i ]['generation'] );
		}

		return is_array( $rows ) ? $rows : array();
	}

	/** Extended machine-readable diagnostics, built when the tab is opened. */
	public static function build_diag(): array {
		global $wpdb;

		$cron = _get_cron_array();
		$events = array();

		foreach ( (array) $cron as $timestamp => $hooks ) {
			foreach ( array( 's3m_worker', 's3m_backfill_tick' ) as $hook ) {
				if ( isset( $hooks[ $hook ] ) ) {
					$events[] = array( 'hook' => $hook, 'timestamp' => (int) $timestamp, 'date' => wp_date( 'Y-m-d H:i:s', (int) $timestamp ) );
				}
			}
		}

		$table = Queue::table();
		$rows  = $wpdb->get_results( "SELECT id, attachment_id, generation, operation, status, attempts, next_at, lease_until, last_error, updated_at FROM {$table} ORDER BY id DESC LIMIT 20", ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery -- table from $wpdb->prefix.
		$up    = wp_get_upload_dir();

		return array(
			'generated_at' => wp_date( 'c' ),
			'plugin'       => array( 'version' => S3M_VERSION, 'api' => Config::API_VERSION, 'php' => PHP_VERSION, 'wp' => get_bloginfo( 'version' ) ),
			'environment'  => array( 'php_extensions' => array( 'curl' => extension_loaded( 'curl' ), 'gd' => extension_loaded( 'gd' ), 'imagick' => extension_loaded( 'imagick' ), 'mbstring' => extension_loaded( 'mbstring' ) ), 'uploads_basedir' => (string) ( $up['basedir'] ?? '' ), 'uploads_writable' => is_writable( (string) ( $up['basedir'] ?? '' ) ), 'memory_limit' => (string) ini_get( 'memory_limit' ), 'multisite' => is_multisite() ),
			'config'       => array( 'enabled' => Config::enabled(), 'configured' => Config::is_configured(), 'endpoint' => Config::endpoint(), 'region' => Config::region(), 'bucket' => Config::bucket(), 'prefix' => Config::prefix(), 'public_base' => Config::public_base(), 'use_local' => Config::use_local(), 'delete_local' => Config::delete_local(), 'wait_timeout' => Config::wait_timeout() ),
			'integrations' => self::integration_rows(),
			'cron'         => array( 'now' => time(), 'backfill_next' => wp_next_scheduled( 's3m_backfill_tick' ), 'worker_next' => wp_next_scheduled( 's3m_worker' ), 'backfill_last' => get_option( 's3m_backfill_last', null ), 'worker_last' => get_option( 's3m_worker_last', null ), 'events' => $events, 'doing_cron' => '1' === get_transient( 'doing_cron' ) ),
			'backfill'     => array( 'stats' => Backfill::stats(), 'per_tick' => (int) apply_filters( 's3m_backfill_per_tick', 20 ), 'last' => get_option( 's3m_backfill_last', null ), 'candidate_sample' => Backfill::sample() ),
			'queue'        => array( 'counts' => Queue::counts(), 'recent' => is_array( $rows ) ? $rows : array(), 'failed' => self::failed_jobs() ),
			'local_sample' => self::local_sample(),
			'avatars_probe' => self::probe_avatars(),
			'attachments_probe' => self::probe_attachments(),
			'maintenance' => array( 'repair_cursor' => (int) get_option( 's3m_repair_cursor', 0 ), 'repair_fixed' => (int) get_option( 's3m_repair_fixed', 0 ), 'repair_last' => get_option( 's3m_repair_last', null ), 'filescan_cursor' => (string) get_option( 's3m_filescan_cursor', '' ), 'filescan_offloaded' => (int) get_option( 's3m_filescan_done', 0 ), 'repair_backoff_until' => (int) get_option( 's3m_repair_backoff', 0 ), 'filescan_next_round' => (int) get_option( 's3m_filescan_next_round', 0 ), 'dedupe_last' => (int) get_option( 's3m_dedupe_last', 0 ), 'repair_enabled' => class_exists( 'S3Media\\Repair' ), 'filescan_enabled' => class_exists( 'S3Media\\File_Scan' ), 'dedupe_enabled' => class_exists( 'S3Media\\Dedupe' ) ),
			'avatars'      => array( 'clearfy_active' => Avatars::clearfy_active(), 'local_avatars_option' => Avatars::enabled(), 'migrated' => (bool) get_option( 's3m_avatars_migrated' ) ),
			'settings_option_exists' => false !== get_option( 's3m_settings', false ),
		);
	}
	/** Diagnostic JSON: config, cron state, last runs, queue and recent jobs. */
	public static function handle_diag(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Недостаточно прав.', 's3-media' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( 's3m_diag' );
		set_transient( 's3m_diag_result', (string) wp_json_encode( self::build_diag(), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ), 300 );
		wp_safe_redirect( admin_url( 'options-general.php?page=' . self::PAGE . '&tab=diag' ) );
		exit;
	}

	/**
	 * First attachments still local (meta present, status not uploaded / not missing).
	 *
	 * @return array<int,array<string,mixed>>
	 */
	public static function local_sample(): array {
		global $wpdb;

		$ids = $wpdb->get_col( $wpdb->prepare(
			"SELECT p.ID FROM {$wpdb->posts} p INNER JOIN {$wpdb->postmeta} m ON m.post_id = p.ID AND m.meta_key = %s
			 WHERE p.post_type='attachment' AND p.post_status='inherit' AND m.meta_value NOT LIKE %s AND m.meta_value NOT LIKE %s ORDER BY p.ID ASC LIMIT 10",
			Config::META_KEY,
			'%"status";s:8:"uploaded";%',
			'%"status";s:7:"missing";%'
		) );

		$out = array();
		$storage = Plugin::instance()->storage();

		foreach ( (array) $ids as $id ) {
			$snap = null === $storage ? array() : $storage->status( (int) $id );
			$out[] = array( 'id' => (int) $id, 'status' => (string) ( $snap['status'] ?? '' ), 'error' => (string) ( $snap['error'] ?? '' ), 'generation' => (string) ( $snap['generation'] ?? '' ), 'uploaded' => (int) ( $snap['uploaded_count'] ?? 0 ), 'total' => (int) ( $snap['total_count'] ?? 0 ), 'attempts' => (int) ( $snap['attempts'] ?? 0 ) );
		}

		return $out;
	}

	public static function handle_test(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Недостаточно прав.', 's3-media' ), '', array( 'response' => 403 ) );
		}

		check_admin_referer( 's3m_test' );

		$client = S3_Client::from_config();

		if ( ! $client ) {
			$text = __( 'Настройки не заданы: проверьте S3M_ENABLED, S3M_ENDPOINT, S3M_REGION, S3M_BUCKET и ключи в wp-config.php.', 's3-media' );
			$ok   = false;
		} else {
			$result = $client->test_connection();
			$ok     = ! empty( $result['ok'] );
			$text   = (string) ( $result['message'] ?? '' );
		}

		set_transient(
			's3m_test_notice',
			array( 'ok' => $ok, 'text' => $text ),
			60
		);

		wp_safe_redirect( admin_url( 'options-general.php?page=' . self::PAGE . '&tab=diag' ) );
		exit;
	}

	public static function handle_backfill_scan(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Недостаточно прав.', 's3-media' ), '', array( 'response' => 403 ) );
		}

		check_admin_referer( 's3m_backfill' );

		$dry = Backfill::dry_run( 0 );

		set_transient( 's3m_test_notice', array( 'ok' => true, 'text' => sprintf( __( 'Кандидатов на миграцию: %d. Объём оригиналов: %s МБ. Нажмите «Зарегистрировать следующую партию», чтобы поставить их в очередь.', 's3-media' ), (int) $dry['candidates'], number_format_i18n( $dry['bytes'] / 1048576, 2 ) ) ), 300 );

		wp_safe_redirect( admin_url( 'options-general.php?page=' . self::PAGE . '&tab=migration' ) );
		exit;
	}

	public static function handle_backfill_apply(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Недостаточно прав.', 's3-media' ), '', array( 'response' => 403 ) );
		}

		check_admin_referer( 's3m_backfill' );

		if ( ! Config::enabled() || ! Config::is_configured() ) {
			set_transient( 's3m_test_notice', array( 'ok' => false, 'text' => __( 'Загрузка в S3 не включена или настройки неполные - миграция не запущена.', 's3-media' ) ), 300 );
		} else {
			$limit = isset( $_POST['limit'] ) ? absint( $_POST['limit'] ) : 50;
			$limit = max( 1, min( 500, $limit ) );
			$done  = Backfill::apply( $limit );

			set_transient( 's3m_test_notice', array( 'ok' => true, 'text' => sprintf( __( 'Зарегистрировано и поставлено в очередь: %1$d. Осталось кандидатов: %2$d. Загрузку выполняет очередь (WP-Cron) - обновите страницу через минуту.', 's3-media' ), (int) $done['queued'], (int) $done['left'] ) ), 300 );
		}

		wp_safe_redirect( admin_url( 'options-general.php?page=' . self::PAGE . '&tab=migration' ) );
		exit;
	}

	public static function routes(): void {
		register_rest_route( self::NS, '/attachments/(?P<id>\d+)/status', array(
			array(
				'methods'             => 'GET',
				'callback'            => array( self::class, 'rest_status' ),
				'permission_callback' => array( self::class, 'can_attachment' ),
			),
		) );

		foreach ( array( 'offload', 'replace', 'delete' ) as $action ) {
			register_rest_route( self::NS, '/attachments/(?P<id>\d+)/' . $action, array(
				array(
					'methods'             => 'POST',
					'callback'            => array( self::class, 'rest_' . $action ),
					'permission_callback' => array( self::class, 'can_attachment' ),
				),
			) );
		}
	}

	/**
	 * @param \WP_REST_Request $request Request.
	 */
	public static function can_attachment( $request ): bool {
		$id = (int) $request['id'];

		return current_user_can( 'upload_files' ) && ( current_user_can( 'edit_post', $id ) || current_user_can( 'edit_others_posts' ) );
	}

	/**
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response
	 */
	public static function rest_status( $request ) {
		return rest_ensure_response( Plugin::instance()->storage()->status( (int) $request['id'] ) );
	}

	/**
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response
	 */
	public static function rest_offload( $request ) {
		$async = null === $request->get_param( 'async' ) ? true : (bool) $request->get_param( 'async' );

		return rest_ensure_response( Plugin::instance()->storage()->offload_attachment( (int) $request['id'], array( 'async' => $async ) ) );
	}

	/**
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response
	 */
	public static function rest_replace( $request ) {
		return rest_ensure_response( Plugin::instance()->storage()->replace_attachment( (int) $request['id'], array( 'async' => false ) ) );
	}

	/**
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response
	 */
	public static function rest_delete( $request ) {
		return rest_ensure_response( Plugin::instance()->storage()->delete_attachment( (int) $request['id'] ) );
	}
}

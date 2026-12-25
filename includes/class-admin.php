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
		if ( ! in_array( $tab, array( 'status', 'migration', 'diag' ), true ) ) {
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
			<h1>S3 Media</h1>
			<p class="s3m-lead"><?php echo esc_html__( 'Настройки - константами в wp-config.php. Документация - README.md репозитория плагина.', 's3-media' ); ?></p>

			<style>
			.s3m-wrap .nav-tab-wrapper{margin-bottom:18px}
			.s3m-card{background:#fff;border:1px solid #dcdcde;border-radius:8px;padding:20px 24px;margin:0 0 18px;max-width:980px;box-shadow:0 1px 2px rgba(0,0,0,.04)}
			.s3m-card h2{margin:0 0 14px;font-size:16px}
			.s3m-grid{display:grid;grid-template-columns:minmax(180px,240px) 1fr;gap:8px 18px;margin:0}
			.s3m-grid dt{font-weight:600;color:#50575e}
			.s3m-grid dd{margin:0}
			.s3m-actions{display:flex;flex-wrap:wrap;gap:12px;align-items:center;margin-top:16px}
			.s3m-actions form{display:flex;flex-wrap:wrap;gap:8px;align-items:center;margin:0}
			.s3m-actions .button{margin:0}
			.s3m-actions input[type=number]{width:80px}
			.s3m-stats{display:flex;gap:14px;flex-wrap:wrap;margin:4px 0 14px}
			.s3m-stat{flex:1 1 150px;background:#f6f7f7;border:1px solid #dcdcde;border-radius:8px;padding:12px 16px}
			.s3m-stat b{display:block;font-size:24px;line-height:1.2}
			.s3m-stat span{color:#50575e}
			.s3m-badge{display:inline-block;padding:2px 9px;border-radius:10px;font-size:12px;font-weight:600}
			.s3m-badge.on{background:#e7f6e9;color:#007017}
			.s3m-badge.off{background:#fcf0e3;color:#8a4b00}
			</style>

			<nav class="nav-tab-wrapper">
				<a class="nav-tab <?php echo 'status' === $tab ? 'nav-tab-active' : ''; ?>" href="<?php echo esc_url( $base . '&tab=status' ); ?>"><?php echo esc_html__( 'Статус', 's3-media' ); ?></a>
				<a class="nav-tab <?php echo 'migration' === $tab ? 'nav-tab-active' : ''; ?>" href="<?php echo esc_url( $base . '&tab=migration' ); ?>"><?php echo esc_html__( 'Миграция изображений', 's3-media' ); ?></a>
				<a class="nav-tab <?php echo 'diag' === $tab ? 'nav-tab-active' : ''; ?>" href="<?php echo esc_url( $base . '&tab=diag' ); ?>"><?php echo esc_html__( 'Диагностика', 's3-media' ); ?></a>
			</nav>

			<?php if ( is_array( $notice ) ) : ?>
				<div class="notice notice-<?php echo ! empty( $notice['ok'] ) ? 'success' : 'warning'; ?>"><p><?php echo esc_html( (string) ( $notice['text'] ?? '' ) ); ?></p></div>
			<?php endif; ?>

			<?php if ( 'status' === $tab ) : ?>
				<div class="s3m-card">
					<h2><?php echo esc_html__( 'Подключение', 's3-media' ); ?></h2>
					<dl class="s3m-grid">
						<dt><?php echo esc_html__( 'Загрузка (S3M_ENABLED)', 's3-media' ); ?></dt>
						<dd><span class="s3m-badge <?php echo Config::enabled() ? 'on' : 'off'; ?>"><?php echo Config::enabled() ? 'true' : 'false'; ?></span></dd>
						<dt><?php echo esc_html__( 'Endpoint (S3M_ENDPOINT)', 's3-media' ); ?></dt>
						<dd><code><?php echo esc_html( '' !== Config::endpoint() ? Config::endpoint() : '-' ); ?></code></dd>
						<dt><?php echo esc_html__( 'Регион (S3M_REGION)', 's3-media' ); ?></dt>
						<dd><code><?php echo esc_html( '' !== Config::region() ? Config::region() : '-' ); ?></code></dd>
						<dt><?php echo esc_html__( 'Bucket (S3M_BUCKET)', 's3-media' ); ?></dt>
						<dd><code><?php echo esc_html( '' !== Config::bucket() ? Config::bucket() : '-' ); ?></code></dd>
						<dt><?php echo esc_html__( 'Префикс (S3M_PREFIX)', 's3-media' ); ?></dt>
						<dd><code><?php echo esc_html( '' !== Config::prefix() ? Config::prefix() : __( '(корень bucket - объекты появятся с первой загрузкой)', 's3-media' ) ); ?></code></dd>
						<dt><?php echo esc_html__( 'Ключи (S3M_ACCESS_KEY / S3M_SECRET_KEY)', 's3-media' ); ?></dt>
						<dd><span class="s3m-badge <?php echo Config::is_configured() ? 'on' : 'off'; ?>"><?php echo Config::is_configured() ? esc_html__( 'заданы', 's3-media' ) : esc_html__( 'не заданы', 's3-media' ); ?></span></dd>
					</dl>
					<div class="s3m-actions">
						<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
							<input type="hidden" name="action" value="s3m_test" />
							<?php wp_nonce_field( 's3m_test' ); ?>
							<?php submit_button( __( 'Проверить соединение', 's3-media' ), 'secondary', 'submit', false ); ?>
						</form>
					</div>
				</div>

				<div class="s3m-card">
					<h2><?php echo esc_html__( 'Очередь', 's3-media' ); ?></h2>
					<div class="s3m-stats">
						<div class="s3m-stat"><b><?php echo (int) $counts['queued']; ?></b><span><?php echo esc_html__( 'в очереди', 's3-media' ); ?></span></div>
						<div class="s3m-stat"><b><?php echo (int) $counts['running']; ?></b><span><?php echo esc_html__( 'выполняется', 's3-media' ); ?></span></div>
						<div class="s3m-stat"><b><?php echo (int) $counts['failed']; ?></b><span><?php echo esc_html__( 'с ошибкой', 's3-media' ); ?></span></div>
					</div>
					<p class="description"><?php echo esc_html__( 'Очередь обрабатывает WP-Cron раз в минуту: до 20 секунд за тик, до 4 попыток с backoff. Статус вложения - wp s3-media status <id>. После подтверждённой загрузки локальные файлы удаляются; S3M_DELETE_LOCAL=false оставляет их.', 's3-media' ); ?></p>
					<p class="description"><?php echo esc_html( sprintf( 'Миграция: следующий тик %s, очередь: следующий тик %s.', wp_next_scheduled( 's3m_backfill_tick' ) ? wp_date( 'Y-m-d H:i:s', (int) wp_next_scheduled( 's3m_backfill_tick' ) ) : 'не запланирован', wp_next_scheduled( 's3m_worker' ) ? wp_date( 'Y-m-d H:i:s', (int) wp_next_scheduled( 's3m_worker' ) ) : 'не запланирован' ) ); ?></p>
				</div>
			<?php elseif ( 'migration' === $tab ) : ?>
				<div class="s3m-card">
					<h2><?php echo esc_html__( 'Миграция существующих изображений', 's3-media' ); ?></h2>
					<div class="s3m-stats">
						<div class="s3m-stat"><b><?php echo (int) $stats['total']; ?></b><span><?php echo esc_html__( 'изображений записей', 's3-media' ); ?></span></div>
						<div class="s3m-stat"><b><?php echo (int) $stats['registered']; ?></b><span><?php echo esc_html__( 'уже зарегистрировано', 's3-media' ); ?></span></div>
						<div class="s3m-stat"><b><?php echo (int) $stats['candidates']; ?></b><span><?php echo esc_html__( 'кандидатов', 's3-media' ); ?></span></div>
					</div>
					<p><?php echo esc_html__( 'Миграция идёт сама: WP-Cron раз в минуту регистрирует до 20 кандидатов и ставит загрузку в очередь; очередь загружает и проверяет объекты, после подтверждения локальные файлы удаляются. Берутся только изображения, прикреплённые к записям (post): обложки и картинки из записей. Страницы, другие типы записей и неприкреплённые файлы не трогаются. Префикс в S3 виртуальный - появится с первым объектом.', 's3-media' ); ?></p>
				</div>
			<?php else : ?>
				<div class="s3m-card">
					<h2><?php echo esc_html__( 'Диагностика', 's3-media' ); ?></h2>
					<p><?php echo esc_html__( 'Машиночитаемый отчёт: конфигурация, cron, последние запуски, очередь и последние задания. Кнопка формирует JSON; он показывается ниже и не сохраняется навсегда.', 's3-media' ); ?></p>
					<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
						<input type="hidden" name="action" value="s3m_diag" />
						<?php wp_nonce_field( 's3m_diag' ); ?>
						<?php submit_button( __( 'Сформировать диагностику', 's3-media' ), 'primary', 'submit', false ); ?>
					</form>
					<?php $diag = get_transient( 's3m_diag_result' ); if ( is_string( $diag ) && '' !== $diag ) : delete_transient( 's3m_diag_result' ); ?>
						<h3><?php echo esc_html__( 'Отчёт (JSON)', 's3-media' ); ?></h3>
						<textarea class="large-text code" rows="28" readonly onclick="this.select()"><?php echo esc_textarea( $diag ); ?></textarea>
					<?php endif; ?>
				</div>
			<?php endif; ?>
		</div>
		<?php
	}

	/** Diagnostic JSON: config, cron state, last runs, queue and recent jobs. */
	public static function handle_diag(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Недостаточно прав.', 's3-media' ), '', array( 'response' => 403 ) );
		}

		check_admin_referer( 's3m_diag' );

		global $wpdb;

		$cron  = _get_cron_array();
		$jobs  = array();
		$cron_events = array();

		foreach ( (array) $cron as $timestamp => $hooks ) {
			foreach ( array( 's3m_worker', 's3m_backfill_tick' ) as $hook ) {
				if ( isset( $hooks[ $hook ] ) ) {
					$cron_events[] = array( 'hook' => $hook, 'timestamp' => (int) $timestamp, 'date' => wp_date( 'Y-m-d H:i:s', (int) $timestamp ) );
				}
			}
		}

		$table = Queue::table();
		$rows  = $wpdb->get_results( "SELECT id, attachment_id, generation, operation, status, attempts, next_at, lease_until, last_error, updated_at FROM {$table} ORDER BY id DESC LIMIT 20", ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery -- table from $wpdb->prefix.

		$diag = array(
			'generated_at'   => wp_date( 'c' ),
			'plugin'         => array( 'version' => S3M_VERSION, 'api' => Config::API_VERSION, 'php' => PHP_VERSION, 'wp' => get_bloginfo( 'version' ) ),
			'config'         => array( 'enabled' => Config::enabled(), 'configured' => Config::is_configured(), 'endpoint' => Config::endpoint(), 'region' => Config::region(), 'bucket' => Config::bucket(), 'prefix' => Config::prefix(), 'public_base' => Config::public_base(), 'use_local' => Config::use_local(), 'delete_local' => Config::delete_local(), 'wait_timeout' => Config::wait_timeout() ),
			'cron'           => array( 'now' => time(), 'backfill_next' => wp_next_scheduled( 's3m_backfill_tick' ), 'worker_next' => wp_next_scheduled( 's3m_worker' ), 'backfill_last' => get_option( 's3m_backfill_last', null ), 'worker_last' => get_option( 's3m_worker_last', null ), 'events' => $cron_events, 'doing_cron' => '1' === get_transient( 'doing_cron' ) ),
			'backfill'       => array( 'stats' => Backfill::stats(), 'per_tick' => (int) apply_filters( 's3m_backfill_per_tick', 20 ), 'last' => get_option( 's3m_backfill_last', null ), 'candidate_sample' => Backfill::sample() ),
			'queue'          => array( 'counts' => Queue::counts(), 'recent' => is_array( $rows ) ? $rows : array() ),
			'local_sample'   => self::local_sample(),
			'settings_option_exists' => false !== get_option( 's3m_settings', false ),
		);

		$diag['local_sample'] = self::local_sample();

		set_transient( 's3m_diag_result', (string) wp_json_encode( $diag, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ), 300 );

		wp_safe_redirect( admin_url( 'options-general.php?page=' . self::PAGE . '&tab=diag' ) );
		exit;
	}

	/**
	 * First attachments that are still local (meta present, status not uploaded).
	 *
	 * @return array<int,array<string,mixed>>
	 */
	public static function local_sample(): array {
		global $wpdb;

		$ids = $wpdb->get_col( $wpdb->prepare(
			"SELECT p.ID FROM {$wpdb->posts} p INNER JOIN {$wpdb->postmeta} m ON m.post_id = p.ID AND m.meta_key = %s
			 WHERE p.post_type='attachment' AND p.post_status='inherit' AND m.meta_value NOT LIKE %s ORDER BY p.ID ASC LIMIT 10",
			Config::META_KEY,
			'%"status";s:8:"uploaded";%'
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

		wp_safe_redirect( admin_url( 'options-general.php?page=' . self::PAGE . '&tab=status' ) );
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

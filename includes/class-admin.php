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
		add_action( 'admin_post_s3m_backfill_scan', array( self::class, 'handle_backfill_scan' ) );
		add_action( 'admin_post_s3m_backfill_apply', array( self::class, 'handle_backfill_apply' ) );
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

		$counts = Queue::counts();
		$notice = get_transient( 's3m_test_notice' );

		if ( is_array( $notice ) ) {
			delete_transient( 's3m_test_notice' );
		}
		?>
		<div class="wrap">
			<h1><?php echo esc_html__( 'S3 Media', 's3-media' ); ?></h1>
			<p><?php echo esc_html__( 'Настройки плагина берутся только из констант wp-config.php - в базе данных они не хранятся. Полная документация: README.md репозитория плагина.', 's3-media' ); ?></p>
			<?php if ( is_array( $notice ) ) : ?>
				<div class="notice notice-<?php echo ! empty( $notice['ok'] ) ? 'success' : 'warning'; ?>"><p><?php echo esc_html( (string) ( $notice['text'] ?? '' ) ); ?></p></div>
			<?php endif; ?>
			<table class="form-table" role="presentation">
				<tr><th scope="row"><?php echo esc_html__( 'Загрузка включена (S3M_ENABLED)', 's3-media' ); ?></th><td><code><?php echo Config::enabled() ? 'true' : 'false'; ?></code></td></tr>
				<tr><th scope="row"><?php echo esc_html__( 'Endpoint (S3M_ENDPOINT)', 's3-media' ); ?></th><td><code><?php echo esc_html( '' !== Config::endpoint() ? Config::endpoint() : '-' ); ?></code></td></tr>
				<tr><th scope="row"><?php echo esc_html__( 'Регион (S3M_REGION)', 's3-media' ); ?></th><td><code><?php echo esc_html( '' !== Config::region() ? Config::region() : '-' ); ?></code></td></tr>
				<tr><th scope="row"><?php echo esc_html__( 'Bucket (S3M_BUCKET)', 's3-media' ); ?></th><td><code><?php echo esc_html( '' !== Config::bucket() ? Config::bucket() : '-' ); ?></code></td></tr>
				<tr><th scope="row"><?php echo esc_html__( 'Префикс (S3M_PREFIX)', 's3-media' ); ?></th><td><code><?php echo esc_html( '' !== Config::prefix() ? Config::prefix() : __( '(корень bucket)', 's3-media' ) ); ?></code></td></tr>
				<tr><th scope="row"><?php echo esc_html__( 'Ключи (S3M_ACCESS_KEY / S3M_SECRET_KEY)', 's3-media' ); ?></th><td><code><?php echo Config::is_configured() ? esc_html__( 'заданы', 's3-media' ) : esc_html__( 'не заданы', 's3-media' ); ?></code></td></tr>
				<tr><th scope="row"><?php echo esc_html__( 'Очередь', 's3-media' ); ?></th><td><code><?php echo esc_html( sprintf( 'queued %d / running %d / failed %d', $counts['queued'], $counts['running'], $counts['failed'] ) ); ?></code></td></tr>
			</table>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="s3m_test" />
				<?php wp_nonce_field( 's3m_test' ); ?>
				<?php submit_button( __( 'Проверить соединение', 's3-media' ), 'secondary', 'submit', false ); ?>
			</form>

			<h2><?php echo esc_html__( 'Миграция существующих изображений', 's3-media' ); ?></h2>
			<?php $stats = Backfill::stats(); ?>
			<p><?php echo esc_html( sprintf( __( 'Изображений в медиатеке: %1$d. Уже зарегистрировано: %2$d. Кандидатов: %3$d.', 's3-media' ), $stats['total'], $stats['registered'], $stats['candidates'] ) ); ?></p>
			<p class="description"><?php echo esc_html__( 'Автоматически ничего не запускается. Сначала «Посчитать», затем регистрировать партиями - каждая партия ставится в очередь, WP-Cron загружает объекты и проверяет их. Префикс в S3 - виртуальный: он появится при загрузке первого объекта. Локальные файлы не удаляются.', 's3-media' ); ?></p>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="display:inline-block;margin-right:1em;">
				<input type="hidden" name="action" value="s3m_backfill_scan" />
				<?php wp_nonce_field( 's3m_backfill' ); ?>
				<?php submit_button( __( 'Посчитать (dry-run)', 's3-media' ), 'secondary', 'submit', false ); ?>
			</form>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="display:inline-block;">
				<input type="hidden" name="action" value="s3m_backfill_apply" />
				<?php wp_nonce_field( 's3m_backfill' ); ?>
				<label><?php echo esc_html__( 'Партия:', 's3-media' ); ?> <input type="number" name="limit" value="50" min="1" max="500" class="small-text" /></label>
				<?php submit_button( __( 'Зарегистрировать следующую партию', 's3-media' ), 'secondary', 'submit', false ); ?>
			</form>
		</div>
		<?php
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

		wp_safe_redirect( admin_url( 'options-general.php?page=' . self::PAGE ) );
		exit;
	}

	public static function handle_backfill_scan(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Недостаточно прав.', 's3-media' ), '', array( 'response' => 403 ) );
		}

		check_admin_referer( 's3m_backfill' );

		$dry = Backfill::dry_run( 0 );

		set_transient( 's3m_test_notice', array( 'ok' => true, 'text' => sprintf( __( 'Кандидатов на миграцию: %d. Объём оригиналов: %s МБ. Нажмите «Зарегистрировать следующую партию», чтобы поставить их в очередь.', 's3-media' ), (int) $dry['candidates'], number_format_i18n( $dry['bytes'] / 1048576, 2 ) ) ), 300 );

		wp_safe_redirect( admin_url( 'options-general.php?page=' . self::PAGE ) );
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

		wp_safe_redirect( admin_url( 'options-general.php?page=' . self::PAGE ) );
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

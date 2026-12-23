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
		Config::register_settings();

		add_action( 'admin_menu', array( self::class, 'menu' ) );
		add_action( 'admin_post_s3m_test', array( self::class, 'handle_test' ) );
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

		$settings = Config::settings();
		$counts   = Queue::counts();
		$notice   = get_transient( 's3m_test_notice' );

		if ( is_array( $notice ) ) {
			delete_transient( 's3m_test_notice' );
		}
		?>
		<div class="wrap">
			<h1><?php echo esc_html__( 'S3 Media', 's3-media' ); ?></h1>
			<p><?php echo esc_html__( 'Новые медиафайлы WordPress сохраняются локально и загружаются в S3-совместимое хранилище. Локальный файл остаётся резервной копией.', 's3-media' ); ?></p>

			<?php if ( is_array( $notice ) ) : ?>
				<div class="notice notice-<?php echo ! empty( $notice['ok'] ) ? 'success' : 'warning'; ?>"><p><?php echo esc_html( (string) ( $notice['text'] ?? '' ) ); ?></p></div>
			<?php endif; ?>

			<form method="post" action="options.php">
				<?php settings_fields( 's3m_settings_group' ); ?>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><?php echo esc_html__( 'Загружать новые медиафайлы в S3', 's3-media' ); ?></th>
						<td>
							<label>
								<input type="checkbox" name="<?php echo esc_attr( Config::OPTION ); ?>[enabled]" value="1" <?php checked( ! empty( $settings['enabled'] ) ); ?> />
								<?php echo esc_html__( 'Включено', 's3-media' ); ?>
							</label>
							<p class="description"><?php echo esc_html__( 'Выключено - плагин только хранит настройки и ничего не загружает; сайт работает на локальных файлах.', 's3-media' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="s3m-endpoint"><?php echo esc_html__( 'Адрес сервиса (endpoint)', 's3-media' ); ?></label></th>
						<td><input class="regular-text" type="text" id="s3m-endpoint" name="<?php echo esc_attr( Config::OPTION ); ?>[endpoint]" value="<?php echo esc_attr( (string) $settings['endpoint'] ); ?>" placeholder="https://s3.example.com" /></td>
					</tr>
					<tr>
						<th scope="row"><label for="s3m-region"><?php echo esc_html__( 'Регион', 's3-media' ); ?></label></th>
						<td><input class="regular-text" type="text" id="s3m-region" name="<?php echo esc_attr( Config::OPTION ); ?>[region]" value="<?php echo esc_attr( (string) $settings['region'] ); ?>" placeholder="us-east-1" /></td>
					</tr>
					<tr>
						<th scope="row"><label for="s3m-bucket"><?php echo esc_html__( 'Bucket', 's3-media' ); ?></label></th>
						<td><input class="regular-text" type="text" id="s3m-bucket" name="<?php echo esc_attr( Config::OPTION ); ?>[bucket]" value="<?php echo esc_attr( (string) $settings['bucket'] ); ?>" placeholder="my-bucket" /></td>
					</tr>
					<tr>
						<th scope="row"><label for="s3m-prefix"><?php echo esc_html__( 'Префикс ключей (необязательно)', 's3-media' ); ?></label></th>
						<td><input class="regular-text" type="text" id="s3m-prefix" name="<?php echo esc_attr( Config::OPTION ); ?>[prefix]" value="<?php echo esc_attr( (string) $settings['prefix'] ); ?>" placeholder="media/ (пусто - корень bucket)" /></td>
					</tr>
					<tr>
						<th scope="row"><?php echo esc_html__( 'Ключи доступа', 's3-media' ); ?></th>
						<td>
							<?php if ( Config::is_configured() ) : ?>
								<code><?php echo esc_html__( 'заданы - плагин готов к загрузке', 's3-media' ); ?></code>
							<?php else : ?>
								<code><?php echo esc_html__( 'не заданы', 's3-media' ); ?></code>
							<?php endif; ?>
							<p class="description"><?php echo esc_html__( 'Ключи не хранятся в базе данных и не вводятся на этой странице. Добавьте две константы в wp-config.php сайта:', 's3-media' ); ?></p>
							<pre style="padding:10px;background:#f6f7f7;border:1px solid #dcdcde;">define( 'S3M_ACCESS_KEY', 'ВАШ_ACCESS_KEY' );
define( 'S3M_SECRET_KEY', 'ВАШ_SECRET_KEY' );</pre>
							<p class="description"><?php echo esc_html__( 'Строку добавьте до строки \'That\'s all, stop editing!\' (или в начало файла). После сохранения wp-config.php обновите эту страницу. Вместо констант можно задать фильтры s3m_access_key и s3m_secret_key в mu-plugin.', 's3-media' ); ?></p>
							<p class="description"><?php echo esc_html__( 'Ключ лучше выпускать отдельный, с правами только на PUT/GET/HEAD/DELETE объектов под выбранным префиксом. Поля выше (endpoint, регион, bucket, префикс) хранятся в базе и этой страницей сохраняются.', 's3-media' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php echo esc_html__( 'Очередь', 's3-media' ); ?></th>
						<td><code><?php echo esc_html( sprintf( 'queued %d / running %d / failed %d', $counts['queued'], $counts['running'], $counts['failed'] ) ); ?></code></td>
					</tr>
				</table>
				<?php submit_button(); ?>
			</form>

			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="s3m_test" />
				<?php wp_nonce_field( 's3m_test' ); ?>
				<?php submit_button( __( 'Проверить соединение', 's3-media' ), 'secondary', 'submit', false ); ?>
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
		$result = $client ? $client->test_connection() : array( 'ok' => false, 'code' => 0 );

		set_transient(
			's3m_test_notice',
			array(
				'ok'   => ! empty( $result['ok'] ),
				'text' => ! empty( $result['ok'] )
					? sprintf( __( 'S3 ответил на подписанный запрос: HTTP %d.', 's3-media' ), (int) $result['code'] )
					: ( Config::is_configured() ? sprintf( __( 'S3 не ответил: HTTP %d.', 's3-media' ), (int) $result['code'] ) : __( 'Ключи доступа не заданы.', 's3-media' ) ),
			),
			60
		);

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

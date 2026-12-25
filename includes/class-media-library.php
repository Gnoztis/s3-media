<?php
declare(strict_types=1);

namespace S3Media;

if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * S3 in the WordPress Media Library.
 *
 * - a "S3" column in the list view shows the state of every attachment
 *   (uploaded, queued, failed, local_only, ...);
 * - for users who cannot edit other people's posts the media modal / REST
 *   attachment query is limited to their own uploads, so the cover picker and
 *   the insert-image dialog offer their own S3-backed images only.
 *
 * The URLs themselves already come from S3 through the storage URL filters.
 */
final class Media_Library {

	public static function register(): void {
		add_filter( 'manage_media_columns', array( self::class, 'columns' ) );
		add_action( 'manage_media_custom_column', array( self::class, 'column' ), 10, 2 );
		add_filter( 'ajax_query_attachments_args', array( self::class, 'own_media_args' ) );
		add_filter( 'rest_attachment_query', array( self::class, 'own_media_rest' ), 10, 2 );
		add_action( 'admin_head-upload.php', array( self::class, 'styles' ) );
		add_action( 'restrict_manage_posts', array( self::class, 'filter_dropdown' ) );
		add_filter( 'pre_get_posts', array( self::class, 'filter_query' ) );
		add_filter( 'media_row_actions', array( self::class, 'row_action' ), 10, 3 );
		add_action( 'admin_post_s3m_send_to_s3', array( self::class, 'handle_send' ) );
		add_filter( 'bulk_actions-upload', array( self::class, 'bulk_actions' ) );
		add_filter( 'handle_bulk_actions-upload', array( self::class, 'handle_bulk' ), 10, 3 );
		add_action( 'admin_notices', array( self::class, 'notice' ) );
	}

	/**
	 * @param array $columns Columns.
	 * @return array
	 */
	public static function columns( $columns ): array {
		$columns       = is_array( $columns ) ? $columns : array();
		$columns['s3m'] = __( 'S3', 's3-media' );

		return $columns;
	}

	/**
	 * @param string $name Column name.
	 * @param int    $post_id Attachment ID.
	 */
	public static function column( $name, $post_id ): void {
		if ( 's3m' !== $name ) {
			return;
		}

		$storage = Plugin::instance()->storage();

		if ( null === $storage ) {
			echo '<span class="s3m-st">-</span>';
			return;
		}

		$snap   = $storage->status( (int) $post_id );
		$status = (string) ( $snap['status'] ?? 'local_only' );
		$class  = 's3m-st ' . sanitize_html_class( $status );

		$label = $status;

		if ( 'uploaded' === $status ) {
			$full = (string) $storage->get_remote_url( (int) $post_id, 'full' );

			if ( '' === $full ) {
				$label = __( 'неполный', 's3-media' );
				$class = 's3m-st local_only';
			} else {
				$label = 'S3';
			}
		} elseif ( in_array( $status, array( 'queued', 'uploading', 'pending' ), true ) ) {
			$label = __( 'в очереди', 's3-media' );
		} elseif ( 'failed' === $status ) {
			$label = __( 'ошибка', 's3-media' );
		} elseif ( 'local_only' === $status ) {
			$label = __( 'локально', 's3-media' );
		}

		printf(
			'<span class="%1$s" title="%2$s">%3$s</span>',
			esc_attr( $class ),
			esc_attr( (string) ( $snap['error'] ?? '' ) . ' ' . $status ),
			esc_html( $label )
		);
	}

	public static function styles(): void {
		?>
		<style>
		.s3m-st{display:inline-block;padding:2px 8px;border-radius:10px;font-size:12px;background:#f0f0f1;color:#50575e}
		.s3m-st.uploaded{background:#e7f6e9;color:#007017}
		.s3m-st.failed{background:#fcf0e3;color:#8a4b00}
		.s3m-st.queued,.s3m-st.uploading,.s3m-st.pending{background:#e8f0fe;color:#174ea6}
		</style>
		<?php
	}

	/**
	 * Cover picker / insert-media modal: a user without edit_others_posts sees
	 * only their own uploads (their own S3-backed images).
	 *
	 * @param array $query Query args.
	 * @return array
	 */
	public static function own_media_args( $query ): array {
		$query = is_array( $query ) ? $query : array();

		if ( ! current_user_can( 'edit_others_posts' ) && is_user_logged_in() ) {
			$query['author'] = get_current_user_id();
		}

		return $query;
	}

	/**
	 * Same rule for the block editor / REST media queries.
	 *
	 * @param array           $args    Query args.
	 * @param \WP_REST_Request $request Request.
	 * @return array
	 */
	public static function own_media_rest( $args, $request = null ): array {
		$args = is_array( $args ) ? $args : array();

		if ( ! current_user_can( 'edit_others_posts' ) && is_user_logged_in() ) {
			$args['author'] = get_current_user_id();
		}

		return $args;
	}
	/**
	 * Filters above the media list: All / In S3 / Local.
	 */
	public static function filter_dropdown( $post_type = '' ): void {
		if ( 'attachment' !== $post_type ) {
			return;
		}

		$current = isset( $_GET['s3m_storage'] ) ? sanitize_key( wp_unslash( (string) $_GET['s3m_storage'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only filter.
		$options = array( '' => __( 'Все медиафайлы', 's3-media' ), 's3' => __( 'В S3', 's3-media' ), 'local' => __( 'Локально', 's3-media' ) );
		echo '<select name="s3m_storage">';
		foreach ( $options as $value => $label ) {
			echo '<option value="' . esc_attr( $value ) . '" ' . selected( $current, $value, false ) . '>' . esc_html( $label ) . '</option>';
		}
		echo '</select>';
	}

	/**
	 * @param \WP_Query $query Query.
	 */
	public static function filter_query( $query ): void {
		global $pagenow;

		if ( ! is_admin() || 'upload.php' !== $pagenow || ! $query->is_main_query() ) {
			return;
		}

		$which = isset( $_GET['s3m_storage'] ) ? sanitize_key( wp_unslash( (string) $_GET['s3m_storage'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only filter.

		if ( ! in_array( $which, array( 's3', 'local' ), true ) ) {
			return;
		}

		$existing = $query->get( 'meta_query' );
		$existing = is_array( $existing ) ? $existing : array();
		$uploaded = '"status";s:8:"uploaded";';

		if ( 's3' === $which ) {
			$existing[] = array( 'key' => Config::META_KEY, 'value' => $uploaded, 'compare' => 'LIKE' );
		} else {
			$existing['relation'] = 'AND';
			$existing[] = array(
				'relation' => 'OR',
				array( 'key' => Config::META_KEY, 'compare' => 'NOT EXISTS' ),
				array( 'key' => Config::META_KEY, 'value' => $uploaded, 'compare' => 'NOT LIKE' ),
			);
		}

		$query->set( 'meta_query', $existing );
	}

	/**
	 * Row action «Отправить в S3» for attachments that are still local.
	 *
	 * @param array    $actions Actions.
	 * @param \WP_Post $post    Attachment.
	 * @param bool     $detach  Detach link flag (unused).
	 * @return array
	 */
	public static function row_action( $actions, $post, $detach = false ): array {
		$actions = is_array( $actions ) ? $actions : array();
		$storage = Plugin::instance()->storage();

		if ( null === $storage || ! $post instanceof \WP_Post ) {
			return $actions;
		}

		$snap = $storage->status( (int) $post->ID );

		if ( in_array( $snap['status'] ?? '', array( 'local_only', 'failed' ), true ) && str_starts_with( (string) $post->post_mime_type, 'image/' ) ) {
			$url = wp_nonce_url( admin_url( 'admin-post.php?action=s3m_send_to_s3&attachment=' . (int) $post->ID ), 's3m_send_to_s3' );
			$actions['s3m_send'] = '<a href="' . esc_url( $url ) . '">' . esc_html__( 'Отправить в S3', 's3-media' ) . '</a>';
		}

		return $actions;
	}

	/**
	 * Row action handler: register + upload synchronously.
	 */
	public static function handle_send(): void {
		$id = isset( $_GET['attachment'] ) ? absint( $_GET['attachment'] ) : 0;

		if ( ! $id || ! current_user_can( 'edit_post', $id ) || ! current_user_can( 'upload_files' ) ) {
			wp_die( esc_html__( 'Недостаточно прав.', 's3-media' ), '', array( 'response' => 403 ) );
		}

		check_admin_referer( 's3m_send_to_s3' );

		$storage = Plugin::instance()->storage();
		$status  = 's3_unavailable';

		if ( null !== $storage && $storage->is_available() ) {
			$storage->register_attachment( $id, array( 'source' => 'manual' ) );
			$snap   = $storage->offload_attachment( $id, array( 'async' => false, 'force' => true ) );
			$status = (string) ( $snap['status'] ?? 'local_only' );
		}

		wp_safe_redirect( add_query_arg( 's3m_sent', rawurlencode( $status ), wp_get_referer() ?: admin_url( 'upload.php' ) ) );
		exit;
	}

	/**
	 * Bulk action in the media list.
	 *
	 * @param array $actions Actions.
	 * @return array
	 */
	public static function bulk_actions( $actions ): array {
		$actions = is_array( $actions ) ? $actions : array();
		$actions['s3m_send_bulk'] = __( 'Отправить в S3', 's3-media' );

		return $actions;
	}

	/**
	 * @param string $redirect Redirect.
	 * @param string $action   Action.
	 * @param int[]  $post_ids IDs.
	 * @return string
	 */
	public static function handle_bulk( $redirect, $action, $post_ids ): string {
		$redirect = (string) $redirect;

		if ( 's3m_send_bulk' !== $action || ! current_user_can( 'upload_files' ) ) {
			return $redirect;
		}

		$storage = Plugin::instance()->storage();

		if ( null === $storage || ! $storage->is_available() ) {
			return add_query_arg( 's3m_sent', 's3_unavailable', $redirect );
		}

		$done = 0;

		foreach ( (array) $post_ids as $id ) {
			$id = (int) $id;

			if ( ! current_user_can( 'edit_post', $id ) ) {
				continue;
			}

			$snap = $storage->status( $id );

			if ( 'uploaded' === ( $snap['status'] ?? '' ) ) {
				continue;
			}

			$post = get_post( $id );

			if ( ! $post instanceof \WP_Post || ! str_starts_with( (string) $post->post_mime_type, 'image/' ) ) {
				continue;
			}

			$storage->register_attachment( $id, array( 'source' => 'manual' ) );
			$storage->offload_attachment( $id, array( 'async' => true, 'force' => true ) );
			$done++;
		}

		return add_query_arg( 's3m_bulk', $done, $redirect );
	}

	public static function notice(): void {
		if ( ! current_user_can( 'upload_files' ) ) {
			return;
		}

		$sent = isset( $_GET['s3m_sent'] ) ? sanitize_key( wp_unslash( (string) $_GET['s3m_sent'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only result flag.
		$bulk = isset( $_GET['s3m_bulk'] ) ? absint( $_GET['s3m_bulk'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only result flag.

		if ( '' !== $sent ) {
			printf( '<div class="notice notice-%s is-dismissible"><p>%s</p></div>', 'uploaded' === $sent ? 'success' : 'warning', esc_html( sprintf( __( 'S3: статус вложения - %s.', 's3-media' ), $sent ) ) );
		} elseif ( $bulk > 0 ) {
			printf( '<div class="notice notice-success is-dismissible"><p>%s</p></div>', esc_html( sprintf( __( 'Отправлено в очередь S3: %d.', 's3-media' ), $bulk ) ) );
		}
	}
}

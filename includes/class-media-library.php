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
			$label = __( 'в S3', 's3-media' );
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
}

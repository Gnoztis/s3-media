<?php
/**
 * Plugin Name:       S3 Media
 * Description:       Хранит новые медиафайлы WordPress в S3 REG.RU и даёт публичный storage API для других плагинов.
 * Version:           0.34.1
 * Requires at least: 6.4
 * Requires PHP:      8.0
 * Author:            Gnostis
 * License:           GPL-2.0-or-later
 * Text Domain:       s3-media
 * Update URI:        https://github.com/Gnoztis/s3-media
 *
 * @package S3Media
 */

if ( ! defined( 'ABSPATH' ) ) { exit; }

define( 'S3M_VERSION', '0.34.1' );
define( 'S3M_FILE', __FILE__ );
define( 'S3M_DIR', plugin_dir_path( __FILE__ ) );
define( 'S3M_URL', plugin_dir_url( __FILE__ ) );

require_once S3M_DIR . 'includes/class-config.php';
require_once S3M_DIR . 'includes/class-signer.php';
require_once S3M_DIR . 'includes/class-s3-client.php';
require_once S3M_DIR . 'includes/class-queue.php';
require_once S3M_DIR . 'includes/class-backfill.php';
require_once S3M_DIR . 'includes/class-files.php';
require_once S3M_DIR . 'includes/class-avatars.php';
require_once S3M_DIR . 'includes/class-experts.php';
require_once S3M_DIR . 'includes/class-redirects.php';
require_once S3M_DIR . 'includes/class-repair.php';
require_once S3M_DIR . 'includes/class-file-scan.php';
require_once S3M_DIR . 'includes/class-dedupe.php';
require_once S3M_DIR . 'includes/class-storage.php';
require_once S3M_DIR . 'includes/class-urls.php';
require_once S3M_DIR . 'includes/class-admin.php';
require_once S3M_DIR . 'includes/class-media-library.php';
require_once S3M_DIR . 'includes/class-cli.php';
require_once S3M_DIR . 'includes/class-plugin.php';

// Shared GitHub updater, generated from tools/shared/updater - do not edit by hand.
require_once S3M_DIR . 'includes/class-wssm-github-updater.php';

if ( class_exists( 'WSSM_GitHub_Updater' ) ) {
	( new WSSM_GitHub_Updater() )->register_hooks();
}

/**
 * The storage service the other plugins talk to.
 *
 * Available after plugins_loaded. Returns null before that.
 *
 * @return \S3Media\Storage|null
 */
function s3m_storage() {
	return \S3Media\Plugin::instance()->storage();
}

add_action( 'plugins_loaded', array( '\S3Media\Plugin', 'boot' ) );

register_activation_hook( __FILE__, array( '\S3Media\Plugin', 'activate' ) );
register_deactivation_hook( __FILE__, array( '\S3Media\Plugin', 'deactivate' ) );

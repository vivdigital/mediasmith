<?php
/**
 * Plugin Name:       MediaSmith
 * Plugin URI:        https://github.com/vivdigital/mediasmith
 * Description:       AI alt text, captions and meta descriptions, plus safe SEO renaming of messy media filenames with redirects and undo. Powered by Grok.
 * Version:           0.1.0
 * Requires at least: 6.0
 * Requires PHP:      7.4
 * Author:            VIV Digital
 * Author URI:        https://vivdigi.com
 * License:           MIT
 * License URI:       https://opensource.org/licenses/MIT
 * Text Domain:       mediasmith
 * Domain Path:       /languages
 *
 * @package MediaSmith
 */

defined( 'ABSPATH' ) || exit;

define( 'MEDIASMITH_VERSION', '0.1.0' );
define( 'MEDIASMITH_FILE', __FILE__ );
define( 'MEDIASMITH_DIR', plugin_dir_path( __FILE__ ) );
define( 'MEDIASMITH_URL', plugin_dir_url( __FILE__ ) );

require_once MEDIASMITH_DIR . 'includes/class-mediasmith-settings.php';
require_once MEDIASMITH_DIR . 'includes/class-mediasmith-paths.php';
require_once MEDIASMITH_DIR . 'includes/class-mediasmith-usage.php';
require_once MEDIASMITH_DIR . 'includes/class-mediasmith-db.php';
require_once MEDIASMITH_DIR . 'includes/interface-mediasmith-provider.php';
require_once MEDIASMITH_DIR . 'includes/class-mediasmith-provider-xai.php';
require_once MEDIASMITH_DIR . 'includes/class-mediasmith-provider-mock.php';
require_once MEDIASMITH_DIR . 'includes/class-mediasmith-ai.php';
require_once MEDIASMITH_DIR . 'includes/class-mediasmith-filename.php';
require_once MEDIASMITH_DIR . 'includes/class-mediasmith-references.php';
require_once MEDIASMITH_DIR . 'includes/class-mediasmith-renamer.php';
require_once MEDIASMITH_DIR . 'includes/class-mediasmith-metadata.php';
require_once MEDIASMITH_DIR . 'includes/class-mediasmith-redirects.php';
require_once MEDIASMITH_DIR . 'includes/class-mediasmith-queue.php';
require_once MEDIASMITH_DIR . 'includes/class-mediasmith-purge.php';
require_once MEDIASMITH_DIR . 'includes/class-mediasmith-rest.php';
require_once MEDIASMITH_DIR . 'includes/class-mediasmith-admin.php';
require_once MEDIASMITH_DIR . 'includes/class-mediasmith-plugin.php';

register_activation_hook( __FILE__, array( 'MediaSmith_DB', 'install' ) );
register_deactivation_hook( __FILE__, array( 'MediaSmith_Queue', 'unschedule_all' ) );

add_action( 'plugins_loaded', array( 'MediaSmith_Plugin', 'init' ) );

if ( defined( 'WP_CLI' ) && WP_CLI ) {
	require_once MEDIASMITH_DIR . 'includes/class-mediasmith-cli.php';
	WP_CLI::add_command( 'mediasmith', 'MediaSmith_CLI' );
}

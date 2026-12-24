<?php
/**
 * Plugin Name: Jev Comment Triage
 * Description: Uses AI Provider for Jev to judge pending comments, and bbPress topics and replies, for relevance, spam, and abuse, and acts only on confident answers.
 * Requires Plugins: ai-provider-for-jev
 * Requires PHP: 8.3
 * Version: 2.5.0
 * License: GPL-2.0-or-later
 * Text Domain: jev-comment-triage
 * Domain Path: /languages
 *
 * @package JevCommentTriage
 */

namespace Soderlind\Plugin\JevCommentTriage;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

const PLUGIN_FILE = __FILE__;

const META_KEY      = '_jev_triage';
const PENDING_META  = '_jct_pending';
const ATTEMPTS_META = '_jct_attempts';
const BASE_META     = '_jct_base';
const AKISMET_META  = '_jct_akismet';
const EVENT         = 'jct_drain';
const INTERVAL      = 'jct_minute';
const MAX_ATTEMPTS  = 3;
const LOCK_KEY      = 'jct_drain_lock';
const LOCK_TTL      = 600;
const LOCK_MARGIN   = 180;

const SCHEMA_VERSION = 2;

const DEFAULT_THRESHOLDS = [
	'spam'      => 0.90,
	'abusive'   => 0.50,
	'relevance' => 0.80,
	'clean'     => 0.20,
];

const COMMENTS_PER_REQUEST = 20;
const SPAM_CACHE_PREFIX    = 'jct_spam_';
const SPAM_CACHE_MIN       = 0.98;
const SPAM_CACHE_TTL       = 604800;
const CACHE_STATS_OPTION   = 'jct_spam_cache_stats';
const CACHE_COUNTERS       = [ 'lookups', 'hits', 'agreed' ];
const CACHE_SALT_OPTION    = 'jct_spam_cache_salt';

$autoload = __DIR__ . '/vendor/autoload.php';
if ( is_readable( $autoload ) ) {
	require_once $autoload;
}

if ( class_exists( \Soderlind\WordPress\GitHubUpdater::class ) ) {
	\Soderlind\WordPress\GitHubUpdater::init(
		github_url:   'https://github.com/soderlind/jev-comment-triage',
		plugin_file:  PLUGIN_FILE,
		plugin_slug:  'jev-comment-triage',
		name_regex:   '/jev-comment-triage\.zip/',
		branch:       'main',
		check_period: 6,
	);
}

require_once __DIR__ . '/includes/core.php';
require_once __DIR__ . '/includes/policy.php';
require_once __DIR__ . '/includes/class-assessment.php';
require_once __DIR__ . '/includes/spam-cache.php';
require_once __DIR__ . '/includes/processor.php';
require_once __DIR__ . '/includes/scheduler.php';
require_once __DIR__ . '/includes/intake.php';
require_once __DIR__ . '/includes/akismet.php';
require_once __DIR__ . '/includes/admin.php';
require_once __DIR__ . '/includes/bbpress.php';

add_action( 'init', __NAMESPACE__ . '\\load_textdomain' );

add_filter( 'cron_schedules', __NAMESPACE__ . '\\add_schedule' ); // phpcs:ignore WordPress.WP.CronInterval.ChangeDetected -- The callback defines the interval.
add_action( 'init', __NAMESPACE__ . '\\ensure_scheduled' );
register_activation_hook( PLUGIN_FILE, __NAMESPACE__ . '\\ensure_scheduled' );
register_deactivation_hook( PLUGIN_FILE, __NAMESPACE__ . '\\deactivate' );

// Capture the effective WordPress decision after earlier moderation filters.
add_filter( 'pre_comment_approved', __NAMESPACE__ . '\\defer', PHP_INT_MAX, 2 );
add_action( 'comment_post', __NAMESPACE__ . '\\enqueue', 10, 3 );
// Jev judges spam first: skip Akismet's submit-time check for comments Jev holds, and ask Akismet after Jev.
add_filter( 'preprocess_comment', __NAMESPACE__ . '\\defer_akismet', 0 );
add_filter( 'preprocess_comment', __NAMESPACE__ . '\\restore_akismet', 2 );
// Before enqueue(), which may start a drain right away.
add_action( 'comment_post', __NAMESPACE__ . '\\store_akismet_context', 9, 2 );
add_filter( 'akismet_request_args', __NAMESPACE__ . '\\add_akismet_context', PHP_INT_MAX, 2 );
// Triage edited comments again; the filter sees the status about to be saved.
add_filter( 'wp_update_comment_data', __NAMESPACE__ . '\\hold_edited_comment', PHP_INT_MAX, 2 );
add_action( 'edit_comment', __NAMESPACE__ . '\\queue_edited_comment' );
// bbPress may load before or after this plugin.
add_action( 'plugins_loaded', __NAMESPACE__ . '\\register_bbpress' );
// Replace the AI plugin's Comment Moderation experiment (ai/comment-analysis) for comments Jev holds.
add_filter( 'wpai_comment_moderation_comment_types', __NAMESPACE__ . '\\yield_ai_moderation', PHP_INT_MAX, 2 );
add_filter( 'wp_register_ability_args', __NAMESPACE__ . '\\ensure_ai_comment_analysis_category', 10, 2 );
add_action( EVENT, __NAMESPACE__ . '\\drain' );

add_filter( 'manage_edit-comments_columns', __NAMESPACE__ . '\\add_column' );
add_action( 'manage_comments_custom_column', __NAMESPACE__ . '\\render_column', 10, 2 );
add_action( 'admin_init', __NAMESPACE__ . '\\register_privacy_content' );
add_action( 'admin_notices', __NAMESPACE__ . '\\cron_notice' );
add_action( 'admin_head-edit-comments.php', __NAMESPACE__ . '\\comment_preview_styles' );
add_action( 'admin_footer-edit-comments.php', __NAMESPACE__ . '\\comment_preview_script' );
add_action( 'wp_ajax_jct_analyze_comment', __NAMESPACE__ . '\\ajax_comment_analysis' );
add_filter( 'comment_row_actions', __NAMESPACE__ . '\\comment_retry_action', 10, 2 );
add_filter( 'comment_row_actions', __NAMESPACE__ . '\\comment_analysis_action', 10, 2 );
add_filter( 'bulk_actions-edit-comments', __NAMESPACE__ . '\\add_retry_bulk_action' );
add_filter( 'handle_bulk_actions-edit-comments', __NAMESPACE__ . '\\bulk_retry_comments', 10, 3 );
add_action( 'admin_post_jct_retry', __NAMESPACE__ . '\\handle_retry' );
add_action( 'admin_post_jct_analyze_comment', __NAMESPACE__ . '\\handle_comment_analysis' );
add_action( 'admin_notices', __NAMESPACE__ . '\\retry_notice' );
add_filter( 'removable_query_args', __NAMESPACE__ . '\\removable_query_args' );

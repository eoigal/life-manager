<?php
/**
 * Plugin Name:       Life Manager
 * Description:       Private life-management system: items (payments, renewals, maintenance, events, tasks), assets and contacts, exposed to AI agents through the Abilities API / MCP.
 * Version:           0.7.0
 * Requires at least: 6.9
 * Requires PHP:      8.1
 * Author:            Eoin Gallagher
 * License:           GPL-2.0-or-later
 * Text Domain:       life-manager
 *
 * @package LifeManager
 */

namespace LifeManager;

defined( 'ABSPATH' ) || exit;

const VERSION = '0.7.0';
const DIR     = __DIR__;

require_once DIR . '/includes/class-guard.php';
require_once DIR . '/includes/class-recurrence.php';
require_once DIR . '/includes/class-data-model.php';
require_once DIR . '/includes/class-repository.php';
require_once DIR . '/includes/class-abilities.php';
require_once DIR . '/includes/class-acf-fields.php';
require_once DIR . '/includes/class-reminders.php';
require_once DIR . '/includes/class-manual.php';
require_once DIR . '/includes/class-dashboard.php';

/**
 * Capability required to read or change anything in Life Manager.
 * Filter it to let family members (e.g. editors) in later.
 */
function capability(): string {
	return (string) apply_filters( 'life_manager_capability', 'manage_options' );
}

function user_can_manage(): bool {
	return current_user_can( capability() );
}

add_action( 'init', array( Data_Model::class, 'register' ) );
Data_Model::hooks();
add_action( 'wp_abilities_api_categories_init', array( Abilities::class, 'register_category' ) );
add_action( 'wp_abilities_api_init', array( Abilities::class, 'register' ) );
add_action( 'acf/include_fields', array( ACF_Fields::class, 'register' ) );
ACF_Fields::hooks();
add_action( 'save_post_' . Data_Model::ITEM, array( Repository::class, 'on_admin_save' ), 20, 2 );
Reminders::hooks();
Manual::hooks();
Dashboard::hooks();

if ( defined( 'WP_CLI' ) && WP_CLI ) {
	require_once DIR . '/includes/class-cli.php';
	\WP_CLI::add_command( 'life-manager', CLI::class );
}

add_action(
	'admin_notices',
	static function () {
		if ( ! function_exists( 'wp_register_ability' ) && current_user_can( 'activate_plugins' ) ) {
			echo '<div class="notice notice-warning"><p>' .
				esc_html__( 'Life Manager: the Abilities API is not available (WordPress 6.9+ required), so agents cannot reach your data yet.', 'life-manager' ) .
				'</p></div>';
		}
	}
);

register_activation_hook( __FILE__, array( Data_Model::class, 'activate' ) );
register_deactivation_hook( __FILE__, array( Reminders::class, 'unschedule' ) );

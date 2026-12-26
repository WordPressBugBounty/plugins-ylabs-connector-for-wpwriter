<?php
/**
 * After a change made by the chat, the page is taken out of the site's page cache at once.
 *
 * Most cache plugins do this themselves when a post is saved, but not when only a field changes. SiteGround Speed
 * Optimizer puts the page in a queue that a later cron run works off, so visitors kept seeing the old page.
 *
 * @package YLabs_Connector_For_WPWriter
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Remembers which published pages were changed in this request.
 *
 * @param int  $post_id Post id to remember, or 0 to only read.
 * @param bool $forget  True to empty the list.
 * @return int[] The pages changed so far.
 */
function wpm_connector_changed_posts( $post_id = 0, $forget = false ) {
	static $changed = array();
	if ( $forget ) {
		$changed = array();
	} elseif ( $post_id > 0 && ! isset( $changed[ $post_id ] ) ) {
		$post = get_post( $post_id );
		if ( $post && 'attachment' !== $post->post_type && 'publish' === $post->post_status && is_post_type_viewable( $post->post_type ) ) {
			$changed[ $post_id ] = $post_id;
		}
	}
	return array_values( $changed );
}

/**
 * Remembers the address a published page had before the change: a page that is taken offline or gets a new address stays
 * in the cache under the old one.
 *
 * @param int $post_id Post id to remember, or 0 to only read.
 * @return string[] The old addresses by post id.
 */
function wpm_connector_old_addresses( $post_id = 0 ) {
	static $old = array();
	if ( $post_id > 0 && ! isset( $old[ $post_id ] ) ) {
		$post = get_post( $post_id );
		if ( $post && 'attachment' !== $post->post_type && 'publish' === $post->post_status && is_post_type_viewable( $post->post_type ) ) {
			$old[ $post_id ] = (string) get_permalink( $post );
		}
	}
	return $old;
}

/**
 * Starts to listen, only for REST requests: a normal save in wp-admin stays the cache plugin's own work.
 */
function wpm_connector_watch_changes() {
	$post = function ( $post_id ) {
		wpm_connector_changed_posts( (int) $post_id );
	};
	$meta = function ( $meta_id, $post_id, $meta_key ) {
		if ( ! in_array( $meta_key, array( '_edit_lock', '_edit_last' ), true ) ) {
			wpm_connector_changed_posts( (int) $post_id );
		}
	};
	$before = function ( $post_id ) {
		wpm_connector_old_addresses( (int) $post_id );
	};
	add_action( 'pre_post_update', $before );
	add_action( 'before_delete_post', $before );
	add_action( 'save_post', $post );
	add_action( 'set_object_terms', $post );
	add_action( 'added_post_meta', $meta, 10, 3 );
	add_action( 'updated_post_meta', $meta, 10, 3 );
	add_action( 'deleted_post_meta', $meta, 10, 3 );
}
add_action( 'rest_api_init', 'wpm_connector_watch_changes' );

/**
 * Runs one cache plugin's own clearing. The change is saved already: a cache plugin that fails, prints something or even
 * ends the program must not spoil the answer.
 *
 * @param callable $way The call.
 */
function wpm_connector_quietly( $way ) {
	ob_start( '__return_empty_string' );
	try {
		$way();
	} catch ( Throwable $e ) {
		unset( $e );
	}
	ob_end_clean();
}

/**
 * Takes one page out of the page cache. Only cache plugins with a public way to clear a single post are named here; the
 * others clear it themselves on save.
 *
 * @param int    $post_id Post id.
 * @param string $old     The address before the change, or an empty text.
 */
function wpm_connector_clear_page_cache( $post_id, $old = '' ) {
	// A page that is offline now has no address of its own: SiteGround would take "/?p=5" for the front page, and no
	// address for the whole site.
	$link      = 'publish' === get_post_status( $post_id ) ? (string) get_permalink( $post_id ) : '';
	$addresses = array_unique( array_filter( array( $link, $old ) ) );
	// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- the cache plugins' own hooks.
	foreach ( $addresses as $address ) {
		// SiteGround takes an address. For the front page it empties its whole file cache, as it does itself on every save.
		if ( function_exists( 'sg_cachepress_purge_cache' ) ) {
			wpm_connector_quietly(
				function () use ( $address ) {
					sg_cachepress_purge_cache( $address );
				}
			);
		}
		wpm_connector_quietly(
			function () use ( $address ) {
				do_action( 'cache_enabler_clear_page_cache_by_url', $address );
			}
		);
	}
	// phpcs:enable
	foreach ( array( 'rocket_clean_post', 'w3tc_flush_post', 'wpsc_delete_post_cache' ) as $clear ) {
		if ( function_exists( $clear ) ) {
			wpm_connector_quietly(
				function () use ( $clear, $post_id ) {
					$clear( $post_id );
				}
			);
		}
	}
}

/**
 * Clears the changed pages with this answer, so that a check right after it sees the new page. LiteSpeed reads the order
 * from the answer's headers, so it gets it now; the others work when the answer is written, where none of them can stop it.
 *
 * @param mixed $response Response.
 * @param mixed $server   Server.
 * @param mixed $request  Request.
 * @return mixed The response, unchanged.
 */
function wpm_connector_clear_changed_pages( $response, $server, $request ) {
	$old     = wpm_connector_old_addresses();
	$changed = array_unique( array_merge( wpm_connector_changed_posts(), array_keys( $old ) ) );
	wpm_connector_changed_posts( 0, true );
	if ( ! $changed || ! ( $request instanceof WP_REST_Request ) ) {
		return $response;
	}
	// Only our own work: this plugin's routes, or a request signed in with an application password (WordPress 5.7 or newer).
	if ( ! wpm_connector_is_own_route( $request->get_route() ) && ! ( function_exists( 'rest_get_authenticated_app_password' ) && rest_get_authenticated_app_password() ) ) {
		return $response;
	}
	// One request of ours changes one page, rarely a few. More is somebody else's bulk job: that stays with the cache plugin.
	$changed = array_slice( $changed, 0, 20 );
	foreach ( $changed as $post_id ) {
		wpm_connector_quietly(
			function () use ( $post_id ) {
				do_action( 'litespeed_purge_post', $post_id ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- LiteSpeed's own hook.
			}
		);
	}
	add_action(
		'shutdown',
		function () use ( $changed, $old ) {
			foreach ( $changed as $post_id ) {
				wpm_connector_clear_page_cache( $post_id, isset( $old[ $post_id ] ) ? $old[ $post_id ] : '' );
			}
		},
		20 // After WordPress has written the answer (priority 1).
	);
	return $response;
}
add_filter( 'rest_post_dispatch', 'wpm_connector_clear_changed_pages', 99, 3 );

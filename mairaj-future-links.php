<?php
/**
 * Plugin Name:       Mairaj Future Links
 * Description:       Links to posts that are scheduled or not published yet show as plain text, and turn into real links by themselves the moment the target post goes live.
 * Version:           1.0.0
 * Requires at least: 6.2
 * Requires PHP:      7.4
 * Author:            Muhammad Mairaj
 * Author URI:        https://thisismairaj.com/
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       mairaj-future-links
 *
 * @package MairajFutureLinks
 */

defined( 'ABSPATH' ) || exit;

/**
 * Statuses that mean "this post exists but readers cannot open it yet".
 *
 * @return string[]
 */
function mairaj_future_links_statuses() {
	/**
	 * Filters which post statuses count as "not live yet".
	 *
	 * @param string[] $statuses Default: future, draft, pending, private.
	 */
	return (array) apply_filters( 'mairaj_future_links_statuses', array( 'future', 'draft', 'pending', 'private' ) );
}

/**
 * Normalizes a URL to host + path, so two forms of the same address compare equal.
 *
 * @param string $url URL.
 * @return string
 */
function mairaj_future_links_key( $url ) {
	$parts = wp_parse_url( $url );
	$host  = isset( $parts['host'] ) ? preg_replace( '/^www\./i', '', strtolower( $parts['host'] ) ) : '';
	$path  = isset( $parts['path'] ) ? strtolower( rawurldecode( trim( $parts['path'], '/' ) ) ) : '';
	return $host . '/' . $path;
}

/**
 * Finds the not-yet-live post an internal link points to.
 * A post matches only when the link equals the address the post will have once published,
 * so links to categories, tags or other pages that share the slug are never touched.
 *
 * @param string $href Link target as written in the content.
 * @return WP_Post|null
 */
function mairaj_future_links_find_post( $href ) {
	$href = html_entity_decode( $href, ENT_QUOTES );
	$url  = wp_parse_url( $href );
	if ( false === $url ) {
		return null;
	}
	if ( isset( $url['host'] ) ) {
		if ( mairaj_future_links_key( 'http://' . $url['host'] ) !== mairaj_future_links_key( home_url( '/' ) ) ) {
			return null;
		}
	} elseif ( isset( $url['path'] ) && 0 === strpos( $url['path'], '/' ) && 0 !== strpos( $url['path'], '//' ) ) {
		$href = home_url( $url['path'] );
	} else {
		return null; // Relative links like "other-post/", #anchors and other schemes are left alone.
	}
	$statuses = mairaj_future_links_statuses();

	// Links by ID: /?p=123 or /?page_id=123.
	if ( ! empty( $url['query'] ) ) {
		parse_str( $url['query'], $q );
		foreach ( array( 'p', 'page_id' ) as $key ) {
			if ( ! empty( $q[ $key ] ) && ctype_digit( (string) $q[ $key ] ) ) {
				$post = get_post( (int) $q[ $key ] );
				return ( $post && in_array( $post->post_status, $statuses, true ) ) ? $post : null;
			}
		}
	}

	$path = isset( $url['path'] ) ? trim( $url['path'], '/' ) : '';
	if ( '' === $path ) {
		return null;
	}
	$segments = explode( '/', $path );
	$slug     = sanitize_title( rawurldecode( end( $segments ) ) );
	if ( '' === $slug ) {
		return null;
	}
	$types = get_post_types( array( 'public' => true ) );
	unset( $types['attachment'] );
	$candidates = get_posts(
		array(
			'name'        => $slug,
			'post_type'   => array_values( $types ),
			'post_status' => $statuses,
			'numberposts' => 10,
		)
	);
	$want = mairaj_future_links_key( $href );
	foreach ( $candidates as $post ) {
		// The address the post will have once it is published (as core does for the sample permalink).
		$live              = clone $post;
		$live->post_status = 'publish';
		$live->filter      = 'sample';
		if ( mairaj_future_links_key( get_permalink( $live ) ) === $want ) {
			return $post;
		}
	}
	return null;
}

/**
 * Whether a link to this URL should be shown as plain text for now. Cached for the current request.
 *
 * @param string $href Link target.
 * @return bool
 */
function mairaj_future_links_is_unreleased( $href ) {
	static $cache = array();
	if ( ! isset( $cache[ $href ] ) ) {
		$cache[ $href ] = null !== mairaj_future_links_find_post( $href );
	}
	return $cache[ $href ];
}

/**
 * Replaces links to unreleased posts with their text.
 *
 * @param string $content Post content.
 * @return string
 */
function mairaj_future_links_filter_content( $content ) {
	if ( ! is_string( $content ) || false === stripos( $content, '<a' ) ) {
		return $content;
	}
	/**
	 * Filters whether to leave links untouched for this request (for example for editors).
	 *
	 * @param bool $skip Default false.
	 */
	if ( apply_filters( 'mairaj_future_links_skip', false ) ) {
		return $content;
	}
	return preg_replace_callback(
		'#<a\s[^>]*?href\s*=\s*(["\'])(.*?)\1[^>]*>(.*?)</a>#is',
		function ( $m ) {
			if ( ! mairaj_future_links_is_unreleased( $m[2] ) ) {
				return $m[0];
			}
			/**
			 * Filters the HTML that replaces a link to an unreleased post.
			 *
			 * @param string $html The link text, as it was inside the link.
			 * @param string $href The original link target.
			 */
			// $m[3] is the link's inner HTML from the post content, already filtered by WordPress; it is passed through unchanged.
			return apply_filters( 'mairaj_future_links_replacement', '<span class="mairaj-future-link">' . $m[3] . '</span>', $m[2] );
		},
		$content
	);
}
add_filter( 'the_content', 'mairaj_future_links_filter_content', 20 );

/**
 * When a post goes live, clear the object cache of posts that link to it, and tell page-cache plugins.
 *
 * @param string  $new_status New status.
 * @param string  $old_status Old status.
 * @param WP_Post $post       The post.
 */
function mairaj_future_links_on_publish( $new_status, $old_status, $post ) {
	if ( 'publish' !== $new_status || 'publish' === $old_status || '' === $post->post_name ) {
		return;
	}
	// Published posts whose text contains the new post's slug (WordPress search covers title, excerpt and content).
	$linking = get_posts(
		array(
			's'           => $post->post_name,
			'post_type'   => 'any',
			'post_status' => 'publish',
			'numberposts' => 200,
			'fields'      => 'ids',
		)
	);
	foreach ( array_diff( $linking, array( $post->ID ) ) as $id ) {
		clean_post_cache( (int) $id );
		/**
		 * Fires for each published post that links to a post that just went live.
		 * Page-cache plugins can purge that page here.
		 *
		 * @param int     $id   The linking post.
		 * @param WP_Post $post The post that went live.
		 */
		do_action( 'mairaj_future_links_linking_post', (int) $id, $post );
	}
}
add_action( 'transition_post_status', 'mairaj_future_links_on_publish', 10, 3 );

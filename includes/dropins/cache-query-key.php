<?php
/**
 * Shared cache key for variations of a page by query parameter.
 *
 * @package PoweredCache
 */

namespace PoweredCache\Utils;

defined( 'ABSPATH' ) || exit;

/**
 * Return the filename suffix for configured query parameters.
 *
 * @param array $query Request query parameters.
 * @param array $vary_keys Query parameter names that vary the cache.
 * @return string
 */
function cache_query_key( array $query, array $vary_keys ) {
	sort( $vary_keys );
	$variant = '';
	foreach ( $vary_keys as $key ) {
		if ( isset( $query[ $key ] ) ) {
			$variant .= '_' . $key;
			$variant .= is_array( $query[ $key ] ) ? implode( '|', $query[ $key ] ) : $query[ $key ];
		}
	}
	return '' === $variant ? '' : '_' . sha1( 'query_' . $variant );
}

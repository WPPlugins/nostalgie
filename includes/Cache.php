<?php
namespace Nostalgie;

/**
 * Thin object-cache wrapper for REST responses.
 *
 * No-op when no persistent object cache is installed (wp_cache_* defaults to
 * per-request memory). With LSCache / Redis / Memcached the cache becomes
 * persistent and survives across requests. Invalidation uses a versioned key
 * prefix so we don't depend on backend support for flush_group.
 */
class Cache {

	private const GROUP       = 'nostalgie_rest';
	private const VERSION_KEY = '__version';
	private const TTL         = 300;

	public static function remember( string $prefix, array $key_parts, callable $producer ) {
		$key    = self::key( $prefix, $key_parts );
		$cached = wp_cache_get( $key, self::GROUP );
		if ( $cached !== false ) {
			return $cached;
		}
		$value = $producer();
		wp_cache_set( $key, $value, self::GROUP, self::TTL );
		return $value;
	}

	public static function flush(): void {
		$v = (int) wp_cache_get( self::VERSION_KEY, self::GROUP );
		wp_cache_set( self::VERSION_KEY, $v + 1, self::GROUP, 0 );
	}

	private static function key( string $prefix, array $parts ): string {
		$version = (int) wp_cache_get( self::VERSION_KEY, self::GROUP );
		return $version . ':' . $prefix . ':' . md5( serialize( $parts ) );
	}
}

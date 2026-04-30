<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class WCPR_Logger {

	private const SOURCE = 'woo-conditional-preorders';

	public static function info( string $message ): void {
		self::log( $message, 'info' );
	}

	public static function error( string $message ): void {
		self::log( $message, 'error' );
	}

	public static function warning( string $message ): void {
		self::log( $message, 'warning' );
	}

	public static function debug( string $message ): void {
		if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
			self::log( $message, 'debug' );
		}
	}

	private static function log( string $message, string $level ): void {
		wc_get_logger()->log( $level, $message, [ 'source' => self::SOURCE ] );
	}
}

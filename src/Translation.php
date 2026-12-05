<?php
/**
 * Translation hook.
 *
 * The library's user-facing strings (settings labels, descriptions and
 * error messages) are written in English and passed through this hook, so a
 * host application can translate them with its own i18n system.
 *
 * @package Callismart\Cache
 * @since   1.0.0
 */

declare( strict_types = 1 );

namespace Callismart\Cache;

/**
 * Holds the optional translator callback.
 */
final class Translation {
	/**
	 * Translator callback: fn( string $text ) : string.
	 *
	 * @var (callable(string): string)|null
	 */
	private static $translator = null;

	/**
	 * Set or clear the translator.
	 *
	 * @param (callable(string): string)|null $translator Receives the English text and returns the translation.
	 * @return void
	 */
	public static function set_translator( ?callable $translator ) : void {
		self::$translator = $translator;
	}

	/**
	 * Translate a string; returns it unchanged when no translator is set.
	 *
	 * Pass literal strings only and use sprintf() placeholders for values, so
	 * a host can extract the strings and translate them.
	 *
	 * @param string $text English text.
	 * @return string
	 */
	public static function __( string $text ) : string {
		if ( null === self::$translator ) {
			return $text;
		}

		return (string) ( self::$translator )( $text );
	}
}

<?php
declare( strict_types = 1 );

namespace Callismart\Cache\Tests\Unit;

use Callismart\Cache\Adapters\SQLiteCacheAdapter;
use Callismart\Cache\Translation;
use PHPUnit\Framework\TestCase;

final class TranslationTest extends TestCase {

	protected function tearDown() : void {
		Translation::set_translator( null );
	}

	public function test_strings_are_english_without_a_translator() : void {
		$this->assertSame( 'Cache Directory', Translation::__( 'Cache Directory' ) );
	}

	public function test_settings_labels_go_through_the_translator() : void {
		Translation::set_translator( static fn ( string $text ) : string => 'T:' . $text );

		$schema = ( new SQLiteCacheAdapter( sys_get_temp_dir() ) )->get_settings_schema();

		$this->assertSame( 'T:Cache Directory', $schema['cache_dir']['label'] );
	}
}

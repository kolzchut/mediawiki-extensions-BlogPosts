<?php

namespace MediaWiki\Extension\BlogPosts\Tests\Unit;

use MediaWikiUnitTestCase;

/**
 * What extension.json registers.
 *
 * @coversNothing
 */
class ExtensionRegistrationTest extends MediaWikiUnitTestCase {

	/**
	 * The get-posts API module fetched from the blog on every anonymous call,
	 * with no cache and no bound on `page`, and nothing called it. Only the
	 * parser tag fetches now, behind the parser cache. An API module that is
	 * brought back needs a cache of its own and a bounded `page` first.
	 */
	public function testRegistersNoApiModule() {
		$manifest = json_decode(
			file_get_contents( __DIR__ . '/../../../extension.json' ),
			true
		);
		$this->assertIsArray( $manifest );
		$this->assertArrayNotHasKey( 'APIModules', $manifest );
	}
}

<?php

namespace MediaWiki\Extension\BlogPosts\Tests\Unit;

use MediaWiki\Extension\BlogPosts\BlogPosts;
use MediaWiki\Extension\BlogPosts\Hooks;
use MediaWikiUnitTestCase;

/**
 * The plain-text fields the widget's templates are given for a post: which
 * URLs survive, and what a post with missing or malformed fields becomes.
 * BlogPostRenderTest (integration) renders them through the templates.
 *
 * @covers \MediaWiki\Extension\BlogPosts\BlogPosts::formatPost
 * @covers \MediaWiki\Extension\BlogPosts\BlogPosts::sanitizeUrl
 * @covers \MediaWiki\Extension\BlogPosts\Hooks::getTemplatePosts
 */
class BlogPostFormatTest extends MediaWikiUnitTestCase {

	public function testTemplatePostsMarkMissingLinkAndImage() {
		$this->assertSame( [], Hooks::getTemplatePosts( false ) );
		$this->assertSame(
			[ [
				'image' => '', 'title' => 'T', 'url' => 'https://blog.example.org/',
				'hasUrl' => true, 'hasImage' => false,
			] ],
			Hooks::getTemplatePosts( [ [ 'image' => '', 'title' => 'T', 'url' => 'https://blog.example.org/' ] ] )
		);
	}

	public function testFormatPostToleratesMissingFields() {
		$this->assertSame(
			[ 'image' => '', 'title' => '', 'url' => '' ],
			BlogPosts::formatPost( [ 'id' => 1 ] )
		);
		$this->assertSame(
			[ 'image' => '', 'title' => '', 'url' => '' ],
			BlogPosts::formatPost( [ 'title' => [ 'rendered' => [ 'x' ] ], 'link' => [ 'x' ] ] )
		);
	}

	public static function provideUrls(): array {
		return [
			'https' => [ 'https://blog.example.org/a/', 'https://blog.example.org/a/' ],
			'http' => [ 'http://blog.example.org/a/', 'http://blog.example.org/a/' ],
			'upper-case scheme' => [ 'HTTPS://blog.example.org/', 'HTTPS://blog.example.org/' ],
			'entities decoded' => [ 'https://blog.example.org/?a=1&amp;b=2', 'https://blog.example.org/?a=1&b=2' ],
			'percent-encoded Hebrew slug' => [
				'https://blog.example.org/%d7%96%d7%9b/', 'https://blog.example.org/%d7%96%d7%9b/',
			],
			'surrounding whitespace trimmed' => [ " https://blog.example.org/ \n", 'https://blog.example.org/' ],
			'javascript' => [ 'javascript:alert(1)', '' ],
			'javascript, entity-encoded' => [ '&#106;avascript:alert(1)', '' ],
			'javascript, tab in scheme' => [ "java\tscript:alert(1)", '' ],
			'data' => [ 'data:text/html,<script>alert(1)</script>', '' ],
			'vbscript' => [ 'vbscript:msgbox(1)', '' ],
			'protocol-relative' => [ '//evil.example/', '' ],
			'relative path' => [ '/a/b', '' ],
			'no host' => [ 'https:///a', '' ],
			'scheme only' => [ 'https://', '' ],
			'control character' => [ "https://blog.example.org/\x01", '' ],
			'empty' => [ '', '' ],
			'null' => [ null, '' ],
			'array' => [ [ 'https://blog.example.org/' ], '' ],
		];
	}

	/**
	 * @dataProvider provideUrls
	 * @param mixed $url
	 * @param string $expected
	 */
	public function testSanitizeUrl( $url, string $expected ) {
		$this->assertSame( $expected, BlogPosts::sanitizeUrl( $url ) );
	}
}

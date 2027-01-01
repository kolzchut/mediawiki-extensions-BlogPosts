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
				'hasUrl' => true, 'hasImage' => false, 'hasImageSize' => false,
			] ],
			Hooks::getTemplatePosts( [ [ 'image' => '', 'title' => 'T', 'url' => 'https://blog.example.org/' ] ] )
		);
	}

	public function testFormatPostToleratesMissingFields() {
		$this->assertSame(
			[ 'image' => '', 'imageWidth' => null, 'imageHeight' => null, 'title' => '', 'url' => '' ],
			BlogPosts::formatPost( [ 'id' => 1 ] )
		);
		$this->assertSame(
			[ 'image' => '', 'imageWidth' => null, 'imageHeight' => null, 'title' => '', 'url' => '' ],
			BlogPosts::formatPost( [ 'title' => [ 'rendered' => [ 'x' ] ], 'link' => [ 'x' ] ] )
		);
	}

	public static function provideFeaturedMedia(): array {
		$original = 'https://blog.example.org/a.jpg';
		$size = static fn ( $width, $height, string $name = 's' ) => [
			'source_url' => "https://blog.example.org/$name.jpg", 'width' => $width, 'height' => $height,
		];
		return [
			'the size of the chosen file, not of the original' => [
				[ 'source_url' => $original, 'media_details' => [
					'width' => 2560, 'height' => 1440,
					'sizes' => [
						'medium' => $size( 300, 169, 'medium' ),
						'medium_large' => $size( 768, 432, 'medium_large' ),
						'large' => $size( 1024, 576, 'large' ),
					],
				] ],
				[ 'https://blog.example.org/medium_large.jpg', 768, 432 ],
			],
			'all sizes too low: the highest one' => [
				[ 'source_url' => $original, 'media_details' => [ 'sizes' => [
					'thumbnail' => $size( 150, 150, 'thumbnail' ),
					'medium' => $size( 300, 169, 'medium' ),
				] ] ],
				[ 'https://blog.example.org/medium.jpg', 300, 169 ],
			],
			'no sizes: the original' => [
				[ 'source_url' => $original, 'media_details' => [ 'width' => 640, 'height' => 480 ] ],
				[ $original, 640, 480 ],
			],
			'numbers sent as strings' => [
				[ 'source_url' => $original, 'media_details' => [ 'width' => '640', 'height' => '480' ] ],
				[ $original, 640, 480 ],
			],
			'no size known' => [ [ 'source_url' => $original ], [ $original, null, null ] ],
			'only one side known' => [
				[ 'source_url' => $original, 'media_details' => [ 'width' => 640 ] ],
				[ $original, null, null ],
			],
			'zero' => [
				[ 'source_url' => $original, 'media_details' => [ 'width' => 0, 'height' => 0 ] ],
				[ $original, null, null ],
			],
			'not a number' => [
				[ 'source_url' => $original, 'media_details' => [ 'width' => '1" onload="x', 'height' => [ 1 ] ] ],
				[ $original, null, null ],
			],
		];
	}

	/**
	 * @dataProvider provideFeaturedMedia
	 */
	public function testImageComesWithItsOwnSize( array $media, array $expected ) {
		$post = BlogPosts::formatPost( [ '_embedded' => [ 'wp:featuredmedia' => [ $media ] ] ] );
		$this->assertSame( $expected, [ $post['image'], $post['imageWidth'], $post['imageHeight'] ] );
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

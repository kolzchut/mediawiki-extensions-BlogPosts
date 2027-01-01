<?php

namespace MediaWiki\Extension\BlogPosts;

use MediaWiki\Config\Config;
use MediaWiki\Http\HttpRequestFactory;
use MediaWiki\Logger\LoggerFactory;
use Psr\Log\LoggerInterface;

class BlogPosts {

	/**
	 * Seconds the whole fetch may take, connection included. The fetch runs
	 * while the page that holds <blogposts> is being parsed, so the parse waits
	 * for it; without this it inherits $wgHTTPTimeout (25 s by default) and a
	 * slow blog holds a main-page parse for that long.
	 *
	 * The REST call is not edge-cached (cf-cache-status: DYNAMIC), so every
	 * fetch reaches WordPress. On 2026-12-21 the public endpoint with
	 * per_page=4&_embed=wp:featuredmedia answered in about 0.5 s with
	 * WordPress warm; a cold WordPress is slower, and that is the one case
	 * this limit can cut off. It rarely matters: a successful parse is kept
	 * for the parser-cache lifetime, so the fetch only happens on a re-parse,
	 * and a fetch that fails or times out is cached for
	 * Hooks::FAILED_FETCH_CACHE_EXPIRY (300 s) only, so the next re-parse
	 * after that retries and the widget recovers on its own.
	 */
	public const FETCH_TIMEOUT = 3;

	/**
	 * Seconds to wait for the connection itself, out of FETCH_TIMEOUT.
	 * On Kol-Zchut's staging and prod, blogURL is the blog's public hostname
	 * (the internal route was withdrawn in kolzchut/kz-infrastructure#1942),
	 * so the connection is to the Cloudflare edge: on 2026-12-21 TCP connect
	 * took 5-7 ms and the TLS handshake was done by 25 ms. A connection that is
	 * still not up after 2 s means the edge or the network is failing, and
	 * waiting longer helps nothing.
	 */
	public const CONNECT_TIMEOUT = 2;

	private LoggerInterface $logger;

	public function __construct(
		private readonly Config $config,
		private readonly HttpRequestFactory $httpRequestFactory,
	) {
		$this->logger = LoggerFactory::getInstance( 'BlogPosts' );
	}

	/**
	 * Get posts from a remote WordPress API
	 *
	 * Returns an array (possibly empty, when the blog genuinely has no posts)
	 * on success, and false when the posts could not be fetched or understood.
	 * Callers must keep the two apart: an empty widget caused by a failed fetch
	 * must not look like a blog with nothing in it.
	 *
	 * @param int $page
	 * @param int $limit
	 * @return array|false
	 */
	public function getPosts( int $page, int $limit ): array|false {
		$blogPostsConfig = $this->config->get( 'BlogPostsConfig' );

		if ( !$blogPostsConfig['blogURL'] ) {
			$this->logger->error( 'BlogPosts: blogURL is not configured' );
			return false;
		}

		$data = [
			'page' => $page ?: 1,
			'per_page' => $limit ?: $blogPostsConfig['postsPerPage']
		];

		$url = $blogPostsConfig['blogURL'] . '&_embed=wp:featuredmedia&' . http_build_query( $data );

		$request = $this->httpRequestFactory->create( $url, [
			'timeout' => self::FETCH_TIMEOUT,
			'connectTimeout' => self::CONNECT_TIMEOUT,
		], __METHOD__ );
		// Extra headers for the fetch, e.g. a Host / X-Forwarded-Proto pair
		// when blogURL addresses the blog's web server directly rather than
		// through its public hostname. See README.md.
		foreach ( self::getRequestHeaders( $blogPostsConfig ) as $name => $value ) {
			$request->setHeader( $name, $value );
		}
		$status = $request->execute();
		$httpStatus = $request->getStatus();

		if ( !$status->isOK() ) {
			$this->logger->error(
				'BlogPosts: HTTP request failed for URL {url} (HTTP status {status})',
				[ 'url' => $url, 'status' => $httpStatus ]
			);
			return false;
		}

		$result = json_decode( (string)$request->getContent(), true );

		if ( !is_array( $result ) ) {
			// Typically an HTML page served with a 2xx/3xx status: an edge
			// challenge, a login wall, or a redirect that was not followed.
			$this->logger->error(
				'BlogPosts: Failed to decode JSON response from {url} (HTTP status {status}, ' .
					'content type {contentType})',
				[
					'url' => $url,
					'status' => $httpStatus,
					'contentType' => $request->getResponseHeader( 'content-type' ) ?? 'none',
				]
			);
			return false;
		}

		if ( array_key_exists( 'code', $result ) ) {
			$this->logger->error(
				'BlogPosts: API returned error from {url}: {code}',
				[
					'url' => $url,
					'code' => $result['code'],
				]
			);
			return false;
		}

		return array_values( array_map(
			[ self::class, 'formatPost' ],
			array_filter( $result, 'is_array' )
		) );
	}

	/**
	 * One post from the WordPress REST response, as the template's plain-text
	 * fields: the title as text, the link and image as http(s) URLs or '', and
	 * the image's own size in pixels, or null when WordPress does not give it.
	 *
	 * The values are not HTML. WordPress sends the title as HTML (entities
	 * such as &#8211; included), so any tags are dropped and the entities
	 * decoded here, and the template escapes every value on output.
	 *
	 * @param array $post
	 * @return array{image:string,imageWidth:?int,imageHeight:?int,title:string,url:string}
	 */
	public static function formatPost( array $post ): array {
		// Get the featured image with progressive fallback to larger sizes
		$img = self::getBestImageSize( $post, 200 );
		$title = self::arrayGet( $post, 'title.rendered', '' );

		$width = self::pixels( $img['width'] ?? null );
		$height = self::pixels( $img['height'] ?? null );
		$hasSize = $width !== null && $height !== null;

		return [
			'image' => self::sanitizeUrl( $img['source_url'] ?? null ),
			'imageWidth' => $hasSize ? $width : null,
			'imageHeight' => $hasSize ? $height : null,
			'title' => is_string( $title ) ? self::htmlToText( $title ) : '',
			'url' => self::sanitizeUrl( $post['link'] ?? null ),
		];
	}

	/**
	 * A width or height as a positive whole number, or null for anything else.
	 *
	 * @param mixed $value
	 * @return int|null
	 */
	private static function pixels( $value ): ?int {
		$pixels = filter_var( $value, FILTER_VALIDATE_INT, [ 'options' => [ 'min_range' => 1 ] ] );
		return $pixels === false ? null : $pixels;
	}

	/**
	 * Plain text of an HTML fragment: tags dropped, then entities decoded.
	 *
	 * @param string $html
	 * @return string
	 */
	private static function htmlToText( string $html ): string {
		return trim( html_entity_decode( strip_tags( $html ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
	}

	/**
	 * The URL with its entities decoded when it is an absolute http:// or
	 * https:// URL with a host, and '' for anything else, so that no other
	 * scheme reaches an href or src attribute.
	 *
	 * @param mixed $url
	 * @return string
	 */
	public static function sanitizeUrl( $url ): string {
		if ( !is_string( $url ) ) {
			return '';
		}
		$url = trim( html_entity_decode( $url, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
		if ( !preg_match( '#^https?://[^/?\#\s]#i', $url ) || preg_match( '/[\x00-\x1f\x7f]/', $url ) ) {
			return '';
		}
		$host = parse_url( $url, PHP_URL_HOST );
		return is_string( $host ) && $host !== '' ? $url : '';
	}

	/**
	 * The extra request headers configured for the fetch, as name => value.
	 * Anything that is not a string-keyed scalar is ignored rather than sent.
	 *
	 * @param array $blogPostsConfig
	 * @return array<string,string>
	 */
	public static function getRequestHeaders( array $blogPostsConfig ): array {
		$headers = [];
		$configured = $blogPostsConfig['requestHeaders'] ?? [];
		if ( !is_array( $configured ) ) {
			return $headers;
		}
		foreach ( $configured as $name => $value ) {
			if ( is_string( $name ) && $name !== '' && is_scalar( $value ) && (string)$value !== '' ) {
				$headers[$name] = (string)$value;
			}
		}
		return $headers;
	}

	/**
	 * Get the best image size based on minimum height requirement
	 *
	 * @param array $post The post data
	 * @param int $minHeight Minimum height requirement (default 200px)
	 * @return array|null The image's source_url, width and height as WordPress
	 *  gives them (any may be missing), or null if no suitable image found
	 */
	private static function getBestImageSize( array $post, int $minHeight = 200 ): ?array {
		$featuredMedia = self::arrayGet( $post, '_embedded.wp:featuredmedia.0' );
		if ( !$featuredMedia ) {
			return null;
		}

		// The original image, as potential fallback
		$original = [
			'source_url' => $featuredMedia['source_url'] ?? null,
			'width' => self::arrayGet( $featuredMedia, 'media_details.width' ),
			'height' => self::arrayGet( $featuredMedia, 'media_details.height' ),
		];

		// Check if featured media exists
		$sizes = self::arrayGet( $post, '_embedded.wp:featuredmedia.0.media_details.sizes' );
		if ( !is_array( $sizes ) ) {
			return $original;
		}

		// Define the size preference order for WordPress standard sizes
		$sizePreference = [
			// Usually 150x150
			'thumbnail',
			// Usually ~300px wide
			'medium',
			// Usually ~768px wide
			'medium_large',
			// Usually ~1024px wide
			'large',
			// Original size
			'full'
		];

		// First try: find the smallest size that meets the minimum height
		foreach ( $sizePreference as $sizeName ) {
			if ( isset( $sizes[$sizeName] ) &&
				isset( $sizes[$sizeName]['height'] ) &&
				$sizes[$sizeName]['height'] >= $minHeight &&
				isset( $sizes[$sizeName]['source_url'] ) ) {
				return $sizes[$sizeName];
			}
		}

		// Second try: if no size meets the minimum, get the largest available
		$largestSize = null;
		$largestHeight = 0;

		foreach ( $sizes as $size ) {
			if ( isset( $size['height'] ) &&
				isset( $size['source_url'] ) &&
				$size['height'] > $largestHeight ) {
				$largestHeight = $size['height'];
				$largestSize = $size;
			}
		}

		// Fall back to the original image URL if no suitable size found
		return $largestSize ?: $original;
	}

	/**
	 * @param array $array
	 * @param string|int|null $key
	 * @param mixed $default Default value to return if path not found
	 * @return mixed
	 */
	private static function arrayGet( $array, $key, $default = null ) {
		if ( $key === null || $key === '' ) {
			return $array;
		}

		$current = $array;

		foreach ( explode( '.', $key ) as $segment ) {
			if ( !is_array( $current ) || !array_key_exists( $segment, $current ) ) {
				return $default;
			}
			$current = $current[$segment];
		}

		return $current;
	}

}

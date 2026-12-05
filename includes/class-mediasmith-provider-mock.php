<?php
/**
 * Offline mock provider for tests and demos. Enable with
 * define( 'MEDIASMITH_PROVIDER', 'mock' ).
 *
 * @package MediaSmith
 */

defined( 'ABSPATH' ) || exit;

/**
 * Deterministic provider that never calls the network.
 */
class MediaSmith_Provider_Mock implements MediaSmith_Provider {

	/**
	 * Number of calls made (for tests).
	 *
	 * @var int
	 */
	public static $calls = 0;

	/**
	 * {@inheritDoc}
	 *
	 * @param string $file    File.
	 * @param array  $context Context.
	 */
	public function describe_image( $file, array $context ) {
		++self::$calls;
		$color = self::dominant_color( $file );
		$topic = ! empty( $context['parent_title'] ) ? strtolower( $context['parent_title'] ) : 'sample product';
		$topic = trim( preg_replace( '/[^a-z0-9 ]+/', ' ', $topic ) );
		return array(
			'alt'         => ucfirst( $color ) . ' ' . $topic . ' shown on a plain studio background',
			'title'       => ucwords( $color . ' ' . $topic ),
			'caption'     => ucfirst( $color ) . ' ' . $topic . '.',
			'description' => 'A ' . $color . ' ' . $topic . ' photographed on a plain studio background.',
			'filename'    => $color . ' ' . $topic . ' studio photo',
		);
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param string $title   Title.
	 * @param string $text    Text.
	 * @param array  $context Context.
	 */
	public function meta_description( $title, $text, array $context ) {
		++self::$calls;
		$site = ! empty( $context['site_name'] ) ? $context['site_name'] : 'our team';
		return sprintf( '%s from %s: clear answers, friendly service and practical details to help you choose with confidence. Learn more and get in touch today.', $title, $site );
	}

	/**
	 * Rough dominant color name using GD when available.
	 *
	 * @param string $file File.
	 * @return string
	 */
	private static function dominant_color( $file ) {
		if ( ! function_exists( 'imagecreatefromstring' ) || ! is_readable( $file ) ) {
			return 'neutral';
		}
		$img = @imagecreatefromstring( (string) file_get_contents( $file ) ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		if ( ! $img ) {
			return 'neutral';
		}
		$px = imagecreatetruecolor( 1, 1 );
		imagecopyresampled( $px, $img, 0, 0, 0, 0, 1, 1, imagesx( $img ), imagesy( $img ) );
		$rgb = imagecolorat( $px, 0, 0 );
		$r   = ( $rgb >> 16 ) & 0xFF;
		$g   = ( $rgb >> 8 ) & 0xFF;
		$b   = $rgb & 0xFF;
		$max = max( $r, $g, $b );
		if ( $max - min( $r, $g, $b ) < 30 ) {
			return $max > 180 ? 'white' : ( $max < 70 ? 'black' : 'gray' );
		}
		if ( $max === $r ) {
			return $g > 150 ? 'yellow' : 'red';
		}
		return $max === $g ? 'green' : 'blue';
	}
}

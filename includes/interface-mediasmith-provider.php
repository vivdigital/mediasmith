<?php
/**
 * AI provider contract.
 *
 * @package MediaSmith
 */

defined( 'ABSPATH' ) || exit;

/**
 * A provider turns an image (or page text) into metadata.
 */
interface MediaSmith_Provider {

	/**
	 * Describe an image.
	 *
	 * @param string $file    Absolute path to a JPEG, PNG or WebP file.
	 * @param array  $context Context: site_name, site_context, parent_title, filename.
	 * @return array|WP_Error Keys: alt, title, caption, description, filename.
	 */
	public function describe_image( $file, array $context );

	/**
	 * Write a meta description for a page.
	 *
	 * @param string $title   Page title.
	 * @param string $text    Plain-text page content.
	 * @param array  $context Context: site_name, site_context.
	 * @return string|WP_Error
	 */
	public function meta_description( $title, $text, array $context );
}

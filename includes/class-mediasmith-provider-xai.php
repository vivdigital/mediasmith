<?php
/**
 * Grok provider for the xAI API (OpenAI-compatible chat completions).
 *
 * @package MediaSmith
 */

defined( 'ABSPATH' ) || exit;

/**
 * Grok vision provider.
 */
class MediaSmith_Provider_XAI implements MediaSmith_Provider {

	const ENDPOINT = 'https://api.x.ai/v1/chat/completions';

	/**
	 * Bump when prompts change, so cached suggestions are refreshed.
	 */
	const PROMPT_VERSION = '2';

	/**
	 * API key.
	 *
	 * @var string
	 */
	private $key;

	/**
	 * Model name.
	 *
	 * @var string
	 */
	private $model;

	/**
	 * Image detail level: low or high.
	 *
	 * @var string
	 */
	private $detail;

	/**
	 * Reasoning effort, or '' to let the API decide.
	 *
	 * @var string
	 */
	private $reasoning;

	/**
	 * Constructor.
	 *
	 * @param string $key   API key.
	 * @param string $model Model.
	 * @param array  $opts  detail (low|high), reasoning (auto|none|low|medium|high).
	 */
	public function __construct( $key, $model, array $opts = array() ) {
		$this->key       = (string) $key;
		$this->model     = (string) $model;
		$this->detail    = isset( $opts['detail'] ) && 'high' === $opts['detail'] ? 'high' : 'low';
		$this->reasoning = self::reasoning_for( $this->model, isset( $opts['reasoning'] ) ? (string) $opts['reasoning'] : 'auto' );
	}

	/**
	 * Models offered in the settings (all accept image input; prices from docs.x.ai).
	 *
	 * @return array model => label
	 */
	public static function models() {
		return (array) apply_filters(
			'mediasmith_models',
			array(
				'grok-4.3' => __( 'grok-4.3 (default, about $0.001 per image)', 'mediasmith' ),
				'grok-4.7' => __( 'grok-4.7 (most capable, about $0.004 per image)', 'mediasmith' ),
			)
		);
	}

	/**
	 * Reasoning effort to send. "auto" picks the lowest the model supports:
	 * grok-4.3 accepts none; grok-4.7 starts at low.
	 *
	 * @param string $model  Model.
	 * @param string $choice Setting.
	 * @return string Empty to omit the parameter.
	 */
	public static function reasoning_for( $model, $choice ) {
		if ( in_array( $choice, array( 'none', 'low', 'medium', 'high' ), true ) ) {
			if ( 'none' === $choice && 0 === strpos( $model, 'grok-4.7' ) ) {
				return 'low';
			}
			return $choice;
		}
		if ( 0 === strpos( $model, 'grok-4.3' ) ) {
			return 'none';
		}
		if ( 0 === strpos( $model, 'grok-4.7' ) || 0 === strpos( $model, 'grok-4.6' ) || 0 === strpos( $model, 'grok-4.5' ) ) {
			return 'low';
		}
		return '';
	}

	/**
	 * JSON schema for image metadata (structured output).
	 *
	 * @return array
	 */
	public static function image_schema() {
		$props = array();
		foreach ( array( 'alt', 'title', 'caption', 'description', 'filename' ) as $key ) {
			$props[ $key ] = array( 'type' => 'string' );
		}
		return array(
			'type'                 => 'object',
			'properties'           => $props,
			'required'             => array_keys( $props ),
			'additionalProperties' => false,
		);
	}

	/**
	 * Shared system prompt. People are never identified.
	 *
	 * @return string
	 */
	public static function system_prompt() {
		return 'You write accessible, SEO-friendly image metadata for a business website. '
			. 'Describe only visible objects, products, places, materials, colors and scenes. '
			. 'Never identify, name or guess the identity of any person, and never mention names, ages, ethnicity, health conditions or other personal details. '
			. 'If people appear, refer to them generically (for example "a person", "a team", "a customer"). '
			. 'Never start alt text with "image of", "picture of" or "photo of". '
			. 'Do not invent brand names, locations or text you cannot read in the image.';
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param string $file    File path.
	 * @param array  $context Context.
	 */
	public function describe_image( $file, array $context ) {
		$type = wp_check_filetype( $file );
		$mime = isset( $type['type'] ) ? $type['type'] : '';
		if ( ! in_array( $mime, array( 'image/jpeg', 'image/png', 'image/webp' ), true ) ) {
			return new WP_Error( 'mediasmith_unsupported', __( 'Only JPEG, PNG and WebP images can be described.', 'mediasmith' ) );
		}
		if ( ! is_readable( $file ) || filesize( $file ) > 20 * MB_IN_BYTES ) {
			return new WP_Error( 'mediasmith_unreadable', __( 'Image file is missing or too large.', 'mediasmith' ) );
		}
		$data = file_get_contents( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		if ( false === $data ) {
			return new WP_Error( 'mediasmith_unreadable', __( 'Image file could not be read.', 'mediasmith' ) );
		}

		$prompt  = "Return a JSON object with these keys:\n"
			. "alt: alt text under 125 characters, specific and concise.\n"
			. "title: a short human title, 3 to 8 words.\n"
			. "caption: one short sentence.\n"
			. "description: one or two sentences.\n"
			. "filename: 3 to 7 lowercase words joined by hyphens describing the image for an SEO filename, no extension, no people's names.\n";
		$prompt .= $this->context_lines( $context );

		$body = array(
			'model'       => $this->model,
			'temperature' => 0.2,
			'messages'    => array(
				array(
					'role'    => 'system',
					'content' => self::system_prompt(),
				),
				array(
					'role'    => 'user',
					'content' => array(
						array(
							'type'      => 'image_url',
							'image_url' => array(
								'url'    => 'data:' . $mime . ';base64,' . base64_encode( $data ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
								'detail' => $this->detail,
							),
						),
						array(
							'type' => 'text',
							'text' => $prompt,
						),
					),
				),
			),
		);
		if ( ! get_transient( 'mediasmith_no_schema_' . md5( $this->model ) ) ) {
			$body['response_format'] = array(
				'type'        => 'json_schema',
				'json_schema' => array(
					'name'   => 'image_metadata',
					'strict' => true,
					'schema' => self::image_schema(),
				),
			);
		}

		$text = $this->request( $body, 'describe' );
		if ( is_wp_error( $text ) && isset( $body['response_format'] ) && 'mediasmith_api' === $text->get_error_code() && preg_match( '/response_format|json_schema|schema/i', $text->get_error_message() ) ) {
			// Structured output not accepted for this model: fall back to plain JSON instructions.
			set_transient( 'mediasmith_no_schema_' . md5( $this->model ), 1, DAY_IN_SECONDS );
			unset( $body['response_format'] );
			$text = $this->request( $body, 'describe' );
		}
		if ( is_wp_error( $text ) ) {
			return $text;
		}
		$json = self::extract_json( $text );
		if ( ! is_array( $json ) ) {
			return new WP_Error( 'mediasmith_bad_response', __( 'The AI response could not be parsed.', 'mediasmith' ) );
		}
		return $json;
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param string $title   Title.
	 * @param string $text    Text.
	 * @param array  $context Context.
	 */
	public function meta_description( $title, $text, array $context ) {
		$prompt = "Write one meta description for this web page, 150 to 160 characters, plain text, no quotes, no emojis, no people's names. Return only the description.\n"
			. $this->context_lines( $context )
			. 'Page title: ' . $title . "\n"
			. "Page content:\n" . $text;

		$body = array(
			'model'       => $this->model,
			'temperature' => 0.3,
			'messages'    => array(
				array(
					'role'    => 'system',
					'content' => 'You write concise, accurate meta descriptions for business websites. Never include personal names or private details.',
				),
				array(
					'role'    => 'user',
					'content' => $prompt,
				),
			),
		);
		return $this->request( $body, 'meta' );
	}

	/**
	 * Context lines for prompts.
	 *
	 * @param array $context Context.
	 * @return string
	 */
	private function context_lines( array $context ) {
		$lines = '';
		if ( ! empty( $context['site_name'] ) ) {
			$lines .= 'Website: ' . $context['site_name'] . "\n";
		}
		if ( ! empty( $context['site_context'] ) ) {
			$lines .= 'About the business: ' . $context['site_context'] . "\n";
		}
		if ( ! empty( $context['parent_title'] ) ) {
			$lines .= 'Used on the page: ' . $context['parent_title'] . "\n";
		}
		if ( ! empty( $context['focus_keyword'] ) ) {
			$lines .= 'Page focus keyword: ' . $context['focus_keyword'] . " (use it naturally only if it truly fits what is visible).\n";
		}
		if ( ! empty( $context['language'] ) ) {
			$lines .= 'Write every value in ' . $context['language'] . ". The filename must stay lowercase ASCII words joined by hyphens.\n";
		}
		return $lines;
	}

	/**
	 * POST to the API. Errors never include the key or request headers.
	 *
	 * @param array  $body Request body.
	 * @param string $kind describe|meta (for the usage log).
	 * @return string|WP_Error Assistant message text.
	 */
	private function request( array $body, $kind = 'describe' ) {
		if ( '' === $this->key ) {
			return new WP_Error( 'mediasmith_no_key', __( 'No xAI API key is configured.', 'mediasmith' ) );
		}
		if ( ! MediaSmith_Settings::has_consent() ) {
			return new WP_Error( 'mediasmith_consent', __( 'Nothing was sent: turn on "Send images to xAI" under Media > MediaSmith > Settings first.', 'mediasmith' ) );
		}
		if ( '' !== $this->reasoning ) {
			$body['reasoning_effort'] = $this->reasoning;
		}
		$attempts = max( 1, (int) apply_filters( 'mediasmith_retry_attempts', 3 ) );
		for ( $attempt = 1; $attempt <= $attempts; $attempt++ ) {
			$response    = wp_remote_post(
				self::ENDPOINT,
				array(
					'timeout' => 60,
					'headers' => array(
						'Authorization' => 'Bearer ' . $this->key,
						'Content-Type'  => 'application/json',
					),
					'body'    => wp_json_encode( $body ),
				)
			);
			$code        = is_wp_error( $response ) ? 0 : (int) wp_remote_retrieve_response_code( $response );
			$retryable   = is_wp_error( $response ) || 429 === $code || $code >= 500;
			$retry_after = is_wp_error( $response ) ? 0 : self::retry_after( wp_remote_retrieve_header( $response, 'retry-after' ) );
			if ( ! $retryable ) {
				break;
			}
			if ( $attempt < $attempts ) {
				// Exponential backoff (1s, 2s, 4s...) or the server's Retry-After, capped at 30 seconds.
				$delay = $retry_after ? min( 30, $retry_after ) : min( 30, (int) pow( 2, $attempt - 1 ) );
				$delay = (int) apply_filters( 'mediasmith_retry_delay', $delay, $attempt, $retry_after, $code );
				if ( $delay > 0 ) {
					sleep( $delay );
				}
			}
		}
		if ( is_wp_error( $response ) ) {
			return new WP_Error( 'mediasmith_api_unavailable', $response->get_error_message(), array( 'retry_after' => 60 ) );
		}
		$data = json_decode( wp_remote_retrieve_body( $response ), true );
		if ( 200 !== $code ) {
			$msg = isset( $data['error']['message'] ) ? $data['error']['message'] : ( isset( $data['error'] ) && is_string( $data['error'] ) ? $data['error'] : '' );
			$err = 'mediasmith_api';
			if ( 429 === $code ) {
				$err = 'mediasmith_rate_limited';
			} elseif ( $code >= 500 ) {
				$err = 'mediasmith_api_unavailable';
			}
			/* translators: 1: HTTP status code, 2: error message from the API. */
			return new WP_Error( $err, sprintf( __( 'xAI API error %1$d: %2$s', 'mediasmith' ), $code, wp_strip_all_tags( (string) $msg ) ), array( 'retry_after' => $retry_after ) );
		}
		if ( isset( $data['usage'] ) && is_array( $data['usage'] ) ) {
			MediaSmith_Usage::record( $this->model, $kind, $data['usage'] );
		}
		if ( empty( $data['choices'][0]['message']['content'] ) ) {
			return new WP_Error( 'mediasmith_bad_response', __( 'The AI returned an empty response.', 'mediasmith' ) );
		}
		$content = $data['choices'][0]['message']['content'];
		if ( is_array( $content ) ) {
			$content = implode( ' ', wp_list_pluck( $content, 'text' ) );
		}
		return trim( (string) $content );
	}

	/**
	 * Parse a Retry-After header (seconds or an HTTP date).
	 *
	 * @param string|array $value Header value.
	 * @return int Seconds.
	 */
	public static function retry_after( $value ) {
		$value = is_array( $value ) ? (string) reset( $value ) : trim( (string) $value );
		if ( '' === $value ) {
			return 0;
		}
		if ( is_numeric( $value ) ) {
			return max( 0, (int) $value );
		}
		$ts = strtotime( $value );
		return $ts ? max( 0, $ts - time() ) : 0;
	}

	/**
	 * Pull the first JSON object out of a model reply.
	 *
	 * @param string $text Reply text.
	 * @return array|null
	 */
	public static function extract_json( $text ) {
		$text  = preg_replace( '/^```(?:json)?|```$/m', '', (string) $text );
		$start = strpos( $text, '{' );
		$end   = strrpos( $text, '}' );
		if ( false === $start || false === $end || $end <= $start ) {
			return null;
		}
		$json = json_decode( substr( $text, $start, $end - $start + 1 ), true );
		return is_array( $json ) ? $json : null;
	}
}

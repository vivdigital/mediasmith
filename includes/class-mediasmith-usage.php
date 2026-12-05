<?php
/**
 * API usage and cost tracking, from the `usage` block xAI returns with each call.
 * Never stores prompts, images or the key.
 *
 * @package MediaSmith
 */

defined( 'ABSPATH' ) || exit;

/**
 * Usage log.
 */
class MediaSmith_Usage {

	const OPTION = 'mediasmith_usage';
	const RECENT = 50;

	/**
	 * Price list in USD per 1M tokens (below the long-context threshold), from docs.x.ai.
	 * Used only when the API response has no cost field.
	 *
	 * @return array model => [ input, cached, output ]
	 */
	public static function prices() {
		return (array) apply_filters(
			'mediasmith_model_prices',
			array(
				'grok-4.7' => array( 2.00, 0.50, 6.00 ),
				'grok-4.3' => array( 1.25, 0.20, 2.50 ),
			)
		);
	}

	/**
	 * Empty store.
	 *
	 * @return array
	 */
	private static function blank() {
		return array(
			'since'  => time(),
			'models' => array(),
			'kinds'  => array(),
			'recent' => array(),
		);
	}

	/**
	 * Stored usage.
	 *
	 * @return array
	 */
	public static function get() {
		$u = get_option( self::OPTION );
		return is_array( $u ) ? array_merge( self::blank(), $u ) : self::blank();
	}

	/**
	 * Clear the log.
	 */
	public static function reset() {
		update_option( self::OPTION, self::blank(), false );
	}

	/**
	 * Cost of one call in USD.
	 *
	 * @param string $model Model.
	 * @param array  $usage Usage block.
	 * @return float
	 */
	public static function cost( $model, array $usage ) {
		if ( isset( $usage['cost_in_usd_ticks'] ) && is_numeric( $usage['cost_in_usd_ticks'] ) ) {
			return (float) $usage['cost_in_usd_ticks'] / 1e10; // xAI reports cost in 1e-10 USD ticks.
		}
		$prices = self::prices();
		$key    = isset( $prices[ $model ] ) ? $model : preg_replace( '/-(latest|\d{4}.*)$/', '', (string) $model );
		if ( ! isset( $prices[ $key ] ) ) {
			return 0.0;
		}
		list( $in, $cached_price, $out ) = $prices[ $key ];
		$t                               = self::tokens( $usage );
		return ( ( $t['prompt'] - $t['cached'] ) * $in + $t['cached'] * $cached_price + ( $t['completion'] + $t['reasoning'] ) * $out ) / 1e6;
	}

	/**
	 * Normalised token counts.
	 *
	 * @param array $usage Usage block.
	 * @return array
	 */
	public static function tokens( array $usage ) {
		return array(
			'prompt'     => isset( $usage['prompt_tokens'] ) ? (int) $usage['prompt_tokens'] : 0,
			'cached'     => isset( $usage['prompt_tokens_details']['cached_tokens'] ) ? (int) $usage['prompt_tokens_details']['cached_tokens'] : 0,
			'image'      => isset( $usage['prompt_tokens_details']['image_tokens'] ) ? (int) $usage['prompt_tokens_details']['image_tokens'] : 0,
			'completion' => isset( $usage['completion_tokens'] ) ? (int) $usage['completion_tokens'] : 0,
			'reasoning'  => isset( $usage['completion_tokens_details']['reasoning_tokens'] ) ? (int) $usage['completion_tokens_details']['reasoning_tokens'] : 0,
		);
	}

	/**
	 * Record one API call.
	 *
	 * @param string $model Model.
	 * @param string $kind  describe|meta.
	 * @param array  $usage Usage block from the response.
	 * @return array The recorded row.
	 */
	public static function record( $model, $kind, array $usage ) {
		$t    = self::tokens( $usage );
		$cost = self::cost( $model, $usage );
		$u    = self::get();
		$m    = isset( $u['models'][ $model ] ) ? $u['models'][ $model ] : array();
		foreach ( array(
			'calls'      => 1,
			'prompt'     => $t['prompt'],
			'cached'     => $t['cached'],
			'image'      => $t['image'],
			'completion' => $t['completion'],
			'reasoning'  => $t['reasoning'],
			'cost'       => $cost,
		) as $k => $v ) {
			$m[ $k ] = ( isset( $m[ $k ] ) ? $m[ $k ] : 0 ) + $v;
		}
		$u['models'][ $model ] = $m;
		$kd                    = isset( $u['kinds'][ $kind ] ) ? $u['kinds'][ $kind ] : array(
			'calls' => 0,
			'cost'  => 0,
		);
		++$kd['calls'];
		$kd['cost']         += $cost;
		$u['kinds'][ $kind ] = $kd;
		$row                 = array_merge(
			array(
				'time'  => time(),
				'model' => (string) $model,
				'kind'  => (string) $kind,
				'cost'  => $cost,
			),
			$t
		);
		array_unshift( $u['recent'], $row );
		$u['recent'] = array_slice( $u['recent'], 0, self::RECENT );
		update_option( self::OPTION, $u, false );
		return $row;
	}

	/**
	 * Average cost per image description.
	 *
	 * @return float
	 */
	public static function cost_per_image() {
		$u = self::get();
		if ( empty( $u['kinds']['describe']['calls'] ) ) {
			return 0.0;
		}
		return (float) $u['kinds']['describe']['cost'] / (int) $u['kinds']['describe']['calls'];
	}
}

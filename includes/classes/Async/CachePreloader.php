<?php
/**
 * Action Scheduler process for cache preloading.
 *
 * @package PoweredCache
 */

namespace PoweredCache\Async;

use PoweredCache\Preloader;
use function PoweredCache\Utils\is_url_cached;

/**
 * Class CachePreloader
 */
class CachePreloader extends ActionSchedulerProcess {

	public const ACTION_HOOK = 'powered_cache_preload';

	// Pauses up to this many seconds happen inside the worker, so the runner does not wait for the next scheduler tick.
	public const INLINE_WAIT = 5;

	// Variant results are stored in the URL table while the mobile request waits.
	private const VARIANT_RESULTS = [
		1 => 'cached',
		2 => 'warmed',
		3 => 'not_cacheable',
		4 => 'redirect',
		5 => 'not_found',
		6 => 'failed',
	];

	/**
	 * Whether the most recent continuation check paused for server load.
	 *
	 * @var bool
	 */
	private $paused_for_load = false;

	/**
	 * string
	 *
	 * @var $action
	 */
	protected $action = self::ACTION_HOOK;

	/**
	 * Preloading has no completion work.
	 *
	 * @var bool
	 */
	protected $schedule_completion_action = false;

	/**
	 * Let default-priority actions take precedence over preloading.
	 *
	 * @return int
	 */
	protected function get_action_priority() {
		return self::preload_action_priority();
	}

	/**
	 * Resolve the priority shared by page preloads and sitemap discovery.
	 *
	 * @return int
	 */
	public static function preload_action_priority() {
		/**
		 * Filters the priority of preload actions and retries.
		 *
		 * Action Scheduler accepts 0–255. Lower numbers run first.
		 *
		 * @param int $priority Preload priority. Default 20.
		 */
		$priority = apply_filters( 'powered_cache_preload_action_priority', 20 );
		return is_numeric( $priority ) ? max( 0, min( 255, (int) $priority ) ) : 20;
	}

	/**
	 * Use Action Scheduler's bulk cancellation path for the preload-only hook.
	 *
	 * @return string
	 */
	protected function get_cancellation_group() {
		return '';
	}

	/**
	 * Let Action Scheduler retain the failed action when a retry cannot be persisted.
	 *
	 * @param mixed $item    Pending URLs.
	 * @param int   $attempt Retry count.
	 * @return bool
	 * @throws \RuntimeException When Action Scheduler cannot persist the retry.
	 */
	protected function schedule_retry( $item, $attempt ) {
		if ( ! parent::schedule_retry( $item, $attempt ) ) {
			throw new \RuntimeException( 'Powered Cache could not schedule a preload retry.' );
		}

		return true;
	}

	/**
	 * Persist URLs collected during this request in the shared URL table.
	 *
	 * @return bool Whether every URL was stored. Unsaved URLs stay in the request queue.
	 */
	public function dispatch_incremental() {
		$this->data = IncrementalPreloadQueue::enqueue( $this->data );
		return empty( $this->data );
	}

	/**
	 * Warm and verify a URL within the shared worker's time budget.
	 *
	 * @param string $url Page URL.
	 * @param array  $settings Cache settings.
	 * @param float  $deadline Worker deadline.
	 * @param float  $next_request Earliest time for the next HTTP request.
	 * @param int    $request_budget Remaining HTTP requests.
	 * @param int    $variant_state Verified desktop result while the mobile request waits.
	 * @param bool   $retried Whether this URL has already had a transient failure.
	 * @return array|null Result or retry time. Null when the worker must yield.
	 */
	public function process_queue_url( $url, array $settings, $deadline, &$next_request, &$request_budget, &$variant_state, $retried ) {
		$split    = ! empty( $settings['cache_mobile'] ) && ! empty( $settings['cache_mobile_separate_file'] );
		$variants = ! $split ? [ false ] : ( $variant_state ? [ true ] : [ false, true ] );
		$gzip     = ! empty( $settings['gzip_compression'] );
		$results  = $split && isset( self::VARIANT_RESULTS[ $variant_state ] ) ? [ self::VARIANT_RESULTS[ $variant_state ] ] : [];
		foreach ( $variants as $mobile ) {
			$variant_result = 'cached';
			if ( ! is_url_cached( $url, $mobile, $gzip, true ) ) {
				$variant_result = $this->warm_queue_variant( $url, $mobile, $gzip, $settings, $deadline, $next_request, $request_budget, $retried );
				if ( null === $variant_result || is_array( $variant_result ) ) {
					return $variant_result;
				}
			}
			$results[] = $variant_result;
			if ( $split && ! $mobile ) {
				$variant_state = (int) array_search( $variant_result, self::VARIANT_RESULTS, true );
				$retried       = false;
			}
		}

		// Report the first problem, so a missing mobile file is not hidden by a warmed desktop file.
		foreach ( $results as $result ) {
			if ( 'cached' !== $result && 'warmed' !== $result ) {
				return [ 'result' => $result ];
			}
		}
		return [ 'result' => in_array( 'warmed', $results, true ) ? 'warmed' : 'cached' ];
	}

	/**
	 * Warm one cache variant respecting the site's pacing and the worker deadline.
	 *
	 * @param string $url Page URL.
	 * @param bool   $mobile Whether to request the mobile variant.
	 * @param bool   $gzip Whether to verify the compressed cache file.
	 * @param array  $settings Cache settings.
	 * @param float  $deadline Worker deadline.
	 * @param float  $next_request Earliest time for the next HTTP request.
	 * @param int    $request_budget Remaining HTTP requests.
	 * @param bool   $retried Whether this variant already had a transient failure.
	 * @return string|array|null Result, retry time, or null if the worker must yield.
	 */
	private function warm_queue_variant( $url, $mobile, $gzip, array $settings, $deadline, &$next_request, &$request_budget, $retried ) {
		$started = microtime( true );
		$delay   = $next_request - $started;
		if ( ! $request_budget || $delay > self::INLINE_WAIT || max( $started, $next_request ) + 1 > $deadline ) {
			return null;
		}
		if ( $delay > 0 ) {
			$seconds = (int) $delay;
			time_nanosleep( $seconds, (int) ( ( $delay - $seconds ) * 1000000000 ) );
		}
		$started = microtime( true );
		$timeout = min( 3, (int) floor( $deadline - $started ) );
		if ( $timeout < 1 ) {
			return null;
		}

		--$request_budget;
		$args         = $mobile ? [ 'user-agent' => Preloader::mobile_user_agent() ] : [];
		$response     = Preloader::preload_request( $url, $args, $timeout );
		$finished     = microtime( true );
		$interval     = Preloader::request_interval( $settings );
		$next_request = $finished + ( $finished - $started >= 1.5 ? max( 6, $interval ) : $interval );
		$code         = (int) wp_remote_retrieve_response_code( $response );
		if ( is_wp_error( $response ) || 408 === $code || 429 === $code || $code >= 500 ) {
			$backoff      = max( 15, self::retry_after( $response ) );
			$next_request = max( $next_request, $finished + $backoff );
			\PoweredCache\Utils\log( sprintf( 'Preload request for %s returned %s.', $url, is_wp_error( $response ) ? $response->get_error_code() : $code ) );
			return $retried ? 'failed' : [ 'retry' => (int) ceil( $next_request ) ];
		}
		if ( $code >= 300 && $code < 400 ) {
			return 'redirect';
		}
		if ( 404 === $code || 410 === $code ) {
			return 'not_found';
		}
		if ( $code < 200 || $code >= 300 ) {
			return 'failed';
		}
		clearstatcache();
		// The page answered, but page-cache rules or the page itself prevented a cache file.
		return is_url_cached( $url, $mobile, $gzip, true ) ? 'warmed' : 'not_cacheable';
	}

	/**
	 * Read an HTTP Retry-After delay with a bounded pause.
	 *
	 * @param array|\WP_Error $response HTTP response.
	 * @return int
	 */
	public static function retry_after( $response ) {
		$header = wp_remote_retrieve_header( $response, 'retry-after' );
		if ( ! is_string( $header ) || '' === $header ) {
			return 0;
		}

		$header = trim( $header );
		if ( ctype_digit( $header ) ) {
			return min( 300, (int) $header );
		}
		if ( ! preg_match( '/\A[A-Za-z]{3}, \d{2} [A-Za-z]{3} \d{4} \d{2}:\d{2}:\d{2} GMT\z/', $header ) ) {
			return 0;
		}
		$date = \DateTimeImmutable::createFromFormat( 'D, d M Y H:i:s \G\M\T', $header, new \DateTimeZone( 'UTC' ) );
		return $date ? min( 300, max( 0, $date->getTimestamp() - time() ) ) : 0;
	}

	/**
	 * Cancel partial preload work, including the legacy scheduler actions.
	 *
	 * @param bool $network_wide Whether the whole network has disabled preloading.
	 */
	public function cancel_process( $network_wide = false ) {
		if ( self::class === static::class ) {
			IncrementalPreloadQueue::cancel( $network_wide );
		}
		parent::cancel_process();
	}

	/**
	 * Support callers of the legacy cancellation API.
	 */
	public function cancel() {
		$this->cancel_process();
	}

	/**
	 * Supported preloading options
	 * Options are the key of plugin settings
	 *
	 * @return array
	 */
	public function get_supported_options() {
		return [
			'preload_homepage',
			'preload_public_posts',
			'preload_public_tax',
		];
	}

	/**
	 * Move a preload action left by version 4.0 into the shared URL table.
	 *
	 * @param mixed $item URL or URL batch.
	 *
	 * @return mixed False when stored, otherwise the URLs to retry.
	 */
	protected function task( $item ) {
		$remaining = IncrementalPreloadQueue::enqueue( array_values( array_filter( (array) $item, [ Preloader::factory(), 'should_preload_url' ] ) ) );
		return $remaining ? $remaining : false;
	}

	/**
	 * Determine if the preload queue should continue.
	 * Stops the process if server load is too high or spikes suddenly.
	 *
	 * @return bool
	 */
	public function should_continue() {
		$should_continue = parent::should_continue();
		$halted_by_load  = false;

		$load = function_exists( 'sys_getloadavg' )
			? sys_getloadavg()
			: [ 0.0, 0.0, 0.0 ];

		$load_1min  = isset( $load[0] ) ? (float) $load[0] : 0.0;
		$load_5min  = isset( $load[1] ) ? (float) $load[1] : 0.0;
		$load_15min = isset( $load[2] ) ? (float) $load[2] : 0.0;

		// Weighted average: gives slightly more weight to short-term load.
		$weighted_load = ( $load_1min * 0.5 + $load_5min * 0.3 + $load_15min * 0.2 );

		// Consider a spike if 1min load is significantly higher than longer-term averages.
		$load_spike_detected = ( $load_1min > $load_5min * 2 || $load_5min > $load_15min * 2 );

		// Fallback max load threshold
		$default_max_load = 16.0;

		/**
		 * Filter the max allowed server load before preloading pauses.
		 *
		 * @hook   powered_cache_preloader_max_server_load
		 *
		 * @param  {float} $default_max_load Default load threshold.
		 * @param  {array} $load             [1min, 5min, 15min] load averages.
		 *
		 * @return {float} Maximum allowed server load before preloading pauses.
		 * @since  3.6
		 */
		$max_allowed_load = apply_filters(
			'powered_cache_preloader_max_server_load',
			$default_max_load,
			$load
		);

		// Allow setting a custom maximum server load threshold.
		if ( defined( 'POWERED_CACHE_PRELOADER_MAX_SERVER_LOAD' ) && is_numeric( POWERED_CACHE_PRELOADER_MAX_SERVER_LOAD ) ) {
			$max_allowed_load = (float) POWERED_CACHE_PRELOADER_MAX_SERVER_LOAD;
		}

		if ( $should_continue && ( $weighted_load > $max_allowed_load || ( $load_spike_detected && max( $load_1min, $load_5min ) >= $max_allowed_load ) ) ) {
			\PoweredCache\Utils\log(
				sprintf(
					'Preload paused: server load too high or spike detected (1min: %.2f, 5min: %.2f, 15min: %.2f, weighted: %.2f, threshold: %.2f)',
					$load_1min,
					$load_5min,
					$load_15min,
					$weighted_load,
					$max_allowed_load
				)
			);
			$should_continue = false;
			$halted_by_load  = true;
		}

		/**
		 * Allow complete control over continuation logic.
		 *
		 * @hook  powered_cache_preloader_should_continue
		 *
		 * @param bool  $should_continue  Whether to continue processing.
		 * @param bool  $halted_by_load   True if we halted due to load.
		 * @param array $load             [1min, 5min, 15min] load averages.
		 * @param float $max_allowed_load Final load limit used for decision.
		 *
		 * @return bool Whether to continue processing.
		 * @since 3.6
		 */
		$continue = (bool) apply_filters(
			'powered_cache_preloader_should_continue',
			$should_continue,
			$halted_by_load,
			$load,
			$max_allowed_load
		);
		$this->paused_for_load = ! $continue && $halted_by_load;
		return $continue;
	}


	/**
	 * Whether the worker paused for server load.
	 *
	 * @return bool
	 */
	public function paused_for_load() {
		return $this->paused_for_load;
	}


	/**
	 * Return an instance of the current class
	 *
	 * @return CachePreloader
	 * @since 2.0
	 */
	public static function factory() {

		static $instance;

		if ( ! $instance ) {
			$instance = new self();
		}

		return $instance;
	}

}

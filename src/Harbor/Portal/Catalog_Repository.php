<?php declare( strict_types=1 );

namespace LiquidWeb\Harbor\Portal;

use LiquidWeb\Harbor\Portal\Clients\Portal_Client;
use LiquidWeb\Harbor\Traits\With_Debugging;
use LiquidWeb\Harbor\Traits\With_Error_Throttle;
use WP_Error;
use wpdb;

/**
 * Option-backed repository for the product catalog.
 *
 * This is the public API that the rest of Harbor uses — it never
 * exposes the client directly.
 *
 * Any call that would hit the remote API first checks whether a recent
 * failure is within the error throttle TTL window. When throttled, the
 * cached WP_Error is returned immediately without hitting the upstream
 * service. The throttle resets automatically on the next successful fetch.
 *
 * @since 1.0.0
 */
class Catalog_Repository {

	use With_Debugging;
	use With_Error_Throttle;

	/**
	 * Option name for the catalog state envelope.
	 *
	 * Stores an associative array with these keys:
	 *   - collection         (array|null)     Catalog_Collection::to_array() from the last
	 *                                        successful API fetch, or null if never fetched.
	 *                                        Its 4-byte characters are stored as hex HTML
	 *                                        entities, so a utf8mb3 table can hold it.
	 *   - collection_encoded (bool)           True when collection was stored with those
	 *                                        entities. Absent from rows written before
	 *                                        2.0.5, whose collection is read as stored.
	 *   - last_success_at    (int|null)      Unix timestamp of the last successful fetch.
	 *   - last_failure_at    (int|null)      Unix timestamp of the most recent failed fetch,
	 *                                        or null if no failure has occurred.
	 *   - last_error         (WP_Error|null) Error from the most recent failed attempt, or
	 *                                        null when the last fetch succeeded.
	 *
	 * @since 1.0.0
	 *
	 * @var string
	 */
	public const CATALOG_STATE_OPTION_NAME = 'lw_harbor_catalog_state';

	/**
	 * State envelope key for the serialized catalog collection array.
	 *
	 * @since 1.0.0
	 *
	 * @var string
	 */
	private const STATE_KEY_COLLECTION = 'collection';

	/**
	 * State envelope key that marks a collection stored with its 4-byte characters encoded.
	 *
	 * @since 2.0.5
	 *
	 * @var string
	 */
	private const STATE_KEY_COLLECTION_ENCODED = 'collection_encoded';

	/**
	 * State envelope key for the last successful fetch timestamp.
	 *
	 * @since 1.0.0
	 *
	 * @var string
	 */
	private const STATE_KEY_LAST_SUCCESS_AT = 'last_success_at';

	/**
	 * State envelope key for the last failed fetch timestamp.
	 *
	 * @since 1.0.0
	 *
	 * @var string
	 */
	private const STATE_KEY_LAST_FAILURE_AT = 'last_failure_at';

	/**
	 * State envelope key for the last fetch error.
	 *
	 * @since 1.0.0
	 *
	 * @var string
	 */
	private const STATE_KEY_LAST_ERROR = 'last_error';

	/**
	 * The catalog client.
	 *
	 * @since 1.0.0
	 *
	 * @var Portal_Client
	 */
	protected Portal_Client $client;

	/**
	 * In-memory cache of the deserialized catalog collection for the current request.
	 *
	 * @since 1.0.0
	 *
	 * @var Catalog_Collection|null
	 */
	private $cached_collection;

	/**
	 * The database error from the most recent refused write of the state option.
	 *
	 * @since 2.0.5
	 *
	 * @var string
	 */
	private string $last_write_error = '';

	/**
	 * Constructor.
	 *
	 * @since 1.0.0
	 *
	 * @param Portal_Client $client The catalog client to fetch from.
	 */
	public function __construct( Portal_Client $client ) {
		$this->client = $client;
	}

	/**
	 * Gets the full catalog, using the stored option when available.
	 *
	 * Returns the stored collection if one exists (even if a later fetch failed).
	 * Otherwise fetches from the API, which covers the first-ever request and
	 * error-only state.
	 *
	 * @since 1.0.0
	 *
	 * @return Catalog_Collection|WP_Error
	 */
	public function get() {
		$cached = $this->get_cached();

		if ( $cached !== null ) {
			return $cached;
		}

		$throttled = $this->get_throttled_error();

		if ( $throttled !== null ) {
			static::debug_log(
				sprintf(
					'Catalog fetch throttled: %s',
					$throttled->get_error_message()
				)
			);

			return $throttled;
		}

		return $this->fetch();
	}

	/**
	 * Returns the cached catalog collection without making any API call.
	 *
	 * Returns null when no successful fetch has been stored yet. Callers
	 * that need a best-effort read without triggering outbound HTTP (e.g.
	 * during plugin/theme deactivation hooks) should use this instead of get().
	 *
	 * @since 1.0.0
	 *
	 * @return Catalog_Collection|null
	 */
	public function get_cached(): ?Catalog_Collection {
		if ( $this->cached_collection !== null ) {
			return $this->cached_collection;
		}

		$state = $this->read_catalog_state();

		if ( is_array( $state[ self::STATE_KEY_COLLECTION ] ) ) {
			$this->cached_collection = Catalog_Collection::from_array( $state[ self::STATE_KEY_COLLECTION ] );

			return $this->cached_collection;
		}

		return null;
	}

	/**
	 * Always fetches from the API, bypassing stored state.
	 *
	 * @since 1.0.0
	 *
	 * @return Catalog_Collection|WP_Error
	 */
	public function refresh() {
		return $this->fetch();
	}

	/**
	 * Fetches from the client and persists the result.
	 *
	 * @since 1.0.0
	 *
	 * @return Catalog_Collection|WP_Error
	 */
	protected function fetch() {
		$result = $this->client->get_catalog();

		if ( is_wp_error( $result ) ) {
			static::debug_log(
				sprintf(
					'Catalog fetch failed: [%s] %s',
					$result->get_error_code(),
					$result->get_error_message()
				)
			);
		}

		$this->set_catalog( $result );

		return $result;
	}

	/**
	 * Persist the catalog collection or a fetch error to the state option.
	 *
	 * On success (Catalog_Collection): updates collection and last_success_at,
	 * clears last_error.
	 *
	 * On failure (WP_Error): stores last_error and last_failure_at only. The
	 * existing collection is preserved so callers can still use the last
	 * known-good catalog.
	 *
	 * When the database refuses a collection, the refusal is stored as a
	 * failure instead, so the error throttle stops other requests from
	 * fetching the catalog again right away. The collection stays in memory
	 * for the current request.
	 *
	 * @since 1.0.0
	 * @since 2.0.5 Records a collection the database refused as a failure.
	 *
	 * @param Catalog_Collection|WP_Error $data The catalog or fetch error to store.
	 *
	 * @return void
	 */
	public function set_catalog( $data ): void {
		if ( $data instanceof Catalog_Collection ) {
			$this->cached_collection = $data;

			$state                                    = $this->read_catalog_state();
			$state[ self::STATE_KEY_COLLECTION ]      = $data->to_array();
			$state[ self::STATE_KEY_LAST_SUCCESS_AT ] = time();
			$state[ self::STATE_KEY_LAST_ERROR ]      = null;
			$state[ self::STATE_KEY_LAST_FAILURE_AT ] = null;

			if ( $this->write_catalog_state( $state ) ) {
				return;
			}

			$error = new WP_Error(
				Error_Code::STATE_NOT_STORED,
				sprintf(
					'The catalog was fetched but could not be saved: %s',
					$this->last_write_error !== '' ? $this->last_write_error : 'the database refused the write.'
				)
			);

			static::debug_log_wp_error( $error, 'Catalog save failed' );
			$this->record_failure( $error );

			return;
		}

		$this->cached_collection = null;

		if ( is_wp_error( $data ) ) {
			$this->record_failure( $data );
		}
	}

	/**
	 * Delete the entire catalog state option.
	 *
	 * @since 1.0.0
	 *
	 * @return void
	 */
	public function delete_catalog(): void {
		$this->cached_collection = null;
		delete_option( self::CATALOG_STATE_OPTION_NAME );
	}

	/**
	 * Unix timestamp of the last successful catalog fetch, or null if never fetched.
	 *
	 * @since 1.0.0
	 *
	 * @return int|null
	 */
	public function get_last_success_at(): ?int {
		$value = $this->read_catalog_state()[ self::STATE_KEY_LAST_SUCCESS_AT ];

		return is_int( $value ) ? $value : null;
	}

	/**
	 * Unix timestamp of the most recent failed catalog fetch, or null if no
	 * failure has occurred.
	 *
	 * @since 1.0.0
	 *
	 * @return int|null
	 */
	public function get_last_failure_at(): ?int {
		$value = $this->read_catalog_state()[ self::STATE_KEY_LAST_FAILURE_AT ];

		return is_int( $value ) ? $value : null;
	}

	/**
	 * WP_Error from the most recent failed fetch attempt, or null if the last
	 * fetch was successful (or no fetch has occurred).
	 *
	 * @since 1.0.0
	 *
	 * @return WP_Error|null
	 */
	public function get_last_error(): ?WP_Error {
		$error = $this->read_catalog_state()[ self::STATE_KEY_LAST_ERROR ];

		return $error instanceof WP_Error ? $error : null;
	}

	/**
	 * Read the raw catalog state array from the option, returning a zeroed
	 * default when nothing has been stored.
	 *
	 * @since 1.0.0
	 *
	 * @return array{collection: array<array<string,mixed>>|null, last_success_at: int|null, last_failure_at: int|null, last_error: WP_Error|null}
	 */
	private function read_catalog_state(): array {
		$raw = get_option( self::CATALOG_STATE_OPTION_NAME, null );

		if ( ! is_array( $raw ) ) {
			return [
				self::STATE_KEY_COLLECTION      => null,
				self::STATE_KEY_LAST_SUCCESS_AT => null,
				self::STATE_KEY_LAST_FAILURE_AT => null,
				self::STATE_KEY_LAST_ERROR      => null,
			];
		}

		$collection = null;
		if ( isset( $raw[ self::STATE_KEY_COLLECTION ] ) && is_array( $raw[ self::STATE_KEY_COLLECTION ] ) ) {
			/** @var array<array<string, mixed>> $stored */
			$stored = $raw[ self::STATE_KEY_COLLECTION ];

			// A row written before 2.0.5 holds the collection as it came, entities included.
			$collection = empty( $raw[ self::STATE_KEY_COLLECTION_ENCODED ] ) ? $stored : $this->decode_4_byte_characters( $stored );
		}

		$last_success_at = isset( $raw[ self::STATE_KEY_LAST_SUCCESS_AT ] ) && is_int( $raw[ self::STATE_KEY_LAST_SUCCESS_AT ] ) ? $raw[ self::STATE_KEY_LAST_SUCCESS_AT ] : null;
		$last_failure_at = isset( $raw[ self::STATE_KEY_LAST_FAILURE_AT ] ) && is_int( $raw[ self::STATE_KEY_LAST_FAILURE_AT ] ) ? $raw[ self::STATE_KEY_LAST_FAILURE_AT ] : null;
		$last_error      = isset( $raw[ self::STATE_KEY_LAST_ERROR ] ) && $raw[ self::STATE_KEY_LAST_ERROR ] instanceof WP_Error ? $raw[ self::STATE_KEY_LAST_ERROR ] : null;

		return [
			self::STATE_KEY_COLLECTION      => $collection,
			self::STATE_KEY_LAST_SUCCESS_AT => $last_success_at,
			self::STATE_KEY_LAST_FAILURE_AT => $last_failure_at,
			self::STATE_KEY_LAST_ERROR      => $last_error,
		];
	}

	/**
	 * Store a failed attempt, keeping the last known-good collection.
	 *
	 * @since 2.0.5
	 *
	 * @param WP_Error $error The error to store as the last failure.
	 *
	 * @return void
	 */
	private function record_failure( WP_Error $error ): void {
		$state                                    = $this->read_catalog_state();
		$state[ self::STATE_KEY_LAST_ERROR ]      = $error;
		$state[ self::STATE_KEY_LAST_FAILURE_AT ] = time();

		$this->write_catalog_state( $state );
	}

	/**
	 * Write the catalog state option, and report whether it now holds that state.
	 *
	 * The update_option() function also returns false when the row already
	 * holds the value, for example when another request stored the same state
	 * first: MySQL reports no affected rows. Both get_option() and
	 * update_option() compare against this request's cached copy, which cannot
	 * see that write, so a false result is checked against the row in the
	 * database before it counts as a refusal.
	 *
	 * @since 2.0.5
	 *
	 * @param array{collection: array<array<string,mixed>>|null, last_success_at: int|null, last_failure_at: int|null, last_error: WP_Error|null} $state The state to store.
	 *
	 * @return bool Whether the option holds the given state.
	 */
	private function write_catalog_state( array $state ): bool {
		if ( is_array( $state[ self::STATE_KEY_COLLECTION ] ) ) {
			$state[ self::STATE_KEY_COLLECTION ]         = $this->encode_4_byte_characters( $state[ self::STATE_KEY_COLLECTION ] );
			$state[ self::STATE_KEY_COLLECTION_ENCODED ] = true;
		}

		$this->last_write_error = '';

		if ( maybe_serialize( get_option( self::CATALOG_STATE_OPTION_NAME ) ) === maybe_serialize( $state ) ) {
			return true;
		}

		if ( update_option( self::CATALOG_STATE_OPTION_NAME, $state, false ) ) {
			return true;
		}

		global $wpdb;

		if ( ! $wpdb instanceof wpdb ) {
			return false;
		}

		// Reading the row below runs a query, which clears the error of the refused write.
		$this->last_write_error = $wpdb->last_error;

		$this->forget_cached_option();

		if ( maybe_serialize( get_option( self::CATALOG_STATE_OPTION_NAME ) ) !== maybe_serialize( $state ) ) {
			return false;
		}

		$this->last_write_error = '';

		return true;
	}

	/**
	 * Drop this request's cached copy of the state option, so the next
	 * get_option() call reads the row from the database.
	 *
	 * The option is not autoloaded, so it is cached on its own key, or in
	 * notoptions when it did not exist when it was last read.
	 *
	 * @since 2.0.5
	 *
	 * @return void
	 */
	private function forget_cached_option(): void {
		wp_cache_delete( self::CATALOG_STATE_OPTION_NAME, 'options' );

		$notoptions = wp_cache_get( 'notoptions', 'options' );

		if ( is_array( $notoptions ) && isset( $notoptions[ self::CATALOG_STATE_OPTION_NAME ] ) ) {
			unset( $notoptions[ self::CATALOG_STATE_OPTION_NAME ] );
			wp_cache_set( 'notoptions', $notoptions, 'options' );
		}
	}

	/**
	 * Replace every 4-byte UTF-8 character in the collection's strings with a hex HTML entity.
	 *
	 * A utf8mb3 options table cannot store 4-byte characters, and wpdb refuses the
	 * whole write when it meets one: one emoji in a changelog would keep the
	 * catalog from being cached at all. WordPress core encodes emoji in posts the
	 * same way. decode_4_byte_characters() reverses it on read.
	 *
	 * A 5- or 6-digit hex entity the text already held gets one extra "amp;"
	 * first, so the decoder can tell it apart from the entities written here
	 * and give the text back exactly as it came.
	 *
	 * @since 2.0.5
	 *
	 * @param array<array<string, mixed>> $collection The serialized catalog collection.
	 *
	 * @return array<array<string, mixed>> The collection with 4-byte characters encoded.
	 */
	private function encode_4_byte_characters( array $collection ): array {
		array_walk_recursive(
			$collection,
			static function ( &$value ): void {
				if ( ! is_string( $value ) ) {
					return;
				}

				$escaped = preg_replace( '/&((?:amp;)*#x[0-9a-f]{5,6};)/i', '&amp;$1', $value );

				if ( ! is_string( $escaped ) ) {
					return;
				}

				$encoded = preg_replace_callback(
					'/[\x{10000}-\x{10FFFF}]/u',
					static function ( array $character ): string {
						$bytes = $character[0];

						$code_point = ( ( ord( $bytes[0] ) & 0x07 ) << 18 )
							| ( ( ord( $bytes[1] ) & 0x3F ) << 12 )
							| ( ( ord( $bytes[2] ) & 0x3F ) << 6 )
							| ( ord( $bytes[3] ) & 0x3F );

						return sprintf( '&#x%x;', $code_point );
					},
					$escaped
				);

				// Null means the string is not valid UTF-8; its characters are stored as they came.
				$value = is_string( $encoded ) ? $encoded : $escaped;
			}
		);

		return $collection;
	}

	/**
	 * Turn the hex HTML entities of 4-byte characters back into UTF-8 characters.
	 *
	 * Only an entity with no "amp;" was written by encode_4_byte_characters().
	 * One with an "amp;" was already in the text, and loses the "amp;" the
	 * encoder added. Entities below U+10000 are left as they are, so HTML in a
	 * changelog keeps its own escaping.
	 *
	 * @since 2.0.5
	 *
	 * @param array<array<string, mixed>> $collection The stored catalog collection.
	 *
	 * @return array<array<string, mixed>> The collection with 4-byte characters restored.
	 */
	private function decode_4_byte_characters( array $collection ): array {
		array_walk_recursive(
			$collection,
			static function ( &$value ): void {
				if ( ! is_string( $value ) || stripos( $value, '#x' ) === false ) {
					return;
				}

				$decoded = preg_replace_callback(
					'/&(?:amp;)((?:amp;)*#x[0-9a-f]{5,6};)|&#x([0-9a-f]{5,6});/i',
					static function ( array $entity ): string {
						if ( $entity[1] !== '' ) {
							return '&' . $entity[1];
						}

						$code_point = hexdec( $entity[2] );

						if ( $code_point < 0x10000 || $code_point > 0x10FFFF ) {
							return $entity[0];
						}

						return chr( 0xF0 | ( $code_point >> 18 ) )
							. chr( 0x80 | ( ( $code_point >> 12 ) & 0x3F ) )
							. chr( 0x80 | ( ( $code_point >> 6 ) & 0x3F ) )
							. chr( 0x80 | ( $code_point & 0x3F ) );
					},
					$value
				);

				if ( is_string( $decoded ) ) {
					$value = $decoded;
				}
			}
		);

		return $collection;
	}
}

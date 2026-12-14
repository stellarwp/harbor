<?php declare( strict_types=1 );

namespace LiquidWeb\Harbor\Tests\Catalog;

use LiquidWeb\Harbor\Portal\Catalog_Collection;
use LiquidWeb\Harbor\Portal\Catalog_Repository;
use LiquidWeb\Harbor\Portal\Clients\Portal_Client;
use LiquidWeb\Harbor\Portal\Clients\Fixture_Client;
use LiquidWeb\Harbor\Portal\Results\Product_Catalog;
use LiquidWeb\Harbor\Portal\Error_Code;
use LiquidWeb\Harbor\Tests\Traits\With_Uopz;
use LiquidWeb\Harbor\Tests\HarborTestCase;
use WP_Error;

final class Catalog_RepositoryTest extends HarborTestCase {

	use With_Uopz;

	private Catalog_Repository $repository;

	protected function setUp(): void {
		parent::setUp();

		$client           = new Fixture_Client( codecept_data_dir( 'catalog/default.json' ) );
		$this->repository = new Catalog_Repository( $client );

		delete_option( Catalog_Repository::CATALOG_STATE_OPTION_NAME );
	}

	protected function tearDown(): void {
		delete_option( Catalog_Repository::CATALOG_STATE_OPTION_NAME );

		parent::tearDown();
	}

	public function test_get_fetches_on_cache_miss(): void {
		$result = $this->repository->get();

		$this->assertInstanceOf( Catalog_Collection::class, $result );
		$this->assertCount( 4, $result );

		foreach ( $result as $catalog ) {
			$this->assertInstanceOf( Product_Catalog::class, $catalog );
		}
	}

	public function test_get_stores_in_option(): void {
		$this->repository->get();

		$state = get_option( Catalog_Repository::CATALOG_STATE_OPTION_NAME );

		$this->assertIsArray( $state );
		$this->assertArrayHasKey( 'collection', $state );
		$this->assertIsArray( $state['collection'] );
		$this->assertCount( 4, $state['collection'] );
	}

	public function test_get_serves_from_option(): void {
		$stale = [
			'collection'      => [
				[
					'product_slug' => 'cached-product',
					'tiers'        => [
						[
							'tier_slug'    => 'basic',
							'name'         => 'Basic',
							'rank'         => 1,
							'price'        => 0,
							'currency'     => 'USD',
							'features'     => [],
							'herald_slugs' => [],
						],
					],
					'features'     => [],
				],
			],
			'last_success_at' => time(),
			'last_failure_at' => null,
			'last_error'      => null,
		];

		update_option( Catalog_Repository::CATALOG_STATE_OPTION_NAME, $stale );

		$result = $this->repository->get();

		$this->assertInstanceOf( Catalog_Collection::class, $result );
		$this->assertCount( 1, $result );
		$this->assertSame( 'cached-product', $result->get( 'cached-product' )->get_product_slug() );
	}

	public function test_get_caches_wp_error(): void {
		$client     = new Fixture_Client( '/tmp/does-not-exist-' . uniqid() . '.json' );
		$repository = new Catalog_Repository( $client );
		$result     = $repository->get();

		$this->assertInstanceOf( WP_Error::class, $result );

		$state = get_option( Catalog_Repository::CATALOG_STATE_OPTION_NAME );

		$this->assertIsArray( $state );
		$this->assertNull( $state['collection'] );
		$this->assertInstanceOf( WP_Error::class, $state['last_error'] );
	}

	public function test_get_preserves_collection_on_error(): void {
		// Seed a valid collection first via a successful fetch.
		$this->repository->get();

		$state = get_option( Catalog_Repository::CATALOG_STATE_OPTION_NAME );
		$this->assertIsArray( $state['collection'] );
		$this->assertCount( 4, $state['collection'] );

		// Simulate an API failure using a mock client — refresh writes to the shared option.
		$error      = new WP_Error( 'catalog_error', 'API unavailable.' );
		$bad_client = $this->makeEmpty( Portal_Client::class, [ 'get_catalog' => $error ] );
		( new Catalog_Repository( $bad_client ) )->refresh();

		// get() should still return the previously stored collection.
		$result = $this->repository->get();

		$this->assertInstanceOf( Catalog_Collection::class, $result );
		$this->assertCount( 4, $result );

		// The error is also persisted alongside the preserved collection.
		$this->assertInstanceOf( WP_Error::class, $this->repository->get_last_error() );
	}

	// -------------------------------------------------------------------------
	// get_cached
	// -------------------------------------------------------------------------

	public function test_get_cached_returns_null_when_no_data_stored(): void {
		$this->assertNull( $this->repository->get_cached() );
	}

	public function test_get_cached_returns_collection_after_successful_fetch(): void {
		$this->repository->get();

		$result = $this->repository->get_cached();

		$this->assertInstanceOf( Catalog_Collection::class, $result );
		$this->assertCount( 4, $result );
	}

	public function test_get_cached_returns_null_when_only_error_stored(): void {
		$this->repository->set_catalog( new WP_Error( Error_Code::INVALID_RESPONSE, 'API failure' ) );

		$this->assertNull( $this->repository->get_cached() );
	}

	public function test_get_cached_does_not_trigger_api_fetch(): void {
		$client = $this->makeEmpty(
			Portal_Client::class,
			[
				'get_catalog' => function () {
					$this->fail( 'get_catalog() should not be called from get_cached().' );
				},
			]
		);

		$repository = new Catalog_Repository( $client );

		$this->assertNull( $repository->get_cached() );
	}

	// -------------------------------------------------------------------------
	// In-memory caching
	// -------------------------------------------------------------------------

	public function test_get_cached_returns_same_instance_on_repeated_calls(): void {
		$this->repository->get();

		$first  = $this->repository->get_cached();
		$second = $this->repository->get_cached();

		$this->assertSame( $first, $second );
	}

	public function test_get_returns_same_instance_on_repeated_calls(): void {
		$first  = $this->repository->get();
		$second = $this->repository->get();

		$this->assertSame( $first, $second );
	}

	public function test_set_catalog_invalidates_in_memory_cache(): void {
		$this->repository->get();

		$before = $this->repository->get_cached();

		// Overwrite with a different collection.
		$this->repository->set_catalog(
			Catalog_Collection::from_array(
				[
					[
						'product_slug' => 'new-product',
						'tiers'        => [],
						'features'     => [],
					],
				]
			)
		);

		$after = $this->repository->get_cached();

		$this->assertNotSame( $before, $after );
		$this->assertCount( 1, $after );
		$this->assertSame( 'new-product', $after->get( 'new-product' )->get_product_slug() );
	}

	public function test_delete_catalog_invalidates_in_memory_cache(): void {
		$this->repository->get();

		$this->assertNotNull( $this->repository->get_cached() );

		$this->repository->delete_catalog();

		$this->assertNull( $this->repository->get_cached() );
	}

	public function test_set_catalog_error_invalidates_in_memory_cache(): void {
		$this->repository->get();

		$this->assertNotNull( $this->repository->get_cached() );

		$this->repository->set_catalog( new WP_Error( Error_Code::INVALID_RESPONSE, 'fail' ) );

		// The in-memory cache is cleared, but get_cached re-reads from the option
		// which still has the preserved collection from the earlier successful fetch.
		$result = $this->repository->get_cached();
		$this->assertInstanceOf( Catalog_Collection::class, $result );
		$this->assertCount( 4, $result );
	}

	// -------------------------------------------------------------------------
	// Error throttling
	// -------------------------------------------------------------------------

	public function test_set_catalog_collection_clears_last_failure_at(): void {
		$this->repository->set_catalog( new WP_Error( Error_Code::INVALID_RESPONSE, 'API failure' ) );

		$this->assertNotNull( $this->repository->get_last_failure_at() );

		$this->repository->refresh(); // bypasses throttle, triggers successful fetch via the fixture client

		$this->assertNull( $this->repository->get_last_failure_at() );
	}

	public function test_get_returns_cached_error_when_within_throttle_window(): void {
		// Write error state at a fixed time.
		$this->set_fn_return( 'time', 1000000 );
		$this->repository->set_catalog( new WP_Error( Error_Code::INVALID_RESPONSE, 'API failure' ) );

		// Advance to 30 s later — still within the 60 s TTL.
		$this->set_fn_return( 'time', 1000030 );

		$result = $this->repository->get();

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( Error_Code::INVALID_RESPONSE, $result->get_error_code() );
	}

	public function test_get_retries_api_after_throttle_window_expires(): void {
		// Write error state at a fixed time.
		$this->set_fn_return( 'time', 1000000 );
		$this->repository->set_catalog( new WP_Error( Error_Code::INVALID_RESPONSE, 'API failure' ) );

		// Advance past the 60 s TTL.
		$this->set_fn_return( 'time', 1000061 );

		$result = $this->repository->get();

		$this->assertInstanceOf( Catalog_Collection::class, $result );
		$this->assertCount( 4, $result );
	}

	public function test_successful_fetch_clears_error_state(): void {
		// Write error state at a fixed time.
		$this->set_fn_return( 'time', 1000000 );
		$this->repository->set_catalog( new WP_Error( Error_Code::INVALID_RESPONSE, 'API failure' ) );

		$this->assertNotNull( $this->repository->get_last_failure_at() );
		$this->assertNotNull( $this->repository->get_last_error() );

		// Advance past TTL so the request is not throttled and reaches the API.
		$this->set_fn_return( 'time', 1000061 );

		$this->repository->get();

		$this->assertNull( $this->repository->get_last_failure_at() );
		$this->assertNull( $this->repository->get_last_error() );
	}

	/**
	 * Provides whether a catalog state option already exists before the save.
	 *
	 * @return array<string, array{bool}>
	 */
	public function option_exists_provider(): array {
		return [
			'first save (INSERT)'     => [ false ],
			'existing state (UPDATE)' => [ true ],
		];
	}

	/**
	 * @dataProvider option_exists_provider
	 *
	 * @param bool $option_exists Whether a state option is already stored before the save.
	 */
	public function test_catalog_with_4_byte_characters_persists_when_options_table_is_utf8mb3( bool $option_exists ): void {
		if ( $option_exists ) {
			$this->repository->set_catalog( new WP_Error( Error_Code::INVALID_RESPONSE, 'API failure' ) );
		}

		$this->simulate_utf8mb3_options_table();

		$changelog = '<ul><li>New release 🎉 with a 𝄞 clef</li></ul>';
		$client    = $this->makeEmpty( Portal_Client::class, [ 'get_catalog' => $this->make_catalog_with_changelog( $changelog ) ] );

		( new Catalog_Repository( $client ) )->refresh();

		$state = get_option( Catalog_Repository::CATALOG_STATE_OPTION_NAME );
		$this->assertIsArray( $state );
		$this->assertIsArray( $state['collection'] );

		$cached = ( new Catalog_Repository( $client ) )->get_cached();
		$this->assertInstanceOf( Catalog_Collection::class, $cached );
		$this->assertSame( $changelog, $cached->get( 'kadence' )->get_features()[0]->get_changelog() );
	}

	public function test_stored_catalog_keeps_the_entities_it_was_given(): void {
		$this->simulate_utf8mb3_options_table();

		$changelog   = '<p>Fixes &amp; tweaks &#x27;quoted&#x27; &#x1f389; &#X1F389; 🎉</p>';
		$description = 'Type &#x1f389; for 🎉, or &amp;#x1f389; and &amp;amp;#x1f389; to show the code.';
		$client      = $this->makeEmpty( Portal_Client::class, [ 'get_catalog' => $this->make_catalog_with_changelog( $changelog, $description ) ] );

		( new Catalog_Repository( $client ) )->refresh();

		$feature = ( new Catalog_Repository( $client ) )->get_cached()->get( 'kadence' )->get_features()[0];
		$this->assertSame( $changelog, $feature->get_changelog() );
		$this->assertSame( $description, $feature->get_description() );
	}

	public function test_catalog_stored_before_entity_encoding_is_read_as_stored(): void {
		$changelog   = '<p>Fixes &amp; tweaks &#x1f389; 🎉</p>';
		$description = 'Type &amp;#x1f389; and &amp;amp;#x1f389; to show the code.';

		// A row written before 2.0.5: the collection as it came, with no encoding marker.
		update_option(
			Catalog_Repository::CATALOG_STATE_OPTION_NAME,
			[
				'collection'      => $this->make_catalog_with_changelog( $changelog, $description )->to_array(),
				'last_success_at' => 1000000,
				'last_failure_at' => null,
				'last_error'      => null,
			],
			false
		);

		$feature = ( new Catalog_Repository( $this->makeEmpty( Portal_Client::class ) ) )->get_cached()->get( 'kadence' )->get_features()[0];
		$this->assertSame( $changelog, $feature->get_changelog() );
		$this->assertSame( $description, $feature->get_description() );

		// Writing that state again stores it encoded and marked, and it still reads back unchanged.
		$this->set_fn_return( 'time', 1000060 );
		( new Catalog_Repository( $this->makeEmpty( Portal_Client::class ) ) )->set_catalog( new WP_Error( Error_Code::INVALID_RESPONSE, 'API failure' ) );

		$state = get_option( Catalog_Repository::CATALOG_STATE_OPTION_NAME );
		$this->assertTrue( $state['collection_encoded'] );

		$feature = ( new Catalog_Repository( $this->makeEmpty( Portal_Client::class ) ) )->get_cached()->get( 'kadence' )->get_features()[0];
		$this->assertSame( $changelog, $feature->get_changelog() );
		$this->assertSame( $description, $feature->get_description() );
	}

	public function test_failed_catalog_save_is_recorded_and_throttles_the_next_fetch(): void {
		$this->simulate_utf8mb3_options_table();

		$calls  = 0;
		$client = $this->makeEmpty(
			Portal_Client::class,
			[
				'get_catalog' => function () use ( &$calls ) {
					++$calls;

					// wpdb strips the invalid UTF-8 byte, and refuses a write whose value it had to change.
					return $this->make_catalog_with_changelog( "Broken \xFF byte" );
				},
			]
		);

		$result = ( new Catalog_Repository( $client ) )->get();

		$this->assertInstanceOf( Catalog_Collection::class, $result );
		$this->assertSame( 1, $calls );

		$repository = new Catalog_Repository( $client );
		$this->assertSame( Error_Code::STATE_NOT_STORED, $repository->get_last_error()->get_error_code() );
		$this->assertNotNull( $repository->get_last_failure_at() );

		$throttled = $repository->get();

		$this->assertInstanceOf( WP_Error::class, $throttled );
		$this->assertSame( Error_Code::STATE_NOT_STORED, $throttled->get_error_code() );
		$this->assertSame( 1, $calls );
	}

	public function test_saving_an_unchanged_catalog_is_not_reported_as_a_failure(): void {
		// A fixed clock makes the second save byte-identical, so update_option() returns false.
		$this->set_fn_return( 'time', 1000000 );

		$this->repository->refresh();
		$this->repository->refresh();

		$this->assertNull( $this->repository->get_last_error() );
		$this->assertNull( $this->repository->get_last_failure_at() );
	}

	/**
	 * @dataProvider option_exists_provider
	 *
	 * @param bool $option_exists Whether a state option is already stored before the save.
	 */
	public function test_catalog_another_request_stored_first_is_not_reported_as_a_failure( bool $option_exists ): void {
		global $wpdb;

		if ( $option_exists ) {
			$this->set_fn_return( 'time', 999000 );
			$this->repository->set_catalog( $this->make_catalog_with_changelog( 'Previous release' ) );
		}

		// A fixed clock lets this request build the same state as the request that stores it first.
		$this->set_fn_return( 'time', 1000000 );

		// Load the option into this request's cache before the other request writes.
		$this->repository->get_last_success_at();

		// The other request stores the identical row directly, so this request's cache still holds the old value.
		$store_first = static function ( $value ) use ( $wpdb, &$store_first ) {
			remove_filter( 'pre_update_option_' . Catalog_Repository::CATALOG_STATE_OPTION_NAME, $store_first );

			$wpdb->query(
				$wpdb->prepare(
					"INSERT INTO `{$wpdb->options}` (`option_name`, `option_value`, `autoload`) VALUES (%s, %s, %s) ON DUPLICATE KEY UPDATE `option_value` = VALUES(`option_value`), `autoload` = VALUES(`autoload`)",
					Catalog_Repository::CATALOG_STATE_OPTION_NAME,
					maybe_serialize( $value ),
					'off'
				)
			);

			return $value;
		};
		add_filter( 'pre_update_option_' . Catalog_Repository::CATALOG_STATE_OPTION_NAME, $store_first );

		$result = $this->repository->refresh();

		$this->assertInstanceOf( Catalog_Collection::class, $result );
		$this->assertNull( $this->repository->get_last_error() );
		$this->assertSame( 1000000, $this->repository->get_last_success_at() );

		$stored = maybe_unserialize(
			$wpdb->get_var(
				$wpdb->prepare(
					"SELECT option_value FROM `{$wpdb->options}` WHERE option_name = %s",
					Catalog_Repository::CATALOG_STATE_OPTION_NAME
				)
			)
		);
		$this->assertIsArray( $stored );
		$this->assertIsArray( $stored['collection'] );
		$this->assertCount( 4, $stored['collection'] );
		$this->assertSame( 1000000, $stored['last_success_at'] );
		$this->assertNull( $stored['last_error'] );
	}

	public function test_refresh_clears_and_refetches(): void {
		$stale = [
			'collection'      => [
				[
					'product_slug' => 'stale-product',
					'tiers'        => [],
					'features'     => [],
				],
			],
			'last_success_at' => time() - 100,
			'last_failure_at' => null,
			'last_error'      => null,
		];

		update_option( Catalog_Repository::CATALOG_STATE_OPTION_NAME, $stale );

		$result = $this->repository->refresh();

		$this->assertInstanceOf( Catalog_Collection::class, $result );
		$this->assertCount( 4, $result );

		$this->assertNotNull( $result->get( 'kadence' ) );
		$this->assertNull( $result->get( 'stale-product' ) );
	}

	/**
	 * Makes wpdb treat the options table as utf8mb3, which cannot store 4-byte characters.
	 *
	 * Both filters are needed: add_option() runs a raw INSERT, checked against the table
	 * charset, while update_option() goes through wpdb::update(), checked per column.
	 *
	 * @return void
	 */
	private function simulate_utf8mb3_options_table(): void {
		global $wpdb;

		$as_utf8mb3 = static function ( $charset, $table ) use ( $wpdb ) {
			return $table === $wpdb->options ? 'utf8' : $charset;
		};

		add_filter( 'pre_get_table_charset', $as_utf8mb3, 10, 2 );
		add_filter( 'pre_get_col_charset', $as_utf8mb3, 10, 2 );
	}

	/**
	 * Builds a minimal catalog around a single feature.
	 *
	 * @param string $changelog   The feature changelog HTML.
	 * @param string $description The feature's plain-text description.
	 *
	 * @return Catalog_Collection
	 */
	private function make_catalog_with_changelog( string $changelog, string $description = '' ): Catalog_Collection {
		return Catalog_Collection::from_array(
			[
				[
					'product_slug' => 'kadence',
					'tiers'        => [],
					'features'     => [
						[
							'slug'         => 'kadence-blocks',
							'kind'         => 'plugin',
							'minimum_tier' => 'basic',
							'name'         => 'Kadence Blocks',
							'changelog'    => $changelog,
							'description'  => $description,
						],
					],
				],
			]
		);
	}
}

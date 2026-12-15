<?php declare( strict_types=1 );

namespace LiquidWeb\Harbor\Portal;

/**
 * WP_Error codes for the Catalog system.
 *
 * @since 1.0.0
 */
final class Error_Code {

	/**
	 * The requested product slug was not found in the catalog.
	 *
	 * @since 1.0.0
	 *
	 * @var string
	 */
	public const PRODUCT_NOT_FOUND = 'lw-harbor-catalog-product-not-found';

	/**
	 * The catalog response could not be decoded.
	 *
	 * @since 1.0.0
	 *
	 * @var string
	 */
	public const INVALID_RESPONSE = 'lw-harbor-catalog-invalid-response';

	/**
	 * The catalog was fetched, but the database refused to store it.
	 *
	 * @since 2.0.5
	 *
	 * @var string
	 */
	public const STATE_NOT_STORED = 'lw-harbor-catalog-state-not-stored';
}

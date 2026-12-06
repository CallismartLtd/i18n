<?php
/**
 * PO catalog loader class file.
 *
 * @author  Callistus Nwachukwu
 * @package Callismart\I18n\Loaders
 * @since   1.0.0
 */

declare( strict_types = 1 );

namespace Callismart\I18n\Loaders;

use Callismart\I18n\Catalog;
use Callismart\I18n\Po\PoDocument;

/**
 * Loads `.po` catalogs directly.
 *
 * Convenient while translating (no compile step), but slower than `.mo`
 * or `.l10n.php`; compile them with CatalogCompiler for production.
 */
final class PoFileLoader implements CatalogLoaderInterface {

	/**
	 * {@inheritdoc}
	 */
	public function extension() : string {
		return 'po';
	}

	/**
	 * {@inheritdoc}
	 */
	public function load( string $path ) : Catalog {
		return PoDocument::from_file( $path )->to_catalog();
	}
}

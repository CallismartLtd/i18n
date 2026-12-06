<?php
declare( strict_types = 1 );

namespace Callismart\I18n\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Callismart\I18n\I18nException;
use Callismart\I18n\Locale;
use Callismart\I18n\Po\PoDocument;
use Callismart\I18n\Po\PoEntry;
use Callismart\I18n\Tools\CatalogCompiler;
use Callismart\I18n\Tools\PoMerger;
use Callismart\I18n\Tools\StringExtractor;

final class ToolsTest extends TestCase {

	/**
	 * An extractor for an application with `acme_*` helpers and the domain `acme`.
	 */
	private function acme() : StringExtractor {
		return new StringExtractor( 'acme', php_functions: StringExtractor::PHP_FUNCTIONS + StringExtractor::prefixed_functions( 'acme' ) );
	}

	public function test_extracts_php_calls() : void {
		$code = <<<'PHP'
		<?php
		echo acme__( 'Plain' );
		echo \acme__( 'Fully ' . 'qualified' );
		/* translators: %s: name of the user. */
		printf( acme__( 'Hello, %s.' ), $name );
		echo acme_x( 'Post', 'verb' );
		echo acme_n( '%d item', '%d items', $count );
		echo acme_esc_html__( "Escaped \"quote\"\n" );
		echo __( 'WordPress style', 'acme' );
		echo __( 'Other domain', 'my-extension' );
		echo acme__( $variable );
		echo $object->__( 'Method call' );
		echo acme__( sprintf( 'Nested %s', $x ) );
		PHP;

		$extractor = $this->acme();
		$document  = new PoDocument();
		$extractor->extract_php( $code, 'src/Example.php', $document );

		$this->assertSame(
			[ 'Plain', 'Fully qualified', 'Hello, %s.', "verb\x04Post", '%d item', "Escaped \"quote\"\n", 'WordPress style' ],
			array_keys( $document->entries )
		);

		$hello = $document->entries['Hello, %s.'];
		$this->assertSame( [ 'translators: %s: name of the user.' ], $hello->extracted_comments );
		$this->assertSame( [ 'src/Example.php:5' ], $hello->references );
		$this->assertContains( 'php-format', $hello->flags );
		$this->assertSame( '%d items', $document->entries['%d item']->plural );
		$this->assertCount( 2, $extractor->warnings(), 'variable and nested calls are reported' );
	}

	public function test_extracts_context_and_noop_plural_calls() : void {
		$code = <<<'PHP'
		<?php
		echo acme_esc_attr_x( 'Title', 'attribute' );
		acme_ex( 'Open', 'verb' );
		_ex( 'Close', 'verb' );
		echo esc_html_x( 'Draft', 'status' );
		echo esc_attr_x( 'Name', 'field' );
		$a = acme_n_noop( '%d site', '%d sites' );
		$b = acme_nx_noop( '%d seat', '%d seats', 'license' );
		$c = _n_noop( '%d file', '%d files', 'acme' );
		$d = _nx_noop( '%d user', '%d users', 'team', 'acme' );
		$e = _n_noop( '%d other', '%d others', 'my-extension' );
		PHP;

		$extractor = $this->acme();
		$document  = new PoDocument();
		$extractor->extract_php( $code, 'src/Example.php', $document );

		$this->assertEqualsCanonicalizing(
			[ "attribute\x04Title", "verb\x04Open", "verb\x04Close", "status\x04Draft", "field\x04Name", '%d site', "license\x04%d seat", '%d file', "team\x04%d user" ],
			array_keys( $document->entries )
		);
		$this->assertSame( '%d seats', $document->entries["license\x04%d seat"]->plural );
		$this->assertSame( '%d sites', $document->entries['%d site']->plural );
		$this->assertSame( [], $extractor->warnings() );
	}

	public function test_extracts_js_calls() : void {
		$code = <<<'JS'
		const { __, _n } = acmeI18n;
		toast( __( 'Saved.' ) );
		// translators: %d: number of files.
		label = acmeI18n._n( '%d file', "%d files", count );
		other = acmeI18n._x( 'Open', 'verb' );
		bad = __( `Hi ${name}` );
		function __( text ) { return text; }
		JS;

		$document  = new PoDocument();
		$extractor = $this->acme();
		$extractor->extract_js( $code, 'assets/js/app.js', $document );

		$this->assertSame( [ 'Saved.', '%d file', "verb\x04Open" ], array_keys( $document->entries ) );
		$this->assertSame( [ 'translators: %d: number of files.' ], $document->entries['%d file']->extracted_comments );
		$this->assertContains( 'javascript-format', $document->entries['%d file']->flags );
		$this->assertCount( 1, $extractor->warnings() );
	}

	public function test_po_round_trip() : void {
		$document = PoDocument::from_file( __DIR__ . '/../Fixtures/app-fr_FR.po' );
		$again    = PoDocument::parse( $document->to_string() );

		$this->assertEquals( $document->headers, $again->headers );
		$this->assertEquals( $document->entries, $again->entries );
	}

	public function test_init_and_merge() : void {
		$pot = new PoDocument( [ 'POT-Creation-Date' => '2026-01-01 00:00+0000' ] );
		$this->acme()->extract_php( "<?php acme__( 'Save changes' ); acme__( 'New' ); acme_n( '%d license', '%d licenses', 1 );", 'a.php', $pot );

		$merger = new PoMerger();
		$po     = $merger->init( $pot, Locale::parse( 'ru_RU' ) );

		$this->assertSame( 'ru_RU', $po->headers['Language'] );
		$this->assertCount( 3, $po->entries['%d license']->translations, 'Russian has three forms' );

		$existing = PoDocument::from_file( __DIR__ . '/../Fixtures/app-fr_FR.po' );
		$merged   = $merger->merge( $pot, $existing );
		$stats    = PoMerger::stats( $merged );

		$this->assertSame( 'Enregistrer les modifications', $merged->entries['Save changes']->translations[0] );
		$this->assertArrayNotHasKey( 'Delete', $merged->entries, 'obsolete strings dropped' );
		$this->assertSame( [ 'total' => 3, 'translated' => 2, 'fuzzy' => 0, 'percent' => 66.7 ], $stats );
	}

	public function test_generic_functions_and_default_domain() : void {
		$code = <<<'PHP'
		<?php
		echo __( 'No domain' );
		echo __( 'Mine', 'my-app' );
		echo __( 'Default keyword', 'default' );
		echo __( 'Extension', 'my-ext' );
		echo acme__( 'Not a helper here' );
		PHP;

		$document = new PoDocument();
		( new StringExtractor( 'my-app' ) )->extract_php( $code, 'a.php', $document );
		$this->assertEqualsCanonicalizing( [ 'Default keyword', 'Mine', 'No domain' ], array_keys( $document->entries ) );

		// Extracting an extension's domain: calls without a domain belong to the app.
		$document = new PoDocument();
		( new StringExtractor( 'my-ext', default_domain: 'my-app' ) )->extract_php( $code, 'a.php', $document );
		$this->assertSame( [ 'Extension' ], array_keys( $document->entries ) );
	}

	public function test_custom_js_functions() : void {
		$document  = new PoDocument();
		$extractor = new StringExtractor( 'app', js_functions: [ 't' => [ 'text', 'domain' ], 'tn' => [ 'text', 'plural', null, 'domain' ] ] );
		$extractor->extract_js( "i18n.t( 'One' ); tn( '%d cat', '%d cats', n ); __( 'Ignored' ); at( 'No' );", 'a.js', $document );

		$this->assertEqualsCanonicalizing( [ '%d cat', 'One' ], array_keys( $document->entries ) );
	}

	public function test_js_unicode_escapes() : void {
		$document = new PoDocument();
		( new StringExtractor( 'app' ) )->extract_js( "__( 'Caf\\u00e9abc' ); __( 'Smile \\u{1F600}' ); __( 'Bad \\u{D800}' );", 'a.js', $document );

		$this->assertEqualsCanonicalizing( [ 'Bad ' . "\u{FFFD}", 'Café' . 'abc', 'Smile ' . "\u{1F600}" ], array_keys( $document->entries ) );
	}

	public function test_invalid_names_are_refused() : void {
		try {
			StringExtractor::prefixed_functions( 'bad-prefix' );
			$this->fail( 'invalid prefix accepted' );
		} catch ( I18nException ) {
			$this->addToAssertionCount( 1 );
		}

		$this->expectException( I18nException::class );
		new StringExtractor( 'app', js_functions: [ 'a(b' => [ 'text' ] ] );
	}

	public function test_skip_dirs_and_paths() : void {
		$root = sys_get_temp_dir() . '/callismart-i18n-x-' . bin2hex( random_bytes( 4 ) );
		mkdir( $root . '/src/lib', 0777, true );
		mkdir( $root . '/vendor/pkg', 0777, true );
		mkdir( $root . '/legacy', 0777, true );
		file_put_contents( $root . '/src/a.php', "<?php __( 'Kept' );" );
		file_put_contents( $root . '/src/lib/helpers.php', "<?php __( 'Helper file' );" );
		file_put_contents( $root . '/vendor/pkg/b.php', "<?php __( 'Vendor' );" );
		file_put_contents( $root . '/legacy/c.php', "<?php __( 'Legacy' );" );
		file_put_contents( $root . '/src/a.l10n.php', "<?php __( 'Compiled' );" );

		try {
			$defaults = ( new StringExtractor( 'app', $root ) )->extract( [ $root ] );
			$this->assertSame( [ 'Helper file', 'Kept', 'Legacy' ], array_keys( $defaults->entries ) );
			$this->assertSame( [ 'src/a.php:1' ], $defaults->entries['Kept']->references );

			$custom = ( new StringExtractor( 'app', $root, skip_dirs: [ 'legacy', 'vendor' ], skip_paths: [ 'src/lib/' ] ) )->extract( [ $root ] );
			$this->assertSame( [ 'Kept' ], array_keys( $custom->entries ) );
		} finally {
			exec( 'rm -rf ' . escapeshellarg( $root ) );
		}
	}

	public function test_init_uses_project_name_and_compiler_label() : void {
		$pot = new PoDocument( [ 'Project-Id-Version' => 'Template 1.0' ] );
		$pot->add( new PoEntry( msgid: 'Hi' ) );

		$merger = new PoMerger();
		$this->assertSame( 'Template 1.0', $merger->init( $pot, Locale::parse( 'fr_FR' ) )->headers['Project-Id-Version'] );
		$this->assertSame( 'Acme 2', $merger->init( $pot, Locale::parse( 'fr_FR' ), 'Acme 2' )->headers['Project-Id-Version'] );

		$this->assertStringContainsString( '// Generated by `callismart/i18n` from app-fr_FR.po.', ( new CatalogCompiler() )->to_php( $pot, 'app', 'fr_FR' ) );
		$this->assertStringContainsString( '// Generated by `acme i18n compile` from app-fr_FR.po.', ( new CatalogCompiler( "acme i18n compile\n?>" ) )->to_php( $pot, 'app', 'fr_FR' ) );
	}
}

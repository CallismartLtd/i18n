<?php
declare( strict_types = 1 );

namespace Callismart\I18n\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Callismart\I18n\Catalog;
use Callismart\I18n\I18n;
use Callismart\I18n\I18nException;
use Callismart\I18n\Loaders\MoFileLoader;
use Callismart\I18n\Loaders\PhpFileLoader;
use Callismart\I18n\Po\PoDocument;
use Callismart\I18n\Tools\CatalogCompiler;
use Callismart\I18n\Translator;

final class TranslatorTest extends TestCase {

	private string $tmp;

	protected function setUp() : void {
		$this->tmp = sys_get_temp_dir() . '/callismart-i18n-' . bin2hex( random_bytes( 4 ) );
		mkdir( $this->tmp );
	}

	protected function tearDown() : void {
		foreach ( glob( $this->tmp . '/*' ) ?: [] as $file ) {
			unlink( $file );
		}
		rmdir( $this->tmp );
		I18n::reset();
	}

	private function translator( string $locale = 'fr_FR' ) : Translator {
		$translator = new Translator( $locale, null, 'app' );
		$translator->add_directory( 'app', __DIR__ . '/../Fixtures' );
		return $translator;
	}

	public function test_source_locale_returns_text_unchanged() : void {
		$translator = $this->translator( 'en_US' );
		$this->assertSame( 'Save changes', $translator->translate( 'Save changes' ) );
		$this->assertSame( '%d licenses', $translator->translate_plural( '%d license', '%d licenses', 2 ) );
		$this->assertSame( '%d license', $translator->translate_plural( '%d license', '%d licenses', 1 ) );
	}

	public function test_translates_from_po() : void {
		$t = $this->translator();

		$this->assertSame( 'Enregistrer les modifications', $t->translate( 'Save changes' ) );
		$this->assertSame( 'Publier', $t->translate( 'Post', 'app', 'verb' ) );
		$this->assertSame( 'Article', $t->translate( 'Post', 'app', 'noun' ) );
		$this->assertSame( "Ligne un\nLigne \"deux\"", $t->translate( "Line one\nLine \"two\"" ) );
	}

	public function test_plural_forms_follow_the_language() : void {
		$t = $this->translator();

		// French uses the singular for 0 and 1.
		$this->assertSame( '%d licence', $t->translate_plural( '%d license', '%d licenses', 0 ) );
		$this->assertSame( '%d licence', $t->translate_plural( '%d license', '%d licenses', 1 ) );
		$this->assertSame( '%d licences', $t->translate_plural( '%d license', '%d licenses', 5 ) );
	}

	public function test_fuzzy_and_empty_entries_fall_back_to_source() : void {
		$t = $this->translator();
		$this->assertSame( 'Delete', $t->translate( 'Delete' ) );
		$this->assertSame( 'Untranslated', $t->translate( 'Untranslated' ) );
		$this->assertSame( 'Unknown', $t->translate( 'Unknown' ) );
	}

	public function test_regional_catalog_falls_back_to_language_catalog() : void {
		// fr_CA has no file: uses app-fr.po.
		$t = $this->translator( 'fr_CA' );
		$this->assertSame( 'Sauvegarder', $t->translate( 'Save changes' ) );
	}

	public function test_override_directory_wins_and_falls_back() : void {
		file_put_contents( $this->tmp . '/app-fr_FR.po', "msgid \"Save changes\"\nmsgstr \"Sauver\"\n" );

		$t = $this->translator();
		$t->add_directory( 'app', $this->tmp );

		$this->assertSame( 'Sauver', $t->translate( 'Save changes' ) );
		$this->assertSame( 'Bonjour, %s.', $t->translate( 'Hello, %s.' ), 'bundled string still used' );
	}

	public function test_domains_are_isolated() : void {
		$t = $this->translator();
		$this->assertSame( 'Save changes', $t->translate( 'Save changes', 'my-extension' ) );
	}

	public function test_with_locale_restores_previous_locale() : void {
		$t      = $this->translator( 'en_US' );
		$inside = $t->with_locale( 'fr_FR', fn () => $t->translate( 'Save changes' ) );

		$this->assertSame( 'Enregistrer les modifications', $inside );
		$this->assertSame( 'en_US', $t->get_locale()->code() );
	}

	public function test_available_locales_counts_only_compiled_catalogs() : void {
		$this->assertSame( [ 'en_US' ], $this->translator()->available_locales(), '.po files alone do not offer a language' );

		copy( __DIR__ . '/../Fixtures/app-fr_FR.po', $this->tmp . '/app-fr_FR.po' );
		( new CatalogCompiler() )->compile( $this->tmp . '/app-fr_FR.po' );

		$translator = $this->translator();
		$translator->add_directory( 'app', $this->tmp );

		$this->assertSame( [ 'en_US', 'fr_FR' ], $translator->available_locales() );
	}

	public function test_missing_listener() : void {
		$t       = $this->translator();
		$missing = [];
		$t->on_missing( function ( string $text ) use ( &$missing ) : void {
			$missing[] = $text;
		} );

		$t->translate( 'Save changes' );
		$t->translate( 'Nope' );

		$this->assertSame( [ 'Nope' ], $missing );
	}

	public function test_add_catalog() : void {
		$t = $this->translator();
		$t->add_catalog( new Catalog( [ 'Save changes' => [ 'Valider' ] ] ) );

		$this->assertSame( 'Valider', $t->translate( 'Save changes' ) );
		$this->assertSame( 'Bonjour, %s.', $t->translate( 'Hello, %s.' ) );
	}

	public function test_compiled_formats_match_po() : void {
		copy( __DIR__ . '/../Fixtures/app-fr_FR.po', $this->tmp . '/app-fr_FR.po' );
		$written = ( new CatalogCompiler() )->compile( $this->tmp . '/app-fr_FR.po' );

		$this->assertCount( 2, $written );

		$expected = PoDocument::from_file( $this->tmp . '/app-fr_FR.po' )->to_catalog()->entries();
		$php      = ( new PhpFileLoader() )->load( $this->tmp . '/app-fr_FR.l10n.php' );
		$mo       = ( new MoFileLoader() )->load( $this->tmp . '/app-fr_FR.mo' );

		$this->assertEquals( $expected, $php->entries() );
		$this->assertEquals( $expected, $mo->entries() );
		$this->assertSame( 'nplurals=2; plural=(n > 1);', $mo->header( 'Plural-Forms' ) );
		$this->assertSame( 'Publier', $php->get( 'Post', 'verb' ) );
		$this->assertSame( '%d licences', $mo->get_plural( '%d license', 3 ) );
	}

	public function test_mo_compatible_with_msgfmt_when_available() : void {
		if ( ! is_executable( '/usr/bin/msgfmt' ) ) {
			$this->markTestSkipped( 'msgfmt not installed.' );
		}

		exec( sprintf( '/usr/bin/msgfmt -o %s %s', escapeshellarg( $this->tmp . '/x.mo' ), escapeshellarg( __DIR__ . '/../Fixtures/app-fr_FR.po' ) ) );
		$mo = ( new MoFileLoader() )->load( $this->tmp . '/x.mo' );

		$this->assertSame( 'Article', $mo->get( 'Post', 'noun' ) );
	}

	public function test_default_domain() : void {
		$this->assertSame( 'messages', ( new Translator() )->default_domain() );

		$t = $this->translator();
		$this->assertSame( 'app', $t->default_domain() );
		$this->assertSame( 'Enregistrer les modifications', $t->translate( 'Save changes', null ) );
		$this->assertSame( 'Enregistrer les modifications', $t->translate( 'Save changes', 'app' ) );
		$this->assertSame( 'Article', $t->translate( 'Post', null, 'noun' ) );
		$this->assertSame( '3 licences', sprintf( $t->translate_plural( '%d license', '%d licenses', 3 ), 3 ) );
		$this->assertSame( [ __DIR__ . '/../Fixtures' ], $t->directories() );
	}

	public function test_empty_default_domain_is_refused() : void {
		$this->expectException( I18nException::class );
		new Translator( 'fr_FR', null, '' );
	}

	public function test_broken_catalog_is_skipped_and_reported() : void {
		file_put_contents( $this->tmp . '/app-fr_FR.mo', 'not a mo file' );

		$t = $this->translator();
		$t->add_directory( 'app', $this->tmp );

		$errors = [];
		$t->on_error( function ( \Throwable $e, string $path ) use ( &$errors ) : void {
			$errors[] = basename( $path );
		} );

		$this->assertSame( 'Enregistrer les modifications', $t->translate( 'Save changes' ), 'the bundled catalog still applies' );
		$this->assertSame( [ 'app-fr_FR.mo' ], $errors );
	}

	public function test_facade_uses_the_installed_translator() : void {
		$this->assertSame( 'messages', I18n::translator()->default_domain(), 'a source-language translator before bootstrap' );
		$this->assertSame( 'Save changes', I18n::translator()->translate( 'Save changes' ) );

		I18n::set_translator( $this->translator() );

		$this->assertSame( 'fr_FR', I18n::locale()->code() );
		$this->assertSame( 'Enregistrer les modifications', I18n::translator()->translate( 'Save changes' ) );
		$this->assertSame( [ 'en_US' ], array_keys( I18n::language_options() ) );
	}

	public function test_script_data_includes_extension_domains() : void {
		file_put_contents( $this->tmp . '/acme-script-test-fr_FR.po', implode( "\n", [
			'msgid ""',
			'msgstr ""',
			'"Plural-Forms: nplurals=2; plural=(n > 1);\n"',
			'',
			'#: assets/acme.js:3',
			'msgid "Invoice sent."',
			'msgstr "Facture envoyée."',
			'',
			'#: src/Acme.php:9',
			'msgid "Server only."',
			'msgstr "Serveur uniquement."',
			'',
		] ) );
		( new CatalogCompiler() )->compile( $this->tmp . '/acme-script-test-fr_FR.po' );

		I18n::set_translator( $this->translator() );
		I18n::add_text_domain( 'acme-script-test', $this->tmp );
		I18n::add_script_domain( 'acme-script-empty' );

		$this->assertSame( 'Serveur uniquement.', I18n::translator()->translate( 'Server only.', 'acme-script-test' ) );
		$this->assertContains( 'acme-script-test', I18n::script_domains() );
		$this->assertSame( 'app', I18n::script_domains()[0] );

		$data    = I18n::script_data();
		$domains = (array) $data['domains'];

		$this->assertSame( 'app', $data['domain'] );
		$this->assertArrayHasKey( 'acme-script-test', $domains );
		$this->assertArrayNotHasKey( 'acme-script-empty', $domains, 'domains without translations are left out' );
		$this->assertSame( [ 'Invoice sent.' => [ 'Facture envoyée.' ] ], (array) $domains['acme-script-test']['messages'], 'only strings used by scripts are sent' );
		$this->assertSame( 'nplurals=2; plural=(n > 1);', $domains['acme-script-test']['plural_forms'] );
	}

	public function test_broken_script_domain_is_reported_not_thrown() : void {
		$broken = new class( 'fr_FR', null, 'app' ) extends Translator {
			public function messages( ?string $domain = null ) : array {
				if ( 'broken-js' === $domain ) {
					throw new \RuntimeException( 'corrupt' );
				}

				return parent::messages( $domain );
			}
		};

		I18n::set_translator( $broken );
		I18n::add_script_domain( 'broken' );

		$errors = [];
		I18n::on_error( function ( \Throwable $e ) use ( &$errors ) : void {
			$errors[] = $e->getMessage();
		} );

		$this->assertSame( [], (array) I18n::script_data()['domains'] );
		$this->assertSame( [ 'corrupt' ], $errors );
	}

	public function test_js_data() : void {
		I18n::set_translator( $this->translator() );
		$data = I18n::js_data();

		$this->assertSame( 'fr_FR', $data['locale'] );
		$this->assertSame( 'nplurals=2; plural=(n > 1);', $data['plural_forms'] );
	}
}

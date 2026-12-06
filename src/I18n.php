<?php
/**
 * I18n access point class file.
 *
 * @author  Callistus Nwachukwu
 * @package Callismart\I18n
 * @since   1.0.0
 */

declare( strict_types = 1 );

namespace Callismart\I18n;

/**
 * Holds the active translator for an application's global helper functions.
 *
 * The application installs its translator during bootstrap. Before that
 * (very early errors, unit tests), a source-language translator is used, so
 * helpers always work and return the source text.
 */
final class I18n {

	/**
	 * The active translator.
	 */
	private static ?TranslatorInterface $translator = null;

	/**
	 * Text domains, besides the core one, whose JavaScript strings are sent
	 * to the browser.
	 *
	 * @var array<string, true>
	 */
	private static array $script_domains = [];

	/**
	 * Listener for errors the facade recovers from.
	 *
	 * @var (callable(\Throwable): void)|null
	 */
	private static $error_listener = null;

	/**
	 * Static class.
	 */
	private function __construct() {}

	/**
	 * Register a text domain's translations, for PHP and for JavaScript.
	 *
	 * Extensions and themes call it once when they boot. Both the PHP
	 * catalogs (`{domain}-{locale}.l10n.php`, `.mo`, `.po`) and the
	 * JavaScript catalog (`{domain}-js-{locale}.l10n.php`, written by
	 * CatalogCompiler) are read from the directory, and the JavaScript
	 * strings are included in script_data().
	 *
	 * @param string $domain    Text domain, e.g. `acme-invoices`.
	 * @param string $directory Absolute path of the languages directory.
	 */
	public static function add_text_domain( string $domain, string $directory ) : void {
		$translator = self::translator();
		$translator->add_directory( $domain, $directory );
		$translator->add_directory( $domain . '-js', $directory );

		self::add_script_domain( $domain );
	}

	/**
	 * Send a text domain's JavaScript strings to the browser. Its
	 * `{domain}-js` catalog must be registered with the translator
	 * (add_text_domain() does both).
	 *
	 * @param string $domain
	 */
	public static function add_script_domain( string $domain ) : void {
		if ( '' !== $domain && self::translator()->default_domain() !== $domain ) {
			self::$script_domains[ $domain ] = true;
		}
	}

	/**
	 * Text domains whose JavaScript strings are sent to the browser, the
	 * translator's default domain first.
	 *
	 * @return array<int, string>
	 */
	public static function script_domains() : array {
		$default = self::translator()->default_domain();
		$others  = array_filter( array_keys( self::$script_domains ), static fn ( string $d ) : bool => $d !== $default );

		return [ $default, ...array_values( $others ) ];
	}

	/**
	 * Install the active translator.
	 */
	public static function set_translator( ?TranslatorInterface $translator ) : void {
		self::$translator = $translator;
	}

	/**
	 * Forget the translator, the script domains and the error listener.
	 * Meant for tests.
	 */
	public static function reset() : void {
		self::$translator     = null;
		self::$script_domains = [];
		self::$error_listener = null;
	}

	/**
	 * Register a listener for errors the facade recovers from, such as an
	 * extension's broken JavaScript catalog, so the application can log them.
	 *
	 * @param (callable(\Throwable $error): void)|null $listener
	 */
	public static function on_error( ?callable $listener ) : void {
		self::$error_listener = $listener;
	}

	/**
	 * The active translator.
	 */
	public static function translator() : TranslatorInterface {
		return self::$translator ??= new Translator();
	}

	/**
	 * The active locale.
	 */
	public static function locale() : Locale {
		return self::translator()->get_locale();
	}

	/**
	 * Data handed to JavaScript so scripts can translate with the same
	 * catalogs and plural rules.
	 *
	 * @param string|null $domain Text domain; null for the default domain.
	 * @return array{locale: string, lang: string, dir: string, domain: string, plural_forms: string, messages: object}
	 */
	public static function js_data( ?string $domain = null ) : array {
		$translator = self::translator();
		$domain ??= $translator->default_domain();
		$locale     = $translator->get_locale();

		return [
			'locale'       => $locale->code(),
			'lang'         => $locale->to_bcp47(),
			'dir'          => $locale->direction(),
			'domain'       => $domain,
			'plural_forms' => $translator->plural_forms( $domain )->header(),
			'messages'     => (object) $translator->messages( $domain ),
		];
	}

	/**
	 * Everything a browser-side translation helper needs, usually printed
	 * as a JavaScript constant.
	 *
	 * The default domain's JavaScript strings (its `{domain}-js` catalog)
	 * sit at the top level, as js_data() gives them, with `domain` naming the
	 * default domain. Every other registered script domain that has
	 * translations in the active locale is under `domains`, with its own
	 * plural rule.
	 *
	 * @return array{locale: string, lang: string, dir: string, domain: string, plural_forms: string, messages: object, domains: object}
	 */
	public static function script_data() : array {
		$translator     = self::translator();
		$default        = $translator->default_domain();
		$data           = self::js_data( $default . '-js' );
		$data['domain'] = $default;
		$domains        = [];

		foreach ( array_slice( self::script_domains(), 1 ) as $domain ) {
			try {
				$messages = $translator->messages( $domain . '-js' );

				if ( [] === $messages ) {
					continue;
				}

				$domains[ $domain ] = [
					'plural_forms' => $translator->plural_forms( $domain . '-js' )->header(),
					'messages'     => (object) $messages,
				];
			} catch ( \Throwable $e ) {
				// One broken extension catalog must not take the page's scripts down.
				if ( null !== self::$error_listener ) {
					( self::$error_listener )( $e );
				}
			}
		}

		$data['domains'] = (object) $domains;

		return $data;
	}

	/**
	 * Locales offered to users, as code => native name.
	 *
	 * @return array<string, string>
	 */
	public static function language_options( ?string $domain = null ) : array {
		$options = [];

		foreach ( self::translator()->available_locales( $domain ) as $code ) {
			$options[ $code ] = Locale::parse( $code )->native_name();
		}

		asort( $options, SORT_NATURAL | SORT_FLAG_CASE );

		return $options;
	}
}

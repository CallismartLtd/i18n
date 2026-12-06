<?php
/**
 * Translatable string extractor class file.
 *
 * @author  Callistus Nwachukwu
 * @package Callismart\I18n\Tools
 * @since   1.0.0
 */

declare( strict_types = 1 );

namespace Callismart\I18n\Tools;

use FilesystemIterator;
use RecursiveCallbackFilterIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use Callismart\I18n\Po\PoDocument;
use Callismart\I18n\Po\PoEntry;
use Callismart\I18n\I18nException;
use Callismart\I18n\Translator;
use SplFileInfo;

/**
 * Scans PHP and JavaScript sources for calls to the translation helpers and
 * builds a POT (translation template) document.
 *
 * Only literal string arguments are extracted; calls with a variable as the
 * text are reported as warnings since they can never be translated.
 */
final class StringExtractor {

	/**
	 * Argument roles of the generic PHP helpers. `text`, `plural`,
	 * `context`, `domain`; null skips an argument (the count).
	 *
	 * Applications with their own prefixed helpers add them with
	 * prefixed_functions().
	 *
	 * @var array<string, array<int, string|null>>
	 */
	public const PHP_FUNCTIONS = [
		'__'         => [ 'text', 'domain' ],
		'_e'         => [ 'text', 'domain' ],
		'_x'         => [ 'text', 'context', 'domain' ],
		'_ex'        => [ 'text', 'context', 'domain' ],
		'_n'         => [ 'text', 'plural', null, 'domain' ],
		'_nx'        => [ 'text', 'plural', null, 'context', 'domain' ],
		'_n_noop'    => [ 'text', 'plural', 'domain' ],
		'_nx_noop'   => [ 'text', 'plural', 'context', 'domain' ],
		'esc_html__' => [ 'text', 'domain' ],
		'esc_html_e' => [ 'text', 'domain' ],
		'esc_html_x' => [ 'text', 'context', 'domain' ],
		'esc_attr__' => [ 'text', 'domain' ],
		'esc_attr_e' => [ 'text', 'domain' ],
		'esc_attr_x' => [ 'text', 'context', 'domain' ],
	];

	/**
	 * Argument roles of the JavaScript helpers, called bare or as a
	 * property (`__()`, `i18n._n()`).
	 *
	 * @var array<string, array<int, string|null>>
	 */
	public const JS_FUNCTIONS = [
		'__'  => [ 'text', 'domain' ],
		'_x'  => [ 'text', 'context', 'domain' ],
		'_n'  => [ 'text', 'plural', null, 'domain' ],
		'_nx' => [ 'text', 'plural', null, 'context', 'domain' ],
	];

	/**
	 * Directory names never scanned by default.
	 */
	public const SKIP_DIRS = [ 'vendor', 'node_modules', '.git', 'dist', 'tests' ];

	/**
	 * Argument roles of PHP helpers.
	 *
	 * @var array<string, array<int, string|null>>
	 */
	private array $php_functions;

	/**
	 * Argument roles of JavaScript helpers.
	 *
	 * @var array<string, array<int, string|null>>
	 */
	private array $js_functions;

	/**
	 * Directory names never scanned.
	 *
	 * @var array<int, string>
	 */
	private array $skip_dirs;

	/**
	 * Paths (relative to the base directory, forward slashes) skipped by
	 * prefix, such as the file that defines the helpers.
	 *
	 * @var array<int, string>
	 */
	private array $skip_paths;

	/**
	 * Domain of calls that name none.
	 */
	private string $default_domain;

	/**
	 * Problems found while extracting.
	 *
	 * @var array<int, string>
	 */
	private array $warnings = [];

	/**
	 * Constructor.
	 *
	 * @param string                                       $domain         Text domain to extract; calls for other domains are ignored.
	 * @param string                                       $base_dir       Directory references are made relative to.
	 * @param string|null                                  $default_domain Domain of calls that name none (or `default`); null means $domain.
	 * @param array<string, array<int, string|null>>|null $php_functions  PHP helpers and their argument roles; null for PHP_FUNCTIONS.
	 * @param array<string, array<int, string|null>>|null $js_functions   JavaScript helpers and their argument roles; null for JS_FUNCTIONS.
	 * @param array<int, string>|null                      $skip_dirs      Directory names never scanned; null for SKIP_DIRS.
	 * @param array<int, string>                           $skip_paths     Relative path prefixes to skip, e.g. the helpers' own file.
	 */
	public function __construct(
		private string $domain = Translator::FALLBACK_DOMAIN,
		private string $base_dir = '',
		?string $default_domain = null,
		?array $php_functions = null,
		?array $js_functions = null,
		?array $skip_dirs = null,
		array $skip_paths = [],
	) {
		$this->base_dir       = rtrim( $base_dir, '/\\' );
		$this->default_domain = $default_domain ?? $domain;
		$this->php_functions  = $php_functions ?? self::PHP_FUNCTIONS;
		$this->js_functions   = $js_functions ?? self::JS_FUNCTIONS;
		$this->skip_dirs      = array_values( $skip_dirs ?? self::SKIP_DIRS );
		$this->skip_paths     = array_values( array_filter( array_map( static fn ( string $p ) : string => ltrim( str_replace( '\\', '/', $p ), '/' ), $skip_paths ) ) );

		foreach ( array_keys( $this->js_functions ) as $name ) {
			if ( ! preg_match( '/^[A-Za-z_$][\w$]*$/', $name ) ) {
				throw new I18nException( sprintf( '"%s" is not a valid JavaScript function name.', $name ) );
			}
		}
	}

	/**
	 * Argument roles of an application's prefixed helpers, e.g. for prefix
	 * `acme`: `acme__()`, `acme_e()`, `acme_x()`, `acme_n()`, `acme_nx()`,
	 * `acme_ex()`, `acme__noop()`, `acme_n_noop()`, `acme_nx_noop()` and
	 * `acme_esc_html__/_e/_x()`, `acme_esc_attr__/_e/_x()`.
	 *
	 * Merge it with PHP_FUNCTIONS to keep the generic names as well.
	 *
	 * @return array<string, array<int, string|null>>
	 */
	public static function prefixed_functions( string $prefix ) : array {
		if ( ! preg_match( '/^[A-Za-z_][A-Za-z0-9_]*$/', $prefix ) ) {
			throw new I18nException( sprintf( '"%s" is not a valid PHP function prefix.', $prefix ) );
		}

		$roles = [
			'__'          => [ 'text', 'domain' ],
			'_e'          => [ 'text', 'domain' ],
			'__noop'      => [ 'text', 'domain' ],
			'_x'          => [ 'text', 'context', 'domain' ],
			'_n'          => [ 'text', 'plural', null, 'domain' ],
			'_nx'         => [ 'text', 'plural', null, 'context', 'domain' ],
			'_esc_html__' => [ 'text', 'domain' ],
			'_esc_html_e' => [ 'text', 'domain' ],
			'_esc_html_x' => [ 'text', 'context', 'domain' ],
			'_esc_attr__' => [ 'text', 'domain' ],
			'_esc_attr_e' => [ 'text', 'domain' ],
			'_esc_attr_x' => [ 'text', 'context', 'domain' ],
			'_ex'         => [ 'text', 'context', 'domain' ],
			'_n_noop'     => [ 'text', 'plural', 'domain' ],
			'_nx_noop'    => [ 'text', 'plural', 'context', 'domain' ],
		];

		$functions = [];

		foreach ( $roles as $suffix => $args ) {
			$functions[ $prefix . $suffix ] = $args;
		}

		return $functions;
	}

	/**
	 * Extract from files and directories into a new document.
	 *
	 * @param array<int, string> $paths
	 * @return PoDocument
	 */
	public function extract( array $paths, ?PoDocument $document = null ) : PoDocument {
		$document ??= new PoDocument();

		foreach ( $paths as $path ) {
			foreach ( $this->files( $path ) as $file ) {
				$this->extract_file( $file, $document );
			}
		}

		ksort( $document->entries, SORT_STRING );

		return $document;
	}

	/**
	 * Warnings gathered during extraction.
	 *
	 * @return array<int, string>
	 */
	public function warnings() : array {
		return $this->warnings;
	}

	/**
	 * Extract from one file.
	 */
	public function extract_file( string $file, PoDocument $document ) : void {
		$code = file_get_contents( $file );

		if ( false === $code ) {
			$this->warnings[] = sprintf( 'Cannot read %s.', $file );
			return;
		}

		$relative = $this->relative( $file );

		foreach ( $this->skip_paths as $skip ) {
			if ( str_starts_with( $relative, $skip ) ) {
				return;
			}
		}

		if ( str_ends_with( $file, '.js' ) ) {
			$this->extract_js( $code, $relative, $document );
		} else {
			$this->extract_php( $code, $relative, $document );
		}
	}

	/**
	 * Source files under a path.
	 *
	 * @return iterable<string>
	 */
	private function files( string $path ) : iterable {
		if ( is_file( $path ) ) {
			yield $path;
			return;
		}

		if ( ! is_dir( $path ) ) {
			$this->warnings[] = sprintf( 'Path %s does not exist.', $path );
			return;
		}

		$iterator = new RecursiveIteratorIterator(
			new RecursiveCallbackFilterIterator(
				new RecursiveDirectoryIterator( $path, FilesystemIterator::SKIP_DOTS ),
				function ( SplFileInfo $file ) : bool {
					if ( $file->isDir() ) {
						return ! in_array( $file->getFilename(), $this->skip_dirs, true );
					}

					$name = $file->getFilename();

					return ( str_ends_with( $name, '.php' ) && ! str_ends_with( $name, '.l10n.php' ) )
						|| ( str_ends_with( $name, '.js' ) && ! str_ends_with( $name, '.min.js' ) );
				}
			)
		);

		$files = [];

		foreach ( $iterator as $file ) {
			$files[] = $file->getPathname();
		}

		sort( $files );

		yield from $files;
	}

	/**
	 * Path relative to the base directory, with forward slashes.
	 */
	private function relative( string $file ) : string {
		$file = str_replace( '\\', '/', $file );
		$base = str_replace( '\\', '/', $this->base_dir );

		if ( '' !== $base && str_starts_with( $file, $base . '/' ) ) {
			return substr( $file, strlen( $base ) + 1 );
		}

		return $file;
	}

	/*
	|-----------
	| PHP
	|-----------
	*/

	/**
	 * Extract from PHP source.
	 */
	public function extract_php( string $code, string $file, PoDocument $document ) : void {
		$tokens  = token_get_all( $code );
		$count   = count( $tokens );
		$comment = null; // Last translators: comment and the line it ended on.

		for ( $i = 0; $i < $count; $i++ ) {
			$token = $tokens[ $i ];

			if ( is_array( $token ) && in_array( $token[0], [ T_COMMENT, T_DOC_COMMENT ], true ) ) {
				if ( preg_match( '/translators:\s*(.+?)\s*(?:\*\/)?$/is', $token[1], $m ) ) {
					$text    = trim( preg_replace( '/\s*\n\s*(?:\*|\/\/)?\s*/', ' ', $m[1] ) ?? $m[1] );
					$comment = [ 'translators: ' . $text, $token[2] + substr_count( $token[1], "\n" ) ];
				}
				continue;
			}

			if ( ! is_array( $token ) || ! in_array( $token[0], [ T_STRING, T_NAME_FULLY_QUALIFIED ], true ) ) {
				continue;
			}

			$function = ltrim( $token[1], '\\' );

			if ( ! isset( $this->php_functions[ $function ] ) ) {
				continue;
			}

			// Skip method calls and declarations: ->__(), ::__(), function __().
			$prev = $this->previous_significant( $tokens, $i );

			if ( is_array( $prev ) && in_array( $prev[0], [ T_OBJECT_OPERATOR, T_DOUBLE_COLON, T_FUNCTION, T_NULLSAFE_OBJECT_OPERATOR ], true ) ) {
				continue;
			}

			$j = $this->next_significant( $tokens, $i );

			if ( null === $j || '(' !== $tokens[ $j ] ) {
				continue;
			}

			$line = $token[2];
			$args = $this->php_arguments( $tokens, $j );

			$note = ( null !== $comment && $line - $comment[1] <= 2 ) ? $comment[0] : null;
			$this->add( $document, $this->php_functions[ $function ], $args, $file, $line, $note, $function );
			$comment = null;
		}
	}

	/**
	 * Index of the next non-whitespace, non-comment token.
	 */
	private function next_significant( array $tokens, int $i ) : ?int {
		for ( $k = $i + 1, $n = count( $tokens ); $k < $n; $k++ ) {
			if ( ! is_array( $tokens[ $k ] ) || ! in_array( $tokens[ $k ][0], [ T_WHITESPACE, T_COMMENT, T_DOC_COMMENT ], true ) ) {
				return $k;
			}
		}

		return null;
	}

	/**
	 * The previous non-whitespace token.
	 */
	private function previous_significant( array $tokens, int $i ) : mixed {
		for ( $k = $i - 1; $k >= 0; $k-- ) {
			if ( ! is_array( $tokens[ $k ] ) || T_WHITESPACE !== $tokens[ $k ][0] ) {
				return $tokens[ $k ];
			}
		}

		return null;
	}

	/**
	 * Read call arguments starting at the opening parenthesis. Each argument
	 * is its literal string value, or null when it is not a plain literal.
	 *
	 * @return array<int, string|null>
	 */
	private function php_arguments( array $tokens, int $open ) : array {
		$args    = [];
		$depth   = 0;
		$literal = '';
		$plain   = true;
		$empty   = true;

		for ( $k = $open, $n = count( $tokens ); $k < $n; $k++ ) {
			$t = $tokens[ $k ];

			if ( '(' === $t || '[' === $t || '{' === $t ) {
				if ( 0 < $depth++ ) {
					$plain = false;
				}
				continue;
			}

			if ( ')' === $t || ']' === $t || '}' === $t ) {
				if ( 0 === --$depth ) {
					if ( ! $empty ) {
						$args[] = $plain ? $literal : null;
					}
					break;
				}
				continue;
			}

			if ( 1 === $depth && ',' === $t ) {
				$args[]  = $plain && ! $empty ? $literal : null;
				$literal = '';
				$plain   = true;
				$empty   = true;
				continue;
			}

			if ( is_array( $t ) && in_array( $t[0], [ T_WHITESPACE, T_COMMENT, T_DOC_COMMENT ], true ) ) {
				continue;
			}

			$empty = false;

			if ( 1 !== $depth ) {
				$plain = false;
				continue;
			}

			if ( is_array( $t ) && T_CONSTANT_ENCAPSED_STRING === $t[0] ) {
				$literal .= self::php_string_value( $t[1] );
			} elseif ( '.' !== $t ) {
				$plain = false;
			}
		}

		return $args;
	}

	/**
	 * The value of a PHP string literal token.
	 */
	private static function php_string_value( string $literal ) : string {
		$quote = $literal[0];
		$body  = substr( $literal, 1, -1 );

		if ( "'" === $quote ) {
			return strtr( $body, [ "\\\\" => "\\", "\\'" => "'" ] );
		}

		return stripcslashes( strtr( $body, [ '\\$' => '$' ] ) );
	}

	/*
	|-----------
	| JavaScript
	|-----------
	*/

	/**
	 * Extract from JavaScript source.
	 *
	 * Matches the JavaScript helpers (by default `__()`, `_x()`, `_n()`,
	 * `_nx()`) whether called bare or as a property (`i18n.__()`).
	 */
	public function extract_js( string $code, string $file, PoDocument $document ) : void {
		if ( [] === $this->js_functions ) {
			return;
		}

		$names = array_keys( $this->js_functions );
		usort( $names, static fn ( string $a, string $b ) : int => strlen( $b ) <=> strlen( $a ) );

		$pattern = '/(?<![\w$])(' . implode( '|', array_map( static fn ( string $n ) : string => preg_quote( $n, '/' ), $names ) ) . ')\s*\(/';
		$source  = $code;
		$code    = self::strip_js_comments( $code );

		if ( ! preg_match_all( $pattern, $code, $matches, PREG_OFFSET_CAPTURE ) ) {
			return;
		}

		foreach ( $matches[1] as $index => [ $name, $offset ] ) {
			// Skip definitions such as `function __(` or `__: function (`.
			$before = substr( $code, max( 0, $offset - 12 ), min( 12, $offset ) );

			if ( preg_match( '/function\s*$/', $before ) ) {
				continue;
			}

			$open = $matches[0][ $index ][1] + strlen( $matches[0][ $index ][0] ) - 1;
			$line = substr_count( $code, "\n", 0, $offset ) + 1;
			$args = $this->js_arguments( $code, $open );

			$note = null;
			$head = substr( $source, max( 0, $offset - 300 ), min( 300, $offset ) );

			if ( preg_match( '/(?:\/\/|\/\*)\s*translators:\s*([^\n]*?)\s*(?:\*\/)?\s*\n[^\n]*$/i', $head, $m ) ) {
				$note = 'translators: ' . $m[1];
			}

			$this->add( $document, $this->js_functions[ $name ], $args, $file, $line, $note, $name );
		}
	}

	/**
	 * Blank out JS comments (keeping offsets and line numbers) so examples
	 * in documentation are not extracted.
	 */
	private static function strip_js_comments( string $code ) : string {
		$out    = $code;
		$length = strlen( $code );
		$quote  = null;

		for ( $i = 0; $i < $length; $i++ ) {
			$c = $code[ $i ];

			if ( null !== $quote ) {
				if ( '\\' === $c ) {
					++$i;
				} elseif ( $c === $quote ) {
					$quote = null;
				}
				continue;
			}

			if ( '"' === $c || "'" === $c || '`' === $c ) {
				$quote = $c;
				continue;
			}

			if ( '/' !== $c || $i + 1 >= $length ) {
				continue;
			}

			$next = $code[ $i + 1 ];

			if ( '/' === $next ) {
				$end = strpos( $code, "\n", $i );
				$end = false === $end ? $length : $end;
			} elseif ( '*' === $next ) {
				$end = strpos( $code, '*/', $i + 2 );
				$end = false === $end ? $length : $end + 2;
			} else {
				continue;
			}

			for ( $k = $i; $k < $end; $k++ ) {
				if ( "\n" !== $code[ $k ] ) {
					$out[ $k ] = ' ';
				}
			}

			$i = $end - 1;
		}

		return $out;
	}

	/**
	 * Read JS call arguments: literal strings (and `'a' + 'b'`) or null.
	 *
	 * @return array<int, string|null>
	 */
	private function js_arguments( string $code, int $open ) : array {
		$args    = [];
		$depth   = 0;
		$literal = '';
		$plain   = true;
		$empty   = true;
		$length  = strlen( $code );

		for ( $k = $open; $k < $length; $k++ ) {
			$c = $code[ $k ];

			if ( '"' === $c || "'" === $c || '`' === $c ) {
				$end = $k + 1;

				while ( $end < $length && $code[ $end ] !== $c ) {
					$end += '\\' === $code[ $end ] ? 2 : 1;
				}

				$raw   = substr( $code, $k + 1, $end - $k - 1 );
				$empty = false;

				if ( 1 === $depth && ! ( '`' === $c && str_contains( $raw, '${' ) ) ) {
					$literal .= self::js_string_value( $raw );
				} else {
					$plain = false;
				}

				$k = $end;
				continue;
			}

			if ( '(' === $c || '[' === $c || '{' === $c ) {
				if ( 0 < $depth++ ) {
					$plain = false;
					$empty = false;
				}
				continue;
			}

			if ( ')' === $c || ']' === $c || '}' === $c ) {
				if ( 0 === --$depth ) {
					if ( ! $empty ) {
						$args[] = $plain ? $literal : null;
					}
					break;
				}
				continue;
			}

			if ( 1 === $depth && ',' === $c ) {
				$args[]  = $plain && ! $empty ? $literal : null;
				$literal = '';
				$plain   = true;
				$empty   = true;
				continue;
			}

			if ( ctype_space( $c ) || ( 1 === $depth && '+' === $c ) ) {
				continue;
			}

			$empty = false;
			$plain = false;
		}

		return $args;
	}

	/**
	 * Decode the body of a JS string literal.
	 */
	private static function js_string_value( string $raw ) : string {
		$raw = preg_replace_callback(
			'/\\\\u(?:\{([0-9a-fA-F]{1,6})\}|([0-9a-fA-F]{4}))/',
			static fn ( array $m ) : string => self::utf8_chr( (int) hexdec( '' !== $m[1] ? $m[1] : $m[2] ) ),
			$raw
		) ?? $raw;

		return stripcslashes( $raw );
	}

	/**
	 * Encode a Unicode code point as UTF-8 (no mbstring needed). Surrogates
	 * and values out of range become U+FFFD.
	 */
	private static function utf8_chr( int $cp ) : string {
		if ( $cp < 0x80 ) {
			return chr( $cp );
		}

		if ( $cp < 0x800 ) {
			return chr( 0xC0 | ( $cp >> 6 ) ) . chr( 0x80 | ( $cp & 0x3F ) );
		}

		if ( ( $cp >= 0xD800 && $cp <= 0xDFFF ) || $cp > 0x10FFFF ) {
			return "\u{FFFD}";
		}

		if ( $cp < 0x10000 ) {
			return chr( 0xE0 | ( $cp >> 12 ) ) . chr( 0x80 | ( ( $cp >> 6 ) & 0x3F ) ) . chr( 0x80 | ( $cp & 0x3F ) );
		}

		return chr( 0xF0 | ( $cp >> 18 ) ) . chr( 0x80 | ( ( $cp >> 12 ) & 0x3F ) ) . chr( 0x80 | ( ( $cp >> 6 ) & 0x3F ) ) . chr( 0x80 | ( $cp & 0x3F ) );
	}

	/*
	|-----------
	| Shared
	|-----------
	*/

	/**
	 * Add a call's strings to the document.
	 *
	 * @param array<int, string|null> $roles
	 * @param array<int, string|null> $args
	 */
	private function add( PoDocument $document, array $roles, array $args, string $file, int $line, ?string $note, string $function ) : void {
		$values = [];

		foreach ( $roles as $index => $role ) {
			if ( null !== $role ) {
				$values[ $role ] = array_key_exists( $index, $args ) ? $args[ $index ] : false; // false: not given.
			}
		}

		$domain = $values['domain'] ?? false;

		if ( null === $domain ) {
			return; // Variable domain: cannot tell; skip.
		}

		$domain = ( false === $domain || 'default' === $domain || '' === $domain ) ? $this->default_domain : $domain;

		if ( $domain !== $this->domain ) {
			return;
		}

		foreach ( [ 'text', 'plural', 'context' ] as $role ) {
			if ( array_key_exists( $role, $values ) && null === $values[ $role ] ) {
				$this->warnings[] = sprintf( '%s:%d: %s() is called with a non-literal %s, so it cannot be translated.', $file, $line, $function, $role );
				return;
			}
		}

		$text = $values['text'] ?? false;

		if ( false === $text || '' === $text ) {
			return;
		}

		$plural  = isset( $values['plural'] ) && false !== $values['plural'] ? $values['plural'] : null;
		$context = isset( $values['context'] ) && false !== $values['context'] ? $values['context'] : null;

		$entry = new PoEntry(
			msgid: $text,
			context: $context,
			plural: $plural,
			references: [ $file . ':' . $line ],
			extracted_comments: null === $note ? [] : [ $note ],
		);

		if ( preg_match( '/%(?:\d+\$)?[-+ 0#]*\d*(?:\.\d+)?[bcdeEfFgGosuxX]/', $text . (string) $plural ) ) {
			$entry->add_flag( str_ends_with( $file, '.js' ) ? 'javascript-format' : 'php-format' );
		}

		$document->add( $entry );
	}
}

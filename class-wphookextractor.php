<?php
/**
 * WordPress Hook Extractor
 *
 * @package WpHookExtractor
 */

/**
 * Extracts WordPress hooks from PHP files and generates documentation.
 */
class WpHookExtractor {

	/**
	 * Configuration options.
	 *
	 * @var array
	 */
	protected $config;

	/**
	 * Warnings collected during extraction.
	 *
	 * @var array
	 */
	protected $warnings = array();

	/**
	 * Constructor.
	 *
	 * @param array $config Configuration options.
	 */
	public function __construct( $config = array() ) {
		$this->config = array_merge(
			array(
				'exclude_dirs'       => array( 'vendor' ),
				'ignore_filter'      => array(),
				'ignore_regex'       => false,
				'section'            => 'file',
				'namespace'          => '',
				'example_style'      => 'default',
				'autoexample_phpdoc' => true,
				'github_wiki'        => true,
			),
			$config
		);
	}

	/**
	 * Gets a configuration value.
	 *
	 * @param string $key Configuration key.
	 * @return mixed Configuration value.
	 */
	public function get_config_value( $key ) {
		return $this->config[ $key ] ?? null;
	}

	/**
	 * Extracts hooks from a PHP file.
	 *
	 * @param string $file_path    Path to the PHP file.
	 * @param string $relative_dir Relative directory path.
	 * @return array Extracted hooks.
	 */
	public function extract_hooks_from_file( $file_path, $relative_dir = '' ) {
		$tokens   = \token_get_all( file_get_contents( $file_path ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		$hooks    = array();
		$main_dir = $relative_dir ? strtok( $relative_dir, '/' ) : basename( $file_path );

		foreach ( $tokens as $i => $token ) {
			if ( ! is_array( $token ) || ! isset( $token[1] ) ) {
				continue;
			}
			$hook_function = ltrim( $token[1], '\\' );
			if ( ! in_array( $hook_function, array( 'apply_filters', 'do_action', 'apply_filters_deprecated', 'do_action_deprecated' ), true ) ) {
				continue;
			}

			$comment                 = '';
			$hook                    = false;
			$l                       = max( 0, $i - 50 );
			$found_significant_token = false;
			$block_comment_line      = false;
			for ( $j = $i; $j > $l; $j-- ) {
				if ( ! is_array( $tokens[ $j ] ) ) {
					continue;
				}

				// Check for significant tokens that would indicate the comment is not immediately before the hook.
				if ( in_array( $tokens[ $j ][0], array( T_FUNCTION, T_CLASS, T_INTERFACE, T_TRAIT ), true ) ) {
					$found_significant_token = true;
					break;
				}

				if ( T_DOC_COMMENT === $tokens[ $j ][0] ) {
					// Only use the comment if we haven't found any significant tokens between it and the hook.
					if ( ! $found_significant_token ) {
						$comment = $tokens[ $j ][1];
					}
					break;
				}

				if ( T_COMMENT === $tokens[ $j ][0] && str_starts_with( $tokens[ $j ][1], '/*' ) ) {
					if ( ! $found_significant_token ) {
						$block_comment_line = $tokens[ $j ][2];
					}
					break;
				}
			}

			$deprecation_info = array();
			$is_deprecated    = in_array( $hook_function, array( 'apply_filters_deprecated', 'do_action_deprecated' ), true );

			for ( $j = $i + 1; $j < $i + 20; $j++ ) {
				if ( ! isset( $tokens[ $j ] ) ) {
					break;
				}

				if ( is_array( $tokens[ $j ] ) && T_CONSTANT_ENCAPSED_STRING === $tokens[ $j ][0] ) {
					$hook = trim( $tokens[ $j ][1], '"\'' );

					// Check if this is followed by concatenation.
					$dynamic_parts = $this->extract_dynamic_parts( $tokens, $j + 1 );

					// If we found dynamic parts, append them to the hook name.
					if ( ! empty( $dynamic_parts ) ) {
						foreach ( $dynamic_parts as $part ) {
							$hook .= '{' . $part . '}';
						}
					}

					// Extract deprecation information if this is a deprecated hook.
					if ( $is_deprecated ) {
						$deprecation_info = $this->extract_deprecation_info( $tokens, $j );
					}

					break;
				}
			}

			if ( $hook && $block_comment_line && ! $comment ) {
				$this->warnings[] = sprintf(
					'%s:%d: Hook %s has a /* block comment instead of a /** PHPDoc comment and will not be documented.',
					$file_path,
					$block_comment_line,
					$hook
				);
			}

			if (
				$hook
				&& ! in_array( $hook, $this->config['ignore_filter'], true )
				&& ( ! $this->config['ignore_regex'] || ! preg_match( $this->config['ignore_regex'], $hook ) )
			) {
				if ( ! isset( $hooks[ $hook ] ) ) {
					$hook_data = array(
						'files'   => array(),
						'section' => 'dir' === $this->config['section'] ? $main_dir : basename( $file_path ),
						'type'    => $is_deprecated ? str_replace( '_deprecated', '', $hook_function ) : $hook_function,
						'params'  => array(),
						'comment' => '',
					);

					// Add deprecation information if applicable.
					if ( $is_deprecated ) {
						$hook_data['deprecated'] = true;
						if ( ! empty( $deprecation_info['version'] ) ) {
							$hook_data['deprecated_version'] = $deprecation_info['version'];
						}
						if ( ! empty( $deprecation_info['replacement'] ) ) {
							$hook_data['replacement'] = $deprecation_info['replacement'];
						}
					}

					$hooks[ $hook ] = $hook_data;
				}

				$ret                                  = $this->extract_vars( $hooks[ $hook ]['params'], $tokens, $i );
				$file_key                             = $relative_dir ? $relative_dir . '/' . basename( $file_path ) . ':' . $token[2] : basename( $file_path ) . ':' . $token[2];
				$hooks[ $hook ]['files'][ $file_key ] = $ret[1];
				$hooks[ $hook ]['params']             = $ret[0];

				// Merge deprecation info if this is a new deprecated hook and we already have the hook.
				if ( $is_deprecated && ! isset( $hooks[ $hook ]['deprecated'] ) ) {
					$hooks[ $hook ]['deprecated'] = true;
					if ( ! empty( $deprecation_info['version'] ) ) {
						$hooks[ $hook ]['deprecated_version'] = $deprecation_info['version'];
					}
					if ( ! empty( $deprecation_info['replacement'] ) ) {
						$hooks[ $hook ]['replacement'] = $deprecation_info['replacement'];
					}
				}

				$actual_param_count = count( $hooks[ $hook ]['params'] );
				$hooks[ $hook ]     = array_merge( $hooks[ $hook ], $this->parse_docblock( $comment, $hooks[ $hook ]['params'] ) );

				if ( $comment ) {
					$docblock_param_count = preg_match_all( '/^\s*\*\s*@param\b/m', $comment );
					$hook_comment         = $hooks[ $hook ]['comment'] ?? '';

					if ( 0 === $docblock_param_count && empty( $hook_comment ) ) {
						$this->warnings[] = sprintf(
							'%s:%d: Hook %s has an empty /** docblock (no description, no @param tags).',
							$file_path,
							$token[2],
							$hook
						);
					} elseif ( $actual_param_count > 0 && $docblock_param_count !== $actual_param_count ) {
						$this->warnings[] = sprintf(
							'%s:%d: Hook %s has %d @param tag(s) in its docblock but %d parameter(s).',
							$file_path,
							$token[2],
							$hook,
							$docblock_param_count,
							$actual_param_count
						);
					}

					if ( $docblock_param_count > 0 && empty( $hook_comment ) ) {
						$this->warnings[] = sprintf(
							'%s:%d: Hook %s has @param tags but no description/title.',
							$file_path,
							$token[2],
							$hook
						);
					}

					if ( ! empty( $hook_comment ) ) {
						$first_newline = strpos( $hook_comment, "\n" );
						if ( false !== $first_newline && ( "\n" !== ( $hook_comment[ $first_newline + 1 ] ?? '' ) ) ) {
							$this->warnings[] = sprintf(
								'%s:%d: Hook %s title is not separated from the description by a blank line.',
								$file_path,
								$token[2],
								$hook
							);
						}
					}

					if ( ! empty( $hooks[ $hook ]['examples'] ) ) {
						foreach ( $hooks[ $hook ]['examples'] as $example ) {
							if ( substr_count( $example['content'], '```' ) < 2 ) {
								$this->warnings[] = sprintf(
									'%s:%d: Hook %s has a malformed example (missing opening or closing ```php code fence).',
									$file_path,
									$token[2],
									$hook
								);
								break;
							}
						}
					}
				}
			}
		}

		return $hooks;
	}

	/**
	 * Extracts variable names from hook parameters.
	 *
	 * @param array $params Existing parameters.
	 * @param array $tokens All tokens from the file.
	 * @param int   $i      Current token index.
	 * @return array Parameters and signature.
	 */
	public function extract_vars( $params, $tokens, $i ) {
		$call      = $this->extract_call_arguments( $tokens, $i, 100 );
		$vars      = $call['args'];
		$signature = $call['signature'];
		array_shift( $vars );
		foreach ( $vars as $k => $var ) {
			if ( isset( $params[ $k ] ) ) {
				if ( ! in_array( $var, $params[ $k ], true ) ) {
					$params[ $k ][] = $var;
				}
			} else {
				$params[ $k ] = array( $var );
			}
		}
		return array( $params, $signature );
	}

	/**
	 * Extracts top-level arguments from a function call.
	 *
	 * @param array $tokens All tokens from the file.
	 * @param int   $i      Current token index.
	 * @param int   $search_window Maximum number of tokens to search.
	 * @return array Arguments and signature.
	 */
	protected function extract_call_arguments( $tokens, $i, $search_window = 300 ) {
		$parens        = array();
		$arg           = 0;
		$args          = array( '' );
		$signature     = $tokens[ $i ][1];
		$started       = false;

		for ( $j = $i + 1; $j < $i + $search_window; $j++ ) {
			if ( ! isset( $tokens[ $j ] ) ) {
				break;
			}
			$token = $tokens[ $j ];
			if ( is_string( $token ) ) {
				$open_paren = false;
				$signature .= $token;
				switch ( $token ) {
					case '[':
					case '(':
					case '{':
						if ( ! $started && '(' === $token ) {
							$started  = true;
							$parens[] = $token;
							break;
						}
						$args[ $arg ] .= $token;
						$parens[]      = $token;
						break;
					case ')':
						$open_paren = '(';
						// Intentional fallthrough.
					case ']':
						if ( ! $open_paren ) {
							$open_paren = '[';
						}
						// Intentional fallthrough.
					case '}':
						if ( ! $open_paren ) {
							$open_paren = '{';
						}
						$args[ $arg ] .= $token;

						if ( end( $parens ) === $open_paren ) {
							array_pop( $parens );
						}
						if ( empty( $parens ) ) {
							$args[ $arg ] = substr( $args[ $arg ], 0, -1 );
							break 2;
						}
						break;
					case ',':
						if ( count( $parens ) === 1 ) {
							++$arg;
							$args[ $arg ] = '';
						} else {
							$args[ $arg ] .= $token;
						}
						break;
					default:
						$args[ $arg ] .= $token;
						break;
				}
			} elseif ( is_array( $token ) ) {
				$signature .= $token[1];
				if ( T_WHITESPACE !== $token[0] ) {
					$args[ $arg ] .= $token[1];
				}
			}
		}

		if ( $j === $i + $search_window ) {
			$signature = rtrim( $signature ) . PHP_EOL . '// ...';
		}

		return array(
			'args'      => $args,
			'signature' => $signature,
		);
	}

	/**
	 * Parses static key/value pairs from an array expression.
	 *
	 * @param string $expression Array expression.
	 * @return array Parsed values and raw expressions.
	 */
	protected function parse_static_array_expression( $expression ) {
		$values = array();
		$raw    = array();
		$body   = $this->strip_array_wrapper( trim( $expression ) );

		foreach ( $this->split_top_level( $body, ',' ) as $item ) {
			$parts = $this->split_top_level( $item, '=>' );
			if ( 1 === count( $parts ) ) {
				$raw[] = trim( $item );
				$values[] = $this->extract_static_value( $item );
				continue;
			}
			if ( 2 !== count( $parts ) ) {
				continue;
			}

			$key            = trim( trim( $parts[0] ), '"\'' );
			$value          = trim( $parts[1] );
			$raw[ $key ]    = $value;
			$values[ $key ] = $this->extract_static_value( $value );
		}

		return array(
			'values' => $values,
			'raw'    => $raw,
		);
	}

	/**
	 * Strips the outer array syntax from an expression.
	 *
	 * @param string $expression Array expression.
	 * @return string Array body.
	 */
	protected function strip_array_wrapper( $expression ) {
		if ( preg_match( '/^array\((.*)\)$/s', $expression, $matches ) ) {
			return $matches[1];
		}
		if ( '[' === substr( $expression, 0, 1 ) && ']' === substr( $expression, -1 ) ) {
			return substr( $expression, 1, -1 );
		}

		return $expression;
	}

	/**
	 * Splits an expression by a delimiter at top level only.
	 *
	 * @param string $expression Expression to split.
	 * @param string $delimiter  Delimiter.
	 * @return array Split parts.
	 */
	protected function split_top_level( $expression, $delimiter ) {
		$parts         = array();
		$current       = '';
		$depth         = 0;
		$quote         = '';
		$delimiter_len = strlen( $delimiter );
		$len           = strlen( $expression );

		for ( $i = 0; $i < $len; $i++ ) {
			$char = $expression[ $i ];

			if ( $quote ) {
				$current .= $char;
				if ( '\\' === $char && $i + 1 < $len ) {
					++$i;
					$current .= $expression[ $i ];
					continue;
				}
				if ( $char === $quote ) {
					$quote = '';
				}
				continue;
			}

			if ( '"' === $char || "'" === $char ) {
				$quote    = $char;
				$current .= $char;
				continue;
			}

			if ( in_array( $char, array( '(', '[', '{' ), true ) ) {
				++$depth;
			} elseif ( in_array( $char, array( ')', ']', '}' ), true ) ) {
				--$depth;
			}

			if ( 0 === $depth && substr( $expression, $i, $delimiter_len ) === $delimiter ) {
				$parts[] = trim( $current );
				$current = '';
				$i      += $delimiter_len - 1;
				continue;
			}

			$current .= $char;
		}

		if ( '' !== trim( $current ) ) {
			$parts[] = trim( $current );
		}

		return $parts;
	}

	/**
	 * Extracts a simple display value from a PHP expression.
	 *
	 * @param string $expression PHP expression.
	 * @return mixed Static value or original expression.
	 */
	protected function extract_static_value( $expression ) {
		$expression = trim( $expression );

		if ( strlen( $expression ) - strlen( trim( $expression, '"\'' ) ) === 2 ) {
			return trim( $expression, '"\'' );
		}
		if ( preg_match( '/^__\(\s*([\'"][^\'"]+[\'"])/', $expression, $matches ) ) {
			return trim( $matches[1], '"\'' );
		}
		if ( in_array( $expression, array( 'true', 'false' ), true ) ) {
			return 'true' === $expression;
		}
		if ( 'null' === $expression ) {
			return null;
		}
		if ( is_numeric( $expression ) ) {
			return 0 + $expression;
		}
		if ( preg_match( '/^array_merge\((.*)\)$/s', $expression, $matches ) ) {
			$merged = array();
			foreach ( $this->split_top_level( $matches[1], ',' ) as $argument ) {
				$value = $this->extract_static_value( $argument );
				if ( ! is_array( $value ) ) {
					return $expression;
				}
				$merged = array_merge( $merged, $value );
			}
			return $merged;
		}
		if ( preg_match( '/^(array\(|\[)/', $expression ) ) {
			return $this->parse_static_array_expression( $expression )['values'];
		}

		return $expression;
	}

	/**
	 * Parses a docblock comment and extracts tags.
	 *
	 * @param string $raw_comment The raw docblock comment.
	 * @param array  $params      Existing parameters.
	 * @return array Parsed tags from the docblock.
	 */
	protected function parse_docblock( $raw_comment, $params ) {
		if ( preg_match( '#^([ \t]*\*\s*|//\s*)?Documented (in|at) #m', $raw_comment ) ) {
			return array();
		}
		// Adapted from https://github.com/kamermans/docblock-reflection.
		$tags    = array();
		$lines   = array_filter( explode( PHP_EOL, trim( $raw_comment ) ) );
		$matches = null;
		$comment = '';

		switch ( count( $lines ) ) {
			case 1:
				// Handle single-line docblock.
				if ( ! preg_match( '#\\/\\*\\*([^*]*)\\*\\/#', $lines[0], $matches ) ) {
					return array(
						'comment' => trim( ltrim( $lines[0], "/ \t" ) ),
					);
				}
				$lines[0] = \substr( $lines[0], 3, -2 );
				break;

			case 0:
			case 2:
				return array();

			default:
				// Handle multi-line docblock.
				array_shift( $lines );
				array_pop( $lines );
				break;
		}
		$inside_code        = false;
		$inside_param_block = false;
		$current_example    = null;
		$example_content    = '';
		$code_block_indent  = null;

		foreach ( $lines as $line ) {
			// Check for code block markers.
			if ( false !== strpos( $line, '```' ) ) {
				$inside_code = ! $inside_code;
				if ( $inside_code ) {
					// Starting a code block - reset indentation tracking.
					$code_block_indent = null;
				} else {
					// Ending a code block - reset indentation tracking.
					$code_block_indent = null;
				}
			}

			if ( $inside_code ) {
				// For code blocks, preserve relative indentation.
				$line = preg_replace( '#^[ \t]*\*[ ]?#', '', $line );

				// Determine base indentation from first non-empty line in code block.
				if ( null === $code_block_indent && trim( $line ) !== '' ) {
					// Find the leading whitespace of this line.
					preg_match( '#^(\s*)#', $line, $matches );
					$code_block_indent = $matches[1];
				}

				// Remove the base indentation from all lines to normalize.
				if ( null !== $code_block_indent && strpos( $line, $code_block_indent ) === 0 ) {
					$line = substr( $line, strlen( $code_block_indent ) );
				}
			} else {
				// For non-code content, strip all leading whitespace as before.
				$line = preg_replace( '#^[ \t]*\*\s*#m', '', $line );
			}

			if ( preg_match( '#^Documented (in|at) #', $line ) ) {
				return array();
			}

			// Handle both @example tags and "Example:" patterns.
			if ( preg_match( '#^@example(.*)#', $line, $matches ) || preg_match( '#^Example:?(\s*)$#', $line, $matches ) ) {
				// If we were already collecting an example, save it first.
				if ( null !== $current_example ) {
					if ( ! isset( $tags['examples'] ) ) {
						$tags['examples'] = array();
					}
					$tags['examples'][] = array(
						'title'   => $current_example,
						'content' => trim( $example_content ),
					);
				}

				// Start collecting new example.
				$current_example = trim( $matches[1] );
				$example_content = '';
				continue;
			}

			// If we're currently collecting an example and hit another @ tag, finish the example.
			if ( null !== $current_example && preg_match( '#^@([^ ]+)#', $line ) ) {
				if ( ! isset( $tags['examples'] ) ) {
					$tags['examples'] = array();
				}
				$tags['examples'][] = array(
					'title'   => $current_example,
					'content' => trim( $example_content ),
				);
				$current_example    = null;
				$example_content    = '';
				// Continue processing this line as a regular tag.
			}

			// If we're collecting example content, add this line to it.
			if ( null !== $current_example ) {
				$example_content .= "$line\n";
				continue;
			}

			// Handle lines inside @param array blocks (WordPress array parameter syntax).
			if ( $inside_param_block ) {
				// Check for closing brace.
				if ( preg_match( '#^\s*\}\s*$#', $line ) ) {
					$inside_param_block = false;
					continue;
				}
				// Parse @type tags inside the block, skip other content.
				if ( ! preg_match( '#^@#', $line ) ) {
					continue;
				}
			}

			if ( preg_match( '#@(param)(.*)#', $line, $matches ) ) {
				$tag_value = \trim( $matches[2] );

				// Check if this starts an array parameter block (ends with {).
				if ( preg_match( '#\{\s*$#', $tag_value ) ) {
					$inside_param_block = true;
				}

				// If this tag was already parsed, make its value an array.
				if ( isset( $tags['params'] ) ) {
					$tags['params'][] = array( $tag_value );
				} else {
					$tags['params'] = array( array( $tag_value ) );
				}
				continue;
			}
			if ( preg_match( '#@([^ ]+)(.*)#', $line, $matches ) ) {
				$tag_name  = $matches[1] . 's';
				$tag_value = \trim( $matches[2] );
				if ( ! $tag_value ) {
					continue;
				}
				// If this tag was already parsed, make its value an array.
				if ( isset( $tags[ $tag_name ] ) ) {
					// Convert to array format if not already (first occurrence was stored as string).
					if ( ! is_array( $tags[ $tag_name ] ) ) {
						$tags[ $tag_name ] = array( array( $tags[ $tag_name ] ) );
					}
					$tags[ $tag_name ][] = array( $tag_value );
				} else {
					$tags[ $tag_name ] = $tag_value;
				}
				continue;
			}

			$comment .= "$line\n";
		}

		// Handle any remaining example at the end.
		if ( null !== $current_example ) {
			if ( ! isset( $tags['examples'] ) ) {
				$tags['examples'] = array();
			}
			$tags['examples'][] = array(
				'title'   => $current_example,
				'content' => trim( $example_content ),
			);
		}
		if ( ! isset( $tags['params'] ) ) {
			$tags['params'] = array();
		}
		foreach ( $params as $k => $param ) {
			if ( ! isset( $tags['params'][ $k ] ) ) {
				$tags['params'][ $k ] = $param;
			} elseif ( ! in_array( $tags['params'][ $k ], $param, true ) ) {
				$tags['params'][ $k ] = array_merge( $tags['params'][ $k ], $param );
			}
		}

		$ret = array_filter(
			array_merge(
				$tags,
				array(
					'comment' => trim( $comment ),
				)
			)
		);
		if ( empty( $ret ) ) {
			return array();
		}

		return $ret;
	}

	/**
	 * Merges hooks from a file into the main hooks array.
	 *
	 * @param array $hooks      Existing hooks.
	 * @param array $file_hooks Hooks from the current file.
	 * @return array Merged hooks.
	 */
	public function merge_file_hooks( $hooks, $file_hooks ) {
		// Merge results with existing hooks.
		foreach ( $file_hooks as $hook => $data ) {
			if ( ! isset( $hooks[ $hook ] ) ) {
				$hooks[ $hook ] = $data;
			} else {
				$hooks[ $hook ]['files'] = array_merge( $hooks[ $hook ]['files'], $data['files'] );

				// Merge parameters to show the maximum number across all files.
				$merged_params = $hooks[ $hook ]['params'];
				foreach ( $data['params'] as $index => $vars ) {
					if ( isset( $merged_params[ $index ] ) ) {
						// Merge variables for existing parameter index.
						$merged_params[ $index ] = array_merge( $merged_params[ $index ], $vars );
						$merged_params[ $index ] = array_unique( $merged_params[ $index ] );
					} else {
						// Add new parameter index.
						$merged_params[ $index ] = $vars;
					}
				}
				$hooks[ $hook ]['params'] = $merged_params;

				if ( ! empty( $data['comment'] ) ) {
					$hooks[ $hook ]['comment'] = $data['comment'];
				}
			}
		}

		return $hooks;
	}

	/**
	 * Returns warnings collected during extraction.
	 *
	 * @return array List of warning strings.
	 */
	public function get_warnings() {
		return $this->warnings;
	}

	/**
	 * Scans a directory recursively for PHP files and extracts hooks.
	 *
	 * @param string $base_path Base directory path to scan.
	 * @return array All extracted hooks.
	 */
	public function scan_directory( $base_path ) {
		$files = new RecursiveIteratorIterator(
			new RecursiveDirectoryIterator( $base_path ),
			RecursiveIteratorIterator::LEAVES_ONLY
		);
		$b     = strlen( $base_path ) + 1;
		$hooks = array();
		foreach ( $files as $file ) {
			if ( $file->getExtension() !== 'php' ) {
				continue;
			}
			$dir      = substr( $file->getPath(), $b );
			$main_dir = strtok( $dir, '/' );
			if ( '.' === substr( $main_dir, 0, 1 ) || '.' === substr( $file->getFilename(), 0, 1 ) ) {
				continue;
			}
			if ( in_array( basename( $main_dir ), $this->config['exclude_dirs'], true ) ) {
				continue;
			}

			$file_hooks = $this->extract_hooks_from_file( $file->getPathname(), $dir );
			$hooks      = $this->merge_file_hooks( $hooks, $file_hooks );
		}

		uksort(
			$hooks,
			function ( $a, $b ) use ( $hooks ) {
				if ( $hooks[ $a ]['section'] === $hooks[ $b ]['section'] ) {
					return $a < $b ? -1 : 1;
				}
				return $hooks[ $a ]['section'] < $hooks[ $b ]['section'] ? -1 : 1;
			}
		);

		return $hooks;
	}

	/**
	 * Generates documentation files from extracted hooks.
	 *
	 * @param array  $hooks           Extracted hooks.
	 * @param string $docs_path       Path to write documentation.
	 * @param string $github_blob_url Base URL for GitHub blob links.
	 */
	public function generate_documentation( $hooks, $docs_path, $github_blob_url ) {
		$documentation = $this->create_documentation_content( $hooks, $github_blob_url );
		$this->write_documentation( $documentation, $docs_path );
	}

	/**
	 * Creates documentation content from extracted hooks.
	 *
	 * @param array  $hooks           Extracted hooks.
	 * @param string $github_blob_url Base URL for GitHub blob links.
	 * @return array Documentation content with index and hook pages.
	 */
	public function create_documentation_content( $hooks, $github_blob_url ) {
		$index     = '';
		$section   = '';
		$hook_docs = array();
		$page_map  = array();

		foreach ( $hooks as $hook => $data ) {
			$page_name = $this->get_documentation_page_name( $hook, $data );
			$page_map[ $hook ] = $page_name;
			if ( $section !== $data['section'] ) {
				$section = $data['section'];
				$index  .= PHP_EOL . '## ' . $section . PHP_EOL . PHP_EOL;
			}
			$sections = array();

			if ( ! $this->config['github_wiki'] ) {
				$sections['headline'] = "# $hook\n\n";
			}

			$link_ext = $this->config['github_wiki'] ? '' : '.md';

			if ( 'wp_register_ability' === $data['type'] ) {
				$sections['headline'] = "# $hook\n\n";
				$data['ability_name'] = $hook;
				$index .= "- [`$hook`]($page_name$link_ext)";
				if ( ! empty( $data['comment'] ) ) {
					$index .= ' ' . strtok( $data['comment'], PHP_EOL );
				}
				$index .= PHP_EOL;

				if ( ! empty( $data['comment'] ) ) {
					$sections['description'] = PHP_EOL . $data['comment'] . PHP_EOL . PHP_EOL;
				}

				$hook_docs[ $hook ] = array_merge(
					$sections,
					$this->create_ability_documentation_sections( $data, $github_blob_url, $link_ext )
				);
				continue;
			}

			// Add deprecation warning if this is a deprecated hook.
			if ( ! empty( $data['deprecated'] ) ) {
				$deprecation_warning = "> **DEPRECATED**\n";
				if ( ! empty( $data['deprecated_version'] ) ) {
					$deprecation_warning .= '> This hook was deprecated in version ' . $data['deprecated_version'] . ".\n";
				}
				if ( ! empty( $data['replacement'] ) ) {
					// Check if replacement looks like a hook name or a message.
					if ( strpos( $data['replacement'], ' ' ) === false && ! strpos( $data['replacement'], '.' ) ) {
						$deprecation_warning .= '> Use `' . $data['replacement'] . "` instead.\n";
					} else {
						$deprecation_warning .= '> ' . $data['replacement'] . "\n";
					}
				}
				$deprecation_warning    .= "\n";
				$sections['deprecation'] = $deprecation_warning;
			}

			$has_example = false;
			if ( ! empty( $data['deprecated'] ) ) {
				$index .= "- [~~`$hook`~~]($page_name$link_ext) **DEPRECATED**";
				if ( ! empty( $data['replacement'] ) ) {
					// Check if replacement looks like a hook name or a message.
					if ( strpos( $data['replacement'], ' ' ) === false && ! strpos( $data['replacement'], '.' ) ) {
						$index .= ' Use `' . $data['replacement'] . '` instead';
					} else {
						$index .= ' ' . $data['replacement'];
					}
				}
			} else {
				$index .= "- [`$hook`]($page_name$link_ext)";
				if ( ! empty( $data['comment'] ) ) {
					$index .= ' ' . strtok( $data['comment'], PHP_EOL );
				}
			}

			if ( ! empty( $data['comment'] ) ) {
				$sections['description'] = PHP_EOL . $data['comment'] . PHP_EOL . PHP_EOL;
			}

			// Handle examples (both @example tags and Example: patterns).
			if ( ! empty( $data['examples'] ) ) {
				$has_example     = true;
				$example_content = '';
				foreach ( $data['examples'] as $example ) {
					$example_content .= '## Example' . PHP_EOL . PHP_EOL;
					if ( ! empty( $example['title'] ) ) {
						$example_content .= $example['title'] . PHP_EOL . PHP_EOL;
					}
					$example_content .= $example['content'] . PHP_EOL . PHP_EOL;
				}
				$sections['example'] = $example_content;
			}

			$index .= PHP_EOL;

			// Determine hook type regardless of parameters.
			if ( 'do_action' === $data['type'] ) {
				$hook_type     = 'action';
				$hook_function = 'add_action';
			} else {
				$hook_type     = 'filter';
				$hook_function = 'add_filter';
			}

			$count                  = 0;
			$signature_params       = array();
			$consistent_param_count = 0;

			if ( ! empty( $data['params'] ) ) {
				$params = "## Parameters\n";

				$file_count = count( $data['files'] );
				foreach ( $data['params'] as $i => $vars ) {
					$usage_count = 0;
					foreach ( $data['files'] as $file_signature ) {
						$parts = explode( "'" . $hook . "'", $file_signature );
						if ( count( $parts ) > 1 ) {
							$param_part       = $parts[1];
							$comma_count      = substr_count( $param_part, ',' );
							$file_param_count = $comma_count;
							if ( $i < $file_param_count ) {
								++$usage_count;
							}
						}
					}

					if ( $usage_count === $file_count ) {
						$consistent_param_count = $i + 1;
					}
				}

				foreach ( $data['params'] as $i => $vars ) {
					$param = false;
					foreach ( $vars as $k => $var ) {
						if ( preg_match( '/^(_[ex_]|array)\(/', $var ) ) {
							continue;
						}

						if ( false !== strpos( $var, ' ' ) && false === strpos( $var, '\'' ) ) {
							$param      = $var;
							$p          = $this->split_type( $param, 3 );
							$vars[ $k ] = $p[1];
							continue;
						}

						if ( false !== strpos( $var, '(' ) ) {
							$var = preg_replace( '/(isset)?\([^)]*\)/', ' ', $var );
							$var = preg_replace( '/\b(\d+|true|false|array)\b/', ' ', $var );
							$var = preg_replace( '/^\w+::/', '', $var );
							$var = preg_replace( '/[^a-z0-9_>-]/i', ' ', $var );
							$var = strtolower( preg_replace( '/([a-z])\s*([A-Z])/', '$1_$2', $var ) );
							$var = preg_replace( '/^get_/', '', $var );
							$var = preg_replace( '/\s+/', '_', trim( $var ) );

							$vars[ $k ] = '$' . $var;
							continue;
						}
					}
					$type = 'unknown';

					// This was an extracted variable, so let's create a parameter definition.
					foreach ( $vars as $k => $var ) {
						if ( preg_match( '#array\(#', $var, $matches ) ) {
							$vars[ $k ] = '$array';
							if ( preg_match( '#[\'"]#', $var ) ) {
								$vars[ $k ] = '$string_list';
							}
							$type = 'array';
						} elseif ( preg_match( '#\$(?:[a-zA-Z0-9_]+)\[[\'"]([^\'"]+)[\'"]\]->([a-zA-Z0-9_]+)#', $var, $matches ) ) {
							$vars[ $k ] = '$' . $matches[1] . '_' . $matches[2];
							$vars[ $k ] = str_replace( 'post_post_', 'post_', $vars[ $k ] );
						} elseif ( preg_match( '#\$(?:[a-zA-Z0-9_]+)\[[\'"]([^\'"]+)[\'"]#', $var, $matches ) ) {
							$vars[ $k ] = '$' . $matches[1];
						} elseif ( preg_match( '#\$([a-zA-Z0-9_]+)\[\d#', $var, $matches ) ) {
							$vars[ $k ] = '$' . $matches[1];
						} elseif ( preg_match( '#([a-zA-Z0-9_]+)\(\)#', $var, $matches ) ) {
							$vars[ $k ] = '$' . str_replace( 'wp_get_', '', $matches[1] );
						} elseif ( preg_match( '#\$(?:[a-zA-Z0-9_]+)->(.+)$#', $var, $matches ) ) {
							$vars[ $k ] = '$' . $matches[1];
						} elseif ( preg_match( '#_[_exn]\(\s*([\'"][^\'"]+[\'"])#', $var, $matches ) ) {
							$type       = 'string';
							$vars[ $k ] = '$' . preg_replace( '/[^a-z0-9]/', '_', strtolower( trim( $matches[1], '"\'' ) ) );
						} elseif ( strlen( $var ) - strlen( trim( $var, '"\'' ) ) === 2 ) {
							$type       = 'string';
							$trimmed    = preg_replace( '/[^a-z0-9]/', '_', strtolower( trim( $var, '"\'' ) ) );
							$vars[ $k ] = '$' . ( '' !== $trimmed ? $trimmed : 'value' );
						} elseif ( is_numeric( $var ) ) {
							$type       = 'int';
							$vars[ $k ] = '$int';
						} elseif ( 'true' === $var || 'false' === $var ) {
							$type       = 'bool';
							$vars[ $k ] = '$' . $var;
						} elseif ( 'null' === $var ) {
							$vars[ $k ] = '$ret';
						} elseif ( in_array( $var, array( '$url' ), true ) ) {
							$type = 'string';
						} elseif ( '$array' === $var ) {
							$type       = 'array';
							$vars[ $k ] = '$array';
						}
					}

					if ( ! $param ) {
						$var   = reset( $vars );
						$param = $type . ' ' . $var;
						$other = array_unique( array_diff( $vars, array( $param, $var, 'null' ) ) );
						if ( $other ) {
							$param .= ' Other variable names: `' . implode( '`, `', $other ) . '`';
						}
					}

					++$count;
					$p    = $this->split_type( $param, 3 );
					$p[0] = $this->maybe_prefix_namespace( $p[0] );
					// Determine if this parameter should be optional (not used consistently across all files).
					$is_optional = $i >= $consistent_param_count;

					// Strip trailing { from array parameter descriptions (WordPress documentation style).
					if ( isset( $p[2] ) ) {
						$p[2] = rtrim( $p[2], ' {' );
					}

					if ( 'unknown' === $p[0] ) {
						$params .= "\n- `{$p[1]}`";
						if ( $is_optional ) {
							$signature_params[] = $p[1] . ' = null';
						} else {
							$signature_params[] = $p[1];
						}
						if ( ! empty( $p[2] ) ) {
							$params .= ' ' . $p[2];
						}
					} else {
						$params .= "\n- *`{$p[0]}`* `{$p[1]}`";
						if ( ! empty( $p[2] ) ) {
							$params .= ' ' . $p[2];
						}
						if ( substr( $p[0], -5 ) === '|null' || $is_optional ) {
							if ( substr( $p[0], -5 ) === '|null' ) {
								$signature_params[] = substr( $p[0], 0, -5 ) . ' ' . $p[1] . ' = null';
							} else {
								$signature_params[] = "{$p[0]} {$p[1]} = null";
							}
						} else {
							$signature_params[] = "{$p[0]} {$p[1]}";
						}
					}
				}

				// Render @type tags for array parameters (WordPress documentation style).
				if ( ! empty( $data['types'] ) ) {
					$types_list = is_array( $data['types'] ) ? $data['types'] : array( array( $data['types'] ) );
					foreach ( $types_list as $type_entry ) {
						$type_value = is_array( $type_entry ) ? $type_entry[0] : $type_entry;
						// Match: type (including generics like array<string, string>) $var_name description.
						if ( preg_match( '/^(.+?)\s+(\$\w+)\s*(.*)$/', $type_value, $matches ) ) {
							$type_str    = $this->maybe_prefix_namespace( $matches[1] );
							$var_name    = $matches[2];
							$description = $matches[3];
							$params     .= "\n  - *`{$type_str}`* `{$var_name}`";
							if ( ! empty( $description ) ) {
								$params .= ' ' . $description;
							}
						}
					}
				}

				// Generate signature based on format.
				$hook_for_example = $this->get_hook_name_for_example( $hook );
				switch ( $this->config['example_style'] ) {
					case 'prefixed':
						$callback_name      = 'my_' . $hook . '_callback';
						$function_signature = "function {$callback_name}(";
						if ( count( $signature_params ) === 0 ) {
							$function_signature .= ') {';
						} elseif ( count( $signature_params ) === 1 ) {
							$function_signature .= ' ' . $signature_params[0] . ' ) {';
						} else {
							$function_signature .= ' ' . implode( ', ', $signature_params ) . ' ) {';
						}
						$function_signature .= "\n    // Your code here.";
						if ( 'action' !== $hook_type && ! empty( $signature_params[0] ) ) {
							$first_param         = explode( ' ', $signature_params[0] );
							$function_signature .= "\n    return " . end( $first_param ) . ';';
						}
						$function_signature .= "\n}";

						// Add hook registration on a single line below the function.
						$hook_registration = $hook_function . "( '{$hook_for_example}', '{$callback_name}'";
						if ( $consistent_param_count > 1 ) {
							$hook_registration .= ", 10, {$consistent_param_count}";
						}
						$hook_registration .= ' );';

						$signature = "{$function_signature}\n{$hook_registration}";
						break;
					default:
						$signature = $hook_function . '(' . PHP_EOL . '   \'' . $hook_for_example . '\',' . PHP_EOL . '    function(';
						if ( count( $signature_params ) === 1 ) {
							$signature .= ' ' . $signature_params[0] . ' ) {';
						} elseif ( count( $signature_params ) > 1 ) {
							$signature .= PHP_EOL . '        ';
							$signature .= implode( ',' . PHP_EOL . '        ', $signature_params ) . PHP_EOL . '    ) {';
						} else {
							$signature .= ') {';
						}
						$signature .= PHP_EOL . '        // Your code here.';
						if ( 'action' !== $hook_type && ! empty( $signature_params[0] ) ) {
							$first_param = explode( ' ', $signature_params[0] );
							$signature  .= PHP_EOL . '        return ' . end( $first_param ) . ';';
						}
						$signature .= PHP_EOL . '    }';

						if ( $consistent_param_count > 1 ) {
							$signature .= ',' . PHP_EOL . '    10,' . PHP_EOL . '    ' . $consistent_param_count . PHP_EOL;
						} else {
							$signature .= PHP_EOL;
						}
						$signature .= ');';
						break;
				}
				$sections['parameters'] = $params . PHP_EOL . PHP_EOL;
			}

			// Generate example even for hooks without parameters.
			if ( ! $has_example ) {
				// Generate signature based on format.
				$hook_for_example = $this->get_hook_name_for_example( $hook );
				switch ( $this->config['example_style'] ) {
					case 'prefixed':
						$callback_name      = 'my_' . $hook . '_callback';
						$function_signature = "function {$callback_name}(";
						if ( count( $signature_params ) === 0 ) {
							$function_signature .= ') {';
						} elseif ( count( $signature_params ) === 1 ) {
							$function_signature .= ' ' . $signature_params[0] . ' ) {';
						} else {
							$function_signature .= ' ' . implode( ', ', $signature_params ) . ' ) {';
						}
						$function_signature .= "\n    // Your code here.";
						if ( 'action' !== $hook_type && ! empty( $signature_params[0] ) ) {
							$first_param         = explode( ' ', $signature_params[0] );
							$function_signature .= "\n    return " . end( $first_param ) . ';';
						}
						$function_signature .= "\n}";

						// Add hook registration on a single line below the function.
						$hook_registration = $hook_function . "( '{$hook_for_example}', '{$callback_name}'";
						if ( $consistent_param_count > 1 ) {
							$hook_registration .= ", 10, {$consistent_param_count}";
						}
						$hook_registration .= ' );';

						// Extract parameter information for documentation.
						$param_docs = array();
						foreach ( $signature_params as $param ) {
							$param_docs[] = $param;
						}

						$signature = $function_signature . PHP_EOL . $hook_registration;

						// Generate the function documentation.
						if ( $this->config['autoexample_phpdoc'] ) {
							$returns_for_docs = $data['returns'] ?? '';
							if ( is_array( $returns_for_docs ) ) {
								$returns_for_docs = $returns_for_docs[0][0];
							}
							$function_docs = $this->generate_function_docs(
								$hook,
								$hook_type,
								$param_docs,
								$data['comment'] ?? '',
								$returns_for_docs,
								$callback_name
							);

							$signature = $function_docs . PHP_EOL . $signature;
						}
						break;
					default:
						$signature = $hook_function . '(' . PHP_EOL . '   \'' . $hook_for_example . '\',' . PHP_EOL . '    function(';
						if ( count( $signature_params ) === 1 ) {
							$signature .= ' ' . $signature_params[0] . ' ) {';
						} elseif ( count( $signature_params ) > 1 ) {
							$signature .= PHP_EOL . '        ';
							$signature .= implode( ',' . PHP_EOL . '        ', $signature_params ) . PHP_EOL . '    ) {';
						} else {
							$signature .= ') {';
						}
						$signature .= PHP_EOL . '        // Your code here.';
						if ( 'action' !== $hook_type && ! empty( $signature_params[0] ) ) {
							$first_param = explode( ' ', $signature_params[0] );
							$signature  .= PHP_EOL . '        return ' . end( $first_param ) . ';';
						}
						$signature .= PHP_EOL . '    }';

						if ( $consistent_param_count > 1 ) {
							$signature .= ',' . PHP_EOL . '    10,' . PHP_EOL . '    ' . $consistent_param_count . PHP_EOL;
						} else {
							$signature .= PHP_EOL;
						}
						$signature .= ');';
						break;
				}
				$sections['example'] = '## Auto-generated Example' . PHP_EOL . PHP_EOL . '```php' . PHP_EOL . $signature . PHP_EOL . '```' . PHP_EOL . PHP_EOL;
			}

			if ( ! empty( $data['returns'] ) ) {
				$returns_content = "## Returns\n";
				$returns_value   = is_array( $data['returns'] ) ? $data['returns'][0][0] : $data['returns'];
				$p               = $this->split_type( $returns_value, 2 );
				$p[0]            = $this->maybe_prefix_namespace( $p[0] );
				if ( ! isset( $p[1] ) ) {
					$p[1] = '';
				}
				$returns_content    .= "\n`{$p[0]}` {$p[1]}";
				$returns_content    .= PHP_EOL . PHP_EOL;
				$sections['returns'] = $returns_content;
			}

			$sections['files'] = $this->create_files_section( $data, $github_blob_url, $link_ext );

			$hook_docs[ $hook ] = $sections;
		}

		return array(
			'index' => $index,
			'hooks' => $hook_docs,
			'pages' => $page_map,
		);
	}

	/**
	 * Creates documentation sections for an ability.
	 *
	 * @param array  $data            Ability data.
	 * @param string $github_blob_url Base URL for GitHub blob links.
	 * @param string $link_ext        Documentation link extension.
	 * @return array Documentation sections.
	 */
	private function create_ability_documentation_sections( $data, $github_blob_url, $link_ext ) {
		return array(
			'ability'  => $this->create_ability_summary_section( $data ),
			'schemas'  => $this->create_ability_schema_sections( $data ),
			'metadata' => $this->create_ability_metadata_section( $data ),
			'example'  => $this->create_ability_example( $data ),
			'files'    => $this->create_files_section( $data, $github_blob_url, $link_ext ),
		);
	}

	/**
	 * Creates the summary section for an ability.
	 *
	 * @param array $data Ability data.
	 * @return string Markdown content.
	 */
	private function create_ability_summary_section( $data ) {
		$ability_content = "## Ability\n";
		if ( ! empty( $data['ability_namespace'] ) ) {
			$ability_content .= "\n- Namespace: `{$data['ability_namespace']}`";
		}
		if ( ! empty( $data['ability_slug'] ) ) {
			$ability_content .= "\n- Name: `{$data['ability_slug']}`";
		}
		foreach (
			array(
				'label'    => 'Label',
				'category' => 'Category',
			) as $key => $label
		) {
			$value = $this->get_ability_display_value( $data, $key );
			if ( '' !== $value ) {
				$ability_content .= "\n- {$label}: `{$value}`";
			}
		}
		foreach (
			array(
				'execute_callback'    => 'Execute callback',
				'permission_callback' => 'Permission callback',
			) as $key => $label
		) {
			$value = $this->get_ability_display_value( $data, $key );
			if ( '' !== $value ) {
				$ability_content .= "\n- {$label}: `{$value}`";
			}
		}
		if ( isset( $data['ability']['meta']['show_in_rest'] ) ) {
			$ability_content .= "\n- REST API: `" . ( $data['ability']['meta']['show_in_rest'] ? 'true' : 'false' ) . '`';
		}

		return $ability_content . PHP_EOL . PHP_EOL;
	}

	/**
	 * Gets a displayable ability argument value.
	 *
	 * @param array  $data Ability data.
	 * @param string $key  Ability argument key.
	 * @return string Display value.
	 */
	private function get_ability_display_value( $data, $key ) {
		if ( isset( $data['ability'][ $key ] ) && is_scalar( $data['ability'][ $key ] ) && '' !== $data['ability'][ $key ] ) {
			return (string) $data['ability'][ $key ];
		}
		if ( ! empty( $data['ability_raw'][ $key ] ) ) {
			return $data['ability_raw'][ $key ];
		}

		return '';
	}

	/**
	 * Creates the schema sections for an ability.
	 *
	 * @param array $data Ability data.
	 * @return string Markdown content.
	 */
	private function create_ability_schema_sections( $data ) {
		$content = '';
		foreach (
			array(
				'input_schema'  => 'Input Schema',
				'output_schema' => 'Output Schema',
			) as $key => $title
		) {
			if ( empty( $data['ability_raw'][ $key ] ) ) {
				continue;
			}
			$content .= '## ' . $title . PHP_EOL . PHP_EOL;
			$schema = $data['ability'][ $key ] ?? null;
			$content .= is_array( $schema ) ? $this->render_ability_schema( $schema ) : "See the schema definition for this dynamically defined format.\n\n";
			$content .= $this->ability_definition_details( 'Schema definition', $data['ability_raw'][ $key ] );
		}

		return $content;
	}

	/**
	 * Escapes text used inside a Markdown table cell.
	 *
	 * @param mixed $value Cell value.
	 * @return string Escaped text.
	 */
	private function ability_table_value( $value ) {
		if ( ! is_string( $value ) ) {
			$value = json_encode( $value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ); // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Standalone tool without WordPress.
		}
		return str_replace( array( '|', "\r", "\n", '`', '<', '>' ), array( '&#124;', '', '<br>', '&#96;', '&lt;', '&gt;' ), $value );
	}

	/**
	 * Keeps the full PHP definition available for reference.
	 *
	 * @param string $title Disclosure title.
	 * @param string $expression PHP expression.
	 * @return string Markdown disclosure.
	 */
	private function ability_definition_details( $title, $expression ) {
		return '<details>' . PHP_EOL . '<summary>' . $title . '</summary>' . PHP_EOL . PHP_EOL
			. '```php' . PHP_EOL . $this->format_ability_expression( $expression ) . PHP_EOL . '```' . PHP_EOL . PHP_EOL . '</details>' . PHP_EOL . PHP_EOL;
	}

	/**
	 * Describes a schema as fields, constraints, and nested formats.
	 *
	 * @param array  $schema Schema definition.
	 * @param string $path Nested field path.
	 * @param int    $depth Nesting depth.
	 * @return string Human-readable Markdown.
	 */
	private function render_ability_schema( $schema, $path = '', $depth = 0 ) {
		if ( $depth > 20 ) {
			return "See the schema definition for further nesting.\n\n";
		}
		$content = '';
		if ( '' !== $path ) {
			$content .= '### ' . $this->ability_table_value( $path ) . PHP_EOL . PHP_EOL;
		}
		if ( isset( $schema['type'] ) ) {
			$content .= '**Type:** ' . $this->ability_table_value( $schema['type'] ) . PHP_EOL . PHP_EOL;
		}
		if ( isset( $schema['description'] ) ) {
			$content .= $this->ability_table_value( $schema['description'] ) . PHP_EOL . PHP_EOL;
		}
		$constraints = $this->ability_schema_constraints( $schema );
		if ( $constraints ) {
			$content .= $constraints . PHP_EOL . PHP_EOL;
		}
		if ( array_key_exists( 'additionalProperties', $schema ) && false === $schema['additionalProperties'] ) {
			$content .= "Additional fields are not allowed.\n\n";
		}
		if ( array_diff( array_keys( $schema ), array( 'type', 'description', 'properties', 'required', 'items', 'additionalProperties', 'enum', 'const', 'default', 'examples', 'format', 'minimum', 'maximum', 'exclusiveMinimum', 'exclusiveMaximum', 'multipleOf', 'minLength', 'maxLength', 'pattern', 'minItems', 'maxItems', 'uniqueItems', 'minProperties', 'maxProperties', 'title' ) ) ) {
			$content .= "Further schema rules are available in the schema definition.\n\n";
		}
		$properties = $schema['properties'] ?? array();
		if ( is_array( $properties ) && $properties ) {
			$content .= "| Field | Type | Required | Description | Constraints |\n| --- | --- | --- | --- | --- |\n";
			foreach ( $properties as $name => $property ) {
				$property = is_array( $property ) ? $property : array();
				$required = is_array( $schema['required'] ?? null ) && in_array( $name, $schema['required'], true );
				$content .= '| ' . $this->ability_table_value( $name ) . ' | ' . $this->ability_table_value( $property['type'] ?? 'See definition' ) . ' | ' . ( $required ? 'Yes' : 'No' ) . ' | ' . $this->ability_table_value( $property['description'] ?? '' ) . ' | ' . $this->ability_schema_constraints( $property ) . " |\n";
			}
			$content .= PHP_EOL;
			foreach ( $properties as $name => $property ) {
				if ( is_array( $property ) && ( isset( $property['properties'] ) || isset( $property['items'] ) || is_array( $property['additionalProperties'] ?? null ) ) ) {
					$content .= $this->render_ability_schema( $property, '' === $path ? $name : $path . '.' . $name, $depth + 1 );
				}
			}
		} elseif ( ! is_array( $properties ) ) {
			$content .= "Fields are defined dynamically; see the schema definition.\n\n";
		}
		foreach ( array(
			'items'                => 'List item',
			'additionalProperties' => 'Additional field value',
		) as $key => $label ) {
			if ( is_array( $schema[ $key ] ?? null ) ) {
				$content .= $this->render_ability_schema( $schema[ $key ], ( $path ? $path . ': ' : '' ) . $label, $depth + 1 );
			}
		}

		return $content ? $content : "See the schema definition for the accepted format.\n\n";
	}

	/**
	 * Describes common JSON Schema constraints.
	 *
	 * @param array $schema Schema definition.
	 * @return string Readable constraints.
	 */
	private function ability_schema_constraints( $schema ) {
		$labels = array(
			'enum'             => 'Allowed values',
			'const'            => 'Value',
			'default'          => 'Default',
			'examples'         => 'Examples',
			'format'           => 'Format',
			'minimum'          => 'Minimum',
			'maximum'          => 'Maximum',
			'exclusiveMinimum' => 'Greater than',
			'exclusiveMaximum' => 'Less than',
			'multipleOf'       => 'Multiple of',
			'minLength'        => 'Minimum length',
			'maxLength'        => 'Maximum length',
			'pattern'          => 'Pattern',
			'minItems'         => 'Minimum items',
			'maxItems'         => 'Maximum items',
			'uniqueItems'      => 'Unique items',
			'minProperties'    => 'Minimum fields',
			'maxProperties'    => 'Maximum fields',
		);
		$parts = array();
		foreach ( $labels as $key => $label ) {
			if ( array_key_exists( $key, $schema ) ) {
				$parts[] = $label . ': ' . $this->ability_table_value( $schema[ $key ] );
			}
		}
		foreach ( array( '$ref', 'allOf', 'anyOf', 'oneOf', 'not', 'if', 'then', 'else', 'dependentRequired' ) as $key ) {
			if ( array_key_exists( $key, $schema ) ) {
				$parts[] = 'Further rules: see schema definition';
				break;
			}
		}
		return implode( '; ', $parts );
	}

	/**
	 * Formats nested PHP expressions while retaining unresolved expressions.
	 *
	 * @param string $expression PHP expression.
	 * @param int    $depth Indentation depth.
	 * @return string Readable PHP.
	 */
	private function format_ability_expression( $expression, $depth = 0 ) {
		$expression = trim( $expression );
		$pair = $this->split_top_level( $expression, '=>' );
		if ( 2 === count( $pair ) ) {
			return $pair[0] . ' => ' . $this->format_ability_expression( $pair[1], $depth );
		}
		if ( preg_match( '/^(array|array_merge)\((.*)\)$/s', $expression, $match ) ) {
			$open = $match[1] . '(';
			$close = ')';
			$body = $match[2];
		} elseif ( '[' === substr( $expression, 0, 1 ) && ']' === substr( $expression, -1 ) ) {
			$open = '[';
			$close = ']';
			$body = substr( $expression, 1, -1 );
		} else {
			return $expression;
		}
		$items = $this->split_top_level( $body, ',' );
		if ( ! $items ) {
			return $open . $close;
		}
		$output = $open . PHP_EOL;
		foreach ( $items as $item ) {
			$output .= str_repeat( '    ', $depth + 1 ) . $this->format_ability_expression( $item, $depth + 1 ) . ',' . PHP_EOL;
		}
		return $output . str_repeat( '    ', $depth ) . $close;
	}

	/**
	 * Creates a documented example or an automatic execution example.
	 *
	 * @param array $data Ability details.
	 * @return string Markdown example.
	 */
	private function create_ability_example( $data ) {
		if ( ! empty( $data['examples'] ) ) {
			$content = '';
			foreach ( $data['examples'] as $example ) {
				$content .= "## Example\n\n";
				if ( ! empty( $example['title'] ) ) {
					$content .= $example['title'] . "\n\n";
				}
				$content .= $example['content'] . "\n\n";
			}
			return $content;
		}
		$name = var_export( $data['ability_name'], true ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_var_export -- Serialize a PHP literal for the generated example.
		$code = '$ability = wp_get_ability( ' . $name . " );\n\nif ( \$ability ) {\n";
		$schema = $data['ability']['input_schema'] ?? null;
		if ( is_array( $schema ) ) {
			$input = $this->ability_example_value( $schema );
			$code .= '    $input = ' . $this->format_ability_expression( $input, 1 ) . ";\n";
			$code .= '    $result = $ability->execute( $input );' . "\n";
		} elseif ( null === $schema ) {
			$code .= '    $result = $ability->execute();' . "\n";
		} else {
			$code .= "    // Supply input matching the input schema.\n" . '    $result = $ability->execute( $input );' . "\n";
		}
		$code .= "\n    if ( is_wp_error( \$result ) ) {\n        // Handle the error.\n    } else {\n        // Use the result.\n    }\n}";
		return "## Auto-generated Example\n\n```php\n" . $code . "\n```\n\n";
	}

	/**
	 * Builds illustrative input from declared schema values and types.
	 *
	 * @param array $schema Input schema.
	 * @return string PHP example value.
	 */
	private function ability_example_value( $schema ) {
		foreach ( array( 'examples', 'enum' ) as $key ) {
			if ( ! empty( $schema[ $key ] ) && is_array( $schema[ $key ] ) ) {
				return var_export( reset( $schema[ $key ] ), true ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_var_export -- Serialize a PHP literal for the generated example.
			}
		}
		if ( array_key_exists( 'default', $schema ) ) {
			return var_export( $schema['default'], true ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_var_export -- Serialize a PHP literal for the generated example.
		}
		switch ( $schema['type'] ?? 'object' ) {
			case 'object':
				$properties = array();
				foreach ( is_array( $schema['properties'] ?? null ) ? $schema['properties'] : array() as $name => $property ) {
					if ( is_array( $property ) && in_array( $name, $schema['required'] ?? array(), true ) ) {
						$properties[] = var_export( $name, true ) . ' => ' . $this->ability_example_value( $property ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_var_export -- Serialize a PHP literal for the generated example.
					}
				}
				return $properties ? 'array(' . implode( ',', $properties ) . ')' : '(object) array()';
			case 'array':
				return 'array(' . $this->ability_example_value( $schema['items'] ?? array( 'type' => 'string' ) ) . ')';
			case 'boolean':
				return 'true';
			case 'integer':
			case 'number':
				return (string) max( 1, $schema['minimum'] ?? 1 );
			case 'null':
				return 'null';
			default:
				return var_export( str_repeat( 'Example', max( 1, ceil( ( $schema['minLength'] ?? 1 ) / 7 ) ) ), true ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_var_export -- Serialize a PHP literal for the generated example.
		}
	}

	/**
	 * Creates the metadata section for an ability.
	 *
	 * @param array $data Ability data.
	 * @return string Markdown content.
	 */
	private function create_ability_metadata_section( $data ) {
		if ( empty( $data['ability_raw']['meta'] ) ) {
			return '';
		}

		$content = "## Metadata\n\n";
		$meta = $data['ability']['meta'] ?? null;
		if ( is_array( $meta ) ) {
			$labels = array(
				'show_in_rest' => 'REST API availability',
				'readonly'     => 'Read-only',
				'destructive'  => 'Destructive',
				'idempotent'   => 'Idempotent',
				'instructions' => 'Instructions',
			);
			foreach ( $meta as $key => $value ) {
				$entries = 'annotations' === $key && is_array( $value ) ? $value : array( $key => $value );
				foreach ( $entries as $name => $entry ) {
					$label = $labels[ $name ] ?? ( 'annotations' === $key ? 'Annotation: ' . $name : $name );
					$display = is_bool( $entry ) ? ( $entry ? 'Yes' : 'No' ) : $this->ability_table_value( $entry );
					$content .= '**' . $this->ability_table_value( $label ) . ':** ' . $display . PHP_EOL . PHP_EOL;
				}
			}
		} else {
			$content .= "Metadata is defined dynamically; see the metadata definition.\n\n";
		}
		return $content . $this->ability_definition_details( 'Metadata definition', $data['ability_raw']['meta'] );
	}

	/**
	 * Creates the files section.
	 *
	 * @param array  $data            Extracted item data.
	 * @param string $github_blob_url Base URL for GitHub blob links.
	 * @param string $link_ext        Documentation link extension.
	 * @return string Markdown content.
	 */
	private function create_files_section( $data, $github_blob_url, $link_ext ) {
		$files_content = "## Files\n\n";
		foreach ( $data['files'] as $file => $signature ) {
			$files_content .= "- [$file](" . $github_blob_url . str_replace( ':', '#L', $file ) . ")\n";
			$files_content .= '```php' . PHP_EOL . $signature . PHP_EOL . '```' . PHP_EOL . PHP_EOL;
		}
		$files_content .= "\n\n[← All Hooks](Hooks$link_ext)\n";

		return $files_content;
	}

	/**
	 * Gets the documentation page name for an extracted item.
	 *
	 * @param string $name Extracted item name.
	 * @param array  $data Extracted item data.
	 * @return string Documentation page name.
	 */
	private function get_documentation_page_name( $name, $data ) {
		if ( isset( $data['type'] ) && 'wp_register_ability' === $data['type'] ) {
			return 'ability-' . preg_replace( '/[^a-z0-9_-]+/i', '-', $name );
		}

		return $name;
	}

	/**
	 * Writes documentation files to disk.
	 *
	 * @param array  $documentation Documentation content.
	 * @param string $docs_path     Path to write documentation.
	 */
	public function write_documentation( $documentation, $docs_path ) {
		if ( ! file_exists( $docs_path ) ) {
			mkdir( $docs_path, 0777, true ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir
		}

		$section_order = array( 'headline', 'deprecation', 'description', 'ability', 'schemas', 'metadata', 'example', 'parameters', 'returns', 'files' );

		foreach ( $documentation['hooks'] as $hook => $sections ) {
			$doc = '';

			foreach ( $section_order as $section_key ) {
				if ( isset( $sections[ $section_key ] ) ) {
					$doc .= $sections[ $section_key ];
				}
			}
			$page_name = isset( $documentation['pages'][ $hook ] ) ? $documentation['pages'][ $hook ] : $this->get_documentation_page_name( $hook, $sections );
			file_put_contents( $docs_path . "/$page_name.md", $doc ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		}

		file_put_contents( // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
			$docs_path . '/Hooks.md',
			$documentation['index']
		);
	}

	/**
	 * Returns a sample configuration file.
	 *
	 * @return string Sample configuration JSON.
	 */
	public static function sample_config() {
		return file_get_contents( __DIR__ . '/../.extract-wp-hooks.json' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
	}

	/**
	 * Generates PHPDoc documentation for a hook callback function.
	 *
	 * @param string $hook_name     The name of the hook.
	 * @param string $hook_type     The type of hook ('filter' or 'action').
	 * @param array  $params        Array of parameter information.
	 * @param string $description   The hook description.
	 * @param string $return_type   The return type for filters.
	 * @param string $callback_name The name of the callback function.
	 * @return string               The generated function documentation.
	 */
	public function generate_function_docs( $hook_name, $hook_type, $params = array(), $description = '', $return_type = '', $callback_name = '' ) {
		if ( empty( $callback_name ) ) {
			$callback_name = 'my_' . $hook_name . '_callback';
		}

		$doc = "/**\n";

		// Add function description.
		if ( ! empty( $description ) ) {
			// Format the description for PHPDoc.
			$description = trim( $description );
			$lines       = explode( "\n", $description );
			foreach ( $lines as $index => $line ) {
				$line = trim( $line );

				// Add period to the last line if it doesn't have one.
				if ( count( $lines ) - 1 === $index && ! empty( $line ) && ! in_array( substr( $line, -1 ), array( '.', '!', '?' ), true ) ) {
					$line .= '.';
				}

				$doc .= ' * ' . $line . "\n";
			}
		} else {
			$doc .= " * Callback function for the '{$hook_name}' " . $hook_type . ".\n";
		}

		// Only add the empty line separator if we have parameters or a return type.
		if ( ! empty( $params ) || ( 'filter' === $hook_type && ! empty( $return_type ) ) ) {
			$doc .= " *\n";
		}

		// Add parameters.
		if ( ! empty( $params ) ) {
			// First, find the longest type to align parameters properly.
			$max_type_length = 0;
			foreach ( $params as $param_info ) {
				$parts = $this->split_type( $param_info, 2 );
				if ( count( $parts ) === 2 ) {
					$max_type_length = max( $max_type_length, strlen( $parts[0] ) );
				}
			}

			foreach ( $params as $i => $param_info ) {
				// Parse parameter information.
				$parts = $this->split_type( $param_info, 2 );

				if ( count( $parts ) === 2 ) {
					// We have both type and variable name.
					$param_type = $parts[0];
					$param_var  = $parts[1];

					// Extract just the variable name without default value.
					if ( strpos( $param_var, '=' ) !== false ) {
						$param_var = trim( explode( '=', $param_var )[0] );
					}

					// Remove $ if present.
					$param_name = ltrim( $param_var, '$' );

					// Get parameter description if available.
					$param_desc = '';
					if ( isset( $this->hooks[ $hook_name ]['param_descriptions'][ $i ] ) ) {
						$param_desc = $this->hooks[ $hook_name ]['param_descriptions'][ $i ];
					}

					// Pad the type to align variables.
					$padded_type = str_pad( $param_type, $max_type_length, ' ', STR_PAD_RIGHT );
					$doc        .= " * @param {$padded_type} \${$param_name} {$param_desc}\n";
				} else {
					// Just a variable name without type.
					$param_var  = $parts[0];
					$param_name = ltrim( $param_var, '$' );

					// Get parameter description if available.
					$param_desc = '';
					if ( isset( $this->hooks[ $hook_name ]['param_descriptions'][ $i ] ) ) {
						$param_desc = $this->hooks[ $hook_name ]['param_descriptions'][ $i ];
					}

					$doc .= " * @param mixed \${$param_name} {$param_desc}\n";
				}
			}
		}

		// Add return type for filters.
		if ( 'filter' === $hook_type ) {
			if ( ! empty( $return_type ) ) {
				$return_parts = $this->split_type( $return_type, 2 );
				$return_type  = $return_parts[0];
				$return_desc  = $return_parts[1] ?? '';
				$doc         .= " * @return {$return_type} {$return_desc}\n";
			} elseif ( ! empty( $params ) ) {
				// If we have parameters, assume we return the first parameter's type.
				$first_param = $this->split_type( $params[0], 2 );
				if ( count( $first_param ) === 2 ) {
					$doc .= " * @return {$first_param[0]} The filtered value.\n";
				} else {
					$doc .= " * @return mixed The filtered value.\n";
				}
			} else {
				$doc .= " * @return mixed The filtered value.\n";
			}
		}

		$doc .= ' */';

		return $doc;
	}

	/**
	 * Extract deprecation information from deprecated hook calls.
	 *
	 * @param array $tokens     All tokens from the file.
	 * @param int   $hook_pos   Position of the hook name string.
	 * @return array Array containing version and replacement information.
	 */
	private function extract_deprecation_info( $tokens, $hook_pos ) {
		$deprecation_info = array();
		$param_count      = 0;
		$paren_depth      = 0;

		for ( $k = $hook_pos + 1; $k < $hook_pos + 50; $k++ ) {
			if ( ! isset( $tokens[ $k ] ) ) {
				break;
			}

			// Skip whitespace.
			if ( is_array( $tokens[ $k ] ) && T_WHITESPACE === $tokens[ $k ][0] ) {
				continue;
			}

			// Track parenthesis depth.
			if ( '(' === $tokens[ $k ] ) {
				++$paren_depth;
			} elseif ( ')' === $tokens[ $k ] ) {
				--$paren_depth;
				// Stop when we hit the closing parenthesis of the main function call.
				if ( -1 === $paren_depth ) {
					break;
				}
			}

			// Count commas to track parameters, but only at top level (not inside arrays/function calls).
			if ( ',' === $tokens[ $k ] && 0 === $paren_depth ) {
				++$param_count;
				continue;
			}

			// Extract version (3rd parameter) and replacement (4th parameter).
			if ( is_array( $tokens[ $k ] ) && T_CONSTANT_ENCAPSED_STRING === $tokens[ $k ][0] && 0 === $paren_depth ) {
				$value = trim( $tokens[ $k ][1], '"\'' );

				if ( 2 === $param_count ) {
					// This is the version parameter.
					$deprecation_info['version'] = $value;
				} elseif ( 3 === $param_count ) {
					// This is the replacement parameter.
					$deprecation_info['replacement'] = $value;
				}
			}
		}

		return $deprecation_info;
	}

	/**
	 * Extract dynamic parts from concatenated hook names.
	 *
	 * @param array $tokens     All tokens from the file.
	 * @param int   $start_pos  Position to start checking from.
	 * @return array Array of variable names found in concatenation.
	 */
	private function extract_dynamic_parts( $tokens, $start_pos ) {
		$dynamic_parts = array();

		for ( $k = $start_pos; $k < $start_pos + 10; $k++ ) {
			if ( ! isset( $tokens[ $k ] ) ) {
				break;
			}

			// Skip whitespace.
			if ( is_array( $tokens[ $k ] ) && T_WHITESPACE === $tokens[ $k ][0] ) {
				continue;
			}

			// Check for concatenation operator.
			if ( '.' === $tokens[ $k ] ) {
				// Look for the next token (variable or string).
				for ( $m = $k + 1; $m < $k + 5; $m++ ) {
					if ( ! isset( $tokens[ $m ] ) ) {
						break;
					}

					// Skip whitespace.
					if ( is_array( $tokens[ $m ] ) && T_WHITESPACE === $tokens[ $m ][0] ) {
						continue;
					}

					// Found a variable - extract its name.
					if ( is_array( $tokens[ $m ] ) && T_VARIABLE === $tokens[ $m ][0] ) {
						$dynamic_parts[] = $tokens[ $m ][1];
						break;
					}

					// If it's another string, stop.
					if ( is_array( $tokens[ $m ] ) && T_CONSTANT_ENCAPSED_STRING === $tokens[ $m ][0] ) {
						break;
					}

					break;
				}
				continue;
			}

			// If we hit a comma or closing paren, we're done.
			if ( ',' === $tokens[ $k ] || ')' === $tokens[ $k ] ) {
				break;
			}

			break;
		}

		return $dynamic_parts;
	}

	/**
	 * Get the hook name for use in examples (replaces {$var} with *).
	 *
	 * @param string $hook The hook name.
	 * @return string The hook name for examples.
	 */
	private function get_hook_name_for_example( $hook ) {
		return preg_replace( '/\{\$[^}]+\}/', '*', $hook );
	}

	/**
	 * Split a tag value on spaces like preg_split( '/ +/' ), but keep a type
	 * such as array<string, string[]> or array{a: int} in one piece.
	 *
	 * @param string $value The tag value, starting with the type.
	 * @param int    $limit Maximum number of parts.
	 * @return string[] The parts.
	 */
	private function split_type( $value, $limit ) {
		$depth  = 0;
		$length = strlen( $value );
		for ( $i = 0; $i < $length; $i++ ) {
			$char = $value[ $i ];
			if ( false !== strpos( '<{(', $char ) ) {
				++$depth;
			} elseif ( false !== strpos( '>})', $char ) ) {
				$depth = max( 0, $depth - 1 );
			} elseif ( 0 === $depth && ' ' === $char ) {
				$rest = ltrim( substr( $value, $i ), ' ' );
				if ( '' === $rest ) {
					return array( substr( $value, 0, $i ) );
				}
				return array_merge( array( substr( $value, 0, $i ) ), preg_split( '/ +/', $rest, $limit - 1 ) );
			}
		}
		return array( $value );
	}

	/**
	 * Prefix a type with the namespace if needed.
	 *
	 * @param string $type The type to potentially prefix.
	 * @return string The type, prefixed with namespace if applicable.
	 */
	private function maybe_prefix_namespace( $type ) {
		if ( '\\' === substr( $type, 0, 1 ) ) {
			return substr( $type, 1 );
		}

		$builtin_types = array(
			'array',
			'bool',
			'callable',
			'false',
			'int',
			'iterable',
			'mixed',
			'null',
			'object',
			'resource',
			'string',
			'true',
			'unknown',
			'void',
		);

		// Extract base type, stripping union types (|) and generic notation (<).
		$base_type = strtok( strtok( $type, '|' ), '<' );

		if ( $this->config['namespace'] && ! in_array( $base_type, $builtin_types, true ) && substr( $type, 0, 3 ) !== 'WP_' ) {
			return $this->config['namespace'] . '\\' . $type;
		}

		return $type;
	}
}

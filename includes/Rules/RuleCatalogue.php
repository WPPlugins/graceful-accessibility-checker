<?php
/**
 * Rule catalogue: our full docs merged with axe's own metadata (fallback for every other rule).
 *
 * @package GracefulAC
 */

namespace GracefulAC\Rules;

defined( 'ABSPATH' ) || exit;

/**
 * Every rule axe 4.14 can return has an entry: full (RuleDocs) or fallback (axe help + category guide).
 */
final class RuleCatalogue {

	/**
	 * Axe metadata cache.
	 *
	 * @var array<string, array<string, mixed>>|null
	 */
	private static $axe = null;

	/**
	 * Full docs cache.
	 *
	 * @var array<string, array<string, mixed>>|null
	 */
	private static $full = null;

	/**
	 * Axe rule metadata generated at build time into assets/data/axe-rules.json.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public static function axe_rules(): array {
		if ( null === self::$axe ) {
			self::$axe = array();
			$file      = GRACEAC_DIR . 'assets/data/axe-rules.json';
			if ( is_readable( $file ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local bundled data file.
				$data = json_decode( (string) file_get_contents( $file ), true );
				if ( is_array( $data ) && isset( $data['rules'] ) && is_array( $data['rules'] ) ) {
					foreach ( $data['rules'] as $rule ) {
						if ( is_array( $rule ) && isset( $rule['id'] ) ) {
							self::$axe[ (string) $rule['id'] ] = $rule;
						}
					}
				}
			}
		}
		return self::$axe;
	}

	/**
	 * Full docs written by us.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	private static function full(): array {
		if ( null === self::$full ) {
			self::$full = RuleDocs::all();
		}
		return self::$full;
	}

	/**
	 * IDs of rules with full docs.
	 *
	 * @return string[]
	 */
	public static function full_ids(): array {
		return array_keys( self::full() );
	}

	/**
	 * IDs of rules in the fast editing-time profile.
	 *
	 * @return string[]
	 */
	public static function editing_profile_ids(): array {
		$ids  = array();
		$axe  = self::axe_rules();
		$full = self::full();
		foreach ( $full as $id => $doc ) {
			if ( empty( $doc['editing_profile'] ) ) {
				continue;
			}
			if ( 'graceac' === ( $doc['source'] ?? '' ) || isset( $axe[ $id ] ) ) {
				$ids[] = $id;
			}
		}
		return $ids;
	}

	/**
	 * A display-ready rule doc.
	 *
	 * @param string $rule_id Rule ID.
	 * @param string $context 'block_editor', 'classic_editor' or 'admin'.
	 * @param string $builder Detected builder slug or ''.
	 * @return array<string, mixed>
	 */
	public static function get( string $rule_id, string $context = 'admin', string $builder = '' ): array {
		$full = self::full();
		$axe  = self::axe_rules()[ $rule_id ] ?? null;

		if ( isset( $full[ $rule_id ] ) ) {
			$doc = self::from_full( $full[ $rule_id ], $context, $builder );
		} else {
			$doc = self::fallback( $rule_id, is_array( $axe ) ? $axe : array() );
		}
		$doc['help_url'] = is_array( $axe ) && ! empty( $axe['helpUrl'] ) ? (string) $axe['helpUrl'] : '';

		/**
		 * Filters a displayed rule doc.
		 *
		 * @param array<string, mixed> $doc     Doc.
		 * @param string               $rule_id Rule ID.
		 * @param string               $context Context.
		 */
		$filtered = apply_filters( 'graceac_rule_doc', $doc, $rule_id, $context );
		return is_array( $filtered ) ? $filtered : $doc;
	}

	/**
	 * Docs for many rules.
	 *
	 * @param string[] $rule_ids Rule IDs.
	 * @param string   $context  Context.
	 * @param string   $builder  Builder.
	 * @return array<string, array<string, mixed>>
	 */
	public static function many( array $rule_ids, string $context = 'admin', string $builder = '' ): array {
		$out = array();
		foreach ( array_unique( $rule_ids ) as $id ) {
			$out[ (string) $id ] = self::get( (string) $id, $context, $builder );
		}
		return $out;
	}

	/**
	 * Resolve a full doc for display.
	 *
	 * @param array<string, mixed> $doc     Raw doc.
	 * @param string               $context Context.
	 * @param string               $builder Builder.
	 * @return array<string, mixed>
	 */
	private static function from_full( array $doc, string $context, string $builder ): array {
		$how     = isset( $doc['how_to_fix'] ) && is_array( $doc['how_to_fix'] ) ? $doc['how_to_fix'] : array();
		$primary = '';
		if ( '' !== $builder && ! empty( $how[ $builder ] ) ) {
			$primary = (string) $how[ $builder ];
		} elseif ( in_array( $context, array( 'block_editor', 'classic_editor' ), true ) && ! empty( $how[ $context ] ) ) {
			$primary = (string) $how[ $context ];
		}

		$plural = '';
		if ( isset( $doc['title_plural'] ) && is_array( $doc['title_plural'] ) ) {
			$plural = $doc['title_plural'];
		}

		return array(
			'id'               => (string) $doc['id'],
			'doc_level'        => 'full',
			'title'            => (string) $doc['title'],
			'title_plural'     => $plural,
			'summary'          => (string) ( $doc['summary'] ?? '' ),
			'why_it_matters'   => (string) ( $doc['why_it_matters'] ?? '' ),
			'who_is_affected'  => array_map( array( __CLASS__, 'audience_label' ), (array) ( $doc['who_is_affected'] ?? array() ) ),
			'default_impact'   => (string) ( $doc['default_impact'] ?? 'moderate' ),
			'result_type'      => (string) ( $doc['result_type'] ?? 'violation' ),
			'wcag'             => array_values( (array) ( $doc['wcag'] ?? array() ) ),
			'wcag_level'       => (string) ( $doc['wcag_level'] ?? '' ),
			'how_to_fix'       => '' !== $primary ? $primary : (string) ( $how['generic'] ?? '' ),
			'how_to_fix_other' => '' !== $primary ? (string) ( $how['generic'] ?? '' ) : '',
			'theme'            => (string) ( $how['theme'] ?? '' ),
			'code_example'     => (string) ( $how['code_example'] ?? '' ),
			'notes_for_review' => (string) ( $doc['notes_for_review'] ?? '' ),
			'references'       => array_values( (array) ( $doc['references'] ?? array() ) ),
		);
	}

	/**
	 * A fallback doc built from axe's help text and a category guide.
	 *
	 * @param string               $rule_id Rule ID.
	 * @param array<string, mixed> $axe     Axe metadata.
	 * @return array<string, mixed>
	 */
	private static function fallback( string $rule_id, array $axe ): array {
		$tags     = isset( $axe['tags'] ) ? (array) $axe['tags'] : array();
		$category = '';
		$wcag     = array();
		$level    = '';
		foreach ( $tags as $tag ) {
			$tag = (string) $tag;
			if ( 0 === strpos( $tag, 'cat.' ) ) {
				$category = $tag;
			} elseif ( preg_match( '/^wcag(\d)(\d)(\d{1,2})$/', $tag, $m ) ) {
				$wcag[] = $m[1] . '.' . $m[2] . '.' . $m[3];
			} elseif ( in_array( $tag, array( 'wcag2a', 'wcag21a' ), true ) ) {
				$level = 'A';
			} elseif ( in_array( $tag, array( 'wcag2aa', 'wcag21aa', 'wcag22aa' ), true ) && 'A' !== $level ) {
				$level = 'AA';
			} elseif ( 'best-practice' === $tag && '' === $level ) {
				$level = 'best-practice';
			}
		}
		return array(
			'id'               => $rule_id,
			'doc_level'        => 'fallback',
			'title'            => isset( $axe['help'] ) ? (string) $axe['help'] : $rule_id,
			'title_plural'     => '',
			'summary'          => isset( $axe['description'] ) ? (string) $axe['description'] : '',
			'why_it_matters'   => '',
			'who_is_affected'  => array(),
			'default_impact'   => 'moderate',
			'result_type'      => 'violation',
			'wcag'             => $wcag,
			'wcag_level'       => $level,
			'how_to_fix'       => FallbackDocs::for_category( $category ),
			'how_to_fix_other' => '',
			'theme'            => '',
			'code_example'     => '',
			'notes_for_review' => '',
			'references'       => array(),
		);
	}

	/**
	 * Translatable label for an audience key.
	 *
	 * @param string $key Audience key.
	 * @return string
	 */
	public static function audience_label( $key ): string {
		$labels = array(
			'blind'         => __( 'People who are blind', 'graceful-accessibility-checker' ),
			'low_vision'    => __( 'People with low vision', 'graceful-accessibility-checker' ),
			'colour_blind'  => __( 'People with colour blindness', 'graceful-accessibility-checker' ),
			'deaf'          => __( 'People who are Deaf or hard of hearing', 'graceful-accessibility-checker' ),
			'motor'         => __( 'People with motor disabilities', 'graceful-accessibility-checker' ),
			'cognitive'     => __( 'People with cognitive disabilities', 'graceful-accessibility-checker' ),
			'seizure'       => __( 'People with seizure disorders', 'graceful-accessibility-checker' ),
			'keyboard_only' => __( 'People who use only a keyboard', 'graceful-accessibility-checker' ),
			'older_users'   => __( 'Older people', 'graceful-accessibility-checker' ),
			'everyone'      => __( 'Everyone', 'graceful-accessibility-checker' ),
		);
		return $labels[ (string) $key ] ?? (string) $key;
	}

	/**
	 * Plural title for a count (falls back to "%d × title").
	 *
	 * @param array<string, mixed> $doc   Display doc.
	 * @param int                  $count Count.
	 * @return string
	 */
	public static function count_title( array $doc, int $count ): string {
		if ( is_array( $doc['title_plural'] ?? null ) && ! empty( $doc['title_plural']['singular'] ) ) {
			return sprintf( translate_nooped_plural( $doc['title_plural'], $count, 'graceful-accessibility-checker' ), $count );
		}
		/* translators: 1: number of issues, 2: rule title. */
		return sprintf( __( '%1$s × %2$s', 'graceful-accessibility-checker' ), number_format_i18n( $count ), (string) $doc['title'] );
	}

	/**
	 * Translatable WCAG level label.
	 *
	 * @param string $level Level.
	 * @return string
	 */
	public static function level_label( string $level ): string {
		switch ( $level ) {
			case 'A':
				return __( 'WCAG level A', 'graceful-accessibility-checker' );
			case 'AA':
				return __( 'WCAG level AA', 'graceful-accessibility-checker' );
			case 'AAA':
				return __( 'WCAG level AAA', 'graceful-accessibility-checker' );
			case 'best-practice':
				return __( 'Best practice', 'graceful-accessibility-checker' );
		}
		return '';
	}
}

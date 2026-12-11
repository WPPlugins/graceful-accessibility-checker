/**
 * Collectors: ownership from HTML comment markers, and stable element traits for fingerprints.
 * Runs inside the scan iframe only.
 */

const MARKER = /^\s*graceac:(content|block|widget|shortcode):?(.*?):(start|end)\s*$/;
const CONTENT_MARKER = /^\s*graceac:content:(start|end)\s*$/;

/** Core widget ID bases: these come from WordPress itself, so they count as Theme. */
const CORE_WIDGETS = [
	'archives', 'calendar', 'categories', 'custom_html', 'media_audio', 'media_gallery', 'media_image',
	'media_video', 'meta', 'nav_menu', 'pages', 'recent-comments', 'recent-posts', 'rss', 'search',
	'tag_cloud', 'text', 'block',
];

/**
 * Find all marker ranges in the document.
 *
 * @param {Document} doc
 * @return {Array<{kind:string, detail:string, start:Comment, end:Comment}>} Ranges with their start and end comments.
 */
export function collectRanges( doc ) {
	const walker = doc.createTreeWalker( doc.documentElement, NodeFilter.SHOW_COMMENT );
	const open = new Map();
	const ranges = [];
	let node = walker.nextNode();
	while ( node ) {
		const text = node.nodeValue || '';
		let kind = null;
		let detail = '';
		let edge = null;
		const c = CONTENT_MARKER.exec( text );
		if ( c ) {
			kind = 'content';
			edge = c[ 1 ];
		} else {
			const m = MARKER.exec( text );
			if ( m && m[ 1 ] !== 'content' ) {
				kind = m[ 1 ];
				detail = m[ 2 ];
				edge = m[ 3 ];
			}
		}
		if ( kind ) {
			const key = kind + ':' + detail;
			if ( edge === 'start' ) {
				if ( ! open.has( key ) ) {
					open.set( key, [] );
				}
				open.get( key ).push( node );
			} else if ( open.has( key ) && open.get( key ).length ) {
				const start = open.get( key ).pop();
				ranges.push( { kind, detail, start, end: node } );
			}
		}
		node = walker.nextNode();
	}
	return ranges;
}

/**
 * Is el between start and end?
 *
 * @param {Comment} start
 * @param {Comment} end
 * @param {Node}    el
 * @return {boolean} True when el follows start and precedes end.
 */
export function within( start, end, el ) {
	return Boolean(
		// eslint-disable-next-line no-bitwise -- compareDocumentPosition returns a bitmask.
		start.compareDocumentPosition( el ) & Node.DOCUMENT_POSITION_FOLLOWING &&
			// eslint-disable-next-line no-bitwise -- compareDocumentPosition returns a bitmask.
			end.compareDocumentPosition( el ) & Node.DOCUMENT_POSITION_PRECEDING
	);
}

/**
 * The innermost range of the given kinds that contains el.
 *
 * @param {Array}    ranges
 * @param {Node}     el
 * @param {string[]} kinds
 * @return {Object|null} The innermost matching range, or null.
 */
export function innermost( ranges, el, kinds ) {
	let best = null;
	for ( const r of ranges ) {
		if ( ! kinds.includes( r.kind ) || ! within( r.start, r.end, el ) ) {
			continue;
		}
		// eslint-disable-next-line no-bitwise -- compareDocumentPosition returns a bitmask.
		if ( ! best || best.start.compareDocumentPosition( r.start ) & Node.DOCUMENT_POSITION_FOLLOWING ) {
			best = r;
		}
	}
	return best;
}

/**
 * Ownership for an element (doc 03 §5).
 *
 * @param {Array}  ranges
 * @param {Node}   el
 * @param {string} builder Detected builder slug or ''.
 * @return {{owner:string, owner_detail:string, block:Object|null}} Owner, owner detail and enclosing block range.
 */
export function ownership( ranges, el, builder ) {
	const block = innermost( ranges, el, [ 'block' ] );
	const plug = innermost( ranges, el, [ 'shortcode', 'widget' ] );
	if ( plug ) {
		if ( plug.kind === 'shortcode' ) {
			return { owner: 'plugin', owner_detail: 'shortcode:' + plug.detail, block };
		}
		const base = plug.detail.replace( /-\d+$/, '' );
		const owner = CORE_WIDGETS.includes( base ) ? 'theme' : 'plugin';
		return { owner, owner_detail: 'widget:' + plug.detail, block };
	}
	const content = innermost( ranges, el, [ 'content' ] );
	if ( content ) {
		const detail = block ? block.detail.replace( /:\d+$/, '' ) : '';
		return { owner: builder ? 'builder' : 'content', owner_detail: detail, block };
	}
	const hasContent = ranges.some( ( r ) => r.kind === 'content' );
	return { owner: hasContent ? 'theme' : 'unknown', owner_detail: '', block: null };
}

/**
 * Block name and index from a block range detail "core/image:3".
 *
 * @param {Object|null} block
 * @return {{block_name:string, block_index:number}} Block name and index (-1 when unknown).
 */
export function blockInfo( block ) {
	if ( ! block ) {
		return { block_name: '', block_index: -1 };
	}
	const m = /^(.*):(\d+)$/.exec( block.detail );
	if ( ! m ) {
		return { block_name: block.detail, block_index: -1 };
	}
	return { block_name: m[ 1 ], block_index: parseInt( m[ 2 ], 10 ) };
}

/**
 * Elements in the primary content range(s).
 *
 * @param {Document} doc
 * @param {Array}    ranges
 * @return {Set<Element>} Elements inside a content range.
 */
export function contentElements( doc, ranges ) {
	const set = new Set();
	const contents = ranges.filter( ( r ) => r.kind === 'content' );
	if ( ! contents.length ) {
		return set;
	}
	const all = doc.body ? doc.body.getElementsByTagName( '*' ) : [];
	for ( const el of all ) {
		for ( const r of contents ) {
			if ( within( r.start, r.end, el ) ) {
				set.add( el );
				break;
			}
		}
	}
	return set;
}

const LANDMARK_SELECTOR =
	'main,header,footer,nav,aside,form,[role="main"],[role="banner"],[role="contentinfo"],[role="navigation"],[role="complementary"],[role="search"],[role="region"],[role="form"]';

/**
 * Nearest landmark label (tag or role).
 *
 * @param {Element} el
 * @return {string} Lower-case role or tag name, or '' when not in a landmark.
 */
export function landmark( el ) {
	const lm = el.closest ? el.closest( LANDMARK_SELECTOR ) : null;
	if ( ! lm ) {
		return '';
	}
	return ( lm.getAttribute( 'role' ) || lm.tagName ).toLowerCase();
}

/**
 * URL path of src/href, without query; image size suffixes removed (mirrors the PHP Fingerprint).
 * A file on another host keeps its host (//host/path): the same path on two hosts is two different files.
 *
 * @param {Element} el
 * @return {string} The resource path, or '' when there is none.
 */
export function resourcePath( el ) {
	const raw = el.getAttribute( 'src' ) || el.getAttribute( 'href' ) || el.getAttribute( 'data' ) || '';
	if ( ! raw || raw.startsWith( 'javascript:' ) ) {
		return '';
	}
	try {
		const u = new URL( raw, el.ownerDocument.baseURI );
		const p = u.pathname.replace( /-\d{1,5}x\d{1,5}(?=\.[a-z0-9]{2,5}$)/i, '' ).replace( /-scaled(?=\.[a-z0-9]{2,5}$)/i, '' );
		const here = el.ownerDocument.location ? el.ownerDocument.location.host : '';
		return u.host && u.host.toLowerCase() !== String( here ).toLowerCase() ? '//' + u.host.toLowerCase() + p : p;
	} catch {
		return '';
	}
}

/**
 * Position of el among elements with the same tag inside the same block (or document).
 *
 * @param {Element}     el
 * @param {Object|null} block
 * @return {number} Zero-based position.
 */
export function nthOfType( el, block ) {
	const doc = el.ownerDocument;
	const list = doc.getElementsByTagName( el.tagName );
	let n = 0;
	for ( const other of list ) {
		if ( other === el ) {
			return n;
		}
		if ( ! block || within( block.start, block.end, other ) ) {
			n++;
		}
	}
	return n;
}

/**
 * Strings from axe target/xpath/ancestry arrays (which may nest for shadow DOM).
 *
 * @param {Array|undefined} list
 * @return {string} Space-joined path (at most 1000 characters), or ''.
 */
export function joinPath( list ) {
	if ( ! Array.isArray( list ) ) {
		return '';
	}
	return list
		.map( ( part ) => ( Array.isArray( part ) ? part.join( ' >>> ' ) : String( part ) ) )
		.join( ' ' )
		.slice( 0, 1000 );
}

/**
 * Accessible name and role via axe commons (requires axe.setup()).
 *
 * @param {Object}  axe
 * @param {Element} el
 * @return {{name:string, role:string}} Name and role ('' when unknown).
 */
export function nameAndRole( axe, el ) {
	let name = '';
	let role = '';
	try {
		const vNode = axe.utils.getNodeFromTree( el );
		if ( vNode ) {
			name = axe.commons.text.accessibleTextVirtual( vNode ) || '';
			role = axe.commons.aria.getRole( vNode ) || '';
		}
	} catch {
		// Names are best effort; fingerprints still have other traits.
	}
	return { name: String( name ).slice( 0, 500 ), role: String( role ) };
}

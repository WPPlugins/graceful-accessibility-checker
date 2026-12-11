/**
 * Custom WordPress-focused rules (tag "graceac"), registered with axe.configure().
 * Runs inside the scan iframe only.
 */

import { nameAndRole } from '../collectors.js';

/** Shared state, refreshed before each axe.run() batch. */
export const state = {
	content: new Set(),
	headingSkips: null,
	genericFlagged: null,
};

const lower = ( s ) => String( s || '' ).toLowerCase().replace( /\s+/g, ' ' ).trim();
const bare = ( s ) => lower( s ).replace( /[.,:;!?"'“”‘’()[\]«»…→›>-]+/g, ' ' ).replace( /\s+/g, ' ' ).trim();

const CLICK_HERE = [
	'click here', 'here', 'this', 'link', 'click', 'click this', 'this link', 'tap here', 'click here!',
	'haga clic aquí', 'haz clic aquí', 'clic aquí', 'pulse aquí', 'aquí',
	'cliquez ici', 'cliquer ici', 'ici',
	'hier klicken', 'klicken sie hier', 'hier',
	'clicca qui', 'fai clic qui', 'qui',
	'clique aqui', 'aqui',
	'klik hier',
];

const GENERIC = [
	'read more', 'learn more', 'more', 'continue reading', 'see more', 'find out more', 'more info',
	'more information', 'details', 'view more', 'read more »',
	'leer más', 'más información', 'en savoir plus', 'lire la suite', 'weiterlesen', 'mehr',
	'mehr erfahren', 'leggi tutto', 'scopri di più', 'saiba mais', 'leia mais', 'lees meer', 'meer',
];

const NEW_WINDOW_HINTS = [
	'new tab', 'new window', 'opens in', 'nueva pestaña', 'nueva ventana', 'nouvel onglet',
	'nouvelle fenêtre', 'neuen tab', 'neuem tab', 'neuem fenster', 'neues fenster', 'nuova scheda',
	'nuova finestra', 'nova aba', 'nova guia', 'nova janela', 'nieuw tabblad', 'nieuw venster',
];

const ALT_PREFIXES = [
	'image of', 'picture of', 'photo of', 'photograph of', 'graphic of', 'an image of', 'a picture of',
	'a photo of', 'imagen de', 'foto de', 'image de', 'photo de', 'bild von', 'foto von',
	'immagine di', 'foto di', 'imagem de', 'afbeelding van', 'foto van',
];

const FILE_EXT = /\.(pdf|docx?|xlsx?|pptx?|zip)$/i;
const FILE_WORDS = /\b(pdf|docx?|word|xlsx?|excel|pptx?|powerpoint|zip|download)\b/i;

/**
 * Accessible name of a virtual node.
 *
 * @param {Object} axe
 * @param {Object} vNode
 * @return {string} The accessible name, or '' on failure.
 */
function vName( axe, vNode ) {
	try {
		return axe.commons.text.accessibleTextVirtual( vNode ) || '';
	} catch {
		return '';
	}
}

/**
 * File base name from an image src, without extension, size suffix or "-scaled".
 *
 * @param {string} src
 * @param {string} base
 * @return {string} Normalised base name, or '' on failure.
 */
export function fileBase( src, base ) {
	try {
		const u = new URL( src, base );
		let name = decodeURIComponent( u.pathname.split( '/' ).pop() || '' );
		name = name.replace( /\.[a-z0-9]{2,5}$/i, '' ).replace( /-\d{1,5}x\d{1,5}$/i, '' ).replace( /-scaled$/i, '' ).replace( /-e\d{10,}$/i, '' );
		return bare( name.replace( /[-_+]+/g, ' ' ) );
	} catch {
		return '';
	}
}

/**
 * Does this alt text look like a file name?
 *
 * @param {string} alt
 * @param {string} src
 * @param {string} base
 * @return {boolean} True when the alt text looks like a file name.
 */
export function altLooksLikeFilename( alt, src, base ) {
	const a = String( alt || '' ).trim();
	if ( ! a ) {
		return false;
	}
	if ( /\.(jpe?g|png|gif|webp|avif|svg|heic|bmp|tiff?)$/i.test( a ) ) {
		return true;
	}
	if ( /^(img|dsc|dscn|dscf|dcim|pxl|mvimg|screenshot|screen shot|image|photo|wp)[-_ ]?\d{2,}/i.test( a ) ) {
		return true;
	}
	const fb = fileBase( src, base );
	const na = bare( a.replace( /[-_+]+/g, ' ' ) );
	return fb !== '' && na === fb && /[-_]|\d/.test( a + fb ) && ! /\s/.test( a.trim() );
}

/**
 * Register the custom checks and rules.
 *
 * @param {Object} axe
 */
export function registerRules( axe ) {
	const checks = [
		{
			id: 'graceac-alt-filename-check',
			evaluate( node ) {
				return ! altLooksLikeFilename( node.getAttribute( 'alt' ), node.getAttribute( 'src' ) || '', node.ownerDocument.baseURI );
			},
			metadata: { impact: 'serious', messages: { pass: 'Alt text is not a file name', fail: 'Alt text looks like a file name' } },
		},
		{
			id: 'graceac-alt-prefix-check',
			evaluate( node ) {
				const alt = lower( node.getAttribute( 'alt' ) );
				return ! ALT_PREFIXES.some( ( p ) => alt === p || alt.startsWith( p + ' ' ) );
			},
			metadata: { impact: 'minor', messages: { pass: 'Alt text has no redundant prefix', fail: 'Alt text starts with a phrase like "image of"' } },
		},
		{
			id: 'graceac-click-here-check',
			evaluate( node, options, vNode ) {
				if ( ! CLICK_HERE.includes( bare( vName( axe, vNode ) ) ) ) {
					return true;
				}
				// WCAG 2.4.4 accepts link purpose from its programmatically determined context ("For the opening
				// times, click here"). With such context, a person must judge it.
				return hasLinkContext( node ) ? undefined : false;
			},
			metadata: {
				impact: 'moderate',
				messages: {
					pass: 'Link text is descriptive',
					fail: 'Link text is only "click here" or similar, with no surrounding text to say where it goes',
					incomplete: 'Check that the sentence around this "click here" link makes clear where it goes',
				},
			},
		},
		{
			id: 'graceac-generic-repeated-check',
			evaluate( node ) {
				if ( ! state.genericFlagged ) {
					state.genericFlagged = computeGenericFlagged( axe );
				}
				if ( ! state.genericFlagged.has( node ) ) {
					return true;
				}
				// WCAG 2.4.4 accepts link purpose from its programmatically determined context (the enclosing
				// sentence, paragraph, list item or table cell). With such context, a person must judge it.
				return hasLinkContext( node ) ? undefined : false;
			},
			metadata: {
				impact: 'moderate',
				messages: {
					pass: 'Link text is distinct',
					fail: 'The same generic link text points to different pages, with no surrounding text to tell them apart',
					incomplete: 'Check that the text around each "Read more" link makes clear where it goes',
				},
			},
		},
		{
			id: 'graceac-file-warning-check',
			evaluate( node, options, vNode ) {
				return FILE_WORDS.test( vName( axe, vNode ) ) ? true : undefined;
			},
			metadata: { impact: 'minor', messages: { pass: 'Link mentions the file type', fail: 'Link does not mention the file type', incomplete: 'Check that the link says what kind of file it opens' } },
		},
		{
			id: 'graceac-new-window-check',
			evaluate( node, options, vNode ) {
				let text = lower( vName( axe, vNode ) + ' ' + ( node.getAttribute( 'title' ) || '' ) );
				const described = node.getAttribute( 'aria-describedby' );
				if ( described ) {
					for ( const id of described.split( /\s+/ ) ) {
						const d = node.ownerDocument.getElementById( id );
						if ( d ) {
							text += ' ' + lower( d.textContent );
						}
					}
				}
				return NEW_WINDOW_HINTS.some( ( h ) => text.includes( h ) ) ? true : undefined;
			},
			metadata: { impact: 'minor', messages: { pass: 'Link says it opens a new tab', fail: 'Link opens a new tab without saying so', incomplete: 'Check whether people are told this link opens a new tab or window' } },
		},
		{
			id: 'graceac-autoplay-check',
			evaluate( node ) {
				const tag = node.tagName.toLowerCase();
				if ( tag === 'iframe' ) {
					// Embedded players show their own pause controls unless controls=0 (or Vimeo background mode).
					const src = node.getAttribute( 'src' ) || '';
					return /[?&](controls=0|background=1)\b/i.test( src ) ? false : undefined;
				}
				// WCAG 1.4.2 is met when a mechanism to pause or stop the audio is available: native controls are one.
				return node.hasAttribute( 'controls' ) ? undefined : false;
			},
			metadata: {
				impact: 'serious',
				messages: {
					pass: 'Media does not autoplay with sound',
					fail: 'Media starts playing with sound automatically, with no way to pause it',
					incomplete: 'Media starts with sound; check that it stops within 3 seconds or that the pause control is easy to reach',
				},
			},
		},
		{
			id: 'graceac-placeholder-label-check',
			evaluate( node ) {
				if ( node.getAttribute( 'aria-label' ) && node.getAttribute( 'aria-label' ).trim() ) {
					return true;
				}
				if ( node.getAttribute( 'aria-labelledby' ) || ( node.getAttribute( 'title' ) || '' ).trim() ) {
					return true;
				}
				const labels = node.labels ? Array.from( node.labels ) : [];
				if ( labels.some( ( l ) => l.textContent.trim() ) ) {
					return true;
				}
				return undefined;
			},
			metadata: { impact: 'moderate', messages: { pass: 'Field has a label', fail: 'Field relies on placeholder text only', incomplete: 'This field’s only label is its placeholder text' } },
		},
		{
			id: 'graceac-heading-skip-check',
			evaluate( node ) {
				if ( ! state.headingSkips ) {
					state.headingSkips = computeHeadingSkips( node.ownerDocument );
				}
				return ! state.headingSkips.has( node );
			},
			metadata: { impact: 'moderate', messages: { pass: 'Heading level follows on', fail: 'Heading level skips a level in the content' } },
		},
		{
			id: 'graceac-small-text-check',
			evaluate() {
				return undefined;
			},
			metadata: { impact: 'minor', messages: { pass: 'Text is not very small', fail: 'Text is very small', incomplete: 'Text in the content is smaller than 12 px' } },
		},
	];

	const ref = 'https://www.w3.org/WAI/WCAG22/Understanding/';
	const rules = [
		{
			id: 'graceac-alt-filename',
			selector: 'img[alt]',
			tags: [ 'graceac', 'cat.text-alternatives', 'wcag2a', 'wcag111' ],
			any: [ 'graceac-alt-filename-check' ],
			metadata: { description: 'Alt text should describe the image, not repeat its file name', help: 'Alt text should not be a file name', helpUrl: ref + 'non-text-content.html' },
		},
		{
			id: 'graceac-alt-redundant-prefix',
			selector: 'img[alt]',
			tags: [ 'graceac', 'cat.text-alternatives', 'best-practice' ],
			any: [ 'graceac-alt-prefix-check' ],
			metadata: { description: 'Alt text should not start with "image of" or "picture of"', help: 'Alt text should not start with "image of"', helpUrl: 'https://www.w3.org/WAI/tutorials/images/' },
		},
		{
			id: 'graceac-link-click-here',
			selector: 'a[href], [role="link"]',
			tags: [ 'graceac', 'cat.name-role-value', 'wcag2a', 'wcag244' ],
			any: [ 'graceac-click-here-check' ],
			metadata: { description: 'Link text should say where the link goes', help: 'Link text should not be only "click here"', helpUrl: ref + 'link-purpose-in-context.html' },
		},
		{
			id: 'graceac-link-generic-repeated',
			selector: 'a[href]',
			tags: [ 'graceac', 'cat.name-role-value', 'wcag2a', 'wcag244' ],
			any: [ 'graceac-generic-repeated-check' ],
			metadata: { description: 'Repeated generic link text should be made distinct', help: 'Generic links like "Read more" should be distinct', helpUrl: ref + 'link-purpose-in-context.html' },
		},
		{
			id: 'graceac-link-file-no-warning',
			selector: 'a[href]',
			matches( node ) {
				try {
					return FILE_EXT.test( new URL( node.getAttribute( 'href' ), node.ownerDocument.baseURI ).pathname );
				} catch {
					return false;
				}
			},
			tags: [ 'graceac', 'cat.name-role-value', 'best-practice' ],
			any: [ 'graceac-file-warning-check' ],
			metadata: { description: 'Links to files should say the file type', help: 'Links to documents should mention the file type', helpUrl: 'https://www.w3.org/WAI/WCAG22/Techniques/general/G197' },
		},
		{
			id: 'graceac-link-new-window',
			selector: 'a[href][target]',
			matches( node ) {
				return lower( node.getAttribute( 'target' ) ) === '_blank';
			},
			tags: [ 'graceac', 'cat.name-role-value', 'best-practice' ],
			any: [ 'graceac-new-window-check' ],
			metadata: { description: 'Links that open a new tab should say so', help: 'Links that open a new tab should say so', helpUrl: 'https://www.w3.org/WAI/WCAG22/Techniques/general/G201' },
		},
		{
			id: 'graceac-autoplay-media',
			selector: 'video[autoplay], audio[autoplay], iframe[src]',
			matches( node ) {
				const tag = node.tagName.toLowerCase();
				if ( tag === 'video' ) {
					return ! node.muted && ! node.hasAttribute( 'muted' );
				}
				if ( tag === 'audio' ) {
					return ! node.muted && ! node.hasAttribute( 'muted' );
				}
				const src = node.getAttribute( 'src' ) || '';
				if ( ! /(youtube(-nocookie)?\.com|youtu\.be|vimeo\.com)/i.test( src ) ) {
					return false;
				}
				return /[?&]autoplay=1\b/i.test( src ) && ! /[?&](mute|muted|background)=1\b/i.test( src );
			},
			tags: [ 'graceac', 'cat.time-and-media', 'wcag2a', 'wcag142' ],
			any: [ 'graceac-autoplay-check' ],
			metadata: { description: 'Media should not play sound automatically', help: 'Media should not autoplay with sound', helpUrl: ref + 'audio-control.html' },
		},
		{
			id: 'graceac-placeholder-only-label',
			selector:
				'input:not([type="hidden"]):not([type="submit"]):not([type="button"]):not([type="image"]):not([type="reset"]):not([type="checkbox"]):not([type="radio"]), textarea',
			matches( node ) {
				return Boolean( ( node.getAttribute( 'placeholder' ) || '' ).trim() );
			},
			tags: [ 'graceac', 'cat.forms', 'wcag2a', 'wcag332' ],
			any: [ 'graceac-placeholder-label-check' ],
			metadata: { description: 'Fields should have a visible label, not only placeholder text', help: 'Form fields should not rely on placeholder text as the label', helpUrl: ref + 'labels-or-instructions.html' },
		},
		{
			id: 'graceac-heading-skip-content',
			selector: 'h1, h2, h3, h4, h5, h6, [role="heading"]',
			matches( node ) {
				return state.content.has( node );
			},
			tags: [ 'graceac', 'cat.semantics', 'wcag2a', 'wcag131' ],
			any: [ 'graceac-heading-skip-check' ],
			metadata: { description: 'Headings in your content should not skip levels', help: 'Heading levels in the content should not skip', helpUrl: ref + 'info-and-relationships.html' },
		},
		{
			id: 'graceac-small-text',
			selector: 'p, span, a, li, td, th, div, small, label, figcaption, caption, em, strong, b, i, dd, dt, blockquote, cite, button',
			matches( node ) {
				return state.content.has( node ) && isSmallText( node );
			},
			tags: [ 'graceac', 'cat.sensory-and-visual-cues', 'best-practice' ],
			any: [ 'graceac-small-text-check' ],
			metadata: { description: 'Text in your content should not be very small', help: 'Text should not be smaller than 12 px', helpUrl: ref + 'resize-text.html' },
		},
	];

	axe.configure( { checks, rules } );
	return rules.map( ( r ) => r.id );
}

/**
 * Generic link names reused for different destinations without a distinguishing description.
 *
 * @param {Object} axe
 * @return {Set<Element>} Links to flag.
 */
function computeGenericFlagged( axe ) {
	const groups = new Map();
	const flagged = new Set();
	let links = [];
	try {
		links = axe.utils.querySelectorAll( axe._tree[ 0 ], 'a[href]' );
	} catch {
		return flagged;
	}
	for ( const v of links ) {
		const name = bare( vName( axe, v ) );
		if ( ! GENERIC.includes( name ) ) {
			continue;
		}
		const el = v.actualNode;
		if ( el.getAttribute( 'aria-describedby' ) ) {
			continue;
		}
		let href = '';
		try {
			const u = new URL( el.getAttribute( 'href' ), el.ownerDocument.baseURI );
			href = u.origin + u.pathname + u.search;
		} catch {
			href = el.getAttribute( 'href' );
		}
		if ( ! groups.has( name ) ) {
			groups.set( name, [] );
		}
		groups.get( name ).push( { el, href } );
	}
	for ( const list of groups.values() ) {
		if ( new Set( list.map( ( x ) => x.href ) ).size > 1 ) {
			list.forEach( ( x ) => flagged.add( x.el ) );
		}
	}
	return flagged;
}

/**
 * Whether a link has surrounding text that explains it (WCAG 2.4.4 "programmatically determined link context").
 *
 * @param {Element} link
 * @return {boolean} True when the surrounding text has at least three words.
 */
function hasLinkContext( link ) {
	const box = link.closest( 'p, li, td, th, dd' );
	if ( ! box ) {
		return false;
	}
	const own = ( link.textContent || '' ).trim();
	const around = ( box.textContent || '' ).replace( own, '' ).replace( /[\s\p{P}]+/gu, ' ' ).trim();
	return around.split( ' ' ).filter( Boolean ).length >= 3;
}

/**
 * Headings in the content whose level jumps by more than one from the previous content heading.
 *
 * @param {Document} doc
 * @return {Set<Element>} Headings that skip a level.
 */
function computeHeadingSkips( doc ) {
	const skips = new Set();
	const all = doc.querySelectorAll( 'h1, h2, h3, h4, h5, h6, [role="heading"]' );
	let prev = 0;
	for ( const h of all ) {
		if ( ! state.content.has( h ) ) {
			continue;
		}
		let level = 0;
		if ( /^H[1-6]$/.test( h.tagName ) ) {
			level = parseInt( h.tagName.slice( 1 ), 10 );
		}
		if ( h.getAttribute( 'role' ) === 'heading' ) {
			level = parseInt( h.getAttribute( 'aria-level' ) || '2', 10 ) || 2;
		}
		if ( ! level || ! h.textContent.trim() ) {
			continue;
		}
		if ( prev && level - prev > 1 ) {
			skips.add( h );
		}
		prev = level;
	}
	return skips;
}

/**
 * Visible own text smaller than 12px (excluding sup, sub and short captions).
 *
 * @param {Element} node
 * @return {boolean} True when the element's own text is too small.
 */
function isSmallText( node ) {
	const tag = node.tagName.toLowerCase();
	if ( tag === 'sup' || tag === 'sub' || node.closest( 'sup, sub' ) ) {
		return false;
	}
	let own = '';
	for ( const child of node.childNodes ) {
		if ( child.nodeType === 3 ) {
			own += child.nodeValue;
		}
	}
	own = own.trim();
	if ( ! own ) {
		return false;
	}
	const cap = node.closest( 'figcaption, caption, .wp-element-caption' );
	if ( cap && cap.textContent.trim().length < 40 ) {
		return false;
	}
	const win = node.ownerDocument.defaultView;
	const style = win.getComputedStyle( node );
	if ( style.display === 'none' || style.visibility === 'hidden' || ! node.getClientRects().length ) {
		return false;
	}
	return parseFloat( style.fontSize ) < 12;
}

/**
 * Reset per-batch state; content set stays for the whole scan.
 */
export function resetBatchState() {
	state.headingSkips = null;
	state.genericFlagged = null;
}

export { nameAndRole };

/**
 * Scan runner: graceac.scan.run( target, options ) from any admin screen.
 *
 * 1. Ask the server for a scan token and the page URL (POST graceac/v1/scan-token).
 * 2. Load the page in a hidden, same-origin iframe (scan mode).
 * 3. Inject build/scanner.js into the iframe and wait for origin-checked messages.
 * 4. Save results (POST graceac/v1/scans). Saving never blocks the editor.
 */

const { __ } = wp.i18n;
const apiFetch = wp.apiFetch;
const settings = window.graceacRunner || {};

const LOAD_TIMEOUT_MS = 25000;

let counter = 0;

/**
 * A scan error with a friendly message and a machine code.
 *
 * @param {string} code
 * @param {string} message
 * @return {Error} Error with the message and a `code` property.
 */
function scanError( code, message ) {
	const e = new Error( message );
	e.code = code;
	return e;
}

/**
 * Friendly message for an iframe problem.
 *
 * @param {string} code
 * @return {string} Translated message for the code.
 */
function frameMessage( code ) {
	switch ( code ) {
		case 'blocked':
			return __(
				'The page could not be scanned because your site’s security settings don’t allow its pages to be shown inside the admin (for example a Content-Security-Policy “frame-ancestors” rule or an X-Frame-Options header). The checker needs that to scan, and it doesn’t change your security settings. Nothing was saved. To scan, allow your own site to frame its pages, or ask your host or security plugin.',
				'graceful-accessibility-checker'
			);
		case 'wrong-page':
			return __(
				'The scan couldn’t confirm that it loaded the page you asked to check. It showed something else, such as a maintenance or “coming soon” page, a redirect or a “not found” page, or the page template didn’t show this content. Nothing was saved, and your earlier results are unchanged.',
				'graceful-accessibility-checker'
			);
		case 'stale':
			return __( 'The content was saved again while it was being checked. Nothing was saved; scan again.', 'graceful-accessibility-checker' );
		case 'login':
			return __( 'The page redirected to a login or maintenance page, so it could not be scanned. Check that maintenance mode is off for logged-in editors.', 'graceful-accessibility-checker' );
		case 'cross-origin':
			return __( 'The page is on a different domain from the admin (for example a headless front end or an http/https mismatch), so it cannot be scanned here.', 'graceful-accessibility-checker' );
		default:
			return __( 'The scan could not finish. Try again.', 'graceful-accessibility-checker' );
	}
}

/**
 * Whether this response's sealed markers reached the page body: for a post, its content's start and end markers
 * (in that order); for the latest-posts front page, the main loop marker or a post's content markers.
 *
 * @param {Document} doc
 * @param {string}   seal
 * @param {string}   objectType
 * @return {boolean} True when the expected markers are in the body.
 */
function sealedContentInBody( doc, seal, objectType ) {
	if ( ! doc.body ) {
		return false;
	}
	const walker = doc.createTreeWalker( doc.body, 128 /* NodeFilter.SHOW_COMMENT */ );
	let start = false;
	let end = false;
	let loop = false;
	for ( let n = walker.nextNode(); n; n = walker.nextNode() ) {
		const t = String( n.nodeValue || '' ).trim();
		if ( t === 'graceac:seal:start ' + seal ) {
			start = true;
		} else if ( t === 'graceac:seal:end ' + seal && start ) {
			end = true;
		} else if ( t === 'graceac:seal:loop ' + seal ) {
			loop = true;
		}
	}
	return ( start && end ) || ( objectType === 'front_page' && loop );
}

/**
 * When our content-specific heading rule reports an element, drop axe's page-wide
 * heading-order report for the same element, so editors see (and the score counts) it once.
 *
 * @param {Array<Object>} nodes
 * @return {Array<Object>} Nodes without the duplicate heading-order reports.
 */
function dedupe( nodes ) {
	const key = ( n ) => n.xpath || n.selector;
	const content = new Set( nodes.filter( ( n ) => n.rule_id === 'graceac-heading-skip-content' ).map( key ) );
	return nodes.filter( ( n ) => ! ( n.rule_id === 'heading-order' && content.has( key( n ) ) ) );
}

// Every request stays well under the server's 2 MiB guard; larger results are sent in parts and saved together.
const ONE_REQUEST_BYTES = 1536 * 1024;
const PART_BYTES = 1024 * 1024;
const PART_ATTEMPTS = 3;

/**
 * Size of a value as JSON, in bytes.
 *
 * @param {Object|Array} value
 * @return {number} Bytes.
 */
function jsonBytes( value ) {
	return new TextEncoder().encode( JSON.stringify( value ) ).length;
}

/**
 * Split findings into parts of at most PART_BYTES each (a single larger finding gets a part of its own).
 *
 * @param {Array} nodes
 * @return {Array<Array>} Parts, in order.
 */
function splitParts( nodes ) {
	const parts = [];
	let current = [];
	let size = 2;
	for ( const node of nodes ) {
		const bytes = jsonBytes( node ) + 1;
		if ( current.length && size + bytes > PART_BYTES ) {
			parts.push( current );
			current = [];
			size = 2;
		}
		current.push( node );
		size += bytes;
	}
	if ( current.length ) {
		parts.push( current );
	}
	return parts;
}

/**
 * A random upload ID (32 hex characters).
 *
 * @return {string} Upload ID.
 */
function uploadId() {
	const bytes = new Uint8Array( 16 );
	window.crypto.getRandomValues( bytes );
	return Array.from( bytes, ( b ) => b.toString( 16 ).padStart( 2, '0' ) ).join( '' );
}

/**
 * Whether a failed request may be tried again (network failure or server error; never a refusal or a cancel).
 *
 * @param {Error|Object} e
 * @param {AbortSignal}  signal
 * @return {boolean} Whether to retry.
 */
function retryable( e, signal ) {
	if ( ( signal && signal.aborted ) || ( e && e.name === 'AbortError' ) ) {
		return false;
	}
	const status = e && e.data && e.data.status;
	return ! status || status >= 500;
}

/**
 * Save results: in one request, or in parts followed by the final save. If any part can't be sent, the final save
 * is never made, so the previous results and score stay as they were. The final save is retried like a part.
 *
 * @param {Object}      payload
 * @param {AbortSignal} signal
 * @return {Promise<Object>} Saved scan summary.
 */
async function save( payload, signal ) {
	if ( jsonBytes( payload ) <= ONE_REQUEST_BYTES ) {
		return apiFetch( { path: '/graceac/v1/scans', method: 'POST', data: payload, signal } );
	}
	const parts = splitParts( payload.nodes );
	const upload = uploadId();
	const page = {
		object_type: payload.object_type,
		object_id: payload.object_id,
		token: payload.token,
		proof: payload.proof,
		seal: payload.seal,
		stamp: payload.stamp,
		preview: payload.preview,
		upload,
	};
	for ( let index = 0; index < parts.length; index++ ) {
		for ( let attempt = 1; ; attempt++ ) {
			try {
				await apiFetch( { path: '/graceac/v1/scans/parts', method: 'POST', data: Object.assign( {}, page, { index, nodes: parts[ index ] } ), signal } );
				break;
			} catch ( e ) {
				if ( ! retryable( e, signal ) ) {
					throw e;
				}
				if ( attempt >= PART_ATTEMPTS ) {
					throw scanError( 'upload-failed', __( 'The scan results could not all be sent, so nothing was saved and the previous results were kept. Scan again.', 'graceful-accessibility-checker' ) );
				}
			}
		}
	}
	// The final save may be sent again: the server saves an upload once and returns the original result to a repeat
	// (after a lost reply, or if the first request is still saving).
	const final = Object.assign( {}, payload, { nodes: [], upload, parts: parts.length } );
	for ( let attempt = 1; ; attempt++ ) {
		try {
			return await apiFetch( { path: '/graceac/v1/scans', method: 'POST', data: final, signal } );
		} catch ( e ) {
			if ( attempt >= PART_ATTEMPTS || ! retryable( e, signal ) ) {
				throw e;
			}
		}
	}
}

/**
 * Run one scan.
 *
 * @param {{object_type:string, object_id:number}} target
 * @param {Object}                                 [opts]
 * @param {string}                                 [opts.profile]  'fast' or 'full'.
 * @param {string}                                 [opts.scanType] 'editor_fast', 'full' or 'content_queue'.
 * @param {boolean}                                [opts.preview]  Scan the latest autosave preview.
 * @param {AbortSignal}                            [opts.signal]
 * @return {Promise<Object>} Saved scan summary.
 */
async function run( target, opts = {} ) {
	const profile = opts.profile === 'fast' ? 'fast' : 'full';
	const scanType = opts.scanType || ( profile === 'fast' ? 'editor_fast' : 'full' );
	const started = Date.now();

	const token = await apiFetch( {
		path: '/graceac/v1/scan-token',
		method: 'POST',
		data: {
			object_type: target.object_type,
			object_id: target.object_id || 0,
			preview: Boolean( opts.preview ),
			profile,
		},
		signal: opts.signal,
	} );

	const result = await scanInFrame( token, opts.signal );
	if ( ! result.identity ) {
		throw scanError( 'wrong-page', frameMessage( 'wrong-page' ) );
	}
	const payload = {
		object_type: token.object_type,
		object_id: token.object_id,
		token: token.token,
		scan_type: scanType,
		partial: result.partial,
		nodes: result.nodes,
		rules: result.rules,
		axe_version: result.axeVersion,
		ruleset_hash: result.rulesetHash,
		duration_ms: Date.now() - started,
		page_errors: result.pageErrors,
		proof: result.identity.proof,
		seal: result.identity.seal,
		stamp: result.identity.stamp,
		preview: Boolean( token.preview ),
	};
	let saved;
	try {
		saved = await save( payload, opts.signal );
	} catch ( e ) {
		if ( e && e.code === 'graceac_wrong_page' ) {
			throw scanError( 'wrong-page', frameMessage( 'wrong-page' ) );
		}
		if ( e && e.code === 'graceac_stale' ) {
			throw scanError( 'stale', frameMessage( 'stale' ) );
		}
		throw e;
	}
	return Object.assign( { object_type: token.object_type, object_id: token.object_id }, saved );
}

/**
 * Load the URL in a hidden iframe, inject the scanner and collect results.
 *
 * @param {Object}      token
 * @param {AbortSignal} signal
 * @return {Promise<Object>} Resolves with the collected nodes, rules and scan details.
 */
function scanInFrame( token, signal ) {
	return new Promise( ( resolve, reject ) => {
		const scanId = 'graceac-' + Date.now() + '-' + ++counter;
		const frame = document.createElement( 'iframe' );
		const state = { nodes: [], rules: [], done: [], axeVersion: '', rulesetHash: '', pageErrors: 0, started: false, identity: null };
		let loadTimer = null;
		let budgetTimer = null;
		let finished = false;

		frame.setAttribute( 'title', __( 'Accessibility scan (hidden)', 'graceful-accessibility-checker' ) );
		frame.setAttribute( 'aria-hidden', 'true' );
		frame.setAttribute( 'tabindex', '-1' );
		frame.className = 'graceac-scan-frame';
		// Off-screen but rendered at a desktop width, so layout-dependent checks (contrast, target size) work.
		frame.style.cssText = 'position:fixed;inset-inline-start:-12000px;top:0;width:1280px;height:900px;border:0;pointer-events:none;';

		const cleanup = () => {
			finished = true;
			clearTimeout( loadTimer );
			clearTimeout( budgetTimer );
			window.removeEventListener( 'message', onMessage );
			if ( signal ) {
				signal.removeEventListener( 'abort', onAbort );
			}
			frame.remove();
		};
		const fail = ( code, message ) => {
			if ( finished ) {
				return;
			}
			cleanup();
			reject( scanError( code, message || frameMessage( code ) ) );
		};
		const finish = ( partial ) => {
			if ( finished ) {
				return;
			}
			cleanup();
			const ran = partial ? state.done : state.rules;
			resolve( {
				nodes: dedupe( state.nodes ),
				rules: ran,
				partial: Boolean( partial ),
				identity: state.identity,
				axeVersion: state.axeVersion,
				rulesetHash: state.rulesetHash,
				pageErrors: state.pageErrors,
			} );
		};
		const onAbort = () => fail( 'aborted', __( 'The scan was cancelled.', 'graceful-accessibility-checker' ) );

		function onMessage( event ) {
			if ( event.origin !== window.location.origin || event.source !== frame.contentWindow ) {
				return;
			}
			const data = event.data;
			if ( ! data || typeof data !== 'object' || data.scanId !== scanId ) {
				return;
			}
			if ( data.type === 'graceac:scan:start' ) {
				state.started = true;
				state.rules = Array.isArray( data.rules ) ? data.rules : [];
				state.axeVersion = String( data.axeVersion || '' );
				state.rulesetHash = String( data.rulesetHash || '' );
				clearTimeout( loadTimer );
				budgetTimer = setTimeout( () => finish( true ), Math.max( 1000, token.config.budget_ms || 60000 ) );
			} else if ( data.type === 'graceac:scan:progress' ) {
				if ( Array.isArray( data.nodes ) ) {
					state.nodes.push( ...data.nodes );
				}
				if ( Array.isArray( data.rulesDone ) ) {
					state.done.push( ...data.rulesDone );
				}
				state.pageErrors = data.pageErrors || 0;
			} else if ( data.type === 'graceac:scan:done' ) {
				state.pageErrors = data.pageErrors || 0;
				finish( false );
			} else if ( data.type === 'graceac:scan:error' ) {
				fail( 'scanner', String( data.message || '' ) || frameMessage( 'scanner' ) );
			}
		}

		frame.addEventListener( 'load', () => {
			let doc = null;
			let win = null;
			// A same-site URL that can't be read was refused by the browser (the site forbids framing).
			const sameSite = new URL( token.url, window.location.href ).origin === window.location.origin;
			try {
				win = frame.contentWindow;
				doc = frame.contentDocument;
				// Touching location throws for cross-origin frames (and for pages the browser refused to frame).
				if ( win.location.origin !== window.location.origin ) {
					return fail( 'cross-origin' );
				}
			} catch {
				return fail( sameSite ? 'blocked' : 'cross-origin' );
			}
			if ( ! doc || ! doc.documentElement || ! doc.body || win.location.href === 'about:blank' ) {
				return fail( 'blocked' );
			}
			if ( /\/wp-login\.php/.test( win.location.pathname ) || doc.body.classList.contains( 'login' ) ) {
				return fail( 'login' );
			}
			// Only the verified target page carries the proof. Anything else (maintenance page, redirect, 404,
			// another post) is refused before scanning, and nothing is saved.
			const meta = doc.querySelector( 'meta[name="graceac-scan"]' );
			const parts = meta ? String( meta.getAttribute( 'content' ) || '' ).split( ' ' ) : [];
			const want = token.object_type + '-' + ( token.object_id || 0 );
			if ( parts.length !== 5 || parts[ 0 ] !== want || parts[ 1 ] !== ( token.preview ? 'preview' : 'live' ) || ! /^[a-f0-9]{16}$/.test( parts[ 3 ] ) ) {
				return fail( 'wrong-page' );
			}
			// The server-side proof only says WordPress processed the target. The target's own content must also have
			// reached this page's body: a "coming soon" page can run the content filter for an excerpt in its <head>.
			if ( ! sealedContentInBody( doc, parts[ 3 ], token.object_type ) ) {
				return fail( 'wrong-page' );
			}
			if ( parts[ 2 ] !== token.stamp ) {
				return fail( 'stale' );
			}
			state.identity = { stamp: parts[ 2 ], seal: parts[ 3 ], proof: parts[ 4 ] };
			win.graceacScanConfig = {
				scanId,
				options: token.config.options,
				exclude: token.config.exclude_selectors,
				builder: token.builder || '',
			};
			const script = doc.createElement( 'script' );
			script.src = settings.scannerUrl;
			script.onerror = () => fail( 'scanner', __( 'The scanner script could not be loaded into the page.', 'graceful-accessibility-checker' ) );
			( doc.head || doc.documentElement ).appendChild( script );
		} );

		window.addEventListener( 'message', onMessage );
		if ( signal ) {
			if ( signal.aborted ) {
				return onAbort();
			}
			signal.addEventListener( 'abort', onAbort );
		}
		loadTimer = setTimeout( () => fail( 'blocked' ), LOAD_TIMEOUT_MS );
		frame.src = token.url;
		document.body.appendChild( frame );
	} );
}

window.graceac = window.graceac || {};
window.graceac.scan = { run };
window.graceac.hooks = window.graceac.hooks || wp.hooks.createHooks();

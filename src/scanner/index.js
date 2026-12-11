/**
 * Scanner entry. Injected by the parent window into the same-origin scan iframe only,
 * right after the bundled axe-core (build/scanner.js = axe-core + this file).
 *
 * The parent sets window.graceacScanConfig before injecting the script.
 * Results go back with postMessage to the parent's own origin.
 */

import {
	blockInfo,
	collectRanges,
	contentElements,
	joinPath,
	landmark,
	nameAndRole,
	nthOfType,
	ownership,
	resourcePath,
} from './collectors.js';
import { registerRules, resetBatchState, state } from './rules/index.js';

const BATCH_SIZE = 12;

/**
 * Short, stable hash for the rule set (12 hex chars).
 *
 * @param {string} str
 * @return {string} 12 lower-case hex characters.
 */
function hash12( str ) {
	let h1 = 0x811c9dc5;
	let h2 = 0x01000193;
	for ( let i = 0; i < str.length; i++ ) {
		const c = str.charCodeAt( i );
		// eslint-disable-next-line no-bitwise -- FNV-style hash: XOR and unsigned 32-bit shift are intended.
		h1 = Math.imul( h1 ^ c, 16777619 ) >>> 0;
		// eslint-disable-next-line no-bitwise -- unsigned 32-bit shift is intended.
		h2 = Math.imul( h2 + c, 2654435761 ) >>> 0;
	}
	return ( h1.toString( 16 ).padStart( 8, '0' ) + h2.toString( 16 ).padStart( 8, '0' ) ).slice( 0, 12 );
}

/**
 * The rule IDs a profile runs, in batches.
 *
 * @param {Object} axe
 * @param {Object} runOnly
 * @return {string[]} Rule IDs.
 */
function ruleList( axe, runOnly ) {
	const known = new Set( axe.getRules().map( ( r ) => r.ruleId ) );
	if ( runOnly && runOnly.type === 'rule' ) {
		return ( runOnly.values || [] ).filter( ( id ) => known.has( id ) );
	}
	const tags = runOnly && Array.isArray( runOnly.values ) ? runOnly.values : [ 'wcag2a', 'wcag2aa', 'best-practice', 'graceac' ];
	return axe
		.getRules( tags )
		.filter( ( r ) => ! r.tags.includes( 'experimental' ) && ! r.tags.includes( 'deprecated' ) )
		.map( ( r ) => r.ruleId );
}

/**
 * Valid exclude selectors only (an invalid one would make axe throw).
 *
 * @param {Document} doc
 * @param {string[]} list
 * @return {Array<string[]>} Valid selectors, each wrapped in an array.
 */
function validExcludes( doc, list ) {
	const out = [];
	for ( const sel of list || [] ) {
		try {
			doc.querySelector( sel );
			out.push( [ sel ] );
		} catch {
			// Skip invalid selectors.
		}
	}
	return out;
}

/**
 * Turn axe results into flat node records with ownership and traits.
 *
 * @param {Object} axe
 * @param {Object} results
 * @param {Array}  ranges
 * @param {string} builder
 * @return {Array<Object>} Node records.
 */
function toNodes( axe, results, ranges, builder ) {
	const out = [];
	const add = ( rule, resultType ) => {
		for ( const node of rule.nodes ) {
			const el = node.element;
			if ( ! el || el.nodeType !== 1 ) {
				continue;
			}
			const own = ownership( ranges, el, builder );
			const bi = blockInfo( own.block );
			const nr = nameAndRole( axe, el );
			let data = null;
			if ( rule.id === 'color-contrast' ) {
				const check = ( node.any || [] ).find( ( c ) => c.data && c.data.fgColor );
				if ( check ) {
					data = check.data;
				}
			}
			out.push( {
				rule_id: rule.id,
				result_type: resultType,
				impact: node.impact || rule.impact || 'moderate',
				wcag: rule.tags.filter( ( t ) => /^wcag\d{3,4}$/.test( t ) ),
				selector: joinPath( node.target ),
				xpath: joinPath( node.xpath ),
				ancestry: joinPath( node.ancestry ),
				snippet: String( node.html || '' ).slice( 0, 2048 ),
				summary: String( node.failureSummary || '' ).slice( 0, 1024 ),
				data,
				owner: own.owner,
				owner_detail: own.owner_detail,
				traits: {
					tag: el.tagName.toLowerCase(),
					role: nr.role,
					name: nr.name,
					path: resourcePath( el ),
					landmark: landmark( el ),
					block_name: bi.block_name,
					block_index: bi.block_index,
					nth: nthOfType( el, own.block ),
				},
			} );
		}
	};
	( results.violations || [] ).forEach( ( r ) => add( r, 'violation' ) );
	( results.incomplete || [] ).forEach( ( r ) => add( r, 'review' ) );
	return out;
}

/**
 * Run the scan and post progress and results to the parent.
 */
async function run() {
	const cfg = window.graceacScanConfig || {};
	const axe = window.axe;
	const target = window.parent;
	const origin = window.location.origin;
	const post = ( msg ) => target.postMessage( Object.assign( { scanId: cfg.scanId }, msg ), origin );

	if ( ! axe || ! cfg.scanId ) {
		return;
	}
	let pageErrors = 0;
	window.addEventListener( 'error', () => pageErrors++ );

	try {
		const customIds = registerRules( axe );
		const options = Object.assign( {}, cfg.options || {} );
		const ids = ruleList( axe, options.runOnly );
		// Our custom rules always run in the full profile.
		if ( options.runOnly && options.runOnly.type === 'tag' ) {
			customIds.forEach( ( id ) => ids.includes( id ) || ids.push( id ) );
		}
		delete options.runOnly;

		const doc = window.document;
		const ranges = collectRanges( doc );
		state.content = contentElements( doc, ranges );
		const exclude = validExcludes( doc, cfg.exclude );
		const context = exclude.length ? { include: [ [ 'html' ] ], exclude } : doc;

		post( {
			type: 'graceac:scan:start',
			axeVersion: axe.version,
			rules: ids,
			rulesetHash: hash12( ids.slice().sort().join( ',' ) ),
		} );

		const all = [];
		for ( let i = 0; i < ids.length; i += BATCH_SIZE ) {
			const batch = ids.slice( i, i + BATCH_SIZE );
			resetBatchState();
			const results = await axe.run( context, Object.assign( {}, options, { runOnly: { type: 'rule', values: batch } } ) );
			// Traits need axe's virtual tree, so set it up again briefly.
			axe.setup( doc );
			let nodes;
			try {
				nodes = toNodes( axe, results, ranges, cfg.builder || '' );
			} finally {
				axe.teardown();
			}
			all.push( ...nodes );
			post( { type: 'graceac:scan:progress', nodes, rulesDone: batch, pageErrors } );
		}
		post( { type: 'graceac:scan:done', count: all.length, pageErrors } );
	} catch ( e ) {
		post( { type: 'graceac:scan:error', message: String( ( e && e.message ) || e ).slice( 0, 300 ) } );
	}
}

run();

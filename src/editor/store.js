/**
 * A tiny shared store for the sidebar and the pre-publish panel.
 */

import { __, _n, sprintf } from './i18n.js';
const apiFetch = wp.apiFetch;
const { speak } = wp.a11y;
const { useEffect, useState } = wp.element;

const cfg = window.graceacEditor || {};

let state = {
	status: 'idle', // idle | loading | scanning | error
	error: '',
	data: null,
	message: '',
};
const listeners = new Set();

function set( patch ) {
	state = Object.assign( {}, state, patch );
	listeners.forEach( ( l ) => l( state ) );
}

export function getState() {
	return state;
}

export function useStore() {
	const [ s, setS ] = useState( state );
	useEffect( () => {
		listeners.add( setS );
		setS( state );
		return () => listeners.delete( setS );
	}, [] );
	return s;
}

const path = () => '/graceac/v1/objects/post/' + cfg.postId + '/issues?context=block_editor';

/**
 * Load stored results.
 *
 * @return {Promise<void>}
 */
export async function load() {
	if ( ! state.data ) {
		set( { status: 'loading' } );
	}
	try {
		const data = await apiFetch( { path: path() } );
		set( { data, status: state.status === 'loading' ? 'idle' : state.status } );
	} catch ( e ) {
		set( { status: 'error', error: e.message || __( 'The results could not be loaded.', 'graceful-accessibility-checker' ) } );
	}
}

/**
 * Count open violations (not reviews).
 *
 * @param {Object|null} data
 * @return {number} Number of open violations (0 when there is no data).
 */
export function openViolations( data ) {
	if ( ! data ) {
		return 0;
	}
	return data.issues.filter( ( i ) => i.status === 'open' && i.result_type === 'violation' ).length;
}

/**
 * Run one scan and update the shared state. Never throws.
 *
 * @param {Object} opts { profile, scanType, preview }
 * @return {Promise<{ok:boolean, error:string, partial:boolean}>} The scan outcome.
 */
async function runOne( opts ) {
	set( { status: 'scanning', error: '', message: __( 'Scanning…', 'graceful-accessibility-checker' ) } );
	try {
		const result = await window.graceac.scan.run( { object_type: 'post', object_id: cfg.postId }, opts );
		const data = await apiFetch( { path: path() } );
		const n = openViolations( data );
		let msg;
		if ( result.partial ) {
			// An unfinished scan is never reported as clean.
			msg = sprintf(
				/* translators: %d: number of issues found so far. */
				_n(
					'Scan incomplete: some checks didn’t finish in time, so there may be more issues. %d issue found so far. Run Scan now for a full check.',
					'Scan incomplete: some checks didn’t finish in time, so there may be more issues. %d issues found so far. Run Scan now for a full check.',
					n,
					'graceful-accessibility-checker'
				),
				n
			);
		} else {
			msg = n
				? sprintf(
						/* translators: %d: number of issues. */
						_n( 'Scan finished. %d issue found.', 'Scan finished. %d issues found.', n, 'graceful-accessibility-checker' ),
						n
				  )
				: __( 'Scan finished. No automatically detectable issues found on this page.', 'graceful-accessibility-checker' );
		}
		set( { status: 'idle', data, message: msg } );
		speak( msg, 'polite' );
		return { ok: true, error: '', partial: Boolean( result.partial ) };
	} catch ( e ) {
		const msg = ( e && e.message ) || __( 'The scan could not finish. Try again.', 'graceful-accessibility-checker' );
		set( { status: 'error', error: msg, message: '' } );
		speak( msg, 'assertive' );
		return { ok: false, error: msg, partial: false };
	}
}

// Requests waiting for a scan, grouped by what they ask to scan (view and profile). A group is only ever served
// by a scan that starts after every request in it was made, and only with the options that group asked for.
const waiting = [];
let draining = false;

const viewKey = ( opts ) => [ opts.preview ? 'preview' : 'live', opts.profile === 'fast' ? 'fast' : 'full', opts.scanType || '' ].join( '|' );

async function drain() {
	if ( draining ) {
		return;
	}
	draining = true;
	try {
		while ( waiting.length ) {
			const group = waiting.shift();
			const outcome = await runOne( group.opts );
			group.resolvers.forEach( ( r ) => r( outcome ) );
		}
	} finally {
		draining = false;
	}
}

/**
 * Run a scan. Requests made while a scan runs wait for the next one; identical requests share it. Every caller
 * gets the outcome of a scan of the view it asked for that started after its request. Never throws.
 *
 * @param {Object} opts { profile, scanType, preview }
 * @return {Promise<{ok:boolean, error:string, partial:boolean}>} The scan outcome.
 */
export function scan( opts = {} ) {
	return new Promise( ( resolve ) => {
		const key = viewKey( opts );
		const group = waiting.find( ( g ) => g.key === key );
		if ( group ) {
			group.resolvers.push( resolve );
		} else {
			waiting.push( { key, opts, resolvers: [ resolve ] } );
		}
		drain();
	} );
}

/**
 * Ignore an issue.
 *
 * @param {number} issueId
 * @param {Object} args    { scope, reason, comment, owner_only }
 * @return {Promise<void>}
 */
export async function ignore( issueId, args ) {
	const data = await apiFetch( {
		path: '/graceac/v1/issues/' + issueId + '/ignore',
		method: 'POST',
		data: Object.assign( { context: 'block_editor' }, args ),
	} );
	set( { data } );
	speak( __( 'Issue ignored. You can undo this on the Ignored tab.', 'graceful-accessibility-checker' ), 'polite' );
}

/**
 * Undo an ignore.
 *
 * @param {number} ignoreId
 * @return {Promise<void>}
 */
export async function unignore( ignoreId ) {
	await apiFetch( { path: '/graceac/v1/ignores/' + ignoreId, method: 'DELETE' } );
	await load();
	speak( __( 'Ignore removed. The issue is open again.', 'graceful-accessibility-checker' ), 'polite' );
}

export { cfg };

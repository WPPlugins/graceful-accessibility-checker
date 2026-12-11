/**
 * Sidebar components. Snippets, rule docs and comments are always rendered as text.
 */

import { cfg, ignore, unignore } from './store.js';

import { __, _n, sprintf } from './i18n.js';
const { useState, Fragment } = wp.element;
const { Button, Modal, RadioControl, SelectControl, TextareaControl, CheckboxControl, Notice, PanelBody } = wp.components;
const { select, dispatch } = wp.data;
const { speak } = wp.a11y;

export const IMPACT_ORDER = { critical: 0, serious: 1, moderate: 2, minor: 3 };

export const impactLabel = ( impact ) =>
	( {
		critical: __( 'Critical', 'graceful-accessibility-checker' ),
		serious: __( 'Serious', 'graceful-accessibility-checker' ),
		moderate: __( 'Moderate', 'graceful-accessibility-checker' ),
		minor: __( 'Minor', 'graceful-accessibility-checker' ),
	}[ impact ] || impact );

export const ownerLabel = ( owner ) =>
	( {
		content: __( 'Content', 'graceful-accessibility-checker' ),
		builder: __( 'Builder', 'graceful-accessibility-checker' ),
		theme: __( 'Theme', 'graceful-accessibility-checker' ),
		plugin: __( 'Plugin', 'graceful-accessibility-checker' ),
		unknown: __( 'Unknown', 'graceful-accessibility-checker' ),
	}[ owner ] || owner );

export const ownerHelp = ( owner ) =>
	( {
		content: __( 'Comes from this page’s content. You can fix it here in the editor.', 'graceful-accessibility-checker' ),
		builder: __( 'Comes from content made with your page builder. Fix it in the builder’s editor.', 'graceful-accessibility-checker' ),
		theme: __( 'Comes from your theme’s templates, such as the header or footer. Changes are needed in the theme or its settings.', 'graceful-accessibility-checker' ),
		plugin: __( 'Comes from a plugin’s output, such as a widget, form or shortcode. Check that plugin’s settings or ask its developer.', 'graceful-accessibility-checker' ),
		unknown: __( 'The checker could not tell where this comes from. It is outside the page content.', 'graceful-accessibility-checker' ),
	}[ owner ] || '' );

const reasonLabels = () => ( {
	false_positive: __( 'False positive: this isn’t really a problem', 'graceful-accessibility-checker' ),
	not_applicable: __( 'Not applicable here', 'graceful-accessibility-checker' ),
	decorative: __( 'Decorative: it adds no information', 'graceful-accessibility-checker' ),
	will_fix_later: __( 'Will fix later', 'graceful-accessibility-checker' ),
	other: __( 'Other', 'graceful-accessibility-checker' ),
} );

const scopeLabels = () => ( {
	element: __( 'This element', 'graceful-accessibility-checker' ),
	rule_on_object: __( 'This rule on this page', 'graceful-accessibility-checker' ),
	global_rule: __( 'This rule everywhere', 'graceful-accessibility-checker' ),
} );

const NEW_TAB = () => __( '(opens in a new tab)', 'graceful-accessibility-checker' );

/**
 * External link with a visible-to-screen-readers new tab hint.
 *
 * @param {Object} props          Component props.
 * @param {string} props.href     Link URL.
 * @param {string} props.children Link text.
 */
function ExtLink( { href, children } ) {
	return (
		<a href={ href } target="_blank" rel="noopener noreferrer">
			{ children }
			<span className="screen-reader-text"> { NEW_TAB() }</span>
		</a>
	);
}

/**
 * Select the block an issue belongs to.
 *
 * @param {Object}                issue
 * @param {(msg: string) => void} setMsg Receives the message shown when the block can't be found.
 */
export function selectBlock( issue, setMsg ) {
	const blocks = select( 'core/block-editor' ).getBlocks();
	const name = ( issue.owner_detail || '' ).replace( /:\d+$/, '' );
	const index = issue.block_index;
	let target = null;
	if ( typeof index === 'number' && index >= 0 && blocks[ index ] && blocks[ index ].name === name ) {
		target = blocks[ index ];
	}
	if ( ! target && name ) {
		target = blocks.find( ( b ) => b.name === name ) || null;
	}
	if ( ! target ) {
		const msg = __( 'That block could not be found. The page may have changed since the last scan; save to scan again.', 'graceful-accessibility-checker' );
		setMsg( msg );
		speak( msg, 'assertive' );
		return;
	}
	dispatch( 'core/block-editor' ).selectBlock( target.clientId, 0 );
}

/**
 * After an ignore or an Undo, the control that had focus is removed together with its issue, so focus would
 * fall back to the page. Move it to the selected tab, whose label carries the updated counts. Only when focus
 * was actually lost; never moves focus away from somewhere valid.
 */
function keepFocus() {
	window.setTimeout( () => {
		const tab = document.querySelector( '.graceac-sidebar .graceac-tabs [role="tab"][aria-selected="true"]' ) || document.querySelector( '.graceac-tabs [role="tab"][aria-selected="true"]' );
		if ( ! tab ) {
			return;
		}
		const doc = tab.ownerDocument;
		const active = doc.activeElement;
		if ( active && active !== doc.body && doc.contains( active ) ) {
			return;
		}
		tab.focus();
	}, 100 );
}

/**
 * The ignore dialog.
 *
 * @param {Object}      props         Component props.
 * @param {Object}      props.issue   The issue to ignore.
 * @param {Object|null} props.doc     Guidance for the issue's rule.
 * @param {() => void}  props.onClose Called when the dialog closes.
 */
export function IgnoreDialog( { issue, doc, onClose } ) {
	const [ scope, setScope ] = useState( 'element' );
	const [ reason, setReason ] = useState( '' );
	const [ comment, setComment ] = useState( '' );
	const [ ownerOnly, setOwnerOnly ] = useState( false );
	const [ error, setError ] = useState( '' );
	const [ busy, setBusy ] = useState( false );

	const scopes = scopeLabels();
	const options = [ { label: scopes.element, value: 'element' }, { label: scopes.rule_on_object, value: 'rule_on_object' } ];
	if ( cfg.canManage ) {
		options.push( { label: scopes.global_rule, value: 'global_rule' } );
	}
	const reasons = reasonLabels();

	const submit = async ( event ) => {
		event.preventDefault();
		if ( ! reason ) {
			setError( __( 'Choose a reason.', 'graceful-accessibility-checker' ) );
			return;
		}
		setBusy( true );
		try {
			await ignore( issue.id, { scope, reason, comment, owner_only: scope === 'global_rule' && ownerOnly } );
			onClose();
			keepFocus();
		} catch ( e ) {
			setError( e.message || __( 'The ignore could not be saved.', 'graceful-accessibility-checker' ) );
			setBusy( false );
		}
	};

	return (
		<Modal title={ __( 'Ignore this issue', 'graceful-accessibility-checker' ) } onRequestClose={ onClose } className="graceac-modal">
			<form onSubmit={ submit }>
				<p className="graceac-modal__issue">{ doc ? doc.title : issue.rule_id }</p>
				<RadioControl label={ __( 'What to ignore', 'graceful-accessibility-checker' ) } selected={ scope } options={ options } onChange={ setScope } />
				{ scope === 'global_rule' && (
					<CheckboxControl
						label={ sprintf(
							/* translators: %s: where the issue comes from, e.g. "Theme". */
							__( 'Only when it comes from: %s', 'graceful-accessibility-checker' ),
							ownerLabel( issue.owner )
						) }
						checked={ ownerOnly }
						onChange={ setOwnerOnly }
					/>
				) }
				<SelectControl
					label={ __( 'Reason (required)', 'graceful-accessibility-checker' ) }
					value={ reason }
					onChange={ ( v ) => {
						setReason( v );
						setError( '' );
					} }
					options={ [ { label: __( 'Choose a reason…', 'graceful-accessibility-checker' ), value: '' } ].concat( Object.keys( reasons ).map( ( k ) => ( { label: reasons[ k ], value: k } ) ) ) }
				/>
				<TextareaControl label={ __( 'Comment (optional)', 'graceful-accessibility-checker' ) } value={ comment } onChange={ setComment } maxLength={ 1000 } />
				{ error && (
					<p className="graceac-error" role="alert">
						{ error }
					</p>
				) }
				<div className="graceac-modal__actions">
					<Button variant="tertiary" onClick={ onClose }>
						{ __( 'Cancel', 'graceful-accessibility-checker' ) }
					</Button>
					<Button variant="primary" type="submit" isBusy={ busy }>
						{ __( 'Ignore', 'graceful-accessibility-checker' ) }
					</Button>
				</div>
			</form>
		</Modal>
	);
}

/**
 * Guidance for a rule (shown once per group).
 *
 * @param {Object}      props            Component props.
 * @param {Object|null} props.doc        Guidance for the rule.
 * @param {boolean}     props.reviewMode Whether to show the notes for manual review.
 */
function Guidance( { doc, reviewMode } ) {
	const [ open, setOpen ] = useState( false );
	if ( ! doc ) {
		return null;
	}
	const id = 'graceac-why-' + doc.id;
	return (
		<div className="graceac-guidance">
			{ doc.summary && <p>{ doc.summary }</p> }
			{ reviewMode && doc.notes_for_review && (
				<p>
					<strong>{ __( 'What to check:', 'graceful-accessibility-checker' ) }</strong> { doc.notes_for_review }
				</p>
			) }
			{ doc.why_it_matters && (
				<Fragment>
					<Button variant="link" aria-expanded={ open } aria-controls={ id } onClick={ () => setOpen( ! open ) }>
						{ __( 'Why it matters', 'graceful-accessibility-checker' ) }
					</Button>
					<div id={ id } hidden={ ! open }>
						<p>{ doc.why_it_matters }</p>
						{ doc.who_is_affected && doc.who_is_affected.length > 0 && (
							<Fragment>
								<p className="graceac-subhead">{ __( 'Who is affected', 'graceful-accessibility-checker' ) }</p>
								<ul className="graceac-bullets">
									{ doc.who_is_affected.map( ( w ) => (
										<li key={ w }>{ w }</li>
									) ) }
								</ul>
							</Fragment>
						) }
					</div>
				</Fragment>
			) }
			{ doc.how_to_fix && (
				<Fragment>
					<p className="graceac-subhead">{ __( 'How to fix', 'graceful-accessibility-checker' ) }</p>
					<p>{ doc.how_to_fix }</p>
				</Fragment>
			) }
			{ doc.theme && <p>{ doc.theme }</p> }
			{ doc.code_example && (
				<pre className="graceac-code">
					<code>{ doc.code_example }</code>
				</pre>
			) }
			<p className="graceac-refs">
				{ ( doc.references || [] ).map( ( r ) => (
					<span key={ r.url }>
						<ExtLink href={ r.url }>{ r.title }</ExtLink>{ ' ' }
					</span>
				) ) }
				{ doc.help_url && (
					<ExtLink href={ doc.help_url }>{ __( 'Technical details', 'graceful-accessibility-checker' ) }</ExtLink>
				) }
			</p>
		</div>
	);
}

/**
 * One instance of an issue.
 *
 * @param {Object}                                    props           Component props.
 * @param {Object}                                    props.issue     The issue instance.
 * @param {Object|null}                               props.doc       Guidance for the issue's rule.
 * @param {Object|null}                               props.ignoreRow The ignore that applies (ignored tab only), or null.
 * @param {boolean}                                   props.canIgnore Whether the user may ignore or restore issues.
 * @param {(issue: Object, doc: Object|null) => void} props.onIgnore  Called to open the ignore dialog.
 */
function Instance( { issue, doc, ignoreRow, canIgnore, onIgnore } ) {
	const [ msg, setMsg ] = useState( '' );
	const blockName = ( issue.owner_detail || '' ).indexOf( '/' ) > 0 && ( issue.owner === 'content' || issue.owner === 'builder' );
	const reasons = reasonLabels();
	const scopes = scopeLabels();
	return (
		<li className="graceac-instance">
			<p className="graceac-owner">
				<span className="graceac-owner__label">{ ownerLabel( issue.owner ) }</span>
				{ issue.owner_detail ? <span className="graceac-owner__detail"> · { issue.owner_detail }</span> : null }
				<span className="graceac-owner__help">{ ownerHelp( issue.owner ) }</span>
			</p>
			{ issue.snippet && (
				<pre className="graceac-code graceac-snippet">
					<code>{ issue.snippet }</code>
				</pre>
			) }
			{ ignoreRow && ignoreRow.id > 0 && (
				<p className="graceac-ignored-meta">
					{ typeof ignoreRow.user === 'string' && typeof ignoreRow.created_at === 'string'
						? sprintf(
								/* translators: 1: what was ignored, 2: reason, 3: user name, 4: date. */
								__( 'Ignored (%1$s): %2$s. By %3$s on %4$s.', 'graceful-accessibility-checker' ),
								scopes[ ignoreRow.scope ] || ignoreRow.scope,
								reasons[ ignoreRow.reason ] || ignoreRow.reason,
								ignoreRow.user || __( 'a deleted user', 'graceful-accessibility-checker' ),
								new Date( ignoreRow.created_at.replace( ' ', 'T' ) + 'Z' ).toLocaleDateString()
						  )
						: sprintf(
								/* translators: 1: what was ignored, 2: reason. */
								__( 'Ignored (%1$s): %2$s.', 'graceful-accessibility-checker' ),
								scopes[ ignoreRow.scope ] || ignoreRow.scope,
								reasons[ ignoreRow.reason ] || ignoreRow.reason
						  ) }
					{ ignoreRow.comment ? ' ' + ignoreRow.comment : '' }
				</p>
			) }
			<div className="graceac-actions">
				{ blockName && ! ignoreRow && (
					<Button variant="secondary" size="small" onClick={ () => selectBlock( issue, setMsg ) }>
						{ __( 'Select block', 'graceful-accessibility-checker' ) }
					</Button>
				) }
				{ canIgnore && ! ignoreRow && (
					<Button variant="tertiary" size="small" onClick={ () => onIgnore( issue, doc ) }>
						{ __( 'Ignore…', 'graceful-accessibility-checker' ) }
					</Button>
				) }
				{ ignoreRow && ignoreRow.id > 0 && ( ignoreRow.scope !== 'global_rule' || cfg.canManage ) && canIgnore && (
					<Button variant="secondary" size="small" onClick={ () => unignore( ignoreRow.id ).then( keepFocus ) }>
						{ __( 'Undo', 'graceful-accessibility-checker' ) }
					</Button>
				) }
			</div>
			{ msg && <p className="graceac-error">{ msg }</p> }
		</li>
	);
}

/**
 * Issues grouped by rule.
 *
 * @param {Object}        props           Component props.
 * @param {Array<Object>} props.issues    Issues to show.
 * @param {Object}        props.rules     Guidance keyed by rule ID.
 * @param {Array<Object>} props.ignores   Ignore records for the post.
 * @param {string}        props.mode      'open', 'review' or 'ignored'.
 * @param {boolean}       props.canIgnore Whether the user may ignore or restore issues.
 * @param {string}        props.emptyText Text shown when there are no issues.
 */
export function IssueGroups( { issues, rules, ignores, mode, canIgnore, emptyText } ) {
	const [ dialog, setDialog ] = useState( null );
	if ( ! issues.length ) {
		return <p className="graceac-empty">{ emptyText }</p>;
	}
	const groups = new Map();
	for ( const issue of issues ) {
		if ( ! groups.has( issue.rule_id ) ) {
			groups.set( issue.rule_id, [] );
		}
		groups.get( issue.rule_id ).push( issue );
	}
	const sorted = Array.from( groups.entries() ).sort( ( a, b ) => {
		const ia = Math.min( ...a[ 1 ].map( ( i ) => IMPACT_ORDER[ i.impact ] ?? 9 ) );
		const ib = Math.min( ...b[ 1 ].map( ( i ) => IMPACT_ORDER[ i.impact ] ?? 9 ) );
		return ia - ib || b[ 1 ].length - a[ 1 ].length;
	} );

	const ignoreFor = ( issue ) => {
		const list = ignores || [];
		return (
			list.find( ( g ) => g.scope === 'element' && g.fingerprint === issue.fingerprint && g.object_id === issue.object_id && g.rule_id === issue.rule_id ) ||
			list.find( ( g ) => g.scope === 'rule_on_object' && g.rule_id === issue.rule_id && g.object_id === issue.object_id ) ||
			list.find( ( g ) => g.scope === 'global_rule' && g.rule_id === issue.rule_id && ( ! g.owner_filter || g.owner_filter === issue.owner ) ) ||
			null
		);
	};

	return (
		<div className="graceac-groups">
			{ sorted.map( ( [ ruleId, list ] ) => {
				const doc = rules[ ruleId ];
				const worst = list.slice().sort( ( a, b ) => ( IMPACT_ORDER[ a.impact ] ?? 9 ) - ( IMPACT_ORDER[ b.impact ] ?? 9 ) )[ 0 ].impact;
				const title = ( doc && doc.title ) || ruleId;
				const label = sprintf(
					/* translators: 1: severity, 2: issue title, 3: number of instances. */
					__( '%1$s: %2$s (%3$d)', 'graceful-accessibility-checker' ),
					mode === 'review' ? __( 'Needs review', 'graceful-accessibility-checker' ) : impactLabel( worst ),
					title,
					list.length
				);
				return (
					<PanelBody key={ ruleId } title={ label } initialOpen={ false } className={ 'graceac-group graceac-impact--' + worst }>
						{ doc && doc.wcag && doc.wcag.length > 0 && (
							<p className="graceac-wcag">
								{ sprintf(
									/* translators: %s: WCAG success criteria, e.g. "1.1.1". */
									__( 'WCAG %s', 'graceful-accessibility-checker' ),
									doc.wcag.join( ', ' )
								) }
								{ doc.wcag_level && doc.wcag_level !== 'best-practice' ? ' (' + doc.wcag_level + ')' : '' }
							</p>
						) }
						{ doc && doc.wcag_level === 'best-practice' && <p className="graceac-wcag">{ __( 'Best practice', 'graceful-accessibility-checker' ) }</p> }
						<Guidance doc={ doc } reviewMode={ mode === 'review' } />
						<p className="graceac-subhead">
							{ sprintf(
								/* translators: %d: number of places. */
								_n( 'Found in %d place', 'Found in %d places', list.length, 'graceful-accessibility-checker' ),
								list.length
							) }
						</p>
						<ol className="graceac-instances">
							{ list.map( ( issue ) => (
								<Instance
									key={ issue.id }
									issue={ issue }
									doc={ doc }
									ignoreRow={ mode === 'ignored' ? ignoreFor( issue ) || { id: 0, scope: '', reason: '', user: '', created_at: issue.updated_at, comment: '' } : null }
									canIgnore={ canIgnore }
									onIgnore={ ( i, d ) => setDialog( { issue: i, doc: d } ) }
								/>
							) ) }
						</ol>
					</PanelBody>
				);
			} ) }
			{ dialog && <IgnoreDialog issue={ dialog.issue } doc={ dialog.doc } onClose={ () => setDialog( null ) } /> }
		</div>
	);
}

export { Notice, ExtLink };

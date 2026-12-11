/**
 * Block editor: "Accessibility" sidebar, scan after save, and the pre-publish check.
 */

import { cfg, load, openViolations, scan, useStore } from './store.js';
import { IMPACT_ORDER, IssueGroups, Notice, impactLabel, ownerLabel } from './components.js';

import { __, _n, sprintf } from './i18n.js';
const { useEffect, useState, Fragment } = wp.element;
const { Button, PanelBody, Spinner, TabPanel } = wp.components;
const { registerPlugin } = wp.plugins;
const { select, subscribe, dispatch, useSelect } = wp.data;

const editorPkg = wp.editor || {};
const editPostPkg = wp.editPost || {};
const PluginSidebar = editorPkg.PluginSidebar || editPostPkg.PluginSidebar;
const PluginSidebarMoreMenuItem = editorPkg.PluginSidebarMoreMenuItem || editPostPkg.PluginSidebarMoreMenuItem;
const PluginPrePublishPanel = editorPkg.PluginPrePublishPanel || editPostPkg.PluginPrePublishPanel;

const SIDEBAR = 'graceac-sidebar';
const PREPUBLISH_BUDGET_MS = 6000;

const FIX_HERE = [ 'content', 'builder' ];

function urgentCount( data ) {
	if ( ! data ) {
		return 0;
	}
	return data.issues.filter( ( i ) => i.status === 'open' && i.result_type === 'violation' && ( i.impact === 'critical' || i.impact === 'serious' ) ).length;
}

function Icon( { count } ) {
	return (
		<span className="graceac-icon">
			<svg width="24" height="24" viewBox="0 0 24 24" aria-hidden="true" focusable="false">
				<path d="M12 2a2 2 0 1 1 0 4 2 2 0 0 1 0-4zm8 6.2-5.2.8v4.4l2.3 7.4-1.9.6-2.4-7h-1.6l-2.4 7-1.9-.6 2.3-7.4V9l-5.2-.8.3-1.9L12 7.5l7.7-1.2.3 1.9z" />
			</svg>
			{ count > 0 && (
				<span className="graceac-badge" aria-hidden="true">
					{ count > 99 ? '99+' : count }
				</span>
			) }
		</span>
	);
}

function ScoreHeader( { s } ) {
	const data = s.data;
	const last = data && data.last_scan;
	return (
		<div className="graceac-header">
			{ data && data.score !== null ? (
				<p className="graceac-score">
					<span className="graceac-score__label">{ __( 'Accessibility score (automated checks)', 'graceful-accessibility-checker' ) }</span>
					<span className="graceac-score__value">
						{ sprintf(
							/* translators: %d: score from 0 to 100. */
							__( '%d / 100', 'graceful-accessibility-checker' ),
							data.score
						) }
					</span>
				</p>
			) : (
				<p>{ s.status === 'loading' ? __( 'Loading results…', 'graceful-accessibility-checker' ) : __( 'This page has not been scanned yet. Save it or click Scan now.', 'graceful-accessibility-checker' ) }</p>
			) }
			{ last && (
				<p className="graceac-meta">
					{ sprintf(
						/* translators: %s: date and time of the last scan. */
						__( 'Last scan: %s', 'graceful-accessibility-checker' ),
						new Date( last.created_at ).toLocaleString()
					) }
					{ last.partial ? ' ' + __( '(some checks did not finish)', 'graceful-accessibility-checker' ) : '' }
				</p>
			) }
			{ cfg.overviewUrl && (
				<p className="graceac-meta">
					<a href={ cfg.overviewUrl }>{ __( 'What this score means', 'graceful-accessibility-checker' ) }</a>
				</p>
			) }
			<div className="graceac-scan-row">
				<Button
					variant="secondary"
					isBusy={ s.status === 'scanning' }
					aria-disabled={ s.status === 'scanning' }
					onClick={ () => s.status !== 'scanning' && scan( { profile: 'full', scanType: 'full' } ) }
				>
					{ s.status === 'scanning' ? __( 'Scanning…', 'graceful-accessibility-checker' ) : __( 'Scan now', 'graceful-accessibility-checker' ) }
				</Button>
				{ s.status === 'scanning' && <Spinner /> }
			</div>
			<p className="graceac-status" aria-hidden="true">
				{ s.status !== 'scanning' ? s.message : '' }
			</p>
			{ s.status === 'error' && (
				<Notice status="error" isDismissible={ false }>
					{ s.error }
				</Notice>
			) }
		</div>
	);
}

function SidebarBody() {
	const s = useStore();
	const data = s.data;
	const issues = data ? data.issues : [];
	const rules = data ? data.rules : {};
	const ignores = data ? data.ignores : [];
	const canIgnore = Boolean( data && data.can && data.can.ignore );

	const fixHere = issues.filter( ( i ) => i.status === 'open' && i.result_type === 'violation' && FIX_HERE.includes( i.owner ) );
	const elsewhere = issues.filter( ( i ) => i.status === 'open' && i.result_type === 'violation' && ! FIX_HERE.includes( i.owner ) );
	const review = issues.filter( ( i ) => i.status === 'open' && i.result_type === 'review' );
	const ignored = issues.filter( ( i ) => i.status === 'ignored' );

	const tab = ( name, title, n ) => ( {
		name,
		title: sprintf(
			/* translators: 1: tab name, 2: count. */
			__( '%1$s (%2$d)', 'graceful-accessibility-checker' ),
			title,
			n
		),
	} );
	const tabs = [
		tab( 'fix', __( 'Fix here', 'graceful-accessibility-checker' ), fixHere.length ),
		tab( 'theme', __( 'Theme & plugins', 'graceful-accessibility-checker' ), elsewhere.length ),
		tab( 'review', __( 'Needs review', 'graceful-accessibility-checker' ), review.length ),
		tab( 'ignored', __( 'Ignored', 'graceful-accessibility-checker' ), ignored.length ),
	];
	const noneText =
		data && data.last_scan && data.last_scan.partial
			? __( 'None found so far. The last scan didn’t finish, so some checks didn’t run. Run Scan now for a full check.', 'graceful-accessibility-checker' )
			: __( 'No automatically detectable issues found here.', 'graceful-accessibility-checker' );

	return (
		<div className="graceac-sidebar">
			<PanelBody>
				<ScoreHeader s={ s } />
			</PanelBody>
			{ data && data.last_scan && (
				<TabPanel className="graceac-tabs" tabs={ tabs } initialTabName="fix">
					{ ( t ) => (
						<div className="graceac-tab">
							{ t.name === 'fix' && <IssueGroups issues={ fixHere } rules={ rules } ignores={ ignores } mode="open" canIgnore={ canIgnore } emptyText={ noneText } /> }
							{ t.name === 'theme' && (
								<Fragment>
									<p className="graceac-tab-intro">{ __( 'These come from your theme, plugins or other parts of the site outside this page’s content.', 'graceful-accessibility-checker' ) }</p>
									<IssueGroups issues={ elsewhere } rules={ rules } ignores={ ignores } mode="open" canIgnore={ canIgnore } emptyText={ noneText } />
								</Fragment>
							) }
							{ t.name === 'review' && (
								<Fragment>
									<p className="graceac-tab-intro">{ __( 'Automated checks could not decide these. Check them yourself. They don’t lower the score.', 'graceful-accessibility-checker' ) }</p>
									<IssueGroups issues={ review } rules={ rules } ignores={ ignores } mode="review" canIgnore={ canIgnore } emptyText={ __( 'Nothing needs review.', 'graceful-accessibility-checker' ) } />
								</Fragment>
							) }
							{ t.name === 'ignored' && (
								<IssueGroups issues={ ignored } rules={ rules } ignores={ ignores } mode="ignored" canIgnore={ canIgnore } emptyText={ __( 'No ignored issues.', 'graceful-accessibility-checker' ) } />
							) }
						</div>
					) }
				</TabPanel>
			) }
			<p className="graceac-footnote">{ __( 'Automated checks find many common issues, but not all. Manual and screen reader testing is still needed.', 'graceful-accessibility-checker' ) }</p>
		</div>
	);
}

/**
 * Scan after each successful manual save (never blocks saving).
 */
function useScanOnSave() {
	useEffect( () => {
		let wasSaving = false;
		let wasAutosave = false;
		return subscribe( () => {
			const ed = select( 'core/editor' );
			if ( ! ed ) {
				return;
			}
			const saving = ed.isSavingPost();
			if ( saving && ! wasSaving ) {
				wasAutosave = ed.isAutosavingPost();
			}
			if ( wasSaving && ! saving && ! wasAutosave && ed.didPostSaveRequestSucceed() ) {
				const status = ed.getEditedPostAttribute( 'status' );
				if ( status !== 'auto-draft' ) {
					scan( { profile: cfg.profile, scanType: cfg.profile === 'full' ? 'full' : 'editor_fast' } );
				}
			}
			wasSaving = saving;
		} );
	}, [] );
}

function openSidebar() {
	const ep = dispatch( 'core/edit-post' );
	const ed = dispatch( 'core/editor' );
	if ( ed && ed.closePublishSidebar ) {
		ed.closePublishSidebar();
	} else if ( ep && ep.closePublishSidebar ) {
		ep.closePublishSidebar();
	}
	if ( ep && ep.openGeneralSidebar ) {
		ep.openGeneralSidebar( 'graceac/' + SIDEBAR );
	}
}

function meetsThreshold( impact ) {
	if ( cfg.threshold === 'any' ) {
		return true;
	}
	if ( cfg.threshold === 'critical' ) {
		return impact === 'critical';
	}
	return IMPACT_ORDER[ impact ] <= IMPACT_ORDER.serious;
}

/**
 * Pre-publish check. Every time the publish panel opens, the version being published is saved (autosave) and
 * checked. Until that check succeeds the panel says so; it never presents old results as current.
 * The Publish button always stays usable.
 */
function PrePublish() {
	const s = useStore();
	const [ check, setCheck ] = useState( { status: 'idle', error: '' } );
	const isOpen = useSelect( ( sel ) => {
		// WordPress 6.6+ keeps this in core/editor; 6.5 has it in core/edit-post.
		const ed = sel( 'core/editor' );
		if ( ed && ed.isPublishSidebarOpened ) {
			return Boolean( ed.isPublishSidebarOpened() );
		}
		const ep = sel( 'core/edit-post' );
		return Boolean( ep && ep.isPublishSidebarOpened && ep.isPublishSidebarOpened() );
	}, [] );

	useEffect( () => {
		if ( ! isOpen ) {
			return;
		}
		let cancelled = false;
		setCheck( { status: 'checking', error: '' } );
		const timer = setTimeout( () => {
			if ( ! cancelled ) {
				setCheck( ( c ) => ( c.status === 'checking' ? { status: 'slow', error: '' } : c ) );
			}
		}, PREPUBLISH_BUDGET_MS );
		( async () => {
			let result;
			const content = select( 'core/editor' ).getEditedPostContent();
			try {
				if ( select( 'core/editor' ).isEditedPostDirty() ) {
					await dispatch( 'core/editor' ).autosave();
				}
				result = await scan( { profile: 'fast', scanType: 'editor_fast', preview: true } );
			} catch ( e ) {
				result = { ok: false, error: ( e && e.message ) || '' };
			}
			if ( ! cancelled ) {
				clearTimeout( timer );
				// Edits made while checking mean the result is for an older version.
				const changed = select( 'core/editor' ).getEditedPostContent() !== content;
				let status = 'failed';
				if ( result.ok ) {
					// A scan that ran out of time is incomplete, never "no issues".
					if ( changed ) {
						status = 'changed';
					} else if ( result.partial ) {
						status = 'incomplete';
					} else {
						status = 'fresh';
					}
				}
				setCheck( { status, error: result.ok ? '' : result.error || '' } );
			}
		} )();
		return () => {
			cancelled = true;
			clearTimeout( timer );
		};
	}, [ isOpen ] );

	const fresh = check.status === 'fresh';
	const issues = s.data ? s.data.issues.filter( ( i ) => i.status === 'open' && i.result_type === 'violation' && meetsThreshold( i.impact ) ) : [];
	const rules = s.data ? s.data.rules : {};
	const byRule = new Map();
	issues.forEach( ( i ) => byRule.set( i.rule_id, ( byRule.get( i.rule_id ) || [] ).concat( [ i ] ) ) );

	let note = null;
	if ( check.status === 'failed' ) {
		note = (
			<p className="graceac-error" role="alert">
				{ __( 'The check couldn’t run for this version, so it hasn’t been checked.', 'graceful-accessibility-checker' ) } { check.error }{ ' ' }
				{ issues.length ? __( 'The issues below are from an earlier check and may be outdated.', 'graceful-accessibility-checker' ) : '' }
			</p>
		);
	} else if ( check.status === 'incomplete' ) {
		note = (
			<p role="status">
				{ __( 'The check didn’t finish in time, so this version was only partly checked and there may be other issues.', 'graceful-accessibility-checker' ) }{ ' ' }
				{ issues.length ? __( 'The issues below were found so far.', 'graceful-accessibility-checker' ) : __( 'None were found in the part that was checked.', 'graceful-accessibility-checker' ) }{ ' ' }
				{ __( 'For a full check, open the Accessibility sidebar and choose Scan now.', 'graceful-accessibility-checker' ) }
			</p>
		);
	} else if ( check.status === 'changed' ) {
		note = <p>{ __( 'The content changed during the check, so this version hasn’t been checked yet. Close and reopen this panel to check it.', 'graceful-accessibility-checker' ) }</p>;
	} else if ( check.status === 'slow' ) {
		note = (
			<p>
				<Spinner /> { __( 'Still checking. The results below are from an earlier check and may be outdated.', 'graceful-accessibility-checker' ) }
			</p>
		);
	}

	return (
		<PluginPrePublishPanel title={ __( 'Accessibility check', 'graceful-accessibility-checker' ) } initialOpen={ true } className="graceac-prepublish">
			{ check.status === 'checking' ? (
				<p className="graceac-checking">
					<Spinner /> { __( 'Checking…', 'graceful-accessibility-checker' ) }
				</p>
			) : (
				<Fragment>
					{ note }
					{ issues.length > 0 && (
						<Fragment>
							<p>
								{ sprintf(
									/* translators: %d: number of issues. */
									_n( '%d issue to look at before publishing:', '%d issues to look at before publishing:', issues.length, 'graceful-accessibility-checker' ),
									issues.length
								) }
							</p>
							<ul className="graceac-bullets">
								{ Array.from( byRule.entries() ).map( ( [ ruleId, list ] ) => (
									<li key={ ruleId }>
										{ impactLabel( list[ 0 ].impact ) }: { ( rules[ ruleId ] && rules[ ruleId ].title ) || ruleId } ({ list.length }) · { ownerLabel( list[ 0 ].owner ) }
									</li>
								) ) }
							</ul>
							<Button variant="secondary" onClick={ openSidebar }>
								{ __( 'View and fix', 'graceful-accessibility-checker' ) }
							</Button>
						</Fragment>
					) }
					{ issues.length === 0 && fresh && <p>{ __( 'No automatically detectable issues at this level were found.', 'graceful-accessibility-checker' ) }</p> }
					<p className="graceac-meta">{ __( 'You can publish anyway. This check never blocks publishing.', 'graceful-accessibility-checker' ) }</p>
				</Fragment>
			) }
		</PluginPrePublishPanel>
	);
}

function GracefulPlugin() {
	const s = useStore();
	useScanOnSave();
	useEffect( () => {
		load();
	}, [] );
	const urgent = urgentCount( s.data );
	const title = urgent
		? sprintf(
				/* translators: %d: number of serious or critical issues. */
				_n( 'Accessibility (%d serious issue)', 'Accessibility (%d serious issues)', urgent, 'graceful-accessibility-checker' ),
				urgent
		  )
		: __( 'Accessibility', 'graceful-accessibility-checker' );
	return (
		<Fragment>
			{ PluginSidebarMoreMenuItem && (
				<PluginSidebarMoreMenuItem target={ SIDEBAR } icon={ <Icon count={ 0 } /> }>
					{ __( 'Accessibility', 'graceful-accessibility-checker' ) }
				</PluginSidebarMoreMenuItem>
			) }
			<PluginSidebar name={ SIDEBAR } title={ title } icon={ <Icon count={ urgent } /> }>
				<SidebarBody />
			</PluginSidebar>
			{ cfg.prepublish && PluginPrePublishPanel && <PrePublish /> }
		</Fragment>
	);
}

if ( PluginSidebar && cfg.postId ) {
	registerPlugin( 'graceac', { render: GracefulPlugin } );
}

export { openViolations };

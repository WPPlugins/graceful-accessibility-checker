(() => {
  // src/editor/i18n.js
  var { __, _n, sprintf } = wp.i18n;

  // src/editor/store.js
  var apiFetch = wp.apiFetch;
  var { speak } = wp.a11y;
  var { useEffect, useState } = wp.element;
  var cfg = window.graceacEditor || {};
  var state = {
    status: "idle",
    // idle | loading | scanning | error
    error: "",
    data: null,
    message: ""
  };
  var listeners = /* @__PURE__ */ new Set();
  function set(patch) {
    state = Object.assign({}, state, patch);
    listeners.forEach((l) => l(state));
  }
  function useStore() {
    const [s, setS] = useState(state);
    useEffect(() => {
      listeners.add(setS);
      setS(state);
      return () => listeners.delete(setS);
    }, []);
    return s;
  }
  var path = () => "/graceac/v1/objects/post/" + cfg.postId + "/issues?context=block_editor";
  async function load() {
    if (!state.data) {
      set({ status: "loading" });
    }
    try {
      const data = await apiFetch({ path: path() });
      set({ data, status: state.status === "loading" ? "idle" : state.status });
    } catch (e) {
      set({ status: "error", error: e.message || __("The results could not be loaded.", "graceful-accessibility-checker") });
    }
  }
  function openViolations(data) {
    if (!data) {
      return 0;
    }
    return data.issues.filter((i) => i.status === "open" && i.result_type === "violation").length;
  }
  async function runOne(opts) {
    set({ status: "scanning", error: "", message: __("Scanning…", "graceful-accessibility-checker") });
    try {
      const result = await window.graceac.scan.run({ object_type: "post", object_id: cfg.postId }, opts);
      const data = await apiFetch({ path: path() });
      const n = openViolations(data);
      let msg;
      if (result.partial) {
        msg = sprintf(
          /* translators: %d: number of issues found so far. */
          _n(
            "Scan incomplete: some checks didn’t finish in time, so there may be more issues. %d issue found so far. Run Scan now for a full check.",
            "Scan incomplete: some checks didn’t finish in time, so there may be more issues. %d issues found so far. Run Scan now for a full check.",
            n,
            "graceful-accessibility-checker"
          ),
          n
        );
      } else {
        msg = n ? sprintf(
          /* translators: %d: number of issues. */
          _n("Scan finished. %d issue found.", "Scan finished. %d issues found.", n, "graceful-accessibility-checker"),
          n
        ) : __("Scan finished. No automatically detectable issues found on this page.", "graceful-accessibility-checker");
      }
      set({ status: "idle", data, message: msg });
      speak(msg, "polite");
      return { ok: true, error: "", partial: Boolean(result.partial) };
    } catch (e) {
      const msg = e && e.message || __("The scan could not finish. Try again.", "graceful-accessibility-checker");
      set({ status: "error", error: msg, message: "" });
      speak(msg, "assertive");
      return { ok: false, error: msg, partial: false };
    }
  }
  var waiting = [];
  var draining = false;
  var viewKey = (opts) => [opts.preview ? "preview" : "live", opts.profile === "fast" ? "fast" : "full", opts.scanType || ""].join("|");
  async function drain() {
    if (draining) {
      return;
    }
    draining = true;
    try {
      while (waiting.length) {
        const group = waiting.shift();
        const outcome = await runOne(group.opts);
        group.resolvers.forEach((r) => r(outcome));
      }
    } finally {
      draining = false;
    }
  }
  function scan(opts = {}) {
    return new Promise((resolve) => {
      const key = viewKey(opts);
      const group = waiting.find((g) => g.key === key);
      if (group) {
        group.resolvers.push(resolve);
      } else {
        waiting.push({ key, opts, resolvers: [resolve] });
      }
      drain();
    });
  }
  async function ignore(issueId, args) {
    const data = await apiFetch({
      path: "/graceac/v1/issues/" + issueId + "/ignore",
      method: "POST",
      data: Object.assign({ context: "block_editor" }, args)
    });
    set({ data });
    speak(__("Issue ignored. You can undo this on the Ignored tab.", "graceful-accessibility-checker"), "polite");
  }
  async function unignore(ignoreId) {
    await apiFetch({ path: "/graceac/v1/ignores/" + ignoreId, method: "DELETE" });
    await load();
    speak(__("Ignore removed. The issue is open again.", "graceful-accessibility-checker"), "polite");
  }

  // src/editor/components.js
  var { useState: useState2, Fragment } = wp.element;
  var { Button, Modal, RadioControl, SelectControl, TextareaControl, CheckboxControl, Notice, PanelBody } = wp.components;
  var { select, dispatch } = wp.data;
  var { speak: speak2 } = wp.a11y;
  var IMPACT_ORDER = { critical: 0, serious: 1, moderate: 2, minor: 3 };
  var impactLabel = (impact) => ({
    critical: __("Critical", "graceful-accessibility-checker"),
    serious: __("Serious", "graceful-accessibility-checker"),
    moderate: __("Moderate", "graceful-accessibility-checker"),
    minor: __("Minor", "graceful-accessibility-checker")
  })[impact] || impact;
  var ownerLabel = (owner) => ({
    content: __("Content", "graceful-accessibility-checker"),
    builder: __("Builder", "graceful-accessibility-checker"),
    theme: __("Theme", "graceful-accessibility-checker"),
    plugin: __("Plugin", "graceful-accessibility-checker"),
    unknown: __("Unknown", "graceful-accessibility-checker")
  })[owner] || owner;
  var ownerHelp = (owner) => ({
    content: __("Comes from this page’s content. You can fix it here in the editor.", "graceful-accessibility-checker"),
    builder: __("Comes from content made with your page builder. Fix it in the builder’s editor.", "graceful-accessibility-checker"),
    theme: __("Comes from your theme’s templates, such as the header or footer. Changes are needed in the theme or its settings.", "graceful-accessibility-checker"),
    plugin: __("Comes from a plugin’s output, such as a widget, form or shortcode. Check that plugin’s settings or ask its developer.", "graceful-accessibility-checker"),
    unknown: __("The checker could not tell where this comes from. It is outside the page content.", "graceful-accessibility-checker")
  })[owner] || "";
  var reasonLabels = () => ({
    false_positive: __("False positive: this isn’t really a problem", "graceful-accessibility-checker"),
    not_applicable: __("Not applicable here", "graceful-accessibility-checker"),
    decorative: __("Decorative: it adds no information", "graceful-accessibility-checker"),
    will_fix_later: __("Will fix later", "graceful-accessibility-checker"),
    other: __("Other", "graceful-accessibility-checker")
  });
  var scopeLabels = () => ({
    element: __("This element", "graceful-accessibility-checker"),
    rule_on_object: __("This rule on this page", "graceful-accessibility-checker"),
    global_rule: __("This rule everywhere", "graceful-accessibility-checker")
  });
  var NEW_TAB = () => __("(opens in a new tab)", "graceful-accessibility-checker");
  function ExtLink({ href, children }) {
    return /* @__PURE__ */ wp.element.createElement("a", { href, target: "_blank", rel: "noopener noreferrer" }, children, /* @__PURE__ */ wp.element.createElement("span", { className: "screen-reader-text" }, " ", NEW_TAB()));
  }
  function selectBlock(issue, setMsg) {
    const blocks = select("core/block-editor").getBlocks();
    const name = (issue.owner_detail || "").replace(/:\d+$/, "");
    const index = issue.block_index;
    let target = null;
    if (typeof index === "number" && index >= 0 && blocks[index] && blocks[index].name === name) {
      target = blocks[index];
    }
    if (!target && name) {
      target = blocks.find((b) => b.name === name) || null;
    }
    if (!target) {
      const msg = __("That block could not be found. The page may have changed since the last scan; save to scan again.", "graceful-accessibility-checker");
      setMsg(msg);
      speak2(msg, "assertive");
      return;
    }
    dispatch("core/block-editor").selectBlock(target.clientId, 0);
  }
  function keepFocus() {
    window.setTimeout(() => {
      const tab = document.querySelector('.graceac-sidebar .graceac-tabs [role="tab"][aria-selected="true"]') || document.querySelector('.graceac-tabs [role="tab"][aria-selected="true"]');
      if (!tab) {
        return;
      }
      const doc = tab.ownerDocument;
      const active = doc.activeElement;
      if (active && active !== doc.body && doc.contains(active)) {
        return;
      }
      tab.focus();
    }, 100);
  }
  function IgnoreDialog({ issue, doc, onClose }) {
    const [scope, setScope] = useState2("element");
    const [reason, setReason] = useState2("");
    const [comment, setComment] = useState2("");
    const [ownerOnly, setOwnerOnly] = useState2(false);
    const [error, setError] = useState2("");
    const [busy, setBusy] = useState2(false);
    const scopes = scopeLabels();
    const options = [{ label: scopes.element, value: "element" }, { label: scopes.rule_on_object, value: "rule_on_object" }];
    if (cfg.canManage) {
      options.push({ label: scopes.global_rule, value: "global_rule" });
    }
    const reasons = reasonLabels();
    const submit = async (event) => {
      event.preventDefault();
      if (!reason) {
        setError(__("Choose a reason.", "graceful-accessibility-checker"));
        return;
      }
      setBusy(true);
      try {
        await ignore(issue.id, { scope, reason, comment, owner_only: scope === "global_rule" && ownerOnly });
        onClose();
        keepFocus();
      } catch (e) {
        setError(e.message || __("The ignore could not be saved.", "graceful-accessibility-checker"));
        setBusy(false);
      }
    };
    return /* @__PURE__ */ wp.element.createElement(Modal, { title: __("Ignore this issue", "graceful-accessibility-checker"), onRequestClose: onClose, className: "graceac-modal" }, /* @__PURE__ */ wp.element.createElement("form", { onSubmit: submit }, /* @__PURE__ */ wp.element.createElement("p", { className: "graceac-modal__issue" }, doc ? doc.title : issue.rule_id), /* @__PURE__ */ wp.element.createElement(RadioControl, { label: __("What to ignore", "graceful-accessibility-checker"), selected: scope, options, onChange: setScope }), scope === "global_rule" && /* @__PURE__ */ wp.element.createElement(
      CheckboxControl,
      {
        label: sprintf(
          /* translators: %s: where the issue comes from, e.g. "Theme". */
          __("Only when it comes from: %s", "graceful-accessibility-checker"),
          ownerLabel(issue.owner)
        ),
        checked: ownerOnly,
        onChange: setOwnerOnly
      }
    ), /* @__PURE__ */ wp.element.createElement(
      SelectControl,
      {
        label: __("Reason (required)", "graceful-accessibility-checker"),
        value: reason,
        onChange: (v) => {
          setReason(v);
          setError("");
        },
        options: [{ label: __("Choose a reason…", "graceful-accessibility-checker"), value: "" }].concat(Object.keys(reasons).map((k) => ({ label: reasons[k], value: k })))
      }
    ), /* @__PURE__ */ wp.element.createElement(TextareaControl, { label: __("Comment (optional)", "graceful-accessibility-checker"), value: comment, onChange: setComment, maxLength: 1e3 }), error && /* @__PURE__ */ wp.element.createElement("p", { className: "graceac-error", role: "alert" }, error), /* @__PURE__ */ wp.element.createElement("div", { className: "graceac-modal__actions" }, /* @__PURE__ */ wp.element.createElement(Button, { variant: "tertiary", onClick: onClose }, __("Cancel", "graceful-accessibility-checker")), /* @__PURE__ */ wp.element.createElement(Button, { variant: "primary", type: "submit", isBusy: busy }, __("Ignore", "graceful-accessibility-checker")))));
  }
  function Guidance({ doc, reviewMode }) {
    const [open, setOpen] = useState2(false);
    if (!doc) {
      return null;
    }
    const id = "graceac-why-" + doc.id;
    return /* @__PURE__ */ wp.element.createElement("div", { className: "graceac-guidance" }, doc.summary && /* @__PURE__ */ wp.element.createElement("p", null, doc.summary), reviewMode && doc.notes_for_review && /* @__PURE__ */ wp.element.createElement("p", null, /* @__PURE__ */ wp.element.createElement("strong", null, __("What to check:", "graceful-accessibility-checker")), " ", doc.notes_for_review), doc.why_it_matters && /* @__PURE__ */ wp.element.createElement(Fragment, null, /* @__PURE__ */ wp.element.createElement(Button, { variant: "link", "aria-expanded": open, "aria-controls": id, onClick: () => setOpen(!open) }, __("Why it matters", "graceful-accessibility-checker")), /* @__PURE__ */ wp.element.createElement("div", { id, hidden: !open }, /* @__PURE__ */ wp.element.createElement("p", null, doc.why_it_matters), doc.who_is_affected && doc.who_is_affected.length > 0 && /* @__PURE__ */ wp.element.createElement(Fragment, null, /* @__PURE__ */ wp.element.createElement("p", { className: "graceac-subhead" }, __("Who is affected", "graceful-accessibility-checker")), /* @__PURE__ */ wp.element.createElement("ul", { className: "graceac-bullets" }, doc.who_is_affected.map((w) => /* @__PURE__ */ wp.element.createElement("li", { key: w }, w)))))), doc.how_to_fix && /* @__PURE__ */ wp.element.createElement(Fragment, null, /* @__PURE__ */ wp.element.createElement("p", { className: "graceac-subhead" }, __("How to fix", "graceful-accessibility-checker")), /* @__PURE__ */ wp.element.createElement("p", null, doc.how_to_fix)), doc.theme && /* @__PURE__ */ wp.element.createElement("p", null, doc.theme), doc.code_example && /* @__PURE__ */ wp.element.createElement("pre", { className: "graceac-code" }, /* @__PURE__ */ wp.element.createElement("code", null, doc.code_example)), /* @__PURE__ */ wp.element.createElement("p", { className: "graceac-refs" }, (doc.references || []).map((r) => /* @__PURE__ */ wp.element.createElement("span", { key: r.url }, /* @__PURE__ */ wp.element.createElement(ExtLink, { href: r.url }, r.title), " ")), doc.help_url && /* @__PURE__ */ wp.element.createElement(ExtLink, { href: doc.help_url }, __("Technical details", "graceful-accessibility-checker"))));
  }
  function Instance({ issue, doc, ignoreRow, canIgnore, onIgnore }) {
    const [msg, setMsg] = useState2("");
    const blockName = (issue.owner_detail || "").indexOf("/") > 0 && (issue.owner === "content" || issue.owner === "builder");
    const reasons = reasonLabels();
    const scopes = scopeLabels();
    return /* @__PURE__ */ wp.element.createElement("li", { className: "graceac-instance" }, /* @__PURE__ */ wp.element.createElement("p", { className: "graceac-owner" }, /* @__PURE__ */ wp.element.createElement("span", { className: "graceac-owner__label" }, ownerLabel(issue.owner)), issue.owner_detail ? /* @__PURE__ */ wp.element.createElement("span", { className: "graceac-owner__detail" }, " · ", issue.owner_detail) : null, /* @__PURE__ */ wp.element.createElement("span", { className: "graceac-owner__help" }, ownerHelp(issue.owner))), issue.snippet && /* @__PURE__ */ wp.element.createElement("pre", { className: "graceac-code graceac-snippet" }, /* @__PURE__ */ wp.element.createElement("code", null, issue.snippet)), ignoreRow && ignoreRow.id > 0 && /* @__PURE__ */ wp.element.createElement("p", { className: "graceac-ignored-meta" }, typeof ignoreRow.user === "string" && typeof ignoreRow.created_at === "string" ? sprintf(
      /* translators: 1: what was ignored, 2: reason, 3: user name, 4: date. */
      __("Ignored (%1$s): %2$s. By %3$s on %4$s.", "graceful-accessibility-checker"),
      scopes[ignoreRow.scope] || ignoreRow.scope,
      reasons[ignoreRow.reason] || ignoreRow.reason,
      ignoreRow.user || __("a deleted user", "graceful-accessibility-checker"),
      (/* @__PURE__ */ new Date(ignoreRow.created_at.replace(" ", "T") + "Z")).toLocaleDateString()
    ) : sprintf(
      /* translators: 1: what was ignored, 2: reason. */
      __("Ignored (%1$s): %2$s.", "graceful-accessibility-checker"),
      scopes[ignoreRow.scope] || ignoreRow.scope,
      reasons[ignoreRow.reason] || ignoreRow.reason
    ), ignoreRow.comment ? " " + ignoreRow.comment : ""), /* @__PURE__ */ wp.element.createElement("div", { className: "graceac-actions" }, blockName && !ignoreRow && /* @__PURE__ */ wp.element.createElement(Button, { variant: "secondary", size: "small", onClick: () => selectBlock(issue, setMsg) }, __("Select block", "graceful-accessibility-checker")), canIgnore && !ignoreRow && /* @__PURE__ */ wp.element.createElement(Button, { variant: "tertiary", size: "small", onClick: () => onIgnore(issue, doc) }, __("Ignore…", "graceful-accessibility-checker")), ignoreRow && ignoreRow.id > 0 && (ignoreRow.scope !== "global_rule" || cfg.canManage) && canIgnore && /* @__PURE__ */ wp.element.createElement(Button, { variant: "secondary", size: "small", onClick: () => unignore(ignoreRow.id).then(keepFocus) }, __("Undo", "graceful-accessibility-checker"))), msg && /* @__PURE__ */ wp.element.createElement("p", { className: "graceac-error" }, msg));
  }
  function IssueGroups({ issues, rules, ignores, mode, canIgnore, emptyText }) {
    const [dialog, setDialog] = useState2(null);
    if (!issues.length) {
      return /* @__PURE__ */ wp.element.createElement("p", { className: "graceac-empty" }, emptyText);
    }
    const groups = /* @__PURE__ */ new Map();
    for (const issue of issues) {
      if (!groups.has(issue.rule_id)) {
        groups.set(issue.rule_id, []);
      }
      groups.get(issue.rule_id).push(issue);
    }
    const sorted = Array.from(groups.entries()).sort((a, b) => {
      const ia = Math.min(...a[1].map((i) => {
        var _a;
        return (_a = IMPACT_ORDER[i.impact]) != null ? _a : 9;
      }));
      const ib = Math.min(...b[1].map((i) => {
        var _a;
        return (_a = IMPACT_ORDER[i.impact]) != null ? _a : 9;
      }));
      return ia - ib || b[1].length - a[1].length;
    });
    const ignoreFor = (issue) => {
      const list = ignores || [];
      return list.find((g) => g.scope === "element" && g.fingerprint === issue.fingerprint && g.object_id === issue.object_id && g.rule_id === issue.rule_id) || list.find((g) => g.scope === "rule_on_object" && g.rule_id === issue.rule_id && g.object_id === issue.object_id) || list.find((g) => g.scope === "global_rule" && g.rule_id === issue.rule_id && (!g.owner_filter || g.owner_filter === issue.owner)) || null;
    };
    return /* @__PURE__ */ wp.element.createElement("div", { className: "graceac-groups" }, sorted.map(([ruleId, list]) => {
      const doc = rules[ruleId];
      const worst = list.slice().sort((a, b) => {
        var _a, _b;
        return ((_a = IMPACT_ORDER[a.impact]) != null ? _a : 9) - ((_b = IMPACT_ORDER[b.impact]) != null ? _b : 9);
      })[0].impact;
      const title = doc && doc.title || ruleId;
      const label = sprintf(
        /* translators: 1: severity, 2: issue title, 3: number of instances. */
        __("%1$s: %2$s (%3$d)", "graceful-accessibility-checker"),
        mode === "review" ? __("Needs review", "graceful-accessibility-checker") : impactLabel(worst),
        title,
        list.length
      );
      return /* @__PURE__ */ wp.element.createElement(PanelBody, { key: ruleId, title: label, initialOpen: false, className: "graceac-group graceac-impact--" + worst }, doc && doc.wcag && doc.wcag.length > 0 && /* @__PURE__ */ wp.element.createElement("p", { className: "graceac-wcag" }, sprintf(
        /* translators: %s: WCAG success criteria, e.g. "1.1.1". */
        __("WCAG %s", "graceful-accessibility-checker"),
        doc.wcag.join(", ")
      ), doc.wcag_level && doc.wcag_level !== "best-practice" ? " (" + doc.wcag_level + ")" : ""), doc && doc.wcag_level === "best-practice" && /* @__PURE__ */ wp.element.createElement("p", { className: "graceac-wcag" }, __("Best practice", "graceful-accessibility-checker")), /* @__PURE__ */ wp.element.createElement(Guidance, { doc, reviewMode: mode === "review" }), /* @__PURE__ */ wp.element.createElement("p", { className: "graceac-subhead" }, sprintf(
        /* translators: %d: number of places. */
        _n("Found in %d place", "Found in %d places", list.length, "graceful-accessibility-checker"),
        list.length
      )), /* @__PURE__ */ wp.element.createElement("ol", { className: "graceac-instances" }, list.map((issue) => /* @__PURE__ */ wp.element.createElement(
        Instance,
        {
          key: issue.id,
          issue,
          doc,
          ignoreRow: mode === "ignored" ? ignoreFor(issue) || { id: 0, scope: "", reason: "", user: "", created_at: issue.updated_at, comment: "" } : null,
          canIgnore,
          onIgnore: (i, d) => setDialog({ issue: i, doc: d })
        }
      ))));
    }), dialog && /* @__PURE__ */ wp.element.createElement(IgnoreDialog, { issue: dialog.issue, doc: dialog.doc, onClose: () => setDialog(null) }));
  }

  // src/editor/index.js
  var { useEffect: useEffect2, useState: useState3, Fragment: Fragment2 } = wp.element;
  var { Button: Button2, PanelBody: PanelBody2, Spinner, TabPanel } = wp.components;
  var { registerPlugin } = wp.plugins;
  var { select: select2, subscribe, dispatch: dispatch2, useSelect } = wp.data;
  var editorPkg = wp.editor || {};
  var editPostPkg = wp.editPost || {};
  var PluginSidebar = editorPkg.PluginSidebar || editPostPkg.PluginSidebar;
  var PluginSidebarMoreMenuItem = editorPkg.PluginSidebarMoreMenuItem || editPostPkg.PluginSidebarMoreMenuItem;
  var PluginPrePublishPanel = editorPkg.PluginPrePublishPanel || editPostPkg.PluginPrePublishPanel;
  var SIDEBAR = "graceac-sidebar";
  var PREPUBLISH_BUDGET_MS = 6e3;
  var FIX_HERE = ["content", "builder"];
  function urgentCount(data) {
    if (!data) {
      return 0;
    }
    return data.issues.filter((i) => i.status === "open" && i.result_type === "violation" && (i.impact === "critical" || i.impact === "serious")).length;
  }
  function Icon({ count }) {
    return /* @__PURE__ */ wp.element.createElement("span", { className: "graceac-icon" }, /* @__PURE__ */ wp.element.createElement("svg", { width: "24", height: "24", viewBox: "0 0 24 24", "aria-hidden": "true", focusable: "false" }, /* @__PURE__ */ wp.element.createElement("path", { d: "M12 2a2 2 0 1 1 0 4 2 2 0 0 1 0-4zm8 6.2-5.2.8v4.4l2.3 7.4-1.9.6-2.4-7h-1.6l-2.4 7-1.9-.6 2.3-7.4V9l-5.2-.8.3-1.9L12 7.5l7.7-1.2.3 1.9z" })), count > 0 && /* @__PURE__ */ wp.element.createElement("span", { className: "graceac-badge", "aria-hidden": "true" }, count > 99 ? "99+" : count));
  }
  function ScoreHeader({ s }) {
    const data = s.data;
    const last = data && data.last_scan;
    return /* @__PURE__ */ wp.element.createElement("div", { className: "graceac-header" }, data && data.score !== null ? /* @__PURE__ */ wp.element.createElement("p", { className: "graceac-score" }, /* @__PURE__ */ wp.element.createElement("span", { className: "graceac-score__label" }, __("Accessibility score (automated checks)", "graceful-accessibility-checker")), /* @__PURE__ */ wp.element.createElement("span", { className: "graceac-score__value" }, sprintf(
      /* translators: %d: score from 0 to 100. */
      __("%d / 100", "graceful-accessibility-checker"),
      data.score
    ))) : /* @__PURE__ */ wp.element.createElement("p", null, s.status === "loading" ? __("Loading results…", "graceful-accessibility-checker") : __("This page has not been scanned yet. Save it or click Scan now.", "graceful-accessibility-checker")), last && /* @__PURE__ */ wp.element.createElement("p", { className: "graceac-meta" }, sprintf(
      /* translators: %s: date and time of the last scan. */
      __("Last scan: %s", "graceful-accessibility-checker"),
      new Date(last.created_at).toLocaleString()
    ), last.partial ? " " + __("(some checks did not finish)", "graceful-accessibility-checker") : ""), cfg.overviewUrl && /* @__PURE__ */ wp.element.createElement("p", { className: "graceac-meta" }, /* @__PURE__ */ wp.element.createElement("a", { href: cfg.overviewUrl }, __("What this score means", "graceful-accessibility-checker"))), /* @__PURE__ */ wp.element.createElement("div", { className: "graceac-scan-row" }, /* @__PURE__ */ wp.element.createElement(
      Button2,
      {
        variant: "secondary",
        isBusy: s.status === "scanning",
        "aria-disabled": s.status === "scanning",
        onClick: () => s.status !== "scanning" && scan({ profile: "full", scanType: "full" })
      },
      s.status === "scanning" ? __("Scanning…", "graceful-accessibility-checker") : __("Scan now", "graceful-accessibility-checker")
    ), s.status === "scanning" && /* @__PURE__ */ wp.element.createElement(Spinner, null)), /* @__PURE__ */ wp.element.createElement("p", { className: "graceac-status", "aria-hidden": "true" }, s.status !== "scanning" ? s.message : ""), s.status === "error" && /* @__PURE__ */ wp.element.createElement(Notice, { status: "error", isDismissible: false }, s.error));
  }
  function SidebarBody() {
    const s = useStore();
    const data = s.data;
    const issues = data ? data.issues : [];
    const rules = data ? data.rules : {};
    const ignores = data ? data.ignores : [];
    const canIgnore = Boolean(data && data.can && data.can.ignore);
    const fixHere = issues.filter((i) => i.status === "open" && i.result_type === "violation" && FIX_HERE.includes(i.owner));
    const elsewhere = issues.filter((i) => i.status === "open" && i.result_type === "violation" && !FIX_HERE.includes(i.owner));
    const review = issues.filter((i) => i.status === "open" && i.result_type === "review");
    const ignored = issues.filter((i) => i.status === "ignored");
    const tab = (name, title, n) => ({
      name,
      title: sprintf(
        /* translators: 1: tab name, 2: count. */
        __("%1$s (%2$d)", "graceful-accessibility-checker"),
        title,
        n
      )
    });
    const tabs = [
      tab("fix", __("Fix here", "graceful-accessibility-checker"), fixHere.length),
      tab("theme", __("Theme & plugins", "graceful-accessibility-checker"), elsewhere.length),
      tab("review", __("Needs review", "graceful-accessibility-checker"), review.length),
      tab("ignored", __("Ignored", "graceful-accessibility-checker"), ignored.length)
    ];
    const noneText = data && data.last_scan && data.last_scan.partial ? __("None found so far. The last scan didn’t finish, so some checks didn’t run. Run Scan now for a full check.", "graceful-accessibility-checker") : __("No automatically detectable issues found here.", "graceful-accessibility-checker");
    return /* @__PURE__ */ wp.element.createElement("div", { className: "graceac-sidebar" }, /* @__PURE__ */ wp.element.createElement(PanelBody2, null, /* @__PURE__ */ wp.element.createElement(ScoreHeader, { s })), data && data.last_scan && /* @__PURE__ */ wp.element.createElement(TabPanel, { className: "graceac-tabs", tabs, initialTabName: "fix" }, (t) => /* @__PURE__ */ wp.element.createElement("div", { className: "graceac-tab" }, t.name === "fix" && /* @__PURE__ */ wp.element.createElement(IssueGroups, { issues: fixHere, rules, ignores, mode: "open", canIgnore, emptyText: noneText }), t.name === "theme" && /* @__PURE__ */ wp.element.createElement(Fragment2, null, /* @__PURE__ */ wp.element.createElement("p", { className: "graceac-tab-intro" }, __("These come from your theme, plugins or other parts of the site outside this page’s content.", "graceful-accessibility-checker")), /* @__PURE__ */ wp.element.createElement(IssueGroups, { issues: elsewhere, rules, ignores, mode: "open", canIgnore, emptyText: noneText })), t.name === "review" && /* @__PURE__ */ wp.element.createElement(Fragment2, null, /* @__PURE__ */ wp.element.createElement("p", { className: "graceac-tab-intro" }, __("Automated checks could not decide these. Check them yourself. They don’t lower the score.", "graceful-accessibility-checker")), /* @__PURE__ */ wp.element.createElement(IssueGroups, { issues: review, rules, ignores, mode: "review", canIgnore, emptyText: __("Nothing needs review.", "graceful-accessibility-checker") })), t.name === "ignored" && /* @__PURE__ */ wp.element.createElement(IssueGroups, { issues: ignored, rules, ignores, mode: "ignored", canIgnore, emptyText: __("No ignored issues.", "graceful-accessibility-checker") }))), /* @__PURE__ */ wp.element.createElement("p", { className: "graceac-footnote" }, __("Automated checks find many common issues, but not all. Manual and screen reader testing is still needed.", "graceful-accessibility-checker")));
  }
  function useScanOnSave() {
    useEffect2(() => {
      let wasSaving = false;
      let wasAutosave = false;
      return subscribe(() => {
        const ed = select2("core/editor");
        if (!ed) {
          return;
        }
        const saving = ed.isSavingPost();
        if (saving && !wasSaving) {
          wasAutosave = ed.isAutosavingPost();
        }
        if (wasSaving && !saving && !wasAutosave && ed.didPostSaveRequestSucceed()) {
          const status = ed.getEditedPostAttribute("status");
          if (status !== "auto-draft") {
            scan({ profile: cfg.profile, scanType: cfg.profile === "full" ? "full" : "editor_fast" });
          }
        }
        wasSaving = saving;
      });
    }, []);
  }
  function openSidebar() {
    const ep = dispatch2("core/edit-post");
    const ed = dispatch2("core/editor");
    if (ed && ed.closePublishSidebar) {
      ed.closePublishSidebar();
    } else if (ep && ep.closePublishSidebar) {
      ep.closePublishSidebar();
    }
    if (ep && ep.openGeneralSidebar) {
      ep.openGeneralSidebar("graceac/" + SIDEBAR);
    }
  }
  function meetsThreshold(impact) {
    if (cfg.threshold === "any") {
      return true;
    }
    if (cfg.threshold === "critical") {
      return impact === "critical";
    }
    return IMPACT_ORDER[impact] <= IMPACT_ORDER.serious;
  }
  function PrePublish() {
    const s = useStore();
    const [check, setCheck] = useState3({ status: "idle", error: "" });
    const isOpen = useSelect((sel) => {
      const ed = sel("core/editor");
      if (ed && ed.isPublishSidebarOpened) {
        return Boolean(ed.isPublishSidebarOpened());
      }
      const ep = sel("core/edit-post");
      return Boolean(ep && ep.isPublishSidebarOpened && ep.isPublishSidebarOpened());
    }, []);
    useEffect2(() => {
      if (!isOpen) {
        return;
      }
      let cancelled = false;
      setCheck({ status: "checking", error: "" });
      const timer = setTimeout(() => {
        if (!cancelled) {
          setCheck((c) => c.status === "checking" ? { status: "slow", error: "" } : c);
        }
      }, PREPUBLISH_BUDGET_MS);
      (async () => {
        let result;
        const content = select2("core/editor").getEditedPostContent();
        try {
          if (select2("core/editor").isEditedPostDirty()) {
            await dispatch2("core/editor").autosave();
          }
          result = await scan({ profile: "fast", scanType: "editor_fast", preview: true });
        } catch (e) {
          result = { ok: false, error: e && e.message || "" };
        }
        if (!cancelled) {
          clearTimeout(timer);
          const changed = select2("core/editor").getEditedPostContent() !== content;
          let status = "failed";
          if (result.ok) {
            if (changed) {
              status = "changed";
            } else if (result.partial) {
              status = "incomplete";
            } else {
              status = "fresh";
            }
          }
          setCheck({ status, error: result.ok ? "" : result.error || "" });
        }
      })();
      return () => {
        cancelled = true;
        clearTimeout(timer);
      };
    }, [isOpen]);
    const fresh = check.status === "fresh";
    const issues = s.data ? s.data.issues.filter((i) => i.status === "open" && i.result_type === "violation" && meetsThreshold(i.impact)) : [];
    const rules = s.data ? s.data.rules : {};
    const byRule = /* @__PURE__ */ new Map();
    issues.forEach((i) => byRule.set(i.rule_id, (byRule.get(i.rule_id) || []).concat([i])));
    let note = null;
    if (check.status === "failed") {
      note = /* @__PURE__ */ wp.element.createElement("p", { className: "graceac-error", role: "alert" }, __("The check couldn’t run for this version, so it hasn’t been checked.", "graceful-accessibility-checker"), " ", check.error, " ", issues.length ? __("The issues below are from an earlier check and may be outdated.", "graceful-accessibility-checker") : "");
    } else if (check.status === "incomplete") {
      note = /* @__PURE__ */ wp.element.createElement("p", { role: "status" }, __("The check didn’t finish in time, so this version was only partly checked and there may be other issues.", "graceful-accessibility-checker"), " ", issues.length ? __("The issues below were found so far.", "graceful-accessibility-checker") : __("None were found in the part that was checked.", "graceful-accessibility-checker"), " ", __("For a full check, open the Accessibility sidebar and choose Scan now.", "graceful-accessibility-checker"));
    } else if (check.status === "changed") {
      note = /* @__PURE__ */ wp.element.createElement("p", null, __("The content changed during the check, so this version hasn’t been checked yet. Close and reopen this panel to check it.", "graceful-accessibility-checker"));
    } else if (check.status === "slow") {
      note = /* @__PURE__ */ wp.element.createElement("p", null, /* @__PURE__ */ wp.element.createElement(Spinner, null), " ", __("Still checking. The results below are from an earlier check and may be outdated.", "graceful-accessibility-checker"));
    }
    return /* @__PURE__ */ wp.element.createElement(PluginPrePublishPanel, { title: __("Accessibility check", "graceful-accessibility-checker"), initialOpen: true, className: "graceac-prepublish" }, check.status === "checking" ? /* @__PURE__ */ wp.element.createElement("p", { className: "graceac-checking" }, /* @__PURE__ */ wp.element.createElement(Spinner, null), " ", __("Checking…", "graceful-accessibility-checker")) : /* @__PURE__ */ wp.element.createElement(Fragment2, null, note, issues.length > 0 && /* @__PURE__ */ wp.element.createElement(Fragment2, null, /* @__PURE__ */ wp.element.createElement("p", null, sprintf(
      /* translators: %d: number of issues. */
      _n("%d issue to look at before publishing:", "%d issues to look at before publishing:", issues.length, "graceful-accessibility-checker"),
      issues.length
    )), /* @__PURE__ */ wp.element.createElement("ul", { className: "graceac-bullets" }, Array.from(byRule.entries()).map(([ruleId, list]) => /* @__PURE__ */ wp.element.createElement("li", { key: ruleId }, impactLabel(list[0].impact), ": ", rules[ruleId] && rules[ruleId].title || ruleId, " (", list.length, ") · ", ownerLabel(list[0].owner)))), /* @__PURE__ */ wp.element.createElement(Button2, { variant: "secondary", onClick: openSidebar }, __("View and fix", "graceful-accessibility-checker"))), issues.length === 0 && fresh && /* @__PURE__ */ wp.element.createElement("p", null, __("No automatically detectable issues at this level were found.", "graceful-accessibility-checker")), /* @__PURE__ */ wp.element.createElement("p", { className: "graceac-meta" }, __("You can publish anyway. This check never blocks publishing.", "graceful-accessibility-checker"))));
  }
  function GracefulPlugin() {
    const s = useStore();
    useScanOnSave();
    useEffect2(() => {
      load();
    }, []);
    const urgent = urgentCount(s.data);
    const title = urgent ? sprintf(
      /* translators: %d: number of serious or critical issues. */
      _n("Accessibility (%d serious issue)", "Accessibility (%d serious issues)", urgent, "graceful-accessibility-checker"),
      urgent
    ) : __("Accessibility", "graceful-accessibility-checker");
    return /* @__PURE__ */ wp.element.createElement(Fragment2, null, PluginSidebarMoreMenuItem && /* @__PURE__ */ wp.element.createElement(PluginSidebarMoreMenuItem, { target: SIDEBAR, icon: /* @__PURE__ */ wp.element.createElement(Icon, { count: 0 }) }, __("Accessibility", "graceful-accessibility-checker")), /* @__PURE__ */ wp.element.createElement(PluginSidebar, { name: SIDEBAR, title, icon: /* @__PURE__ */ wp.element.createElement(Icon, { count: urgent }) }, /* @__PURE__ */ wp.element.createElement(SidebarBody, null)), cfg.prepublish && PluginPrePublishPanel && /* @__PURE__ */ wp.element.createElement(PrePublish, null));
  }
  if (PluginSidebar && cfg.postId) {
    registerPlugin("graceac", { render: GracefulPlugin });
  }
})();

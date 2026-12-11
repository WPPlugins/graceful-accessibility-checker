(() => {
  // src/admin/index.js
  var { __, _n, sprintf } = wp.i18n;
  var apiFetch = wp.apiFetch;
  var { speak } = wp.a11y;
  var sleep = (ms) => new Promise((r) => setTimeout(r, ms));
  function initDismiss() {
    document.addEventListener("click", async (event) => {
      const btn = event.target.closest("[data-graceac-dismiss]");
      if (!btn) {
        return;
      }
      event.preventDefault();
      const id = btn.getAttribute("data-graceac-dismiss");
      try {
        await apiFetch({ path: "/graceac/v1/notices/" + encodeURIComponent(id) + "/dismiss", method: "POST" });
        const box = btn.closest("[data-graceac-notice]");
        if (box) {
          box.remove();
        }
        const heading = document.querySelector(".wrap h1");
        if (heading) {
          heading.setAttribute("tabindex", "-1");
          heading.focus();
        }
        speak(__("Notice dismissed.", "graceful-accessibility-checker"), "polite");
      } catch {
        speak(__("The notice could not be dismissed. Try again.", "graceful-accessibility-checker"), "assertive");
      }
    });
  }
  function initHomeScan() {
    document.querySelectorAll("[data-graceac-scan-home]").forEach((btn) => {
      const status = btn.parentElement.querySelector(".graceac-status");
      btn.addEventListener("click", async () => {
        if (btn.getAttribute("aria-disabled") === "true") {
          return;
        }
        btn.setAttribute("aria-disabled", "true");
        status.textContent = __("Scanning your homepage…", "graceful-accessibility-checker");
        try {
          const res = await window.graceac.scan.run({ object_type: "front_page", object_id: 0 }, { profile: "full", scanType: "full" });
          const c = res.counts || {};
          const n = (c.critical || 0) + (c.serious || 0) + (c.moderate || 0) + (c.minor || 0);
          let message;
          if (res.partial) {
            message = sprintf(
              /* translators: %d: number of issues found so far. */
              _n(
                "The scan didn’t finish in time, so some checks didn’t run and there may be more issues. %d issue found so far. Loading the results…",
                "The scan didn’t finish in time, so some checks didn’t run and there may be more issues. %d issues found so far. Loading the results…",
                n,
                "graceful-accessibility-checker"
              ),
              n
            );
          } else if (n) {
            message = sprintf(
              /* translators: %d: number of issues. */
              _n("Scan finished: %d issue found. Loading the results…", "Scan finished: %d issues found. Loading the results…", n, "graceful-accessibility-checker"),
              n
            );
          } else {
            message = __("Scan finished: no automatically detectable issues found on this page. Loading the results…", "graceful-accessibility-checker");
          }
          status.textContent = message;
          await sleep(1200);
          window.location.reload();
        } catch (e) {
          status.textContent = e && e.message || __("The scan could not finish. Try again.", "graceful-accessibility-checker");
          btn.removeAttribute("aria-disabled");
        }
      });
    });
    if (window.location.hash === "#graceac-start") {
      const btn = document.querySelector("[data-graceac-scan-home]");
      if (btn) {
        btn.focus();
      }
    }
  }
  function initRowScan() {
    let busy = false;
    document.addEventListener("click", async (event) => {
      const btn = event.target.closest("[data-graceac-scan-row]");
      if (!btn) {
        return;
      }
      event.preventDefault();
      const id = parseInt(btn.getAttribute("data-graceac-scan-row"), 10);
      const note = document.querySelector('[data-graceac-row-note="' + id + '"]');
      const row = btn.closest("tr");
      const titleEl = row && row.querySelector(".row-title");
      const title = titleEl ? titleEl.textContent.trim() : "#" + id;
      const say = (text, politeness) => {
        if (note) {
          note.textContent = text;
        }
        speak(title + ": " + text, politeness || "polite");
      };
      if (busy) {
        speak(__("Another scan is running. Wait for it to finish, then try again.", "graceful-accessibility-checker"), "polite");
        return;
      }
      const score = document.querySelector('[data-graceac-score="' + id + '"]');
      busy = true;
      btn.setAttribute("aria-disabled", "true");
      say(__("Scanning…", "graceful-accessibility-checker"));
      try {
        const res = await window.graceac.scan.run({ object_type: "post", object_id: id }, { profile: "full", scanType: "full" });
        const c = res.counts || {};
        const n = (c.critical || 0) + (c.serious || 0) + (c.moderate || 0) + (c.minor || 0);
        if (score && typeof res.score === "number") {
          score.textContent = sprintf(
            /* translators: %d: accessibility score from 0 to 100. */
            __("%d / 100", "graceful-accessibility-checker"),
            res.score
          );
        }
        let message;
        if (res.partial) {
          message = sprintf(
            /* translators: %d: number of issues found so far. */
            _n(
              "Only partly checked: some checks didn’t finish in time, so there may be more issues. %d issue found so far. Scan again for a full check.",
              "Only partly checked: some checks didn’t finish in time, so there may be more issues. %d issues found so far. Scan again for a full check.",
              n,
              "graceful-accessibility-checker"
            ),
            n
          );
        } else if (n) {
          message = sprintf(
            /* translators: %d: number of issues. */
            _n("Scan finished: %d issue found.", "Scan finished: %d issues found.", n, "graceful-accessibility-checker"),
            n
          );
        } else {
          message = __("Scan finished: no automatically detectable issues found.", "graceful-accessibility-checker");
        }
        say(message);
      } catch (e) {
        say(e && e.message || __("The scan could not finish. Try again.", "graceful-accessibility-checker"), "assertive");
      } finally {
        busy = false;
        btn.removeAttribute("aria-disabled");
      }
    });
  }
  function initQueue() {
    const form = document.querySelector("[data-graceac-queue]");
    const stateEl = document.getElementById("graceac-queue-state");
    if (!form || !stateEl) {
      return;
    }
    let state = JSON.parse(stateEl.textContent || "{}");
    let looping = false;
    let controller = null;
    let leaving = false;
    window.addEventListener("pagehide", () => leaving = true);
    window.addEventListener("beforeunload", () => leaving = true);
    const $ = (sel) => form.querySelector(sel);
    const buttons = {
      start: $('[data-action="start"]'),
      pause: $('[data-action="pause"]'),
      resume: $('[data-action="resume"]'),
      cancel: $('[data-action="cancel"]')
    };
    const status = $(".graceac-status");
    const progressWrap = $(".graceac-progress");
    const bar = $("progress");
    const errors = $(".graceac-errors");
    const partialBox = $(".graceac-partial");
    const pages = { partial: state.partial_page || 1, errors: state.errors_page || 1 };
    const pageArgs = () => ({ partial_page: pages.partial, errors_page: pages.errors });
    const render = (announce) => {
      const running = state.status === "running";
      const paused = state.status === "paused";
      buttons.start.hidden = running || paused;
      buttons.pause.hidden = !running;
      buttons.resume.hidden = !paused;
      buttons.cancel.hidden = !(running || paused);
      progressWrap.hidden = !state.total;
      bar.max = Math.max(1, state.total);
      bar.value = state.done;
      let text = "";
      const partial = state.partial || [];
      const partialCount = typeof state.partial_count === "number" ? state.partial_count : partial.length;
      const errorCount = typeof state.error_count === "number" ? state.error_count : (state.errors || []).length;
      if (state.status === "done") {
        text = state.total ? sprintf(
          /* translators: %d: number of pages scanned. */
          _n("Content scan finished: %d item scanned.", "Content scan finished: %d items scanned.", state.done, "graceful-accessibility-checker"),
          state.done
        ) : __("There is no published content to scan with these choices.", "graceful-accessibility-checker");
        if (errorCount) {
          text += " " + sprintf(
            /* translators: %d: number of pages. */
            _n("%d page could not be scanned.", "%d pages could not be scanned.", errorCount, "graceful-accessibility-checker"),
            errorCount
          );
        }
        if (partialCount) {
          text += " " + sprintf(
            /* translators: %d: number of pages. */
            _n(
              "%d page was only partly checked (some checks didn’t finish in time) and needs another scan.",
              "%d pages were only partly checked (some checks didn’t finish in time) and need another scan.",
              partialCount,
              "graceful-accessibility-checker"
            ),
            partialCount
          );
        }
      } else if (running || paused) {
        text = sprintf(
          /* translators: 1: number scanned, 2: total. */
          __("%1$d of %2$d scanned.", "graceful-accessibility-checker"),
          state.done,
          state.total
        );
        if (paused) {
          text += " " + __("Paused.", "graceful-accessibility-checker");
        }
      }
      status.textContent = text;
      bar.setAttribute("aria-valuetext", text);
      const list = errors.querySelector("ul");
      list.textContent = "";
      (state.errors || []).forEach((err) => {
        const li = document.createElement("li");
        li.textContent = (err.title || "#" + err.id) + ": " + (err.message || "");
        list.appendChild(li);
      });
      errors.hidden = !errorCount;
      renderPager(errors, errorCount, state.errors_page || 1);
      if (partialBox) {
        const plist = partialBox.querySelector("ul");
        plist.textContent = "";
        partial.forEach((item) => {
          const li = document.createElement("li");
          const a = document.createElement("a");
          a.href = "post.php?action=edit&post=" + encodeURIComponent(item.id);
          a.textContent = item.title || "#" + item.id;
          li.appendChild(a);
          plist.appendChild(li);
        });
        partialBox.hidden = !partialCount;
        renderPager(partialBox, partialCount, state.partial_page || 1);
      }
      if (announce) {
        speak(text, "polite");
      }
    };
    function renderPager(box, count, page) {
      const nav = box && box.querySelector(".graceac-pager");
      if (!nav) {
        return;
      }
      const per = state.per_page || 50;
      const total = Math.max(1, Math.ceil(count / per));
      nav.hidden = total < 2;
      const first = count ? (page - 1) * per + 1 : 0;
      const last = Math.min(count, page * per);
      nav.querySelector(".graceac-pager__label").textContent = sprintf(
        /* translators: 1: first item shown, 2: last item shown, 3: total items, 4: page number, 5: number of pages. */
        __("Showing %1$d–%2$d of %3$d (page %4$d of %5$d)", "graceful-accessibility-checker"),
        first,
        last,
        count,
        page,
        total
      );
      nav.querySelector('[data-page="prev"]').disabled = page <= 1;
      nav.querySelector('[data-page="next"]').disabled = page >= total;
    }
    const update = async (data) => {
      state = await apiFetch({ path: "/graceac/v1/queue", method: "POST", data: { ...data, ...pageArgs() } });
      return state;
    };
    const showPage = async (list, delta, btn) => {
      pages[list] = Math.max(1, pages[list] + delta);
      const args = pageArgs();
      state = await apiFetch({ path: "/graceac/v1/queue?partial_page=" + args.partial_page + "&errors_page=" + args.errors_page });
      pages.partial = state.partial_page || 1;
      pages.errors = state.errors_page || 1;
      render(false);
      const box = list === "partial" ? partialBox : errors;
      const label = box.querySelector(".graceac-pager__label");
      speak(label.textContent, "polite");
      if (btn.disabled) {
        box.querySelector(btn.getAttribute("data-page") === "next" ? '[data-page="prev"]' : '[data-page="next"]').focus();
      }
    };
    [[partialBox, "partial"], [errors, "errors"]].forEach(([box, list]) => {
      if (!box) {
        return;
      }
      box.querySelectorAll(".graceac-pager [data-page]").forEach((btn) => {
        btn.addEventListener("click", () => showPage(list, btn.getAttribute("data-page") === "next" ? 1 : -1, btn));
      });
    });
    const loop = async () => {
      if (looping) {
        return;
      }
      looping = true;
      let count = 0;
      while (state.status === "running" && state.remaining.length) {
        const id = state.remaining[0];
        controller = new AbortController();
        let ok = true;
        let message = "";
        let partial = false;
        try {
          const res = await window.graceac.scan.run({ object_type: "post", object_id: id }, { profile: "full", scanType: "content_queue", signal: controller.signal });
          partial = Boolean(res && res.partial);
        } catch (e) {
          if (leaving || e && e.code === "aborted") {
            break;
          }
          ok = false;
          message = e && e.message || __("The scan could not finish.", "graceful-accessibility-checker");
        }
        if (state.status !== "running" || leaving) {
          break;
        }
        await update({ action: "progress", id, ok, partial, message });
        count++;
        render(count % 10 === 0 || state.status === "done");
        await sleep(300);
      }
      looping = false;
      controller = null;
      render(state.status === "done");
    };
    form.addEventListener("submit", (e) => e.preventDefault());
    buttons.start.addEventListener("click", async () => {
      const types = Array.from(form.querySelectorAll('input[name="post_types[]"]:checked')).map((i) => i.value);
      const days = parseInt(form.querySelector("#graceac-days").value, 10) || 0;
      pages.partial = 1;
      pages.errors = 1;
      await update({ action: "start", post_types: types, days });
      render(true);
      buttons.pause.focus();
      loop();
    });
    buttons.pause.addEventListener("click", async () => {
      await update({ action: "pause" });
      if (controller) {
        controller.abort();
      }
      render(true);
      buttons.resume.focus();
    });
    buttons.resume.addEventListener("click", async () => {
      await update({ action: "resume" });
      render(true);
      buttons.pause.focus();
      loop();
    });
    buttons.cancel.addEventListener("click", async () => {
      if (controller) {
        controller.abort();
      }
      state = await apiFetch({ path: "/graceac/v1/queue", method: "DELETE" });
      render(false);
      status.textContent = __("Content scan cancelled.", "graceful-accessibility-checker");
      speak(status.textContent, "polite");
      buttons.start.focus();
    });
    render(false);
    if (state.status === "running" && state.remaining.length) {
      loop();
    }
  }
  document.addEventListener("DOMContentLoaded", () => {
    initDismiss();
    initHomeScan();
    initRowScan();
    initQueue();
  });
})();

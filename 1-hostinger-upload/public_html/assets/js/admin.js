/* Admin console: confirmation for risky actions and double-submit protection. Everything works without it. */
(function () {
  "use strict";
  document.addEventListener("submit", function (e) {
    var f = e.target, msg = f.getAttribute("data-confirm") || (e.submitter && e.submitter.getAttribute("data-confirm"));
    if (msg && !window.confirm(msg)) { e.preventDefault(); return; }
    if (f.dataset.sent) { e.preventDefault(); return; }
    if ((f.method || "").toLowerCase() === "post") { f.dataset.sent = "1"; setTimeout(function () { delete f.dataset.sent; }, 4000); }
  });
  document.addEventListener("click", function (e) {
    var b = e.target.closest("[data-menu]"); if (b) { var on = document.getElementById("side").classList.toggle("open"); b.setAttribute("aria-expanded", on); }
    var all = e.target.closest("[data-all]"); if (all) document.querySelectorAll('input[name="' + all.dataset.all + '"]').forEach(function (x) { x.checked = all.checked; });
    if (e.target.closest("[data-print]")) window.print();
    document.querySelectorAll(".colpick[open],.saveview[open]").forEach(function (d) { if (!d.contains(e.target)) d.open = false; });
  });
  document.addEventListener("submit", function (e) { var f = e.target.closest("[data-cols]"); if (f) f.elements.cols.value = [].map.call(f.querySelectorAll("input[type=checkbox]:checked"), function (x) { return x.value; }).join(","); }, true);
  var sc = document.querySelector("[data-autofocus]"); if (sc) sc.focus();
  /* only one kind of period: a preset, or the two dates */
  document.addEventListener("change", function (e) { var f = e.target.closest(".period"); if (!f) return; if (e.target.type === "date") f.elements.range.value = "custom"; else if (e.target.name === "range" && e.target.value !== "custom") f.submit(); });
  /* do not lose an unfinished form */
  var dirty = false; document.addEventListener("input", function (e) { var f = e.target.form; if (f && (f.method || "") === "post" && f.classList.contains("guard")) dirty = true; });
  document.addEventListener("submit", function () { dirty = false; }); window.addEventListener("beforeunload", function (e) { if (dirty) e.preventDefault(); });
})();

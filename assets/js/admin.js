/* Admin console: confirmation for risky actions and double-submit protection. Everything works without it. */
(function () {
  "use strict";
  document.addEventListener("submit", function (e) {
    var f = e.target, msg = f.getAttribute("data-confirm") || (e.submitter && e.submitter.getAttribute("data-confirm"));
    if (msg && !window.confirm(msg)) { e.preventDefault(); return; }
    if (f.dataset.sent) { e.preventDefault(); return; }
    if ((f.method || "").toLowerCase() === "post") { f.dataset.sent = "1"; setTimeout(function () { delete f.dataset.sent; }, 4000); }
  });
  /* phone menu: slides in from the left, closes on the dimmed area, Escape or a link */
  function menu(open) {
    var side = document.getElementById("side"), scrim = document.querySelector(".scrim"); if (!side) return;
    side.classList.toggle("open", open); if (scrim) { scrim.hidden = false; scrim.classList.toggle("on", open); }
    document.querySelectorAll("[data-menu][aria-expanded]").forEach(function (x) { x.setAttribute("aria-expanded", open); });
    document.documentElement.style.overflow = open && window.innerWidth <= 900 ? "hidden" : "";
  }
  document.addEventListener("keydown", function (e) { if (e.key === "Escape") menu(false); });
  /* new category: fill the web name from the name until it is typed by hand */
  document.addEventListener("input", function (e) {
    var f = e.target.form; if (!f) return; var dst = f.querySelector("[data-slug-dst]");
    if (e.target.matches("[data-slug-dst]")) { e.target.dataset.own = e.target.value ? "1" : ""; return; }
    if (!dst || !e.target.matches("[data-slug-src]") || dst.dataset.own || (dst.defaultValue && dst.defaultValue !== "")) return;
    dst.value = e.target.value.toLowerCase().normalize("NFKD").replace(/[\u0300-\u036f]/g, "").replace(/[^a-z0-9]+/g, "-").replace(/^-+|-+$/g, "").slice(0, 64);
  });
  document.addEventListener("click", function (e) {
    var b = e.target.closest("[data-menu]"); if (b) menu(!document.getElementById("side").classList.contains("open"));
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

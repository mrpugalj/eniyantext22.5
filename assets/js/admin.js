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

  /* photo picker: small previews of the chosen files; product photos upload as soon as they are chosen */
  document.addEventListener("change", function (e) {
    var t = e.target; if (t.type !== "file") return;
    var box = t.closest("label") && t.closest("label").nextElementSibling;
    if (t.hasAttribute("data-preview") && box && box.classList.contains("previews")) {
      box.innerHTML = ""; [].slice.call(t.files || [], 0, 24).forEach(function (f) { var i = document.createElement("img"); i.alt = f.name; i.src = URL.createObjectURL(f); box.appendChild(i); });
      var lab = t.closest("label").querySelector("b"); if (lab) lab.textContent = t.files.length + (t.files.length === 1 ? " photo chosen" : " photos chosen") + " · tap to change";
    }
    if (t.hasAttribute("data-autosubmit") && t.files && t.files.length) { var lb = t.closest("label"); if (lb) lb.classList.add("busy"); var b = lb && lb.querySelector("b"); if (b) b.textContent = "Uploading…"; t.form.submit(); }
  });
  /* "Latest products" slider buttons */
  document.addEventListener("click", function (e) {
    var b = e.target.closest("[data-slide]"); if (!b) return; var tr = b.closest(".slider").querySelector(".slider-track");
    tr.scrollBy({ left: (tr.clientWidth * 0.8) * (+b.dataset.slide), behavior: "smooth" });
  });
  /* what the customer pays: updates while typing */
  var pb = document.querySelector("[data-paybox]");
  if (pb) {
    var form = document.querySelector(".qform"), rs = function (p) { return "₹" + (p / 100).toLocaleString("en-IN", { maximumFractionDigits: 2 }); };
    var num = function (v) { v = String(v || "").replace(/[,₹\s]/g, ""); return /^\d+(\.\d{1,2})?$/.test(v) ? Math.round(parseFloat(v) * 100) : null; };
    var calc = function () {
      var g = function (n) { return form.querySelector('[data-pay="' + n + '"]'); }, price = g("price") ? num(g("price").value) : null;
      var shopOn = g("codon") ? g("codon").checked : pb.dataset.codon === "1";
      var fee = g("fee") ? num(g("fee").value) : +pb.dataset.fee, cod = shopOn && g("cod") && g("cod").checked, free = g("free") && g("free").checked;
      var nt = pb.querySelector('[data-out="note"]'); if (nt && nt.firstChild && nt.firstChild.nodeType === 3) nt.firstChild.textContent = (shopOn ? "" : "Cash on delivery is switched off for the whole shop. ") + "The delivery charge is added at checkout from ";
      var o = function (n) { return pb.querySelector('[data-out="' + n + '"]'); };
      if (o("price") && g("price")) o("price").textContent = price === null ? "—" : rs(price);
      o("ship").textContent = free ? "Free" : "By PIN code & weight";
      o("fee").textContent = cod ? "+ " + rs(fee || 0) : "Not offered";
      if (g("price")) o("total").textContent = price === null ? "—" : rs(price + (cod ? fee || 0 : 0)) + (free ? "" : " + delivery");
    };
    form.addEventListener("input", calc); form.addEventListener("change", calc); calc();
  }

  /* phones: long filter and bulk boxes fold behind a button until needed */
  if (window.innerWidth <= 600) [].forEach.call(document.querySelectorAll("form.filters:not(.period), form.bulkbar"), function (f) {
    var used = f.classList.contains("filters") && [].some.call(f.querySelectorAll("input:not([type=hidden]), select"), function (x) { return x.type === "checkbox" ? x.checked : x.value !== "" && x.selectedIndex !== 0; });
    if (used) return; var b = document.createElement("button"); b.type = "button"; b.className = "btn sm ghost foldbtn";
    b.textContent = f.classList.contains("bulkbar") ? "Change many at once…" : "Search & filter"; f.hidden = true; f.parentNode.insertBefore(b, f);
    b.addEventListener("click", function () { f.hidden = !f.hidden; });
  });
})();

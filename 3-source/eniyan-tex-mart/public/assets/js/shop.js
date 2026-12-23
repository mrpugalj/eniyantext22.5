/* Online shopping glue: CSRF for API calls, PIN check, sending the enquiry bag's buyable items to the server bag. */
(function () {
  "use strict";
  var tokenP = null;
  window.ETMcsrf = function () {
    var m = document.querySelector('meta[name="csrf-token"]');
    if (m && m.content) return Promise.resolve(m.content);
    if (!tokenP) tokenP = fetch("api/csrf", { credentials: "same-origin", headers: { Accept: "application/json" } }).then(function (r) { return r.json(); }).then(function (j) { return j.token; });
    return tokenP;
  };

  window.ETMcheckout = function (items) {
    if (!items.length) { location.href = "cart"; return; }
    window.ETMcsrf().then(function (t) {
      return fetch("cart/import", { method: "POST", credentials: "same-origin", headers: { "Content-Type": "application/json", Accept: "application/json", "X-CSRF-Token": t }, body: JSON.stringify({ items: items }) });
    }).then(function () { location.href = "cart"; });
  };

  /* cached public pages carry no per-visitor token: fetch it at submit time */
  document.addEventListener("submit", function (e) {
    var t = e.target.querySelector && e.target.querySelector("input[data-csrf]");
    if (!t || t.value) return;
    e.preventDefault();
    var f = e.target;
    window.ETMcsrf().then(function (tok) { t.value = tok; f.submit(); });
  }, true);

  document.addEventListener("submit", function (e) {
    var f = e.target.closest("[data-pin-check]");
    if (!f) return;
    e.preventDefault();
    var pin = f.elements.pin.value.trim(), out = f.querySelector(".form-msg");
    if (!/^[1-9][0-9]{5}$/.test(pin)) { out.className = "form-msg err"; out.textContent = "Enter a valid 6-digit PIN code."; return; }
    out.className = "form-msg"; out.textContent = "Checking…";
    var v = f.elements.variant, q = document.getElementById("pdQty");
    fetch("api/pincode?pin=" + encodeURIComponent(pin) + (v ? "&variant=" + v.value + "&qty=" + (q ? q.value : 1) : ""), { credentials: "same-origin", headers: { Accept: "application/json" } }).then(function (r) { return r.json(); }).then(function (j) {
      out.className = "form-msg " + (j.ok ? "ok" : "err"); out.textContent = j.message || j.error || "";
    }).catch(function () { out.className = "form-msg err"; out.textContent = "Could not check right now. Try again."; });
  });

  /* server-rendered product page: thumbnails swap the main photo without a reload */
  document.addEventListener("click", function (e) {
    var a = e.target.closest(".pd-thumbs a");
    if (!a) return;
    e.preventDefault();
    var main = document.querySelector("#pdMain picture, #pdMain img"), pic = a.querySelector("picture, img");
    if (main && pic) { var c = pic.cloneNode(true); c.querySelectorAll("source").forEach(function (s) { s.sizes = "(max-width:860px) 100vw, 560px"; }); main.replaceWith(c); }
    document.querySelectorAll(".pd-thumbs a").forEach(function (x) { x.classList.toggle("on", x === a); });
  });

  function post(url, data) {
    return window.ETMcsrf().then(function (t) {
      return fetch(url, { method: "POST", credentials: "same-origin", headers: { "Content-Type": "application/json", Accept: "application/json", "X-CSRF-Token": t }, body: JSON.stringify(data) });
    }).then(function (r) { return r.json().then(function (j) { j._ok = r.ok; return j; }); });
  }

  /* one buyable piece straight into the shopping bag */
  window.ETMbuy = function (variant, qty) { return post("cart/add", { variant: variant, qty: qty || 1 }); };

  /* choosing a size or colour: same page, same address, only the product part is replaced */
  document.addEventListener("click", function (e) {
    var a = e.target.closest("a[data-variant]"), pd = document.getElementById("pd");
    if (!a || !pd || e.metaKey || e.ctrlKey || e.shiftKey) return;
    e.preventDefault(); pd.setAttribute("aria-busy", "true");
    var label = a.textContent;
    fetch(a.href, { credentials: "same-origin" }).then(function (r) { if (!r.ok) throw 0; return r.text(); }).then(function (h) {
      var d = new DOMParser().parseFromString(h, "text/html").getElementById("pd"); if (!d) throw 0;
      pd.innerHTML = d.innerHTML; pd.removeAttribute("aria-busy"); history.replaceState(null, "", a.href);
      var on = [].filter.call(pd.querySelectorAll("a[data-variant]"), function (x) { return x.textContent === label; })[0]; if (on) on.focus({ preventScroll: true });
    }).catch(function () { location.href = a.href; });
  });

  document.addEventListener("submit", function (e) {
    var f = e.target.closest("[data-restock]"); if (!f) return; e.preventDefault();
    var out = f.querySelector(".form-msg");
    post("api/offers", { email: f.elements.email.value, variant: f.elements.variant.value }).then(function (j) { out.className = "form-msg " + (j._ok ? "ok" : "err"); out.textContent = j.message || (j.errors && Object.values(j.errors)[0]) || j.error || "Please try again."; });
  });
  /* footer: new arrivals by email, confirmed from the mailbox */
  document.addEventListener("submit", function (e) {
    var f = e.target.closest("[data-offers]"); if (!f) return; e.preventDefault();
    post("api/offers", { email: f.elements.email.value }).then(function (j) {
      var m = f.parentNode.querySelector(".form-msg") || f.parentNode.appendChild(Object.assign(document.createElement("p"), { className: "form-msg" })); m.setAttribute("role", "status");
      m.className = "form-msg " + (j._ok ? "ok" : "err"); m.textContent = j.message || (j.errors && Object.values(j.errors)[0]) || j.error || "Please try again."; if (j._ok) f.reset();
    });
  });
  document.addEventListener("click", function (e) {
    var b = e.target.closest("[data-report]"); if (!b) return;
    post("api/reviews/report", { id: b.dataset.report, reason: "" }).then(function () { b.disabled = true; b.textContent = "Reported, thank you"; });
  });

  /* checkout: delivery price and total follow the address, the payment method and the service */
  var co = document.querySelector("form[data-checkout]");
  if (co) {
    var timer = null, run = 0, btn = co.querySelector("[data-place]"), PLACE = "Place order · ";
    var refresh = function () {
      var el = co.elements, d = {}; ["name", "email", "pin", "state"].forEach(function (k) { d[k] = el[k].value.trim(); });
      d.method = (co.querySelector("input[name=method]:checked") || {}).value || "prepaid"; d.service = (document.querySelector("input[data-service]:checked") || {}).value || "standard";
      if (!/^[1-9][0-9]{5}$/.test(d.pin)) return;
      var me = ++run; btn.disabled = true; btn.textContent = "Updating delivery price…";
      post("checkout/quote", d).then(function (j) {
        if (me !== run) return;
        el.quote.value = j.token || ""; btn.disabled = false;
        document.querySelectorAll("[data-summary],[data-summary-m]").forEach(function (x) { if (j.html) x.innerHTML = j.html; });
        btn.textContent = j.ok ? PLACE + j.total : "See delivery price and total";
        var pf = document.getElementById("f-pin"), old = document.getElementById("f-pin-live"); if (old) old.remove();
        var msg = j.errors && (j.errors.pin || j.errors.state); if (msg) { var s = document.createElement("small"); s.id = "f-pin-live"; s.className = "err"; s.setAttribute("role", "status"); s.textContent = msg; pf.after(s); }
      }).catch(function () { if (me === run) { btn.disabled = false; el.quote.value = ""; btn.textContent = "See delivery price and total"; } });
    };
    var later = function () { clearTimeout(timer); timer = setTimeout(refresh, 450); };
    co.addEventListener("change", function (e) { if (["pin", "state", "method", "email"].indexOf(e.target.name) > -1) later(); });
    co.addEventListener("input", function (e) { if (e.target.name === "pin" && e.target.value.length === 6) later(); });
    document.addEventListener("change", function (e) { if (e.target.matches("input[data-service]")) refresh(); });
    var bk = co.querySelector("[data-book]");
    if (bk) bk.addEventListener("change", function () { if (!bk.value) return; var a = JSON.parse(bk.value); Object.keys(a).forEach(function (k) { if (co.elements[k]) co.elements[k].value = a[k]; }); refresh(); });
    var es = document.getElementById("errSummary"); if (es) es.focus();
  }

  /* payment being confirmed: look again for up to two minutes */
  var poll = document.querySelector("[data-poll]"), tries = 0;
  if (poll) var iv = setInterval(function () {
    if (++tries > 12) return clearInterval(iv);
    fetch(poll.dataset.poll, { credentials: "same-origin", headers: { Accept: "application/json" } }).then(function (r) { return r.json(); }).then(function (j) { if (j.status && j.status !== "pending_payment") location.reload(); }).catch(function () {});
  }, 10000);
})();

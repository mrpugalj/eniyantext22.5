/* =====================================================================
   Motion — the site's single animation controller.
   Reads all timing from the CSS variables in assets/css/motion.css so
   CSS and JS always agree. Pages and components never set their own
   timers or observers; they call Motion.* instead.
   ===================================================================== */
(function(){
"use strict";
const root = document.documentElement;
const mq = window.matchMedia ? matchMedia("(prefers-reduced-motion: reduce)") : {matches:false};

/* Parse "650ms" / "6.5s" / "70" into milliseconds */
function ms(v){ v = String(v||"").trim(); if(!v) return 0; const n = parseFloat(v); return /ms$/.test(v) ? n : /s$/.test(v) ? n*1000 : n; }
function token(name){ return getComputedStyle(root).getPropertyValue(name).trim(); }
function t(name){ return ms(token(name)); }

const Motion = {
  get reduced(){ return mq.matches; },
  token, t,
  /* Common timings, always read live from CSS */
  get timing(){ return { micro:t("--dur-1"), fast:t("--dur-2"), base:t("--dur-3"), slow:t("--dur-4"), slider:t("--slide-interval"), stagger:t("--stagger"), counter:t("--counter-dur") }; },
  ease:{ out:"var(--ease-out)", emph:"var(--ease-emph)", spring:"var(--ease-spring)", inOut:"var(--ease-in-out)" }
};

/* ---------- Scroll reveal (idempotent: call observe() after rendering) ---------- */
let io = null;
const finish = el => {
  const done = () => { el.classList.add("is-done"); el.removeAttribute("data-reveal"); el.style.removeProperty("--i"); };
  const delay = (parseFloat(el.style.getPropertyValue("--i"))||0) * t("--stagger") + t("--dur-4") + 60;
  setTimeout(done, delay);
};
if("IntersectionObserver" in window && !Motion.reduced){
  io = new IntersectionObserver(entries => entries.forEach(e => {
    if(!e.isIntersecting) return;
    e.target.classList.add("is-in"); io.unobserve(e.target); finish(e.target);
  }), {threshold:.12, rootMargin:"0px 0px -6% 0px"});
} else root.classList.add("no-motion");

Motion.observe = function(scope){
  scope = scope || document;
  const max = parseInt(token("--stagger-max"),10) || 8;
  /* stagger groups: give each revealing child an index */
  const groups = [...scope.querySelectorAll("[data-stagger]")];
  if(scope.matches && scope.matches("[data-stagger]")) groups.unshift(scope);
  groups.forEach(g => {
    const kids = [...g.children].filter(k => !k.hasAttribute("data-reveal-skip"));
    kids.forEach((k,i) => { if(!k.hasAttribute("data-reveal") && !k.classList.contains("is-done")) k.setAttribute("data-reveal", g.dataset.stagger || "up"); k.style.setProperty("--i", Math.min(i,max)); });
  });
  scope.querySelectorAll("[data-delay]").forEach(el => el.style.setProperty("--i", el.dataset.delay));
  const els = scope.querySelectorAll("[data-reveal]:not(.is-in)");
  if(!io){ els.forEach(el => { el.classList.add("is-in"); el.removeAttribute("data-reveal"); }); Motion.words(scope); return; }
  els.forEach(el => io.observe(el));
  Motion.words(scope);
};

/* ---------- Word-by-word headings ----------
   <h2 data-words>…</h2> — words are wrapped once (inner markup such as <em> is kept),
   then animated with --word-stagger when the heading scrolls into view. */
function splitWords(el){
  if(el.dataset.split) return; el.dataset.split = "1"; let i = 0;
  const walk = node => { [...node.childNodes].forEach(n => {
    if(n.nodeType === 3){ const parts = n.textContent.split(/(\s+)/); const frag = document.createDocumentFragment();
      parts.forEach(t => { if(!t) return; if(/^\s+$/.test(t)){ frag.appendChild(document.createTextNode(t)); return; } const s = document.createElement("span"); s.className = "w"; s.style.setProperty("--wi", i++); s.textContent = t; frag.appendChild(s); });
      n.replaceWith(frag); }
    else if(n.nodeType === 1 && !n.classList.contains("w")) walk(n); }); };
  walk(el);
}
Motion.split = splitWords;
Motion.words = function(scope){
  const els = (scope||document).querySelectorAll("[data-words]:not(.is-words)");
  els.forEach(splitWords);
  if(!("IntersectionObserver" in window) || Motion.reduced){ els.forEach(e=>e.classList.add("is-words")); return; }
  const o = new IntersectionObserver(es => es.forEach(e => { if(e.isIntersecting){ e.target.classList.add("is-words"); o.unobserve(e.target); } }), {threshold:.3});
  els.forEach(e => o.observe(e));
};

/* ---------- Number counters ---------- */
Motion.count = function(el, to, opts){
  opts = opts || {};
  const dur = opts.duration || t("--counter-dur"), suffix = opts.suffix || "", from = 0;
  if(Motion.reduced || !isFinite(to)){ el.textContent = to + suffix; return; }
  let start = null;
  const ease = x => 1 - Math.pow(1 - x, 3);
  const step = ts => { if(!start) start = ts; const p = Math.min(1,(ts-start)/dur); el.textContent = Math.round(from + (to-from)*ease(p)).toLocaleString("en-IN") + suffix; if(p<1) requestAnimationFrame(step); };
  requestAnimationFrame(step);
};
Motion.countOnView = function(scope){
  (scope||document).querySelectorAll("[data-count]").forEach(el => {
    const to = parseFloat(el.dataset.count), sfx = el.dataset.suffix || "";
    if(!("IntersectionObserver" in window) || Motion.reduced){ el.textContent = to + sfx; return; }
    el.textContent = "0" + sfx;
    const o = new IntersectionObserver(es => es.forEach(e => { if(e.isIntersecting){ Motion.count(el,to,{suffix:sfx}); o.disconnect(); } }),{threshold:.6});
    o.observe(el);
  });
};

/* ---------- Timer helper for loops (sliders, countdowns) ----------
   Pauses automatically when the tab is hidden or when reduced motion is on. */
Motion.loop = function(fn, interval){
  let id = null, paused = false;
  const start = () => { stop(); if(!paused && !document.hidden) id = setInterval(fn, interval); };
  const stop = () => { if(id){ clearInterval(id); id = null; } };
  document.addEventListener("visibilitychange", () => document.hidden ? stop() : start());
  return { start, stop, pause(){ paused = true; stop(); }, resume(){ paused = false; start(); }, restart(){ start(); } };
};

/* ---------- Re-trigger a keyframe class (e.g. badge pop) ---------- */
Motion.replay = function(el, cls){ if(!el || Motion.reduced) return; el.classList.remove(cls); void el.offsetWidth; el.classList.add(cls); };

/* ---------- Header scroll state (shared by every page) ---------- */
Motion.onScroll = function(fn){ let raf = 0; const run = () => { raf = 0; fn(scrollY); }; addEventListener("scroll", () => { if(!raf) raf = requestAnimationFrame(run); }, {passive:true}); run(); };

window.Motion = Motion;
})();

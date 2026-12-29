/* =====================================================================
   UI — reusable components for every page.
   Header · Navigation · Hero · HeroSlider · SectionHead · Cards ·
   Buttons · Promo banners · Drawers · Modals · Toasts · Footer ·
   Floating actions. Content comes from assets/js/data.js.
   Animation timing always comes from Motion (assets/js/motion.js).
   ===================================================================== */
(function(){
"use strict";
const D = window.ETM, S = D.SETTINGS, M = window.Motion;
const $ = (s,r=document)=>r.querySelector(s), $$ = (s,r=document)=>[...r.querySelectorAll(s)];
const esc = s => String(s==null?"":s).replace(/[&<>"']/g,c=>({"&":"&amp;","<":"&lt;",">":"&gt;",'"':"&quot;","'":"&#39;"}[c]));
const inr = n => "₹" + n.toLocaleString("en-IN", {minimumFractionDigits: n%1 ? 2 : 0}); /* paise are never rounded away */
const slugify = s => String(s).toLowerCase().replace(/[^a-z0-9]+/g,"-").replace(/^-|-$/g,"");
const absUrl = u => { try{ return new URL(u, location.href).href; }catch(e){ return u; } };
const tel = () => "tel:" + String(S.phone||"").replace(/[^+\d]/g,"");
const waLink = text => "https://wa.me/" + S.whatsapp + "?text=" + encodeURIComponent(text);
const GREETING = `Hi ${S.name}, I would like to enquire about your collections.`;

/* ---------------- Icons ---------------- */
const P = {
  arrow:'<path d="M5 12h14M13 6l6 6-6 6"/>', chev:'<path d="m6 9 6 6 6-6"/>', chevR:'<path d="m9 6 6 6-6 6"/>',
  search:'<circle cx="11" cy="11" r="7"/><path d="m20 20-3.5-3.5"/>', menu:'<path d="M4 7h16M4 12h16M4 17h10"/>',
  close:'<path d="M6 6l12 12M18 6 6 18"/>', heart:'<path d="M12 20s-7.5-4.6-9.3-9.2C1.4 7.4 3.6 4 7 4c2 0 3.4 1.1 5 3 1.6-1.9 3-3 5-3 3.4 0 5.6 3.4 4.3 6.8C19.5 15.4 12 20 12 20z"/>',
  bag:'<path d="M5 8h14l-1 12H6z"/><path d="M9 8V6a3 3 0 0 1 6 0v2"/>', bagPlus:'<path d="M5 8h14l-1 12H6z"/><path d="M9 8V6a3 3 0 0 1 6 0v2M12 11v6M9 14h6"/>',
  eye:'<path d="M2 12s3.6-7 10-7 10 7 10 7-3.6 7-10 7S2 12 2 12z"/><circle cx="12" cy="12" r="3"/>',
  pin:'<path d="M12 21s-7-6.2-7-12a7 7 0 0 1 14 0c0 5.8-7 12-7 12z"/><circle cx="12" cy="9" r="2.5"/>',
  phone:'<path d="M5 4h4l2 5-2.5 1.5a11 11 0 0 0 5 5L15 13l5 2v4a2 2 0 0 1-2 2A16 16 0 0 1 3 6a2 2 0 0 1 2-2"/>',
  clock:'<circle cx="12" cy="12" r="9"/><path d="M12 7v5l3 2"/>', mail:'<rect x="3" y="5" width="18" height="14" rx="2"/><path d="m3 7 9 6 9-6"/>',
  ig:'<rect x="3" y="3" width="18" height="18" rx="5"/><circle cx="12" cy="12" r="4"/><circle cx="17.2" cy="6.8" r=".6"/>',
  fb:'<path d="M14 8h3V4h-3a4 4 0 0 0-4 4v3H7v4h3v6h4v-6h3l1-4h-4V8z"/>',
  filter:'<path d="M3 5h18l-7 8v6l-4-2v-4z"/>', shield:'<path d="M12 3 4 6v6c0 4.5 3.4 8 8 9 4.6-1 8-4.5 8-9V6z"/><path d="m9 12 2 2 4-4"/>',
  box:'<path d="M21 8 12 3 3 8v8l9 5 9-5z"/><path d="m3 8 9 5 9-5M12 13v8"/>', chat:'<path d="M21 11.5a8.4 8.4 0 0 1-12.4 7.4L3 21l2.1-5.4A8.4 8.4 0 1 1 21 11.5z"/>',
  check:'<circle cx="12" cy="12" r="9"/><path d="m8.5 12.5 2.5 2.5 4.5-5"/>', tick:'<path d="m5 12.5 4.5 4.5L19 7.5"/>',
  store:'<path d="M4 9 5.5 4h13L20 9M4 9v11h16V9M4 9a2.7 2.7 0 0 0 5.3 0 2.7 2.7 0 0 0 5.4 0A2.7 2.7 0 0 0 20 9"/><path d="M10 20v-5h4v5"/>',
  users:'<circle cx="9" cy="8" r="3.5"/><path d="M2.5 20c.8-3.5 3.3-5.5 6.5-5.5s5.7 2 6.5 5.5M16 4.8a3.5 3.5 0 0 1 0 6.4M18 14.8c1.8.7 3 2.3 3.5 5.2"/>',
  sparkle:'<path d="M12 3v4M12 17v4M3 12h4M17 12h4M6 6l2.5 2.5M15.5 15.5 18 18M6 18l2.5-2.5M15.5 8.5 18 6"/>',
  gift:'<rect x="3" y="8" width="18" height="13" rx="2"/><path d="M12 8v13M3 12h18M12 8c-2-4-6-4-6-1.5S9 8 12 8zm0 0c2-4 6-4 6-1.5S15 8 12 8z"/>',
  tag:'<path d="M3 12V4h8l10 10-8 8z"/><circle cx="7.5" cy="7.5" r="1.5"/>', up:'<path d="M12 19V5M6 11l6-6 6 6"/>',
  ruler:'<path d="M3 17 17 3l4 4L7 21z"/><path d="m7 13 2 2M10 10l2 2M13 7l2 2"/>', trash:'<path d="M4 7h16M9 7V4h6v3M6 7l1 13h10l1-13"/>',
  /* department illustrations */
  shirt:'<path d="M8 3 3 6l2 5 3-1v11h8V10l3 1 2-5-5-3a4 4 0 0 1-8 0z"/><path d="M12 7v14M10.5 10h0M10.5 13h0"/>',
  dress:'<path d="M9 3h6l-1 4 5 14H5l5-14z"/><path d="M10 7h4M8 14c2.5 1.2 5.5 1.2 8 0"/>',
  saree:'<path d="M4 20c3-6 3-11 1-16h9c3 4 4 10 6 16z"/><path d="M5 4c4 2 8 2 9 0M7 20c1-4 1-8 0-12M16 20c-1-3-2-6-4-9"/>',
  home:'<path d="M3 11 12 4l9 7"/><path d="M5 10v10h14V10"/><path d="M8 20v-5h8v5M8 15c1.3-1 2.7-1 4 0s2.7 1 4 0"/>',
  cosmetic:'<path d="M9 9h6v12H9z"/><path d="M10 9V5h4v4M11 5V3h2v2"/><path d="M15 14h3v7h-3"/>',
  appliance:'<rect x="4" y="3" width="16" height="18" rx="2"/><circle cx="12" cy="13" r="4.5"/><path d="M4 7h16M7 5h.01M10 5h.01"/>',
  percent:'<circle cx="12" cy="12" r="9"/><path d="m9 15 6-6"/><circle cx="9.3" cy="9.3" r=".8"/><circle cx="14.7" cy="14.7" r=".8"/>',
  star:'<path d="m12 3 2.7 5.6 6.1.9-4.4 4.3 1 6.1L12 17l-5.4 2.9 1-6.1L3.2 9.5l6.1-.9z"/>',
  bagStar:'<path d="M5 8h14l-1 12H6z"/><path d="M9 8V6a3 3 0 0 1 6 0v2"/><path d="m12 11 1 2 2 .3-1.5 1.4.4 2-1.9-1-1.9 1 .4-2L9 13.3l2-.3z"/>',
  cake:'<path d="M4 20h16v-7a2 2 0 0 0-2-2H6a2 2 0 0 0-2 2z"/><path d="M4 15c2 1.5 4 1.5 6 0s4-1.5 6 0 3 1 4 0M12 11V7M12 4.5v.01"/>',
  needle:'<path d="M4 20 18 6a2 2 0 0 1 3 3L7 23"/><path d="M14 4c-6 0-10 3-10 7 0 3 3 4 6 3"/>'
};
const PLAY = '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M7 4.5v15l13-7.5z"/></svg>';
const icon = (n, cls="") => `<svg class="ic ${cls}" viewBox="0 0 24 24" aria-hidden="true">${P[n]||""}</svg>`;
const WA = '<svg class="wa" viewBox="0 0 32 32" aria-hidden="true"><path d="M16 3a13 13 0 0 0-11.2 19.6L3 29l6.6-1.7A13 13 0 1 0 16 3zm0 23.6c-2 0-4-.5-5.6-1.6l-.4-.2-3.9 1 1-3.8-.3-.4A10.6 10.6 0 1 1 16 26.6zm5.8-7.9c-.3-.2-1.9-.9-2.2-1s-.5-.2-.7.2-.8 1-1 1.2-.4.2-.7.1a8.7 8.7 0 0 1-4.3-3.8c-.3-.6.3-.5.9-1.7.1-.2 0-.4 0-.5l-1-2.3c-.2-.6-.5-.5-.7-.5h-.6a1.2 1.2 0 0 0-.9.4 3.8 3.8 0 0 0-1.2 2.8 6.6 6.6 0 0 0 1.4 3.5 15 15 0 0 0 5.8 5.1c2.1.9 2.9 1 3.9.8a3.3 3.3 0 0 0 2.2-1.6 2.7 2.7 0 0 0 .2-1.6c-.1-.1-.3-.2-.6-.4z"/></svg>';

/* ---------------- Catalogue data ---------------- */
const CATS = D.CATEGORIES.map(c=>({...c, slug:c.slug||slugify(c.name)}));
const DEPTS = D.DEPARTMENTS;
const imgSrc = f => !f ? "" : /^(https?:|data:|assets\/)/.test(f) ? f : "assets/img/" + f;
/* Responsive photo: AVIF + WebP at several widths (made by _dev/optimize-images.js), original JPG as fallback.
   sizes = how wide it shows; attrs = loading / fetchpriority etc. Width/height reserve space (no layout shift). */
const pic = (f, alt="", sizes="100vw", attrs='loading="lazy"') => {
  const name = String(f||"").replace(/^assets\/img\//,""), m = (window.ETM_IMG||{})[name], src = esc(imgSrc(f));
  if(!m) return `<img src="${src}" alt="${esc(alt)}" ${attrs} decoding="async">`;
  const set = ext => m.sizes.map(w=>`assets/img/opt/${name.replace(/\.[^.]+$/,"")}-${w}.${ext} ${w}w`).join(", ");
  return `<picture>${m.fmt==="webp"?"":`<source type="image/avif" srcset="${set("avif")}" sizes="${sizes}">`}<source type="image/webp" srcset="${set("webp")}" sizes="${sizes}"><img src="${src}" alt="${esc(alt)}" width="${m.w}" height="${m.h}" ${attrs} decoding="async"></picture>`;
};
const PRODUCTS = D.PRODUCTS.map((p,i)=>({stock:"ask",price:null,gallery:[],occ:[],featured:false,isNew:false,desc:"",...p,order:i,slug:p.slug||slugify(p.code||p.name)}));
const catOf = s => CATS.find(c=>c.slug===s);
const deptOf = p => { const c = catOf(p.cat); return c ? DEPTS.find(d=>d.slug===c.dept) : null; };
const bySlug = s => PRODUCTS.find(p=>p.slug===s);
const byCode = c => PRODUCTS.find(p=>p.code===c);
const pUrl = p => "product/" + encodeURIComponent(p.slug); /* one product page for every item */
const stockLbl = {in:"In stock", out:"Out of stock", ask:"Check availability"};
const priceHTML = p => typeof p.price==="number" ? `<div class="price"><b>${p.from?`<small class="from">From</small> ${inr(p.from)}`:inr(p.price)}</b>${p.was&&!p.from?` <s>${inr(p.was)}</s>`:""}${p.stock==="out"?'<span class="stock out">Sold out</span>':""}</div>` : `<div class="price q"><b>Price on enquiry</b><span class="stock ${p.stock}">${stockLbl[p.stock]||""}</span></div>`;
const productMsg = p => `Hi ${S.name}, I would like to enquire about this product:\n\nProduct: ${p.name}\nCode: ${p.code||"-"}\nLink: ${absUrl(pUrl(p))}\n\nPlease share price and availability.`;
const deptCount = d => PRODUCTS.filter(p=>{ const c=catOf(p.cat); return c && c.dept===d; }).length;
const catCount = s => PRODUCTS.filter(p=>p.cat===s).length;
const Catalog = { CATS, DEPTS, PRODUCTS, catOf, deptOf, bySlug, byCode, pUrl, imgSrc, pic, stockLbl, productMsg, deptCount, catCount, waLink, absUrl, esc, inr };

/* ---------------- Local stores: enquiry bag + wishlist ---------------- */
function store(key){
  let mem = [];
  const read = () => { try{ return JSON.parse(localStorage.getItem(key)||"[]"); }catch(e){ return mem; } };
  const write = v => { mem = v; try{ localStorage.setItem(key, JSON.stringify(v)); }catch(e){} emit(); };
  const subs = new Set(); const emit = () => subs.forEach(f=>f());
  return { all:()=>read().filter(x=>byCode(x.code)), has:c=>read().some(x=>x.code===c), add(c,q=1){ const v=read(); const i=v.find(x=>x.code===c); if(i) i.qty=(i.qty||1)+q; else v.push({code:c,qty:q}); write(v); },
    set(c,q){ write(read().map(x=>x.code===c?{...x,qty:Math.max(1,q)}:x)); }, remove(c){ write(read().filter(x=>x.code!==c)); }, clear(){ write([]); },
    toggle(c){ if(this.has(c)){ this.remove(c); return false; } this.add(c); return true; }, count(){ return this.all().reduce((a,x)=>a+(x.qty||1),0); }, on(f){ subs.add(f); } };
}
const Bag = store("etm_bag"), Wish = store("etm_wish");
addEventListener("storage", e => { if(e.key==="etm_bag"||e.key==="etm_wish") UI.refreshCounts(); });

/* ---------------- Primitive components ---------------- */
function button({label, href="#", variant="primary", size="", ic="", iconLeft="", wa="", attrs="", tag="a"}){
  const cls = `btn btn-${variant}${size?" btn-"+size:""}`;
  const inner = `${iconLeft==="wa"?WA:iconLeft?icon(iconLeft):""}<span>${esc(label)}</span>${ic?icon(ic, ic==="arrow"?"ic-go":""):""}`;
  if(tag==="button") return `<button type="button" class="${cls}" ${attrs}>${inner}</button>`;
  return `<a class="${cls}" href="${esc(wa?waLink(wa):href)}" ${wa?'target="_blank" rel="noopener"':""} ${attrs}>${inner}</a>`;
}
function sectionHead({eyebrow="", title="", text="", link="", linkLabel="", tools="", center=false, h="h2"}){
  if(center) return `<div class="sec-center" data-reveal="up">${eyebrow?`<div class="eyebrow">${esc(eyebrow)}</div>`:""}<${h} class="sec-title">${title}</${h}>${text?`<p>${esc(text)}</p>`:""}</div>`;
  return `<div class="sec-head" data-reveal="up"><div>${eyebrow?`<div class="eyebrow">${esc(eyebrow)}</div>`:""}<${h}>${title}</${h}>${text?`<p>${esc(text)}</p>`:""}</div>${tools?`<div class="sec-tools">${tools}</div>`:""}${link?`<a class="link" href="${esc(link)}">${esc(linkLabel)} ${icon("arrow")}</a>`:""}</div>`;
}
function emptyState({ic="store", title="", text="", actions=""}){
  return `<div class="empty">${icon(ic)}<b>${esc(title)}</b><span>${esc(text)}</span>${actions?`<div class="row">${actions}</div>`:""}</div>`;
}
const emptyCatalogue = (what="this collection") => emptyState({ic:"store", title:`${what} — coming to the website soon`, text:`We stock this range at our ${S.city} showroom. Message us on WhatsApp to see what's in store today.`, actions: button({label:"Ask on WhatsApp", variant:"wa", size:"sm", iconLeft:"wa", wa:`Hi ${S.name}, please share what you have in ${what}.`}) + button({label:"Browse sarees", href:"products.html?dept=textile", variant:"outline", size:"sm"})});

/* What the bag button does: pieces sold online go to the shopping bag (or to the page to choose a size);
   everything else goes on the enquiry list, and says so. */
const canBuy = p => !!(S.shopping && p.buyable);
const bagLabel = p => canBuy(p) ? (p.options>1 ? "Choose options" : "Add to bag") : (Bag.has(p.code) ? "On your list" : "Add to list");
const bagIcon = p => canBuy(p) ? "bagPlus" : (Bag.has(p.code) ? "tick" : "bagPlus");

/* ---------------- Product card ---------------- */
function productCard(p){
  const c = catOf(p.cat), inBag = Bag.has(p.code), wished = Wish.has(p.code);
  const chips = [p.colour, p.design].filter(Boolean).map(x=>`<span>${esc(x)}</span>`).join("");
  return `<article class="pcard" data-code="${esc(p.code)}">
    <div class="pcard-media"><a class="thumb" href="${pUrl(p)}" aria-label="${esc(p.name)}">${pic(p.img, p.name, "(max-width:640px) 46vw, (max-width:1100px) 31vw, 280px")}</a>
      <div class="tags">${p.isNew?'<span class="tag tag-new">New</span>':""}${p.offer?`<span class="tag tag-offer">${esc(p.offer)}</span>`:""}</div>
      <div class="tools"><button type="button" class="wish-btn" data-wish="${esc(p.code)}" aria-pressed="${wished}" aria-label="Save ${esc(p.name)} to wishlist">${icon("heart")}</button>
        <button type="button" class="qv-btn" data-qv="${esc(p.code)}" aria-label="Quick view ${esc(p.name)}">${icon("eye")}</button></div></div>
    <div class="pcard-body"><div class="meta"><span class="cat">${esc(c?c.name:"Textiles")}</span><span class="code">${esc(p.code||"")}</span></div>
      <h3><a href="${pUrl(p)}">${esc(p.name)}</a></h3>
      ${chips?`<div class="spec-chips">${chips}</div>`:""}
      <div class="pcard-foot">${priceHTML(p)}<div class="pcard-acts">
        <button type="button" class="bag-btn${inBag&&!canBuy(p)?" is-added":""}" data-bag="${esc(p.code)}" aria-label="${bagLabel(p)}: ${esc(p.name)}">${icon(bagIcon(p))}</button>
        <a class="wa-btn" href="${esc(waLink(productMsg(p)))}" target="_blank" rel="noopener" aria-label="Ask about ${esc(p.name)} on WhatsApp">${WA}</a></div></div></div></article>`;
}
const productGrid = (list, emptyWhat) => list.length ? list.map(productCard).join("") : emptyCatalogue(emptyWhat);

/* Trim a product grid to complete rows (no orphan cards) at any width */
function fitRows(el){
  if(!el) return;
  const run = () => { const kids = [...el.children].filter(k=>k.classList.contains("pcard")); kids.forEach(k=>k.hidden=false);
    const cols = getComputedStyle(el).gridTemplateColumns.split(" ").filter(Boolean).length; if(kids.length <= cols) return;
    const keep = Math.floor(kids.length/cols)*cols; kids.forEach((k,i)=>{ if(i>=keep) k.hidden = true; }); };
  let t; addEventListener("resize", () => { clearTimeout(t); t = setTimeout(run, 120); });
  new MutationObserver(run).observe(el, {childList:true}); run();
}

/* Swipe row: becomes a sideways-scrolling row on phones (mobile.css), stays a grid on desktop.
   `bar` adds a thin gold scroll indicator. */
function swipeRow(el, bar){
  if(!el) return; el.classList.add("swipe"); if(!bar) return;
  const b = document.createElement("div"); b.className = "swipe-bar"; b.setAttribute("aria-hidden","true"); b.innerHTML = "<i></i>"; el.after(b);
  const i = b.firstChild, draw = () => { const max = el.scrollWidth - el.clientWidth; b.style.visibility = max>4 ? "" : "hidden"; if(max>4) i.style.transform = `translateX(${el.scrollLeft/max*(b.clientWidth - i.clientWidth)}px)`; };
  el.addEventListener("scroll", draw, {passive:true}); addEventListener("resize", draw);
  new MutationObserver(()=>{ el.scrollLeft = 0; draw(); }).observe(el, {childList:true}); draw();
}

/* ---------------- Category tiles ---------------- */
function catTile(c, i){
  const big = i===0, n = c.kind==="dept" ? deptCount(c.slug) : catCount(c.slug);
  const href = c.kind==="dept" ? `products.html?dept=${c.slug}` : `products.html?cat=${c.slug}`;
  const visual = c.img ? `<span class="pic">${pic(c.img, "", "(max-width:640px) 50vw, 400px")}</span>` : `<span class="art">${icon(c.icon||"store")}</span>`;
  return `<a class="cat-tile${big?" big":""}" href="${href}"><span><b>${esc(c.name)}</b><small>${esc(c.sub||"")}</small>
    ${n?`<span class="count">${n} design${n===1?"":"s"}</span>`:`<span class="soon">In store · ask on WhatsApp</span>`}</span>
    ${big?`<span class="btn btn-gold btn-sm" aria-hidden="true">Shop ${esc(c.name)} ${icon("arrow","ic-go")}</span>`:""}
    <span class="go">${icon("arrow")}</span>${visual}</a>`;
}
function deptTile(d, tone=""){
  const n = deptCount(d.slug);
  return `<a class="dept ${d.img?"has-img":""} ${tone}" href="products.html?dept=${d.slug}">${d.img?`${pic(d.img, "", "(max-width:640px) 100vw, 400px")}`:`<span class="art">${icon(d.icon)}</span>`}
    <b>${esc(d.name)}</b><small>${esc(d.sub)}</small><span class="count">${n?`${n} designs online`:"Available in store"}</span></a>`;
}

/* ---------------- Promo components ---------------- */
function promoTile({eyebrow, title, text, link, linkLabel, img, variant=""}){
  return `<a class="promo-tile ${variant}" href="${esc(link)}"><span class="eyebrow ${/dark|photo|lux/.test(variant)?"on-dark":""}">${esc(eyebrow)}</span><h3>${title}</h3>${text?`<p>${esc(text)}</p>`:""}
    <span class="link">${esc(linkLabel)} ${icon("arrow")}</span>${img?pic(img, "", "(max-width:640px) 60vw, 360px"):""}</a>`;
}
function promoBanner(f){
  return `<div class="promo-banner" data-reveal="scale"><div><div class="eyebrow">${esc(f.eyebrow)}</div><h2>${esc(f.title)} <em>${esc(f.highlight)}</em></h2><p>${esc(f.text)}</p>
    ${f.endsAt?`<div class="countdown-lbl">${esc(f.endLabel||"")}</div><div class="countdown" data-countdown="${esc(f.endsAt)}" aria-live="off"></div>`:""}
    ${button({label:f.cta, href:f.link, ic:"arrow"})}</div>
    <div class="promo-visual"><span class="halo dash a-spin"></span><span class="halo"></span>${pic(f.img, "", "(max-width:640px) 60vw, 360px", 'class="a-float" loading="lazy"')}</div>
    <div class="promo-side"><small>Showroom</small><b>${esc(S.city)}</b><small>${esc(S.tagline)}</small></div></div>`;
}

/* Countdown — ticks once a second through Motion.loop */
function Countdown(el){
  const end = new Date(el.dataset.countdown).getTime(); if(!isFinite(end)){ el.hidden = true; return; }
  const units = [["Days",864e5],["Hours",36e5],["Mins",6e4],["Secs",1e3]];
  el.innerHTML = units.map(([l])=>`<div><b>00</b><small>${l}</small></div>`).join("");
  const bs = $$("b", el);
  const draw = () => { let d = Math.max(0, end - Date.now());
    units.forEach(([,u],i)=>{ const v = String(Math.floor(d/u)).padStart(2,"0"); d %= u; if(bs[i].textContent!==v){ bs[i].textContent = v; M.replay(bs[i],"tick"); } });
    if(end - Date.now() <= 0){ loop.stop(); el.previousElementSibling && (el.previousElementSibling.textContent = "Happening now"); } };
  const loop = M.loop(draw, 1000); draw(); loop.start();
}

/* ---------------- Hero slider ---------------- */
function HeroSlider(root, slides){
  const items = slides.map(s=>({...s, p:byCode(s.code)})).filter(s=>s.p);
  if(!items.length){ root.hidden = true; return; }
  const keep = root.querySelector(".slide .card.c0 picture"); /* server-rendered hero photo: reuse it so the LCP image paints once */
  /* photos of the other slides are added just before they are needed, so phones do not download them all at once */
  const fan = i => [1,2].map(k=>`<span class="card c${k}" aria-hidden="true"><span class="ph">${pic(items[(i+k)%items.length].p.img, "", "(max-width:640px) 42vw, 300px")}</span></span>`).join("")
    + `<a class="card c0" href="${pUrl(items[i].p)}" tabindex="-1" aria-hidden="true"><span class="ph">${pic(items[i].p.img, "", "(max-width:640px) 70vw, 420px", i?"":'fetchpriority="high"')}</span></a>`;
  root.innerHTML = `<div class="slides" aria-live="polite">${items.map((s,i)=>{ const p=s.p, c=catOf(p.cat);
      const H = i===0 ? "h1" : "h2";
      return `<div class="slide${i?"":" is-active"}" role="group" aria-roledescription="slide" aria-label="${i+1} of ${items.length}" ${i?'aria-hidden="true"':""}>
      <div class="slide-copy"><div class="slide-tags">${p.isNew?'<span class="tag tag-new">New</span>':'<span class="tag tag-brand">Featured</span>'}<span class="tag tag-soft">${esc(s.eyebrow||(c&&c.name)||"")}</span></div>
        <span class="slide-brand">${esc(S.name)} · ${esc(S.city)}</span>
        <${H} data-words>${esc(p.name)}</${H}>
        <div class="spec-chips">${[p.code,...(s.chips||[])].map(x=>`<span>${esc(x)}</span>`).join("")}</div>
        <div class="slide-price${typeof p.price==="number"?"":" q"}">${typeof p.price==="number"?`<b>${inr(p.price)}</b>`:`<b>Price on enquiry</b><small>Ask for today's price on WhatsApp</small>`}</div>
        <div class="slide-acts">${button({label:"Shop now", href:pUrl(p), ic:"arrow"})}${button({label:bagLabel(p), variant:"outline", tag:"button", iconLeft:bagIcon(p), attrs:`data-bag="${esc(p.code)}"`})}</div></div>
      <div class="slide-visual">
        <button type="button" class="qv" data-qv="${esc(p.code)}">${icon("eye")}Quick view</button>
        <button type="button" class="loupe" data-loupe aria-pressed="false">${icon("search")}<span>Zoom fabric</span></button>
        <div class="fan">${i?"":fan(i)}</div>
        <div class="seal-ring" aria-hidden="true"><svg viewBox="0 0 112 112"><defs><path id="sealPath${i}" d="M56 56m-42 0a42 42 0 1 1 84 0a42 42 0 1 1-84 0"/></defs><text><textPath href="#sealPath${i}">STYLE · QUALITY · VALUE · ENIYAN TEX MART ·</textPath></text></svg><img class="seal-logo" src="assets/brand/eniyan-mark-96.webp" alt="" width="60" height="60"></div></div></div>`; }).join("")}</div>
    <div class="rail" role="tablist" aria-label="Choose a featured product">${items.map((s,i)=>`<button type="button" role="tab" aria-selected="${!i}" class="${i?"":"is-active"}" data-go="${i}">${pic(s.p.img, "", "64px")}<span>${esc(s.p.name)}<small>${esc(s.eyebrow||"")}</small></span><i class="bar"></i></button>`).join("")}</div>`;
  if(keep){ const fresh = root.querySelector(".slide .card.c0 picture"); if(fresh) fresh.replaceWith(keep); }
  $$(".slide [data-words]", root).forEach(M.split);
  const slideEls = $$(".slide", root), tabs = $$(".rail button", root), area = $(".slides", root);
  const small = matchMedia("(max-width:820px)"), hover = matchMedia("(hover:hover)");
  let cur = 0, settling = null, zoomed = null;
  const at = i => (i + items.length) % items.length;
  const fill = i => { const f = $(".fan", slideEls[at(i)]); if(!f.firstElementChild) f.innerHTML = fan(at(i)); };
  const around = () => { fill(cur+1); fill(cur-1); };
  const idle = window.requestIdleCallback || (f => setTimeout(f, 300));
  if(document.readyState === "complete") idle(around); else addEventListener("load", () => setTimeout(()=>idle(around), 1200), {once:true});

  /* state: tabs update first, slides swap once the new one covers the old */
  const mark = i => { tabs[cur].classList.remove("is-active"); tabs[cur].setAttribute("aria-selected","false"); tabs[i].classList.add("is-active"); tabs[i].setAttribute("aria-selected","true");
    const rail = tabs[i].parentElement; if(rail.scrollWidth > rail.clientWidth) rail.scrollTo({left: tabs[i].offsetLeft - 10, behavior: M.reduced?"auto":"smooth"}); };
  const swapTo = i => { fill(i); setTimeout(around, 400); slideEls.forEach((el,k)=>{ el.classList.toggle("is-active", k===i); if(k===i) el.removeAttribute("aria-hidden"); else el.setAttribute("aria-hidden","true"); }); };

  /* drape: on phones the next saree is drawn across the current one, following the finger */
  const cut = (dir,p) => dir>0 ? `inset(0 0 0 ${(1-p)*100}%)` : `inset(0 ${(1-p)*100}% 0 0)`;
  const peek = (i,dir,p) => { fill(i); slideEls[i].classList.add("is-peek"); slideEls[i].style.clipPath = cut(dir,p); };
  const unpeek = i => { slideEls[i].classList.remove("is-peek"); slideEls[i].style.clipPath = ""; };
  const settle = (i,dir,p,keep) => { const el = slideEls[i];
    if(keep){ mark(i); cur = i; loop.restart(); }
    const a = el.animate([{clipPath:cut(dir,p)},{clipPath:cut(dir,keep?1:0)}], {duration: M.timing[keep?"slow":"fast"], easing:"cubic-bezier(.22,.61,.36,1)", fill:"forwards"});
    const end = () => { if(settling!==end) return; settling = null; if(keep) swapTo(i); unpeek(i); a.cancel(); };
    settling = end; a.onfinish = end; };

  const unzoom = () => { if(!zoomed) return; zoomed.classList.remove("is-zoom"); const b = $(".loupe", zoomed); b.setAttribute("aria-pressed","false"); $("span",b).textContent = "Zoom fabric"; zoomed = null; resume(); };
  const go = (i, dir) => { dir = dir || (i>cur ? 1 : -1); i = at(i); if(settling) settling(); if(i===cur) return; unzoom();
    if(small.matches && !M.reduced){ peek(i,dir,0); settle(i,dir,0,true); return; }
    mark(i); cur = i; swapTo(i); loop.restart(); };
  const loop = M.loop(()=>go(cur+1, 1), M.timing.slider);
  if(!M.reduced) loop.start(); else root.classList.add("is-paused");
  const pause = () => { root.classList.add("is-paused"); loop.pause(); }, resume = () => { if(M.reduced || zoomed) return; root.classList.remove("is-paused"); loop.resume(); };

  root.addEventListener("click", e => {
    const b = e.target.closest("[data-go]"); if(b){ go(+b.dataset.go); return; }
    const z = e.target.closest("[data-loupe]");
    if(z){ if(zoomed){ unzoom(); return; } if(settling) settling(); zoomed = z.closest(".slide-visual"); zoomed.classList.add("is-zoom"); z.setAttribute("aria-pressed","true"); $("span",z).textContent = "Done"; pause(); return; }
    if(zoomed && e.target.closest(".fan")) e.preventDefault();
  });
  root.addEventListener("mouseenter", () => { if(hover.matches) pause(); }); root.addEventListener("mouseleave", () => { if(hover.matches) resume(); });
  root.addEventListener("focusin", e => { if(e.target.matches(":focus-visible")) pause(); }); root.addEventListener("focusout", e => { if(!root.contains(e.relatedTarget)) resume(); });
  root.addEventListener("keydown", e => { if(e.key==="ArrowRight") go(cur+1, 1); if(e.key==="ArrowLeft") go(cur-1, -1); if(e.key==="Escape") unzoom(); });

  /* touch: swipe between sarees, or slide over the fabric while zoomed */
  let d = null;
  const pan = e => { const r = zoomed.getBoundingClientRect(), pc = (v,s,l) => Math.max(0, Math.min(100, (v-s)/l*100)) + "%"; zoomed.style.setProperty("--ox", pc(e.clientX,r.left,r.width)); zoomed.style.setProperty("--oy", pc(e.clientY,r.top,r.height)); };
  area.addEventListener("pointerdown", e => { if(zoomed){ if(!e.target.closest(".loupe")) pan(e); return; } if(e.pointerType==="mouse" || !e.isPrimary) return; if(settling) settling(); d = {x:e.clientX, t:e.timeStamp, to:null, dir:0, p:0}; });
  area.addEventListener("pointermove", e => {
    if(zoomed){ if(e.target.closest(".fan")) pan(e); return; }
    if(!d || !e.isPrimary) return; const dx = e.clientX - d.x; if(d.to===null && Math.abs(dx) < 8) return;
    const dir = dx<0 ? 1 : -1; if(d.to===null) pause();
    if(dir!==d.dir){ if(d.to!==null) unpeek(d.to); d.dir = dir; d.to = at(cur+dir); }
    d.p = Math.min(1, Math.abs(dx)/area.clientWidth); if(small.matches && !M.reduced) peek(d.to, dir, d.p); });
  const drop = keepable => e => { if(!d || !e.isPrimary) return; const g = d; d = null; if(g.to===null) return;
    const px = g.p*area.clientWidth, keep = keepable && (g.p>.28 || (px>30 && px/(e.timeStamp-g.t)>.35)); resume();
    if(small.matches && !M.reduced) settle(g.to, g.dir, g.p, keep); else if(keep) go(cur+g.dir, g.dir); };
  area.addEventListener("pointerup", drop(true)); area.addEventListener("pointercancel", drop(false));
  return { go };
}

/* ---------------- Premium range band ---------------- */
function rangeBand(){
  return `<div class="range" data-stagger>${(D.RANGE||[]).map(r=>`<a href="${esc(r.link)}"><span class="ring">${icon(r.icon)}</span><b>${esc(r.name)}</b><small>${esc(r.sub)}</small></a>`).join("")}</div>
    <div class="deals-ribbon" data-reveal="scale"><span>365 Days Deals Available <small>Everything on discount</small></span></div>`;
}
/* ---------------- Customer card ---------------- */
function memberCard(){
  const m = S.member; if(!m) return "";
  return `<div class="member"><div class="card3d" data-reveal="left"><div class="face a-glint">${pic("customer-card.jpg","Eniyan Tex Mart customer card — front","(max-width:820px) 92vw, 520px")}</div><div class="face back">${pic("customer-card-back.jpg","Eniyan Tex Mart customer card — member benefits","(max-width:820px) 92vw, 520px")}</div></div>
    <div data-reveal="right"><div class="eyebrow">Member benefits</div><h2 data-words>Your <em>${esc(m.title.replace(/^Eniyan /,""))}</em></h2><p>${esc(m.text)}</p>
      <div class="benefits" data-stagger>${m.benefits.map(([ic,l])=>`<div><span class="ic-c">${icon(ic)}</span>${esc(l)}</div>`).join("")}</div>
      <div class="row">${button({label:"Ask about the card", variant:"primary", iconLeft:"wa", wa:`Hi ${S.name}, I would like to get the Eniyan Customer Card.`})}${button({label:"Visit the showroom", href:"contact.html", variant:"outline", ic:"arrow"})}</div>
      <ul class="terms" style="margin-top:22px"><b>Terms &amp; conditions</b>${m.terms.map(t=>`<li>${esc(t)}</li>`).join("")}</ul></div></div>`;
}
/* ---------------- Reels (Instagram / Facebook / MP4) ---------------- */
function reelEmbed(v){
  const u = v.url||"";
  const ig = u.match(/instagram\.com\/(?:reel|reels|p|tv)\/([A-Za-z0-9_-]+)/);
  if(ig) return `<iframe src="https://www.instagram.com/reel/${ig[1]}/embed" allow="autoplay; encrypted-media; picture-in-picture" allowfullscreen loading="lazy" title="${esc(v.title)}"></iframe>`;
  if(/facebook\.com|fb\.watch/.test(u)) return `<iframe src="https://www.facebook.com/plugins/video.php?href=${encodeURIComponent(u)}&show_text=false&autoplay=true" allow="autoplay; encrypted-media; picture-in-picture; web-share" allowfullscreen loading="lazy" title="${esc(v.title)}"></iframe>`;
  if(v.src) return `<video src="${esc(v.src)}" ${v.poster?`poster="${esc(imgSrc(v.poster))}"`:""} controls autoplay playsinline></video>`;
  return "";
}
function reels(){
  const list = D.VIDEOS||[];
  return `<div class="reels" data-stagger>${list.map((v,i)=>{ const plat = v.src ? "video" : /facebook|fb\.watch/.test(v.url||"") || v.platform==="facebook" ? "facebook" : "instagram";
      const live = !!(v.src || v.url);
      const pl = plat==="facebook" ? `${icon("fb")}Facebook` : plat==="video" ? `${icon("eye")}Video` : `${icon("ig")}Instagram`;
      const inner = `<span class="shot">${v.src && !v.poster ? `<video src="${esc(v.src)}" muted playsinline preload="metadata"></video>` : `<img src="${esc(imgSrc(v.poster||"storefront.jpg"))}" alt="" loading="lazy">`}<span class="plat">${pl}</span><span class="play">${PLAY}</span></span><span class="cap"><b>${esc(v.title||"Watch now")}</b><small>${live?"Tap to play":"Watch on "+(plat==="facebook"?"Facebook":"Instagram")}</small></span>`;
      return live ? `<button type="button" class="reel" data-reel="${i}" aria-label="Play: ${esc(v.title)}">${inner}</button>`
        : `<a class="reel" href="${esc(plat==="facebook"?S.facebook:S.instagram)}" target="_blank" rel="noopener" >${inner}<span class="sr-only"> opens ${plat==="facebook"?"Facebook":"Instagram"}</span></a>`; }).join("")}</div>
    <div class="follow" data-reveal="up">${S.instagram?`<a class="btn btn-ig" href="${esc(S.instagram)}" target="_blank" rel="noopener">${icon("ig")}<span>Follow ${esc(S.instagramHandle||"on Instagram")}</span></a>`:""}${S.facebook?`<a class="btn btn-fb" href="${esc(S.facebook)}" target="_blank" rel="noopener">${icon("fb")}<span>Like us on Facebook</span></a>`:""}</div>`;
}
function playReel(i){ const v = (D.VIDEOS||[])[i]; if(!v) return; const html = reelEmbed(v); if(!html) return;
  Modal().open(`<div class="reel-frame">${html}</div>`, {variant:"reel-modal", label:v.title||"Video"}); }

/* ---------------- Overlay, Drawer, Modal (shared focus handling) ---------------- */
const FOCUSABLE = 'a[href],button:not([disabled]),input:not([type=hidden]):not(.hp),select,textarea,[tabindex]:not([tabindex="-1"])';
let overlay, openLayers = [];
function lockScroll(){ document.body.classList.toggle("lock", openLayers.length>0); }
function trap(el, e){ const f = $$(FOCUSABLE, el).filter(x=>x.offsetParent!==null); if(!f.length) return; const a=f[0], z=f[f.length-1];
  if(e.shiftKey && document.activeElement===a){ e.preventDefault(); z.focus(); } else if(!e.shiftKey && document.activeElement===z){ e.preventDefault(); a.focus(); } }
document.addEventListener("keydown", e => { const top = openLayers[openLayers.length-1]; if(!top) return; if(e.key==="Escape") top.close(); if(e.key==="Tab") trap(top.el, e); });

function Drawer({id, side="right", title="", body="", foot="", label=""}){
  const el = document.createElement("aside");
  el.className = "drawer"; el.id = id; el.dataset.side = side; el.setAttribute("role","dialog"); el.setAttribute("aria-modal","true"); el.setAttribute("aria-label", label||title.replace(/<[^>]+>/g,""));
  el.innerHTML = `<div class="drawer-head"><h3>${title}</h3><button type="button" class="drawer-close" aria-label="Close">${icon("close")}</button></div><div class="drawer-body">${body}</div>${foot?`<div class="drawer-foot">${foot}</div>`:""}`;
  document.body.appendChild(el);
  let last = null;
  const api = { el, body:$(".drawer-body",el), foot:$(".drawer-foot",el), isOpen:false,
    open(){ if(api.isOpen) return; openLayers.forEach(l=>l.kind==="drawer"&&l.close(true)); last = document.activeElement; api.isOpen = true; openLayers.push(api); el.classList.add("is-open"); overlay.classList.add("is-on"); lockScroll();
      setTimeout(()=>{ const f = $(".drawer-body "+FOCUSABLE, el) || $(".drawer-close", el); f && f.focus({preventScroll:true}); }, M.timing.base * .6); api.onOpen && api.onOpen(); },
    close(silent){ if(!api.isOpen) return; api.isOpen = false; openLayers = openLayers.filter(l=>l!==api); el.classList.remove("is-open"); if(!openLayers.some(l=>l.kind==="drawer")) overlay.classList.remove("is-on"); lockScroll(); if(!silent && last && last.focus) last.focus({preventScroll:true}); },
    toggle(){ api.isOpen ? api.close() : api.open(); }, kind:"drawer" };
  $(".drawer-close", el).onclick = () => api.close();
  return api;
}

let modalEl = null, modalApi = null;
function Modal(){
  if(modalApi) return modalApi;
  modalEl = document.createElement("div"); modalEl.className = "modal"; modalEl.setAttribute("role","dialog"); modalEl.setAttribute("aria-modal","true");
  modalEl.innerHTML = `<div class="modal-backdrop"></div><div class="modal-box"><button type="button" class="modal-close" aria-label="Close">${icon("close")}</button><div class="modal-content"></div></div>`;
  document.body.appendChild(modalEl);
  let last = null;
  modalApi = { el:modalEl, kind:"modal", isOpen:false,
    open(html, {size="", label="Dialog", variant=""}={}){ last = document.activeElement; $(".modal-content",modalEl).innerHTML = html; $(".modal-box",modalEl).className = "modal-box " + size; modalEl.className = "modal " + variant; modalEl.setAttribute("aria-label", label);
      void modalEl.offsetWidth; modalEl.classList.add("is-open"); if(!modalApi.isOpen) openLayers.push(modalApi); modalApi.isOpen = true; lockScroll(); UI.wire(modalEl); setTimeout(()=>$(".modal-close",modalEl).focus({preventScroll:true}), 30); },
    close(){ if(!modalApi.isOpen) return; modalApi.isOpen = false; openLayers = openLayers.filter(l=>l!==modalApi); modalEl.classList.remove("is-open"); lockScroll(); last && last.focus && last.focus({preventScroll:true}); setTimeout(()=>{ if(!modalApi.isOpen) $(".modal-content",modalEl).innerHTML=""; }, M.timing.base); } };
  $(".modal-close",modalEl).onclick = modalApi.close; $(".modal-backdrop",modalEl).onclick = modalApi.close;
  return modalApi;
}
function quickView(p){
  const c = catOf(p.cat), inBag = Bag.has(p.code);
  const rows = [["Code",p.code],["Category",c&&c.name],["Colour",p.colour],["Design",p.design],["Availability",stockLbl[p.stock]]].filter(r=>r[1]);
  Modal().open(`<div class="qv-grid"><div class="qv-img">${pic(p.img, p.name, "(max-width:640px) 100vw, 450px", "")}</div><div class="qv-info">
    <span class="eyebrow">${esc(c?c.name:"Textiles")}</span><h3>${esc(p.name)}</h3>
    <div class="pd-price" style="margin:0">${typeof p.price==="number"?`<b>${inr(p.price)}</b>`:`<b>Price on enquiry</b><small>We reply with today's price</small>`}</div>
    <table class="spec" style="margin:4px 0"><tbody>${rows.map(([k,v])=>`<tr><th>${k}</th><td>${esc(v)}</td></tr>`).join("")}</tbody></table>
    <div class="row">${button({label:bagLabel(p), variant:"dark", tag:"button", iconLeft:bagIcon(p), attrs:`data-bag="${esc(p.code)}"`})}${button({label:"WhatsApp", variant:"wa", iconLeft:"wa", wa:productMsg(p)})}</div>
    <a class="link" href="${pUrl(p)}">View full details ${icon("arrow")}</a></div></div>`, {label:"Quick view: "+p.name});
}
function lightbox(list, index){
  let i = index;
  const draw = () => { const g = list[i]; Modal().open(`<figure style="margin:0"><img src="${esc(g.src)}" alt="${esc(g.title)}"><figcaption>${esc(g.title)} · ${i+1} / ${list.length}</figcaption></figure>
      ${list.length>1?`<button type="button" class="lb-nav prev" data-lb-step="-1" aria-label="Previous photo">${icon("chevR")}</button><button type="button" class="lb-nav next" data-lb-step="1" aria-label="Next photo">${icon("chevR")}</button>`:""}`, {variant:"lightbox", label:"Photo viewer"}); };
  draw();
  const onClick = e => { const b = e.target.closest("[data-lb-step]"); if(b){ i = (i + +b.dataset.lbStep + list.length) % list.length; draw(); } };
  const onKey = e => { if(!modalApi.isOpen){ document.removeEventListener("keydown", onKey); modalEl.removeEventListener("click", onClick); return; } if(e.key==="ArrowRight"||e.key==="ArrowLeft"){ i = (i + (e.key==="ArrowRight"?1:-1) + list.length) % list.length; draw(); } };
  modalEl.addEventListener("click", onClick); document.addEventListener("keydown", onKey);
}

/* ---------------- Toasts ---------------- */
let toastWrap;
function toast(msg, {type="info", action="", onAction=null, duration=3200}={}){
  if(!toastWrap){ toastWrap = document.createElement("div"); toastWrap.className = "toasts"; toastWrap.setAttribute("aria-live","polite"); document.body.appendChild(toastWrap); }
  const t = document.createElement("div"); t.className = "toast " + type; t.setAttribute("role","status");
  t.innerHTML = `<span class="t-ic">${icon(type==="success"?"tick":type==="error"?"close":"sparkle")}</span><span>${esc(msg)}</span>${action?`<button type="button">${esc(action)}</button>`:""}`;
  toastWrap.appendChild(t); while(toastWrap.children.length > 3) toastWrap.firstChild.remove();
  requestAnimationFrame(()=>requestAnimationFrame(()=>t.classList.add("is-in")));
  const kill = () => { t.classList.add("is-out"); setTimeout(()=>t.remove(), M.timing.base); };
  if(action) $("button",t).onclick = () => { onAction && onAction(); kill(); };
  setTimeout(kill, duration);
}

/* ---------------- Header / navigation ---------------- */
const NAV0 = [["home","Home","index.html"],["shop","Shop","products.html"],["new","New Arrivals","new-arrivals.html"],["about","About","about.html"],["bulk","Bulk Orders","wholesale.html"],["gallery","Gallery","gallery.html"],["services","Services","services"],["contact","Contact","contact.html"]];
const STATIC = Array.isArray(window.ETM_STATIC); /* the design preview has no server pages */
/* eight primary destinations, editable in the admin (Content → Navigation) */
const NAV = Array.isArray(S.nav) && S.nav.length ? S.nav.filter(n=>n.show!==false).map(n=>[n.key,n.label,n.href]) : STATIC ? NAV0.map(n=>n[0]==="services"?["collections","Collections","collections.html"]:n) : NAV0;
const logo = (tag="a") => `<${tag} ${tag==="a"?'href="/"':""} class="logo" ><img class="mark-img" src="assets/brand/eniyan-mark-96.webp" alt="" width="44" height="44"><span><b>Eniyan <em>Tex Mart</em></b><small lang="ta">${esc(S.nameTamil)}</small></span>${tag==="a"?'<span class="sr-only"> home</span>':""}</${tag}>`;
function header(page){
  const ann = (S.announcements||[]).map((a,i)=>`<span>${icon(["pin","sparkle","chat"][i%3])}${esc(a)}</span>`).join("");
  const mega = DEPTS.map(d=>`<div class="mega-col"><b class="h5">${icon(d.icon)}<a href="products.html?dept=${d.slug}" style="padding:0;color:inherit">${esc(d.name)}</a></b>${CATS.filter(c=>c.dept===d.slug).map(c=>`<a href="products.html?cat=${c.slug}">${esc(c.name)}</a>`).join("")}</div>`).join("");
  const navLink = ([k,l,h]) => `<a href="${h==="index.html"?"/":esc(h)}" class="${k===page?"is-active":""}" ${k===page?'aria-current="page"':""}>${esc(l)}</a>`;
  return `<a class="skip" href="#main">Skip to content</a>
  <div class="topbar"><div class="wrap"><div class="l">${ann}</div><div class="r"><a href="contact.html">${icon("pin")}${esc(S.street||"48C TVS Street")}</a>${S.instagram?`<a href="${esc(S.instagram)}" target="_blank" rel="noopener" aria-label="Instagram">${icon("ig")}</a>`:""}${S.facebook?`<a href="${esc(S.facebook)}" target="_blank" rel="noopener" aria-label="Facebook">${icon("fb")}</a>`:""}</div></div></div>
  <header class="site-head" id="siteHead"><div class="wrap head-row">${logo()}
    <nav class="nav" aria-label="Main">${navLink(NAV[0])}
      <div class="dd" id="shopDd"><button type="button" class="dd-btn" aria-expanded="false" aria-controls="megaMenu">Categories ${icon("chev")}</button>
        <div class="mega" id="megaMenu">${mega}<div class="mega-foot"><span><b>Can't find it?</b> Most of our range is in the ${esc(S.city)} showroom.</span>${button({label:"Ask on WhatsApp", variant:"wa", size:"sm", iconLeft:"wa", wa:GREETING})}</div></div></div>
      ${NAV.slice(1).map(navLink).join("")}</nav>
    <form class="head-search" role="search" data-search><select name="dept" aria-label="Department"><option value="">All</option>${DEPTS.map(d=>`<option value="${d.slug}">${esc(d.name)}</option>`).join("")}</select>
      <input type="search" name="q" placeholder="Search sarees, colours, codes…" aria-label="Search products"><button type="submit" aria-label="Search">${icon("search")}</button></form>
    <div class="head-acts">
      <button type="button" class="icon-btn only-m search-open" data-open="searchDrawer" aria-label="Search">${icon("search")}</button>
      <button type="button" class="icon-btn wish-head" data-open="wishDrawer" aria-label="Wishlist">${icon("heart")}<span class="count-badge" data-count-of="wish"></span></button>
      <button type="button" class="icon-btn" data-open="bagDrawer" aria-label="Bag and enquiry list">${icon("bag")}<span class="count-badge" data-count-of="bag"></span></button>
      <button type="button" class="icon-btn only-m" data-open="navDrawer" aria-label="Open menu">${icon("menu")}</button>
    </div>
    <a class="head-cta" href="${esc(waLink(GREETING))}" target="_blank" rel="noopener">${WA}<span>Talk to us</span></a>
  </div></header>`;
}
function mobileNav(page){
  return `<nav class="mnav" aria-label="Mobile">${NAV.slice(0,1).map(([k,l,h])=>`<a class="ml ${k===page?"is-active":""}" href="${h}">${l}${icon("chevR")}</a>`).join("")}
    <details><summary>Categories ${icon("chev")}</summary><div>${DEPTS.map(d=>`<a href="products.html?dept=${d.slug}"><b>${esc(d.name)}</b></a>${CATS.filter(c=>c.dept===d.slug).map(c=>`<a href="products.html?cat=${c.slug}">— ${esc(c.name)}</a>`).join("")}`).join("")}</div></details>
    ${NAV.slice(1).map(([k,l,h])=>`<a class="ml ${k===page?"is-active":""}" href="${h}">${l}${icon("chevR")}</a>`).join("")}
    <a class="ml" href="#" data-open="wishDrawer">My wishlist${icon("heart")}</a>
    <div class="mnav-contact"><b>Visit our showroom</b>${esc(S.address)}<br><a class="link" href="${tel()}" style="margin-top:6px">${icon("phone")}${esc(S.phone)}</a></div></nav>`;
}
function footer(){
  const social = [S.instagram&&`<a href="${esc(S.instagram)}" target="_blank" rel="noopener" aria-label="Instagram">${icon("ig")}</a>`, S.facebook&&`<a href="${esc(S.facebook)}" target="_blank" rel="noopener" aria-label="Facebook">${icon("fb")}</a>`,
    `<a href="${esc(waLink(GREETING))}" target="_blank" rel="noopener" aria-label="WhatsApp">${icon("chat")}</a>`, `<a href="${tel()}" aria-label="Call us">${icon("phone")}</a>`].filter(Boolean).join("");
  return `<footer class="site-foot"><div class="wrap">
    <div class="updates" data-reveal="up"><div><div class="eyebrow">Stay updated</div>${STATIC?`<h2 class="h3">Get new arrivals on WhatsApp</h2><p>Share your number and we'll send festive collections and new stock as it lands.</p></div>
      <form class="inline-form" data-updates><input type="tel" name="phone" inputmode="tel" placeholder="Your 10-digit mobile number" aria-label="Mobile number" autocomplete="tel"><button class="btn btn-primary btn-sm" type="submit">Subscribe</button></form></div>`:`<h2 class="h3">Get new arrivals by email</h2><p>We first send you a link to confirm. You can stop at any time.</p></div>
      <form class="inline-form" data-offers><input type="email" name="email" required placeholder="Your email address" aria-label="Email address" autocomplete="email"><button class="btn btn-primary btn-sm" type="submit">Subscribe</button></form></div>`}
    <div class="foot-grid">
      <div class="about">${logo()}<p>${esc(S.name)}, ${esc(S.city)} — textile, readymade, cosmetic and home appliances under one roof. 365 days deals. ${esc(S.tagline)}.</p><div class="socials">${social}</div>
        <div class="pay" aria-label="Payment options in store"><span>UPI</span><span>GPay</span><span>PhonePe</span><span>Cards</span><span>Cash</span></div></div>
      <div><h3 class="h4">Quick Links</h3><ul>${NAV.map(([k,l,h])=>`<li><a href="${esc(h)}">${esc(l)}</a></li>`).join("")}<li><a href="collections.html">Collections</a></li>${STATIC?"":'<li><a href="blog">Blog</a></li>'}</ul></div>
      <div><h3 class="h4">Our range</h3><ul>${DEPTS.map(d=>`<li><a href="products.html?dept=${d.slug}">${esc(d.name)}</a></li>`).join("")}<li><a href="new-arrivals.html">New arrivals</a></li></ul></div>
      <div><h3 class="h4">Sarees</h3><ul>${CATS.filter(c=>c.dept==="textile").map(c=>`<li><a href="products.html?cat=${c.slug}">${esc(c.name)}</a></li>`).join("")}</ul></div>
      <div><h3 class="h4">Customer Service</h3><ul class="foot-contact"><li>${icon("pin")}<span>${esc(S.address)}</span></li><li>${icon("phone")}<a href="${tel()}">${esc(S.phone)}</a></li>
        ${S.email?`<li>${icon("mail")}<a class="foot-email" href="mailto:${esc(S.email)}">${esc(S.email)}</a></li>`:""}${S.hours?`<li>${icon("clock")}<span>${esc(S.hours)}</span></li>`:""}
        <li>${button({label:"Chat on WhatsApp", variant:"wa", size:"sm", iconLeft:"wa", wa:GREETING})}</li></ul></div>
    </div></div>
    <div class="foot-strip"><div class="wrap">
      <a href="${esc(waLink(GREETING))}" target="_blank" rel="noopener">${icon("chat")}<span style="display:block"><small>WhatsApp orders</small>${esc(S.phone)}</span></a>
      ${S.email?`<a href="mailto:${esc(S.email)}">${icon("mail")}<span style="display:block"><small>Email us</small><span class="foot-email">${esc(S.email)}</span></span></a>`:""}
      <a href="contact.html">${icon("pin")}<span style="display:block"><small>Visit the showroom</small>${esc(S.street||"48C TVS Street")}, ${esc(S.city)}</span></a></div></div>
    <div class="copyright"><div class="wrap"><span>© ${new Date().getFullYear()} ${esc(S.name)}, ${esc(S.city)}. All rights reserved.</span><nav aria-label="Legal"><a href="privacy.html">Privacy</a>${STATIC?"":`<a href="policies/shipping">Shipping</a><a href="policies/returns">Returns</a><a href="policies/terms">Terms</a><a href="faq">Questions</a><a href="account">My account</a>`}</nav></div></div></footer>`;
}
function floatingActions(){
  return `<div class="fab-stack"><button type="button" class="fab fab-top" data-top aria-label="Back to top">${icon("up")}<span class="fab-tip">Back to top</span></button>
    <a class="fab fab-wa" href="${esc(waLink(GREETING))}" target="_blank" rel="noopener" aria-label="Chat on WhatsApp">${WA}<span class="fab-tip">Chat with us</span></a></div>`;
}

/* ---------------- Bag + wishlist drawers ---------------- */
let drawers = {};
function renderBag(){
  const d = drawers.bag; if(!d) return; const items = Bag.all();
  $("h3 small", d.el).textContent = items.length ? `${Bag.count()} item${Bag.count()===1?"":"s"}` : "";
  d.body.innerHTML = items.length ? items.map(x=>{ const p = byCode(x.code); return `<div class="line-item"><img src="${esc(imgSrc(p.img))}" alt=""><div><b><a href="${pUrl(p)}">${esc(p.name)}</a></b><small>${esc(p.code)} · ${typeof p.price==="number"?inr(p.price):"Price on enquiry"}</small></div>
      <div class="acts"><div class="qty"><button type="button" data-qty="-1" data-c="${esc(p.code)}" aria-label="Fewer">−</button><span>${x.qty||1}</span><button type="button" data-qty="1" data-c="${esc(p.code)}" aria-label="More">+</button></div><button type="button" class="remove" data-rm-bag="${esc(p.code)}">Remove</button></div></div>`; }).join("")
    : `<div class="drawer-empty">${icon("bag")}<b>Your enquiry list is empty</b>Add pieces you like, then send the whole list to us on WhatsApp in one go.</div>`;
  const shop = $("[data-shop-bag]", d.el); if(shop){ const n = shopN(); shop.hidden = !n; $("b",shop).textContent = `${n} item${n===1?"":"s"} to pay for online`; }
  d.foot.hidden = !items.length;
  const co = $("[data-checkout-bag]", d.foot); if(co) co.hidden = !(S.shopping && items.some(x=>{ const p = byCode(x.code); return p && p.buyable; }));
}
function bagMessage(){
  const lines = Bag.all().map((x,i)=>{ const p = byCode(x.code); return `${i+1}. ${p.name} (${p.code}) × ${x.qty||1}\n   ${absUrl(pUrl(p))}`; });
  return `Hi ${S.name}, I'd like to enquire about these items:\n\n${lines.join("\n")}\n\nPlease share price and availability.`;
}
function renderWish(){
  const d = drawers.wish; if(!d) return; const items = Wish.all();
  $("h3 small", d.el).textContent = items.length ? `${items.length} saved` : "";
  d.body.innerHTML = items.length ? items.map(x=>{ const p = byCode(x.code); return `<div class="line-item"><img src="${esc(imgSrc(p.img))}" alt=""><div><b><a href="${pUrl(p)}">${esc(p.name)}</a></b><small>${esc(p.code)}</small></div>
      <div class="acts">${button({label:bagLabel(p), variant:"dark", size:"sm", tag:"button", attrs:`data-bag="${esc(p.code)}"`})}<button type="button" class="remove" data-wish="${esc(p.code)}">Remove</button></div></div>`; }).join("")
    : `<div class="drawer-empty">${icon("heart")}<b>No saved pieces yet</b>Tap the heart on any product to keep it here.</div>`;
}

/* ---------------- Enquiry forms ---------------- */
function bindEnquiry(form, kind){
  if(!form) return; const msg = $(".form-msg", form), btn = $("button[type=submit]", form);
  const sel = $("select[name=category]", form);
  if(sel && sel.options.length<2) sel.innerHTML = `<option value="">Select a category</option>` + DEPTS.map(d=>`<optgroup label="${esc(d.name)}">${CATS.filter(c=>c.dept===d.slug).map(c=>`<option>${esc(c.name)}</option>`).join("")}</optgroup>`).join("");
  $$(".field", form).forEach(f => f.addEventListener("input", () => f.classList.remove("is-bad")));
  form.addEventListener("submit", async e => {
    e.preventDefault(); const f = Object.fromEntries(new FormData(form).entries()); if(f.website) return;
    const phone = (f.phone||"").replace(/\D/g,"").slice(-10); const bad = [];
    if(!(f.name||"").trim()) bad.push(["name","Please enter your name."]);
    if(!/^[6-9]\d{9}$/.test(phone)) bad.push(["phone","Please enter a valid 10-digit mobile number."]);
    if(f.email && !/^\S+@\S+\.\S+$/.test(f.email)) bad.push(["email","Please enter a valid email address."]);
    if(!(f.message||"").trim() && !f.category) bad.push(["message","Add a message or choose a category."]);
    $$(".field",form).forEach(x=>x.classList.remove("is-bad"));
    if(bad.length){ bad.forEach(([n])=>{ const x = form.elements[n]; x && x.classList.add("is-bad"); }); msg.className = "form-msg err"; msg.textContent = bad[0][1]; form.elements[bad[0][0]] && form.elements[bad[0][0]].focus(); return; }
    const rec = {service:form.dataset.service||"", type:kind, name:f.name.trim(), phone, email:f.email||"", business:f.business||"", category:f.category||"", quantity:f.quantity||"", date:f.date||"", message:(f.message||"").trim(), page:location.href, at:new Date().toISOString()};
    btn.classList.add("is-loading"); let saved = false, ref = "";
    if(S.enquiryEndpoint){ try{ const r = await fetch(S.enquiryEndpoint,{method:"POST",credentials:"same-origin",headers:{"Content-Type":"application/json","Accept":"application/json","X-CSRF-Token":await (window.ETMcsrf ? window.ETMcsrf() : "")},body:JSON.stringify({...rec, website:f.website||""})}); saved = r.ok; if(saved) ref = (await r.json()).reference||""; }catch(x){} }
    const text = `Hi ${S.name}, ${kind==="bulk"?"bulk / wedding order":"customer"} enquiry:\n\nName: ${rec.name}\nMobile: ${rec.phone}${rec.email?"\nEmail: "+rec.email:""}${rec.business?"\nFamily / business: "+rec.business:""}${rec.category?"\nCategory: "+rec.category:""}${rec.quantity?"\nQuantity: "+rec.quantity:""}${rec.date?"\nNeeded by: "+rec.date:""}\n\n${rec.message}`;
    window.open(waLink(text), "_blank", "noopener");
    btn.classList.remove("is-loading"); msg.className = "form-msg ok"; msg.textContent = saved ? `Enquiry received${ref?` (reference ${ref})`:""}. We will reply soon. You can also press Send in the WhatsApp window that opened.` : "We could not save your enquiry here. WhatsApp opened with your details: press Send there to reach us.";
    toast("Opening WhatsApp with your enquiry", {type:"success"}); form.reset();
  });
}

/* ---------------- Global wiring (delegated, so dynamic content just works) ---------------- */
const shopN = (n) => { try{ if(n!==undefined) localStorage.setItem("etm_shop_n", n); return +localStorage.getItem("etm_shop_n")||0; }catch(e){ return 0; } };
function refreshCounts(){
  $$("[data-count-of]").forEach(b=>{ const n = b.dataset.countOf==="bag" ? Bag.count() + shopN() : Wish.all().length; const prev = b.textContent; b.textContent = n||""; b.dataset.n = n; if(prev!==String(n||"") && n) M.replay(b,"a-pop"); });
  $$("[data-bag]").forEach(b=>{ const p = byCode(b.dataset.bag); if(!p) return; const html = icon(bagIcon(p)); if(b.classList.contains("bag-btn")){ const on = !canBuy(p) && Bag.has(p.code); if(b.classList.contains("is-added")!==on || !b.firstChild){ b.classList.toggle("is-added",on); b.innerHTML = html; } } else if(b.classList.contains("btn")){ const s=$("span",b), t=bagLabel(p); if(s && s.textContent!==t){ s.textContent = t; const ic=$("svg",b); if(ic) ic.outerHTML = html; } } });
  $$("[data-wish]").forEach(b=>{ if(b.classList.contains("wish-btn")) b.setAttribute("aria-pressed", Wish.has(b.dataset.wish)); });
  renderBag(); renderWish();
}
function wire(scope){ M.observe(scope||document); }

function init(page){
  /* mount layout components */
  const h = $("#site-header"), f = $("#site-footer");
  if(h) h.innerHTML = header(page);
  if(f) f.innerHTML = footer() + floatingActions();
  overlay = document.createElement("div"); overlay.className = "overlay"; document.body.appendChild(overlay);
  overlay.onclick = () => openLayers.filter(l=>l.kind==="drawer").forEach(l=>l.close());

  drawers.nav = Drawer({id:"navDrawer", side:"left", title:logo("span"), label:"Menu", body:mobileNav(page), foot:button({label:"Chat on WhatsApp", variant:"wa", iconLeft:"wa", wa:GREETING})});
  drawers.bag = Drawer({id:"bagDrawer", side:"right", title:`Enquiry list <small></small>`, label:"Bag and enquiry list",
    foot:`<button type="button" class="btn btn-primary btn-block" data-checkout-bag hidden><span>Checkout items available online</span></button><button type="button" class="btn btn-wa btn-block" data-send-bag>${WA}<span>Send list on WhatsApp</span></button><button type="button" class="btn btn-outline btn-sm btn-block" data-clear-bag>Clear list</button>`});
  { const b = document.createElement("a"); b.className = "shop-bag-link"; b.href = "cart"; b.hidden = true; b.dataset.shopBag = ""; b.innerHTML = `${icon("bag")}<span><b></b><small>Go to your shopping bag</small></span>${icon("chevR")}`; drawers.bag.el.insertBefore(b, drawers.bag.body); }
  if(document.cookie.includes("etm_n=")) shopN(+(document.cookie.match(/etm_n=(\d+)/)||[])[1]||0); else if(shopN()) shopN(0);
  drawers.wish = Drawer({id:"wishDrawer", side:"right", title:`Wishlist <small></small>`, label:"Wishlist"});
  drawers.search = Drawer({id:"searchDrawer", side:"top", title:"Search", body:`<form class="head-search" style="display:flex;max-width:none;margin:0" role="search" data-search><input type="search" name="q" placeholder="Search sarees, colours, codes…" aria-label="Search products"><button type="submit" aria-label="Search">${icon("search")}</button></form>
    <div class="chips" style="margin-top:14px">${CATS.filter(c=>catCount(c.slug)).map(c=>`<a class="chip" href="products.html?cat=${c.slug}">${esc(c.name)}</a>`).join("")}</div>`});
  drawers.search.onOpen = () => setTimeout(()=>{ const i = $("input", drawers.search.el); i && i.focus(); }, M.timing.base*.6);

  /* header behaviour */
  const head = $("#siteHead"), top = $("[data-top]");
  M.onScroll(y => { head && head.classList.toggle("is-scrolled", y > 8); top && top.classList.toggle("is-on", y > 700); });
  const dd = $("#shopDd");
  if(dd){ const btn = $(".dd-btn", dd); let tmo;
    const set = on => { dd.classList.toggle("is-open", on); btn.setAttribute("aria-expanded", on); };
    btn.onclick = e => { e.stopPropagation(); set(!dd.classList.contains("is-open")); };
    if(matchMedia("(hover:hover)").matches){ dd.addEventListener("mouseenter", ()=>{ clearTimeout(tmo); set(true); }); dd.addEventListener("mouseleave", ()=>{ tmo = setTimeout(()=>set(false), M.timing.fast); }); }
    document.addEventListener("click", e => { if(!e.target.closest("#shopDd")) set(false); });
    document.addEventListener("keydown", e => { if(e.key==="Escape") set(false); });
  }

  /* delegated actions */
  document.addEventListener("click", e => {
    const t = e.target;
    const o = t.closest("[data-open]"); if(o){ const d = {navDrawer:drawers.nav,bagDrawer:drawers.bag,wishDrawer:drawers.wish,searchDrawer:drawers.search}[o.dataset.open]; if(d){ e.preventDefault(); d.open(); } return; }
    const b = t.closest("[data-bag]"); if(b){ e.preventDefault(); const c = b.dataset.bag, p = byCode(c); if(!p) return;
      if(canBuy(p)){
        if(p.options>1){ location.href = pUrl(p); return; }
        b.disabled = true;
        window.ETMbuy(p.variant,1).then(j=>{ if(j.count!==undefined) shopN(j.count); refreshCounts(); toast(j.ok ? `Added “${p.name}” to your bag` : (j.message||"Could not add this item"), {type:j.ok?"success":"error", action:"View bag", onAction:()=>location.href="cart"}); }).catch(()=>toast("Could not reach the shop. Please try again.",{type:"error"})).finally(()=>b.disabled=false);
        return; }
      if(Bag.has(c)){ drawers.bag.open(); return; }
      Bag.add(c); toast(`Added “${p.name}” to your enquiry list`, {type:"success", action:"View list", onAction:()=>drawers.bag.open()}); return; }
    const w = t.closest("[data-wish]"); if(w){ e.preventDefault(); const c = w.dataset.wish, p = byCode(c); if(!p) return; const on = Wish.toggle(c);
      toast(on ? `Saved “${p.name}” to your wishlist` : `Removed from wishlist`, {type:on?"success":"info", action:on?"View":"Undo", onAction:()=> on ? drawers.wish.open() : Wish.add(c)}); return; }
    const rl = t.closest("[data-reel]"); if(rl){ e.preventDefault(); playReel(+rl.dataset.reel); return; }
    const q = t.closest("[data-qv]"); if(q){ e.preventDefault(); const p = byCode(q.dataset.qv); p && quickView(p); return; }
    const qty = t.closest("[data-qty]"); if(qty){ const c = qty.dataset.c; const it = Bag.all().find(x=>x.code===c); if(it) Bag.set(c,(it.qty||1)+(+qty.dataset.qty)); return; }
    const rm = t.closest("[data-rm-bag]"); if(rm){ const c = rm.dataset.rmBag; Bag.remove(c); toast("Removed from list", {action:"Undo", onAction:()=>Bag.add(c)}); return; }
    if(t.closest("[data-checkout-bag]")){ window.ETMcheckout && window.ETMcheckout(Bag.all().map(x=>({p:byCode(x.code), qty:x.qty||1})).filter(x=>x.p&&x.p.buyable).map(x=>({variant:x.p.variant, qty:x.qty}))); return; }
    if(t.closest("[data-send-bag]")){ window.open(waLink(bagMessage()), "_blank", "noopener"); toast("WhatsApp opened with your list — press Send there", {type:"success"}); return; }
    if(t.closest("[data-clear-bag]")){ const keep = Bag.all(); Bag.clear(); toast("List cleared", {action:"Undo", onAction:()=>keep.forEach(x=>Bag.add(x.code,x.qty))}); return; }
    if(t.closest("[data-top]")){ scrollTo({top:0, behavior:M.reduced?"auto":"smooth"}); return; }
  });
  document.addEventListener("submit", e => {
    const s = e.target.closest("[data-search]"); if(s){ e.preventDefault(); const u = new URLSearchParams(); const q = (s.q.value||"").trim(); if(q) u.set("q",q); if(s.dept && s.dept.value) u.set("dept",s.dept.value); location.href = "products.html" + (u.toString()?"?"+u:""); return; }
    const up = e.target.closest("[data-updates]"); if(up){ e.preventDefault(); const ph = (up.phone.value||"").replace(/\D/g,"").slice(-10);
      if(!/^[6-9]\d{9}$/.test(ph)){ toast("Please enter a valid 10-digit mobile number", {type:"error"}); up.phone.focus(); return; }
      window.open(waLink(`Hi ${S.name}, please add me (${ph}) to your new arrivals and festive collection updates.`), "_blank", "noopener"); toast("WhatsApp opened — press Send to subscribe", {type:"success"}); up.reset(); }
  });
  Bag.on(refreshCounts); Wish.on(refreshCounts); refreshCounts();
  $$("[data-countdown]").forEach(Countdown);
}

window.UI = { rangeBand, memberCard, reels, playReel, fitRows, swipeRow, icon, WA, esc, button, sectionHead, emptyState, emptyCatalogue, productCard, productGrid, catTile, deptTile, promoTile, promoBanner,
  Countdown, HeroSlider, Drawer, Modal, quickView, lightbox, toast, header, footer, floatingActions, bindEnquiry, refreshCounts, wire, init, Bag, Wish, Catalog, waLink, GREETING };
})();

/* =====================================================================
   Page controllers. Each page only arranges UI components;
   no styling or animation logic lives here.
   ===================================================================== */
(function(){
"use strict";
const D = window.ETM, S = D.SETTINGS, M = window.Motion, C = UI.Catalog;
const $ = (s,r=document)=>r.querySelector(s), $$ = (s,r=document)=>[...r.querySelectorAll(s)];
const {esc, icon} = {esc:UI.esc, icon:UI.icon};
const page = document.body.dataset.page || "home";
const qs = () => new URLSearchParams(location.search);
const PD_SIZES = "(max-width:860px) 100vw, 560px";

UI.init(page);

/* Fill simple text slots: <span data-fill="phone"></span> */
$$("[data-fill]").forEach(el=>{ const v = S[el.dataset.fill]; if(v) el.textContent = v; else if(el.dataset.hideEmpty!=null) el.closest(el.dataset.hideEmpty||"*").hidden = true; });
$$("[data-wa]").forEach(a=>{ a.href = UI.waLink(a.dataset.wa || UI.GREETING); a.target = "_blank"; a.rel = "noopener"; });
$$("[data-tel]").forEach(a=>{ a.href = "tel:" + String(S.phone).replace(/[^+\d]/g,""); a.textContent = a.textContent || S.phone; });

/* Swap grid content with a coordinated fade (uses motion tokens only) */
function swap(el, html){
  if(M.reduced){ el.innerHTML = html; M.observe(el); return; }
  el.style.transition = `opacity ${M.timing.fast}ms`; el.style.opacity = "0";
  setTimeout(()=>{ el.innerHTML = html; el.style.opacity = "1"; M.observe(el); UI.refreshCounts(); }, M.timing.fast);
}

/* ============================ HOME ============================ */
const pages = {};
/* The home page is built in small steps: the first screen at once, the rest one section at a time, so phones stay responsive. */
pages.home = () => [() => {
  UI.HeroSlider($("#heroSlider"), S.heroSlides || []);
  M.onScroll(y => document.body.classList.toggle("past-hero", y > 320));
  $("#heroSide").innerHTML =
    UI.promoTile({eyebrow:"Customer card", title:"365 Days <em>Deals</em>", text:"Everything on discount — plus member benefits.", link:"#member", linkLabel:"Member benefits", img:"saree-25.jpg", variant:""}) +
    UI.promoTile({eyebrow:"Visit us", title:"48C TVS Street, <em>Rasipuram</em>", text:"Textile · Readymade · Cosmetic · Home Appliances", link:"contact.html", linkLabel:"Get directions", img:"storefront-day.jpg", variant:""});
}, () => {
  $("#range").innerHTML = UI.rangeBand();
  /* categories bento: departments + photo categories */
  const D0 = C.DEPTS.find(d=>d.slug==="textile");
  const tiles = [{...D0, kind:"dept", name:"Silk & Sarees", sub:"Wedding silks, soft silks, fancy and traditional sarees — hand-picked for every occasion."}]
    .concat(C.CATS.filter(c=>["silk-sarees","soft-silk-sarees","wedding-silks"].includes(c.slug)))
    .concat(C.DEPTS.filter(d=>d.slug!=="textile").map(d=>({...d, img:"", kind:"dept"})));
  $("#cats").innerHTML = tiles.map(UI.catTile).join("");

}, () => {
  $("#member").innerHTML = UI.memberCard();
  const one = C.CATS.map(c=>`<a href="products.html?cat=${c.slug}">${esc(c.name)}</a>`).join("") + C.DEPTS.map(d=>`<a href="products.html?dept=${d.slug}">${esc(d.name)}</a>`).join("");
  $("#marquee").innerHTML = one + one;

  $("#stats").innerHTML = [[365,"","Days of deals, every year"],[C.PRODUCTS.length,"+","Designs in the online catalogue"],[C.DEPTS.length,"","Ranges under one roof"],[C.CATS.length,"","Collections to browse"]]
    .map(([n,s,l])=>`<div class="stat"><b data-count="${n}" data-suffix="${s}">${n}${s}</b><small>${esc(l)}</small></div>`).join("");
  M.countOnView($("#stats"));

}, () => {
  /* popular with tabs */
  const tabs = [["all","Popular"],["silk-sarees","Silk"],["soft-silk-sarees","Soft silk"],["wedding-silks","Wedding"],["fancy-sarees","Fancy"],["traditional-sarees","Traditional"]];
  const popTabs = $("#popTabs"), popGrid = $("#popGrid");
  popTabs.innerHTML = tabs.map(([k,l],i)=>`<button type="button" class="chip${i?"":" on"}" data-tab="${k}" aria-pressed="${!i}">${l}</button>`).join("");
  const popList = k => (k==="all" ? C.PRODUCTS.filter(p=>p.featured).concat(C.PRODUCTS.filter(p=>!p.featured&&!p.isNew)) : C.PRODUCTS.filter(p=>p.cat===k)).slice(0,10);
  const more = k => `<a class="more-card" href="products.html${k==="all"?"":"?cat="+k}">${icon("arrow")}View all</a>`;
  popGrid.innerHTML = UI.productGrid(popList("all"), "this collection") + more("all");
  popTabs.onclick = e => { const b = e.target.closest("[data-tab]"); if(!b || b.classList.contains("on")) return;
    $$(".chip",popTabs).forEach(x=>{ x.classList.toggle("on",x===b); x.setAttribute("aria-pressed",x===b); });
    swap(popGrid, UI.productGrid(popList(b.dataset.tab), "this collection") + more(b.dataset.tab)); };

}, () => {
  $("#occasions").innerHTML = D.OCCASIONS.map(o=>{ const n = C.PRODUCTS.filter(p=>p.occ.includes(o.slug)).length;
    return `<a class="occ" href="products.html?occ=${o.slug}"><span class="lbl">${n} designs</span><b>${esc(o.name)}</b><small>${esc(o.sub)}</small><span class="link">Shop now ${icon("arrow")}</span>${C.pic(o.img, "", "(max-width:640px) 50vw, 300px")}</a>`; }).join("");

  if(S.festival) $("#festival").innerHTML = UI.promoBanner(S.festival); else $("#festivalSec").hidden = true;
  $$("#festival [data-countdown]").forEach(UI.Countdown);

}, () => {
  const fresh = C.PRODUCTS.filter(p=>p.isNew).slice(0,5);
  if(fresh.length) $("#newGrid").innerHTML = fresh.map(UI.productCard).join(""); else $("#newSec").hidden = true;

}, () => {
  $("#reels").innerHTML = UI.reels();
  const g = D.GALLERY.slice(0,9);
  $("#galTiles").innerHTML = g.map((x,i)=>`<figure data-i="${i}">${C.pic(x.img, x.title, "(max-width:640px) 50vw, 400px")}<figcaption>${esc(x.title)}</figcaption></figure>`).join("");
  $("#galTiles").onclick = e => { const f = e.target.closest("figure"); if(f) UI.lightbox(g.map(x=>({src:C.imgSrc(x.img), title:x.title})), +f.dataset.i); };
}, () => {
  ["#popGrid","#newGrid"].forEach(sel=>{ UI.fitRows($(sel)); UI.swipeRow($(sel), true); });
  [$("#cats"), $("#occasions"), $("#reels .reels"), $("#galTiles")].forEach(el=>UI.swipeRow(el));
}];

/* ============================ CATALOGUE (shop + new arrivals) ============================ */
function catalogue(base, emptyWhat){
  const pool = C.PRODUCTS.filter(base);
  let F;
  const read = () => { const u = qs(); F = {q:u.get("q")||"", dept:u.get("dept")||"", cats:new Set((u.get("cat")||"").split(",").filter(Boolean)), occ:u.get("occ")||"", avail:u.get("avail")||"", sort:u.get("sort")||"featured", page:+u.get("page")||1}; };
  const write = () => { const u = new URLSearchParams(); if(F.q)u.set("q",F.q); if(F.dept)u.set("dept",F.dept); if(F.cats.size)u.set("cat",[...F.cats].join(",")); if(F.occ)u.set("occ",F.occ); if(F.avail)u.set("avail",F.avail); if(F.sort!=="featured")u.set("sort",F.sort); if(F.page>1)u.set("page",F.page); history.replaceState(null,"",location.pathname+(u.toString()?"?"+u:"")); };
  const n = fn => pool.filter(fn).length;
  const hasPrice = pool.some(p=>typeof p.price==="number");
  const filtersHTML = () => `<form class="fform">
    <div class="fgroup"><h4>Department</h4><label class="opt"><input type="radio" name="dept" value="">All departments <small>${pool.length}</small></label>${C.DEPTS.map(d=>`<label class="opt"><input type="radio" name="dept" value="${d.slug}">${esc(d.name)} <small>${n(p=>{const c=C.catOf(p.cat);return c&&c.dept===d.slug;})}</small></label>`).join("")}</div>
    <div class="fgroup"><h4>Category</h4>${C.CATS.map(c=>`<label class="opt" data-dept="${c.dept}"><input type="checkbox" name="cat" value="${c.slug}">${esc(c.name)} <small>${n(p=>p.cat===c.slug)}</small></label>`).join("")}</div>
    <div class="fgroup"><h4>Occasion</h4><label class="opt"><input type="radio" name="occ" value="">Any occasion</label>${D.OCCASIONS.map(o=>`<label class="opt"><input type="radio" name="occ" value="${o.slug}">${esc(o.name)} <small>${n(p=>p.occ.includes(o.slug))}</small></label>`).join("")}</div>
    <div class="fgroup"><h4>Availability</h4>${[["","All"],["in","In stock"],["ask","Check availability"],["out","Out of stock"]].map(([v,l])=>`<label class="opt"><input type="radio" name="avail" value="${v}">${l}</label>`).join("")}</div>
    <button class="btn btn-outline btn-sm btn-block" type="button" data-clear>Clear all filters</button></form>`;
  const side = $("#filters"); side.innerHTML = `<div class="panel">${filtersHTML()}</div>`;
  const fd = UI.Drawer({id:"filterDrawer", side:"bottom", title:"Filters", body:filtersHTML(), foot:`<button type="button" class="btn btn-primary btn-block" data-apply>Show results</button>`});
  $("#filterBtn").onclick = () => fd.open();
  $("[data-apply]", fd.el).onclick = () => fd.close();
  const forms = [$(".fform", side), $(".fform", fd.el)];
  forms.forEach(fm => {
    fm.addEventListener("change", e => { const t = e.target;
      if(t.name==="cat"){ t.checked ? F.cats.add(t.value) : F.cats.delete(t.value); }
      else if(t.name==="dept"){ F.dept = t.value; F.cats.clear(); }
      else if(t.name) F[t.name] = t.value;
      F.page = 1; render(); });
    $("[data-clear]", fm).onclick = () => { F = {q:"",dept:"",cats:new Set(),occ:"",avail:"",sort:"featured",page:1}; $("#shopQ").value=""; render(); };
  });
  const sortSel = $("#sort"); if(!hasPrice) $$("option[data-price]", sortSel).forEach(o=>o.remove());
  sortSel.onchange = e => { F.sort = e.target.value; F.page = 1; render(); };
  $("#shopSearch").onsubmit = e => { e.preventDefault(); F.q = $("#shopQ").value.trim(); F.page = 1; render(); };
  $("#activeF").onclick = e => { const b = e.target.closest("[data-rm]"); if(!b) return; const [k,v] = b.dataset.rm.split(":");
    if(k==="cat") F.cats.delete(v); else F[k] = ""; if(k==="q") $("#shopQ").value = ""; F.page = 1; render(); };
  $("#pager").onclick = e => { const b = e.target.closest("[data-pg]"); if(b && !b.disabled){ F.page = +b.dataset.pg; render(true); $("#results").scrollIntoView({behavior:M.reduced?"auto":"smooth", block:"start"}); } };

  let first = true;
  function render(){
    write();
    forms.forEach(fm => {
      $$("input[name=dept]",fm).forEach(i=>i.checked = i.value===F.dept);
      $$("input[name=cat]",fm).forEach(i=>{ i.checked = F.cats.has(i.value); i.closest(".opt").hidden = !!F.dept && i.closest(".opt").dataset.dept!==F.dept; });
      $$("input[name=occ]",fm).forEach(i=>i.checked = i.value===F.occ);
      $$("input[name=avail]",fm).forEach(i=>i.checked = i.value===F.avail);
    });
    sortSel.value = F.sort; $("#shopQ").value = F.q;
    const q = F.q.toLowerCase();
    let list = pool.filter(p=>{ const c = C.catOf(p.cat);
      return (!F.dept || (c&&c.dept===F.dept)) && (!F.cats.size || F.cats.has(p.cat)) && (!F.occ || p.occ.includes(F.occ)) && (!F.avail || p.stock===F.avail) &&
        (!q || [p.name,p.code,p.colour,p.design,p.desc,c&&c.name].join(" ").toLowerCase().includes(q)); });
    const so = {featured:(a,b)=>(b.featured-a.featured)||(a.order-b.order), new:(a,b)=>(b.isNew-a.isNew)||(b.order-a.order), name:(a,b)=>a.name.localeCompare(b.name), low:(a,b)=>(a.price??1e12)-(b.price??1e12), high:(a,b)=>(b.price??-1)-(a.price??-1)};
    list.sort(so[F.sort] || so.featured);
    const pp = S.perPage || 12, pages = Math.max(1, Math.ceil(list.length/pp)); F.page = Math.min(F.page, pages);
    const cur = list.slice((F.page-1)*pp, F.page*pp);
    $("#resCount").textContent = `${list.length} design${list.length===1?"":"s"}`;
    const dept = C.DEPTS.find(d=>d.slug===F.dept);
    const chips = [F.q&&["q:","“"+F.q+"”"], dept&&["dept:",dept.name], ...[...F.cats].map(c=>["cat:"+c,(C.catOf(c)||{}).name]), F.occ&&["occ:",(D.OCCASIONS.find(o=>o.slug===F.occ)||{}).name], F.avail&&["avail:",C.stockLbl[F.avail]]].filter(Boolean);
    $("#activeF").innerHTML = chips.map(([k,l])=>`<button type="button" data-rm="${esc(k)}">${esc(l)} ${icon("close")}</button>`).join("");
    const fc = chips.filter(c=>c[0]!=="q:").length; $("#filterBtn .fcount").textContent = fc ? `(${fc})` : "";
    let html;
    if(cur.length) html = cur.map(UI.productCard).join("");
    else if(dept && !C.deptCount(dept.slug)) html = UI.emptyCatalogue(dept.name);
    else if([...F.cats].some(c=>!C.catCount(c)) && F.cats.size===1) html = UI.emptyCatalogue((C.catOf([...F.cats][0])||{}).name);
    else html = UI.emptyState({ic:"search", title:"No designs match these filters", text:"Try removing a filter, or ask us — most of our range is in the showroom.", actions:`<button type="button" class="btn btn-outline btn-sm" data-clear-all>Clear filters</button>` + UI.button({label:"Ask on WhatsApp", variant:"wa", size:"sm", iconLeft:"wa", wa:emptyWhat})});
    const g = $("#shopGrid"); if(first){ const had = {}; $$(".pcard", g).forEach(c=>had[c.dataset.code] = $("picture", c)); g.innerHTML = html;
      $$(".pcard", g).forEach(c=>{ const k = had[c.dataset.code], n = $("picture", c); if(k && n) n.replaceWith(k); }); /* keep the photos that are already on screen */ M.observe(g); first = false; } else swap(g, html);
    $("#pager").innerHTML = pages>1 ? `<button ${F.page<2?"disabled":""} data-pg="${F.page-1}" aria-label="Previous page">‹</button>` + Array.from({length:pages},(_,i)=>`<button class="${i+1===F.page?"on":""}" data-pg="${i+1}" ${i+1===F.page?'aria-current="page"':""}>${i+1}</button>`).join("") + `<button ${F.page>=pages?"disabled":""} data-pg="${F.page+1}" aria-label="Next page">›</button>` : "";
    /* page title reflects the selection */
    const h = $("#pageTitle"); if(h && page==="shop"){ const cname = F.cats.size===1 ? (C.catOf([...F.cats][0])||{}).name : ""; h.innerHTML = cname ? `<em>${esc(cname)}</em>` : dept ? `<em>${esc(dept.name)}</em>` : F.occ ? `Sarees for <em>${esc((D.OCCASIONS.find(o=>o.slug===F.occ)||{}).name||"")}</em>` : `Shop the <em>collection</em>`; }
  }
  document.addEventListener("click", e => { if(e.target.closest("[data-clear-all]")){ F = {q:"",dept:"",cats:new Set(),occ:"",avail:"",sort:"featured",page:1}; render(); } });
  read(); render();
}
pages.shop = () => catalogue(()=>true, `Hi ${S.name}, I'm looking for something specific.`);
pages["new"] = () => catalogue(p=>p.isNew, `Hi ${S.name}, please share your latest arrivals.`);

/* ============================ COLLECTIONS ============================ */
pages.collections = () => {
  setTimeout(()=>$$(".col-grid").forEach(UI.fitRows));
  $("#deptTiles").innerHTML = C.DEPTS.map((d,i)=>UI.deptTile(d, ["","gold","","sky"][i])).join("");
  $("#colList").innerHTML = C.DEPTS.map(d=>{ const cats = C.CATS.filter(c=>c.dept===d.slug); const list = C.PRODUCTS.filter(p=>cats.some(c=>c.slug===p.cat));
    return `<div class="col-block" id="${d.slug}"><div class="col-head" data-reveal="up"><div><h2><span class="ic-c">${icon(d.icon)}</span>${esc(d.name)}</h2><p>${esc(d.sub)}</p></div><a class="link" href="products.html?dept=${d.slug}">View all ${icon("arrow")}</a></div>
      <div class="col-cats">${cats.map(c=>`<a class="chip" href="products.html?cat=${c.slug}">${esc(c.name)} · ${C.catCount(c.slug)}</a>`).join("")}</div>
      <div class="grid g4 col-grid" data-stagger>${list.length ? list.slice(0,4).map(UI.productCard).join("") : UI.emptyCatalogue(d.name)}</div></div>`; }).join("");
};

/* filter forms only drive the list; they never submit (no inline handler: CSP) */
document.addEventListener("submit", e => { if(e.target.matches(".fform")) e.preventDefault(); });

/* ============================ PRODUCT ============================ */
pages.product = () => {
  const p = C.bySlug(qs().get("p") || document.body.dataset.p || (location.pathname.match(/\/product\/([a-z0-9-]+)/i)||[])[1]), root = $("#pd");
  if(!p && root.dataset.ssr) return;
  if(!p){ root.innerHTML = UI.emptyState({ic:"search", title:"Product not found", text:"It may have been renamed or sold out.", actions:UI.button({label:"Browse all products", href:"products.html", ic:"arrow"})}); $("#relSec").hidden = true; return; }
  const c = C.catOf(p.cat), d = C.deptOf(p), imgs = [p.img].concat(p.gallery||[]).filter(Boolean).map(C.imgSrc);
  if(root.dataset.ssr){ /* server-rendered page (price, buy form, PIN check): keep it, only add the lightbox */
    root.addEventListener("click", e => { if(e.target.closest("#pdMain") && !e.target.closest(".tools")){ const i = Math.max(0,$$(".pd-thumbs a").findIndex(x=>x.classList.contains("on"))); UI.lightbox(imgs.map(s=>({src:s,title:p.name})), i); } });
    return;
  }
  document.title = (p.seoTitle || `${p.name} (${p.code}) | ${S.name}, ${S.city}`);
  const setMeta = (sel,v) => { const m = $(sel); if(m) m.setAttribute("content", v); };
  const desc = p.seoDesc || p.desc || `${p.name} — ${c?c.name:"saree"} from ${S.name}, ${S.city}. Ask for price and availability on WhatsApp.`;
  setMeta('meta[name="description"]', desc); setMeta('meta[property="og:title"]', document.title); setMeta('meta[property="og:description"]', desc); setMeta('meta[property="og:image"]', C.absUrl(imgs[0]));
  $("#crumbs").innerHTML = `<a href="index.html">Home</a><span aria-hidden="true">/</span><a href="products.html">Shop</a><span aria-hidden="true">/</span>${d?`<a href="products.html?dept=${d.slug}">${esc(d.name)}</a><span aria-hidden="true">/</span>`:""}${c?`<a href="products.html?cat=${c.slug}">${esc(c.name)}</a><span aria-hidden="true">/</span>`:""}<span>${esc(p.code)}</span>`;
  const rows = [["Product code",p.code],["Department",d&&d.name],["Category",c&&c.name],["Fabric",p.fabric],["Colour",p.colour],["Design",p.design],["Occasion",p.occ.map(o=>(D.OCCASIONS.find(x=>x.slug===o)||{}).name).filter(Boolean).join(", ")],["Availability",C.stockLbl[p.stock]]].filter(r=>r[1]);
  const keep = $("#pdMain picture, #pdMain > img", root); /* server-rendered photo: keep the same element so it paints once (LCP) */
  root.innerHTML = `<div class="pd-gallery"${keep?"":' data-reveal="left"'}><div class="pd-main" id="pdMain">${C.pic(imgs[0], p.name, PD_SIZES, 'fetchpriority="high"')}
      <div class="tools"><button type="button" class="wish-btn" data-wish="${esc(p.code)}" aria-pressed="${UI.Wish.has(p.code)}" aria-label="Save to wishlist">${icon("heart")}</button></div></div>
      ${imgs.length>1?`<div class="pd-thumbs">${imgs.map((s,i)=>`<button type="button" class="${i?"":"on"}" data-img="${i}" aria-label="Photo ${i+1}">${C.pic(s, "", "80px")}</button>`).join("")}</div>`:""}</div>
    <div class="pd-info" data-reveal="right"><div class="row">${p.isNew?'<span class="tag tag-new">New arrival</span>':""}<span class="eyebrow">${esc(c?c.name:"Textiles")}</span></div>
      <h1>${esc(p.name)}</h1>
      <div class="spec-chips">${[p.code,p.colour,p.design].filter(Boolean).map(x=>`<span>${esc(x)}</span>`).join("")}</div>
      <div class="pd-price">${typeof p.price==="number"?`<b>${C.inr(p.price)}</b>`:`<b>Price on enquiry</b><small>We reply on WhatsApp with today's price and stock.</small>`}</div>
      <span class="stock ${p.stock}">${C.stockLbl[p.stock]}</span>
      ${p.desc?`<p class="muted" style="margin-top:12px">${esc(p.desc)}</p>`:""}
      <table class="spec"><tbody>${rows.map(([k,v])=>`<tr><th>${k}</th><td>${esc(v)}</td></tr>`).join("")}</tbody></table>
      <div class="pd-acts">${UI.button({label:"Ask on WhatsApp", variant:"wa", iconLeft:"wa", wa:C.productMsg(p), size:"lg"})}${UI.button({label:UI.Bag.has(p.code)?"In your bag":"Add to enquiry bag", variant:"dark", tag:"button", iconLeft:UI.Bag.has(p.code)?"tick":"bagPlus", attrs:`data-bag="${esc(p.code)}"`, size:"lg"})}</div>
      <div class="pd-trust"><div>${icon("store")}<b>See it in store</b>${esc(S.city)} showroom</div><div>${icon("chat")}<b>Quick replies</b>On WhatsApp</div><div>${icon("users")}<b>Bulk orders</b><a class="link" style="font-size:12px" href="wholesale.html?product=${encodeURIComponent(p.code)}">Enquire</a></div></div>
      <div class="pd-note">${icon("shield")}<span>Colours can look slightly different on screen. Ask us for a live photo or video on WhatsApp before you decide.</span></div></div>`;
  if(keep){ const fresh = $("#pdMain picture, #pdMain > img", root); if(fresh) fresh.replaceWith(keep); }
  root.addEventListener("click", e => { const b = e.target.closest("[data-img]"); if(b){ const cur = $("#pdMain picture") || $("#pdMain img"); cur.outerHTML = C.pic(imgs[+b.dataset.img], p.name, PD_SIZES, ""); $$(".pd-thumbs button").forEach(x=>x.classList.toggle("on",x===b)); return; }
    if(e.target.closest("#pdMain") && !e.target.closest(".tools")){ const i = Math.max(0,$$(".pd-thumbs button").findIndex(x=>x.classList.contains("on"))); UI.lightbox(imgs.map(s=>({src:s,title:p.name})), i); } });
  const rel = C.PRODUCTS.filter(x=>x.cat===p.cat && x.slug!==p.slug).concat(C.PRODUCTS.filter(x=>x.cat!==p.cat && x.occ.some(o=>p.occ.includes(o)))).slice(0,5);
  $("#related").innerHTML = rel.map(UI.productCard).join(""); $("#relSec").hidden = !rel.length; UI.fitRows($("#related"));
  /* JSON-LD for search engines */
  if(!document.querySelector('script[type="application/ld+json"][data-product]')){ const ld = document.createElement("script"); ld.type = "application/ld+json";
  ld.textContent = JSON.stringify({"@context":"https://schema.org","@type":"Product",name:p.name,sku:p.code,image:imgs.map(C.absUrl),description:desc,brand:{"@type":"Brand",name:S.name},category:c&&c.name});
  document.head.appendChild(ld); }
};

/* ============================ GALLERY ============================ */
pages.gallery = () => {
  let cur = ""; const secs = D.GALLERY_SECTIONS;
  const draw = () => { const list = D.GALLERY.filter(g=>!cur || g.section===cur);
    $("#galChips").innerHTML = ["All",...secs].map(s=>{ const on = (s==="All"&&!cur)||s===cur; return `<button type="button" class="chip${on?" on":""}" aria-pressed="${on}" data-s="${s==="All"?"":esc(s)}">${esc(s)}</button>`; }).join("");
    swap($("#galGrid"), list.length ? list.map((g,i)=>`<figure data-i="${i}">${C.pic(g.img, g.title, "(max-width:640px) 50vw, 400px")}<figcaption>${esc(g.title)}</figcaption></figure>`).join("") : UI.emptyState({ic:"sparkle", title:"No photos here yet", text:"New photos are added regularly."}));
    $("#galGrid").onclick = e => { const f = e.target.closest("figure"); if(f) UI.lightbox(list.map(g=>({src:C.imgSrc(g.img), title:g.title})), +f.dataset.i); }; };
  $("#galChips").onclick = e => { const b = e.target.closest("[data-s]"); if(b){ cur = b.dataset.s; draw(); } };
  draw();
};

/* ============================ ABOUT ============================ */
pages.about = () => {
  $("#range").innerHTML = UI.rangeBand(); $("#member").innerHTML = UI.memberCard();
  $("#deptTiles").innerHTML = C.DEPTS.map((d,i)=>UI.deptTile(d, ["","gold","","sky"][i])).join("");
  $("#stats").innerHTML = [[C.DEPTS.length,"","Ranges"],[C.CATS.length,"","Collections"],[C.PRODUCTS.length,"+","Designs online"],[365,"","Days of deals"]].map(([n,s,l])=>`<div class="stat"><b data-count="${n}" data-suffix="${s}">${n}${s}</b><small>${esc(l)}</small></div>`).join("");
  M.countOnView($("#stats"));
};

/* ============================ BULK / CONTACT ============================ */
pages.services = () => UI.bindEnquiry($("#serviceForm"),"service");
pages.bulk = () => { const f = $("#bulkForm"); UI.bindEnquiry(f,"bulk"); const pr = qs().get("product"); if(pr) f.message.value = `Bulk enquiry for product ${pr}. `; };
pages.contact = () => {
  UI.bindEnquiry($("#contactForm"),"general");
  const mapUrl = "https://www.google.com/maps/search/?api=1&query=" + encodeURIComponent(S.mapQuery);
  $$("[data-map]").forEach(a=>{ a.href = mapUrl; a.target = "_blank"; a.rel = "noopener"; });
  const fr = $("#mapFrame"); if(fr) fr.src = "https://www.google.com/maps?q=" + encodeURIComponent(S.mapQuery) + "&output=embed";
  if(!S.hours) $("#hoursRow").hidden = true;
  if(!S.email) $("#mailRow").hidden = true; else $("#cMail").innerHTML = `<a class="email" href="mailto:${esc(S.email)}">${esc(S.email)}</a>`;
};
pages.home && page==="home" && $("#homeForm") && UI.bindEnquiry($("#homeForm"),"general");

{ const steps = (pages[page] || (()=>{}))(), end = () => { UI.refreshCounts(); UI.wire(document); };
  if(!Array.isArray(steps)) end();
  else { steps.shift()(); end(); const next = () => { const f = steps.shift(); if(f){ f(); setTimeout(next, 0); } else end(); }; requestAnimationFrame(()=>setTimeout(next, 0)); } }
})();

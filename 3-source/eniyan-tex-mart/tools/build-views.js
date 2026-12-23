/* Writes app/views/pages.json from the page definitions below (generated from the original site builder).
   Usage: node tools/build-views.js   — edit page copy here, re-run, deploy app/views/pages.json */
const fs = require("fs"), path = require("path");
const NAME = "Eniyan Tex Mart", PRODUCTS = [];
const I = (n) => ({
  arrow:'<svg class="ic ic-go" viewBox="0 0 24 24" aria-hidden="true"><path d="M5 12h14M13 6l6 6-6 6"/></svg>',
  search:'<svg class="ic" viewBox="0 0 24 24" aria-hidden="true"><circle cx="11" cy="11" r="7"/><path d="m20 20-3.5-3.5"/></svg>',
  filter:'<svg class="ic" viewBox="0 0 24 24" aria-hidden="true"><path d="M3 5h18l-7 8v6l-4-2v-4z"/></svg>',
  pin:'<svg class="ic" viewBox="0 0 24 24" aria-hidden="true"><path d="M12 21s-7-6.2-7-12a7 7 0 0 1 14 0c0 5.8-7 12-7 12z"/><circle cx="12" cy="9" r="2.5"/></svg>',
  phone:'<svg class="ic" viewBox="0 0 24 24" aria-hidden="true"><path d="M5 4h4l2 5-2.5 1.5a11 11 0 0 0 5 5L15 13l5 2v4a2 2 0 0 1-2 2A16 16 0 0 1 3 6a2 2 0 0 1 2-2"/></svg>',
  clock:'<svg class="ic" viewBox="0 0 24 24" aria-hidden="true"><circle cx="12" cy="12" r="9"/><path d="M12 7v5l3 2"/></svg>',
  mail:'<svg class="ic" viewBox="0 0 24 24" aria-hidden="true"><rect x="3" y="5" width="18" height="14" rx="2"/><path d="m3 7 9 6 9-6"/></svg>',
  chat:'<svg class="ic" viewBox="0 0 24 24" aria-hidden="true"><path d="M21 11.5a8.4 8.4 0 0 1-12.4 7.4L3 21l2.1-5.4A8.4 8.4 0 1 1 21 11.5z"/></svg>',
  shield:'<svg class="ic" viewBox="0 0 24 24" aria-hidden="true"><path d="M12 3 4 6v6c0 4.5 3.4 8 8 9 4.6-1 8-4.5 8-9V6z"/><path d="m9 12 2 2 4-4"/></svg>',
  store:'<svg class="ic" viewBox="0 0 24 24" aria-hidden="true"><path d="M4 9 5.5 4h13L20 9M4 9v11h16V9M4 9a2.7 2.7 0 0 0 5.3 0 2.7 2.7 0 0 0 5.4 0A2.7 2.7 0 0 0 20 9"/><path d="M10 20v-5h4v5"/></svg>',
  box:'<svg class="ic" viewBox="0 0 24 24" aria-hidden="true"><path d="M21 8 12 3 3 8v8l9 5 9-5z"/><path d="m3 8 9 5 9-5M12 13v8"/></svg>',
  check:'<svg class="ic" viewBox="0 0 24 24" aria-hidden="true"><circle cx="12" cy="12" r="9"/><path d="m8.5 12.5 2.5 2.5 4.5-5"/></svg>',
  users:'<svg class="ic" viewBox="0 0 24 24" aria-hidden="true"><circle cx="9" cy="8" r="3.5"/><path d="M2.5 20c.8-3.5 3.3-5.5 6.5-5.5s5.7 2 6.5 5.5M16 4.8a3.5 3.5 0 0 1 0 6.4M18 14.8c1.8.7 3 2.3 3.5 5.2"/></svg>',
  gift:'<svg class="ic" viewBox="0 0 24 24" aria-hidden="true"><rect x="3" y="8" width="18" height="13" rx="2"/><path d="M12 8v13M3 12h18M12 8c-2-4-6-4-6-1.5S9 8 12 8zm0 0c2-4 6-4 6-1.5S15 8 12 8z"/></svg>',
  sparkle:'<svg class="ic" viewBox="0 0 24 24" aria-hidden="true"><path d="M12 3v4M12 17v4M3 12h4M17 12h4M6 6l2.5 2.5M15.5 15.5 18 18M6 18l2.5-2.5M15.5 8.5 18 6"/></svg>',
  bag:'<svg class="ic" viewBox="0 0 24 24" aria-hidden="true"><path d="M5 8h14l-1 12H6z"/><path d="M9 8V6a3 3 0 0 1 6 0v2"/></svg>',
  ruler:'<svg class="ic" viewBox="0 0 24 24" aria-hidden="true"><path d="M3 17 17 3l4 4L7 21z"/><path d="m7 13 2 2M10 10l2 2M13 7l2 2"/></svg>'
})[n];
const WA = '<svg class="wa" viewBox="0 0 32 32" aria-hidden="true"><path d="M16 3a13 13 0 0 0-11.2 19.6L3 29l6.6-1.7A13 13 0 1 0 16 3zm0 23.6c-2 0-4-.5-5.6-1.6l-.4-.2-3.9 1 1-3.8-.3-.4A10.6 10.6 0 1 1 16 26.6zm5.8-7.9c-.3-.2-1.9-.9-2.2-1s-.5-.2-.7.2-.8 1-1 1.2-.4.2-.7.1a8.7 8.7 0 0 1-4.3-3.8c-.3-.6.3-.5.9-1.7.1-.2 0-.4 0-.5l-1-2.3c-.2-.6-.5-.5-.7-.5h-.6a1.2 1.2 0 0 0-.9.4 3.8 3.8 0 0 0-1.2 2.8 6.6 6.6 0 0 0 1.4 3.5 15 15 0 0 0 5.8 5.1c2.1.9 2.9 1 3.9.8a3.3 3.3 0 0 0 2.2-1.6 2.7 2.7 0 0 0 .2-1.6c-.1-.1-.3-.2-.6-.4z"/></svg>';


/* ---------- shared partials ---------- */
const pageHero = ({crumb, title, text, actions=""}) => `<div class="page-hero"><div class="wrap">
  <nav class="crumbs" aria-label="Breadcrumb" data-reveal="fade"><a href="index.html">Home</a><span aria-hidden="true">/</span><span>${crumb}</span></nav>
  <h1 id="pageTitle" data-words>${title}</h1>${text?`<p data-reveal="up" data-delay="1">${text}</p>`:""}${actions?`<div class="row" data-reveal="up" data-delay="2">${actions}</div>`:""}</div></div>`;
const ctaBand = (title="Not sure what to choose?", text=`Tell us the occasion, colours you like and your budget. Our team will shortlist options and send photos on WhatsApp.`) =>
  `<section class="tight"><div class="wrap"><div class="cta-band" data-reveal="scale"><div><h2 data-words>${title}</h2><p>${text}</p></div>
  <a class="btn btn-light btn-lg" href="#" data-wa="Hi Eniyan Tex Mart, can you help me choose? Occasion: , Colours: , Budget: ">${WA}<span>Get a free recommendation</span></a></div></div></section>`;
const field = (id, label, attrs="", tag="input", opt="") => `<div${/full/.test(attrs)?' class="full"':""}><label for="${id}">${label}${opt?` <i>(${opt})</i>`:""}</label>${tag==="textarea"?`<textarea class="field" id="${id}" ${attrs.replace("full","")}></textarea>`:tag==="select"?`<select class="field" id="${id}" ${attrs}></select>`:`<input class="field" id="${id}" ${attrs.replace("full","")}>`}</div>`;
const steps = `<div class="steps" data-stagger>
  <div class="step"><span class="num">${I("search")}</span><b>Pick a design</b><small>Browse the catalogue or the showroom and note the product code.</small></div>
  <div class="step"><span class="num">${I("chat")}</span><b>Send on WhatsApp</b><small>Tap WhatsApp on any product, or send your whole enquiry bag at once.</small></div>
  <div class="step"><span class="num">${I("check")}</span><b>We confirm</b><small>We reply with price, live photos and availability.</small></div>
  <div class="step"><span class="num">${I("store")}</span><b>Visit or collect</b><small>Come to the showroom, or arrange delivery with our team.</small></div></div>`;

/* ---------- page definitions ---------- */
const P = [];
const CRUMB = {shop:"Shop",new:"New arrivals",collections:"Collections",gallery:"Gallery",about:"About",bulk:"Bulk & wedding orders",contact:"Contact",privacy:"Privacy policy"};
const page = (file, key, title, desc, main, extraHead="") => P.push({file, key, title, desc, main, extraHead, crumb:CRUMB[key]});

page("index.html","home",`${NAME} | Sarees, Men's & Traditional Wear in Rasipuram`,
  `${NAME}, 48C TVS Street, Rasipuram — silk, soft silk and wedding sarees, readymade, cosmetics and home appliances. 365 days deals. Order on WhatsApp +91 95970 23901.`,
`<div class="hero"><div class="wrap">
  <div class="hero-layout"><div class="slider" id="heroSlider" aria-roledescription="carousel" aria-label="Featured sarees" tabindex="0"><!--@hero--></div><div class="hero-side" id="heroSide" data-stagger="left"></div></div>
</div></div>
<div class="wrap home-trust"><div class="trust overlap" data-stagger>
  <div><span class="ti">${I("shield")}</span><span><b>Quality assured</b><small>Hand-picked weaves and fabrics</small></span></div>
  <div><span class="ti">${I("store")}</span><span><b>365 days deals</b><small>Everything on discount</small></span></div>
  <div><span class="ti">${I("chat")}</span><span><b>Order on WhatsApp</b><small>+91 95970 23901</small></span></div>
  <div><span class="ti">${I("pin")}</span><span><b>Visit the showroom</b><small>48C TVS Street, Rasipuram</small></span></div>
</div></div>

<section id="categories"><div class="wrap">
  <div class="sec-head" data-reveal="up"><div><div class="eyebrow">Categories</div><h2 data-words>Find your <em>perfect drape</em></h2><p>From rich wedding silks to everyday soft silks — plus readymade, cosmetics and home appliances in store.</p></div><a class="link" href="collections.html">Browse everything ${I("arrow")}</a></div>
  <div class="bento" id="cats" data-stagger></div></div></section>

<div class="marquee" aria-label="Our collections"><div class="marquee-track" id="marquee"></div></div>

<section class="tight m-hide" aria-label="At a glance"><div class="wrap"><div class="stats" id="stats" data-stagger></div></div></section>

<section class="flush-top" id="popular"><div class="wrap">
  <div class="sec-head" data-reveal="up"><div><div class="eyebrow">Best sellers</div><h2 data-words>Popular <em>right now</em></h2></div><div class="sec-tools"><div class="chips scroll" id="popTabs" aria-label="Filter popular products"></div></div></div>
  <div class="grid g5" id="popGrid" data-stagger></div>
  <div class="row" style="justify-content:center;margin-top:28px" data-reveal="up"><a class="btn btn-outline" href="products.html">View all products ${I("arrow")}</a></div></div></section>

<section class="range-band"><div class="wrap">
  <div class="sec-center" data-reveal="up"><div class="eyebrow">Our premium range</div><h2 class="sec-title" data-words>Everything for your <em>family &amp; home</em></h2><p>Textile, readymade, cosmetic and home appliances — all under one roof at 48C TVS Street, Rasipuram.</p></div>
  <div id="range"></div></div></section>

<section><div class="wrap">
  <div class="sec-head" data-reveal="up"><div><div class="eyebrow">Shop by occasion</div><h2 data-words>The right saree <em>for the moment</em></h2><p>Pick an occasion and see everything that fits.</p></div><a class="link" href="products.html">See all occasions ${I("arrow")}</a></div>
  <div class="occ-grid" id="occasions" data-stagger></div></div></section>

<section class="flush-top" id="memberSec"><div class="wrap" id="member"></div></section>

<section class="flush-top" id="festivalSec"><div class="wrap" id="festival"></div></section>

<section class="flush-top" id="newSec"><div class="wrap">
  <div class="sec-head" data-reveal="up"><div><div class="eyebrow">New arrivals</div><h2 data-words>Just added <em>to the catalogue</em></h2></div><a class="link" href="new-arrivals.html">All new arrivals ${I("arrow")}</a></div>
  <div class="grid g5" id="newGrid" data-stagger></div></div></section>

<section class="reels-sec" id="reelsSec"><div class="wrap">
  <div class="sec-center" data-reveal="up"><div class="eyebrow">Watch &amp; follow</div><h2 class="sec-title" data-words>Fresh from our <em>reels</em></h2><p>New arrivals, draping looks and a peek inside the showroom — straight from our Instagram and Facebook.</p></div>
  <div id="reels"></div></div></section>

<section class="sec-alt"><div class="wrap">
  <div class="sec-center" data-reveal="up"><div class="eyebrow">How it works</div><h2 class="sec-title" data-words>Enquire in <em>four easy steps</em></h2><p>No long checkout forms. Your enquiry goes straight to a real person on WhatsApp.</p></div>
  ${steps}</div></section>

<section class="m-hide"><div class="wrap">
  <div class="sec-center" data-reveal="up"><div class="eyebrow">Why Eniyan Tex Mart</div><h2 class="sec-title" data-words>Shopping that feels <em>personal</em></h2></div>
  <div class="features" data-stagger>
    <div class="feature"><span class="fi">${I("shield")}</span><h3>Quality you can feel</h3><p>Every piece is checked for weave, finish and colour before it reaches the shelf.</p></div>
    <div class="feature"><span class="fi">${I("users")}</span><h3>One-stop showroom</h3><p>Textile, readymade, cosmetic and home appliances — shop for the whole family in one visit.</p></div>
    <div class="feature is-hl"><span class="fi">${I("chat")}</span><h3>Live photos on WhatsApp</h3><p>Ask for a live photo or video of any piece before you decide.</p></div>
    <div class="feature"><span class="fi">${I("gift")}</span><h3>Wedding &amp; bulk orders</h3><p>Help with family sets, return gifts and muhurtham shopping.</p></div>
    <div class="feature"><span class="fi">${I("bag")}</span><h3>365 days deals</h3><p>Everything on discount, plus customer-card member benefits.</p></div>
  </div></div></section>

<section class="flush-top"><div class="wrap split">
  <div data-reveal="left"><div class="eyebrow">Visit our showroom</div><h2 data-words>Your fashion, your choice, <em>our priority</em></h2>
    <p>Eniyan Tex Mart at 48C TVS Street, Rasipuram brings textiles, readymade wear, cosmetics and home appliances under one roof. Walk in to feel the fabrics, see the colours in daylight and get honest advice from our team.</p>
    <ul class="checks"><li>${I("check")}Textile · Readymade · Cosmetic · Home Appliances</li><li>${I("check")}Wedding silks and festive collections</li><li>${I("check")}Friendly help with colours, borders and blouse pairing</li></ul>
    <div class="row"><a class="btn btn-primary" href="contact.html">Get directions ${I("arrow")}</a><a class="btn btn-outline" href="about.html">About us</a></div></div>
  <div class="media" data-reveal="right"><picture><source type="image/avif" srcset="assets/img/opt/storefront-day-360.avif"><source type="image/webp" srcset="assets/img/opt/storefront-day-360.webp"><img src="assets/img/storefront-day.jpg" alt="Eniyan Tex Mart showroom at 48C TVS Street, Rasipuram" loading="lazy" width="368" height="446"></picture><div class="badge-float"><b>48C TVS Street</b>Rasipuram</div></div>
</div></section>

<section class="flush-top"><div class="wrap">
  <div class="sec-head" data-reveal="up"><div><div class="eyebrow">Gallery</div><h2 data-words>Inside our <em>collections</em></h2></div><a class="link" href="gallery.html">Full gallery ${I("arrow")}</a></div>
  <div class="gal tiles" id="galTiles" data-stagger="scale"></div></div></section>

${ctaBand("Not sure which saree to buy?")}`);

const shopMain = (crumb, title, text, list) => `${pageHero({crumb, title, text})}
<section style="padding-top:clamp(24px,3vw,40px)" id="results"><div class="wrap"><div class="shop">
  <aside class="filters" id="filters" aria-label="Filters"></aside>
  <div style="min-width:0">
    <div class="toolbar"><div class="l"><button class="btn btn-outline btn-sm filter-btn" id="filterBtn" type="button">${I("filter")}Filters <span class="fcount"></span></button><b id="resCount" aria-live="polite"></b></div>
      <div class="l"><form class="head-search" id="shopSearch" role="search" style="display:flex;margin:0;min-width:min(260px,100%)"><input type="search" id="shopQ" placeholder="Search this list…" aria-label="Search products"><button type="submit" aria-label="Search">${I("search")}</button></form>
      <label class="sr" for="sort">Sort by</label><select class="field" id="sort"><option value="featured">Featured</option><option value="new">Newest</option><option value="name">Name A–Z</option><option value="low" data-price>Price: low to high</option><option value="high" data-price>Price: high to low</option></select></div></div>
    <div class="active-filters" id="activeF"></div>
    <h2 class="sr-only">Products</h2><div class="grid g3" id="shopGrid" data-stagger><!--@grid--></div><div class="pager" id="pager"></div>
  </div></div></div></section>
${ctaBand("Can't find what you're looking for?", "Most of our range is in the Rasipuram showroom. Tell us what you need and we'll send photos of matching pieces.")}`;

page("products.html","shop",`Shop Sarees & Textiles | ${NAME}, Rasipuram`,`Browse silk, soft silk, fancy, wedding and traditional sarees from ${NAME}, Rasipuram. Filter by department, category and occasion and enquire on WhatsApp.`,
  shopMain("Shop","Shop the <em>collection</em>","Filter by department, category and occasion. Every product has a code — tap WhatsApp to ask for price and availability.", PRODUCTS));
page("new-arrivals.html","new",`New Arrivals | ${NAME}, Rasipuram`,`The latest sarees added to the ${NAME} catalogue. Ask for price and availability on WhatsApp.`,
  shopMain("New arrivals","New <em>arrivals</em>","The latest pieces added to our online catalogue. New stock reaches the showroom first — ask us what came in this week.", PRODUCTS.filter(p=>p.isNew)));

page("collections.html","collections",`Collections | ${NAME}, Rasipuram`,`Men's wear, women's wear, traditional wear and home & lifestyle collections at ${NAME}, Rasipuram.`,
`${pageHero({crumb:"Collections", title:"Four ranges, <em>one showroom</em>", text:"Textile, readymade, cosmetic and home appliances — everything at Eniyan Tex Mart, 48C TVS Street, Rasipuram.", actions:`<a class="btn btn-primary" href="products.html">Shop all products ${I("arrow")}</a>`})}
<section><div class="wrap"><div class="dept-grid" id="deptTiles" data-stagger></div></div></section>
<section class="flush-top"><div class="wrap" id="colList"></div></section>
${ctaBand()}`);

page("product.html","product",`Product | ${NAME}, Rasipuram`,`Product details from ${NAME}, Rasipuram. Ask for price and availability on WhatsApp.`,
"");

page("gallery.html","gallery",`Gallery | ${NAME}, Rasipuram`,`Photos of the ${NAME} showroom and saree collections in Rasipuram.`,
`${pageHero({crumb:"Gallery", title:"Inside our <em>collections</em>", text:"A look at our showroom and some of the sarees we stock. Tap any photo to view it larger."})}
<section style="padding-top:clamp(24px,3vw,40px)"><div class="wrap"><div class="chips scroll" id="galChips" style="margin-bottom:22px"></div><div class="gal" id="galGrid" data-stagger="fade"></div></div></section>
${ctaBand("Like something you see?", "Send us the photo on WhatsApp and we'll tell you what's in stock.")}`);

page("about.html","about",`About Us | ${NAME}, Rasipuram`,`${NAME} is a textile showroom in Rasipuram for men's wear, women's wear, traditional wear and home textiles.`,
`${pageHero({crumb:"About", title:"Style, quality <em>and value</em>", text:"Eniyan Tex Mart — இனியன் டெக்ஸ் மார்ட் — is a family textile showroom in Rasipuram. Our promise is simple: your fashion, your choice, our priority."})}
<section><div class="wrap split">
  <div class="media" data-reveal="left"><picture><source type="image/avif" srcset="assets/img/opt/storefront-day-360.avif"><source type="image/webp" srcset="assets/img/opt/storefront-day-360.webp"><img src="assets/img/storefront-day.jpg" alt="Eniyan Tex Mart showroom at 48C TVS Street, Rasipuram" width="368" height="446"></picture><div class="badge-float"><b>Since day one</b>Style · Quality · Value</div></div>
  <div data-reveal="right"><div class="eyebrow">Our story</div><h2 data-words>A showroom for the <em>whole family</em></h2>
    <p>We bring textiles, readymade wear, cosmetics and home appliances under one roof — so a family can shop for a wedding, a festival or a new home in a single visit, with 365 days of deals.</p>
    <p>Our saree section covers silk, soft silk, fancy, cotton and printed weaves, with a dedicated range of wedding silks. Regular customers get the Eniyan Customer Card with special discounts, early access to new arrivals and birthday specials.</p>
    <ul class="checks"><li>${I("check")}Hand-picked weaves and honest advice</li><li>${I("check")}Live photos and quick replies on WhatsApp</li><li>${I("check")}Help with wedding and bulk family orders</li></ul>
    <div class="row"><a class="btn btn-primary" href="collections.html">Explore collections ${I("arrow")}</a><a class="btn btn-outline" href="contact.html">Visit us</a></div></div></div></section>
<section class="flush-top"><div class="wrap"><div class="stats" id="stats" data-stagger></div></div></section>
<section class="range-band"><div class="wrap"><div class="sec-center" data-reveal="up"><div class="eyebrow">Our premium range</div><h2 class="sec-title" data-words>Four ranges, <em>one roof</em></h2></div><div id="range"></div></div></section>
<section><div class="wrap" id="member"></div></section>
<section class="sec-alt"><div class="wrap"><div class="sec-center" data-reveal="up"><div class="eyebrow">What we stand for</div><h2 class="sec-title" data-words>Our <em>three promises</em></h2></div>
  <div class="values" data-stagger><div class="value"><b>Style</b><p>Current colours and classic weaves, chosen for how people in our town really dress.</p></div><div class="value"><b>Quality</b><p>Every piece is checked for weave, finish and colour before it reaches the shelf.</p></div><div class="value"><b>Value</b><p>Fair prices and clear answers — ask us anything on WhatsApp before you visit.</p></div></div></div></section>
<section><div class="wrap"><div class="sec-head" data-reveal="up"><div><div class="eyebrow">Departments</div><h2 data-words>What you'll find <em>in store</em></h2></div><a class="link" href="collections.html">All collections ${I("arrow")}</a></div><div class="dept-grid" id="deptTiles" data-stagger></div></div></section>
${ctaBand()}`);

page("wholesale.html","bulk",`Bulk & Wedding Orders | ${NAME}, Rasipuram`,`Bulk saree and textile orders for weddings, functions, return gifts and businesses from ${NAME}, Rasipuram.`,
`${pageHero({crumb:"Bulk orders", title:"Bulk &amp; <em>wedding orders</em>", text:"Family wedding sets, function uniforms, return gifts or retail requirements — tell us what you need and we'll reply on WhatsApp with options."})}
<section><div class="wrap contact-grid">
  <div data-reveal="left"><div class="eyebrow">How we help</div><h2 style="font-size:clamp(26px,3vw,38px);margin:10px 0 16px">Tell us what you need</h2>
    <div class="features two" data-stagger>
      <div class="feature"><span class="fi">${I("users")}</span><h3>Family wedding sets</h3><p>Matching or coordinated sarees and dhotis for the family.</p></div>
      <div class="feature"><span class="fi">${I("gift")}</span><h3>Return gifts</h3><p>Sarees and textiles in quantity for functions.</p></div>
      <div class="feature"><span class="fi">${I("box")}</span><h3>Retail &amp; business</h3><p>Quantities for shops, institutions and events.</p></div>
      <div class="feature"><span class="fi">${I("ruler")}</span><h3>Your requirement</h3><p>Share colours, budget and date — we'll shortlist.</p></div></div></div>
  <div class="panel" data-reveal="right"><h2 style="font-size:24px;margin-bottom:6px">Bulk enquiry</h2><p class="muted" style="font-size:14px">Your details open in WhatsApp, ready to send.</p>
  <form class="form" id="bulkForm" novalidate>
    ${field("b-n","Your name",'name="name" required autocomplete="name"')}
    ${field("b-p","Mobile number",'name="phone" type="tel" inputmode="tel" required autocomplete="tel" placeholder="10-digit mobile"')}
    ${field("b-biz","Family / business name",'name="business" autocomplete="organization"',"input","optional")}
    ${field("b-e","Email",'name="email" type="email" autocomplete="email"',"input","optional")}
    ${field("b-c","Category",'name="category"',"select")}
    ${field("b-q","Quantity",'name="quantity" placeholder="e.g. 25 sarees"')}
    ${field("b-d","Needed by",'name="date" type="date"',"input","optional")}
    <div></div>
    ${field("b-m","Message",'full name="message" placeholder="Colours, budget per piece, occasion…"',"textarea")}
    <input class="hp" name="website" tabindex="-1" autocomplete="off" aria-hidden="true">
    <div class="full"><button class="btn btn-wa btn-lg btn-block" type="submit">${WA}<span>Send bulk enquiry on WhatsApp</span></button><div class="form-msg" role="status"></div></div>
  </form></div></div></section>
<section class="sec-alt"><div class="wrap"><div class="sec-center" data-reveal="up"><div class="eyebrow">How it works</div><h2 class="sec-title" data-words>From enquiry to <em>delivery</em></h2></div>${steps}</div></section>`);

page("contact.html","contact",`Contact & Store Location | ${NAME}, Rasipuram`,`Visit ${NAME} in Rasipuram or contact us on WhatsApp for prices, availability and bulk orders.`,
`${pageHero({crumb:"Contact", title:"Visit us in <em>Rasipuram</em>", text:"48C TVS Street, Rasipuram. Come and see the collections in person, or order on WhatsApp at +91 95970 23901.", actions:`<a class="btn btn-wa" href="#" data-wa>${WA}<span>Chat on WhatsApp</span></a><a class="btn btn-outline" href="#" data-map>${I("pin")}Open in Maps</a>`})}
<section><div class="wrap contact-grid">
  <div class="stack" data-reveal="left"><div class="cinfo" data-stagger>
    <div><span class="ci">${I("pin")}</span><span><b>Address</b><span data-fill="address"></span><br><a class="link" href="#" data-map>Get directions ${I("arrow")}</a></span></div>
    <div><span class="ci">${I("phone")}</span><span><b>WhatsApp orders &amp; phone</b><a class="link" href="#" data-tel></a></span></div>
    <div><span class="ci">${I("sparkle")}</span><span><b>Follow us</b><a class="link" href="https://www.instagram.com/eniyantexmart" target="_blank" rel="noopener">Instagram @eniyantexmart</a><br><a class="link" href="https://www.facebook.com/share/1FDEHoain4/" target="_blank" rel="noopener">Facebook page</a></span></div>
    <div id="mailRow"><span class="ci">${I("mail")}</span><span><b>Email</b><span id="cMail"></span></span></div>
    <div id="hoursRow"><span class="ci">${I("clock")}</span><span><b>Opening hours</b><span data-fill="hours"></span></span></div></div>
    <div class="map"><iframe id="mapFrame" title="Map showing Eniyan Tex Mart, Rasipuram" loading="lazy" referrerpolicy="no-referrer-when-downgrade"></iframe></div></div>
  <div class="panel" data-reveal="right"><h2 style="font-size:24px;margin-bottom:6px">Send an enquiry</h2><p class="muted" style="font-size:14px">Your message opens in WhatsApp, ready to send.</p>
  <form class="form" id="contactForm" novalidate>
    ${field("c-n","Your name",'name="name" required autocomplete="name"')}
    ${field("c-p","Mobile number",'name="phone" type="tel" inputmode="tel" required autocomplete="tel" placeholder="10-digit mobile"')}
    ${field("c-e","Email",'name="email" type="email" autocomplete="email"',"input","optional")}
    ${field("c-c","Category",'name="category"',"select")}
    ${field("c-m","Message",'full name="message" placeholder="Tell us what you are looking for"',"textarea")}
    <input class="hp" name="website" tabindex="-1" autocomplete="off" aria-hidden="true">
    <div class="full"><button class="btn btn-wa btn-lg btn-block" type="submit">${WA}<span>Send enquiry on WhatsApp</span></button><div class="form-msg" role="status"></div></div>
  </form></div></div></section>`);

page("privacy.html","privacy",`Privacy Policy | ${NAME}`,`How ${NAME} handles the details you share through this website.`,
`${pageHero({crumb:"Privacy policy", title:"Privacy <em>policy</em>", text:"How we handle the details you share through this website."})}
<section><div class="wrap prose" data-reveal="up">
<h2>What we collect</h2><p>When you send an enquiry, the form prepares a WhatsApp message containing the details you type — such as your name, mobile number, optional email and your message. Nothing is sent until you press Send inside WhatsApp.</p>
<h2>Saved on your device</h2><p>Your wishlist and enquiry bag are stored only in your own browser so they are still there when you come back. You can clear them at any time from the bag or wishlist panels, or by clearing your browser data.</p>
<h2>How we use it</h2><ul><li>To reply to your enquiry about products, prices and availability.</li><li>To share collection updates if you ask us to.</li></ul><p>We do not sell or rent your information.</p>
<h2>Third-party services</h2><p>Enquiries are delivered through WhatsApp, and the contact page shows a Google Maps map. Their own privacy policies apply when you use them.</p>
<h2>Contact</h2><p>For any privacy question, contact us at <a href="#" data-tel></a> or visit our showroom in Rasipuram.</p>
</div></section>`);

page("404.html","404",`Page not found | ${NAME}`,`The page you were looking for could not be found.`,
`<section class="nf"><div class="wrap" data-reveal="up"><b>404</b><h1>This page has wandered off</h1><p class="muted">The link may be old or mistyped. Let's get you back to the sarees.</p>
<div class="row"><a class="btn btn-primary" href="index.html">Back to home ${I("arrow")}</a><a class="btn btn-outline" href="products.html">Shop all products</a></div></div></section>`);


const outFile = path.join(__dirname, "..", "app", "views", "pages.json");
fs.writeFileSync(outFile, JSON.stringify(Object.fromEntries(P.map(p => [p.key, {file: p.file, title: p.title, desc: p.desc, crumb: p.crumb || null, main: p.main}])), null, 1));
console.log("Wrote", P.length, "page templates to", outFile);

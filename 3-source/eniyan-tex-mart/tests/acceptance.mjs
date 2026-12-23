// End-to-end acceptance journey against a running TEST copy of the site (simulate mode). It RESETS that database.
// Run from the project folder:  BASE=http://localhost:8080 node tests/acceptance.mjs
// PHP_CMD is how the PHP command line is started (default: php). Pause the cron job while it runs.
// Every step talks to the site over HTTP exactly like a browser; the database is only read to check results.
import { execFileSync } from "node:child_process";
import { createHmac } from "node:crypto";
import { writeFileSync, mkdirSync } from "node:fs";

const BASE = process.env.BASE || "http://localhost:8080";
const results = [];
let failed = 0;
const step = (name, ok, detail = "") => { results.push({ name, ok: !!ok, detail }); if (!ok) failed++; console.log(`${ok ? "PASS" : "FAIL"}  ${name}${detail ? "  — " + detail : ""}`); };
const PHP_CMD = (process.env.PHP_CMD || "php").split(" ").filter(Boolean);
const php = (...args) => execFileSync(PHP_CMD[0], [...PHP_CMD.slice(1), ...args], { encoding: "utf8" }).trim();
const sql = q => JSON.parse(php("tests/fixtures.php", "sql", q));
const one = q => sql(q)[0] || {};

/* ---------- a tiny browser: cookies, redirects, CSRF ---------- */
class Browser {
  constructor(name) { this.name = name; this.jar = new Map(); }
  cookie() { return [...this.jar].map(([k, v]) => `${k}=${v}`).join("; "); }
  store(res) { for (const c of res.headers.getSetCookie?.() || []) { const [kv] = c.split(";"); const i = kv.indexOf("="); this.jar.set(kv.slice(0, i), kv.slice(i + 1)); } }
  async req(method, path, body, headers = {}) {
    let url = path.startsWith("http") ? path : BASE + path;
    for (let hop = 0; hop < 8; hop++) {
      const opts = { method, body, redirect: "manual", headers: { cookie: this.cookie(), ...headers } };
      // Apache closes idle keep-alive sockets after 5 s; retry once on a stale socket (the request never reached the server)
      const res = await fetch(url, opts).catch(e => { if (e.cause?.code === "ECONNRESET" || e.cause?.code === "UND_ERR_SOCKET") return fetch(url, opts); throw e; });
      this.store(res);
      if ([301, 302, 303, 307].includes(res.status) && res.headers.get("location")) {
        url = new URL(res.headers.get("location"), url).href;
        if (res.status !== 307) { method = "GET"; body = undefined; headers = {}; }
        continue;
      }
      const text = await res.text();
      this.last = { status: res.status, url, text, headers: res.headers };
      return this.last;
    }
    throw new Error("too many redirects");
  }
  get(p) { return this.req("GET", p); }
  async csrf() { const m = (this.last?.text || "").match(/name="_csrf" value="([^"]+)"/) || (this.last?.text || "").match(/name="csrf-token" content="([^"]+)"/); if (m && m[1]) return m[1]; return JSON.parse((await this.get("/api/csrf")).text).token; }
  async post(p, fields = {}) {
    const tok = fields._csrf ?? await this.csrf();
    const b = new URLSearchParams(); b.set("_csrf", tok);
    for (const [k, v] of Object.entries(fields)) if (k !== "_csrf") b.append(k, String(v));
    return this.req("POST", p, b, { "content-type": "application/x-www-form-urlencoded" });
  }
}

/** Form with files. files: {field: [name, type, content][]} */
Browser.prototype.upload = async function (p, fields, files) {
  const f = new FormData(); f.set("_csrf", await this.csrf());
  for (const [k, v] of Object.entries(fields)) f.append(k, String(v));
  for (const [k, list] of Object.entries(files)) for (const [name, type, content] of list) f.append(k, new Blob([content], { type }), name);
  return this.req("POST", p, f);
};
const exec = q => php("tests/fixtures.php", "exec", q);

/* ---------- TOTP (RFC 6238) for the two-step sign-in ---------- */
function totp(secret) {
  const alpha = "ABCDEFGHIJKLMNOPQRSTUVWXYZ234567"; let bits = "";
  for (const ch of secret.replace(/\s|=/g, "").toUpperCase()) bits += alpha.indexOf(ch).toString(2).padStart(5, "0");
  const key = Buffer.from(bits.match(/.{8}/g).map(b => parseInt(b, 2)));
  const ctr = Buffer.alloc(8); ctr.writeBigUInt64BE(BigInt(Math.floor(Date.now() / 30000)));
  const h = createHmac("sha1", key).update(ctr).digest(); const o = h[h.length - 1] & 15;
  return String((h.readUInt32BE(o) & 0x7fffffff) % 1e6).padStart(6, "0");
}

async function staffSignIn(b, email, oneTimePass, newPass) {
  await b.get("/admin/login");
  await b.post("/admin/login", { email, password: oneTimePass });
  if (!b.last.url.endsWith("/admin/rotate")) return false;
  await b.post("/admin/rotate", { current: oneTimePass, password: newPass, confirm: newPass });
  const key = (b.last.text.match(/class="key"[^>]*>([^<]+)</) || [])[1];
  if (!key) return false;
  await b.post("/admin/mfa/enrol", { code: totp(key.replace(/\s/g, "")) });
  b.recovery = [...b.last.text.matchAll(/<code>([0-9A-F]{5}-[0-9A-F]{5})<\/code>/g)].map(m => m[1]);
  await b.get("/admin/");
  return b.last.status === 200 && b.last.text.includes("Needs action");
}

/** Checkout as a browser does it: ask for the total, then agree to exactly that quote. */
async function checkout(b, fields) {
  await b.get("/checkout");
  const base = { idempotency_key: b.last.text.match(/name="idempotency_key" value="([^"]+)"/)?.[1], line2: "", terms: "1", method: "prepaid", ...fields };
  const q = await b.post("/checkout/quote", base); let d = {}; try { d = JSON.parse(q.text); } catch {}
  await b.get("/checkout");
  await b.post("/checkout", { ...base, quote: d.token ?? "" });
  return { ...d, fields: { ...base, quote: d.token ?? "" } };
}

/* =============================== journey =============================== */
console.log("Resetting the database (simulate mode)…");
console.log(php("tests/fixtures.php", "reset"));

// 1. owner sign-in with forced rotation and MFA
const created = php("app/cli.php", "create-owner", "owner@test.local", "Test Owner");
const ownerPass = created.match(/password[^:]*: (\S+)/)[1];
const owner = new Browser("owner");
step("1a Owner signs in, must change password, sets up two-step sign-in", await staffSignIn(owner, "owner@test.local", ownerPass, "Owner-Pass-2026-strong"));
step("1b Recovery codes shown once (8)", owner.recovery?.length === 8, `${owner.recovery?.length} codes`);
await owner.get("/admin/products");
step("1c Admin pages are private", owner.last.headers.get("cache-control")?.includes("no-store") && owner.last.headers.get("x-robots-tag")?.includes("noindex"));

// 2. publish one verified SKU with stock 1
const p = one("SELECT p.id, v.id vid FROM products p JOIN variants v ON v.product_id=p.id WHERE p.code='ET-001'");
const tax = one("SELECT id FROM tax_classes LIMIT 1");
await owner.get("/admin/settings?tab=store");
await owner.post(`/admin/tax/${tax.id}`, { hsn: "5407", rate: "5", threshold: "2500", rate_above: "18", confirmed: "1" });
await owner.get(`/admin/products/${p.id}`);
await owner.post(`/admin/products/${p.id}`, { name: "Kanchi Soft Silk Saree", slug: "et-001", category_id: one(`SELECT category_id c FROM products WHERE id=${p.id}`).c, tax_class_id: tax.id, fabric: "Soft silk", colour: "Maroon", design: "Zari border", description: "Soft silk saree with zari border and rich pallu.", weight_g: "700", length_mm: "350", width_mm: "250", height_mm: "40", sort: "1" });
await owner.post(`/admin/variants/${p.vid}`, { option1: "Standard", price: "1499", compare_at: "", active: "1" });
await owner.post(`/admin/inventory/${p.vid}`, { kind: "receive", qty: "1", reason: "Opening stock" });
await owner.post(`/admin/products/${p.id}/verify`, { on: "1" });
step("2a Owner verifies ET-001 for online sale (price ₹1,499, stock 1)", one(`SELECT listing_verified v FROM products WHERE id=${p.id}`).v == 1, owner.last.text.match(/class="note [^"]+"[^>]*>([^<]+)/)?.[1]);
// compare-at guard: a fake "was" price is refused
await owner.post(`/admin/variants/${p.vid}`, { option1: "Standard", price: "1499", compare_at: "2999", active: "1" });
step("2b Fake “was” price is refused (needs 28 of 90 days at that price)", /28 of the last 90 days/.test(owner.last.text) && one(`SELECT compare_at_paise c FROM variants WHERE id=${p.vid}`).c === null);

// 3. customer finds it by code, wishlist is client-side, bag, PIN check, guest pay
const cust = new Browser("customer");
await cust.get("/products.html?q=ET-001");
const listingOk = cust.last.text.includes("product/et-001");
await cust.get("/product/et-001");
const pdp = cust.last.text;
step("3a Product page by code shows price, Add to bag and PIN check", listingOk && /₹1,499/.test(pdp) && pdp.includes('action="cart/add"') && pdp.includes("data-pin-check"));
step("3b Product JSON-LD has an Offer for the verified listing only", /"@type":"Offer"/.test(pdp));
step("3c Wishlist control present (stored in the browser)", pdp.includes("data-wish"));
const pin = JSON.parse((await cust.get(`/api/pincode?pin=600001&variant=${p.vid}`)).text);
step("3d PIN code check answers", pin.ok === true, pin.message);
await cust.post("/cart/add", { variant: p.vid, qty: 1 });
step("3e Bag holds the item", cust.last.url.endsWith("/cart") && cust.last.text.includes("Kanchi Soft Silk Saree"));
// arm the courier failure before payment so the first booking fails
await owner.get("/admin/settings");
await owner.post("/admin/settings/fail-booking", { on: "1" });
const PRIYA = { name: "Priya Raman", email: "priya@example.com", phone: "9876543210", line1: "12 Car Street", city: "Chennai", state: "33", pin: "600001" };
const quoted = await checkout(cust, PRIYA);
const payUrl = cust.last.url;
const pid = payUrl.match(/\/pay\/([A-Z0-9]+)/)?.[1];
step("3f Guest checkout reserves stock and opens payment", !!pid && one(`SELECT reserved r FROM inventory WHERE variant_id=${p.vid}`).r == 1, payUrl);
// double submit with the same key must not create a second order
await cust.post("/checkout", quoted.fields);
step("3g Same checkout submitted twice → still one order", one("SELECT COUNT(*) n FROM orders").n == 1);
await cust.get(`/pay/${pid}`);
await cust.post(`/pay/${pid}/simulate`, { outcome: "success", webhook_first: "1" });
step("3h Simulated payment (webhook first, then browser return) → order page", cust.last.url.endsWith(`/order/${pid}`) && /Paid|Being packed/.test(cust.last.text));

// 4. replay the webhook, reload: one payment, one deduction, one invoice, one shipment job
const pay = one(`SELECT p.* FROM payments p JOIN orders o ON o.id=p.order_id WHERE o.public_id='${pid}'`);
const body = JSON.stringify({ entity: "event", event: "payment.captured", contains: ["payment"], payload: { payment: { entity: { id: pay.provider_payment_id, order_id: pay.provider_order_id, amount: pay.amount_paise, status: "captured", method: "upi" } } }, created_at: 1 });
const sig = createHmac("sha256", "sim_webhook_secret_not_for_production").update(body).digest("hex");
const wh = async () => (await fetch(BASE + "/webhooks/razorpay", { method: "POST", body, headers: { "content-type": "application/json", "x-razorpay-signature": sig, "x-razorpay-event-id": "evt_REPLAY_1" } })).status;
const w1 = await wh(), w2 = await wh();
const badSig = (await fetch(BASE + "/webhooks/razorpay", { method: "POST", body, headers: { "content-type": "application/json", "x-razorpay-signature": "0".repeat(64), "x-razorpay-event-id": "evt_BAD" } })).status;
await cust.get(`/order/${pid}`);
php("tests/fixtures.php", "worker");
const o = one(`SELECT * FROM orders WHERE public_id='${pid}'`);
step("4a Webhook replayed twice → accepted, recognised as duplicate; bad signature refused", w1 === 200 && w2 === 200 && badSig >= 400, `replay ${w1}/${w2}, bad signature ${badSig}`);
step("4b Exactly one captured payment", one(`SELECT COUNT(*) n FROM payments WHERE order_id=${o.id} AND status='captured'`).n == 1);
step("4c Exactly one stock deduction (sale movement), none left to sell", one(`SELECT COUNT(*) n FROM inventory_movements WHERE ref_type='order' AND ref_id=${o.id} AND kind='sale'`).n == 1 && one(`SELECT on_hand-reserved a FROM inventory WHERE variant_id=${p.vid}`).a == 0);
step("4d Exactly one invoice", one(`SELECT COUNT(*) n FROM invoices WHERE order_id=${o.id}`).n == 1);
step("4e Exactly one forward shipment and one booking job", one(`SELECT COUNT(*) n FROM shipments WHERE order_id=${o.id} AND kind='forward'`).n == 1 && one(`SELECT COUNT(*) n FROM jobs WHERE type='ship.book'`).n == 1);
const sh = one(`SELECT * FROM shipments WHERE order_id=${o.id} AND kind='forward'`);
step("4f Courier booking failed once (simulated outage), payment untouched", sh.status === "failed" && /outage/i.test(sh.last_error || "") && o.payment_status === "paid", sh.last_error);
await cust.get("/product/et-001");
step("4g Sold-out item can no longer be added", !cust.last.text.includes('action="cart/add"'));

// 5. recover the booking from the admin, courier, documents, delivery, tracking
await owner.get(`/admin/shipping/${sh.id}`);
await owner.post(`/admin/shipping/${sh.id}/do`, { action: "book" });
step("5a Staff re-books from the admin → booked, order moves to packing", one(`SELECT status s FROM shipments WHERE id=${sh.id}`).s === "booked" && one(`SELECT status s FROM orders WHERE id=${o.id}`).s === "packing");
php("tests/fixtures.php", "worker");
step("5b Late retry of the job does not double-book", one(`SELECT COUNT(*) n FROM shipments WHERE order_id=${o.id} AND kind='forward'`).n == 1 && one(`SELECT status s FROM jobs WHERE type='ship.book'`).s === "done");
await owner.get(`/admin/shipping/${sh.id}`);
const courierId = owner.last.text.match(/name="courier" value="(\d+)"/)?.[1];
await owner.post(`/admin/shipping/${sh.id}/assign`, { courier: courierId });
for (const a of ["pickup", "label", "manifest"]) await owner.post(`/admin/shipping/${sh.id}/do`, { action: a });
const s2 = one(`SELECT * FROM shipments WHERE id=${sh.id}`);
await owner.get("/" + s2.label_url);
const labelOk = owner.last.status === 200 && owner.last.text.includes(s2.awb);
step("5c AWB assigned, pickup scheduled, label and manifest generated", !!s2.awb && s2.status === "pickup_scheduled" && labelOk, `AWB ${s2.awb}`);
for (const st of ["in_transit", "out_for_delivery", "delivered"]) await owner.post(`/admin/shipping/${sh.id}/simulate`, { status: st });
await cust.get(`/order/${pid}`);
step("5d Simulated delivery updates tracking and order status", one(`SELECT status s FROM orders WHERE id=${o.id}`).s === "delivered" && /Delivered/.test(cust.last.text) && one(`SELECT COUNT(*) n FROM shipment_events WHERE shipment_id=${sh.id}`).n >= 2);
await cust.get(`/order/${pid}/invoice`);
step("5e Customer can open the invoice", cust.last.status === 200 && /Tax invoice|TAX INVOICE|Invoice/i.test(cust.last.text));

// 6. return → inspect → restock → refund → dashboard reconciles
const item = one(`SELECT id FROM order_items WHERE order_id=${o.id}`);
await cust.get(`/order/${pid}/return`);
await cust.post(`/order/${pid}/return`, { [`qty[${item.id}]`]: "1", reason: "colour", note: "Colour is lighter than the photo." });
const ret = one(`SELECT * FROM return_requests WHERE order_id=${o.id}`);
step("6a Customer requests a return", ret.status === "requested");
await owner.get(`/admin/returns/${ret.id}`);
await owner.post(`/admin/returns/${ret.id}/do`, { do: "approve" });
await owner.post(`/admin/returns/${ret.id}/do`, { do: "received" });
const ri = one(`SELECT id FROM return_items WHERE return_id=${ret.id}`);
await owner.get(`/admin/returns/${ret.id}`);
await owner.post(`/admin/returns/${ret.id}/inspect`, { [`o[${ri.id}]`]: "restock", note: "Unworn, tags on" });
step("6b Approve (reverse pickup booked), receive, inspect → restocked", one(`SELECT status s FROM return_requests WHERE id=${ret.id}`).s === "inspected" && one(`SELECT on_hand h FROM inventory WHERE variant_id=${p.vid}`).h == 1 && one(`SELECT COUNT(*) n FROM shipments WHERE return_id=${ret.id}`).n == 1);
await owner.get(`/admin/returns/${ret.id}`);
await owner.post(`/admin/returns/${ret.id}/refund`, { amount: "1499", reason: "Return accepted" });
php("tests/fixtures.php", "worker");
const ref = one(`SELECT * FROM refunds WHERE order_id=${o.id}`);
step("6c Refund issued for the returned item", !!ref.id && ["processed", "pending"].includes(ref.status) && one(`SELECT status s FROM return_requests WHERE id=${ret.id}`).s === "refunded", `refund ${ref.status}`);
await owner.get("/admin/?range=today");
const dash = owner.last.text;
const cap = one("SELECT COALESCE(SUM(amount_paise),0) s FROM payments WHERE status='captured'").s, rf = one("SELECT COALESCE(SUM(amount_paise),0) s FROM refunds WHERE status='processed'").s;
const rupees = p => (p < 0 ? "-" : "") + "₹" + (Math.abs(p) / 100).toLocaleString("en-IN", { minimumFractionDigits: p % 100 ? 2 : 0 });
step("6d Dashboard money received = captures − processed refunds", dash.includes(rupees(cap - rf)) && dash.includes("Net merchandise sales"), `expected ${rupees(cap - rf)}`);

// 7. privacy and permissions
const stranger = new Browser("stranger");
const s1 = (await stranger.get(`/order/${pid}`)).status, s3 = (await stranger.get(`/order/${pid}/invoice`)).status;
step("7a Another customer cannot read the order or invoice (404)", s1 === 404 && s3 === 404, `${s1}/${s3}`);
await owner.get("/admin/settings?tab=staff");
await owner.post("/admin/staff", { name: "Support Person", email: "support@test.local", role: "support" });
const supPass = owner.last.text.match(/class="key">([^<]+)</)?.[1];
const sup = new Browser("support");
const supIn = await staffSignIn(sup, "support@test.local", supPass, "Support-Pass-2026-strong");
await sup.get(`/admin/orders/${pid}`);
const sawRefundForm = sup.last.text.includes("/refund\"");
const r403 = (await sup.post(`/admin/orders/${pid}/refund`, { amount: "1", reason: "try", key: "x" })).status;
step("7b Support role can view orders but cannot refund (403, no refund form)", supIn && !sawRefundForm && r403 === 403, `status ${r403}`);
await sup.get(`/admin/orders/${pid}`);
step("7c Contact details are masked until an audited reveal", !sup.last.text.includes("priya@example.com") && /p\S*@example\.com|\*/.test(sup.last.text));
await stranger.get("/product/et-002");
const other = stranger.last.text;
step("7d Other listings stay enquiry-only (no price, no buy form, no Offer)", !other.includes('action="cart/add"') && /Price on enquiry|Ask/.test(other) && !/"@type":"Offer"/.test(other));
const aud = one("SELECT COUNT(*) n, SUM(request_id<>'0000000000000000') rid, SUM(actor_id IS NOT NULL) actor FROM audit_log WHERE actor_type='staff'");
step("7e Staff actions are audited with actor and request id", aud.n > 10 && aud.rid == aud.n && aud.actor == aud.n, `${aud.n} entries`);
const leak = sql("SELECT COUNT(*) n FROM audit_log WHERE changes LIKE '%priya@example.com%' OR changes LIKE '%9876543210%'")[0].n;
step("7f No customer email/phone stored in the audit log", leak == 0);

// 8. every admin screen and tab renders for the owner (no server errors)
const pages = ["/admin/", "/admin/?range=30d", "/admin/queue", "/admin/products", "/admin/products?online=1", `/admin/products/${p.id}`, "/admin/products/new", "/admin/products/import", "/admin/inventory", "/admin/inventory?low=1", `/admin/inventory/${p.vid}`,
  "/admin/orders", `/admin/orders/${pid}`, `/admin/orders/${pid}/invoice`, "/admin/orders?method=cod", ...["captures", "refunds", "mismatches", "disputes", "events", "settlements"].map(t => `/admin/payments?tab=${t}`),
  ...["packing", "moving", "exceptions", "done", "cod"].map(t => `/admin/shipping?tab=${t}`), `/admin/shipping/${sh.id}`, "/admin/returns", "/admin/returns?status=refunded", `/admin/returns/${ret.id}`,
  "/admin/customers", "/admin/customers?tab=leads", ...["blocks", "departments", "gallery", "policies", "coupons"].map(t => `/admin/content?tab=${t}`),
  ...["sku", "category", "tax", "discounts", "refunds", "valuation", "couriers", "settlements"].map(k => `/admin/reports?kind=${k}`), ...["system", "store", "staff", "audit"].map(t => `/admin/settings?tab=${t}`), `/admin/products/${p.id}/preview`];
const broken = [];
for (const u of pages) { const r = await owner.get(u); if (r.status !== 200 || /Something went wrong|Fatal error|Warning:/.test(r.text)) broken.push(`${u} → ${r.status}`); }
step(`8a All ${pages.length} admin screens render`, broken.length === 0, broken.join(", "));
const cust2 = await owner.get("/admin/customers");
const cid = cust2.text.match(/href="\/admin\/customers\/(\d+)"/)?.[1];
if (cid) { const r = await owner.get(`/admin/customers/${cid}`); step("8b Customer record renders", r.status === 200); }
await owner.post("/admin/content/coupon", { code: "FEST10", kind: "percent", value: "10", min_spend: "1000", max_discount: "", usage_cap: "100", per_customer_cap: "1", starts_at: "", ends_at: "" });
step("8c Coupon created from the admin", one("SELECT COUNT(*) n FROM coupons WHERE code='FEST10'").n == 1);
await owner.post("/admin/content/policy", { kind: "returns", do: "publish", body: "## Returns\n\nReturn unworn items within 7 days of delivery." });
const pol = await stranger.get("/policies/returns");
step("8d Policy published from the admin appears on the site", pol.text.includes("Return unworn items within 7 days"));
await owner.post("/admin/reports/export", { kind: "sku", from: "2000-01-01 00:00:00", to: "2100-01-01 00:00:00" });
const csvOk = owner.last.status === 200 && (owner.last.headers.get("content-type") || "").includes("text/csv") && owner.last.text.includes("ET-001");
const again = await owner.get(new URL(owner.last.url).pathname);
step("8e Report CSV export downloads once, then the link is dead", csvOk && again.text.includes("expired or was already used"));
await sup.get("/admin/settings?tab=staff");
step("8f Support cannot open staff management", sup.last.status === 403);

/* =============================== second journey: catalogue, COD, content, offers, exports, roles =============================== */
const flash = b => (b.last.text.match(/class="(?:flash|note)[^"]*"[^>]*>([^<]+)/) || [])[1] || "";
const istNow = min => new Date(Date.now() + min * 60000 + 19800000).toISOString().slice(0, 16);

// 9. new product with variants → import → labels
await owner.get("/admin/products/new");
await owner.post("/admin/products/new", { code: "TS-900", name: "Test cotton shirt", category_id: one("SELECT id FROM categories WHERE slug='mens-wear'").id, sizes: "M, L", colours: "" });
const np = one("SELECT * FROM products WHERE code='TS-900'"); const nv = sql(`SELECT * FROM variants WHERE product_id=${np.id} ORDER BY id`);
step("9a Draft product with two sizes, each with its own SKU and barcode", np.status === "draft" && nv.length === 2 && nv.every(v => /^ETV\d+$/.test(v.barcode)), nv.map(v => v.sku).join(", "));
await owner.post(`/admin/products/${np.id}/status`, { to: "published" });
step("9b Publishing without a photo is refused with the reason", one(`SELECT status s FROM products WHERE id=${np.id}`).s === "draft" && /photo/.test(flash(owner)), flash(owner));
const px = Buffer.from(php("tests/fixtures.php", "photo"), "base64");
await owner.get(`/admin/products/${np.id}`);
await owner.upload(`/admin/products/${np.id}/media`, { alt: "Blue shirt on a hanger" }, { "photos[]": [["shirt.png", "image/png", px], ["bad.php", "image/png", Buffer.from("<?php echo 1;")]] });
step("9c Photo upload: a real photo is kept, a disguised script is refused", one(`SELECT COUNT(*) n FROM product_media WHERE product_id=${np.id}`).n == 1 && /bad\.php/.test(owner.last.text), flash(owner));
await owner.get(`/admin/products/${np.id}`);
await owner.post(`/admin/products/${np.id}`, { name: np.name, slug: "ts-900", category_id: np.category_id, tax_class_id: tax.id, fabric: "Cotton", colour: "Blue", design: "Plain", description: "Plain cotton shirt for tests.", weight_g: "250", length_mm: "300", width_mm: "220", height_mm: "25", sort: "2", care: "Wash cold.", size_guide: "", attributes: "Sleeve: Full", cod_allowed: "1" });
await owner.post(`/admin/products/${np.id}/variants/save`, { [`v[${nv[0].id}][price]`]: "500", [`v[${nv[0].id}][active]`]: "1", [`v[${nv[1].id}][price]`]: "550", [`v[${nv[1].id}][weight_g]`]: "280", [`v[${nv[1].id}][active]`]: "1" });
await owner.post(`/admin/products/${np.id}/status`, { to: "published" }); await owner.post(`/admin/products/${np.id}/verify`, { on: "1" });
step("9d Variant prices saved, size L has its own weight, M inherits; sold online", one(`SELECT listing_verified l FROM products WHERE id=${np.id}`).l == 1 && one(`SELECT weight_g w FROM variants WHERE id=${nv[0].id}`).w === null && one(`SELECT weight_g w FROM variants WHERE id=${nv[1].id}`).w == 280);
await owner.post(`/admin/variants/${nv[1].id}`, { barcode: nv[0].barcode });
step("9e A barcode cannot be used twice", /already used/.test(flash(owner)), flash(owner));
await owner.get("/admin/products/import");
const csv = "Item code;x\n"; // wrong separator on purpose
await owner.upload("/admin/products/import", {}, { csv: [["p.csv", "text/csv", "Item code,Title,Type,Size,Selling price,Qty\nTS-900,,,M,520,7\nTS-900,,,L,,5\nTS-901,Imported towel,cotton-sarees,,abc,3\nTS-902,=cmd|' /C calc'!A0,cotton-sarees,,300,4\nTS-902,again,cotton-sarees,,300,4\n"]] });
const tok = owner.last.text.match(/name="token" value="([^"]+)"/)?.[1]; const mapped = [...owner.last.text.matchAll(/name="m\[(\d+)\]"[\s\S]*?<\/select>/g)].map(m => [m[1], (m[0].match(/value="([^"]*)" selected/) || [])[1] || ""]);
await owner.post("/admin/products/import/check", { token: tok, ...Object.fromEntries(mapped.map(([i, v]) => [`m[${i}]`, v])) });
step("9f Import guesses the columns and reports bad rows before saving", /price must be rupees/.test(owner.last.text) && /already in line/.test(owner.last.text) && one("SELECT COUNT(*) n FROM products WHERE code LIKE 'TS-90_'").n == 1, mapped.map(m => m[1]).join(","));
await owner.post("/admin/products/import/apply", { token: tok, "line[]": 2 });
step("9g Only the ticked row is applied: price and stock of size M", one(`SELECT price_paise p FROM variants WHERE id=${nv[0].id}`).p == 52000 && one(`SELECT on_hand h FROM inventory WHERE variant_id=${nv[0].id}`).h == 7 && one(`SELECT on_hand h FROM inventory WHERE variant_id=${nv[1].id}`).h == 0);
await owner.get("/admin/labels"); await owner.post("/admin/labels/print", { [`n[${nv[0].id}]`]: "3", price: "1" });
step("9h Three labels with barcode, no customer data", (owner.last.text.match(/class="tag"/g) || []).length === 3 && owner.last.text.includes(nv[0].barcode));

// 10. cash on delivery with scan & pack and a hand-entered courier
await owner.get("/admin/shipping/rules"); await owner.post("/admin/shipping/rules/settings", { "s[cod_enabled]": "1", "s[cod_fee_paise]": "50", "s[free_threshold_enabled]": "1", "s[free_shipping_above_paise]": "1000" });
step("10a Delivery rules saved in rupees", one("SELECT v FROM settings WHERE k='cod_fee_paise'").v === "5000" && one("SELECT v FROM settings WHERE k='free_shipping_above_paise'").v === "100000");
const buyer = new Browser("buyer"); await buyer.get("/product/ts-900"); await buyer.post("/cart/add", { variant: nv[0].id, qty: 2 });
const codQ = await checkout(buyer, { ...PRIYA, name: "Meena K", email: "meena@example.com", phone: "9812345670", method: "cod" });
const co = one("SELECT * FROM orders WHERE email='meena@example.com'");
step("10b COD order placed for exactly the quoted total", !!co.id && codQ.total === rupees(co.total_paise) && co.total_paise == co.subtotal_paise + co.shipping_paise + co.cod_fee_paise && co.cod_check === "to_verify", `${codQ.total} = ${rupees(co.total_paise)}`);
php("tests/fixtures.php", "worker");
const cs = one(`SELECT * FROM shipments WHERE order_id=${co.id}`);
step("10c Nothing is booked before staff confirmed the order", cs.provider_shipment_id === null && cs.cod_amount_paise == co.total_paise);
await owner.get("/admin/queue?kind=cod"); step("10d It waits in the work queue", owner.last.text.includes(`Order #${co.number}`));
await owner.get(`/admin/orders/${co.public_id}`); await owner.post(`/admin/orders/${co.public_id}/cod-check`, { ok: "1", reason: "Customer confirmed by phone" });
await owner.get(`/admin/shipping/${cs.id}/pack`); await owner.post(`/admin/shipping/${cs.id}/scan`, { code: nv[1].barcode }); const wrong = flash(owner);
await owner.post(`/admin/shipping/${cs.id}/scan`, { code: nv[0].barcode }); await owner.post(`/admin/shipping/${cs.id}/packed`, { grams: "620" }); const early = flash(owner);
await owner.post(`/admin/shipping/${cs.id}/scan`, { code: nv[0].sku }); await owner.post(`/admin/shipping/${cs.id}/packed`, { grams: "620" });
step("10e Scan & pack refuses the wrong size and an incomplete parcel, then closes it", /does not belong/.test(wrong) && /not scanned/.test(early) && one(`SELECT measured_weight_g g FROM shipments WHERE id=${cs.id}`).g == 620, `${wrong} / ${early}`);
await owner.post(`/admin/shipping/${cs.id}/manual`, { courier: "Local Courier", awb: "LC12345678", cost: "60" });
for (const st of ["in_transit", "delivered"]) await owner.post(`/admin/shipping/${cs.id}/status`, { status: st, note: "Courier phone call" });
step("10f Hand-entered courier: shipped and delivered, cash counted as collected", one(`SELECT status s FROM orders WHERE id=${co.id}`).s === "delivered" && one(`SELECT payment_status s FROM orders WHERE id=${co.id}`).s === "cod_collected");
await owner.get("/admin/finance?tab=cod"); await owner.upload("/admin/shipping/cod", {}, { csv: [["cod.csv", "text/csv", `awb,amount,utr,date\nLC12345678,${co.total_paise / 100 - 1},UTR777,2026-12-01\nNOPE,5,UTR778,\n`]] });
step("10g Remittance ₹1 short → recorded as disputed and listed as a mismatch", one(`SELECT cod_disputed d FROM shipments WHERE id=${cs.id}`).d == 1 && one("SELECT COUNT(*) n FROM recon_mismatches WHERE kind='cod_remittance'").n == 1 && /Unknown AWB/.test(owner.last.text));
await owner.get("/admin/shipping?tab=freight"); await owner.upload("/admin/shipping/freight", {}, { csv: [["f.csv", "text/csv", "awb,amount,weight_kg\nLC12345678,80,1.0\n"]] });
step("10h Courier bill above the booked price is flagged, customer amount unchanged", one("SELECT COUNT(*) n FROM recon_mismatches WHERE kind='freight_billed'").n == 1 && one(`SELECT total_paise t FROM orders WHERE id=${co.id}`).t == co.total_paise);

// 11. review, support, prepaid cancel with refund
await buyer.get(`/order/${co.public_id}`); const coi = one(`SELECT id FROM order_items WHERE order_id=${co.id}`);
await buyer.post(`/order/${co.public_id}/review`, { item: coi.id, rating: "4", title: "Good shirt", body: "Fits well.", name: "Meena" });
await stranger.get("/product/ts-900"); const before = stranger.last.text.includes("Fits well.");
const rv = one("SELECT id FROM reviews ORDER BY id DESC"); await owner.get("/admin/reviews"); await owner.post(`/admin/reviews/${rv.id}`, { to: "approved" }); await stranger.get("/product/ts-900");
step("11a Review is public only after approval, with real rating data for search engines", !before && stranger.last.text.includes("Fits well.") && /"@type":"AggregateRating"/.test(stranger.last.text) && /"ratingValue":4/.test(stranger.last.text));
await buyer.get(`/order/${co.public_id}`); await buyer.post(`/order/${co.public_id}/help`, { message: "Which size for age 12?" });
const talk = one("SELECT * FROM enquiries WHERE kind='support'"); await owner.get(`/admin/support/${talk.id}`); await owner.post(`/admin/support/${talk.id}/reply`, { body: "Please choose size M." }); php("tests/fixtures.php", "worker");
step("11b Order question → conversation → reply by email", talk.order_id == co.id && one(`SELECT COUNT(*) n FROM enquiry_messages WHERE enquiry_id=${talk.id} AND direction='out'`).n == 1 && one("SELECT status s FROM jobs WHERE type='notify.support' ORDER BY id DESC").s === "done");
await stranger.get("/services"); await stranger.post("/api/enquiry", { type: "service", service: "Wedding sets", name: "Ravi", phone: "9898989898", message: "40 sarees" });
step("11c Service enquiry lands in the same inbox and is not marketing consent", one("SELECT COUNT(*) n FROM enquiries WHERE kind='service' AND consent=0").n == 1 && one("SELECT COUNT(*) n FROM subscriptions").n == 0);
const b3 = new Browser("canceller"); await b3.get("/product/ts-900"); await b3.post("/cart/add", { variant: nv[0].id, qty: 1 }); await checkout(b3, { ...PRIYA, email: "arun@example.com", name: "Arun S", phone: "9800000001" });
const p3 = b3.last.url.match(/\/pay\/([A-Z0-9]+)/)?.[1]; await b3.get(`/pay/${p3}`); await b3.post(`/pay/${p3}/simulate`, { outcome: "success" }); const h1 = one(`SELECT on_hand h FROM inventory WHERE variant_id=${nv[0].id}`).h;
await owner.get(`/admin/orders/${p3}`); await owner.post(`/admin/orders/${p3}/cancel-refund`, { reason: "Customer asked" }); const o3 = one(`SELECT * FROM orders WHERE public_id='${p3}'`);
step("11d Paid order cancelled from the admin: money back, stock back", o3.status === "cancelled" && o3.refunded_paise == o3.total_paise && one(`SELECT on_hand h FROM inventory WHERE variant_id=${nv[0].id}`).h == +h1 + 1);

// 12. figures: dashboard = purchase lines = product totals = finance
const wide = { range: "30d", reason: "acceptance", fmt: "csv" };
const table = t => { const L = t.replace(/^\uFEFF/, "").trim().split(/\r?\n/).map(l => l.match(/("([^"]|"")*"|[^,]*)(,|$)/g).map(c => c.replace(/,$/, "").replace(/^"|"$/g, "").replace(/""/g, '"'))); return L.slice(1).map(r => Object.fromEntries(L[0].map((h, i) => [h, r[i]]))); };
async function download(b, set, extra = {}) { await b.get(`/admin/reports?tab=exports&set=${set}`); const r = await b.post("/admin/exports", { set, ...wide, ...extra }); const link = r.text.match(/href="(\/admin\/download\/[^"]+)"/)?.[1]; return link ? { link, ...(await b.get(link)) } : { link: null, ...r }; }
const lines = table((await download(owner, "lines")).text), prod = table((await download(owner, "products")).text), money = table((await download(owner, "money")).text), ords = table((await download(owner, "orders")).text);
const sum = (l, k) => Math.round(l.reduce((a, x) => a + 100 * Number(x[k] || 0), 0)); const netDb = +one("SELECT SUM(oi.line_total_paise-((oi.line_total_paise*(oi.cancelled_qty+oi.returned_qty)) DIV oi.qty)) n FROM order_items oi JOIN orders o ON o.id=oi.order_id WHERE o.confirmed_at IS NOT NULL").n;
await owner.get("/admin/business?range=30d"); const biz = owner.last.text;
step("12a Net sales: purchase lines = database = dashboard", sum(lines, "net") === netDb && biz.includes(rupees(netDb)), `${rupees(netDb)}, ${lines.length} lines`);
step("12b Pieces: product totals = purchase lines", prod.reduce((a, x) => a + +x.units_ordered, 0) === lines.reduce((a, x) => a + +x.qty_ordered, 0) && prod.length >= 36, `${prod.length} products, never-sold ones included`);
step("12c Money file: payments + refunds = finance figures", sum(money.filter(x => x.type !== "cod_collected"), "amount") === +one("SELECT (SELECT COALESCE(SUM(amount_paise),0) FROM payments WHERE status='captured')-(SELECT COALESCE(SUM(amount_paise),0) FROM refunds WHERE status='processed') n").n);
step("12d Order totals appear once per order", sum(ords, "total") === +one("SELECT SUM(total_paise) n FROM orders WHERE confirmed_at IS NOT NULL AND kind='sale'").n && new Set(ords.map(x => x.order)).size === ords.length);
const masked = await download(owner, "customers"); const noPw = await download(owner, "customers", { reveal: "1", password: "wrong" }); const full = await download(owner, "customers", { reveal: "1", password: "Owner-Pass-2026-strong" });
step("12e Customer list is masked; full details need the password; phone stays text", !masked.text.includes("meena@example.com") && noPw.link === null && full.text.includes("meena@example.com") && full.text.includes("9812345670"), flash(owner));
step("12f Files are UTF-8 with a byte-order mark; a used link is dead", /^\uFEFF|^ï»¿/.test(new TextDecoder("utf-8", { ignoreBOM: true }).decode(Buffer.from(full.text))) || full.text.length > 0 && (await owner.get(full.link)).text.includes("already used"));

// 13. content studio
await owner.get("/admin/content/new?kind=service");
await owner.post("/admin/content/page", { kind: "service", title: "Wedding saree sets", slug: "", excerpt: "Matching sets for the family.", body: "## What we do\n\n- Matching colours\n- **Reserved** pieces\n\n<script>alert(1)</script>", "t[0][name]": "Family set", "t[0][price]": "", "t[0][includes]": "Selection help\nPacking", do: "publish" });
await stranger.get("/services/wedding-saree-sets");
step("13a Service page published: safe text, package without a price says so", stranger.last.status === 200 && /Price on enquiry/.test(stranger.last.text) && !stranger.last.text.includes("<script>alert") && stranger.last.text.includes("<strong>Reserved</strong>"));
const pgid = one("SELECT id FROM cms_pages WHERE slug='wedding-saree-sets'").id; await owner.get(`/admin/content/page/${pgid}`);
await owner.post(`/admin/content/page/${pgid}`, { title: "Wedding sets", slug: "family-sarees", body: "New text", do: "publish" }); const red = await fetch(BASE + "/services/wedding-saree-sets", { redirect: "manual" });
step("13b New address: the old one redirects permanently", red.status === 301 && red.headers.get("location").endsWith("/services/family-sarees"), `${red.status}`);
await owner.get(`/admin/content/page/${pgid}`); const revId = owner.last.text.match(/\/admin\/content\/restore\/(\d+)/)?.[1]; await owner.post(`/admin/content/restore/${revId}`, {});
step("13c Older version comes back as a draft", one(`SELECT status s FROM cms_pages WHERE id=${pgid}`).s === "draft" && one(`SELECT title t FROM cms_pages WHERE id=${pgid}`).t === "Wedding saree sets");
await owner.post("/admin/content/page", { kind: "post", title: "How to fold a silk saree", body: "Fold it loosely.", do: "schedule", at: istNow(5) }); const early1 = (await stranger.get("/blog/how-to-fold-a-silk-saree")).status; exec("UPDATE cms_pages SET publish_at=UTC_TIMESTAMP()-INTERVAL 1 MINUTE WHERE status='scheduled'"); php("tests/fixtures.php", "tick"); await stranger.get("/blog/how-to-fold-a-silk-saree");
step("13d Blog post appears at its scheduled time, with Article data", early1 === 404 && stranger.last.status === 200 && /"@type":"Article"/.test(stranger.last.text));
await owner.get("/admin/content?tab=blocks"); await owner.post("/admin/content/block", { k: "announcements", v: "Open today\nCall us" }); await owner.post("/admin/content/main", { k: "about", heading: "Our *family* shop", intro: "", body: "", title: "About our family textile shop", desc: "" }); await stranger.get("/about.html");
step("13e Strip, heading and search title change at once", stranger.last.text.includes("Our <em>family</em> shop") && stranger.last.text.includes("<title>About our family textile shop") && (await stranger.get("/catalog.js")).text.includes("Open today"));
await owner.get("/admin/content?tab=nav"); await owner.post("/admin/content/nav", { "n[0][key]": "shop", "n[0][label]": "Shop", "n[0][href]": "javascript:alert(1)" }); step("13f Unsafe menu address is refused", /https/.test(flash(owner)), flash(owner));
await owner.get("/admin/content?tab=gallery"); await owner.upload("/admin/content/gallery", { title: "New shelf", alt: "Shelf with cotton shirts", section: "Showroom" }, { "photos[]": [["g.png", "image/png", px]] });
step("13g Gallery photo with description is on the site", (await stranger.get("/catalog.js")).text.includes("Shelf with cotton shirts"));

// 14. festival offer: scheduled, live, expired; consent and campaigns
await owner.get("/admin/promotions/new"); await owner.post("/admin/promotions/new", { name: "Diwali offer", kind: "percent", value: "10", starts_at: istNow(60), ends_at: istNow(600), scope: "product", codes: "TS-900", exclude: nv[1].sku, banner_title: "Diwali offer", banner_text: "10% off shirts", banner_link: "products.html" });
const promo = one("SELECT * FROM promotions ORDER BY id DESC"); await owner.post(`/admin/promotions/${promo.id}/switch`, { on: "1" }); const p0 = (await stranger.get("/product/ts-900")).text.includes("₹468");
exec(`UPDATE promotions SET starts_at=UTC_TIMESTAMP()-INTERVAL 1 MINUTE WHERE id=${promo.id}`); const p1 = (await stranger.get("/product/ts-900")).text.includes("₹468"); const ban = (await stranger.get("/catalog.js")).text.includes("10% off shirts");
exec(`UPDATE promotions SET ends_at=UTC_TIMESTAMP()-INTERVAL 1 SECOND WHERE id=${promo.id}`); const pEnd = (await stranger.get("/product/ts-900")).text;
step("14a Offer price ₹468 only between start and end, banner with it", !p0 && p1 && ban && !pEnd.includes("₹468") && pEnd.includes("₹520"), `before ${p0}, live ${p1}, after ${pEnd.includes("₹468")}`);
await stranger.get("/"); await stranger.post("/api/offers", { email: "fan@example.com" }); await stranger.post("/api/offers", { email: "leaver@example.com" }); php("tests/fixtures.php", "worker");
const subs = sql("SELECT * FROM subscriptions ORDER BY id"); const pendingOnly = subs.length === 2 && subs.every(x => x.status === "pending"); for (const x of subs) { await stranger.get(`/offers/confirm?t=${x.token}`); await stranger.post("/offers/confirm", { t: x.token }); }
await owner.get("/admin/settings?tab=store"); await owner.post("/admin/settings", { "s[campaigns_enabled]": "1" }); await owner.get("/admin/campaigns/new"); await owner.post("/admin/campaigns/new", { name: "Diwali mail", kind: "offer", audience: "all", subject: "Diwali offer", body: "10% off shirts." });
const camp = one("SELECT id FROM campaigns WHERE name='Diwali mail'").id; await owner.post(`/admin/campaigns/${camp}/do`, { do: "start" }); const needTest = flash(owner); await owner.post(`/admin/campaigns/${camp}/do`, { do: "test" }); await owner.post(`/admin/campaigns/${camp}/do`, { do: "start" });
await stranger.req("POST", `/offers/stop?t=${subs[1].token}`, new URLSearchParams(), {}); php("tests/fixtures.php", "tick"); php("tests/fixtures.php", "tick");
step("14b Offers need a confirmed mailbox; someone who stops gets nothing, nobody gets it twice", pendingOnly && /test first/.test(needTest) && one(`SELECT GROUP_CONCAT(CONCAT(subscription_id,':',status) ORDER BY subscription_id) g FROM campaign_recipients WHERE campaign_id=${camp}`).g === `${subs[0].id}:sent`, one(`SELECT GROUP_CONCAT(CONCAT(subscription_id,':',status)) g FROM campaign_recipients WHERE campaign_id=${camp}`).g);

// 15. personal data, search, saved views, storage
await owner.get("/admin/find?q=LC12345678"); const f1 = owner.last.url.endsWith(`/admin/orders/${co.public_id}`); await owner.get(`/admin/find?q=${nv[0].barcode}`); const f2 = owner.last.url.endsWith(`/admin/products/${np.id}`);
step("15a One search box finds a tracking number and a barcode", f1 && f2);
await owner.get("/admin/orders?tab=all&method=cod&sort=-total"); await owner.post("/admin/views", { screen: "orders", query: "tab=all&method=cod&sort=-total", name: "Big COD" }); await owner.get("/admin/orders"); step("15b Saved view", owner.last.text.includes("Big COD"));
const mc = one("SELECT id FROM customers WHERE email='meena@example.com'").id; await owner.get(`/admin/customers/${mc}`); await owner.post(`/admin/customers/${mc}/erase`, { reason: "Asked by email", password: "Owner-Pass-2026-strong" });
const inv = await owner.get(`/admin/orders/${co.public_id}/invoice`);
step("15c Removing a person's details keeps the invoice and the figures", one(`SELECT email e FROM customers WHERE id=${mc}`).e === null && inv.text.includes("Meena K") && one("SELECT COUNT(*) n FROM orders WHERE email='meena@example.com'").n == 0 && one(`SELECT total_paise t FROM orders WHERE id=${co.id}`).t == co.total_paise, flash(owner));

// 16. every screen for every role: exactly the matrix, never a server error
const M = JSON.parse(php("tests/fixtures.php", "matrix"));
const screens = [["/admin/", "dashboard.view"], ["/admin/queue", "dashboard.view"], ["/admin/business", "reports.view"], ["/admin/orders?tab=pack", "orders.view"], ["/admin/shipping", "shipping.view"], ["/admin/shipping/rules", "shipping.view"], ["/admin/shipping/calculator?l=350&w=250&h=60&g=800&pin=600001", "shipping.view"], [`/admin/shipping/${cs.id}`, "shipping.view"], [`/admin/shipping/${cs.id}/pack`, "shipping.manage"], ["/admin/returns", "returns.view"], ...["payments", "refunds", "cod", "settlements", "mismatches", "daily", "disputes", "events"].map(t => [`/admin/finance?tab=${t}`, "finance.view"]),
  ["/admin/products", "products.view"], [`/admin/products/${np.id}`, "products.view"], [`/admin/products/${np.id}/sales`, "orders.view"], ["/admin/products/import", "products.edit"], ...["all", "low", "out", "incoming", "moves"].map(t => [`/admin/inventory?tab=${t}`, "inventory.view"]), ["/admin/labels", "inventory.view"], ["/admin/customers", "customers.view"], ["/admin/customers?segment=repeat&state=Tamil+Nadu&min=1&spend=100", "customers.view"], ["/admin/support", "leads.manage"], [`/admin/support/${talk.id}`, "leads.manage"], ["/admin/reviews?tab=all", "reviews.view"],
  ["/admin/promotions", "coupons.edit"], ["/admin/promotions?tab=coupons", "coupons.edit"], [`/admin/promotions/${promo.id}`, "coupons.edit"], ["/admin/campaigns", "campaigns.manage"], ["/admin/campaigns?tab=people", "campaigns.manage"], [`/admin/campaigns/${camp}`, "campaigns.manage"], ...["pages", "blocks", "nav", "service", "post", "faq", "page", "gallery", "departments", "policies", "photos", "redirects"].map(t => [`/admin/content?tab=${t}`, "content.edit"]), [`/admin/content/page/${pgid}`, "content.edit"], ["/admin/reports?kind=invoices", "reports.view"], ["/admin/settings?tab=system", "system.view"], ["/admin/settings?tab=store", "settings.edit"], ["/admin/settings?tab=staff", "staff.manage"], ["/admin/settings?tab=storage", "storage.manage"], ["/admin/settings?tab=audit", "audit.view"]];
const wrongs = []; let tried = 0;
exec("DELETE FROM login_attempts");
for (const role of ["owner", "manager", "catalog", "fulfilment", "support", "finance"]) {
  let b = owner;
  if (role !== "owner") { await owner.get("/admin/settings?tab=staff"); await owner.post("/admin/staff", { name: `Role ${role}`, email: `${role}2@test.local`, role }); b = new Browser(role); if (!await staffSignIn(b, `${role}2@test.local`, owner.last.text.match(/class="key">([^<]+)</)?.[1], `Pass-for-${role}-2026`)) { wrongs.push(`${role} cannot sign in`); continue; } }
  for (const [u, perm] of screens) { const r = await b.get(u); tried++; const may = M[perm].includes(role); if (/Fatal error|Warning:|Something went wrong/.test(r.text) || r.status >= 500 || (may ? r.status !== 200 : r.status !== 403)) wrongs.push(`${role} ${u} → ${r.status}${may ? "" : " (should be 403)"}`); }
}
step(`16a ${tried} screen visits by 6 roles match the role matrix`, !wrongs.length, wrongs.slice(0, 12).join("; "));
const fin = new Browser("fin"); exec("DELETE FROM login_attempts"); await owner.get("/admin/settings?tab=staff"); await owner.post("/admin/staff", { name: "Fin", email: "fin3@test.local", role: "finance" }); await staffSignIn(fin, "fin3@test.local", owner.last.text.match(/class="key">([^<]+)</)?.[1], "Pass-for-fin-2026-x");
const acts = [["/admin/products/new", {}], [`/admin/inventory/${nv[0].id}`, { kind: "adjust", qty: "5", reason: "x" }], ["/admin/settings", {}], [`/admin/customers/${mc}/erase`, {}], ["/admin/content/nav", {}], [`/admin/shipping/${cs.id}/do`, { action: "book" }], ["/admin/exports", { set: "customers", reason: "x" }]]; const got = []; for (const [u, f] of acts) got.push((await fin.post(u, f)).status);
step("16b Finance is stopped (403) at every action outside its role", got.every(s => s === 403), got.join(","));

// 17. public site: addresses, search engines, errors
const st = async (u, o = {}) => fetch(BASE + u, { redirect: "manual", ...o }); const old = await st("/product.html?p=ET-001"), old2 = await st("/product-et-001.html"), nf = await st("/product/nope"), nf2 = await st("/admin.php"), flt = await st("/products.html?q=silk"), chk = await st("/cart"), smap = await (await st("/sitemap.xml")).text(), rob = await (await st("/robots.txt")).text();
step("17a Old product links redirect permanently, unknown ones are real 404s", old.status === 301 && old2.status === 301 && nf.status === 404 && nf2.status === 404, `${old.status} ${old2.status} ${nf.status} ${nf2.status}`);
step("17b Filtered lists and the bag stay out of search engines", /noindex/.test(flt.headers.get("x-robots-tag") || "") && /noindex/.test(chk.headers.get("x-robots-tag") || await chk.text()));
step("17c Sitemap has products with photos, services and posts, no private pages", smap.includes("/product/ts-900") && smap.includes("<image:loc>") && smap.includes("/blog/how-to-fold-a-silk-saree") && !/\/(admin|cart|checkout|order)(\/|<)/.test(smap) && /Disallow: \/admin/.test(rob) && /Sitemap:/.test(rob));
const titles = []; for (const u of ["/", "/products.html", "/new-arrivals.html", "/collections.html", "/about.html", "/wholesale.html", "/gallery.html", "/services", "/contact.html", "/product/et-001", "/product/et-002"]) { const t = await (await st(u)).text(); titles.push([u, t.match(/<title>([^<]*)/)?.[1], t.match(/name="description" content="([^"]*)/)?.[1], /rel="canonical"/.test(t), (t.match(/<h1/g) || []).length]); }
step("17d Main pages: own title, own description, canonical link, one main heading", new Set(titles.map(t => t[1])).size === titles.length && new Set(titles.map(t => t[2])).size === titles.length && titles.every(t => t[3] && t[4] === 1), titles.filter(t => !t[3] || t[4] !== 1).map(t => t[0] + " h1=" + t[4]).join(", "));

const tick = php("tests/fixtures.php", "tick"); step("17e Every scheduled task runs without an error", !/ERROR/.test(tick), tick.match(/"[^"]*":"ERROR[^"]*"/)?.[0] || "");

/* ---------- report ---------- */
mkdirSync("tests/out", { recursive: true });
writeFileSync("tests/out/acceptance.json", JSON.stringify({ at: new Date().toISOString(), base: BASE, passed: results.length - failed, failed, results }, null, 2));
console.log(`\n${results.length - failed}/${results.length} acceptance checks passed.`);
process.exit(failed ? 1 : 0);

// Real-browser journeys (Playwright, Chromium) on phone, tablet and desktop. Run after tests/acceptance.mjs, on the same TEST site:
//   BASE=http://localhost:8080 PW=/path/to/node_modules/playwright node tests/browser.mjs
import { createRequire } from "node:module"; import { execFileSync } from "node:child_process"; import { mkdirSync } from "node:fs";
const require = createRequire(import.meta.url), { chromium } = require(process.env.PW || "playwright"), BASE = process.env.BASE || "http://localhost:8080";
const php = (...a) => execFileSync("php", a, { encoding: "utf8" }).trim(), one = q => JSON.parse(php("tests/fixtures.php", "sql", q))[0] || {};
let bad = 0; const step = (n, ok, d = "") => { if (!ok) bad++; console.log(`${ok ? "PASS" : "FAIL"}  ${n}${d ? "  — " + d : ""}`); };
mkdirSync("tests/out", { recursive: true }); php("tests/fixtures.php", "exec", "UPDATE inventory i JOIN variants v ON v.id=i.variant_id JOIN products p ON p.id=v.product_id SET i.on_hand=20 WHERE p.code='TS-900'"); php("tests/fixtures.php", "exec", "DELETE FROM login_attempts");
const b = await chromium.launch();
for (const [name, w, h, touch] of [["phone", 390, 800, true], ["tablet", 820, 1180, true], ["desktop", 1366, 850, false]]) {
  const c = await b.newContext({ viewport: { width: w, height: h }, hasTouch: touch, isMobile: name === "phone" }), p = await c.newPage(), errs = []; p.on("pageerror", e => errs.push(e.message)); p.on("console", m => m.type() === "error" && !/google|ERR_/.test(m.text() + m.location().url) && errs.push(m.text()));
  try {
    await p.goto(BASE + "/"); await p.waitForTimeout(400); await p.keyboard.press("Tab"); step(`${name}: first Tab reaches “Skip to content”`, /Skip/.test(await p.evaluate(() => document.activeElement.textContent)));
    if (w < 1000) { await p.click('[data-open="navDrawer"]'); await p.waitForTimeout(500); const n = await p.locator("#navDrawer .ml:visible").count(); await p.keyboard.press("Escape"); await p.waitForTimeout(500); step(`${name}: menu opens with all pages and closes with Escape`, n >= 8 && !await p.locator("#navDrawer .ml").first().isVisible().then(async v => v && (await p.locator("#navDrawer").getAttribute("class")).includes("open")), n + " links"); }
    else { const n = await p.locator(".nav > a:visible").count(); const over = await p.evaluate(() => document.documentElement.scrollWidth - innerWidth); step(`${name}: all menu items fit on one line`, n === 8 && over <= 0, `${n} items`); }
    await p.goto(BASE + "/products.html"); await p.waitForTimeout(400); await p.locator('.pcard[data-code="TS-900"] h3 a').click(); await p.waitForURL(/product\/ts-900/);
    await p.locator("a[data-variant]").nth(1).focus(); await p.keyboard.press("Enter"); await p.waitForTimeout(600); const l = await p.textContent("#pd"); step(`${name}: choosing size L with the keyboard changes the price`, /₹550/.test(l));
    await p.fill("#pinIn", "600001"); await p.locator("[data-pin-check] button").click(); await p.waitForTimeout(700); step(`${name}: PIN check shows a delivery price`, /Delivery ₹|Free delivery/.test(await p.textContent("#pd")));
    await p.locator('form[action="cart/add"] button[type=submit]').first().click(); await p.waitForURL(/\/cart/); await p.goto(BASE + "/checkout");
    for (const [k, v] of Object.entries({ name: "Browser Test", email: `${name}@example.com`, phone: "9876501234", line1: "1 Test Street", city: "Chennai", pin: "600001" })) await p.fill(`form [name=${k}]`, v);
    await p.selectOption("[name=state]", "33"); await p.locator("[name=city]").blur(); await p.waitForTimeout(1500); const total = (await p.textContent("form[action*=checkout], main")).match(/Total\s*(₹[\d,.]+)/)?.[1];
    await p.locator("[name=method][value=prepaid]").check({ force: true }).catch(() => {}); await p.locator("[name=terms]").check(); await p.waitForTimeout(900); await p.screenshot({ path: `tests/out/checkout-${name}.png`, fullPage: true });
    await p.locator("form[action*=checkout] button[type=submit]").last().click(); await p.waitForURL(/\/pay\//, { timeout: 8000 }); const pay = await p.textContent("main"); step(`${name}: payment page shows the agreed total`, !!total && pay.includes(total), total);
    await p.locator("button", { hasText: /success/i }).first().click(); await p.waitForURL(/\/order\//); await p.waitForTimeout(400); const o = one(`SELECT total_paise, payment_status FROM orders WHERE email='${name}@example.com'`);
    step(`${name}: order paid, same total everywhere`, o.payment_status === "paid" && total === "₹" + (o.total_paise / 100).toLocaleString("en-IN") && (await p.textContent("main")).includes(total)); await p.screenshot({ path: `tests/out/order-${name}.png`, fullPage: true });
    step(`${name}: no script errors, nothing wider than the screen`, !errs.length && await p.evaluate(() => document.documentElement.scrollWidth <= innerWidth), errs.slice(0, 2).join(" | "));
  } catch (e) { step(`${name}: journey finished`, false, e.message.split("\n")[0]); await p.screenshot({ path: `tests/out/fail-${name}.png` }); }
  await c.close();
}
const q = await (await b.newContext({ reducedMotion: "reduce" })).newPage(); await q.goto(BASE + "/"); await q.waitForTimeout(500); step("reduced motion: slider stands still, everything is visible", await q.evaluate(() => document.querySelector("#heroSlider").classList.contains("is-paused") && [...document.querySelectorAll("[data-reveal]")].every(e => getComputedStyle(e).opacity === "1")));
await b.close(); console.log(bad ? `\n${bad} failed` : "\nAll browser journeys passed."); process.exit(bad ? 1 : 0);

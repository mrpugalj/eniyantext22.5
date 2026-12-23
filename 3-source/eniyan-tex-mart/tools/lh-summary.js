// Summarise Lighthouse JSON files and save each run's final mobile screenshot.
// node tools/lh-summary.js docs/lighthouse docs/screenshots
const fs = require("fs"), path = require("path");
const [dir = "docs/lighthouse", shots = "docs/screenshots"] = process.argv.slice(2);
const rows = [];
for (const f of fs.readdirSync(dir).filter(f => f.endsWith(".json"))) {
  const r = JSON.parse(fs.readFileSync(path.join(dir, f), "utf8")), a = r.audits, c = r.categories, name = f.replace(".json", "");
  const s = x => (c[x] ? Math.round(c[x].score * 100) : "—");
  rows.push({ page: name, url: r.finalDisplayedUrl, perf: s("performance"), a11y: s("accessibility"), bp: s("best-practices"), seo: s("seo"),
    fcp: a["first-contentful-paint"].displayValue, lcp: a["largest-contentful-paint"].displayValue, tbt: a["total-blocking-time"].displayValue, cls: a["cumulative-layout-shift"].displayValue,
    failing: Object.values(a).filter(x => x.score === 0 && ["accessibility", "seo", "best-practices"].some(k => c[k]?.auditRefs.some(ref => ref.id === x.id))).map(x => x.id) });
  const img = a["final-screenshot"]?.details?.data;
  if (img) fs.writeFileSync(path.join(shots, `${name}-mobile.jpg`), Buffer.from(img.split(",")[1], "base64"));
}
console.log(JSON.stringify(rows, null, 1));

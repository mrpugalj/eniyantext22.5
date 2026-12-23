/* Builds the static preview for Vercel into .preview-dist/.
   Pages come from preview/ (one product.html serves every product via /product/<code>),
   assets come from public/assets (shared with the PHP shop, so nothing is stored twice).
   Every ?v= on an asset link is replaced with a hash of the file, so browsers never use a stale copy.
   Usage: node tools/build-preview.js */
const fs = require("fs"), path = require("path"), crypto = require("crypto");
const root = path.join(__dirname, ".."), out = path.join(root, ".preview-dist");
const skip = new Set(["admin.css", "shop.css", "admin.js", "pay.js", "shop.js", "uploads"]); // PHP shop only

fs.rmSync(out, { recursive: true, force: true });
fs.mkdirSync(out, { recursive: true });
fs.cpSync(path.join(root, "public", "assets"), path.join(out, "assets"), {
  recursive: true, filter: (src) => !skip.has(path.basename(src)),
});
for (const f of ["favicon.ico", "site.webmanifest"]) fs.copyFileSync(path.join(root, "public", f), path.join(out, f));

const hash = {};
const version = (rel) => {
  if (!(rel in hash)) {
    const file = path.join(out, rel);
    hash[rel] = fs.existsSync(file) ? crypto.createHash("md5").update(fs.readFileSync(file)).digest("hex").slice(0, 10) : null;
  }
  return hash[rel];
};

let pages = 0;
for (const f of fs.readdirSync(path.join(root, "preview"))) {
  let text = fs.readFileSync(path.join(root, "preview", f), "utf8");
  if (f.endsWith(".html")) {
    text = text.replace(/(assets\/[\w./-]+\.(?:css|js))\?v=[\w]+/g, (m, rel) => { const v = version(rel); return v ? `${rel}?v=${v}` : m; });
    pages++;
  }
  fs.writeFileSync(path.join(out, f), text);
}
console.log(`preview built: ${pages} pages, ${Object.keys(hash).length} versioned assets -> .preview-dist/`);

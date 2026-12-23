/* Makes AVIF + WebP copies of every photo in assets/img at a few widths (originals stay as the fallback).
   Usage (from the site folder):  node _dev/optimize-images.js      then  node _dev/build-pages.js
   Output: assets/img/opt/<name>-<width>.avif|webp  and  _dev/images.json (sizes the build uses). Skips files already done. */
const fs = require("fs"), path = require("path"), sharp = require("sharp");
const ROOT = path.join(__dirname, ".."), SRC = path.join(ROOT, "assets/img"), OUT = path.join(SRC, "opt");
const WIDTHS = [360, 720, 1080];
fs.mkdirSync(OUT, { recursive: true });
(async () => {
  const manifest = {};
  for (const f of fs.readdirSync(SRC).filter(x => /\.(jpe?g|png)$/i.test(x)).sort()) {
    const file = path.join(SRC, f), base = f.replace(/\.[^.]+$/, "");
    const { width, height } = await sharp(file).metadata();
    const ws = WIDTHS.filter(w => w < width); if (!ws.length || ws[ws.length - 1] < width * 0.9) ws.push(width);
    for (const w of ws) for (const [ext, opt] of [["avif", { compression: "av1", quality: 50, effort: 4 }], ["webp", { quality: 72 }]]) {
      const out = path.join(OUT, `${base}-${w}.${ext}`);
      if (fs.existsSync(out) && fs.statSync(out).mtimeMs > fs.statSync(file).mtimeMs) continue;
      const img = sharp(file).resize({ width: w, withoutEnlargement: true });
      await (ext === "avif" ? img.heif(opt) : img.webp(opt)).toFile(out);
    }
    manifest[f] = { w: width, h: height, sizes: ws };
  }
  fs.writeFileSync(path.join(__dirname, "images.json"), JSON.stringify(manifest, null, 1));
  console.log("Optimised", Object.keys(manifest).length, "images");
})();

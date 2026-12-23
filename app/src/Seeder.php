<?php
declare(strict_types=1);
namespace App;

/* Imports the current site's catalogue (tools/catalog-seed.json, exported from the old data.js) into the database.
   Every imported listing is UNVERIFIED and has NO price: it stays enquiry-only until staff verify price, stock and parcel data.
   Produces an import report (storage/logs/import-report.md). */
final class Seeder
{
    public static function import(string $jsonFile): array
    {
        $d = json_decode((string) file_get_contents($jsonFile), true);
        if (!$d) throw new \RuntimeException('Cannot read ' . $jsonFile);
        $report = ['departments' => 0, 'categories' => 0, 'occasions' => 0, 'products' => 0, 'skipped' => [], 'warnings' => []];
        Db::tx(function () use ($d, &$report) {
            Db::run("INSERT IGNORE INTO tax_classes (code, name, hsn, rate_bp, threshold_paise, rate_above_bp, confirmed) VALUES
                ('APPAREL', 'Sarees & apparel (confirm with your CA)', '5407', 500, 250000, 1800, 0)");
            $tax = (int) Db::val("SELECT id FROM tax_classes WHERE code='APPAREL'");
            foreach ($d['DEPARTMENTS'] as $i => $x) { $report['departments'] += Db::run('INSERT IGNORE INTO departments (slug, name, sub, icon, img, sort) VALUES (?,?,?,?,?,?)', [$x['slug'], $x['name'], $x['sub'], $x['icon'], $x['img'], $i])->rowCount(); }
            foreach ($d['CATEGORIES'] as $i => $x) {
                $dep = Db::val('SELECT id FROM departments WHERE slug=?', [$x['dept']]);
                $report['categories'] += Db::run('INSERT IGNORE INTO categories (slug, department_id, name, sub, img, sort) VALUES (?,?,?,?,?,?)', [$x['slug'], $dep, $x['name'], $x['sub'], $x['img'], $i])->rowCount();
            }
            foreach ($d['OCCASIONS'] as $i => $x) $report['occasions'] += Db::run('INSERT IGNORE INTO occasions (slug, name, sub, img, sort) VALUES (?,?,?,?,?)', [$x['slug'], $x['name'], $x['sub'], $x['img'], $i])->rowCount();
            foreach ($d['PRODUCTS'] as $i => $p) {
                $slug = strtolower(preg_replace('/[^a-z0-9]+/i', '-', $p['code']));
                if (Db::val('SELECT id FROM products WHERE code=?', [$p['code']])) { $report['skipped'][] = $p['code'] . ' (already exists)'; continue; }
                $cat = Db::val('SELECT id FROM categories WHERE slug=?', [$p['cat']]);
                if (!$cat) { $report['skipped'][] = $p['code'] . ' (unknown category ' . $p['cat'] . ')'; continue; }
                if (!is_file(PUBLIC_ROOT . '/assets/img/' . $p['img'])) $report['warnings'][] = $p['code'] . ': image ' . $p['img'] . ' missing';
                $pid = Db::insert('products', ['code' => $p['code'], 'slug' => $slug, 'name' => $p['name'], 'category_id' => $cat, 'colour' => $p['colour'] ?? '', 'design' => $p['design'] ?? '',
                    'status' => 'published', 'listing_verified' => 0, 'featured' => !empty($p['featured']) ? 1 : 0, 'is_new' => !empty($p['isNew']) ? 1 : 0, 'sort' => $i, 'tax_class_id' => $tax, 'published_at' => Db::now()]);
                Db::insert('product_media', ['product_id' => $pid, 'file' => $p['img'], 'alt' => $p['name'], 'sort' => 0]);
                $vid = Db::insert('variants', ['product_id' => $pid, 'sku' => $p['code'] . '-STD', 'price_paise' => null]);
                Db::insert('inventory', ['variant_id' => $vid, 'on_hand' => 0]);
                foreach ($p['occ'] ?? [] as $o) Db::run('INSERT IGNORE INTO product_occasions (product_id, occasion_id) SELECT ?, id FROM occasions WHERE slug=?', [$pid, $o]);
                $report['products']++;
                $report['warnings'][] = $p['code'] . ': no price, stock, weight or dimensions — enquiry-only until verified';
            }
            foreach ($d['GALLERY'] as $i => $g) Db::run('INSERT INTO gallery (img, title, section, sort) SELECT ?,?,?,? FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM gallery WHERE img=? AND title=?)', [$g['img'], $g['title'], $g['section'], $i, $g['img'], $g['title']]);
            $S = $d['SETTINGS'];
            $blocks = ['hero' => $S['heroSlides'], 'festival' => $S['festival'], 'member' => $S['member'], 'announcements' => $S['announcements'], 'videos' => $d['VIDEOS'], 'range' => $d['RANGE'], 'gallery_sections' => $d['GALLERY_SECTIONS'],
                'showroom' => ['address' => $S['address'], 'hours' => $S['hours'], 'mapQuery' => $S['mapQuery'], 'instagram' => $S['instagram'], 'instagramHandle' => $S['instagramHandle'], 'facebook' => $S['facebook']]];
            foreach ($blocks as $k => $v) Db::run('INSERT IGNORE INTO content_blocks (k, v) VALUES (?, ?)', [$k, json_encode($v, JSON_UNESCAPED_UNICODE)]);
            if (!Db::val('SELECT 1 FROM policies')) {
                foreach (['privacy', 'shipping', 'returns', 'terms'] as $k) {
                    $f = APP_ROOT . "/views/policies/$k.md";
                    if (is_file($f)) Db::insert('policies', ['kind' => $k, 'version' => 1, 'body' => file_get_contents($f)]); // drafts: owner publishes after review
                }
            }
        });
        $md = "# Catalogue import report\n\nRun: " . gmdate('Y-m-d H:i') . " UTC\n\n| Item | Imported |\n|---|---|\n";
        foreach (['departments', 'categories', 'occasions', 'products'] as $k) $md .= "| $k | {$report[$k]} |\n";
        $md .= "\n## Skipped\n" . ($report['skipped'] ? '- ' . implode("\n- ", $report['skipped']) : 'None') . "\n\n## Needs merchant data\n" . ($report['warnings'] ? '- ' . implode("\n- ", $report['warnings']) : 'None') . "\n";
        @file_put_contents(BASE_ROOT . '/storage/logs/import-report.md', $md);
        return $report;
    }
}

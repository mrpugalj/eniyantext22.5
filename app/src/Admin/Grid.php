<?php
declare(strict_types=1);
namespace App\Admin;

use App\{Db, Request, Session, StaffAuth};

/* One list for every admin screen: filters in the address bar, sorting, pages, chosen columns, totals over the whole result, saved views, and a print-friendly mobile layout. */
final class Grid
{
    /**
     * @param array $o screen, path, select, from, where[], args[], filters (html), sort (default "key" or "-key"), per, empty, keep[] (extra query keys), bulk (html), id
     *   cols: key => ['l' => label, 'h' => callable|string field, 's' => sort SQL|null, 'n' => numeric?, 't' => SQL total|null, 'tf' => callable total format, 'off' => hidden by default]
     */
    public static function render(Request $r, array $o): string
    {
        $cols = $o['cols']; $q = array_filter($r->query, fn ($v) => $v !== '' && $v !== null);
        Session::set('last:' . $o['screen'], mb_substr(http_build_query(array_diff_key($q, ['page' => 1])), 0, 500));
        $want = isset($q['cols']) && is_string($q['cols']) ? array_values(array_intersect(array_keys($cols), explode(',', $q['cols']))) : [];
        $show = $want ?: array_keys(array_filter($cols, fn ($c) => empty($c['off'])));
        $sort = $r->q('sort') ?: ($o['sort'] ?? ''); $desc = str_starts_with($sort, '-'); $key = ltrim($sort, '-');
        if (empty($cols[$key]['s'])) { $sort = $o['sort']; $desc = str_starts_with($sort, '-'); $key = ltrim($sort, '-'); }
        $where = implode(' AND ', $o['where'] ?: ['1=1']); $per = in_array((int) $r->q('per'), [25, 50, 100, 200], true) ? (int) $r->q('per') : ($o['per'] ?? 50); $page = max(1, (int) $r->q('page', '1'));
        $tot = array_filter($cols, fn ($c) => !empty($c['t']));
        $agg = Db::one('SELECT COUNT(*) n' . implode('', array_map(fn ($k, $c) => ", {$c['t']} `t_$k`", array_keys($tot), $tot)) . " FROM {$o['from']} WHERE $where", $o['args']);
        $n = (int) $agg['n']; $pages = max(1, (int) ceil($n / $per)); $page = min($page, $pages);
        $rows = Db::all("SELECT {$o['select']} FROM {$o['from']} WHERE $where ORDER BY {$cols[$key]['s']} " . ($desc ? 'DESC' : 'ASC') . ", {$o['id']} DESC LIMIT $per OFFSET " . (($page - 1) * $per), $o['args']);
        if (isset($o['prep'])) $rows = $o['prep']($rows); // load what the page needs in one query, not one per row
        $url = fn (array $set) => $o['path'] . '?' . http_build_query(array_filter(array_merge($q, $set), fn ($v) => $v !== null));

        // saved views
        $me = (int) (StaffAuth::user()['id'] ?? 0); $cur = http_build_query(array_diff_key($q, ['page' => 1])); $views = '';
        foreach (Db::all('SELECT * FROM saved_views WHERE staff_id=? AND screen=? ORDER BY name', [$me, $o['screen']]) as $v) $views .= '<span class="view' . ($v['query'] === $cur ? ' on' : '') . '"><a href="' . Ui::e($o['path'] . '?' . $v['query']) . '">' . Ui::e($v['name']) . '</a>' . Ui::button('/admin/views/' . $v['id'] . '/delete', '×', [], 'x') . '</span>';
        $views .= $cur !== '' ? '<details class="saveview"><summary>Save this view</summary><form method="post" action="/admin/views" class="row">' . Ui::csrf() . '<input type="hidden" name="screen" value="' . Ui::e($o['screen']) . '"><input type="hidden" name="query" value="' . Ui::e($cur) . '"><input name="name" maxlength="60" required placeholder="Name" aria-label="Name of the view"><button class="btn sm">Save</button></form></details>' : '';
        $pick = '<details class="colpick"><summary>Columns</summary><form method="get" action="' . Ui::e($o['path']) . '" data-cols>';
        foreach (array_diff_key($q, ['cols' => 1, 'page' => 1]) as $k => $v) if (is_scalar($v)) $pick .= '<input type="hidden" name="' . Ui::e($k) . '" value="' . Ui::e($v) . '">';
        $pick .= '<input type="hidden" name="cols" value="' . Ui::e(implode(',', $show)) . '">';
        foreach ($cols as $k => $c) if (($c['l'] ?? '') !== '') $pick .= '<label><input type="checkbox" value="' . Ui::e($k) . '"' . (in_array($k, $show, true) ? ' checked' : '') . '> ' . Ui::e($c['l']) . '</label>';
        $pick .= '<button class="btn sm">Show columns</button></form></details>';

        $h = ($o['filters'] ?? '') . '<div class="gridbar"><span><b>' . number_format($n) . '</b> ' . ($n === 1 ? 'row' : 'rows') . ' · ' . Ui::ist(gmdate('Y-m-d H:i:s'), 'H:i') . '</span>' . ($cur !== '' ? '<a href="' . Ui::e($o['path'] . (isset($o['reset']) ? '?' . $o['reset'] : '')) . '">Clear filters</a>' : '') . '<span class="views">' . $views . '</span>' . (isset($o['card']) ? '<span class="viewswitch"><a href="' . Ui::e($url(['view' => null, 'page' => null])) . '"' . ($r->q('view') !== 'table' ? ' aria-current="true"' : '') . '>Cards</a><a href="' . Ui::e($url(['view' => 'table', 'page' => null])) . '"' . ($r->q('view') === 'table' ? ' aria-current="true"' : '') . '>Table</a></span>' : '') . (isset($o['card']) && $r->q('view') !== 'table' ? '' : $pick) . '</div>' . ($o['bulk'] ?? '');
        if (!$rows) return $h . '<p class="empty big">' . Ui::e($o['empty'] ?? 'Nothing matches.') . '</p>';
        // card view (photo cards) for screens that offer one; ?view=table shows the table
        if (isset($o['card']) && $r->q('view') !== 'table') return $h . '<div class="pcards">' . implode('', array_map($o['card'], $rows)) . '</div>' . Ui::pager($n, $page, $per, $o['path'] . ($q ? '?' . http_build_query(array_diff_key($q, ['page' => 1])) : ''));
        $h .= '<div class="tbl"><table class="grid"><thead><tr>';
        foreach ($show as $k) {
            $c = $cols[$k]; $num = !empty($c['n']) ? ' class="n"' : '';
            if (empty($c['s'])) { $h .= "<th scope=\"col\"$num>" . ($c['th'] ?? Ui::e($c['l'])) . '</th>'; continue; }
            $on = $k === $key; $h .= "<th scope=\"col\"$num" . ($on ? ' aria-sort="' . ($desc ? 'descending' : 'ascending') . '"' : '') . '><a href="' . Ui::e($url(['sort' => ($on && !$desc ? '-' : '') . $k, 'page' => null])) . '">' . Ui::e($c['l']) . ($on ? ($desc ? ' ↓' : ' ↑') : '') . '</a></th>';
        }
        $h .= '</tr></thead><tbody>';
        foreach ($rows as $row) {
            $h .= '<tr>';
            foreach ($show as $k) { $c = $cols[$k]; $h .= '<td data-l="' . Ui::e($c['l']) . '"' . (!empty($c['n']) ? ' class="n"' : '') . '>' . (is_callable($c['h']) && !is_string($c['h']) ? $c['h']($row) : Ui::e($row[$c['h']] ?? '')) . '</td>'; }
            $h .= '</tr>';
        }
        $h .= '</tbody>';
        if ($tot && array_intersect(array_keys($tot), $show)) { $h .= '<tfoot><tr>'; foreach ($show as $i => $k) $h .= '<td' . (!empty($cols[$k]['n']) ? ' class="n"' : '') . '>' . (isset($tot[$k]) ? '<b>' . (isset($tot[$k]['tf']) ? $tot[$k]['tf']($agg["t_$k"]) : Ui::e($agg["t_$k"])) . '</b>' : ($i === 0 ? 'All ' . number_format($n) : '')) . '</td>'; $h .= '</tr></tfoot>'; }
        return $h . '</table></div>' . Ui::pager($n, $page, $per, $o['path'] . ($q ? '?' . http_build_query(array_diff_key($q, ['page' => 1])) : ''));
    }

    /** Rupee total for a footer. */
    public static function money(): callable { return fn ($v) => Ui::m((int) $v); }

    /** @param array<string,array> $f name => ['label', type|options] in display order; hidden keys keep the tab */
    public static function filters(Request $r, string $path, array $f, array $hidden = []): string
    {
        $h = '<form class="filters" method="get" action="' . Ui::e($path) . '">';
        foreach ($hidden as $k => $v) $h .= '<input type="hidden" name="' . Ui::e($k) . '" value="' . Ui::e($v) . '">';
        foreach (['sort', 'cols', 'per'] as $k) if ($r->q($k) !== '') $h .= '<input type="hidden" name="' . $k . '" value="' . Ui::e($r->q($k)) . '">';
        foreach ($f as $k => [$l, $t]) $h .= is_array($t) ? Ui::select($k, $l, $t, $r->q($k)) : Ui::input($k, $l, $r->q($k), $t);
        return $h . '<button class="btn sm">Filter</button></form>';
    }

    /** Add "date from/to" (Indian days) on a UTC column. */
    public static function dates(Request $r, string $col, array &$w, array &$a, string $f = 'from', string $t = 'to'): void
    {
        $ist = fn (string $d, int $add) => gmdate('Y-m-d H:i:s', strtotime($d . ' UTC') - 19800 + $add);
        if (preg_match('/^\d{4}-\d{2}-\d{2}/', $r->q($f))) { $w[] = "$col >= ?"; $a[] = strlen($r->q($f)) > 10 ? $r->q($f) : $ist($r->q($f), 0); }
        if (preg_match('/^\d{4}-\d{2}-\d{2}/', $r->q($t))) { $w[] = "$col < ?"; $a[] = strlen($r->q($t)) > 10 ? $r->q($t) : $ist($r->q($t), 86400); }
    }

    public static function like(string $q): string { return '%' . addcslashes($q, '%_\\') . '%'; }
}

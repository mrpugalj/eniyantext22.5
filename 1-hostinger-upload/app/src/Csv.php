<?php
declare(strict_types=1);
namespace App;

/* CSV in and out. Cells that a spreadsheet would run as a formula (=, +, -, @, tab, CR) are prefixed with ' .
   Exports are written to private storage and handed out through a single-use, 15-minute link for the staff member who made them. */
final class Csv
{
    public static function cell(mixed $v): string
    {
        $s = (string) ($v ?? '');
        if ($s !== '' && preg_match('/^[\s\x{FEFF}]*[=+\-@\t\r|%]/u', $s) && !preg_match('/^-?\d+(\.\d+)?$/', $s)) $s = "'" . $s; // plain negative numbers stay numbers
        return '"' . str_replace('"', '""', $s) . '"';
    }

    /** Tab-separated cell: no tabs or line breaks inside, formulas neutralised. */
    public static function tsv(mixed $v): string { $s = trim(preg_replace('/[\t\r\n]+/', ' ', (string) $v)); return preg_match('/^[=+\-@|%]/', $s) && !preg_match('/^-?\d+(\.\d+)?$/', $s) ? "'" . $s : $s; }

    /** Row by row to disk: memory stays small however long the list is. @return array{link:string,rows:int} */
    public static function exportStream(string $label, array $header, iterable $rows, array $staff, string $fmt = 'csv', string $reason = ''): array
    {
        $fmt = $fmt === 'tsv' ? 'tsv' : 'csv'; $dir = BASE_ROOT . '/storage/exports'; if (!is_dir($dir)) mkdir($dir, 0700, true);
        $file = bin2hex(random_bytes(12)) . '.' . $fmt; $fh = fopen("$dir/$file", 'x'); chmod("$dir/$file", 0600);
        $line = $fmt === 'csv' ? fn (array $r) => implode(',', array_map([self::class, 'cell'], $r)) . "\r\n" : fn (array $r) => implode("\t", array_map([self::class, 'tsv'], $r)) . "\r\n";
        fwrite($fh, "\xEF\xBB\xBF" . $line($header)); $n = 0;
        foreach ($rows as $r) { fwrite($fh, $line(array_values($r))); if (++$n >= 200000) break; }
        fclose($fh);
        $token = Security::token();
        Db::insert('export_files', ['token_hash' => hash('sha256', $token), 'staff_id' => $staff['id'], 'file' => $file, 'label' => $label, 'rows_count' => $n, 'fmt' => $fmt, 'reason' => mb_substr($reason, 0, 255), 'expires_at' => gmdate('Y-m-d H:i:s', time() + 900)]);
        Audit::log('export.create', 'export', $label, ['rows' => $n, 'columns' => implode(',', $header), 'format' => $fmt], $reason);
        return ['link' => 'admin/download/' . $token, 'rows' => $n];
    }

    public static function build(array $header, iterable $rows): string
    {
        $out = "\xEF\xBB\xBF" . implode(',', array_map([self::class, 'cell'], $header)) . "\r\n";
        foreach ($rows as $r) $out .= implode(',', array_map([self::class, 'cell'], $r)) . "\r\n";
        return $out;
    }

    public static function parse(string $text): array
    {
        $text = preg_replace('/^\xEF\xBB\xBF/', '', $text);
        $fh = fopen('php://temp', 'r+'); fwrite($fh, $text); rewind($fh);
        $head = fgetcsv($fh, 0, ',', '"', '');
        if (!$head) return [];
        $head = array_map(fn ($h) => strtolower(trim((string) $h)), $head);
        if (count(array_unique($head)) !== count($head)) throw new \InvalidArgumentException('Two columns have the same name (or no name) in the first row.');
        $rows = [];
        while (($r = fgetcsv($fh, 0, ',', '"', '')) !== false) {
            if ($r === [null]) continue;
            $rows[] = array_combine($head, array_pad(array_slice($r, 0, count($head)), count($head), ''));
            if (count($rows) > 5000) throw new \InvalidArgumentException('Files are limited to 5,000 rows.');
        }
        fclose($fh);
        return $rows;
    }

    /** Save an export and return the one-time download path. Large exports require reports.export permission (checked by caller). */
    public static function export(string $label, array $header, array $rows, array $staff): string
    {
        $dir = BASE_ROOT . '/storage/exports';
        if (!is_dir($dir)) mkdir($dir, 0700, true);
        $file = bin2hex(random_bytes(12)) . '.csv';
        file_put_contents("$dir/$file", self::build($header, $rows));
        $token = Security::token();
        Db::insert('export_files', ['token_hash' => hash('sha256', $token), 'staff_id' => $staff['id'], 'file' => $file, 'label' => $label, 'rows_count' => count($rows), 'expires_at' => gmdate('Y-m-d H:i:s', time() + 900)]);
        Audit::log('export.create', 'export', $label, ['rows' => count($rows)]);
        return 'admin/download/' . $token;
    }

    public static function cleanup(): int
    {
        $n = 0;
        foreach (Db::all('SELECT * FROM export_files WHERE expires_at < UTC_TIMESTAMP() OR downloaded_at IS NOT NULL') as $f) {
            @unlink(BASE_ROOT . '/storage/exports/' . $f['file']);
            Db::run('DELETE FROM export_files WHERE id=?', [$f['id']]);
            $n++;
        }
        return $n;
    }
}

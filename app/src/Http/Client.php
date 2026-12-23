<?php
declare(strict_types=1);
namespace App\Http;

use App\Security;

/* Outbound HTTPS with timeouts, allow-listed hosts and no redirects. Tests swap in a fake via the constructor. */
class Client
{
    public function request(string $method, string $url, array $headers = [], ?string $body = null, int $timeout = 20): array
    {
        Security::assertOutbound($url);
        $ch = curl_init($url);
        $h = []; foreach ($headers as $k => $v) $h[] = "$k: $v";
        curl_setopt_array($ch, [CURLOPT_CUSTOMREQUEST => $method, CURLOPT_RETURNTRANSFER => true, CURLOPT_HTTPHEADER => $h, CURLOPT_TIMEOUT => $timeout,
            CURLOPT_CONNECTTIMEOUT => 8, CURLOPT_FOLLOWLOCATION => false, CURLOPT_PROTOCOLS => CURLPROTO_HTTPS, CURLOPT_SSL_VERIFYPEER => true]);
        if ($body !== null) curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
        $res = curl_exec($ch);
        if ($res === false) { $err = curl_error($ch); curl_close($ch); throw new \App\Payments\ProviderError('Network error: ' . $err, 0); }
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);
        return ['status' => $status, 'body' => (string) $res];
    }
}

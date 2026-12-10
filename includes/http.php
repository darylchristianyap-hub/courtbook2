<?php
// Small HTTP client used for PayMongo and the SMS provider. cURL when available (XAMPP has it), otherwise PHP streams.
// Returns [httpStatus, rawBody]; throws ApiError(502) if the server cannot be reached.
function http_send(string $method, string $url, array $headers, ?string $body, int $timeout = 20): array {
    if (function_exists('curl_init') && getenv('CB_HTTP') !== 'stream') {
        $ch = curl_init($url);
        curl_setopt_array($ch, [CURLOPT_CUSTOMREQUEST => $method, CURLOPT_RETURNTRANSFER => true, CURLOPT_HTTPHEADER => $headers, CURLOPT_TIMEOUT => $timeout, CURLOPT_CONNECTTIMEOUT => 8]);
        if ($body !== null) curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
        $raw = curl_exec($ch); $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE); curl_close($ch);
        if ($raw === false) throw new ApiError('Could not reach the remote service. Please try again.', 502);
        return [$code, (string)$raw];
    }
    $ctx = stream_context_create(['http' => ['method' => $method, 'header' => implode("\r\n", $headers), 'content' => $body ?? '', 'timeout' => $timeout, 'ignore_errors' => true]]);
    $raw = @file_get_contents($url, false, $ctx);
    if ($raw === false) throw new ApiError('Could not reach the remote service. Please try again.', 502);
    $code = 0; foreach ($http_response_header ?? [] as $h) if (preg_match('#^HTTP/\S+\s+(\d{3})#', $h, $m)) $code = (int)$m[1];
    return [$code, (string)$raw];
}

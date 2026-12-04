<?php

/**
 * Minimal AWS client: Signature V4 + Rekognition CompareFaces, so the server needs no SDK.
 * Config `aws` => ['key' => ..., 'secret' => ..., 'region' => 'ap-south-1'] (an IAM user allowed only
 * rekognition:CompareFaces). Optional 'endpoint' overrides the URL (tests).
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli' && realpath((string) ($_SERVER['SCRIPT_FILENAME'] ?? '')) === realpath(__FILE__)) {
    http_response_code(404);
    exit;
}

/** AWS Signature Version 4 Authorization header for one request. */
function cap_aws_sign(string $method, string $host, string $path, string $query, array $headers, string $body,
    string $region, string $service, string $key, string $secret, string $amzDate): string
{
    $day = substr($amzDate, 0, 8);
    $h = [];
    foreach ($headers as $k => $v) {
        $h[strtolower($k)] = trim((string) $v);
    }
    $h['host'] = $host;
    $h['x-amz-date'] = $amzDate;
    ksort($h);
    $signed = implode(';', array_keys($h));
    $canonHeaders = '';
    foreach ($h as $k => $v) {
        $canonHeaders .= "$k:$v\n";
    }
    $canon = "$method\n$path\n$query\n$canonHeaders\n$signed\n" . hash('sha256', $body);
    $scope = "$day/$region/$service/aws4_request";
    $toSign = "AWS4-HMAC-SHA256\n$amzDate\n$scope\n" . hash('sha256', $canon);
    $k = hash_hmac('sha256', 'aws4_request', hash_hmac('sha256', $service,
        hash_hmac('sha256', $region, hash_hmac('sha256', $day, "AWS4$secret", true), true), true), true);
    return "AWS4-HMAC-SHA256 Credential=$key/$scope, SignedHeaders=$signed, Signature=" . hash_hmac('sha256', $toSign, $k);
}

function cap_aws_ready(): bool
{
    $a = (array) (app_config()['aws'] ?? []);
    return ($a['key'] ?? '') !== '' && ($a['secret'] ?? '') !== '';
}

/**
 * Similarity 0–100 of the best face match between two images (0 = no match or no face in the target),
 * or null when AWS can't answer (not set up, network, no face in the source photo). Never throws.
 */
function cap_aws_compare_faces(string $sourceBytes, string $targetBytes): ?float
{
    if (!cap_aws_ready()) {
        return null;
    }
    $a = (array) app_config()['aws'];
    $region = (string) ($a['region'] ?? 'ap-south-1');
    $url = (string) ($a['endpoint'] ?? "https://rekognition.$region.amazonaws.com/");
    $host = (string) parse_url($url, PHP_URL_HOST) . (parse_url($url, PHP_URL_PORT) ? ':' . parse_url($url, PHP_URL_PORT) : '');
    $body = json_encode([
        'SourceImage' => ['Bytes' => base64_encode($sourceBytes)],
        'TargetImage' => ['Bytes' => base64_encode($targetBytes)],
        'SimilarityThreshold' => 0,
        'QualityFilter' => 'AUTO',
    ]);
    $headers = ['Content-Type' => 'application/x-amz-json-1.1', 'X-Amz-Target' => 'RekognitionService.CompareFaces'];
    $date = gmdate('Ymd\THis\Z');
    $auth = cap_aws_sign('POST', $host, '/', '', $headers, $body, $region, 'rekognition', (string) $a['key'], (string) $a['secret'], $date);
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POSTFIELDS => $body,
        CURLOPT_HTTPHEADER => ["Content-Type: {$headers['Content-Type']}", "X-Amz-Target: {$headers['X-Amz-Target']}",
            "X-Amz-Date: $date", "Authorization: $auth"],
        CURLOPT_TIMEOUT => 15,
    ]);
    $res = curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    $json = is_string($res) ? json_decode($res, true) : null;
    $GLOBALS['cap_aws_error'] = $code === 200 ? null : (is_array($json) ? (string) ($json['__type'] ?? "HTTP $code") : "HTTP $code");
    if ($code !== 200 || !is_array($json)) {
        error_log('captain aws CompareFaces failed: HTTP ' . $code . ' ' . (is_array($json) ? ($json['__type'] ?? '') : ''));
        return null;
    }
    $best = 0.0;
    foreach ((array) ($json['FaceMatches'] ?? []) as $m) {
        $best = max($best, (float) ($m['Similarity'] ?? 0));
    }
    return $best;
}

/** GET /face/check (logged-in driver): does AWS accept our key? A blank image must come back as "no face". */
function cap_face_check(): void
{
    app_require_driver();
    if (!cap_aws_ready()) {
        Response::success(['aws' => 'not_set_up']);
    }
    $blank = base64_decode('/9j/4AAQSkZJRgABAQEAYABgAAD//gA7Q1JFQVRPUjogZ2QtanBlZyB2MS4wICh1c2luZyBJSkcgSlBFRyB2ODApLCBxdWFsaXR5ID0gNTAK/9sAQwAQCwwODAoQDg0OEhEQExgoGhgWFhgxIyUdKDozPTw5Mzg3QEhcTkBEV0U3OFBtUVdfYmdoZz5NcXlwZHhcZWdj/9sAQwEREhIYFRgvGhovY0I4QmNjY2NjY2NjY2NjY2NjY2NjY2NjY2NjY2NjY2NjY2NjY2NjY2NjY2NjY2NjY2NjY2Nj/8AAEQgAIAAgAwEiAAIRAQMRAf/EAB8AAAEFAQEBAQEBAAAAAAAAAAABAgMEBQYHCAkKC//EALUQAAIBAwMCBAMFBQQEAAABfQECAwAEEQUSITFBBhNRYQcicRQygZGhCCNCscEVUtHwJDNicoIJChYXGBkaJSYnKCkqNDU2Nzg5OkNERUZHSElKU1RVVldYWVpjZGVmZ2hpanN0dXZ3eHl6g4SFhoeIiYqSk5SVlpeYmZqio6Slpqeoqaqys7S1tre4ubrCw8TFxsfIycrS09TV1tfY2drh4uPk5ebn6Onq8fLz9PX29/j5+v/EAB8BAAMBAQEBAQEBAQEAAAAAAAABAgMEBQYHCAkKC//EALURAAIBAgQEAwQHBQQEAAECdwABAgMRBAUhMQYSQVEHYXETIjKBCBRCkaGxwQkjM1LwFWJy0QoWJDThJfEXGBkaJicoKSo1Njc4OTpDREVGR0hJSlNUVVZXWFlaY2RlZmdoaWpzdHV2d3h5eoKDhIWGh4iJipKTlJWWl5iZmqKjpKWmp6ipqrKztLW2t7i5usLDxMXGx8jJytLT1NXW19jZ2uLj5OXm5+jp6vLz9PX29/j5+v/aAAwDAQACEQMRAD8A8/ooooAKKKKACiiigAooooA//9k='); // 32x32 black JPEG
    cap_aws_compare_faces($blank, $blank);
    $err = (string) ($GLOBALS['cap_aws_error'] ?? '');
    Response::success(['aws' => str_contains($err, 'InvalidParameter') ? 'ok' : ($err === '' ? 'ok' : $err)]);
}

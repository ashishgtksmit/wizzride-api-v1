<?php
// Stand-in for AWS Rekognition CompareFaces in tests: identical images match (99.5), others don't (12).
$h = getallheaders();
$ok = str_starts_with($h['Authorization'] ?? '', 'AWS4-HMAC-SHA256 Credential=TESTKEY/')
    && ($h['X-Amz-Target'] ?? '') === 'RekognitionService.CompareFaces';
$d = json_decode((string) file_get_contents('php://input'), true);
header('Content-Type: application/x-amz-json-1.1');
if (!$ok) { http_response_code(400); echo '{"__type":"BadSignature"}'; exit; }
file_put_contents(getenv('FAKE_AWS_LOG'), "call\n", FILE_APPEND);
$same = $d['SourceImage']['Bytes'] === $d['TargetImage']['Bytes'];
echo json_encode(['FaceMatches' => [['Similarity' => $same ? 99.5 : 12.0]]]);

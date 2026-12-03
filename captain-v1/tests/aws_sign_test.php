<?php
// AWS's published Signature V4 example (IAM ListUsers, docs "Signature Version 4 signing process").
require __DIR__ . '/../src/Aws.php';
$h = cap_aws_sign('GET', 'iam.amazonaws.com', '/', 'Action=ListUsers&Version=2010-05-08',
    ['Content-Type' => 'application/x-www-form-urlencoded; charset=utf-8'], '', 'us-east-1', 'iam',
    'AKIDEXAMPLE', 'wJalrXUtnFEMI/K7MDENG+bPxRfiCYEXAMPLEKEY', '20150830T123600Z');
$want = 'Signature=5d672d79c15b13162d9279b0855cfba6789a8edb4c82c400e06b5924a6f2b5d7';
if (!str_ends_with($h, $want)) { fwrite(STDERR, "FAIL: $h\n"); exit(1); }
echo "aws sign test: passed\n";

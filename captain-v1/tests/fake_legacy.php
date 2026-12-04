<?php
// Stand-in for the old getSrcDestPickDrop.php in tests. State lives in $FAKE_LEGACY_STATE (JSON).
$f = getenv('FAKE_LEGACY_STATE');
$s = json_decode((string) file_get_contents($f), true);
$d = json_decode((string) file_get_contents('php://input'), true);
$s['calls'][] = $d;
$out = 'INPUT NOT SET';
switch (strtolower($d['page'] ?? '')) {
    case 'fetchpassengerlist':
        $out = $d['driverID'] === '8637554387' ? array_values($s['rows']) : [];
        break;
    case 'updateboadringstatus':
        $s['rows'][$d['PNR']]['BOARDINGSTATUS'] = $d['status'];
        $out = 'UPDATED';
        break;
    case 'insertreviewandupdatedropstatus':
        $s['rows'][$d['PNR']]['CUSTOMERREVIEW'] = 'Y';
        $out = 'UPDATED';
        break;
    case 'applydriverleave':
        $out = str_contains((string) $d['reason'], 'overlap')
            ? ['status' => 'ERROR', 'message' => '❌ Leave request overlaps with an already approved leave.']
            : ['status' => 'SUCCESS', 'message' => '✅ Leave request submitted.'];
        break;
    case 'sendemail':
        $out = 'SENT';
        break;
}
file_put_contents($f, json_encode($s));
header('Content-Type: application/json');
echo json_encode($out);

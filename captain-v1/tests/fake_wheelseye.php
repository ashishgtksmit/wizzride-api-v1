<?php
// Stand-in for WheelsEye currentLoc in tests: returns the list stored in FAKE_WE_FILE.
header('Content-Type: application/json');
echo json_encode(['message' => 'ok', 'success' => true, 'data' => ['list' => json_decode((string) file_get_contents(getenv('FAKE_WE_FILE')), true)]]);

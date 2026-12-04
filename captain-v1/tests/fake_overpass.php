<?php
// Stand-in for the Overpass API in tests: one 250 m road at 40 km/h, plus two that must be skipped.
header('Content-Type: application/json');
$road = [['lat' => 27.3300, 'lon' => 88.6100], ['lat' => 27.33225, 'lon' => 88.6100]]; // ~250 m north
echo json_encode(['osm3s' => ['timestamp_osm_base' => '2026-12-04T06:50:27Z'], 'elements' => [
    ['tags' => ['highway' => 'trunk', 'maxspeed' => '40'], 'geometry' => $road],
    ['tags' => ['highway' => 'service', 'maxspeed' => '10'], 'geometry' => $road],
    ['tags' => ['highway' => 'primary', 'maxspeed' => '30 mph'], 'geometry' => $road],
]]);

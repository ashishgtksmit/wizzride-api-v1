<?php

declare(strict_types=1);

/**
 * Item 9: the weekly digest emailed to the resource-team lead (config digest_email) every Sunday 8 pm by bin/digest.php.
 * Only what needs a look, then safety, training and points, usage and the Wall. Read-only: it never changes data.
 */

/** [subject, html] for the week $from..$to (Y-m-d). */
function cap_digest(string $from, string $to): array
{
    $drivers = cap_point_drivers();
    $e = static fn ($v) => htmlspecialchars((string) $v, ENT_QUOTES);
    $names = [];
    $name = static function (int $id) use (&$names, $drivers, $e): string {
        if (!isset($names[$id])) {
            $d = $drivers[$id] ?? (app_query('SELECT driver_fname, driver_lname FROM driver_details WHERE driver_id = ?', 'i', [$id])[0] ?? []);
            $names[$id] = $e(trim(ucwords(strtolower(($d['driver_fname'] ?? '') . ' ' . ($d['driver_lname'] ?? ''))))) . " <small>(ID $id)</small>";
        }
        return $names[$id];
    };
    $range = [$from . ' 00:00:00', $to . ' 23:59:59'];
    $table = static function (array $head, array $rows): string {
        if ($rows === []) {
            return '<p style="color:#16A34A">Nothing this week.</p>';
        }
        $h = '<table cellpadding="6" style="border-collapse:collapse;font-size:14px"><tr style="background:#f1f3f5">';
        foreach ($head as $c) {
            $h .= "<th align=\"left\">$c</th>";
        }
        foreach ($rows as $r) {
            $h .= '<tr style="border-top:1px solid #e2e6ea"><td>' . implode('</td><td>', $r) . '</td></tr>';
        }
        return $h . '</table>';
    };

    // 1. Needs a look
    $look = [];
    foreach (app_query("SELECT driver_id, day FROM app_checklist WHERE day BETWEEN ? AND ? AND selfie_match = 'unverified' ORDER BY day", 'ss', [$from, $to]) as $r) {
        $look[] = [$e($r['day']), $name((int) $r['driver_id']), 'Selfie did not match (trip marked unverified)'];
    }
    foreach (app_query('SELECT driver_id, day, kind, reading, flag FROM app_odometer WHERE day BETWEEN ? AND ? AND flag IS NOT NULL ORDER BY day', 'ss', [$from, $to]) as $r) {
        $look[] = [$e($r['day']), $name((int) $r['driver_id']), 'Odometer ' . $e($r['kind']) . ' ' . (int) $r['reading'] . ' km: ' . $e(str_replace('_', ' ', $r['flag']))];
    }
    foreach (app_query('SELECT driver_id, day, litres, rate, amount, flag FROM app_fuel WHERE day BETWEEN ? AND ? AND flag IS NOT NULL ORDER BY day', 'ss', [$from, $to]) as $r) {
        $look[] = [$e($r['day']), $name((int) $r['driver_id']), 'Fuel receipt ' . (float) $r['litres'] . ' L × ₹' . (float) $r['rate'] . ' = ₹' . (float) $r['amount'] . ': ' . $e(str_replace('_', ' ', $r['flag']))];
    }
    foreach (app_query("SELECT driver_id, day FROM app_checklist WHERE day BETWEEN ? AND ? AND skip_reason = 'camera' ORDER BY day", 'ss', [$from, $to]) as $r) {
        $look[] = [$e($r['day']), $name((int) $r['driver_id']), 'Used the weekly camera pass (no photos that day)'];
    }
    foreach (app_query('SELECT driver_id, LEFT(created_at, 10) AS day, pnr, reason FROM app_board_no_ticket WHERE created_at BETWEEN ? AND ?', 'ss', $range) as $r) {
        $look[] = [$e($r['day']), $name((int) $r['driver_id']), 'Boarded ' . $e($r['pnr']) . ' without a ticket scan (' . $e(str_replace('_', ' ', $r['reason'])) . ')'];
    }
    usort($look, static fn ($a, $b) => strcmp($a[0], $b[0]));

    // Late pickups: per captain, longest wait = until boarded (or at the alert, if never boarded)
    $lateRows = [];
    try {
        foreach (app_query('SELECT driver_id, COUNT(*) AS n, MAX(COALESCE(TIMESTAMPDIFF(MINUTE, pickup_at, boarded_at), minutes_late)) AS worst
            FROM app_late_pickups WHERE day BETWEEN ? AND ? GROUP BY driver_id ORDER BY n DESC', 'ss', [$from, $to]) as $r) {
            $lateRows[] = [$name((int) $r['driver_id']), (int) $r['n'], (int) $r['worst'] . ' min'];
        }
    } catch (Throwable $x) {
        error_log('digest late pickups: ' . $x->getMessage()); // migration 015 not run yet
    }

    // 2. Safety: the same counts the points use (car GPS wins when the car has it)
    $facts = cap_day_facts($from, $to);
    $safe = [];
    $usage = ['drivers' => 0, 'days' => 0, 'checklist' => 0, 'km' => 0.0];
    foreach (array_intersect_key($facts, $drivers) as $id => $days) {
        $sp = $ld = 0;
        foreach ($days as $x) {
            $sp += $x['speeding'];
            $ld += $x['long_drive'];
            $usage['days']++;
            $usage['checklist'] += $x['checklist'] ? 1 : 0;
            $usage['km'] += (float) ($x['km'] ?? 0);
        }
        $usage['drivers']++;
        if ($sp + $ld > 0) {
            $safe[] = [$name($id), $sp, $ld, $sp + $ld];
        }
    }
    usort($safe, static fn ($a, $b) => $b[3] <=> $a[3]);
    $speedTotal = array_sum(array_column($safe, 1));
    $breakTotal = array_sum(array_column($safe, 2));
    $sos = [];
    foreach (app_query("SELECT driver_id, kind, happened_at, lat, lng FROM app_safety_events WHERE kind LIKE 'sos%' AND happened_at BETWEEN ? AND ? ORDER BY happened_at", 'ss', $range) as $r) {
        $map = $r['lat'] !== null ? ' <a href="https://maps.google.com/?q=' . (float) $r['lat'] . ',' . (float) $r['lng'] . '">map</a>' : '';
        $sos[] = [$e(substr($r['happened_at'], 0, 16)), $name((int) $r['driver_id']), $e(strtoupper(substr($r['kind'], 4) ?: 'sos')) . $map];
    }

    // 3. Training and points
    $blocked = $failed = [];
    $flag = (bool) ((app_config()['flags'] ?? [])['training_required'] ?? false);
    foreach ($drivers as $id => $d) {
        $rows = cap_training_rows(['driver_id' => $id]);
        $todo = [];
        foreach (cap_training_modules() as $m) {
            if (cap_training_status($rows[$m['id']] ?? null) === 'todo') {
                $todo[] = $e($m['title']['en'] ?? $m['id']);
            }
        }
        if ($todo !== []) {
            $blocked[] = [$name($id), implode(', ', $todo)];
        }
    }
    foreach (app_query('SELECT driver_id, module, attempts, last_score FROM app_training WHERE last_attempt_at BETWEEN ? AND ?
        AND (passed_at IS NULL OR passed_at < last_attempt_at)', 'ss', $range) as $r) {
        $failed[] = [$name((int) $r['driver_id']), $e($r['module']), (int) $r['attempts'], (int) $r['last_score'] . '%'];
    }
    $points = array_map(static fn ($p) => $p['total'], cap_points_week($from, $to, $drivers));
    arsort($points);
    $rank = static fn (array $ids) => array_map(static fn ($id) => [$name($id), $points[$id]], $ids);
    $ids = array_keys($points);
    $top = $rank(array_slice($ids, 0, 10));
    $bottom = count($ids) > 10 ? $rank(array_reverse(array_slice($ids, -5))) : [];

    // 4. Usage and the Wall
    $wall = app_query("SELECT SUM(kind IN ('post','alert')) AS posts, SUM(kind = 'alert') AS alerts, SUM(status = 'hidden') AS hidden,
        SUM(status = 'removed') AS removed FROM app_wall_posts WHERE created_at BETWEEN ? AND ?", 'ss', $range)[0];
    $reports = (int) app_query('SELECT COUNT(*) AS n FROM app_wall_reports WHERE created_at BETWEEN ? AND ?', 'ss', $range)[0]['n'];
    $pct = $usage['days'] > 0 ? round(100 * $usage['checklist'] / $usage['days']) : 0;

    $label = date('j M', strtotime($from)) . ' – ' . date('j M Y', strtotime($to));
    $h2 = static fn ($t) => "<h3 style=\"margin:24px 0 8px;color:#0A8FA8\">$t</h3>";
    $html = '<div style="font-family:Arial,sans-serif;color:#0B0D10;max-width:720px">'
        . "<h2 style=\"margin:0\">Captain app — weekly digest</h2><p style=\"color:#555;margin:4px 0 0\">$label · "
        . count($drivers) . ' driver(s) in the app</p>'
        . $h2('1. Needs a look (' . count($look) . ')') . $table(['Day', 'Driver', 'What'], $look)
        . $h2("2. Safety: $speedTotal speeding, $breakTotal no-break, " . count($sos) . ' SOS')
        . $table(['Driver', 'Speeding', '4 h no break', 'Total'], array_slice($safe, 0, 5))
        . (count($safe) > 5 ? '<p style="color:#555">+ ' . (count($safe) - 5) . ' more driver(s) with alerts.</p>' : '')
        . ($sos !== [] ? '<p><b>SOS</b></p>' . $table(['When', 'Driver', 'Type'], $sos) : '')
        . '<p><b>Late pickups (rider waiting ' . CAP_LATE_ALERT_MIN . '+ min)</b></p>' . $table(['Driver', 'Late pickups', 'Longest wait'], $lateRows)
        . $h2('3. Training and points')
        . '<p><b>Training not finished' . ($flag ? ' (one module a day before boarding)' : ' (not blocking: training_required is off)') . '</b></p>'
        . $table(['Driver', 'Modules left'], $blocked)
        . '<p><b>Failed quizzes this week</b></p>' . $table(['Driver', 'Module', 'Tries', 'Last score'], $failed)
        . '<p><b>Top 10 on points</b></p>' . $table(['Driver', 'Points'], $top)
        . ($bottom !== [] ? '<p><b>Bottom 5</b></p>' . $table(['Driver', 'Points'], $bottom) : '')
        . $h2('4. Usage and the Wall')
        . "<p>{$usage['drivers']} driver(s) used the app on {$usage['days']} driver-day(s), " . round($usage['km']) . " km driven. Checklist done on $pct% of those days.<br>"
        . 'Wall: ' . (int) $wall['posts'] . ' post(s) (' . (int) $wall['alerts'] . " road alert(s)), $reports report(s), "
        . (int) $wall['hidden'] . ' waiting for your decision, ' . (int) $wall['removed'] . ' removed.</p>'
        . '<p style="color:#888;font-size:12px">Sent every Sunday 8 pm by the Captain app. Reply to this email if something looks wrong.</p></div>';
    return ['Captain app weekly digest · ' . $label . ' · ' . count($look) . ' to look at', $html];
}

/** Emails the digest for the week that holds $day (default today). */
function cap_digest_send(?string $day = null): array
{
    [$from, $to] = cap_week($day ?? cap_today());
    [$subject, $html] = cap_digest($from, $to);
    cap_legacy('sendemail', [
        'message' => $html, 'subjectname' => $subject,
        'fromaddress' => 'customersupport@wizzride.com', 'fromname' => 'Wizzride Captain App',
        'toaddress' => (string) (app_config()['digest_email'] ?? 'ashish.mittal@wizzride.com'), 'toname' => 'Resource team',
        'ccaddress' => '', 'ccname' => '', 'bccaddress' => '', 'bccname' => '', 'attachmentname' => '',
    ]);
    return ['from' => $from, 'to' => $to, 'subject' => $subject];
}

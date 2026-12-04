<?php

/**
 * Item 8e: training — videos + quizzes (content in captain-v1/content/training.php; decided 2026-12-04).
 * A video counts at ≥ 90% watched (the app doesn't allow skipping ahead) and unlocks its quiz. Pass mark 80%,
 * retry 10 min after a failed try; the server marks the quiz (answers never go to the app).
 * Safety modules block boarding until passed, once config flags.training_required is on (off until the videos exist).
 * Refreshers: drivers with 3+ speeding alerts in 30 days redo hill driving + tiredness; 5+ ratings in 30 days
 * averaging under 4.3 stars redo passenger care. Refreshers remind; they never block.
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli' && realpath((string) ($_SERVER['SCRIPT_FILENAME'] ?? '')) === realpath(__FILE__)) {
    http_response_code(404);
    exit;
}

function cap_training_modules(): array
{
    static $m = null;
    return $m ??= require __DIR__ . '/../content/training.php';
}

function cap_training_module(string $id): array
{
    foreach (cap_training_modules() as $m) {
        if ($m['id'] === $id) {
            return $m;
        }
    }
    Response::error('NOT_FOUND', 'No such training module.', 404);
}

/** [module => row] for the driver. */
function cap_training_rows(array $driver): array
{
    $out = [];
    foreach (app_query('SELECT * FROM app_training WHERE driver_id = ?', 'i', [(int) $driver['driver_id']]) as $r) {
        $out[$r['module']] = $r;
    }
    return $out;
}

function cap_training_status(?array $r): string
{
    if ($r === null || $r['passed_at'] === null) {
        return 'todo';
    }
    return $r['refresh_due_at'] !== null && $r['refresh_due_at'] > $r['passed_at'] ? 'refresher' : 'done';
}

/** Gives refreshers to drivers who need them (only for modules passed over 30 days ago). */
function cap_training_assign_refreshers(array $driver, array $rows): array
{
    $id = (int) $driver['driver_id'];
    $since = cap_now()->modify('-30 days')->format('Y-m-d H:i:s');
    $need = [];
    if ((int) app_query("SELECT COUNT(*) AS n FROM app_safety_events WHERE driver_id = ? AND kind = 'speeding' AND happened_at >= ?",
        'is', [$id, $since])[0]['n'] >= 3) {
        $need['hill_driving'] = $need['fatigue_phone'] = 'speeding';
    }
    $r = app_query("SELECT COUNT(*) AS n, AVG(rcd.STAFFRATING) AS a FROM rating_comment_details rcd INNER JOIN pdf_details pd ON pd.PNR = rcd.PNR
        WHERE pd.DRIVER_CONTACT = ? AND STR_TO_DATE(pd.TRAVEL_DATE, '%m/%d/%Y') >= ?", 'ss', [cap_driver_phone($driver), substr($since, 0, 10)])[0];
    if ((int) $r['n'] >= 5 && (float) $r['a'] < 4.3) {
        $need['passenger_care'] = 'low_ratings';
    }
    foreach ($need as $module => $reason) {
        $row = $rows[$module] ?? null;
        if ($row !== null && cap_training_status($row) === 'done' && $row['passed_at'] < $since) {
            app_query('UPDATE app_training SET refresh_due_at = NOW(), refresh_reason = ?, video_pct = 0, video_done_at = NULL
                WHERE driver_id = ? AND module = ?', 'sis', [$reason, $id, $module]);
            $rows[$module] = array_merge($row, ['refresh_due_at' => cap_now()->format('Y-m-d H:i:s'), 'refresh_reason' => $reason,
                'video_pct' => 0, 'video_done_at' => null]);
        }
    }
    return $rows;
}

/** For Home and boarding: how many modules are due, and do unpassed safety modules block boarding? */
function cap_training_summary(array $driver, ?array $rows = null): array
{
    $rows ??= cap_training_rows($driver);
    $due = 0;
    $blocking = false;
    foreach (cap_training_modules() as $m) {
        $s = cap_training_status($rows[$m['id']] ?? null);
        $due += $s === 'done' ? 0 : 1;
        $blocking = $blocking || ($m['safety'] && $s === 'todo');
    }
    return ['due' => $due, 'blocking' => $blocking && (bool) ((app_config()['flags'] ?? [])['training_required'] ?? false)];
}

function cap_training_next_try(?array $r): ?string
{
    if ($r === null || $r['last_attempt_at'] === null || cap_training_status($r) === 'done' || (int) $r['last_score'] >= 80) {
        return null;
    }
    $t = (new DateTimeImmutable($r['last_attempt_at'], cap_now()->getTimezone()))->modify('+10 minutes');
    return $t > cap_now() ? $t->format('Y-m-d H:i:s') : null;
}

/** GET /training — every module with its texts in all languages (no answers) and the driver's progress. */
function cap_training(): void
{
    $driver = app_require_driver();
    $rows = cap_training_assign_refreshers($driver, cap_training_rows($driver));
    $base = rtrim((string) (app_config()['training_video_base'] ?? 'https://www.wizzride.com/app/api/captain-media/training'), '/');
    $out = [];
    foreach (cap_training_modules() as $m) {
        $r = $rows[$m['id']] ?? null;
        $out[] = [
            'id' => $m['id'], 'safety' => $m['safety'], 'title' => $m['title'],
            'video' => array_map(static fn ($f) => "$base/$f", array_filter($m['video'])),
            'quiz' => array_map(static fn ($q) => ['q' => $q['q'], 'options' => $q['options']], $m['quiz']),
            'status' => cap_training_status($r), 'refresh_reason' => $r['refresh_reason'] ?? null,
            'video_pct' => (int) ($r['video_pct'] ?? 0), 'video_done' => ($r['video_done_at'] ?? null) !== null,
            'attempts' => (int) ($r['attempts'] ?? 0), 'last_score' => $r['last_score'] ?? null, 'next_try_at' => cap_training_next_try($r),
        ];
    }
    Response::success(['modules' => $out] + cap_training_summary($driver, $rows));
}

/** POST /training/video {module, pct} — how far the driver has watched (0–100). */
function cap_training_video(): void
{
    $driver = app_require_driver();
    $b = app_json_body();
    $m = cap_training_module((string) ($b['module'] ?? ''));
    $pct = filter_var($b['pct'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => 100]]);
    if ($pct === false) {
        Response::error('INVALID_INPUT', 'Bad progress value.', 422);
    }
    app_query('INSERT INTO app_training (driver_id, module, video_pct, video_done_at) VALUES (?, ?, ?, IF(? >= 90, NOW(), NULL))
        ON DUPLICATE KEY UPDATE video_pct = GREATEST(video_pct, VALUES(video_pct)), video_done_at = COALESCE(video_done_at, VALUES(video_done_at))',
        'isii', [(int) $driver['driver_id'], $m['id'], $pct, $pct]);
    cap_training();
}

/** POST /training/quiz {module, answers: [option index per question]} — marked here; 80% passes. */
function cap_training_quiz(): void
{
    $driver = app_require_driver();
    $b = app_json_body();
    $m = cap_training_module((string) ($b['module'] ?? ''));
    $answers = $b['answers'] ?? null;
    if (!is_array($answers) || count($answers) !== count($m['quiz'])) {
        Response::error('INVALID_INPUT', 'Please answer every question.', 422);
    }
    $r = cap_training_rows($driver)[$m['id']] ?? null;
    if (($r['video_done_at'] ?? null) === null) {
        Response::error('VIDEO_FIRST', 'Watch the video first.', 409);
    }
    if (($next = cap_training_next_try($r)) !== null) {
        Response::error('TRY_LATER', 'You can try again at ' . substr($next, 11, 5) . '.', 429);
    }
    $results = [];
    foreach ($m['quiz'] as $i => $q) {
        $results[] = isset($answers[$i]) && (int) $answers[$i] === $q['answer'] && is_int($answers[$i]);
    }
    $score = (int) round(100 * count(array_filter($results)) / count($results));
    $passed = $score >= 80;
    $firstTry = $passed && (int) $r['attempts'] === 0 && $r['passed_at'] === null ? 1 : 0;
    app_query('UPDATE app_training SET attempts = attempts + 1, last_attempt_at = NOW(), last_score = ?,
        passed_at = IF(?, NOW(), passed_at), first_try = IF(?, ?, 0) WHERE driver_id = ? AND module = ?',
        'iiiiis', [$score, $passed ? 1 : 0, $passed ? 1 : 0, $firstTry, (int) $driver['driver_id'], $m['id']]);
    Response::success(['score' => $score, 'passed' => $passed, 'results' => $results, 'points' => $passed ? ($firstTry ? 20 : 10) : 0]);
}

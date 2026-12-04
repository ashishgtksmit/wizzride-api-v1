<?php

/**
 * Item 7: the captains' Wall. Drivers post at once; road alerts expire after 6 h; 2 reports hide a post and
 * email the moderator signed one-tap Keep / Remove links (config wall_secret, wall_moderator_email). No login.
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli' && realpath((string) ($_SERVER['SCRIPT_FILENAME'] ?? '')) === realpath(__FILE__)) {
    http_response_code(404);
    exit;
}

const CAP_WALL_ALERT_HOURS = 6;
const CAP_WALL_POSTS_PER_DAY = 10;
const CAP_WALL_REPORTS_TO_HIDE = 2;

/** GET /wall — live posts, pinned first, then newest (50). */
function cap_wall(): void
{
    $driver = app_require_driver();
    $me = (int) $driver['driver_id'];
    $rows = app_query("SELECT p.id, p.driver_id, p.kind, p.text, p.pinned, p.created_at, p.expires_at, d.driver_fname, d.driver_lname,
            (SELECT COUNT(*) FROM app_wall_likes l WHERE l.post_id = p.id) AS likes,
            EXISTS(SELECT 1 FROM app_wall_likes l WHERE l.post_id = p.id AND l.driver_id = ?) AS liked,
            EXISTS(SELECT 1 FROM app_wall_reports r WHERE r.post_id = p.id AND r.driver_id = ?) AS reported
        FROM app_wall_posts p LEFT JOIN driver_details d ON d.driver_id = p.driver_id AND p.driver_id > 0
        WHERE p.status = 'live' AND (p.expires_at IS NULL OR p.expires_at > NOW())
        ORDER BY p.pinned DESC, p.created_at DESC LIMIT 50", 'ii', [$me, $me]);
    Response::success(['posts' => array_map(static function (array $r) use ($me): array {
        $first = ucfirst(strtolower(trim((string) $r['driver_fname'])));
        $last = trim((string) $r['driver_lname']);
        $hq = (int) $r['driver_id'] === 0;
        return [
            'id' => (int) $r['id'], 'kind' => $r['kind'], 'text' => $r['text'], 'pinned' => (bool) $r['pinned'],
            'author' => $hq ? 'Wizzride HQ' : (trim($first . ($last !== '' ? ' ' . strtoupper($last[0]) . '.' : '')) ?: 'Captain'),
            'initials' => $hq ? 'HQ' : strtoupper(substr($first, 0, 1) . substr($last, 0, 1)),
            'mine' => (int) $r['driver_id'] === $me, 'likes' => (int) $r['likes'], 'liked' => (bool) $r['liked'], 'reported' => (bool) $r['reported'],
            'created_at' => $r['created_at'], 'expires_at' => $r['expires_at'],
        ];
    }, $rows)]);
}

/** A post the driver can act on (live), or a 404. */
function cap_wall_post(int $id): array
{
    $p = app_query("SELECT * FROM app_wall_posts WHERE id = ? AND status = 'live'", 'i', [$id])[0] ?? null;
    if ($p === null) {
        Response::error('POST_GONE', 'This post is no longer on the Wall.', 404);
    }
    return $p;
}

/** POST /wall {kind: post|alert, text} */
function cap_wall_create(): void
{
    $driver = app_require_driver();
    $b = app_json_body();
    $kind = (string) ($b['kind'] ?? 'post');
    // phone numbers never go on the Wall (same rule as the rest of the app)
    $text = preg_replace_callback('/\+?\d[\d -]{8,}\d/', fn ($m) => strlen(preg_replace('/\D/', '', $m[0])) >= 10 ? '[number hidden]' : $m[0],
        trim(preg_replace('/[\x00-\x09\x0B-\x1F\x7F]/u', '', (string) ($b['text'] ?? ''))));
    if (!in_array($kind, ['post', 'alert'], true) || mb_strlen($text) < 3 || mb_strlen($text) > 500) {
        Response::error('INVALID_INPUT', 'Write 3 to 500 characters.', 422);
    }
    $today = (int) app_query('SELECT COUNT(*) AS n FROM app_wall_posts WHERE driver_id = ? AND created_at >= CURDATE()', 'i', [(int) $driver['driver_id']])[0]['n'];
    if ($today >= CAP_WALL_POSTS_PER_DAY) {
        Response::error('TOO_MANY_POSTS', 'You can post 10 times a day.', 429);
    }
    app_query('INSERT INTO app_wall_posts (driver_id, kind, text, created_at, expires_at) VALUES (?, ?, ?, NOW(), '
        . ($kind === 'alert' ? 'NOW() + INTERVAL ' . CAP_WALL_ALERT_HOURS . ' HOUR' : 'NULL') . ')', 'iss', [(int) $driver['driver_id'], $kind, $text]);
    cap_wall();
}

/** POST /wall/like {id} — toggles the driver's like. */
function cap_wall_like(): void
{
    $driver = app_require_driver();
    $p = cap_wall_post((int) (app_json_body()['id'] ?? 0));
    $args = [(int) $p['id'], (int) $driver['driver_id']];
    if (app_query('SELECT 1 AS x FROM app_wall_likes WHERE post_id = ? AND driver_id = ?', 'ii', $args) === []) {
        app_query('INSERT IGNORE INTO app_wall_likes (post_id, driver_id) VALUES (?, ?)', 'ii', $args);
    } else {
        app_query('DELETE FROM app_wall_likes WHERE post_id = ? AND driver_id = ?', 'ii', $args);
    }
    cap_wall();
}

/** POST /wall/delete {id} — a driver removes their own post. */
function cap_wall_delete(): void
{
    $driver = app_require_driver();
    $p = cap_wall_post((int) (app_json_body()['id'] ?? 0));
    if ((int) $p['driver_id'] !== (int) $driver['driver_id']) {
        Response::error('NOT_YOURS', 'You can only delete your own posts.', 403);
    }
    app_query("UPDATE app_wall_posts SET status = 'removed' WHERE id = ?", 'i', [(int) $p['id']]);
    cap_wall();
}

function cap_wall_sig(int $id, string $action): string
{
    return hash_hmac('sha256', "wall:$id:$action", (string) (app_config()['wall_secret'] ?? ''));
}

/** POST /wall/report {id} — 2 different reports hide the post and email the moderator. */
function cap_wall_report(): void
{
    $driver = app_require_driver();
    $p = cap_wall_post((int) (app_json_body()['id'] ?? 0));
    if ((int) $p['driver_id'] === 0 || (int) $p['driver_id'] === (int) $driver['driver_id']) {
        Response::error('CANNOT_REPORT', 'This post cannot be reported.', 422);
    }
    app_query('INSERT IGNORE INTO app_wall_reports (post_id, driver_id, created_at) VALUES (?, ?, NOW())', 'ii', [(int) $p['id'], (int) $driver['driver_id']]);
    $n = (int) app_query('SELECT COUNT(*) AS n FROM app_wall_reports WHERE post_id = ?', 'i', [(int) $p['id']])[0]['n'];
    if ($n >= CAP_WALL_REPORTS_TO_HIDE) {
        app_query("UPDATE app_wall_posts SET status = 'hidden' WHERE id = ? AND status = 'live'", 'i', [(int) $p['id']]);
        cap_wall_notify($p, $n);
    }
    cap_wall();
}

function cap_wall_notify(array $p, int $reports): void
{
    $base = (string) (app_config()['captain_api_url'] ?? 'https://www.wizzride.com/app/api/captain-v1');
    $link = fn (string $a) => "$base/wall/moderate?id={$p['id']}&action=$a&sig=" . cap_wall_sig((int) $p['id'], $a);
    $author = app_query('SELECT driver_fname, driver_lname FROM driver_details WHERE driver_id = ?', 'i', [(int) $p['driver_id']])[0] ?? [];
    $e = static fn ($v) => htmlspecialchars((string) $v, ENT_QUOTES);
    try {
        cap_legacy('sendemail', [
            'message' => "A Wall post was reported by $reports captains and is hidden until you decide.<br><br>"
                . '<b>' . $e(trim(($author['driver_fname'] ?? '') . ' ' . ($author['driver_lname'] ?? ''))) . " (ID {$p['driver_id']}), {$p['created_at']}:</b><br>"
                . '<blockquote>' . nl2br($e($p['text'])) . '</blockquote>'
                . '<a href="' . $e($link('keep')) . '">Keep it on the Wall</a> &nbsp;·&nbsp; <a href="' . $e($link('remove')) . '">Remove it</a>'
                . '<br><br>Wizzride Captain App',
            'subjectname' => 'Wall post reported — keep or remove?',
            'fromaddress' => 'customersupport@wizzride.com', 'fromname' => 'Wizzride Captain App',
            'toaddress' => (string) (app_config()['wall_moderator_email'] ?? 'ashish.mittal@wizzride.com'), 'toname' => 'Wall moderator',
            'ccaddress' => '', 'ccname' => '', 'bccaddress' => '', 'bccname' => '', 'attachmentname' => '',
        ]);
    } catch (Throwable $ex) {
        error_log('captain wall notify failed: ' . $ex->getMessage()); // the post stays hidden either way
    }
}

/** GET /wall/moderate?id&action&sig — the email's one-tap link (no login; the signature is the permission). */
function cap_wall_moderate(): void
{
    $id = (int) ($_GET['id'] ?? 0);
    $action = (string) ($_GET['action'] ?? '');
    $ok = (app_config()['wall_secret'] ?? '') !== '' && in_array($action, ['keep', 'remove'], true)
        && hash_equals(cap_wall_sig($id, $action), (string) ($_GET['sig'] ?? ''));
    $msg = 'This link is not valid.';
    if ($ok) {
        $p = app_query('SELECT status FROM app_wall_posts WHERE id = ?', 'i', [$id])[0] ?? null;
        if ($p === null || $p['status'] !== 'hidden') {
            $msg = 'Already decided — nothing changed.';
        } else {
            app_query('UPDATE app_wall_posts SET status = ? WHERE id = ?', 'si', [$action === 'keep' ? 'live' : 'removed', $id]);
            if ($action === 'keep') {
                app_query('DELETE FROM app_wall_reports WHERE post_id = ?', 'i', [$id]); // it needs 2 new reports to hide again
            }
            $msg = $action === 'keep' ? 'Done — the post is back on the Wall.' : 'Done — the post is removed.';
        }
    }
    http_response_code($ok ? 200 : 403);
    header('Content-Type: text/html; charset=utf-8');
    echo '<!doctype html><meta name="viewport" content="width=device-width"><title>Wizzride Wall</title>'
        . '<p style="font:18px system-ui;margin:40px;text-align:center">' . htmlspecialchars($msg) . '</p>';
    exit;
}

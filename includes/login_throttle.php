<?php

/**
 * ログインの試行回数の制限（総当たり攻撃への対策）
 *
 * - 「ログインID × IPアドレス」の組で、15分以内に5回失敗したら、しばらくログインできない
 * - 同じIPアドレスからは、ログインIDを変えても、15分以内に20回失敗したらログインできない
 *   （1台から多数のログインIDを試す攻撃への備え）
 * - 失敗だけを login_attempts に記録する。成功したら、そのIDとIPの失敗の記録を消す
 */

const LOGIN_LOCK_MINUTES           = 15;   // 数える時間（分）
const LOGIN_MAX_FAILURES_ID_IP     = 5;    // ログインID × IPアドレスの組で、許す失敗の回数
const LOGIN_MAX_FAILURES_IP        = 20;   // IPアドレスだけで、許す失敗の回数
const LOGIN_ATTEMPTS_KEEP_HOURS    = 24;   // 失敗の記録を残しておく時間（調べたいときのために少し長めに）
const LOGIN_ID_MAX_LENGTH          = 50;   // users.login_id と同じ長さ

/**
 * 利用者の IP アドレスを返す
 * 本番（Render）は中継の後ろで動くので、REMOTE_ADDR には中継の IP が入る。
 * TRUST_PROXY=true のときだけ、Cloudflare が付ける True-Client-IP を使う
 * （X-Forwarded-For は利用者が自分で書けるので使わない）
 */
function client_ip(): string
{
    if (getenv('TRUST_PROXY') === 'true') {
        $ip = $_SERVER['HTTP_TRUE_CLIENT_IP'] ?? '';
        if (filter_var($ip, FILTER_VALIDATE_IP) !== false) {
            return $ip;
        }
    }
    return $_SERVER['REMOTE_ADDR'] ?? '';
}

/**
 * 記録に使うログインIDにする（表の列より長い入力は切る）
 */
function throttle_login_id(string $loginId): string
{
    return mb_substr($loginId, 0, LOGIN_ID_MAX_LENGTH);
}

/**
 * 今、このログインIDとIPアドレスからのログインを止めているか
 */
function login_is_locked(PDO $pdo, string $loginId, string $ip): bool
{
    $stmt = $pdo->prepare(
        'SELECT
           (SELECT COUNT(*) FROM login_attempts
             WHERE login_id = ? AND ip_address = ?
               AND attempted_at > NOW() - INTERVAL ? MINUTE) AS id_ip_failures,
           (SELECT COUNT(*) FROM login_attempts
             WHERE ip_address = ?
               AND attempted_at > NOW() - INTERVAL ? MINUTE) AS ip_failures'
    );
    $stmt->execute([$loginId, $ip, LOGIN_LOCK_MINUTES, $ip, LOGIN_LOCK_MINUTES]);
    $row = $stmt->fetch();

    return (int)$row['id_ip_failures'] >= LOGIN_MAX_FAILURES_ID_IP
        || (int)$row['ip_failures']    >= LOGIN_MAX_FAILURES_IP;
}

/**
 * ログインの失敗を記録する（ついでに、古い記録を消す）
 */
function record_login_failure(PDO $pdo, string $loginId, string $ip): void
{
    $pdo->prepare('INSERT INTO login_attempts (login_id, ip_address) VALUES (?, ?)')
        ->execute([$loginId, $ip]);

    $pdo->prepare('DELETE FROM login_attempts WHERE attempted_at < NOW() - INTERVAL ? HOUR')
        ->execute([LOGIN_ATTEMPTS_KEEP_HOURS]);
}

/**
 * ログインに成功したら、そのログインIDとIPアドレスの失敗の記録を消す
 */
function clear_login_failures(PDO $pdo, string $loginId, string $ip): void
{
    $pdo->prepare('DELETE FROM login_attempts WHERE login_id = ? AND ip_address = ?')
        ->execute([$loginId, $ip]);
}

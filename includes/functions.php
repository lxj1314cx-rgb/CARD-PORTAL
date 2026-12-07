<?php
/**
 * 通用函数库 — 由 bootstrap.php 引入，禁止直接访问。
 * 约定：所有归属判断只信任会话中的 card_id / admin 标记，绝不采信客户端传入的归属字段。
 */
defined('APP_ROOT') or exit('Forbidden');

/* ---------------- JSON 响应 ---------------- */

function jout(array $payload, int $status = 200): void
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function jok($data = [], string $msg = 'ok'): void
{
    jout(['ok' => true, 'msg' => $msg, 'data' => $data]);
}

function jerr(string $msg, int $status = 400, string $code = ''): void
{
    jout(['ok' => false, 'msg' => $msg, 'code' => $code], $status);
}

/* ---------------- 数据库便捷函数 ---------------- */

function db_one(string $sql, array $params = [])
{
    return DB::one($sql, $params);
}

function db_all(string $sql, array $params = []): array
{
    return DB::all($sql, $params);
}

function db_exec(string $sql, array $params = []): int
{
    return DB::exec($sql, $params);
}

/** 系统是否已完成初始化（settings 表存在且 installed 有值） */
function is_installed(): bool
{
    try {
        $row = DB::one('SELECT setting_value FROM ' . t('settings') . ' WHERE setting_key = ?', ['installed']);
        return $row !== null && (string)$row['setting_value'] !== '';
    } catch (Throwable $e) {
        return false;
    }
}

/** 数据库表结构是否已建立（用于安装向导判断） */
function schema_ready(): bool
{
    try {
        DB::pdo()->query('SELECT 1 FROM ' . t('settings') . ' LIMIT 1');
        return true;
    } catch (Throwable $e) {
        return false;
    }
}

/* ---------------- 安全 ---------------- */

function is_https(): bool
{
    if (!empty($_SERVER['HTTPS']) && strtolower((string)$_SERVER['HTTPS']) !== 'off') {
        return true;
    }
    if (isset($_SERVER['HTTP_X_FORWARDED_PROTO']) && strtolower((string)$_SERVER['HTTP_X_FORWARDED_PROTO']) === 'https') {
        return true;
    }
    if (!empty($_SERVER['HTTP_X_FORWARDED_SSL']) && strtolower((string)$_SERVER['HTTP_X_FORWARDED_SSL']) === 'on') {
        return true;
    }
    return (!empty($_SERVER['SERVER_PORT']) && (int)$_SERVER['SERVER_PORT'] === 443);
}

function csrf_token(): string
{
    if (empty($_SESSION['_csrf'])) {
        $_SESSION['_csrf'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['_csrf'];
}

function csrf_valid($token): bool
{
    return is_string($token) && $token !== '' && !empty($_SESSION['_csrf'])
        && hash_equals($_SESSION['_csrf'], $token);
}

/** 校验 POST 或 X-CSRF-Token 请求头，失败直接返回 403 JSON。 */
function csrf_require(): void
{
    $token = $_POST['csrf_token'] ?? $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '';
    if (!csrf_valid($token)) {
        jerr('安全校验失败，请刷新页面重试', 403, 'CSRF');
    }
}

/**
 * 基于会话的轻量登录限流：同一会话连续失败 5 次后锁定 15 分钟。
 */
function login_guard(string $scope): void
{
    $key   = '_lguard_' . $scope;
    $now   = time();
    $state = $_SESSION[$key] ?? ['fails' => 0, 'first' => $now];

    if ($now - (int)($state['first'] ?? $now) > 900) {
        $state = ['fails' => 0, 'first' => $now];
    }
    if ((int)($state['fails'] ?? 0) >= 5) {
        $remain = (int)($state['first'] ?? $now) + 900 - $now;
        jerr('尝试次数过多，请 ' . max(1, (int)ceil($remain / 60)) . ' 分钟后再试', 429, 'RATE_LIMIT');
    }
    $_SESSION[$key] = $state;
}

function login_guard_fail(string $scope): void
{
    $key   = '_lguard_' . $scope;
    $now   = time();
    $state = $_SESSION[$key] ?? ['fails' => 0, 'first' => $now];
    if ($now - (int)($state['first'] ?? $now) > 900) {
        $state = ['fails' => 0, 'first' => $now];
    }
    $state['fails'] = (int)($state['fails'] ?? 0) + 1;
    $_SESSION[$key] = $state;
}

function require_user(): string
{
    if (empty($_SESSION['card_id'])) {
        jerr('登录状态已失效，请重新登录', 401, 'AUTH');
    }
    $cardId = (string)$_SESSION['card_id'];
    $card   = db_one(
        'SELECT status, activated_at, expires_at FROM ' . t('cards') . ' WHERE id = ?',
        [$cardId]
    );

    // 卡密失效时只清除自身角色标记，避免连带踢出已登录的管理员。
    if (!$card) {
        unset($_SESSION['card_id']);
        jerr('卡密不存在，请联系管理员', 403, 'CARD_MISSING');
    }
    if (($card['status'] ?? '') !== 'active') {
        unset($_SESSION['card_id']);
        jerr('卡密已停用，请联系管理员', 403, 'CARD_DISABLED');
    }
    if (!card_within_validity($card)) {
        unset($_SESSION['card_id']);
        jerr('卡密已过期（首次使用起 24 小时），请联系管理员续期', 403, 'CARD_EXPIRED');
    }
    return $cardId;
}

function require_admin(): void
{
    if (empty($_SESSION['admin'])) {
        jerr('管理员登录状态已失效', 401, 'AUTH');
    }
}

/* ---------------- 工具 ---------------- */

function h($value): string
{
    return htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function uid(string $prefix = ''): string
{
    return $prefix . date('ymd') . '-' . strtoupper(bin2hex(random_bytes(4)));
}

function fmt_time($ts): string
{
    $ts = (int)$ts;
    return $ts > 0 ? date('Y-m-d H:i:s', $ts) : '';
}

/** 卡密字符集去掉 I/O/0/1，降低人工抄写出错率。 */
function random_card_code(): string
{
    $alphabet = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
    $out = '';
    for ($i = 0; $i < 16; $i++) {
        if ($i > 0 && $i % 4 === 0) {
            $out .= '-';
        }
        $out .= $alphabet[random_int(0, strlen($alphabet) - 1)];
    }
    return $out;
}

function mask_code(string $code): string
{
    $code = preg_replace('/[^A-Za-z0-9]/', '', strtoupper($code));
    if (strlen($code) <= 8) {
        return substr($code, 0, 2) . '••••' . substr($code, -2);
    }
    return substr($code, 0, 4) . '••••••••' . substr($code, -4);
}

/**
 * 批量签发卡密：只写哈希与检索指纹，返回明文列表（仅本次可展示）。
 * 调用方负责事务；新卡密 activated_at=0、expires_at=0，即「未激活、长期有效」。
 */
function insert_cards(PDO $pdo, int $count, string $note): array
{
    $count = max(1, min(100, $count));
    $now   = time();
    $stmt  = $pdo->prepare(
        'INSERT INTO ' . t('cards') .
        ' (`id`, `code_hash`, `key_fingerprint`, `code_mask`, `note`, `status`, `created_at`, `activated_at`, `expires_at`, `last_submit_date`)' .
        ' VALUES (?, ?, ?, ?, ?, \'active\', ?, 0, 0, \'\')'
    );

    $codes = [];
    for ($i = 0; $i < $count; $i++) {
        $code    = random_card_code();
        $codes[] = $code;
        $compact = normalize_card_key($code);
        $stmt->execute([
            uid('C'),
            password_hash($compact, PASSWORD_DEFAULT),
            card_key_fingerprint($compact),
            mask_code($code),
            $note . ' #' . ($i + 1),
            $now,
        ]);
    }
    return $codes;
}

function safe_filename(string $name): string
{
    $name = basename(str_replace(['\\', '/'], '', $name));
    $name = preg_replace('/[\r\n\t\x00-\x1f]/', '', $name);
    $name = trim($name);
    if ($name === '') {
        return 'download.bin';
    }
    return function_exists('mb_substr') ? mb_substr($name, 0, 120) : substr($name, 0, 120);
}

function clean_ticket_id($id): string
{
    return (is_string($id) && preg_match('/^[A-Za-z0-9_-]{1,64}$/', $id)) ? $id : '';
}

function valid_url($url): bool
{
    $url = trim((string)$url);
    if ($url === '' || strlen($url) > 2000 || !preg_match('#^https?://#i', $url)) {
        return false;
    }
    return filter_var($url, FILTER_VALIDATE_URL) !== false;
}

/** 当天日期（Asia/Shanghai），用于「每卡密每天一次」限制 */
function today(): string
{
    return date('Y-m-d');
}

/** 规范化卡密：去分隔符、转大写，与生成/写入指纹时保持一致。 */
function normalize_card_key($key): string
{
    return (string)preg_replace('/[^A-Z0-9]/', '', strtoupper(trim((string)$key)));
}

/** 计算卡密检索指纹。pepper 来自受保护配置，不落数据库。 */
function card_key_fingerprint(string $compactKey): string
{
    return hash_hmac('sha256', $compactKey, HMAC_SECRET);
}

/** 未激活卡密长期有效；激活后按 expires_at 判断。 */
function card_within_validity(array $card, int $now = 0): bool
{
    if ($now <= 0) {
        $now = time();
    }
    if ((int)($card['activated_at'] ?? 0) === 0) {
        return true;
    }
    return (int)($card['expires_at'] ?? 0) > $now;
}

/**
 * 清理已下发文件：卡密激活并过期满两周后删除对应文件与数据库记录。
 * 默认每小时最多执行一次，避免轮询请求带来额外开销。
 */
function cleanup_expired_delivery_files(bool $force = false): void
{
    $pdo = null;
    try {
        $pdo = DB::pdo();
        $now = time();

        if (!$force) {
            $last = db_one(
                'SELECT setting_value FROM ' . t('settings') . ' WHERE setting_key = ?',
                ['last_file_cleanup']
            );
            if ($last && (int)($last['setting_value'] ?? 0) + 3600 > $now) {
                return;
            }
        }

        // 先占位，避免多个并发请求同时执行清理。
        $pdo->prepare(
            'INSERT INTO ' . t('settings') . ' (`setting_key`, `setting_value`) VALUES (?, ?)
             ON DUPLICATE KEY UPDATE `setting_value` = VALUES(`setting_value`)'
        )->execute(['last_file_cleanup', (string)$now]);

        $cutoff = $now - FILE_RETENTION_SECONDS;
        $rows = db_all(
            'SELECT f.id, f.ticket_id, f.stored_name
             FROM ' . t('delivery_files') . ' f
             JOIN ' . t('tickets') . ' t ON t.id = f.ticket_id
             JOIN ' . t('cards') . ' c ON c.id = t.card_id
             WHERE t.status = \'done\'
               AND c.activated_at > 0
               AND c.expires_at > 0
               AND c.expires_at <= ?',
            [$cutoff]
        );
        if (empty($rows)) {
            return;
        }

        $pdo->beginTransaction();
        $del = $pdo->prepare('DELETE FROM ' . t('delivery_files') . ' WHERE id = ?');
        foreach ($rows as $row) {
            $del->execute([(int)$row['id']]);
        }
        $pdo->commit();

        $dirs = [];
        foreach ($rows as $row) {
            $stored = (string)($row['stored_name'] ?? '');
            $ticket = (string)($row['ticket_id'] ?? '');
            if (!preg_match('/^[a-f0-9]{32}\.bin$/', $stored)
                || !preg_match('/^[A-Za-z0-9_-]{1,64}$/', $ticket)) {
                continue;
            }
            $path = UPLOAD_DIR . '/' . $ticket . '/' . $stored;
            if (is_file($path)) {
                @unlink($path);
            }
            $dirs[$ticket] = true;
        }
        foreach (array_keys($dirs) as $ticket) {
            $dir = UPLOAD_DIR . '/' . $ticket;
            if (is_dir($dir)) {
                @rmdir($dir); // 目录非空时自然失败，忽略即可
            }
        }
    } catch (Throwable $e) {
        if ($pdo instanceof PDO && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        // 清理失败不影响主流程，下次节流窗口到期后会再试。
    }
}

/** 把数据库行转换为前台/后台统一输出结构。$files 为下发文件列表。 */
function public_ticket(array $row, array $files = []): array
{
    $url  = (string)($row['delivery_url'] ?? '');
    $note = (string)($row['delivery_note'] ?? '');
    $at   = (int)($row['delivered_at'] ?? 0);

    $delivery = null;
    if ($url !== '' || $note !== '' || !empty($files)) {
        $delivery = [
            'url'            => $url,
            'note'           => $note,
            'files'          => array_values($files),
            'delivered_at'   => $at,
            'delivered_text' => fmt_time($at),
        ];
    }

    $created = (int)($row['created_at'] ?? 0);
    $updated = (int)($row['updated_at'] ?? $created);
    return [
        'id'           => (string)($row['id'] ?? ''),
        'site_name'    => (string)($row['site_name'] ?? ''),
        'site_url'     => (string)($row['site_url'] ?? ''),
        'status'       => (string)($row['status'] ?? 'pending'),
        'created_at'   => $created,
        'updated_at'   => $updated,
        'created_text' => fmt_time($created),
        'updated_text' => fmt_time($updated),
        'delivery'     => $delivery,
    ];
}

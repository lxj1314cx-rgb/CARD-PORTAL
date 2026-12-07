<?php
/**
 * 数据库结构安装 / 升级入口。
 *
 * - 未安装：可通过 CSRF 保护的表单一键建表。
 * - 已安装：禁止重复安装；仅管理员会话可执行结构迁移（install_db.php?migrate=1）。
 */
require_once __DIR__ . '/includes/config.php';
require_once __DIR__ . '/includes/database.php';
require_once __DIR__ . '/includes/functions.php';

if (session_status() === PHP_SESSION_NONE) {
    session_name(SESSION_NAME);
    session_set_cookie_params([
        'lifetime' => 0, 'path' => '/', 'domain' => '',
        'secure' => is_https(), 'httponly' => true, 'samesite' => 'Lax',
    ]);
    session_start();
}

/** 列是否存在（兼容无 information_schema 权限的共享主机）。 */
function cp_column_exists(PDO $pdo, string $table, string $column): bool
{
    try {
        $stmt = $pdo->prepare(
            'SELECT COUNT(*) FROM information_schema.COLUMNS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?'
        );
        $stmt->execute([$table, $column]);
        return (int)$stmt->fetchColumn() > 0;
    } catch (Throwable $e) {
        $rows = $pdo->query("SHOW COLUMNS FROM `{$table}` LIKE '{$column}'")->fetchAll();
        return !empty($rows);
    }
}

/** 索引是否存在。 */
function cp_index_exists(PDO $pdo, string $table, string $index): bool
{
    try {
        $stmt = $pdo->prepare(
            'SELECT COUNT(*) FROM information_schema.STATISTICS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND INDEX_NAME = ?'
        );
        $stmt->execute([$table, $index]);
        return (int)$stmt->fetchColumn() > 0;
    } catch (Throwable $e) {
        $rows = $pdo->query("SHOW INDEX FROM `{$table}`")->fetchAll();
        foreach ($rows as $row) {
            if (($row['Key_name'] ?? '') === $index) {
                return true;
            }
        }
        return false;
    }
}

/** 全新安装用的建表语句。 */
function cp_schema_ddl(): array
{
    $prefix = DB_PREFIX;
    return [
        'admins' => "
            CREATE TABLE IF NOT EXISTS `{$prefix}admins` (
                `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
                `username` VARCHAR(32) NOT NULL,
                `password_hash` VARCHAR(255) NOT NULL,
                `created_at` INT UNSIGNED NOT NULL,
                PRIMARY KEY (`id`),
                UNIQUE KEY `uk_username` (`username`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ",
        'cards' => "
            CREATE TABLE IF NOT EXISTS `{$prefix}cards` (
                `id` VARCHAR(32) NOT NULL,
                `code_hash` VARCHAR(255) NOT NULL,
                `key_fingerprint` VARCHAR(64) NULL DEFAULT NULL COMMENT '规范化卡密 HMAC-SHA256 指纹，用于快速检索',
                `code_mask` VARCHAR(40) NOT NULL DEFAULT '',
                `note` VARCHAR(120) NOT NULL DEFAULT '',
                `status` ENUM('active','disabled') NOT NULL DEFAULT 'active',
                `created_at` INT UNSIGNED NOT NULL,
                `activated_at` INT UNSIGNED NOT NULL DEFAULT 0 COMMENT '首次使用时间，0=未激活',
                `expires_at` INT UNSIGNED NOT NULL DEFAULT 0 COMMENT '激活后的到期时间，0=长期有效',
                `last_submit_date` CHAR(10) NOT NULL DEFAULT '' COMMENT '最近一次提交日期 Y-m-d（Asia/Shanghai）',
                `submit_locked` TINYINT(1) NOT NULL DEFAULT 0 COMMENT '1=提交功能已锁定，卡密仍可登录',
                PRIMARY KEY (`id`),
                UNIQUE KEY `uk_key_fingerprint` (`key_fingerprint`),
                KEY `idx_status` (`status`),
                KEY `idx_expires` (`expires_at`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ",
        'tickets' => "
            CREATE TABLE IF NOT EXISTS `{$prefix}tickets` (
                `id` VARCHAR(32) NOT NULL,
                `card_id` VARCHAR(32) NOT NULL COMMENT '归属卡密 ID',
                `site_name` VARCHAR(255) NOT NULL,
                `site_url` VARCHAR(2000) NOT NULL,
                `status` ENUM('pending','done') NOT NULL DEFAULT 'pending',
                `delivery_url` VARCHAR(2000) NOT NULL DEFAULT '',
                `delivery_note` TEXT,
                `delivered_at` INT UNSIGNED NOT NULL DEFAULT 0,
                `created_at` INT UNSIGNED NOT NULL,
                `updated_at` INT UNSIGNED NOT NULL,
                PRIMARY KEY (`id`),
                KEY `idx_card` (`card_id`),
                KEY `idx_status` (`status`),
                KEY `idx_card_date` (`card_id`, `created_at`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ",
        'delivery_files' => "
            CREATE TABLE IF NOT EXISTS `{$prefix}delivery_files` (
                `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
                `ticket_id` VARCHAR(32) NOT NULL,
                `stored_name` VARCHAR(64) NOT NULL COMMENT '磁盘随机文件名',
                `original_name` VARCHAR(255) NOT NULL,
                `size` INT UNSIGNED NOT NULL DEFAULT 0,
                `created_at` INT UNSIGNED NOT NULL,
                PRIMARY KEY (`id`),
                KEY `idx_ticket` (`ticket_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ",
        'settings' => "
            CREATE TABLE IF NOT EXISTS `{$prefix}settings` (
                `setting_key` VARCHAR(64) NOT NULL,
                `setting_value` TEXT,
                PRIMARY KEY (`setting_key`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ",
    ];
}

/** 幂等结构迁移：新增列、索引并修正存量卡密的激活语义。 */
function cp_apply_migrations(PDO $pdo): array
{
    $log  = [];
    $card = DB_PREFIX . 'cards';

    if (!cp_column_exists($pdo, $card, 'submit_locked')) {
        $pdo->exec(
            'ALTER TABLE `' . $card . '` ADD COLUMN `submit_locked` TINYINT(1) NOT NULL DEFAULT 0' .
            " COMMENT '1=提交功能已锁定，卡密仍可登录' AFTER `last_submit_date`"
        );
        $log[] = '已补充 submit_locked 字段';
    }

    if (!cp_column_exists($pdo, $card, 'key_fingerprint')) {
        $pdo->exec(
            'ALTER TABLE `' . $card . '` ADD COLUMN `key_fingerprint` VARCHAR(64) NULL DEFAULT NULL' .
            " COMMENT '规范化卡密 HMAC-SHA256 指纹，用于快速检索' AFTER `code_hash`"
        );
        $log[] = '已补充 key_fingerprint 字段';
    }

    if (!cp_column_exists($pdo, $card, 'activated_at')) {
        $pdo->exec(
            'ALTER TABLE `' . $card . '` ADD COLUMN `activated_at` INT UNSIGNED NOT NULL DEFAULT 0' .
            " COMMENT '首次使用时间，0=未激活' AFTER `created_at`"
        );
        $log[] = '已补充 activated_at 字段';
    }

    if (!cp_index_exists($pdo, $card, 'uk_key_fingerprint')) {
        $pdo->exec('ALTER TABLE `' . $card . '` ADD UNIQUE KEY `uk_key_fingerprint` (`key_fingerprint`)');
        $log[] = '已建立 key_fingerprint 唯一索引';
    }

    // 存量卡密：有提交记录的按原 created_at 视为已激活并保留原到期时间；
    // 从未提交的视为未激活，改为长期有效，首次登录时再开始 24 小时倒计时。
    $stmt = $pdo->prepare(
        'UPDATE `' . $card . '`
         SET activated_at = CASE WHEN last_submit_date <> \'\' THEN created_at ELSE 0 END,
             expires_at   = CASE WHEN last_submit_date <> \'\' THEN expires_at ELSE 0 END
         WHERE activated_at = 0'
    );
    $stmt->execute();
    if ($stmt->rowCount() > 0) {
        $log[] = '已按新规则迁移存量卡密有效期（有提交记录保留原到期时间，未提交改为长期有效）';
    }
    $log[] = '存量卡密将在首次登录成功后自动补写 HMAC 指纹';

    return $log;
}

$installed = is_installed();
$isAdmin   = !empty($_SESSION['admin']);
$results   = [];
$error     = '';
$done      = '';

if (isset($_POST['action'])) {
    $action = (string)$_POST['action'];

    if (!csrf_valid($_POST['csrf_token'] ?? '')) {
        $error = '安全校验失败，请刷新页面重试。';
    } elseif (!DB::reachable()) {
        $error = '无法连接数据库，请检查运行时配置。';
    } else {
        try {
            $pdo = DB::pdo();

            if ($action === 'install') {
                if ($installed) {
                    throw new RuntimeException('系统已完成安装，禁止重复安装。如需升级结构，请管理员登录后访问 install_db.php?migrate=1。');
                }
                foreach (cp_schema_ddl() as $name => $sql) {
                    $pdo->exec($sql);
                    $results[] = '表 `' . DB_PREFIX . $name . '` 就绪';
                }
                $results = array_merge($results, cp_apply_migrations($pdo));
                $done = 'install';
            } elseif ($action === 'migrate') {
                if (!$installed) {
                    throw new RuntimeException('系统尚未初始化，请先完成安装。');
                }
                if (!$isAdmin) {
                    throw new RuntimeException('结构升级仅限管理员操作，请先登录后台。');
                }
                $results = cp_apply_migrations($pdo);
                $done = 'migrate';
            } else {
                throw new RuntimeException('未知操作。');
            }

            if ($done !== '') {
                $stmt = $pdo->prepare(
                    'INSERT INTO `' . DB_PREFIX . 'settings` (`setting_key`, `setting_value`) VALUES (?, ?)
                     ON DUPLICATE KEY UPDATE `setting_value` = VALUES(`setting_value`)'
                );
                $stmt->execute(['schema_version', APP_VERSION]);
                $results[] = '结构版本已更新为 ' . APP_VERSION;
            }
        } catch (Throwable $e) {
            $error = $e->getMessage();
            $results = [];
            $done = '';
        }
    }
}
?>
<!DOCTYPE html>
<html lang="zh-CN">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex,nofollow">
    <title>数据库初始化 · <?= h(APP_NAME) ?></title>
    <link rel="stylesheet" href="assets/css/tokens.css?v=20261207d">
    <link rel="stylesheet" href="assets/css/base.css?v=20261207d">
    <link rel="stylesheet" href="assets/css/app.css?v=20261207d">
</head>
<body class="portal-body">
<div class="atmos" aria-hidden="true"></div>

<header class="topbar">
    <div class="brand"><span class="brand-mark">▚</span> CARD<span class="brand-sep">/</span>PORTAL</div>
    <div class="topbar-meta">DATABASE SETUP · 数据库结构</div>
</header>

<main class="auth-main">
    <section class="auth-intro reveal">
        <p class="eyebrow">STEP 01 / SCHEMA</p>
        <h1>建立数据<br><em>存储结构。</em></h1>
        <p class="lead">本页只做结构安装或升级，不会覆盖已有业务数据。安装完成后普通访问将被锁定，结构升级需管理员身份验证。</p>
        <div class="auth-facts">
            <div><b>01</b><span>管理员表 admins</span></div>
            <div><b>02</b><span>卡密表 cards（HMAC 指纹 + 首次使用激活）</span></div>
            <div><b>03</b><span>工单、下发文件与设置表</span></div>
        </div>
        <div class="auth-footnote">MYSQL · PDO · UTF8MB4</div>
    </section>

    <section class="auth-panel reveal">
        <?php if ($done !== ''): ?>
            <div class="panel-head"><span class="idx">DONE / 完成</span><h2><?= $done === 'install' ? '表结构已就绪' : '结构升级完成' ?></h2></div>
            <div class="schema-log">
                <?php foreach ($results as $line): ?>
                    <div><span>✓</span> <?= h($line) ?></div>
                <?php endforeach; ?>
            </div>
            <p class="hint strong">
                <?php if ($done === 'install'): ?>
                    下一步：访问 <a href="install.php">install.php</a> 设置管理员并生成卡密。确认可用后请删除安装器。
                <?php else: ?>
                    可返回 <a href="admin/index.php">管理控制台</a> 继续使用。
                <?php endif; ?>
            </p>
        <?php elseif ($installed): ?>
            <?php if (!$isAdmin): ?>
                <div class="panel-head"><span class="idx">LOCKED / 已锁定</span><h2>系统已完成安装</h2></div>
                <p class="hint">为防止重复安装或未授权访问，普通访问已禁用数据库操作。</p>
                <p class="hint">如需升级结构，请先用管理员账号登录后台，再访问 <code>install_db.php?migrate=1</code>。</p>
            <?php else: ?>
                <div class="panel-head"><span class="idx">UPGRADE / 升级</span><h2>管理员结构升级</h2></div>
                <?php if ($error !== ''): ?><p class="form-error" role="alert"><?= h($error) ?></p><?php endif; ?>
                <form method="post" autocomplete="off">
                    <input type="hidden" name="csrf_token" value="<?= h(csrf_token()) ?>">
                    <input type="hidden" name="action" value="migrate">
                    <p class="hint">将幂等补充缺失字段与索引，并按新规则迁移存量卡密有效期。不会重建已有表，也不会覆盖业务数据。</p>
                    <button type="submit" class="primary-btn">执行结构升级 <span>↗</span></button>
                </form>
            <?php endif; ?>
        <?php else: ?>
            <form method="post" autocomplete="off">
                <input type="hidden" name="csrf_token" value="<?= h(csrf_token()) ?>">
                <input type="hidden" name="action" value="install">
                <div class="panel-head"><span class="idx">INIT / 01</span><h2>一键建表</h2></div>

                <?php if ($error !== ''): ?>
                    <p class="form-error" role="alert"><?= h($error) ?></p>
                <?php endif; ?>

                <div class="db-summary">
                    <div><span>数据库</span><b>已配置</b></div>
                    <div><span>连接来源</span><b>环境变量 / 受保护配置</b></div>
                    <div><span>表前缀</span><b><?= h(DB_PREFIX) ?></b></div>
                </div>

                <button type="submit" class="primary-btn">创建数据表 <span>↗</span></button>
                <p class="hint">将创建 5 张表：admins / cards / tickets / delivery_files / settings。已有表不会被覆盖。</p>
            </form>
        <?php endif; ?>
    </section>
</main>
</body>
</html>

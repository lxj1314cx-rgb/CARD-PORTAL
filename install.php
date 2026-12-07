<?php
/**
 * 一次性安装器：设置管理员账号并生成初始卡密（写入 MySQL）。
 * 初始化成功后请立即删除本文件。
 */
require_once __DIR__ . '/includes/config.php';
require_once __DIR__ . '/includes/database.php';
require_once __DIR__ . '/includes/functions.php';

if (session_status() === PHP_SESSION_NONE) {
    session_name(SESSION_NAME);
    session_set_cookie_params([
        'lifetime' => 0,
        'path'     => '/',
        'domain'   => '',
        'secure'   => is_https(),
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    session_start();
}

$ready      = schema_ready();
$installed  = $ready && is_installed();
$error      = '';
$created    = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!csrf_valid($_POST['csrf_token'] ?? '')) {
        $error = '安全校验失败，请刷新页面重试。';
    } elseif (!$ready) {
        $error = '数据库表结构尚未建立，请先访问 <a href="install_db.php">install_db.php</a> 完成建表。';
    } elseif ($installed) {
        $error = '系统已完成初始化，无需重复安装。请删除 install.php。';
    } else {
        $user    = trim((string)($_POST['username'] ?? ''));
        $pass    = (string)($_POST['password'] ?? '');
        $pass2   = (string)($_POST['password2'] ?? '');
        $count   = max(1, min(100, (int)($_POST['count'] ?? 5)));
        $noteRaw = trim((string)($_POST['note'] ?? '初始卡密'));
        $note    = function_exists('mb_substr') ? mb_substr($noteRaw, 0, 60) : substr($noteRaw, 0, 180);

        if (!preg_match('/^[A-Za-z0-9_.-]{3,32}$/', $user)) {
            $error = '管理员账号需为 3–32 位字母、数字或 _ . -';
        } elseif (strlen($pass) < 10) {
            $error = '管理员密码至少 10 位。';
        } elseif ($pass !== $pass2) {
            $error = '两次输入的密码不一致。';
        } else {
            try {
                $pdo = DB::pdo();
                $pdo->beginTransaction();

                // 防止并发重复初始化：事务内再次检查。
                $guard = $pdo->query('SELECT setting_value FROM ' . t('settings') . " WHERE setting_key = 'installed'")->fetchColumn();
                if ($guard) {
                    $pdo->rollBack();
                    $error = '系统已被其他请求初始化，请勿重复安装。';
                } else {
                    // 管理员
                    $pdo->prepare('DELETE FROM ' . t('admins'))->execute();
                    $stmt = $pdo->prepare('INSERT INTO ' . t('admins') . ' (`username`, `password_hash`, `created_at`) VALUES (?, ?, ?)');
                    $stmt->execute([$user, password_hash($pass, PASSWORD_DEFAULT), time()]);

                    // 卡密：未激活长期有效，首次登录后开始 24 小时倒计时
                    $created = insert_cards($pdo, $count, $note);

                    $pdo->prepare(
                        'INSERT INTO ' . t('settings') . ' (`setting_key`, `setting_value`) VALUES (?, ?)
                         ON DUPLICATE KEY UPDATE `setting_value` = VALUES(`setting_value`)'
                    )->execute(['installed', (string)time()]);

                    $pdo->commit();
                    unset($_SESSION['_csrf']);
                }
            } catch (Throwable $e) {
                if (isset($pdo) && $pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                $error = '写入数据库失败：' . $e->getMessage();
                $created = [];
            }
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
    <title>初始化 · <?= h(APP_NAME) ?></title>
    <link rel="stylesheet" href="assets/css/tokens.css?v=20261207d">
    <link rel="stylesheet" href="assets/css/base.css?v=20261207d">
    <link rel="stylesheet" href="assets/css/app.css?v=20261207d">
</head>
<body class="portal-body">
<div class="atmos" aria-hidden="true"></div>

<header class="topbar">
    <div class="brand"><span class="brand-mark">▚</span> CARD<span class="brand-sep">/</span>PORTAL</div>
    <div class="topbar-meta">SETUP · 初始化</div>
</header>

<main class="auth-main">
    <section class="auth-intro reveal">
        <p class="eyebrow">STEP 02 / BOOTSTRAP</p>
        <h1>建立你的<br><em>访问体系。</em></h1>
        <p class="lead">设置管理员凭据并签发初始卡密。卡密仅在此页以明文显示一次，首次使用前长期有效。</p>
        <div class="auth-facts">
            <div><b>01</b><span>卡密哈希存储于数据库</span></div>
            <div><b>02</b><span>每卡密每天限提交一次</span></div>
            <div><b>03</b><span>卡密首次登录后 24 小时有效</span></div>
        </div>
    </section>

    <section class="auth-panel reveal">
        <?php if (!empty($created)): ?>
            <div class="panel-head">
                <span class="idx">DONE / 完成</span>
                <h2>初始化成功</h2>
            </div>
            <p class="hint strong">以下卡密只显示这一次，首次登录前长期有效、首次登录后 24 小时内有效。请复制后立即删除 <code>install.php</code>。</p>
            <textarea class="code-dump" readonly rows="10" aria-label="初始卡密列表"><?= h(implode("\n", $created)) ?></textarea>
            <p class="hint">前台地址：<a href="index.php">index.php</a> · 后台地址：<a href="admin/index.php">admin/index.php</a></p>
        <?php else: ?>
            <?php if ($installed): ?>
                <div class="panel-head"><span class="idx">LOCKED / 已锁定</span><h2>无需重复初始化</h2></div>
                <p class="hint">系统已安装。请删除 <code>install.php</code>，然后前往 <a href="admin/index.php">管理后台</a> 增补卡密。</p>
            <?php elseif (!$ready): ?>
                <div class="panel-head"><span class="idx">SCHEMA / 待建表</span><h2>请先创建数据表</h2></div>
                <p class="hint">数据库结构尚未就绪。请先访问 <a href="install_db.php">install_db.php</a> 一键建表，再回来完成初始化。</p>
            <?php else: ?>
                <form method="post" autocomplete="off">
                    <input type="hidden" name="csrf_token" value="<?= h(csrf_token()) ?>">
                    <div class="panel-head">
                        <span class="idx">SETUP / 02</span>
                        <h2>管理员与卡密</h2>
                    </div>

                    <?php if ($error !== ''): ?>
                        <p class="form-error" role="alert"><?= h($error) ?></p>
                    <?php endif; ?>

                    <label for="username">管理员账号</label>
                    <input id="username" name="username" required maxlength="32" placeholder="admin" value="<?= h($_POST['username'] ?? '') ?>">

                    <label for="password">管理员密码</label>
                    <input id="password" name="password" type="password" required minlength="10" placeholder="至少 10 位">

                    <label for="password2">确认密码</label>
                    <input id="password2" name="password2" type="password" required minlength="10" placeholder="再次输入密码">

                    <div class="field-row">
                        <div>
                            <label for="count">初始卡密数量</label>
                            <input id="count" name="count" type="number" min="1" max="100" value="5">
                        </div>
                        <div>
                            <label for="note">卡密备注</label>
                            <input id="note" name="note" maxlength="60" value="初始卡密">
                        </div>
                    </div>

                    <button type="submit" class="primary-btn">完成初始化 <span>↗</span></button>
                    <p class="hint">卡密首次使用前长期有效，首次登录后 24 小时内有效；每张卡密每天最多提交 1 次任务。</p>
                </form>
            <?php endif; ?>
        <?php endif; ?>
    </section>
</main>
</body>
</html>

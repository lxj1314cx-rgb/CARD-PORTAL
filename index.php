<?php
/**
 * 前台入口：未登录显示卡密验证，已登录显示该卡密专属工作区。
 */
require_once __DIR__ . '/includes/bootstrap.php';

$logged        = !empty($_SESSION['card_id']);
$cardMask      = '';
$cardNote      = '';
$expiresText   = '';
$submittedToday = false;
$submitLocked  = false;

$activationHint = '';
if ($logged) {
    $card = db_one(
        'SELECT code_mask, note, status, activated_at, expires_at, last_submit_date, submit_locked
         FROM ' . t('cards') . ' WHERE id = ?',
        [(string)$_SESSION['card_id']]
    );
    if (!$card || ($card['status'] ?? '') !== 'active' || !card_within_validity($card)) {
        unset($_SESSION['card_id']);   // 只退出前台，不影响后台管理员会话
        $logged   = false;
    } else {
        $cardMask       = (string)($card['code_mask'] ?? '');
        $cardNote       = (string)($card['note'] ?? '');
        $activated      = (int)($card['activated_at'] ?? 0) > 0;
        $expiresText    = $activated ? fmt_time($card['expires_at']) : '未激活 · 使用前长期有效';
        $activationHint = $activated ? '' : '，首次登录起 24 小时内有效';
        $submittedToday = (($card['last_submit_date'] ?? '') === today());
        $submitLocked   = (int)($card['submit_locked'] ?? 0) === 1;
    }
}
?>
<!DOCTYPE html>
<html lang="zh-CN">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex,nofollow">
    <meta name="csrf-token" content="<?= h(csrf_token()) ?>">
    <meta name="poll-interval" content="<?= (int)POLL_INTERVAL_MS ?>">
    <title><?= $logged ? '工作区' : '卡密登录' ?> · <?= h(APP_NAME) ?></title>
    <link rel="stylesheet" href="assets/css/tokens.css?v=20261207d">
    <link rel="stylesheet" href="assets/css/base.css?v=20261207d">
    <link rel="stylesheet" href="assets/css/app.css?v=20261207d">
</head>
<body class="portal-body">
<div class="atmos" aria-hidden="true"></div>

<header class="topbar">
    <div class="brand"><span class="brand-mark">▚</span> CARD<span class="brand-sep">/</span>PORTAL</div>
    <?php if ($logged): ?>
        <div class="topbar-right">
            <span class="who">当前身份 <b><?= h($cardMask) ?></b></span>
            <a class="link-btn" href="logout.php">退出 ↗</a>
        </div>
    <?php else: ?>
        <div class="topbar-meta">SECURE ACCESS · 授权通道</div>
    <?php endif; ?>
</header>

<?php if (!$logged): ?>
    <main class="auth-main">
        <section class="auth-intro reveal">
            <p class="eyebrow">ACCESS / 01</p>
            <h1>你的任务<br><em>从这里开始。</em></h1>
            <p class="lead">输入管理员发放的专属卡密，进入独立工作区。提交网站信息后，管理员会向你下发链接与文件。</p>
            <div class="auth-facts">
                <div><b>01</b><span>一卡一区，数据互不可见</span></div>
                <div><b>02</b><span>提交即进入待处理队列</span></div>
                <div><b>03</b><span>返回区即时接收下发内容</span></div>
            </div>
            <div class="auth-footnote">MYSQL-BACKED · DAILY LIMIT · 24H VALIDITY</div>
        </section>

        <section class="auth-panel reveal">
            <form id="loginForm" method="post" action="action.php" autocomplete="off" novalidate>
                <input type="hidden" name="csrf_token" value="<?= h(csrf_token()) ?>">
                <div class="panel-head">
                    <span class="idx">VERIFY / 验证</span>
                    <h2>卡密登录</h2>
                </div>

                <p class="form-error" id="loginErr" role="alert" hidden></p>

                <label for="card_key">访问卡密 / ACCESS KEY</label>
                <input id="card_key" name="card_key" type="text" required spellcheck="false"
                       autocapitalize="characters" placeholder="XXXX-XXXX-XXXX-XXXX"
                       maxlength="24" autocomplete="off">

                <button type="submit" class="primary-btn" id="loginBtn">进入工作区 <span>↗</span></button>
                <p class="hint">卡密由管理员发放，请勿转借或公开。</p>
            </form>
        </section>
    </main>
<?php else: ?>
    <main class="work-main">
        <section class="work-head reveal">
            <div>
                <p class="eyebrow">WORKSPACE / 02</p>
                <h1>工作区<span class="head-dot">.</span></h1>
                <p class="sub">卡密归属 <b><?= h($cardMask) ?></b><?php if ($cardNote !== ''): ?> · <?= h($cardNote) ?><?php endif; ?>
                    · 有效期至 <b><?= h($expiresText) ?></b><?= h($activationHint) ?>
                    · 今日提交 <b id="submitQuota"><?= $submittedToday ? '1 / 1（已用尽）' : '0 / 1' ?></b>
                    <?php if ($submitLocked): ?> · <b class="quota-locked">提交功能已停用</b><?php endif; ?></p>
            </div>
            <div class="head-stats" aria-label="任务统计">
                <div><span id="statTotal">0</span><small>全部任务</small></div>
                <div><span id="statPending">0</span><small>待处理</small></div>
                <div><span id="statDone">0</span><small>处理成功</small></div>
            </div>
        </section>

        <div class="work-grid">
            <section class="panel submit-panel reveal">
                <div class="panel-head">
                    <span class="idx">NEW / 提交</span>
                    <h2>新建任务</h2>
                </div>

                <form id="submitForm" method="post" action="action.php" novalidate>
                    <input type="hidden" name="csrf_token" value="<?= h(csrf_token()) ?>">

                    <label for="site_name">网站名称 <span class="req">*</span></label>
                    <input id="site_name" name="site_name" type="text" required maxlength="100" placeholder="例如：示例资讯站">

                    <label for="site_url">网站链接 <span class="req">*</span></label>
                    <input id="site_url" name="site_url" type="url" required maxlength="2000" placeholder="https://example.com">

                    <p class="form-error" id="submitErr" role="alert" hidden></p>

                    <button type="submit" class="primary-btn" id="submitBtn" <?= ($submittedToday || $submitLocked) ? 'disabled' : '' ?>>
                        <?php if ($submitLocked): ?>提交功能已停用<?php elseif ($submittedToday): ?>今日额度已用完<?php else: ?>提交任务<?php endif; ?> <span>↗</span>
                    </button>
                </form>

                <div class="process-note">
                    <span class="pn-num">01 → 02 → 03</span>
                    <?php if ($submitLocked): ?>
                        <p>该卡密的任务已下发完成，提交功能已停用。你仍可正常登录、查看返回区并下载管理员下发的文件。</p>
                    <?php else: ?>
                        <p>每张卡密每天只能提交 1 次任务；卡密首次登录后开始 24 小时倒计时，未使用前长期有效。管理员下发后，右侧返回区会自动更新。</p>
                    <?php endif; ?>
                </div>
            </section>

            <section class="panel list-panel reveal">
                <div class="panel-head row">
                    <div>
                        <span class="idx">QUEUE / 队列</span>
                        <h2>我的任务 <span class="count-chip" id="listCount">0</span></h2>
                    </div>
                    <button type="button" class="ghost-btn" id="refreshBtn" title="立即刷新">↻ 刷新</button>
                </div>

                <div class="ticket-list" id="ticketList" aria-live="polite">
                    <div class="loading-state"><i></i> 正在载入任务…</div>
                </div>

                <p class="list-foot">页面每 <?= max(1, (int)round(POLL_INTERVAL_MS / 1000)) ?> 秒自动检查一次下发结果，也可手动刷新。</p>
            </section>
        </div>
    </main>
<?php endif; ?>

<script src="assets/js/app.js" defer></script>
</body>
</html>

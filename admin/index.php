<?php
/**
 * 后台入口：管理员登录、待处理区、下发区、卡密管理。
 */
require_once dirname(__DIR__) . '/includes/bootstrap.php';

$logged    = !empty($_SESSION['admin']);
$adminUser = '';
$ready     = schema_ready();
$installed = $ready && is_installed();

if ($logged && $installed) {
    $account   = db_one('SELECT username FROM ' . t('admins') . ' ORDER BY id ASC LIMIT 1');
    $adminUser = $account ? (string)$account['username'] : 'admin';
}
if (!$installed) {
    $logged = false;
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
    <title><?= $logged ? '管理控制台' : '管理员登录' ?> · <?= h(APP_NAME) ?></title>
    <link rel="stylesheet" href="../assets/css/tokens.css?v=20261207d">
    <link rel="stylesheet" href="../assets/css/base.css?v=20261207d">
    <link rel="stylesheet" href="../assets/css/app.css?v=20261207d">
    <link rel="stylesheet" href="../assets/css/admin.css?v=20261207d">
</head>
<body class="portal-body">
<?php if (defined('ADMIN_VIDEO_BG') && ADMIN_VIDEO_BG !== ''): ?>
<div class="admin-video-bg" aria-hidden="true">
    <video autoplay muted loop playsinline preload="metadata">
        <source src="<?= h(ADMIN_VIDEO_BG) ?>" type="video/mp4">
    </video>
    <div class="admin-video-veil"></div>
</div>
<?php endif; ?>
<div class="atmos" aria-hidden="true"></div>

<header class="topbar">
    <div class="brand"><span class="brand-mark">▚</span> CARD<span class="brand-sep">/</span>PORTAL <span class="brand-tag">ADMIN</span></div>
    <?php if ($logged): ?>
        <div class="topbar-right">
            <span class="who">管理员 <b><?= h($adminUser) ?></b></span>
            <a class="link-btn" href="logout.php">退出 ↗</a>
        </div>
    <?php else: ?>
        <div class="topbar-meta">RESTRICTED · 仅限管理员</div>
    <?php endif; ?>
</header>

<?php if (!$logged): ?>
    <main class="auth-main">
        <section class="auth-intro reveal">
            <p class="eyebrow">ADMIN / 00</p>
            <h1>管理<br><em>控制台。</em></h1>
            <p class="lead">集中查看所有卡密用户提交的任务，为指定条目下发链接与文件，并签发新的访问卡密。</p>
            <?php if (!$ready): ?>
                <p class="form-error">数据库表尚未创建，请先访问 <a href="../install_db.php">install_db.php</a> 一键建表。</p>
            <?php elseif (!$installed): ?>
                <p class="form-error">系统尚未初始化，请先访问 <a href="../install.php">install.php</a> 完成设置。</p>
            <?php else: ?>
                <div class="auth-facts">
                    <div><b>01</b><span>待处理队列集中查看</span></div>
                    <div><b>02</b><span>逐条下发链接与文件</span></div>
                    <div><b>03</b><span>卡密签发与停用</span></div>
                </div>
            <?php endif; ?>
            <div class="auth-footnote">ADMIN ONLY · SESSION GUARDED</div>
        </section>

        <section class="auth-panel reveal">
            <form id="adminLoginForm" method="post" action="action.php" autocomplete="off" novalidate>
                <input type="hidden" name="csrf_token" value="<?= h(csrf_token()) ?>">
                <div class="panel-head">
                    <span class="idx">AUTH / 验证</span>
                    <h2>管理员登录</h2>
                </div>

                <p class="form-error" id="adminLoginErr" role="alert" hidden></p>

                <label for="adminUser">账号 / USERNAME</label>
                <input id="adminUser" name="username" type="text" required maxlength="32" autocomplete="username" placeholder="admin">

                <label for="adminPass">密码 / PASSWORD</label>
                <input id="adminPass" name="password" type="password" required autocomplete="current-password" placeholder="••••••••••">

                <button type="submit" class="primary-btn" id="adminLoginBtn">进入控制台 <span>↗</span></button>
                <p class="hint">前台入口：<a href="../index.php">index.php</a></p>
            </form>
        </section>
    </main>
<?php else: ?>
    <main class="work-main admin-main">
        <section class="work-head reveal">
            <div>
                <p class="eyebrow">CONTROL / 01</p>
                <h1>控制台<span class="head-dot">.</span></h1>
                <p class="sub">管理员 <b><?= h($adminUser) ?></b> · 数据存储于 MySQL · 卡密首次登录后 24 小时有效（未使用长期有效），每张每天限提交 1 次，下发后锁定提交功能</p>
            </div>
            <div class="head-stats" aria-label="全局统计">
                <div><span id="statPending">0</span><small>待处理</small></div>
                <div><span id="statDone">0</span><small>处理成功</small></div>
                <div><span id="statCards">0</span><small>有效卡密</small></div>
            </div>
        </section>

        <div class="new-codes" id="newCodes" hidden></div>

        <div class="tabs" role="tablist" aria-label="管理分区">
            <button type="button" class="tab is-active" data-tab="pending" role="tab" aria-selected="true">待处理 <span id="tabPending">0</span></button>
            <button type="button" class="tab" data-tab="done" role="tab" aria-selected="false">处理成功 <span id="tabDone">0</span></button>
            <button type="button" class="tab" data-tab="cards" role="tab" aria-selected="false">卡密管理 <span id="tabCards">0</span></button>
        </div>

        <section class="tab-panel" id="panel-pending" role="tabpanel">
            <div class="list-toolbar">
                <span>全部卡密用户提交的任务 · 按提交时间倒序</span>
                <button type="button" class="ghost-btn" id="refreshAdmin">↻ 刷新</button>
            </div>
            <div class="admin-list" id="pendingList">
                <div class="loading-state"><i></i> 正在载入…</div>
            </div>
        </section>

        <section class="tab-panel" id="panel-done" role="tabpanel" hidden>
            <div class="list-toolbar"><span>已下发内容的任务 · 下发后该卡密提交功能被锁定（仍可登录查看），可继续追加文件或修改链接</span></div>
            <div class="admin-list" id="doneList"></div>
        </section>

        <section class="tab-panel" id="panel-cards" role="tabpanel" hidden>
            <div class="panel cards-create-panel">
                <div class="panel-head">
                    <span class="idx">CARDS / 签发</span>
                    <h2>生成新卡密</h2>
                </div>
                <form id="cardForm" novalidate>
                    <div class="field-row">
                        <div>
                            <label for="cardCount">数量（1–100）</label>
                            <input id="cardCount" name="count" type="number" min="1" max="100" value="1">
                        </div>
                        <div>
                            <label for="cardNote">备注</label>
                            <input id="cardNote" name="note" type="text" maxlength="60" placeholder="例如：客户A">
                        </div>
                    </div>
                    <p class="form-error" id="cardErr" role="alert" hidden></p>
                    <button type="submit" class="primary-btn" id="cardBtn">生成卡密 <span>↗</span></button>
                </form>
            </div>
            <div class="card-filter-bar" id="cardFilterBar" role="tablist" aria-label="卡密状态筛选"></div>
            <div class="card-groups" id="cardGroups">
                <div class="loading-state"><i></i> 正在载入…</div>
            </div>
        </section>
    </main>
<?php endif; ?>

<!-- 工单详情侧滑面板（参考 Fabric Kit Sheet 的交互与视觉语言） -->
<div class="sheet-backdrop" id="detailBackdrop" data-state="closed" aria-hidden="true"></div>
<aside class="detail-sheet" id="detailSheet" role="dialog" aria-modal="true"
       aria-labelledby="detailTitle" aria-hidden="true" tabindex="-1">
    <div class="ds-head">
        <span class="idx">TICKET / 详情</span>
        <button type="button" class="ds-close" id="detailClose" aria-label="关闭详情">✕</button>
    </div>
    <h2 class="ds-title" id="detailTitle">任务详情</h2>
    <div class="ds-body">
        <div class="ds-row"><span class="ds-label">工单编号</span><span class="ds-val ds-mono" id="detailId"></span></div>
        <div class="ds-row"><span class="ds-label">归属卡密</span><span class="ds-val" id="detailCard"></span></div>
        <div class="ds-row"><span class="ds-label">网站名称</span><span class="ds-val" id="detailName"></span></div>
        <div class="ds-row"><span class="ds-label">提交链接</span><span class="ds-val" id="detailUrl"></span></div>
        <div class="ds-row"><span class="ds-label">提交时间</span><span class="ds-val ds-mono" id="detailTime"></span></div>
        <div id="detailDelivery"></div>
        <form class="ds-deliver" id="detailDeliverForm" enctype="multipart/form-data">
            <input type="hidden" name="ticket_id" value="">
            <div class="ds-field">
                <label>下发链接</label>
                <input type="url" name="delivery_url" maxlength="2000" placeholder="https://...">
            </div>
            <div class="ds-field">
                <label>管理员备注</label>
                <textarea name="note" rows="3" maxlength="500" placeholder="给用户的说明"></textarea>
            </div>
            <div class="ds-field">
                <label>下发文件（可多选，单个上限 50MB）</label>
                <input type="file" name="files[]" multiple>
            </div>
            <p class="form-error" role="alert" hidden></p>
            <button type="submit" class="primary-btn">确认下发 <span>↗</span></button>
        </form>
    </div>
    <div class="ds-foot">
        <button type="button" class="ghost-btn" data-close>关闭</button>
    </div>
</aside>

<script src="../assets/js/admin.js?v=20261207d" defer></script>
</body>
</html>

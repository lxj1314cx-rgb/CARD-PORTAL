<?php
/**
 * 全局配置 — 卡密任务门户
 *
 * 本文件不再保存任何明文数据库凭据。连接参数与 HMAC pepper 由
 * includes/secrets.php 从环境变量或 .private/runtime.php 读取。
 */
define('APP_NAME',    '卡密任务门户');
define('APP_VERSION', '2.1.0');
define('APP_ROOT',    dirname(__DIR__));

require_once __DIR__ . '/secrets.php';
$cpRuntime = cp_runtime_config();

/* ---------------- MySQL 连接参数（来自受保护配置） ---------------- */
define('DB_HOST',    $cpRuntime['db_host']);
define('DB_PORT',    $cpRuntime['db_port']);
define('DB_NAME',    $cpRuntime['db_name']);
define('DB_USER',    $cpRuntime['db_user']);
define('DB_PASS',    $cpRuntime['db_pass']);
define('DB_CHARSET', 'utf8mb4');
define('DB_PREFIX',  $cpRuntime['db_prefix']);

/* ---------------- 路径 ---------------- */
define('DATA_DIR',   APP_ROOT . '/data');
define('UPLOAD_DIR', DATA_DIR . '/uploads');   // 下发文件仍存文件系统

/* ---------------- 业务规则 ---------------- */
define('SESSION_NAME',      'CARD_PORTAL_SID');
define('CARD_TTL_SECONDS',  24 * 3600);         // 首次使用后 24 小时有效
define('FILE_RETENTION_SECONDS', 14 * 24 * 3600); // 卡密过期后再保留下发文件 14 天
define('LOCK_SUBMIT_ON_DELIVER', true);         // 下发后锁定提交，卡密仍可登录
define('MAX_UPLOAD_BYTES',      50 * 1024 * 1024);
define('MAX_TOTAL_UPLOAD_BYTES', 100 * 1024 * 1024);
define('POLL_INTERVAL_MS', 20000);

/* ---------------- 后台视频背景 ---------------- */
// 留空即关闭视频背景；CSP 的 media-src 会自动放行此处配置的源。
define('ADMIN_VIDEO_BG', 'https://778-1303940367.cos.ap-nanjing.myqcloud.com/Kuroha.mp4');

/** 卡密检索 pepper，不落数据库。 */
define('HMAC_SECRET', $cpRuntime['hmac_secret']);

date_default_timezone_set('Asia/Shanghai');

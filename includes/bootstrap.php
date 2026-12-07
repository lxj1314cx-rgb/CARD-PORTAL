<?php
/**
 * 统一引导：配置 + 函数 + 会话 + 安全响应头。
 * 前台/后台/接口/下载均从这里开始。
 */
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/database.php';
require_once __DIR__ . '/functions.php';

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

header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
header('Referrer-Policy: no-referrer-when-downgrade');
header('Cache-Control: no-store');

// 放行后台视频背景的源：只取 ADMIN_VIDEO_BG 的 scheme + host，避免整段 URL 拼接进 CSP。
$mediaSrc = "'self'";
if (defined('ADMIN_VIDEO_BG') && ADMIN_VIDEO_BG !== '') {
    $parts = parse_url(ADMIN_VIDEO_BG);
    if (!empty($parts['scheme']) && !empty($parts['host'])) {
        $mediaSrc .= ' ' . $parts['scheme'] . '://' . $parts['host'];
    }
}
// 字体全部走系统字体栈，不再需要外部字体域名；样式只放行本站与内联（组件需要 style 属性）。
header("Content-Security-Policy: default-src 'self'; style-src 'self' 'unsafe-inline'; font-src 'self' data:; script-src 'self'; img-src 'self' data: https:; media-src {$mediaSrc}; connect-src 'self'; object-src 'none'; base-uri 'self'; form-action 'self'; frame-ancestors 'none'");

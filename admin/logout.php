<?php
/**
 * 后台退出：只清除管理员角色，保留前台卡密用户会话。
 */
require_once dirname(__DIR__) . '/includes/bootstrap.php';

unset($_SESSION['admin'], $_SESSION['_lguard_admin']);
session_regenerate_id(true);
header('Location: index.php');
exit;

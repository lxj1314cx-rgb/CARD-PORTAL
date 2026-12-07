<?php
/**
 * 前台退出：只清除卡密角色，保留后台管理员会话。
 */
require_once __DIR__ . '/includes/bootstrap.php';

unset($_SESSION['card_id'], $_SESSION['_lguard_card']);
session_regenerate_id(true);
header('Location: index.php');
exit;

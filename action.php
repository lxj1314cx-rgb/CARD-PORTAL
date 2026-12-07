<?php
/**
 * 前台接口：登录 / 提交 / 列表（MySQL 版）。
 * 关键约束：工单归属只取自会话 card_id，接口不接受任何形式的归属参数。
 */
require_once __DIR__ . '/includes/bootstrap.php';

$op = (string)($_POST['op'] ?? '');

switch ($op) {
    case 'login': {
        csrf_require();
        login_guard('card');

        $key = normalize_card_key($_POST['card_key'] ?? '');
        if ($key === '') {
            jerr('请输入卡密', 400, 'EMPTY_KEY');
        }

        $fingerprint = card_key_fingerprint($key);
        $now         = time();
        $matched     = '';
        $reason      = 'BAD_KEY';
        $card        = null;

        // 主路径：HMAC 指纹唯一索引精确命中，不再全表扫描。
        $card = db_one(
            'SELECT id, code_hash, key_fingerprint, status, activated_at, expires_at
             FROM ' . t('cards') . ' WHERE key_fingerprint = ? LIMIT 1',
            [$fingerprint]
        );

        // 兼容迁移：仅扫描尚未补写指纹的存量卡密，命中后立即回写指纹。
        if ($card === null) {
            $legacyRows = db_all(
                'SELECT id, code_hash, key_fingerprint, status, activated_at, expires_at
                 FROM ' . t('cards') . ' WHERE key_fingerprint IS NULL'
            );
            foreach ($legacyRows as $legacy) {
                if (!password_verify($key, (string)($legacy['code_hash'] ?? ''))) {
                    continue;
                }
                $card = $legacy;
                try {
                    db_exec(
                        'UPDATE ' . t('cards') . ' SET key_fingerprint = ? WHERE id = ? AND key_fingerprint IS NULL',
                        [$fingerprint, (string)$legacy['id']]
                    );
                } catch (Throwable $e) {
                    // 指纹冲突等异常不影响本次登录。
                }
                break;
            }
        }

        if ($card !== null) {
            if (($card['status'] ?? '') !== 'active') {
                $reason = 'CARD_DISABLED';
            } elseif (!card_within_validity($card, $now)) {
                $reason = 'CARD_EXPIRED';
            } else {
                $matched = (string)$card['id'];
            }
        }

        if ($matched === '') {
            login_guard_fail('card');
            if ($reason === 'CARD_EXPIRED') {
                jerr('该卡密已过期（首次使用起 24 小时），请联系管理员续期', 403, 'CARD_EXPIRED');
            }
            if ($reason === 'CARD_DISABLED') {
                jerr('该卡密已停用，请联系管理员', 403, 'CARD_DISABLED');
            }
            jerr('卡密无效', 401, 'BAD_KEY');
        }

        // 首次使用：以本次登录时间启动 24 小时倒计时。
        if ((int)($card['activated_at'] ?? 0) === 0) {
            db_exec(
                'UPDATE ' . t('cards') . ' SET activated_at = ?, expires_at = ? WHERE id = ? AND activated_at = 0',
                [$now, $now + CARD_TTL_SECONDS, $matched]
            );
        }

        // 前后台共用同一会话：只设置本角色标记，不清空 $_SESSION，也不重置 CSRF，
        // 否则会把已登录的管理员踢出，并让已打开的后台页面 token 失效。
        session_regenerate_id(true);
        $_SESSION['card_id'] = $matched;
        unset($_SESSION['_lguard_card']);
        jok(['csrf_token' => csrf_token()], '登录成功');
    }

    case 'submit': {
        $cardId = require_user();
        csrf_require();

        $name = trim((string)($_POST['site_name'] ?? ''));
        $url  = trim((string)($_POST['site_url'] ?? ''));

        $nameLen = function_exists('mb_strlen') ? mb_strlen($name, 'UTF-8') : strlen($name);
        if ($name === '' || $nameLen > 100) {
            jerr('网站名称不能为空且不超过 100 字', 400, 'BAD_NAME');
        }
        if (!valid_url($url)) {
            jerr('请输入以 http:// 或 https:// 开头的有效链接', 400, 'BAD_URL');
        }

        $today = today();
        $now   = time();
        $id    = uid('TK');
        $pdo   = DB::pdo();

        try {
            $pdo->beginTransaction();

            // 行锁保证并发下同一卡密不会重复占用当日名额。
            $lock = $pdo->prepare(
                'SELECT last_submit_date, activated_at, expires_at, status, submit_locked
                 FROM ' . t('cards') . ' WHERE id = ? FOR UPDATE'
            );
            $lock->execute([$cardId]);
            $card = $lock->fetch(PDO::FETCH_ASSOC);

            if (!$card) {
                $pdo->rollBack();
                jerr('卡密不存在', 403, 'CARD_MISSING');
            }
            if (($card['status'] ?? '') !== 'active') {
                $pdo->rollBack();
                jerr('卡密已停用', 403, 'CARD_DISABLED');
            }
            if (!card_within_validity($card, $now)) {
                $pdo->rollBack();
                jerr('卡密已过期，无法提交', 403, 'CARD_EXPIRED');
            }
            if ((int)($card['submit_locked'] ?? 0) === 1) {
                $pdo->rollBack();
                jerr('该卡密的提交功能已停用（任务已下发完成），你仍可查看返回结果与下载文件', 403, 'SUBMIT_LOCKED');
            }
            if (($card['last_submit_date'] ?? '') === $today) {
                $pdo->rollBack();
                jerr('每张卡密每天只能提交一次任务，请明天再来', 429, 'DAILY_LIMIT');
            }

            // 兜底：旧会话尚未写入激活时间时，在提交时补做激活。
            if ((int)($card['activated_at'] ?? 0) === 0) {
                $pdo->prepare(
                    'UPDATE ' . t('cards') . ' SET activated_at = ?, expires_at = ? WHERE id = ? AND activated_at = 0'
                )->execute([$now, $now + CARD_TTL_SECONDS, $cardId]);
            }

            $stmt = $pdo->prepare(
                'INSERT INTO ' . t('tickets') .
                ' (`id`, `card_id`, `site_name`, `site_url`, `status`, `delivery_url`, `delivery_note`, `delivered_at`, `created_at`, `updated_at`)' .
                ' VALUES (?, ?, ?, ?, \'pending\', \'\', NULL, 0, ?, ?)'
            );
            $stmt->execute([$id, $cardId, $name, $url, $now, $now]);

            $pdo->prepare('UPDATE ' . t('cards') . ' SET last_submit_date = ? WHERE id = ?')->execute([$today, $cardId]);

            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            // 唯一约束/死锁等场景统一返回明确提示
            jerr('提交失败，请稍后重试：' . $e->getMessage(), 500, 'WRITE_FAIL');
        }

        jok([
            'ticket' => [
                'id'           => $id,
                'site_name'    => $name,
                'site_url'     => $url,
                'status'       => 'pending',
                'created_at'   => $now,
                'created_text' => fmt_time($now),
                'delivery'     => null,
            ],
        ], '已提交，等待处理');
    }

    case 'list': {
        $cardId = require_user();
        cleanup_expired_delivery_files();
        $rows   = db_all(
            'SELECT * FROM ' . t('tickets') . ' WHERE card_id = ? ORDER BY created_at DESC',
            [$cardId]
        );

        $ids   = array_column($rows, 'id');
        $files = [];
        if (!empty($ids)) {
            $ph     = implode(',', array_fill(0, count($ids), '?'));
            $frows  = db_all(
                'SELECT id, ticket_id, original_name, size FROM ' . t('delivery_files') .
                ' WHERE ticket_id IN (' . $ph . ') ORDER BY id ASC',
                $ids
            );
            foreach ($frows as $f) {
                $files[$f['ticket_id']][] = [
                    'id'   => (int)$f['id'],
                    'name' => (string)$f['original_name'],
                    'size' => (int)$f['size'],
                ];
            }
        }

        $tickets = [];
        foreach ($rows as $row) {
            $tickets[] = public_ticket($row, $files[$row['id']] ?? []);
        }
        jok(['tickets' => $tickets]);
    }

    default:
        jerr('未知操作', 400, 'BAD_OP');
}

<?php
/**
 * 后台接口（MySQL 版）：登录 / 全局概览 / 下发 / 卡密签发与停用。
 * 所有操作均要求管理员会话与 CSRF 校验。
 */
require_once dirname(__DIR__) . '/includes/bootstrap.php';

$op = (string)($_POST['op'] ?? '');

switch ($op) {
    case 'login': {
        csrf_require();
        login_guard('admin');
        $user = trim((string)($_POST['username'] ?? ''));
        $pass = (string)($_POST['password'] ?? '');
        $acct = db_one('SELECT username, password_hash FROM ' . t('admins') . ' ORDER BY id ASC LIMIT 1');

        $userOk = $acct !== null && hash_equals((string)($acct['username'] ?? ''), $user);
        $passOk = $acct !== null && password_verify($pass, (string)($acct['password_hash'] ?? ''));
        if (!$userOk || !$passOk) {
            login_guard_fail('admin');
            jerr('账号或密码错误', 401, 'BAD_CREDENTIAL');
        }

        // 前后台共用同一会话：只设置本角色标记，保留前台用户的 card_id 与 CSRF。
        session_regenerate_id(true);
        $_SESSION['admin'] = true;
        unset($_SESSION['_lguard_admin']);
        jok(['csrf_token' => csrf_token()], '登录成功');
    }

    case 'overview': {
        require_admin();
        cleanup_expired_delivery_files();

        $cardRows = db_all('SELECT id, code_mask, note, status, created_at, activated_at, expires_at, last_submit_date, submit_locked FROM ' . t('cards') . ' ORDER BY created_at DESC');
        $masks    = [];
        $cards    = [];
        $active   = 0;
        $now      = time();
        $today    = today();

        foreach ($cardRows as $card) {
            $id = (string)$card['id'];
            $masks[$id] = (string)($card['code_mask'] ?? '');
            $status     = (string)($card['status'] ?? 'active');
            $activated  = (int)($card['activated_at'] ?? 0);
            $expired    = $activated > 0 && (int)($card['expires_at'] ?? 0) <= $now;
            $locked     = (int)($card['submit_locked'] ?? 0) === 1;
            $lastDate   = (string)($card['last_submit_date'] ?? '');
            $usable     = $status === 'active' && !$expired;

            if ($usable) {
                $active++;
            }

            // 分类优先级：停用/过期 > 提交锁定 > 今日已提交 > 未提交。
            // 注意 last_submit_date 只保留最近一次日期，只有「今天」提交过才算已提交。
            if (!$usable) {
                $category = 'inactive';
            } elseif ($locked) {
                $category = 'locked';
            } elseif ($lastDate === $today) {
                $category = 'submitted';
            } else {
                $category = 'unused';
            }

            $cards[] = [
                'id'              => $id,
                'mask'            => (string)($card['code_mask'] ?? ''),
                'note'            => (string)($card['note'] ?? ''),
                'status'          => $status,
                'expired'         => $expired,
                'submit_locked'   => $locked,
                'category'        => $category,
                'submitted_today' => ($lastDate === $today),
                'created_text'    => fmt_time($card['created_at']),
                'activated'       => $activated > 0,
                'activated_text'  => $activated > 0 ? fmt_time($activated) : '未激活',
                'expires_text'    => $activated > 0 ? fmt_time($card['expires_at']) : '未激活 · 长期有效',
                'last_submit'     => $lastDate,
            ];
        }

        $rows    = db_all('SELECT * FROM ' . t('tickets') . ' ORDER BY created_at DESC');
        $fileMap = [];
        $allIds  = array_column($rows, 'id');
        if (!empty($allIds)) {
            $ph    = implode(',', array_fill(0, count($allIds), '?'));
            $frows = db_all(
                'SELECT id, ticket_id, original_name, size FROM ' . t('delivery_files') .
                ' WHERE ticket_id IN (' . $ph . ') ORDER BY id ASC',
                $allIds
            );
            foreach ($frows as $f) {
                $fileMap[$f['ticket_id']][] = [
                    'id'   => (int)$f['id'],
                    'name' => (string)$f['original_name'],
                    'size' => (int)$f['size'],
                ];
            }
        }

        $tickets = [];
        $pending = 0;
        foreach ($rows as $row) {
            $public = public_ticket($row, $fileMap[$row['id']] ?? []);
            $public['card_mask'] = $masks[(string)($row['card_id'] ?? '')] ?? '已失效卡密';
            if ($public['status'] === 'pending') {
                $pending++;
            }
            $tickets[] = $public;
        }

        jok([
            'tickets' => $tickets,
            'cards'   => $cards,
            'stats'   => [
                'total'       => count($tickets),
                'pending'     => $pending,
                'done'        => count($tickets) - $pending,
                'cards'       => $active,
                'cards_total' => count($cards),
            ],
        ]);
    }

    case 'deliver': {
        require_admin();
        csrf_require();

        $id      = clean_ticket_id($_POST['ticket_id'] ?? '');
        $url     = trim((string)($_POST['delivery_url'] ?? ''));
        $noteRaw = trim((string)($_POST['note'] ?? ''));
        $note    = function_exists('mb_substr') ? mb_substr($noteRaw, 0, 500) : substr($noteRaw, 0, 1500);

        if ($id === '') {
            jerr('任务编号无效', 400, 'BAD_ID');
        }
        if ($url !== '' && !valid_url($url)) {
            jerr('下发链接需为以 http:// 或 https:// 开头的有效地址', 400, 'BAD_URL');
        }

        $ticket = db_one('SELECT id FROM ' . t('tickets') . ' WHERE id = ?', [$id]);
        if (!$ticket) {
            jerr('任务不存在', 404, 'NOT_FOUND');
        }

        // 先整体校验上传，再统一落盘。
        $newFiles = [];
        if (!empty($_FILES['files']) && is_array($_FILES['files']['name'])) {
            $names = $_FILES['files']['name'];
            $total = 0;
            foreach ($names as $i => $name) {
                $err = (int)($_FILES['files']['error'][$i] ?? UPLOAD_ERR_NO_FILE);
                if ($err === UPLOAD_ERR_NO_FILE) {
                    continue;
                }
                if ($err !== UPLOAD_ERR_OK) {
                    jerr('文件上传失败：' . safe_filename((string)$name) . '（错误码 ' . $err . '）', 400, 'UPLOAD_ERR');
                }
                $size = (int)($_FILES['files']['size'][$i] ?? 0);
                if ($size > MAX_UPLOAD_BYTES) {
                    jerr('单个文件不能超过 50MB：' . safe_filename((string)$name), 400, 'TOO_LARGE');
                }
                $total += $size;
            }
            if ($total > MAX_TOTAL_UPLOAD_BYTES) {
                jerr('单次下发文件合计不能超过 100MB', 400, 'TOO_LARGE');
            }

            $dir = UPLOAD_DIR . '/' . $id;
            if (!is_dir($dir) && !@mkdir($dir, 0755, true)) {
                jerr('无法创建上传目录，请检查 data/uploads 权限', 500, 'MKDIR_FAIL');
            }

            foreach ($names as $i => $name) {
                if ((int)($_FILES['files']['error'][$i] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
                    continue;
                }
                $tmp = (string)$_FILES['files']['tmp_name'][$i];
                if (!is_uploaded_file($tmp)) {
                    continue;
                }
                $stored = bin2hex(random_bytes(16)) . '.bin';
                if (!@move_uploaded_file($tmp, $dir . '/' . $stored)) {
                    jerr('文件保存失败：' . safe_filename((string)$name), 500, 'SAVE_FAIL');
                }
                $newFiles[] = [
                    'stored' => $stored,
                    'name'   => safe_filename((string)$name),
                    'size'   => (int)($_FILES['files']['size'][$i] ?? 0),
                ];
            }
        }

        if ($url === '' && $note === '' && empty($newFiles)) {
            jerr('请至少填写下发链接、备注或上传一个文件', 400, 'EMPTY_DELIVERY');
        }

        // 所有文件已全部落盘后才开启数据库事务；事务失败时统一删除新文件。
        $pdo = DB::pdo();
        try {
            $pdo->beginTransaction();
            $now = time();

            // 取工单归属卡密，用于下发后锁定提交功能（与工单更新在同一事务内）。
            $owner = db_one('SELECT card_id FROM ' . t('tickets') . ' WHERE id = ?', [$id]);

            $pdo->prepare(
                'UPDATE ' . t('tickets') .
                ' SET status = \'done\', delivery_url = ?, delivery_note = ?, delivered_at = ?, updated_at = ?' .
                ' WHERE id = ?'
            )->execute([$url, $note, $now, $now, $id]);

            // 下发完成后只锁定提交功能，卡密本身保持有效，用户仍可登录查看结果与下载文件。
            if (LOCK_SUBMIT_ON_DELIVER && $owner) {
                $pdo->prepare(
                    'UPDATE ' . t('cards') . ' SET submit_locked = 1 WHERE id = ?'
                )->execute([$owner['card_id']]);
            }

            if (!empty($newFiles)) {
                $fstmt = $pdo->prepare(
                    'INSERT INTO ' . t('delivery_files') .
                    ' (`ticket_id`, `stored_name`, `original_name`, `size`, `created_at`) VALUES (?, ?, ?, ?, ?)'
                );
                foreach ($newFiles as $f) {
                    $fstmt->execute([$id, $f['stored'], $f['name'], $f['size'], $now]);
                }
            }
            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            foreach ($newFiles as $failed) {
                @unlink(UPLOAD_DIR . '/' . $id . '/' . $failed['stored']);
            }
            jerr('下发失败，请稍后重试：' . $e->getMessage(), 500, 'WRITE_FAIL');
        }
        jok([], '已下发，任务状态更新为处理成功');
    }

    case 'cards_create': {
        require_admin();
        csrf_require();

        $count   = max(1, min(100, (int)($_POST['count'] ?? 1)));
        $noteRaw = trim((string)($_POST['note'] ?? ''));
        $note    = function_exists('mb_substr') ? mb_substr($noteRaw, 0, 60) : substr($noteRaw, 0, 180);
        if ($note === '') {
            $note = '新卡密';
        }

        $codes = [];
        $pdo   = DB::pdo();

        try {
            $pdo->beginTransaction();
            $codes = insert_cards($pdo, $count, $note);
            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            jerr('生成失败：' . $e->getMessage(), 500, 'WRITE_FAIL');
        }
        jok(['codes' => $codes], '已生成 ' . count($codes) . ' 张卡密（首次使用前长期有效）');
    }

    case 'cards_toggle': {
        require_admin();
        csrf_require();

        $id = clean_ticket_id($_POST['card_id'] ?? '');
        if ($id === '') {
            jerr('卡密编号无效', 400, 'BAD_ID');
        }
        $ok = db_exec(
            'UPDATE ' . t('cards') .
            ' SET status = IF(status = \'active\', \'disabled\', \'active\') WHERE id = ?',
            [$id]
        );
        if ($ok < 1) {
            jerr('卡密不存在或状态未变化', 404, 'NOT_FOUND');
        }
        jok([], '卡密状态已更新');
    }

    case 'cards_unlock_submit': {
        require_admin();
        csrf_require();

        $id = clean_ticket_id($_POST['card_id'] ?? '');
        if ($id === '') {
            jerr('卡密编号无效', 400, 'BAD_ID');
        }
        // 先确认卡密存在，避免 UPDATE 未改变值时 rowCount()=0 被误判为「不存在」。
        if (!db_one('SELECT id FROM ' . t('cards') . ' WHERE id = ?', [$id])) {
            jerr('卡密不存在', 404, 'NOT_FOUND');
        }
        db_exec('UPDATE ' . t('cards') . ' SET submit_locked = 0 WHERE id = ?', [$id]);
        jok([], '已恢复该卡密的提交功能');
    }

    case 'cards_renew': {
        require_admin();
        csrf_require();

        $id = clean_ticket_id($_POST['card_id'] ?? '');
        if ($id === '') {
            jerr('卡密编号无效', 400, 'BAD_ID');
        }
        $card = db_one('SELECT activated_at, expires_at FROM ' . t('cards') . ' WHERE id = ?', [$id]);
        if (!$card) {
            jerr('卡密不存在', 404, 'NOT_FOUND');
        }

        $now = time();
        if ((int)($card['activated_at'] ?? 0) === 0) {
            // 未使用的卡密本来就没有倒计时，启用即可。
            db_exec('UPDATE ' . t('cards') . ' SET status = \'active\', expires_at = 0 WHERE id = ?', [$id]);
            jok([], '已启用，首次使用时开始 24 小时倒计时');
        }

        // 累加续期：未过期在原到期时间上 +24h，已过期则从当前时间重新起算 +24h。
        // 不改写首次激活时间（activated_at）。
        $expiresAt = (int)($card['expires_at'] ?? 0);
        $base      = ($expiresAt > $now) ? $expiresAt : $now;
        $newExpiry = $base + CARD_TTL_SECONDS;
        db_exec(
            'UPDATE ' . t('cards') . ' SET status = \'active\', expires_at = ? WHERE id = ?',
            [$newExpiry, $id]
        );
        jok([], '已累加续期 24 小时并启用');
    }

    default:
        jerr('未知操作', 400, 'BAD_OP');
}

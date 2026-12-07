/**
 * 前台交互：登录、提交、工单列表与返回区。
 * 所有服务端文本均经转义后写入 DOM，避免存储型 XSS。
 */
(function () {
  'use strict';

  var CSRF = (document.querySelector('meta[name="csrf-token"]') || {}).content || '';
  // 轮询间隔由 config.php 的 POLL_INTERVAL_MS 经 <meta> 下发；低于 1 秒时按 1 秒兜底。
  var pollMeta = document.querySelector('meta[name="poll-interval"]');
  var pollValue = parseInt((pollMeta && pollMeta.content) || '', 10);
  var POLL_MS = (isFinite(pollValue) && pollValue > 0) ? pollValue : 1000;
  var $ = function (sel, root) { return (root || document).querySelector(sel); };

  function esc(value) {
    return String(value == null ? '' : value).replace(/[&<>"']/g, function (c) {
      return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
    });
  }

  function safeUrl(value) {
    try {
      var u = new URL(String(value));
      return (u.protocol === 'http:' || u.protocol === 'https:') ? u.href : '';
    } catch (e) {
      return '';
    }
  }

  function fmtSize(bytes) {
    var n = Number(bytes) || 0;
    if (n < 1024) return n + ' B';
    if (n < 1048576) return (n / 1024).toFixed(1) + ' KB';
    if (n < 1073741824) return (n / 1048576).toFixed(1) + ' MB';
    return (n / 1073741824).toFixed(2) + ' GB';
  }

  function showError(el, message) {
    if (!el) return;
    el.textContent = message || '操作失败';
    el.hidden = false;
  }

  function clearError(el) {
    if (!el) return;
    el.textContent = '';
    el.hidden = true;
  }

  function toast(message) {
    var box = $('#toast');
    if (!box) {
      box = document.createElement('div');
      box.id = 'toast';
      box.className = 'toast';
      box.setAttribute('role', 'status');
      document.body.appendChild(box);
    }
    box.textContent = message;
    box.classList.add('show');
    clearTimeout(box._timer);
    box._timer = setTimeout(function () { box.classList.remove('show'); }, 2600);
  }

  function api(op, data) {
    var fd = new FormData();
    fd.append('op', op);
    fd.append('csrf_token', CSRF);
    Object.keys(data || {}).forEach(function (k) { fd.append(k, data[k]); });

    return fetch('action.php', {
      method: 'POST',
      body: fd,
      credentials: 'same-origin',
      headers: { 'X-Requested-With': 'fetch' }
    }).then(function (res) {
      return res.json().catch(function () { throw new Error('服务返回异常，请稍后重试'); });
    }).then(function (json) {
      if (!json.ok) {
        var err = new Error(json.msg || '操作失败');
        err.code = json.code || '';
        throw err;
      }
      return json.data || {};
    });
  }

  /* ---------- 登录 ---------- */
  var loginForm = $('#loginForm');
  if (loginForm) {
    loginForm.addEventListener('submit', function (e) {
      e.preventDefault();
      var btn = $('#loginBtn');
      var err = $('#loginErr');
      var key = $('#card_key').value.trim();
      if (!key) { showError(err, '请输入卡密'); return; }
      clearError(err);
      btn.disabled = true;
      btn.classList.add('is-loading');
      btn.textContent = '验证中…';

      api('login', { card_key: key }).then(function () {
        window.location.reload();
      }).catch(function (ex) {
        showError(err, ex.message);
        btn.disabled = false;
        btn.classList.remove('is-loading');
        btn.innerHTML = '进入工作区 <span>↗</span>';
      });
    });
  }

  /* ---------- 提交任务 ---------- */
  var submitForm = $('#submitForm');
  if (submitForm) {
    submitForm.addEventListener('submit', function (e) {
      e.preventDefault();
      var btn = $('#submitBtn');
      var err = $('#submitErr');
      var name = $('#site_name').value.trim();
      var url = $('#site_url').value.trim();
      if (!name) { showError(err, '请填写网站名称'); return; }
      if (!safeUrl(url)) { showError(err, '请填写以 http:// 或 https:// 开头的有效链接'); return; }
      clearError(err);
      btn.disabled = true;
      btn.classList.add('is-loading');
      btn.textContent = '提交中…';

      api('submit', { site_name: name, site_url: url }).then(function (data) {
        submitForm.reset();
        // 每卡每天限一次：提交后锁定按钮并同步页头计数，避免误导用户再次提交。
        btn.disabled = true;
        btn.classList.remove('is-loading');
        btn.innerHTML = '今日额度已用完 <span>↗</span>';
        var usedEl = document.getElementById('submitQuota');
        if (usedEl) usedEl.textContent = '1 / 1（已用尽）';
        toast('任务已提交，编号 ' + (data.ticket ? data.ticket.id : ''));
        loadList(true);
      }).catch(function (ex) {
        showError(err, ex.message);
        btn.disabled = false;
        btn.classList.remove('is-loading');
        btn.innerHTML = '提交任务 <span>↗</span>';
        if (ex.code === 'SUBMIT_LOCKED') {
          btn.disabled = true;
          btn.textContent = '提交功能已停用';
          loadList(true);
        }
      });
    });
  }

  /* ---------- 工单列表 ---------- */
  function emptyHTML() {
    return '<div class="empty-state"><span class="empty-mark">◇</span>' +
      '<b>还没有任务</b><p>在左侧提交网站名称与链接，条目会立即出现在这里。</p></div>';
  }

  function renderTicket(t) {
    var done = t.status === 'done';
    var d = t.delivery || {};
    var files = Array.isArray(d.files) ? d.files : [];
    var site = safeUrl(t.site_url);
    var ret = '';

    if (done) {
      var link = safeUrl(d.url || '');
      var hasContent = !!link || files.length > 0 || !!(d.note || '');
      ret = '<div class="return-zone"><div class="rz-head"><span>RETURN / 返回区</span><b>已下发</b></div>';
      if (!hasContent) {
        ret += '<p class="rz-empty">管理员已标记处理成功，但未附带内容。</p>';
      }
      if (link) {
        ret += '<div class="rz-row"><span class="rz-label">下发链接</span>' +
          '<a class="rz-link" href="' + esc(link) + '" target="_blank" rel="noopener noreferrer">' + esc(link) + ' ↗</a></div>';
      }
      if (files.length) {
        ret += '<div class="rz-row"><span class="rz-label">下发文件</span><div class="rz-files">';
        files.forEach(function (f) {
          var href = 'download.php?file=' + encodeURIComponent(f.id);
          ret += '<a class="file-btn" href="' + esc(href) + '">' +
            '<span class="file-ico">↓</span>' +
            '<span class="file-name">' + esc(f.name) + '</span>' +
            '<small>' + fmtSize(f.size) + '</small></a>';
        });
        ret += '</div></div>';
      }
      if (d.note) {
        ret += '<div class="rz-row"><span class="rz-label">管理员备注</span><p class="rz-note">' + esc(d.note) + '</p></div>';
      }
      if (d.delivered_text) {
        ret += '<div class="rz-time">下发时间 · ' + esc(d.delivered_text) + '</div>';
      }
      ret += '</div>';
    } else {
      ret = '<div class="return-zone is-pending"><div class="rz-head"><span>RETURN / 返回区</span><b>等待中</b></div>' +
        '<p class="rz-empty"><i class="pulse"></i> 管理员尚未下发内容，提交后请留意此区域。</p></div>';
    }

    return '<article class="ticket ' + (done ? 'is-done' : 'is-pending') + '">' +
      '<div class="ticket-rail"></div><div class="ticket-body">' +
      '<div class="ticket-top"><span class="ticket-id">' + esc(t.id) + '</span>' +
      '<span class="badge ' + (done ? 'badge-done' : 'badge-pending') + '">' + (done ? '● 处理成功' : '● 待处理') + '</span>' +
      '<time>' + esc(t.created_text || '') + '</time></div>' +
      '<h3 class="site-name">' + esc(t.site_name) + '</h3>' +
      (site
        ? '<a class="site-url" href="' + esc(site) + '" target="_blank" rel="noopener noreferrer">' + esc(t.site_url) + ' ↗</a>'
        : '<span class="site-url muted">' + esc(t.site_url) + '</span>') +
      ret + '</div></article>';
  }

  function loadList(manual) {
    var box = $('#ticketList');
    if (!box) return Promise.resolve();
    return api('list').then(function (data) {
      var list = data.tickets || [];
      var pending = list.filter(function (t) { return t.status === 'pending'; }).length;
      if ($('#statTotal')) $('#statTotal').textContent = list.length;
      if ($('#statPending')) $('#statPending').textContent = pending;
      if ($('#statDone')) $('#statDone').textContent = list.length - pending;
      if ($('#listCount')) $('#listCount').textContent = list.length;
      box.innerHTML = list.length ? list.map(renderTicket).join('') : emptyHTML();
    }).catch(function (ex) {
      if (ex.code === 'CARD_DISABLED' || ex.code === 'CARD_EXPIRED' || ex.code === 'CARD_MISSING' || ex.code === 'AUTH') {
        toast(ex.message + '，即将返回登录页');
        setTimeout(function () { window.location.reload(); }, 1200);
        return;
      }
      if (manual) {
        toast(ex.message);
      } else {
        box.innerHTML = '<div class="loading-state error">载入失败：' + esc(ex.message) + '</div>';
      }
    });
  }

  var refreshBtn = $('#refreshBtn');
  if (refreshBtn) {
    refreshBtn.addEventListener('click', function () {
      refreshBtn.classList.add('spinning');
      loadList(true).then(function () {
        setTimeout(function () { refreshBtn.classList.remove('spinning'); }, 300);
      });
    });
  }

  if ($('#ticketList')) {
    loadList(false);
    setInterval(function () {
      if (!document.hidden) loadList(false);
    }, POLL_MS);
    document.addEventListener('visibilitychange', function () {
      if (!document.hidden) loadList(false);
    });
  }
})();

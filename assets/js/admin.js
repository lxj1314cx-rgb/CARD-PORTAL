/**
 * 后台交互：登录、概览、下发、卡密管理。
 */
(function () {
  'use strict';

  var CSRF = (document.querySelector('meta[name="csrf-token"]') || {}).content || '';
  // 轮询间隔由 config.php 的 POLL_INTERVAL_MS 经 <meta> 下发。
  var pollMeta = document.querySelector('meta[name="poll-interval"]');
  var pollValue = parseInt((pollMeta && pollMeta.content) || '', 10);
  var POLL_MS = (isFinite(pollValue) && pollValue > 0) ? pollValue : 1000;
  var $ = function (sel, root) { return (root || document).querySelector(sel); };
  var $$ = function (sel, root) { return Array.prototype.slice.call((root || document).querySelectorAll(sel)); };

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

  function setText(sel, value) {
    var el = $(sel);
    if (el) el.textContent = value;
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

  function api(op, data, formEl) {
    var fd = formEl ? new FormData(formEl) : new FormData();
    fd.append('op', op);
    fd.append('csrf_token', CSRF);
    if (!formEl) {
      Object.keys(data || {}).forEach(function (k) { fd.append(k, data[k]); });
    }
    return fetch('action.php', {
      method: 'POST',
      body: fd,
      credentials: 'same-origin',
      headers: { 'X-Requested-With': 'fetch' }
    }).then(function (res) {
      return res.json().catch(function () { throw new Error('服务返回异常，请稍后重试'); });
    })    .then(function (json) {
      if (!json.ok) throw new Error(json.msg || '操作失败');
      var data = json.data || {};
      if (json.msg) data._msg = json.msg;
      return data;
    });
  }

  /* ---------- 管理员登录 ---------- */
  var loginForm = $('#adminLoginForm');
  if (loginForm) {
    loginForm.addEventListener('submit', function (e) {
      e.preventDefault();
      var btn = $('#adminLoginBtn');
      var err = $('#adminLoginErr');
      btn.disabled = true;
      btn.textContent = '验证中…';
      err.hidden = true;
      api('login', {
        username: $('#adminUser').value.trim(),
        password: $('#adminPass').value
      }).then(function () {
        window.location.reload();
      }).catch(function (ex) {
        err.textContent = ex.message;
        err.hidden = false;
        btn.disabled = false;
        btn.innerHTML = '进入控制台 <span>↗</span>';
      });
    });
    return;
  }

  /* ---------- 控制台 ---------- */
  var state = { tickets: [], cards: [], cardFilter: 'all' };

  function emptyHTML(title, desc) {
    return '<div class="empty-state"><span class="empty-mark">◇</span><b>' + esc(title) + '</b><p>' + esc(desc) + '</p></div>';
  }

  function ticketHTML(t, isDone) {
    // 两个区的卡片结构一致：只保留标识信息，网站名称/链接、下发结果与下发表单全部收进详情面板。
    var detailLabel = isDone ? '详情 / 修改下发 ↗' : '详情 / 下发 ↗';
    return '<article class="admin-ticket ' + (isDone ? 'is-done' : '') + '">' +
      '<div class="at-rail"></div><div class="at-body">' +
      '<div class="at-top"><span class="ticket-id">' + esc(t.id) + '</span>' +
      '<span class="owner">归属卡密 <b>' + esc(t.card_mask) + '</b></span>' +
      '<time>' + esc(t.created_text) + '</time></div>' +
      '<button type="button" class="detail-btn" data-ticket-id="' + esc(t.id) + '">' +
      esc(detailLabel) + '</button>' +
      '</div></article>';
  }

  var CARD_CATEGORIES = [
    { key: 'unused',    label: '未提交',     hint: '卡密有效，今日尚未提交任务' },
    { key: 'submitted', label: '已提交',     hint: '今日已提交，等待管理员下发' },
    { key: 'locked',    label: '已锁定',     hint: '任务已下发，提交功能锁定，仍可登录查看' },
    { key: 'inactive',  label: '已停用过期', hint: '已手动停用或超过 24 小时有效期' }
  ];

  function cardHTML(card) {
    return '<article class="card-item cat-' + esc(card.category) + '">' +
      '<div class="card-main"><span class="card-mask">' + esc(card.mask) + '</span>' +
      '<small>' + esc(card.note) + '</small>' +
      '<div class="card-tags">' +
      (card.expired ? '<span class="tag tag-inactive">已过期</span>' : '') +
      (card.status === 'disabled' ? '<span class="tag tag-inactive">已停用</span>' : '') +
      (card.submit_locked ? '<span class="tag tag-locked">提交锁定</span>' : '') +
      (card.submitted_today ? '<span class="tag tag-submitted">今日已提交</span>' : '') +
      (!card.submit_locked && !card.submitted_today && card.status === 'active' && !card.expired
        ? '<span class="tag tag-unused">可提交</span>' : '') +
      '</div></div>' +
      '<div class="card-meta">' + (card.activated ? '激活 ' + esc(card.activated_text) + '<br>到期 ' : '') + esc(card.expires_text) + '<br>' +
      (card.last_submit ? '最近提交 ' + esc(card.last_submit) : '暂无提交记录') + '</div>' +
      '<div class="card-actions">' +
      '<button type="button" class="card-toggle" data-card-id="' + esc(card.id) + '">' +
      (card.status === 'active' ? '停用' : '启用') + '</button>' +
      '<button type="button" class="card-renew" data-card-id="' + esc(card.id) + '">续期</button>' +
      (card.submit_locked
        ? '<button type="button" class="card-unlock" data-card-id="' + esc(card.id) + '">恢复提交</button>'
        : '') +
      '</div></article>';
  }

  function renderCardGroups() {
    var counts = { unused: 0, submitted: 0, locked: 0, inactive: 0 };
    state.cards.forEach(function (c) {
      if (counts[c.category] !== undefined) counts[c.category]++;
    });

    var bar = $('#cardFilterBar');
    var filter = state.cardFilter || 'all';
    bar.innerHTML = '<button type="button" class="card-filter' + (filter === 'all' ? ' is-active' : '') +
      '" data-filter="all">全部 <span>' + state.cards.length + '</span></button>' +
      CARD_CATEGORIES.map(function (c) {
        return '<button type="button" class="card-filter cat-' + c.key +
          (filter === c.key ? ' is-active' : '') + '" data-filter="' + c.key + '">' +
          c.label + ' <span>' + counts[c.key] + '</span></button>';
      }).join('');

    var visible = filter === 'all'
      ? CARD_CATEGORIES
      : CARD_CATEGORIES.filter(function (c) { return c.key === filter; });
    var groups = $('#cardGroups');

    groups.innerHTML = visible.map(function (cat) {
      var list = state.cards.filter(function (c) { return c.category === cat.key; });
      var body = list.length
        ? '<div class="admin-list">' + list.map(cardHTML).join('') + '</div>'
        : '<div class="empty-state compact"><b>暂无' + esc(cat.label) + '卡密</b></div>';
      return '<section class="card-group cat-' + cat.key + '">' +
        '<header class="card-group-head"><h3>' + esc(cat.label) +
        '<span class="group-count">' + list.length + '</span></h3>' +
        '<p>' + esc(cat.hint) + '</p></header>' + body + '</section>';
    }).join('');
  }

  function render() {
    var pending = state.tickets.filter(function (t) { return t.status === 'pending'; });
    var done = state.tickets.filter(function (t) { return t.status === 'done'; });
    var activeCards = state.cards.filter(function (c) { return c.status === 'active' && !c.expired; }).length;

    setText('#statPending', pending.length);
    setText('#statDone', done.length);
    setText('#statCards', activeCards);
    setText('#tabPending', pending.length);
    setText('#tabDone', done.length);
    setText('#tabCards', state.cards.length);

    $('#pendingList').innerHTML = pending.length
      ? pending.map(function (t) { return ticketHTML(t, false); }).join('')
      : emptyHTML('待处理区为空', '暂无用户提交的任务。');
    $('#doneList').innerHTML = done.length
      ? done.map(function (t) { return ticketHTML(t, true); }).join('')
      : emptyHTML('暂无处理成功条目', '下发内容后，任务会移动到这里。');
    renderCardGroups();
  }

  function loadOverview() {
    return api('overview').then(function (data) {
      state.tickets = data.tickets || [];
      state.cards = data.cards || [];
      render();
    }).catch(function (ex) {
      toast(ex.message);
    });
  }

  function switchTab(name) {
    $$('.tab').forEach(function (tab) {
      var active = tab.getAttribute('data-tab') === name;
      tab.classList.toggle('is-active', active);
      tab.setAttribute('aria-selected', active ? 'true' : 'false');
    });
    $$('.tab-panel').forEach(function (panel) {
      panel.hidden = panel.id !== 'panel-' + name;
    });
  }

  $$('.tab').forEach(function (tab) {
    tab.addEventListener('click', function () { switchTab(tab.getAttribute('data-tab')); });
  });

  var refreshBtn = $('#refreshAdmin');
  if (refreshBtn) {
    refreshBtn.addEventListener('click', function () {
      refreshBtn.classList.add('spinning');
      loadOverview().then(function () {
        setTimeout(function () { refreshBtn.classList.remove('spinning'); }, 300);
      });
    });
  }

  document.addEventListener('click', function (e) {
    var detailBtn = e.target.closest && e.target.closest('.detail-btn');
    if (detailBtn) {
      var tid = detailBtn.getAttribute('data-ticket-id') || '';
      var ticket = null;
      for (var i = 0; i < state.tickets.length; i++) {
        if (state.tickets[i].id === tid) { ticket = state.tickets[i]; break; }
      }
      if (ticket) {
        openDetail(ticket, detailBtn);
      } else {
        toast('工单数据未找到，请刷新后重试');
      }
      return;
    }
    if (e.target.closest && e.target.closest('#detailClose, .detail-sheet [data-close]')) {
      closeDetail();
      return;
    }
    if (e.target && e.target.id === 'detailBackdrop') {
      closeDetail();
      return;
    }
    var filterBtn = e.target.closest && e.target.closest('.card-filter');
    if (filterBtn) {
      state.cardFilter = filterBtn.getAttribute('data-filter') || 'all';
      renderCardGroups();
      return;
    }
    var cardToggle = e.target.closest && e.target.closest('.card-toggle');
    if (cardToggle) {
      cardToggle.disabled = true;
      api('cards_toggle', { card_id: cardToggle.getAttribute('data-card-id') })
        .then(function () { toast('卡密状态已更新'); return loadOverview(); })
        .catch(function (ex) { toast(ex.message); cardToggle.disabled = false; });
      return;
    }
    var cardRenew = e.target.closest && e.target.closest('.card-renew');
    if (cardRenew) {
      cardRenew.disabled = true;
      api('cards_renew', { card_id: cardRenew.getAttribute('data-card-id') })
        .then(function (data) { toast((data && data._msg) || '已累加续期 24 小时'); return loadOverview(); })
        .catch(function (ex) { toast(ex.message); cardRenew.disabled = false; });
      return;
    }
    var cardUnlock = e.target.closest && e.target.closest('.card-unlock');
    if (cardUnlock) {
      cardUnlock.disabled = true;
      api('cards_unlock_submit', { card_id: cardUnlock.getAttribute('data-card-id') })
        .then(function () { toast('已恢复提交功能'); return loadOverview(); })
        .catch(function (ex) { toast(ex.message); cardUnlock.disabled = false; });
    }
  });

  document.addEventListener('submit', function (e) {
    var form = e.target;

    // 下发表单：仅详情面板内一个，提交后关闭面板（工单会移到「处理成功」区）。
    if (form.id === 'detailDeliverForm') {
      e.preventDefault();
      var btn = form.querySelector('button[type="submit"]');
      var err = form.querySelector('.form-error');
      err.hidden = true;
      btn.disabled = true;
      btn.textContent = '下发中…';
      api('deliver', {}, form).then(function () {
        toast('下发成功，任务已完成，该卡密提交功能已锁定');
        closeDetail();
        btn.disabled = false;
        btn.innerHTML = '确认下发 <span>↗</span>';
        loadOverview();
      }).catch(function (ex) {
        err.textContent = ex.message;
        err.hidden = false;
        btn.disabled = false;
        btn.innerHTML = '确认下发 <span>↗</span>';
      });
      return;
    }

    if (form.id === 'cardForm') {
      e.preventDefault();
      var cardBtn = $('#cardBtn');
      var cardErr = $('#cardErr');
      cardErr.hidden = true;
      cardBtn.disabled = true;
      cardBtn.textContent = '生成中…';
      api('cards_create', {}, form).then(function (data) {
        var codes = (data && data.codes) || [];
        var box = $('#newCodes');
        box.innerHTML = '<div class="panel-head"><span class="idx">NEW / 新卡密</span><h2>请立即保存，明文仅显示一次</h2></div>' +
          '<textarea class="code-dump" readonly rows="' + Math.min(codes.length + 1, 12) + '" aria-label="新生成的卡密">' +
          esc(codes.join('\n')) + '</textarea>';
        box.hidden = false;
        form.reset();
        cardBtn.disabled = false;
        cardBtn.innerHTML = '生成卡密 <span>↗</span>';
        loadOverview();
        box.scrollIntoView({ behavior: 'smooth', block: 'center' });
      }).catch(function (ex) {
        cardErr.textContent = ex.message;
        cardErr.hidden = false;
        cardBtn.disabled = false;
        cardBtn.innerHTML = '生成卡密 <span>↗</span>';
      });
    }
  });

  /* ---------- 工单详情侧滑面板 ---------- */
  var sheet = $('#detailSheet');
  var backdrop = $('#detailBackdrop');
  var detailTrigger = null;

  function fillDetail(t) {
    $('#detailId').textContent = t.id || '—';
    $('#detailCard').textContent = t.card_mask || '—';
    $('#detailName').textContent = t.site_name || '—';
    $('#detailTime').textContent = t.created_text || '—';
    var urlBox = $('#detailUrl');
    var link = safeUrl(t.site_url);
    if (link) {
      urlBox.innerHTML = '<a href="' + esc(link) + '" target="_blank" rel="noopener noreferrer">' + esc(t.site_url) + ' ↗</a>';
    } else {
      urlBox.textContent = t.site_url || '—';
    }

    // 回填下发表单：已下发过则带出原链接与备注，可修改并追加文件。
    var delivery = t.delivery || {};
    var form = $('#detailDeliverForm');
    if (form) {
      form.querySelector('[name="ticket_id"]').value = t.id || '';
      form.querySelector('[name="delivery_url"]').value = safeUrl(delivery.url || '') || '';
      form.querySelector('[name="note"]').value = delivery.note || '';
      var fileInput = form.querySelector('[name="files[]"]');
      if (fileInput) fileInput.value = '';
      var err = form.querySelector('.form-error');
      if (err) err.hidden = true;

      // 已下发结果摘要
      var box = $('#detailDelivery');
      if (box) {
        var parts = [];
        if (linkForDisplay(delivery.url)) {
          parts.push('<span>下发链接 · <a href="' + esc(linkForDisplay(delivery.url)) + '" target="_blank" rel="noopener noreferrer">' + esc(delivery.url) + ' ↗</a></span>');
        }
        var dFiles = Array.isArray(delivery.files) ? delivery.files : [];
        if (dFiles.length) {
          parts.push('<span>下发文件 · ' + dFiles.length + ' 个：' + esc(dFiles.map(function (f) { return f.name; }).join('、')) + '</span>');
        }
        if (delivery.note) {
          parts.push('<span>备注 · ' + esc(delivery.note) + '</span>');
        }
        if (delivery.delivered_text) {
          parts.push('<span>下发时间 · ' + esc(delivery.delivered_text) + '</span>');
        }
        box.innerHTML = parts.length
          ? '<div class="ds-row"><span class="ds-label">下发结果</span><span class="ds-val ds-delivery">' + parts.join('') + '</span></div>'
          : '';
      }
    }
  }

  function linkForDisplay(value) {
    return safeUrl(value || '');
  }

  function openDetail(t, trigger) {
    if (!sheet || !backdrop) return;
    fillDetail(t);
    detailTrigger = trigger || null;
    sheet.setAttribute('aria-hidden', 'false');
    sheet.setAttribute('data-open', '');
    backdrop.setAttribute('data-state', 'open');
    backdrop.setAttribute('aria-hidden', 'false');
    sheet.focus({ preventScroll: true });
  }

  function closeDetail() {
    if (!sheet || !backdrop || !sheet.hasAttribute('data-open')) return;
    sheet.removeAttribute('data-open');
    sheet.setAttribute('aria-hidden', 'true');
    backdrop.setAttribute('data-state', 'closed');
    backdrop.setAttribute('aria-hidden', 'true');
    // 轮询可能已重渲染列表，触发按钮若已脱离文档则不再尝试聚焦。
    if (detailTrigger && detailTrigger.focus && detailTrigger.isConnected) {
      detailTrigger.focus({ preventScroll: true });
    }
    detailTrigger = null;
  }

  // Escape 关闭；Tab 焦点锁在面板内。
  document.addEventListener('keydown', function (e) {
    if (!sheet || !sheet.hasAttribute('data-open')) return;
    if (e.key === 'Escape') { e.preventDefault(); closeDetail(); return; }
    if (e.key !== 'Tab') return;
    var focusable = $$('button:not([disabled]), a[href], input:not([disabled]):not([type="hidden"]), textarea:not([disabled]), select:not([disabled])', sheet)
      .filter(function (el) { return el.offsetParent !== null; });
    if (!focusable.length) return;
    var first = focusable[0], last = focusable[focusable.length - 1];
    if (e.shiftKey && (document.activeElement === first || document.activeElement === sheet)) {
      e.preventDefault(); last.focus();
    } else if (!e.shiftKey && document.activeElement === last) {
      e.preventDefault(); first.focus();
    }
  });

  if ($('#pendingList')) {
    loadOverview();
    setInterval(function () {
      if (!document.hidden) loadOverview();
    }, POLL_MS);
    document.addEventListener('visibilitychange', function () {
      if (!document.hidden) loadOverview();
    });
  }
})();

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
  var state = { tickets: [], cards: [], cardFilter: 'all', cardQuery: '', cardPage: 1 };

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

  var CARD_PAGE_SIZE = 6;

  function cardMatches(card, q) {
    if (!q) return true;
    var hay = [card.mask || '', card.note || '', card.id || ''].join(' ').toLowerCase();
    return hay.indexOf(q) >= 0;
  }

  function renderCardGroups() {
    var filter = state.cardFilter || 'all';
    var q = (state.cardQuery || '').trim().toLowerCase();

    var counts = { unused: 0, submitted: 0, locked: 0, inactive: 0 };
    state.cards.forEach(function (c) {
      if (counts[c.category] !== undefined) counts[c.category]++;
    });

    // 先按分类与关键词过滤，再按分类顺序稳定排列
    var order = { unused: 0, submitted: 1, locked: 2, inactive: 3 };
    var filtered = state.cards.filter(function (c) {
      if (filter !== 'all' && c.category !== filter) return false;
      return cardMatches(c, q);
    });
    filtered.sort(function (a, b) { return (order[a.category] || 0) - (order[b.category] || 0); });

    // 分页
    var pages = Math.max(1, Math.ceil(filtered.length / CARD_PAGE_SIZE));
    if (state.cardPage > pages) state.cardPage = pages;
    if (state.cardPage < 1) state.cardPage = 1;
    var start = (state.cardPage - 1) * CARD_PAGE_SIZE;
    var slice = filtered.slice(start, start + CARD_PAGE_SIZE);

    var summary = $('#cardsSummary');
    if (summary) {
      summary.textContent = filtered.length === state.cards.length
        ? '共 ' + state.cards.length + ' 张 · 按创建时间倒序'
        : '筛选出 ' + filtered.length + ' / ' + state.cards.length + ' 张';
    }

    var bar = $('#cardFilterBar');
    bar.innerHTML = '<button type="button" class="card-filter' + (filter === 'all' ? ' is-active' : '') +
      '" data-filter="all">全部 <span>' + state.cards.length + '</span></button>' +
      CARD_CATEGORIES.map(function (c) {
        return '<button type="button" class="card-filter cat-' + c.key +
          (filter === c.key ? ' is-active' : '') + '" data-filter="' + c.key + '">' +
          c.label + ' <span>' + counts[c.key] + '</span></button>';
      }).join('');

    var groups = $('#cardGroups');
    if (!slice.length) {
      groups.innerHTML = q
        ? emptyHTML('没有匹配的卡密', '换个关键词，或清空搜索框。')
        : (filter === 'all'
          ? emptyHTML('还没有卡密', '用上方「批量签发卡密」生成。')
          : emptyHTML('该分类下暂无卡密', '切换其他筛选看看。'));
    } else {
      // 同一页里按分类切成若干段，每段保留原来的分组表头
      var runs = [];
      slice.forEach(function (card) {
        var last = runs[runs.length - 1];
        if (last && last.key === card.category) {
          last.cards.push(card);
        } else {
          runs.push({ key: card.category, cards: [card] });
        }
      });

      groups.innerHTML = runs.map(function (run) {
        var meta = null;
        CARD_CATEGORIES.forEach(function (c) { if (c.key === run.key) meta = c; });
        var label = meta ? meta.label : run.key;
        var hint = meta ? meta.hint : '';
        var totalInCat = filtered.filter(function (c) { return c.category === run.key; }).length;
        return '<section class="card-group cat-' + run.key + '">' +
          '<header class="card-group-head"><h3>' + esc(label) +
          '<span class="group-count">' + totalInCat + '</span></h3>' +
          '<p>' + esc(hint) + '</p></header>' +
          '<div class="admin-list">' + run.cards.map(cardHTML).join('') + '</div></section>';
      }).join('');
    }

    // 把分页状态回传给搜索/翻页控件
    window.dispatchEvent(new CustomEvent('fk:cards-pageinfo', {
      detail: { page: state.cardPage, pages: pages, total: filtered.length }
    }));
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
        // 详情面板由 Fabric Kit 的 Sheet 渲染（assets/dist/app.js），这里只投递数据。
        window.dispatchEvent(new CustomEvent('fk:open-ticket', {
          detail: { ticket: ticket, trigger: detailBtn }
        }));
      } else {
        toast('工单数据未找到，请刷新后重试');
      }
      return;
    }
    var filterBtn = e.target.closest && e.target.closest('.card-filter');
    if (filterBtn) {
      state.cardFilter = filterBtn.getAttribute('data-filter') || 'all';
      state.cardPage = 1;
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

  });

  /* ---------- 新卡密展示（由 Fabric Kit Popover 生成后抛回） ---------- */
  function showNewCodes(codes) {
    var box = $('#newCodes');
    if (!box) return;
    box.innerHTML = '<div class="panel-head"><span class="idx">NEW / 新卡密</span><h2>请立即保存，明文仅显示一次</h2></div>' +
      '<textarea class="code-dump" readonly rows="' + Math.min(codes.length + 1, 12) + '" aria-label="新生成的卡密">' +
      esc(codes.join('\n')) + '</textarea>';
    box.hidden = false;
    box.scrollIntoView({ behavior: 'smooth', block: 'center' });
  }

  window.addEventListener('fk:cards-created', function (e) {
    var codes = (e.detail && e.detail.codes) || [];
    if (!codes.length) return;
    toast('已生成 ' + codes.length + ' 张卡密');
    showNewCodes(codes);
    loadOverview();
  });

  /* ---------- 搜索与翻页（控件由 Fabric Kit 组件渲染） ---------- */
  window.addEventListener('fk:cards-filter', function (e) {
    state.cardQuery = (e.detail && e.detail.query) || '';
    state.cardPage = 1;
    renderCardGroups();
  });

  window.addEventListener('fk:cards-page', function (e) {
    var next = (e.detail && e.detail.page) || 1;
    if (next === state.cardPage) return;
    state.cardPage = next;
    renderCardGroups();
  });

  /* ---------- 下发结果回调（面板由 Fabric Kit Sheet 渲染） ---------- */
  window.addEventListener('fk:delivered', function () {
    toast('下发成功，任务已完成，该卡密提交功能已锁定');
    loadOverview();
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

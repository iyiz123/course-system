/**
 * 教务选课系统 · 公共脚本
 *
 * 各页面原本各自复制了一份 $ / esc / toast，逻辑完全相同。
 * 抽到这里以后，改一处全站生效，也避免版本漂移。
 *
 * 加载顺序：必须在本页的 <script> 之前引入（放在 <head> 里 app.css 之后）。
 */
(function () {
  'use strict';

  /** 选择单个元素 */
  window.$ = function (sel) { return document.querySelector(sel); };

  /** 选择多个元素 */
  window.$$ = function (sel) { return document.querySelectorAll(sel); };

  /**
   * HTML 转义。只转义 & < > " 四个字符，因为所有属性都用双引号包裹，
   * 单引号不转义也不会造成逃逸。
   */
  window.esc = function (s) {
    return String(s == null ? '' : s).replace(/[&<>"]/g, function (c) {
      return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' }[c];
    });
  };

  /**
   * 顶部轻提示。样式由 app.css 的 .toast 提供，页面里需要有
   * <div class="toast" id="toast"></div>。
   * @param {string} msg 文案
   * @param {string} type 'ok' | 'err' | ''
   */
  window.toast = function (msg, type) {
    var el = document.getElementById('toast');
    if (!el) { console.log('[toast] ' + msg); return; }
    type = type || '';
    el.textContent = msg;
    el.className = 'toast show ' + type;
    clearTimeout(el._t);
    el._t = setTimeout(function () { el.className = 'toast ' + type; }, 2400);
  };

  /**
   * 带统一错误处理的 fetch。
   * - 自动带 cookie
   * - 非 JSON 响应包装成 {code:-1}
   * - 401 直接跳登录页
   * @param {string} url
   * @param {object} [opt] fetch 选项
   * @returns {Promise<object>}
   */
  window.apiJson = async function (url, opt) {
    opt = opt || {};
    opt.credentials = opt.credentials || 'same-origin';
    var r = await fetch(url, opt);
    var j;
    try {
      j = await r.json();
    } catch (e) {
      j = { code: -1, msg: '服务返回异常（HTTP ' + r.status + '）' };
    }
    if (r.status === 401 && url.indexOf('/api/login') === -1) {
      location.href = '/login.html';
      throw new Error('未登录');
    }
    return j;
  };
})();

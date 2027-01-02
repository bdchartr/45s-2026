/**
 * js/api.js
 * Shared fetch wrapper and refresh-guard helper for lobby, game, and player pages.
 *
 * Requires FF.init() to be called once per page (before any FF.api() calls) to
 * supply the base path and a function that returns the current CSRF token.
 *
 * Public API (on window.FF):
 *   FF.basePath                           '' at 45s.wkapp.com, '/45' at wkapp.com/45/
 *   FF.safeNext(raw)                      → a page of the game to go to after sign-in, or null
 *   FF.init({ basePath, getCsrfToken })
 *   FF.api(path, method, body, withCsrf)  → Promise<data>
 *   FF.createRefreshGuard(fn)             → guardedFn
 *
 * Errors thrown by FF.api():
 *   - Non-2xx:  Error with human message from server (message → code → error → http_NNN)
 *   - Timeout:  Error('timeout') after FETCH_TIMEOUT_MS
 *   - Network:  raw fetch rejection propagated as-is
 */

(function (global) {
  'use strict';

  var FETCH_TIMEOUT_MS = 10000;

  // The folder this page is in: the same code serves both addresses.
  var basePath = global.location ? global.location.pathname.replace(/\/[^\/]*$/, '') : '';

  /**
   * Where to go after sign-in: only a page of this game. Links made at the old
   * address (/45/game.html?…) work at the new one.
   * @param {*} raw - the 'next' query parameter
   * @returns {string|null}
   */
  function safeNext(raw) {
    var m = typeof raw === 'string' && /^(?:\/45)?\/((?:lobby|game|player|admin)\.html(?:[?#].*)?)$/.exec(raw);
    return m ? basePath + '/' + m[1] : null;
  }

  var _basePath      = basePath;
  var _getCsrfToken  = function () { return ''; };

  /**
   * Configure the shared wrapper.
   * @param {object} opts
   * @param {string} opts.basePath       - defaults to FF.basePath
   * @param {function} opts.getCsrfToken - returns the current CSRF token string
   */
  function init(opts) {
    if (opts && opts.basePath !== undefined) _basePath = opts.basePath;
    if (opts && typeof opts.getCsrfToken === 'function') _getCsrfToken = opts.getCsrfToken;
  }

  /**
   * Fetch wrapper: same-origin credentials, JSON headers, CSRF when requested,
   * AbortController-based 10-second timeout, structured error on non-OK response.
   *
   * @param {string}  path      - API path, e.g. '/api/auth/me'
   * @param {string}  [method]  - HTTP method (default 'GET')
   * @param {*}       [body]    - Request body (JSON-serialised when not null/undefined)
   * @param {boolean} [withCsrf] - Include X-CSRF-Token header when true
   * @returns {Promise<*>} Parsed JSON response data
   */
  async function api(path, method, body, withCsrf) {
    var ctrl    = new AbortController();
    var timerId = setTimeout(function () { ctrl.abort(); }, FETCH_TIMEOUT_MS);

    var headers = { 'Content-Type': 'application/json' };
    if (withCsrf) {
      var tok = _getCsrfToken();
      if (tok) headers['X-CSRF-Token'] = tok;
    }

    var opts = {
      method: method || 'GET',
      credentials: 'same-origin',
      headers: headers,
      signal: ctrl.signal,
    };
    if (body !== undefined && body !== null) opts.body = JSON.stringify(body);

    var res, data;
    try {
      res = await fetch(_basePath + path, opts);
    } catch (fetchErr) {
      // AbortError means our timeout fired; translate to a clean message
      if (fetchErr && fetchErr.name === 'AbortError') {
        throw new Error('timeout');
      }
      throw fetchErr;
    } finally {
      clearTimeout(timerId);
    }

    data = await res.json().catch(function () { return {}; });

    if (!res.ok) {
      // Action endpoints return { ok:false, code, message }; auth/system
      // endpoints use { ok:false, error }. Prefer the human-readable
      // message, fall back to code, then the legacy error field.
      var msg = (data && (data.message || data.code || data.error))
                || ('http_' + res.status);
      var err = new Error(msg);
      // Attach the machine-readable code (if present) so callers can map it to
      // a friendly string without having to parse the human message text.
      if (data && data.code) err.serverCode = data.code;
      throw err;
    }
    return data;
  }

  /**
   * Wraps an async refresh function with the "debounced-guard" pattern used
   * throughout these pages:
   *   - If a run is already in progress, queue exactly one re-run.
   *   - Always release the lock in finally.
   *   - After releasing, run the queued re-run if one was requested.
   *
   * Usage:
   *   var refreshLobby = FF.createRefreshGuard(async function () { ... });
   *   refreshLobby();  // safe to call concurrently
   *
   * @param {function} fn - async function to guard
   * @returns {function} guarded wrapper
   */
  function createRefreshGuard(fn) {
    var running    = false;
    var needsRerun = false;

    function guardedRefresh() {
      if (running) {
        needsRerun = true;
        // Resolve immediately; the queued re-run will fetch the latest state
        return Promise.resolve();
      }
      running    = true;
      needsRerun = false;

      return fn()
        .catch(function () {
          // errors are expected to be handled inside fn(); swallow any that leak
        })
        .finally(function () {
          running = false;
          if (needsRerun) guardedRefresh();
        });
    }

    return guardedRefresh;
  }

  global.FF = {
    basePath:           basePath,
    safeNext:           safeNext,
    init:               init,
    api:                api,
    createRefreshGuard: createRefreshGuard,
  };

}(window));

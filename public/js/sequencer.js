/**
 * js/sequencer.js
 * Presentation sequencer for the game board page: a strictly-sequential
 * queue of presentation steps plus a timer registry, so animations and
 * modals can never race each other or leak timers across refreshes.
 *
 * A step is a plain object: { name: string, run: function (ctx) { ... } }.
 * Steps run one at a time, in enqueue order. run() receives a context and
 * MUST eventually call ctx.done() — synchronously or from a timer — to let
 * the next step start.
 *
 * ctx API (valid only while the step is current):
 *   ctx.setTimeout(fn, ms) → id   registered timer; cleared automatically
 *                                 when the step finishes or is cancelled
 *   ctx.clearTimeout(id)          clear one registered timer early
 *   ctx.addCleanup(fn)            teardown hook, run only when the step is
 *                                 cancelled mid-flight (cancelAll)
 *   ctx.done()                    mark the step complete (idempotent)
 *
 * Sequencer API (returned by FF.createSequencer()):
 *   enqueue(step)        append a step; starts immediately when idle
 *   isBusy()             true while a step is running or queued
 *   currentStepName()    name of the running step, or null
 *   onIdle(fn)           run fn now if idle, else once after the queue drains
 *   setTimeout(fn, ms)   "loose" presentation timer owned by the sequencer,
 *                        for transient effects outside any step (e.g. the
 *                        local card-flight on play); cleared by cancelAll()
 *   clearTimeout(id)     clear one loose timer
 *   cancelAll()          hard teardown: drop queued steps, cancel the current
 *                        step (clearing its timers and running its cleanups),
 *                        clear loose timers, then flush onIdle callbacks
 */

(function (global) {
  'use strict';

  function createSequencer() {
    var queue         = [];
    var current       = null;   // { step, ctx, timers, cleanups, finished }
    var looseTimers   = [];
    var idleCallbacks = [];
    var pumping       = false;

    function isBusy() {
      return current !== null || queue.length > 0;
    }

    function flushIdleCallbacks() {
      while (!isBusy() && idleCallbacks.length > 0) {
        var fn = idleCallbacks.shift();
        try { fn(); } catch (e) { console.error('sequencer onIdle callback failed', e); }
      }
    }

    function makeContext(entry) {
      return {
        setTimeout: function (fn, ms) {
          var id = global.setTimeout(function () {
            var idx = entry.timers.indexOf(id);
            if (idx !== -1) entry.timers.splice(idx, 1);
            if (entry.finished) return; // step already done/cancelled
            try { fn(); }
            catch (e) { console.error('sequencer step timer failed (' + entry.step.name + ')', e); }
          }, ms);
          entry.timers.push(id);
          return id;
        },
        clearTimeout: function (id) {
          global.clearTimeout(id);
          var idx = entry.timers.indexOf(id);
          if (idx !== -1) entry.timers.splice(idx, 1);
        },
        addCleanup: function (fn) {
          entry.cleanups.push(fn);
        },
        done: function () {
          finishEntry(entry, false);
        },
      };
    }

    function finishEntry(entry, cancelled) {
      if (entry.finished) return;
      entry.finished = true;
      while (entry.timers.length > 0) global.clearTimeout(entry.timers.pop());
      if (cancelled) {
        while (entry.cleanups.length > 0) {
          var fn = entry.cleanups.pop();
          try { fn(); }
          catch (e) { console.error('sequencer cleanup failed (' + entry.step.name + ')', e); }
        }
      } else {
        entry.cleanups.length = 0;
      }
      if (current === entry) current = null;
      if (!cancelled) pump();
    }

    function pump() {
      if (pumping) return; // re-entrant done() during run(); outer loop continues
      pumping = true;
      try {
        while (current === null && queue.length > 0) {
          var step  = queue.shift();
          var entry = { step: step, ctx: null, timers: [], cleanups: [], finished: false };
          current   = entry;
          entry.ctx = makeContext(entry);
          try {
            step.run(entry.ctx);
          } catch (e) {
            console.error('sequencer step failed (' + step.name + ')', e);
            finishEntry(entry, false);
          }
          // If run() called ctx.done() synchronously, current is null again
          // and the loop advances; otherwise wait for a timer to finish it.
        }
      } finally {
        pumping = false;
      }
      flushIdleCallbacks();
    }

    function enqueue(step) {
      queue.push(step);
      pump();
    }

    function cancelAll() {
      queue.length = 0;
      if (current) finishEntry(current, true);
      while (looseTimers.length > 0) global.clearTimeout(looseTimers.pop());
      flushIdleCallbacks();
    }

    function onIdle(fn) {
      if (!isBusy()) {
        try { fn(); } catch (e) { console.error('sequencer onIdle callback failed', e); }
        return;
      }
      idleCallbacks.push(fn);
    }

    function looseSetTimeout(fn, ms) {
      var id = global.setTimeout(function () {
        var idx = looseTimers.indexOf(id);
        if (idx !== -1) looseTimers.splice(idx, 1);
        try { fn(); } catch (e) { console.error('sequencer timer failed', e); }
      }, ms);
      looseTimers.push(id);
      return id;
    }

    function looseClearTimeout(id) {
      global.clearTimeout(id);
      var idx = looseTimers.indexOf(id);
      if (idx !== -1) looseTimers.splice(idx, 1);
    }

    return {
      enqueue:         enqueue,
      isBusy:          isBusy,
      currentStepName: function () { return current ? current.step.name : null; },
      onIdle:          onIdle,
      setTimeout:      looseSetTimeout,
      clearTimeout:    looseClearTimeout,
      cancelAll:       cancelAll,
    };
  }

  global.FF = global.FF || {};
  global.FF.createSequencer = createSequencer;

}(window));

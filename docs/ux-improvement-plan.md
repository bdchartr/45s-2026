# UX Improvement Plan: Board UI, Game Flow, Four-Human Play

Status: Round 1 (S1–S6) implemented 2026-07-07 — commits e949b02 (S1/S2/S6),
9abecb2 (S3), b20c529 (S4/S5). Round 2 (O1–O4) implemented 2026-07-08 —
commits 1b25b39 (O1 sequencer, Fable), ff33919 (O2 grid layout), 01fd77e
(O3/O4 server: AI lock, poll_events, presence; migration applied to prod),
a48f974 (O3/O4 client: incremental polling, away badges, turn chime/banner/
reminder). Round 3 (S7–S11) proposed. Awaiting deploy + live smoke test. Based on a full code review
of `public/game.html`,
`public/lobby.html`, `public/player.html`, `public/player-modal.js`, `Routes.php`,
and `GameRuntimeService.php`.

Tasks are tagged **[Opus]** (architectural, cross-cutting, judgment-heavy) or
**[Sonnet]** (well-scoped, mechanically specifiable). Line numbers refer to the
files as of commit `cf8c0d7`.

## Review summary

**Board UI.** `game.html` is a 3,280-line monolith (CSS lines 7–1118, JS
1182–3279). The layout is absolute-positioning + magic numbers: the south hand
tray overlaps the felt via `margin-top: -132px` (line 557, re-tuned to `-86px`
per breakpoint), the center trick area is sized by fragile
`min(360px, calc(100% - 420px))` expressions (744–746), and four unnamed media
queries (1047–1117) re-tune overlaps by trial and error. Card dimensions are
hardcoded a second time in JS (`fw = 42, fh = 60` at 2922–2926 and 3008–3016)
instead of reading the CSS variables that exist for this. Z-indices are ad hoc
(0, 1, 3, 5, 6, 8, 10, 20, 21, 997, 999) — animated fly-cards (`z-index: 999`,
line 817) render **on top of** the hand-result modal (`z-index: 21`, line 380).
Touch targets are small (38×54px opponent cards, unpadded overlay buttons at
1885–1890). Cards are text-drawn (unicode suits) with no shared type scale
(9px–56px fonts).

**Game flow.** The client is fully server-authoritative (good — no optimistic
updates to roll back) but synchronizes by refetching the *entire* state +
up-to-300-event log every 2 s (`refreshAll`, 2775–2842; interval at 3273). Phase
logic is checked independently in ~10 render functions. Sequencing is done with
ad-hoc boolean gates (`handResultActive` at 1533 suppresses the bid overlay
until the score modal is dismissed) and setTimeout chains with hand-tuned
millisecond constants (trick animation 1475–1495). `app.actionInProgress`
(1201) has no timeout — a hung POST freezes the buttons forever; `api()`
(2110–2131) has no fetch timeout or retry. The `api()` wrapper and refresh-guard
are duplicated across game.html, lobby.html, and player.html. Server-side, AI
turns run inside `GET /api/game/get_state` (Routes.php:1184 →
`runAiTurns`, GameRuntimeService.php:894–935) with no lock — multiple clients
polling concurrently can race. An incremental `/api/game/poll_events` endpoint
exists (Routes.php:1252–1280) but is unused.

**Four-human play.** 4H games work end-to-end, but: `game_players.connected` is
never updated after join (no presence/disconnect detection); there is no
"your turn" sound/banner/notification; inviting 3 specific people takes ~18
taps and "Copy invite link" (lobby.html:2122–2130) copies the *lobby* URL, not
a joinable game link; illegal plays are rejected with raw server codes and no
explanation ("why can't I play that?"); there's no misclick protection, no way
to review the last trick, no dealer-next reminder, and no "one more set loses
the game" warning.

---

## Round 1 — Quick wins (Sonnet, independent of any redesign)

### S1. Z-index scale + stacking fix [Sonnet]
Define tokens in `:root` — `--z-felt: 0; --z-cards: 10; --z-overlay: 100;
--z-flight: 200; --z-modal: 300; --z-toast: 400` — and replace every literal
z-index in game.html (291, 380, 756, 817, 834, and the scattered 3/5/6/8/10/20/21).
Flight cards must sit **below** modals.
*Accept:* trick-sweep cards can no longer cross the hand-result modal; grep
finds no numeric z-index outside `:root`.

### S2. Single source of truth for card dimensions [Sonnet]
Deal/kitty/flight animations hardcode `fw = 42, fh = 60` (game.html:2922–2926,
3008–3016) while `getTableCardMetrics()` (1287–1291) already reads
`--table-card-width/height`. Route all JS animation sizing through one helper
that reads CSS variables; delete the literals, including magic offsets like
`(k - 1) * 16`.
*Accept:* changing `--table-card-width` in CSS resizes dealt/flying cards with
no JS edit.

### S3. Shared `api.js` + network hardening [Sonnet]
Extract the triplicated `api()` wrapper (game.html:2110–2131, lobby.html:~197,
player.html:~197) and the refresh-guard pattern (game.html:2776–2841,
lobby.html:2229–2286) into `public/js/api.js`. Add: `AbortController` timeout
(~10 s) on all fetches; a `finally`-based failsafe so `app.actionInProgress`
(1201) can never stay stuck after a hung request; a visible "reconnecting…"
status when consecutive polls fail.
*Accept:* killing the server mid-game shows "reconnecting…" and the UI recovers
when it returns; a hung POST re-enables buttons within the timeout.

### S4. Friendly illegal-move feedback [Sonnet]
Server rejections surface as raw codes ("Play failed: seat_ownership_required").
Map every rejection code from `handlePlayCard` / `handleSubmitBid` /
`handleDiscardCards` (Routes.php:69–710) to plain language keyed for a
9-year-old: "You have to follow hearts this trick", "Only the dealer can do
that", "Trump hasn't been broken yet — lead something else." Add a brief shake
animation on the rejected card and keep it in the hand (rejection restore is at
game.html:2181).
*Accept:* every 409 path shows a human sentence, never a code string.

### S5. Game-specific invite links [Sonnet]
"Copy invite link" (lobby.html:2122–2130) copies the lobby URL. Make it copy
`…/45/game.html?game_id=<id>&join=1`; on load, if signed in and a human seat is
open (or the viewer is invited), auto-join via `/api/lobby/join_game`; if
signed out, bounce through the lobby auth screen and return. This collapses the
~18-tap invite flow to "text grandma a link, she taps it."
*Accept:* a signed-out invitee reaches their seat with one link tap + login.

### S6. Dead code / masking cleanup [Sonnet]
Remove `actionHint` remnants (game.html:2703/1703), replace the
`opacity: 0` hand-masking during deal (2265) with hiding the `.hand` element,
and delete the duplicated read-only mini-hand markup noted at 1865–1899.

## Round 2 — Architecture (Opus)

### O1. Client presentation state machine + animation sequencer [Opus]
The core "hacky game flow" fix. Today: ~10 render functions each parse
`current_phase` independently; overlay visibility is gated by ad-hoc booleans
(`handResultActive` 1533/1661/1772; `actionInProgress` 1760); animations are
setTimeout chains with hand-summed constants (1475–1495) that leak timers on
refresh and can be raced by the next poll.

Replace with:
- A single **derived UI state** function: (server state, events, animation
  queue) → { which overlay, which banner, hand interactivity }. One place
  decides what's on screen; render functions become pure consumers.
- An **animation/event queue**: new events (deal, kitty, card_played,
  trick_won, hand_scored) enqueue presentation steps; steps run sequentially
  with their own durations; polling appends to the queue instead of racing it.
  The hand-result modal is just a queue step that pauses until dismissed — the
  `handResultActive` flag and the delay-summing at 1654 disappear.
- Timer registry with teardown so a refresh or new trick cancels cleanly
  (extends `app.trickAnimationTimers`).

*Accept:* bid overlay can never appear before the score modal is dismissed, by
construction; no `setTimeout` outside the sequencer; a poll arriving
mid-animation defers rather than re-renders.

### O2. Board layout rebuild: grid + design tokens [Opus]
Replace the absolute-position layout with CSS Grid: a 3×3 board grid (north row
/ west–center–east row / south row), the south tray as a grid row instead of
`margin-top: -132px` (557), center trick area sized by grid track instead of
`min(360px, calc(100% - 420px))` (744). Introduce design tokens: one
`--card-unit` scale that derives all three card sizes (38/62/92px today), a
named breakpoint set replacing the four unnamed queries (1047–1117), a type
scale replacing the 9px–56px free-for-all, and consistent use of `--red-card`
(hardcoded `#b91c1c` at 1928). Consolidate the two competing turn-pulse
animations (203–218 vs 237) into one clear treatment. Keep the existing visual
language (felt, DM Serif Display, gold trump accents) — this is a re-plumb, not
a re-theme. `animations.html` remains the motion-timing reference.
*Accept:* no negative margins; no absolute positioning except flight cards and
the trick center; layout holds from 375px portrait to 1440px desktop; card
sizes derive from one token.

### O3. Sync upgrade + AI-turn locking [Opus]
- Client: switch the 2 s full-state poll to incremental `since_seq` polling
  using the already-built `/api/game/poll_events` (Routes.php:1252–1280), with
  a periodic full-state reconcile; back off when the tab is hidden; fetch full
  state on visibilitychange. (SSE is the stretch goal; incremental polling is
  fine on shared PHP hosting.)
- Server: `runAiTurns()` runs inside every `get_state` call (Routes.php:1184)
  with no concurrency guard — four humans polling every 2 s means overlapping
  invocations. Wrap it in a per-game advisory lock (MySQL `GET_LOCK` or a
  claimed-at column) so only one request advances AI at a time.
*Accept:* steady-state bandwidth drops (no 300-event refetch per poll); two
concurrent `get_state` calls cannot both dispatch an AI move (add a test).

### O4. Presence, turn salience, and away handling for 4H games [Opus]
`game_players.connected` (sql/schema.sql:54) is written once at join and never
updated. Design and implement:
- Heartbeat: each poll updates `last_seen_at`; a seat is "away" after ~30 s.
- Board shows an away badge on the seat; status line reads "Waiting for Dad
  (away)…" instead of silent stalling.
- "Your turn" salience: prominent banner on your device + optional chime
  (persisted mute toggle) + document.title flash ("▶ Your turn — 45s").
- Policy (decided 2026-07-07): **the game waits, patiently and indefinitely.**
  No auto-play, no AI takeover, no forfeit timers — this is a family game and
  players can phone each other and give them a hard time. The app's job is
  salience only: optional chime + banner + title flash on your turn, a gentle
  on-device reminder ("Still your turn") if a few minutes pass, and an "away"
  badge on the seat so the table knows who to call.
*Accept:* closing a tab shows "away" on other screens within ~30 s; an
inattentive player's phone visibly/audibly signals their turn.
*Server side (done):* `game_players.last_seen_at` (migrate_add_last_seen.sql),
stamped on get_state/poll_events for the viewer's own seat, throttled to one
write per ~5 s per seat; `listPlayers` additively returns `last_seen_at` +
`seconds_since_seen`. Per the waits-indefinitely policy above, the server
implements **no** auto-play, AI takeover, or forfeit timers — presence is
informational only.

## Round 2.5 — Post-rejection dead window (found in live smoke test 2026-07-09)

### R2.5. Re-derive interactivity the moment an action settles [Sonnet]

**Symptom.** After an illegal play is rejected ("You have to follow Hearts…"),
the hand is unclickable for up to one poll tick (~2 s visible, ~10 s hidden
tab). A player who immediately taps a legal card feels ignored. The same class
of dead window affects the other three actions: `submitBid`, `declareTrump`,
and `discardCards` hide the action overlay when the POST starts, and on
rejection the buttons don't come back until the next tick.

**Root cause (verified in code, `public/game.html` as of ee1f4d0).** All four
action functions follow this shape:

```js
app.actionInProgress = true;      // deriveUiState → handMode/overlay inert
renderPlayerZone('south');        // or renderBoardOverlay()
try { ...POST + refreshAll()... }
catch (err) {
  // playCard only: restores card + renderPlayerZone('south')  ← re-renders
  //   while actionInProgress is STILL true → rebuilt hand has NO click
  //   listener (the listener is only attached when the hand is interactive)
  status(friendlyError(err), 'error');
} finally {
  app.actionInProgress = false;   // ← flag cleared, but NOTHING re-renders
}
```

Interactivity is (correctly) derived from `app.actionInProgress` at render
time; the bug is that no render happens after the flag clears on the failure
path. (On success `refreshAll()` re-renders, and it's no longer your turn, so
the window is invisible there.)

**Fix — keep the architecture, fix the ordering.** In `public/game.html`:

1. Add one tiny helper next to the action functions:
   ```js
   // Clear the in-flight flag and immediately re-derive interactivity.
   // Called on every action-settled path; without it the board stays
   // inert until the next poll tick.
   function actionSettled() {
     app.actionInProgress = false;
     renderBoard();
   }
   ```
   (`renderBoard()` is safe to call at any time — it's what every poll tick
   runs, and `deriveUiState` already accounts for `sequencer.isBusy()`.)
2. In each of the four action functions, replace the body of
   `finally { app.actionInProgress = false; }` with `finally { actionSettled(); }`.
3. `playCard` catch-path ordering — the shake must be applied AFTER the final
   render, or the rebuilt hand node loses it. Restructure the catch to only:
   retire the fly card, restore `code` into `app.viewerHand` (no render), and
   `status(friendlyError(err), 'error')`. Move the shake into the settled
   path: after `finally` runs `actionSettled()`, look up the restored chip and
   add `.card-shake` — simplest is to have `playCard`'s catch set a local
   `let rejectedCard = code`, and after the try/catch/finally block (or at the
   end of the catch, calling `actionSettled()` explicitly before the shake and
   letting the `finally` call be a harmless no-op re-render… pick ONE and keep
   it readable) apply the shake to `document.querySelector('[data-card=…]')`.
   Preferred shape:
   ```js
   } catch (err) {
     retireFlyCard(pendingFly, true);
     if (!app.viewerHand.includes(code)) app.viewerHand.push(code);
     actionSettled();                       // re-render, hand now clickable
     const chip = document.querySelector('[data-card="' + code + '"]');
     if (chip) { chip.classList.add('card-shake'); /* remove on animationend */ }
     status(friendlyError(err), 'error');
   } finally {
     actionSettled();                       // idempotent safety net
   }
   ```
4. Also fire a background reconcile on rejection — a rejection usually means
   the local premise was stale (e.g. transient wrong turn seat). After the
   shake has had time to play, request truth:
   `sequencer.setTimeout(function () { refreshAll(); }, 600);` inside the
   catch. Do NOT call `refreshAll()` synchronously there — a full re-render
   inside ~400 ms would truncate the shake animation.
5. Do NOT touch: the sequencer, `deriveUiState`'s inputs, the guard around
   `refreshAll`, or the shared `js/api.js`.

**Verify.**
- `node --check` on the extracted inline script.
- Grep: every `finally` in the four action functions calls `actionSettled()`;
  no action function leaves a `renderPlayerZone`/`renderBoardOverlay` call
  that runs while `actionInProgress` is true on the failure path (the initial
  "hide while posting" render at the top of each function is correct and stays).
- Live repro (after deploy): in a game, click an illegal card, then
  IMMEDIATELY click a legal one — the legal card must fly on the first click.
  A rejected bid must show its overlay buttons again without waiting ~2 s.

## Round 3 — Family-friendly polish (Sonnet, after O1/O2 land)

### S7. Misclick protection: tap-to-raise, tap-to-play [Sonnet]
Optional setting (default ON, persisted in localStorage like
`handResultAutoAdvance`): first tap raises the card (reusing the `.playable`
hover transform, 689–693), second tap on the same card plays it; tapping
another card switches. Desktop hover behavior unchanged. Prevents the
wrong-card misplay that "no undo" makes permanent.

### S8. Readability & touch pass [Sonnet]
44px-minimum tap targets for all overlay buttons (1885–1890); larger corner
rank/suit indices on hand cards for older eyes; a "large cards" accessibility
toggle that bumps `--card-unit` ~20%; press/active states to match hover;
smooth transition on discard `.selected` (695–701); fade on the `.hand-result`
container, not just its inner panel (644).

### S9. Last-trick viewer [Sonnet]
After a sweep, show a small "Last trick" pill near the info bar; tapping it
overlays the four cards of the previous trick with who played what and who won
(data already in `trick_won`/`card_played` events). Auto-dismiss on the next
card played.

### S10. Score and rhythm salience [Sonnet]
In the hand-result modal and info bar: "Next dealer: Mom"; set counters with a
warning treatment when a team is one set from losing (game_rules.md:196–198,
"Three Sets" rule); larger score typography in `.info-bar` (704–715).

### S11. In-game help [Sonnet]
A "?" button in the topbar opening a plain-language rules sheet (source:
game_rules.md — bid values, 5-of-trump/A♥ specialty, follow-suit rules,
Chartrand variant notes), plus one-line contextual hints per phase in the
overlay (`boa-hint` already exists at 1913–1927 — extend to bidding/trump
phases: "Bid if you think your team can take X points in tricks").

## Suggested execution order

1. Round 1 (S1–S6) — one Sonnet session each; all independent; ship immediately.
2. O1 (flow state machine) — biggest "hacky" payoff; unblocks confident polish.
3. O2 (layout rebuild) — do before S7/S8 so polish lands on the new layout.
4. O3, O4 — sync + presence; O4 needs an owner decision on away-policy.
5. Round 3 (S7–S11) — the "easy for young and old" layer.

## Non-goals (this plan)

- No visual re-theme (felt/serif/gold language stays).
- No framework adoption (the Vue `frontend/` stub stays parked); staying with
  vanilla JS but organized.
- No WebSockets; shared-hosting-friendly incremental polling instead.
- No changes to rules logic or the AI provider.

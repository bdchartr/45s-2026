# Moving the game to 45s.wkapp.com

The same code serves both addresses, from one database:

| | Old | New |
|---|---|---|
| Address | `https://wkapp.com/45/` | `https://45s.wkapp.com/` |
| Folder | `~/public_html/45` | `~/45s` (web folder: `~/45s/public`) |
| `base_path` in its `server/config.php` | `/45` | empty |

Pages work out their base from their own address (`FF.basePath` in
`public/js/api.js`), so no page names a fixed one; `AddressTest` checks this.

## Steps

Each needs the owner's go; 1 to 3 change nothing for players but the name on
the pages.

1. Merge the branch. The deploy updates `wkapp.com/45/` only, because `~/45s`
   doesn't exist yet.
2. On the server, create `~/45s/public`, then the subdomain `45s.wkapp.com`
   with that folder as its document root and PHP 8.4, and wait for its
   certificate. Check `~/bin/deploy-45` still just updates the clone and runs
   `scripts/server-deploy.sh`.
3. Run the Deploy action by hand. It fills `~/45s`, writes its config from
   `~/secrets/45.env`, and checks `/health` at both addresses. Play a game at
   the new address.
4. The move: set `OLD_ADDRESS=redirect` in `scripts/server-deploy.sh` and push.
   Put the new address on wkapp.com's project list at the same time. If an old
   page still shows at `wkapp.com/45/`, clear cPanel's NGINX cache.
5. After two quiet weeks, `~/public_html/45` can be removed, with a redirect
   left in its place.

To undo step 4, set `OLD_ADDRESS=serve` and push.

## What players notice

- They sign in once more, and the sound and auto-advance settings start fresh,
  since browsers keep both per address. Accounts, games and history are the same.
- Old links and invitations go to the same page at the new address.
- A game open in a tab during the move keeps working there; reloading it goes
  to the new address.

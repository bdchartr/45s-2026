// Keeps a copy of the app so it opens with no signal. When online, the page itself is always fetched fresh.
const CACHE = "moon-calendar-1";
const FILES = ["./", "manifest.webmanifest", "fonts.css", "figtree-0.woff2", "figtree-1.woff2", "figtree-2.woff2", "figtree-3.woff2", "figtree-4.woff2", "figtree-5.woff2", "icon-180.png", "icon-192.png", "icon-512.png"];
addEventListener("install", e => e.waitUntil(caches.open(CACHE).then(c => c.addAll(FILES.map(f => new Request(f, { cache: "reload" })))).then(() => skipWaiting())));
// Other apps can share this domain, so only this app's own old copies are removed.
addEventListener("activate", e => e.waitUntil(caches.keys().then(keys => Promise.all(keys.filter(k => k.startsWith("moon-calendar-") && k !== CACHE).map(k => caches.delete(k)))).then(() => clients.claim())));
addEventListener("fetch", e => {
  if (e.request.method !== "GET" || !e.request.url.startsWith(registration.scope)) return;
  if (e.request.mode === "navigate") {
    e.respondWith(fetch(e.request).then(r => { if (r.ok) { const copy = r.clone(); e.waitUntil(caches.open(CACHE).then(c => c.put("./", copy))); } return r; }).catch(() => caches.match("./")));
  } else e.respondWith(caches.match(e.request).then(hit => hit || fetch(e.request)));
});

/* RouteTracker service worker: offline app shell, never caches position APIs. */
var CACHE = 'routetracker-v6';
var SHELL = [
  './',
  './index.html',
  './dashboard.html',
  './routetracker.html',
  './help.html',
  './tracker.webmanifest',
  './favicon.png',
  './icons/icon-180.png',
  './icons/icon-192.png',
  './icons/icon-512.png'
];

self.addEventListener('install', function (event) {
  event.waitUntil(
    caches.open(CACHE).then(function (cache) {
      return cache.addAll(SHELL).catch(function () {});
    }).then(function () { return self.skipWaiting(); })
  );
});

self.addEventListener('activate', function (event) {
  event.waitUntil(
    caches.keys().then(function (keys) {
      return Promise.all(keys.filter(function (k) { return k !== CACHE; }).map(function (k) { return caches.delete(k); }));
    }).then(function () { return self.clients.claim(); })
  );
});

function isFreshOnly(url) {
  return /api\.php/i.test(url.pathname) ||
    /maps\.googleapis\.com/i.test(url.hostname) ||
    /photon\.komoot\.io/i.test(url.hostname) ||
    /nominatim\.openstreetmap\.org/i.test(url.hostname) ||
    /unpkg\.com/i.test(url.hostname) ||
    /arcgisonline\.com/i.test(url.hostname) ||
    /tile\.openstreetmap\.org/i.test(url.hostname);
}

self.addEventListener('fetch', function (event) {
  var req = event.request;
  if (req.method !== 'GET') return;
  var url;
  try { url = new URL(req.url); } catch (e) { return; }
  if (url.origin !== self.location.origin) return;
  if (isFreshOnly(url)) return;

  if (req.mode === 'navigate') {
    event.respondWith(
      fetch(req).then(function (res) {
        var copy = res.clone();
        caches.open(CACHE).then(function (c) { c.put(req, copy); });
        return res;
      }).catch(function () {
        return caches.match(req).then(function (hit) { return hit || caches.match('./index.html'); });
      })
    );
    return;
  }

  event.respondWith(
    caches.match(req).then(function (hit) {
      var network = fetch(req).then(function (res) {
        if (res && res.ok) {
          var copy = res.clone();
          caches.open(CACHE).then(function (c) { c.put(req, copy); });
        }
        return res;
      }).catch(function () { return hit; });
      return hit || network;
    })
  );
});

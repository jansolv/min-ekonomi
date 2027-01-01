'use strict';

/**
 * Min Ekonomi — Säkerhetshärdad Service Worker (v2.20.12)
 *
 * HÅRD SÄKERHETSREGEL:
 * Cachar ALDRIG /api/*, /login, /invite, /auth, icke-GET-anrop,
 * Authorization/X-CSRF-Token-anrop, autentiserad HTML eller ekonomiska data.
 */
var CACHE_NAME = 'min-ekonomi-static-v2.20.12';

var PRECACHE_URLS = [
  '/manifest.webmanifest',
  '/favicon.ico',
  '/favicon-32x32.png?v=2.20.12',
  '/assets/icons/logo-mark.png?v=2.20.12',
  '/assets/icons/icon-192.png',
  '/assets/styles.css?v=2.20.12'
];

var OFFLINE_HTML = '<!DOCTYPE html>'
  + '<html lang="sv"><head><meta charset="UTF-8">'
  + '<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">'
  + '<title>Offline – Min Ekonomi</title>'
  + '<style>'
  + 'body{margin:0;min-height:100vh;display:flex;align-items:center;justify-content:center;padding:24px;background:#F8FAFC;font-family:-apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,sans-serif;color:#0F172A;}'
  + '.card{max-width:400px;width:100%;background:#FFFFFF;border:1px solid #E2E8F0;border-radius:16px;padding:28px;text-align:center;}'
  + '.brand{font-size:12px;font-weight:700;letter-spacing:.06em;text-transform:uppercase;color:#0F766E;margin-bottom:8px;}'
  + 'h1{margin:0 0 10px;font-size:20px;font-weight:600;color:#0F172A;}'
  + 'p{margin:0 0 20px;font-size:14px;line-height:1.55;color:#475569;}'
  + 'button{min-height:44px;width:100%;border:0;border-radius:10px;background:#0F766E;color:#FFFFFF;font-size:14px;font-weight:600;cursor:pointer;}'
  + '</style></head><body><div class="card">'
  + '<div class="brand">Min Ekonomi</div>'
  + '<h1>Ingen nätverksanslutning</h1>'
  + '<p>För att skydda familjens ekonomidata lagras inga konton eller transaktioner offline. Kontrollera uppkopplingen och försök igen.</p>'
  + '<button type="button" onclick="window.location.reload()">Försök igen</button>'
  + '</div></body></html>';

function isBlockedPath(pathname) {
  if (pathname.indexOf('/api/') === 0) return true;
  if (/^\/(login|invite|auth)(\/|$)/.test(pathname)) return true;
  return false;
}

function isIconOrManifest(pathname) {
  return /^\/(assets\/icons\/|manifest\.webmanifest$|favicon)/.test(pathname);
}

function isStaticAsset(pathname) {
  return /^\/assets\/.*\.(css|js)$/.test(pathname);
}

self.addEventListener('install', function (event) {
  event.waitUntil(
    caches.open(CACHE_NAME).then(function (cache) {
      return Promise.all(
        PRECACHE_URLS.map(function (url) {
          return cache.add(url).catch(function () {
            return null;
          });
        })
      );
    }).then(function () {
      return self.skipWaiting();
    })
  );
});

self.addEventListener('activate', function (event) {
  event.waitUntil(
    caches.keys().then(function (keys) {
      return Promise.all(
        keys.map(function (key) {
          if (key !== CACHE_NAME) {
            return caches.delete(key);
          }
          return null;
        })
      );
    }).then(function () {
      return self.clients.claim();
    })
  );
});

self.addEventListener('message', function (event) {
  var data = event.data;
  if (data && data.type === 'CLEAR_CACHES') {
    event.waitUntil(
      caches.keys().then(function (keys) {
        return Promise.all(
          keys.map(function (key) {
            return caches.delete(key);
          })
        );
      })
    );
  }
});

self.addEventListener('fetch', function (event) {
  var req = event.request;
  if (!req || req.method !== 'GET') return;

  var url;
  try {
    url = new URL(req.url);
  } catch (e) {
    return;
  }

  if (url.origin !== self.location.origin) return;
  if (isBlockedPath(url.pathname)) return;
  if (req.headers.get('Authorization') || req.headers.get('X-CSRF-Token')) return;

  // Navigation: alltid direkt från nätverket, cacha ALDRIG HTML
  if (req.mode === 'navigate') {
    event.respondWith(
      fetch(req).catch(function () {
        return new Response(OFFLINE_HTML, {
          status: 503,
          headers: {
            'Content-Type': 'text/html; charset=utf-8',
            'Cache-Control': 'no-store'
          }
        });
      })
    );
    return;
  }

  // Ikoner, manifest & favikon: Stale-While-Revalidate
  if (isIconOrManifest(url.pathname)) {
    event.respondWith(
      caches.open(CACHE_NAME).then(function (cache) {
        return cache.match(req).then(function (cached) {
          var networkFetch = fetch(req).then(function (res) {
            if (res && res.ok && res.type === 'basic') {
              cache.put(req, res.clone());
            }
            return res;
          }).catch(function () {
            return cached;
          });
          return cached || networkFetch;
        });
      })
    );
    return;
  }

  // Statisk CSS/JS: Network-First med cache-fallback vid offline
  if (isStaticAsset(url.pathname)) {
    event.respondWith(
      fetch(req).then(function (res) {
        if (res && res.ok && res.type === 'basic') {
          var copy = res.clone();
          caches.open(CACHE_NAME).then(function (cache) {
            cache.put(req, copy);
          });
        }
        return res;
      }).catch(function () {
        return caches.match(req);
      })
    );
  }
});

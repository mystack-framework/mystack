<?php
// Install must not bulk-fetch routes. Resources are cached only when requested.
$swRoot = defined('ROOT_DIR') ? rtrim((string) ROOT_DIR, '/\\') : dirname(__DIR__, 2);
$projectSlug = (class_exists('PHCO', false) && method_exists('PHCO', 'pre'))
    ? (preg_replace('/[^a-z0-9]/', '', strtolower(rtrim((string) PHCO::pre(), '_'))) ?: 'root')
    : 'root';
$isDebug = class_exists('PHDE', false) && method_exists('PHDE', 'isDebug') && PHDE::isDebug();
$revParts = [(string) (@filemtime(__FILE__) ?: 0), $isDebug ? 'dbg' : 'rel', $projectSlug];
foreach (['/src/css/*.css', '/src/js/*.js', '/src/js/*.php', '/src/cache/css/*.css', '/src/cache/js/*.js', '/component/*.php'] as $globPat) {
    $matches = @glob($swRoot . $globPat, GLOB_NOSORT);
    if (is_array($matches)) {
        $maxMt = 0;
        foreach ($matches as $mf) {
            $mt = (int) @filemtime($mf);
            if ($mt > $maxMt) {
                $maxMt = $mt;
            }
        }
        $revParts[] = count($matches) . ':' . $maxMt;
    }
}
$swRev = substr(hash('sha256', implode('|', $revParts)), 0, 12);
$cachePrefix = $projectSlug . '-phjs-sw-';
$cacheName = $cachePrefix . $swRev;
$pageCachePrefix = $projectSlug . '-phjs-pages-';
$pageCacheName = $pageCachePrefix . 'v1';
$precacheAssets = [];
?>
const CACHE_PREFIX = <?php echo json_encode($cachePrefix, JSON_UNESCAPED_SLASHES); ?>;
const CACHE_NAME = <?php echo json_encode($cacheName, JSON_UNESCAPED_SLASHES); ?>;
const PAGE_CACHE_PREFIX = <?php echo json_encode($pageCachePrefix, JSON_UNESCAPED_SLASHES); ?>;
const PAGE_CACHE_NAME = <?php echo json_encode($pageCacheName, JSON_UNESCAPED_SLASHES); ?>;
const SW_REV = <?php echo json_encode($swRev, JSON_UNESCAPED_SLASHES); ?>;
const IS_DEBUG = <?php echo $isDebug ? 'true' : 'false'; ?>;
const PRECACHE_ASSETS = <?php echo json_encode($precacheAssets, JSON_UNESCAPED_SLASHES); ?>;

const RECENT_PAGE_FETCH = new Map();
const RECENT_ASSET_REVALIDATE = new Map();

const SENSITIVE_PATH_RX = /(?:^|\/)(?:login|logout|register|signin|signup|password|oauth|auth\/callback|2fa|totp|devtools|monitor|builder|admin\/dashboard|teacher\/dashboard|student\/dashboard|parent\/dashboard|dashboard|account|profile|checkout|cart|orders|payments?|(?:[a-z0-9]+_)?phwk|(?:[a-z0-9]+_)?phjs\/network-info|(?:[a-z0-9]+_)?phfy\/(?:config|private|push\/(?:subscribe|unsubscribe)))(?:\/|$)/i;

self.addEventListener('install', e => {
    self.skipWaiting();
    if (Array.isArray(PRECACHE_ASSETS) && PRECACHE_ASSETS.length > 0) {
        e.waitUntil(
            caches.open(CACHE_NAME).then(cache => {
                return Promise.allSettled(PRECACHE_ASSETS.map(asset => cache.add(asset)));
            })
        );
    }
});

self.addEventListener('activate', e => {
    e.waitUntil((async () => {
        const keys = await caches.keys();
        await Promise.all(
            keys.map(k => {
                if (k !== CACHE_NAME && k !== PAGE_CACHE_NAME && (k.startsWith(CACHE_PREFIX) || k.startsWith('phjs-'))) {
                    return caches.delete(k);
                }
                return Promise.resolve(false);
            })
        );
        await self.clients.claim();
        await warmRootScopeIfMissing();
        const clientList = await self.clients.matchAll({ type: 'window', includeUncontrolled: true });
        clientList.forEach(c => c.postMessage({ type: 'SW_ACTIVATED', rev: SW_REV, cache: CACHE_NAME, pageCache: PAGE_CACHE_NAME }));
    })());
});

self.addEventListener('message', e => {
    const msg = e.data && typeof e.data === 'object' ? e.data : {};
    if (msg.type === 'SKIP_WAITING') {
        self.skipWaiting();
    } else if (msg.type === 'GET_REV' && e.source && e.source.postMessage) {
        e.source.postMessage({ type: 'SW_REV', rev: SW_REV, cache: CACHE_NAME, pageCache: PAGE_CACHE_NAME, debug: IS_DEBUG });
    } else if (msg.type === 'CACHE_CURRENT') {
        e.waitUntil(warmCurrentPageAndAssets(msg.pageUrl, msg.assetUrls));
    } else if (msg.type === 'CLEAR_CACHE') {
        e.waitUntil((async () => {
            RECENT_PAGE_FETCH.clear();
            RECENT_ASSET_REVALIDATE.clear();
            const keys = await caches.keys();
            await Promise.all(
                keys.map(k => (k.startsWith(CACHE_PREFIX) || k.startsWith(PAGE_CACHE_PREFIX) || k.startsWith('phjs-')) ? caches.delete(k) : Promise.resolve(false))
            );
            const clientList = await self.clients.matchAll({ type: 'window', includeUncontrolled: true });
            clientList.forEach(c => c.postMessage({ type: 'CACHE_CLEARED', rev: SW_REV }));
        })());
    }
});

// Background Sync Support (Communication with PHJS)
self.addEventListener('sync', e => {
    if (e.tag === 'phjs-sync') {
        e.waitUntil(self.clients.matchAll().then(clients => {
            clients.forEach(c => c.postMessage({ type: 'SYNC_NOW', origin: 'BackgroundSyncAPI' }));
        }));
    }
});

// Optional Web Push receiver
self.addEventListener('push', e => {
    let data = {};
    try {
        data = e.data ? e.data.json() : {};
    } catch (error) {
        data = { message: e.data ? e.data.text() : '' };
    }
    const title = data.title || data.project || 'Notification';
    const options = {
        body: String(data.message || data.body || ''),
        tag: data.id || undefined,
        data: { url: data.url || data.click || '/' },
        icon: data.icon || undefined,
        badge: data.badge || undefined,
        renotify: true
    };
    e.waitUntil(self.registration.showNotification(title, options));
});

self.addEventListener('notificationclick', e => {
    e.notification.close();
    const rawTarget = e.notification.data && e.notification.data.url;
    if (!rawTarget) return;
    let targetUrl;
    try {
        targetUrl = new URL(String(rawTarget), self.location.origin);
    } catch (_) {
        return;
    }
    if (targetUrl.protocol !== 'http:' && targetUrl.protocol !== 'https:') return;
    e.waitUntil(clients.matchAll({ type: 'window', includeUncontrolled: true }).then(list => {
        const existing = list.find(client => client.url === targetUrl.href && 'focus' in client);
        if (existing) return existing.focus();
        return clients.openWindow(targetUrl.href);
    }));
});

/* ==========================================================
   ADAPTIVE AUTO-SYNC & FETCH ENGINE
   - Sensitive / Auth / DevTools / API routes: Network-Only (Bypass)
   - HTML Pages & SPA Navigation (X-PH-Render): Network-First + Offline Fallback
   - /app.js & Debug CSS/JS: Network-First (Instant edits without hard reload)
   - Production CSS/JS/Static Assets: Stale-While-Revalidate + Live Update Notice
   ========================================================== */
self.addEventListener('fetch', e => {
    if (e.request.method !== 'GET') return;
    if (e.request.cache === 'only-if-cached' && e.request.mode !== 'same-origin') return;

    let url;
    try {
        url = new URL(e.request.url);
    } catch (_) {
        return;
    }
    if (url.origin !== self.location.origin) return;

    // Explicit bypass or sensitive/auth/devtools/private routes must never enter Cache Storage.
    if (
        e.request.headers.get('x-sw-bypass') === '1' ||
        url.searchParams.has('__sw_bypass') ||
        SENSITIVE_PATH_RX.test(url.pathname) ||
        e.request.headers.has('authorization')
    ) {
        return;
    }

    const accept = (e.request.headers.get('accept') || '').toLowerCase();
    const extMatch = /\/[^/]+\.([a-z0-9]{1,16})$/i.exec(url.pathname);
    const ext = extMatch ? extMatch[1].toLowerCase() : '';

    // Dynamic API / AJAX JSON / SSE streams must always come live from server.
    const isPageNav = e.request.mode === 'navigate' || e.request.headers.get('x-ph-render') === 'true';
    const isDynamicApi = /(?:^|\/)api(?:\/|$)/i.test(url.pathname) ||
        accept.includes('text/event-stream') ||
        (accept.includes('application/json') && !ext) ||
        e.request.headers.get('x-requested-with') === 'XMLHttpRequest' ||
        (ext === 'php' && !isPageNav && !url.pathname.includes('/src/'));
    if (isDynamicApi) {
        return;
    }

    // Handle Range Requests for Media (Video/Audio)
    if (e.request.headers.get('range')) {
        e.respondWith(handleRangeRequest(e.request));
        return;
    }

    // 1. Dynamic /app.js runtime: always Network-First so framework/project changes sync immediately.
    if (url.pathname.endsWith('/app.js')) {
        e.respondWith(networkFirst(e.request, true, true).catch(() => Response.error()));
        return;
    }

    // 1b. Identity script endpoint is JS, not an HTML page.
    if (url.pathname.endsWith('/identity-lib-required')) {
        e.respondWith(staleWhileRevalidate(e, false, 'js').catch(() => Response.error()));
        return;
    }

    // 2. HTML Documents & SPA Page Fetches (navigate, X-PH-Render, Accept: text/html, extensionless routes)
    const isNonHtmlAssetAccept = Boolean(accept) && (
        accept.includes('text/css') ||
        accept.includes('javascript') ||
        accept.includes('image/') ||
        accept.includes('font/') ||
        accept.includes('audio/') ||
        accept.includes('video/')
    );
    const isHtmlDoc = e.request.mode === 'navigate' ||
        e.request.headers.get('x-ph-render') === 'true' ||
        accept.includes('text/html') ||
        (!ext && !isNonHtmlAssetAccept);
    if (isHtmlDoc) {
        e.respondWith(
            fetchHtmlNetworkFirst(e.request).catch(async () => {
                const cachedPage = await matchOfflinePage(e.request);
                if (cachedPage) return cachedPage;
                return generateOfflineResponse();
            })
        );
        return;
    }

    // 3. CSS / JS / Module assets: Network-First in Debug mode, Stale-While-Revalidate in Production
    const isCodeAsset = ext === 'css' || ext === 'js' || ext === 'mjs';
    if (isCodeAsset && IS_DEBUG) {
        e.respondWith(networkFirst(e.request, true, true).catch(() => Response.error()));
        return;
    }

    // 4. All other safe same-origin static files (CSS/JS in prod, images, fonts, json, webmanifest):
    // Serve immediately from cache if present, AND always revalidate in background so changes auto-update!
    e.respondWith(staleWhileRevalidate(e, isCodeAsset, ext).catch(() => Response.error()));
});

function isSafeCacheUrl(urlObj) {
    if (!urlObj || urlObj.origin !== self.location.origin) return false;
    if (SENSITIVE_PATH_RX.test(urlObj.pathname)) return false;
    if (/(?:^|\/)api(?:\/|$)/i.test(urlObj.pathname)) return false;
    const extMatch = /\/[^/]+\.([a-z0-9]{1,16})$/i.exec(urlObj.pathname);
    if (extMatch && extMatch[1].toLowerCase() === 'php' && !urlObj.pathname.includes('/src/')) {
        return urlObj.pathname.endsWith('/index.php');
    }
    return true;
}

async function warmRootScopeIfMissing() {
    try {
        const scopeUrl = (self.registration && self.registration.scope) ? self.registration.scope : '';
        if (!scopeUrl) return;
        const u = new URL(scopeUrl, self.location.href);
        if (!isSafeCacheUrl(u)) return;
        const key = canonicalPageUrl(u.href);
        const pageCache = await caches.open(PAGE_CACHE_NAME);
        const existing = await pageCache.match(key, { ignoreVary: true });
        if (existing) return;
        const res = await fetch(new Request(key, {
            method: 'GET',
            headers: { 'Accept': 'text/html,application/xhtml+xml,*/*;q=0.8' },
            credentials: 'same-origin',
            cache: 'no-cache',
            redirect: 'manual'
        }));
        if (isCacheableResponse(res)) {
            await putPageInCache(key, res);
        }
    } catch (_) {}
}

function canonicalPageUrl(rawUrl) {
    try {
        const u = new URL(rawUrl, self.location.href);
        return u.origin + u.pathname + u.search;
    } catch (_) {
        return String(rawUrl || '');
    }
}

function pageLookupCandidates(rawUrl) {
    const out = [];
    try {
        const u = new URL(rawUrl, self.location.href);
        const primary = u.origin + u.pathname + u.search;
        out.push(primary);
        if (u.pathname.length > 1) {
            const altPath = u.pathname.endsWith('/') ? u.pathname.slice(0, -1) : (u.pathname + '/');
            const alt = u.origin + altPath + u.search;
            if (alt !== primary) out.push(alt);
        }
    } catch (_) {}
    return out;
}

function isCacheableResponse(response) {
    if (!response || !response.ok || response.status !== 200 || response.type === 'opaque' || response.type === 'opaqueredirect') {
        return false;
    }
    const cacheControl = response.headers.get('Cache-Control') || '';
    if (/\b(no-store|private)\b/i.test(cacheControl)) {
        return false;
    }
    if (response.redirected && response.url) {
        try {
            const redirPath = new URL(response.url, self.location.href).pathname;
            if (SENSITIVE_PATH_RX.test(redirPath)) return false;
        } catch (_) {}
    }
    return true;
}

async function putInCache(request, response) {
    if (!isCacheableResponse(response)) {
        return false;
    }
    try {
        const cache = await caches.open(CACHE_NAME);
        await cache.put(request, response.clone());
        return true;
    } catch (_) {
        return false;
    }
}

async function putPageInCache(rawUrl, response) {
    if (!isCacheableResponse(response)) {
        return false;
    }
    const contentType = (response.headers.get('Content-Type') || '').toLowerCase();
    if (contentType && !contentType.includes('text/html') && !contentType.includes('application/xhtml+xml') && !contentType.includes('text/plain')) {
        return false;
    }
    const key = canonicalPageUrl(rawUrl);
    if (!key) return false;
    try {
        const pageCache = await caches.open(PAGE_CACHE_NAME);
        await pageCache.put(key, response.clone());
        RECENT_PAGE_FETCH.set(key, Date.now());
        if (RECENT_PAGE_FETCH.size > 100) {
            const oldestKey = RECENT_PAGE_FETCH.keys().next().value;
            if (oldestKey) RECENT_PAGE_FETCH.delete(oldestKey);
        }
        return true;
    } catch (_) {
        return false;
    }
}

async function matchOfflinePage(request) {
    const candidates = pageLookupCandidates(request.url);
    const cacheNames = [PAGE_CACHE_NAME, CACHE_NAME];
    for (const name of cacheNames) {
        try {
            const cache = await caches.open(name);
            for (const candidateUrl of candidates) {
                const hit = await cache.match(candidateUrl, { ignoreVary: true });
                if (hit) return hit;
            }
            const directHit = await cache.match(request, { ignoreVary: true });
            if (directHit) return directHit;
        } catch (_) {}
    }
    return null;
}

async function fetchHtmlNetworkFirst(request) {
    if (request.mode === 'navigate') {
        const reqUrl = new URL(request.url);
        RECENT_PAGE_FETCH.set(canonicalPageUrl(reqUrl.href), Date.now());
        const acceptHeader = request.headers.get('Accept') || 'text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8';
        const navReq = new Request(reqUrl.href, {
            method: 'GET',
            headers: { 'Accept': acceptHeader },
            credentials: 'same-origin',
            cache: 'no-cache',
            redirect: 'manual'
        });
        const response = await fetch(navReq);
        if (isCacheableResponse(response)) {
            await putPageInCache(reqUrl.href, response);
        }
        return response;
    }

    const response = await fetch(request, { cache: 'no-cache' });
    await putPageInCache(request.url, response);
    return response;
}

async function warmCurrentPageAndAssets(pageUrl, assetUrls) {
    try {
        if (!pageUrl) return;
        const u = new URL(pageUrl, self.location.href);
        if (!isSafeCacheUrl(u)) return;
        const key = canonicalPageUrl(u.href);
        const lastFetchedAt = RECENT_PAGE_FETCH.get(key) || 0;
        const pageCache = await caches.open(PAGE_CACHE_NAME);
        const alreadyInPageCache = Boolean(await pageCache.match(key, { ignoreVary: true }));
        if (!alreadyInPageCache && (Date.now() - lastFetchedAt > 5000)) {
            const res = await fetch(new Request(key, {
                method: 'GET',
                headers: { 'Accept': 'text/html,application/xhtml+xml,*/*;q=0.8' },
                credentials: 'same-origin',
                cache: 'no-cache',
                redirect: 'manual'
            }));
            if (isCacheableResponse(res)) {
                await putPageInCache(key, res);
            }
        }
    } catch (_) {
        return;
    }

    if (!Array.isArray(assetUrls) || assetUrls.length === 0) return;
    try {
        const assetCache = await caches.open(CACHE_NAME);
        for (const rawAsset of assetUrls.slice(0, 40)) {
            try {
                const au = new URL(rawAsset, self.location.href);
                if (!isSafeCacheUrl(au) || /(?:\/identity-lib-required|\/app\.js|\/sw\.js)$/i.test(au.pathname)) continue;
                const lastAssetFetch = RECENT_ASSET_REVALIDATE.get(au.href) || 0;
                if (Date.now() - lastAssetFetch < 60000) continue;
                const exists = await assetCache.match(au.href, { ignoreVary: true });
                if (exists) continue;
                RECENT_ASSET_REVALIDATE.set(au.href, Date.now());
                const res = await fetch(new Request(au.href, {
                    method: 'GET',
                    credentials: 'same-origin',
                    cache: 'no-cache'
                }));
                if (isCacheableResponse(res)) {
                    await assetCache.put(au.href, res);
                }
            } catch (_) {}
        }
    } catch (_) {}
}

async function networkFirst(request, bypassHttpCache, allowIgnoreSearchFallback = false) {
    const cache = await caches.open(CACHE_NAME);
    try {
        const existingCached = await cache.match(request, { ignoreVary: true });
        const canBypass = bypassHttpCache && request.mode !== 'navigate' && request.redirect === 'follow';
        const fetchMode = !existingCached ? 'reload' : 'no-cache';
        const response = canBypass ? await fetch(request, { cache: fetchMode }) : await fetch(request);
        RECENT_ASSET_REVALIDATE.set(request.url, Date.now());
        if (RECENT_ASSET_REVALIDATE.size > 250) {
            const oldestAssetKey = RECENT_ASSET_REVALIDATE.keys().next().value;
            if (oldestAssetKey) RECENT_ASSET_REVALIDATE.delete(oldestAssetKey);
        }
        await putInCache(request, response);
        return response;
    } catch (e) {
        let cached = await cache.match(request, { ignoreVary: true });
        if (!cached && allowIgnoreSearchFallback) {
            cached = await cache.match(request.url, { ignoreVary: true, ignoreSearch: true });
        }
        if (cached) return cached;
        throw e;
    }
}

function responseChanged(prev, next) {
    if (!prev || !next) return false;
    const prevEtag = prev.headers.get('ETag');
    const nextEtag = next.headers.get('ETag');
    if (prevEtag && nextEtag && prevEtag !== nextEtag) return true;
    const prevMod = prev.headers.get('Last-Modified');
    const nextMod = next.headers.get('Last-Modified');
    if (prevMod && nextMod && prevMod !== nextMod) return true;
    const prevLen = prev.headers.get('Content-Length');
    const nextLen = next.headers.get('Content-Length');
    if (prevLen && nextLen && prevLen !== nextLen) return true;
    return false;
}

async function notifyAssetUpdated(url, ext) {
    try {
        const clientList = await self.clients.matchAll({ type: 'window', includeUncontrolled: true });
        clientList.forEach(c => c.postMessage({ type: 'ASSET_UPDATED', url, ext, rev: SW_REV }));
    } catch (_) {}
}

async function staleWhileRevalidate(event, notifyChange, ext) {
    const request = event.request;
    const cache = await caches.open(CACHE_NAME);
    const cached = await cache.match(request, { ignoreVary: true });

    const now = Date.now();
    const lastReval = RECENT_ASSET_REVALIDATE.get(request.url) || 0;
    if (cached && now - lastReval < 60000 && !request.url.includes('__sw_v=')) {
        return cached;
    }

    RECENT_ASSET_REVALIDATE.set(request.url, now);
    if (RECENT_ASSET_REVALIDATE.size > 250) {
        const oldestAssetKey = RECENT_ASSET_REVALIDATE.keys().next().value;
        if (oldestAssetKey) RECENT_ASSET_REVALIDATE.delete(oldestAssetKey);
    }

    const networkPromise = fetch(request, { cache: 'no-cache' }).then(async networkRes => {
        if (networkRes && networkRes.ok && networkRes.status === 200) {
            const changed = Boolean(cached && responseChanged(cached, networkRes));
            const stored = await putInCache(request, networkRes);
            if (stored && changed && notifyChange) {
                await notifyAssetUpdated(request.url, ext);
            }
        }
        return networkRes;
    }).catch(() => null);

    if (cached) {
        event.waitUntil(networkPromise);
        return cached;
    }

    const fresh = await networkPromise;
    if (fresh) return fresh;
    throw new Error('Network and cache miss for ' + request.url);
}

/**
 * Partial Content Handler (Video/Audio range playback)
 */
async function handleRangeRequest(request) {
    const cache = await caches.open(CACHE_NAME);
    const fullHeaders = new Headers(request.headers);
    fullHeaders.delete('range');
    fullHeaders.delete('if-range');

    const fullRequest = new Request(request.url, {
        method: 'GET',
        headers: fullHeaders,
        mode: request.mode,
        credentials: request.credentials,
        redirect: request.redirect,
        referrer: request.referrer,
        referrerPolicy: request.referrerPolicy,
        integrity: request.integrity
    });

    let fullResponse = await cache.match(fullRequest, { ignoreVary: true });
    if (!fullResponse) {
        // Stream range requests directly from network when uncached so large media never buffers twice.
        return fetch(request);
    }

    try {
        const range = request.headers.get('range') || '';
        const match = /^bytes=(\d*)-(\d*)$/i.exec(range.trim());
        const buffer = await fullResponse.arrayBuffer();
        const size = buffer.byteLength;
        if (!match || size === 0) return fetch(request);

        let start;
        let end;
        if (match[1] === '') {
            const suffixLength = Number(match[2]);
            if (!Number.isFinite(suffixLength) || suffixLength <= 0) {
                return new Response(null, { status: 416, headers: { 'Content-Range': `bytes */${size}` } });
            }
            start = Math.max(size - suffixLength, 0);
            end = size - 1;
        } else {
            start = Number(match[1]);
            end = match[2] === '' ? size - 1 : Math.min(Number(match[2]), size - 1);
        }

        if (!Number.isFinite(start) || !Number.isFinite(end) || start < 0 || start > end || start >= size) {
            return new Response(null, { status: 416, headers: { 'Content-Range': `bytes */${size}` } });
        }

        const headers = new Headers(fullResponse.headers);
        headers.delete('Content-Encoding');
        headers.set('Content-Range', `bytes ${start}-${end}/${size}`);
        headers.set('Content-Length', String(end - start + 1));
        headers.set('Accept-Ranges', 'bytes');

        return new Response(buffer.slice(start, end + 1), {
            status: 206,
            statusText: 'Partial Content',
            headers
        });
    } catch (_) {
        return fetch(request);
    }
}

/**
 * Offline Fallback UI
 */
function generateOfflineResponse() {
    const homeHref = (self.registration && self.registration.scope) ? self.registration.scope : '/';
    return new Response(`<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Offline | Connection Lost</title>
    <style>
        *{box-sizing:border-box}
        body{margin:0;padding:24px;font-family:system-ui,-apple-system,Segoe UI,Roboto,sans-serif;background:#0b0e14;color:#f8fafc;min-height:100vh;display:flex;flex-direction:column;justify-content:center;align-items:center;text-align:center}
        .card{max-width:420px;width:100%;padding:28px 22px;border-radius:14px;background:#111827;border:1px solid #1e293b;box-shadow:0 18px 40px rgba(0,0,0,.4)}
        h1{color:#38bdf8;font-size:1.5rem;margin:0}
        p{color:#94a3b8;font-size:.95rem;line-height:1.55;margin:10px 0 0}
        .actions{margin-top:20px;display:flex;gap:10px;justify-content:center;flex-wrap:wrap}
        .btn{padding:10px 20px;background:#0284c7;color:#fff;font-weight:600;font-size:.9rem;border:none;border-radius:8px;cursor:pointer;text-decoration:none}
        .btn:hover{background:#0369a1}
        .btn-alt{background:#1e293b;color:#e2e8f0;border:1px solid #334155}
        .btn-alt:hover{background:#334155}
    </style>
</head>
<body>
    <main class="card">
        <h1>Connection Lost</h1>
        <p>You appear to be offline and this page has not been saved for offline viewing yet. Any saved actions will sync automatically once your connection returns.</p>
        <div class="actions">
            <button type="button" class="btn" onclick="location.reload()">Retry Connection</button>
            <a class="btn btn-alt" href="${homeHref}">Go Home</a>
        </div>
    </main>
</body>
</html>`, { status: 503, headers: { 'Content-Type': 'text/html; charset=UTF-8', 'Cache-Control': 'no-store' } });
}

const BUILD_ID = 'bbb60729f389bd7c'
const CACHE = `clinic-ecrf-reader-${BUILD_ID}`
const BUILD_ASSETS = ["./assets/clinic-ecrf-workflow-Ci3y3Wj7.webp", "./assets/index-BXHHHRCU.css", "./assets/index-Ji75Xx52.js", "./assets/index-Ji75Xx52.js.map", "./assets/rajdhani-latin-500-normal-ByNUCHrt.woff2", "./assets/rajdhani-latin-500-normal-DfvNI-Td.woff", "./assets/rajdhani-latin-600-normal-CXCVEoA9.woff2", "./assets/rajdhani-latin-600-normal-Dx02qI2_.woff", "./assets/rajdhani-latin-700-normal-BPDUZo87.woff2", "./assets/rajdhani-latin-700-normal-e0Uj8ZlN.woff", "./assets/rajdhani-latin-ext-500-normal-CyRWJZ5B.woff", "./assets/rajdhani-latin-ext-500-normal-DiyUS11w.woff2", "./assets/rajdhani-latin-ext-600-normal-BleIgkPp.woff", "./assets/rajdhani-latin-ext-600-normal-C9ZjJQAt.woff2", "./assets/rajdhani-latin-ext-700-normal-BPaQ7tlD.woff", "./assets/rajdhani-latin-ext-700-normal-S6aYESQK.woff2", "./assets/titillium-web-latin-400-normal--_2x2_rV.woff", "./assets/titillium-web-latin-400-normal-BmGsO8Gb.woff2", "./assets/titillium-web-latin-600-normal-DAj26wWp.woff", "./assets/titillium-web-latin-600-normal-DBtSc4_g.woff2", "./assets/titillium-web-latin-700-normal-D73cfq1_.woff", "./assets/titillium-web-latin-700-normal-YDdGQjzo.woff2", "./assets/titillium-web-latin-ext-400-normal-Bot9mzhf.woff2", "./assets/titillium-web-latin-ext-400-normal-dam1wzvV.woff", "./assets/titillium-web-latin-ext-600-normal-CrXBuK16.woff", "./assets/titillium-web-latin-ext-600-normal-u1udDzIn.woff2", "./assets/titillium-web-latin-ext-700-normal-CX1-8Oys.woff", "./assets/titillium-web-latin-ext-700-normal-DeLo1m_T.woff2"]
const CORE = ['./', './index.html', './offline.html', './manifest.webmanifest', './strefabadan-favicon-v2.svg', ...BUILD_ASSETS]

self.addEventListener('install', (event) => {
  event.waitUntil(caches.open(CACHE).then((cache) => cache.addAll(CORE)))
  self.skipWaiting()
})

self.addEventListener('activate', (event) => {
  event.waitUntil(
    caches.keys().then((keys) => Promise.all(keys.filter((key) => key !== CACHE).map((key) => caches.delete(key)))),
  )
  self.clients.claim()
})

self.addEventListener('fetch', (event) => {
  const request = event.request
  if (request.method !== 'GET') return
  const url = new URL(request.url)
  if (url.origin !== self.location.origin) return

  if (request.mode === 'navigate') {
    event.respondWith(
      fetch(request)
        .then((response) => {
          if (response.ok) caches.open(CACHE).then((cache) => cache.put('./', response.clone()))
          return response
        })
        .catch(async () => (await caches.match('./')) || (await caches.match('./offline.html'))),
    )
    return
  }

  event.respondWith(
    caches.match(request).then((cached) => cached || fetch(request).then((response) => {
      if (response.ok) caches.open(CACHE).then((cache) => cache.put(request, response.clone()))
      return response
    })),
  )
})

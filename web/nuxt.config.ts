// Development only: the Nuxt dev server forwards API calls. In the built app, Caddy does it.
const apiProxyTarget = process.env.API_PROXY_TARGET

// Single-page app: private screens, offline first, served as static files.
// Nothing that changes between environments may be baked into this build.
export default defineNuxtConfig({
  compatibilityDate: '2026-11-01',
  devtools: { enabled: true },
  ssr: false,
  modules: ['@nuxtjs/i18n', '@vite-pwa/nuxt'],
  css: ['fonts', 'tokens', 'base', 'shell', 'components', 'crud', 'app', 'motion', 'responsive'].map((name) => `~/assets/css/${name}.css`),

  app: {
    // Short and CSS only (motion.css); "off" in Preferences removes it.
    pageTransition: { name: 'page', mode: 'out-in' },
    head: {
      title: 'Cortex',
      meta: [
        { name: 'viewport', content: 'width=device-width, initial-scale=1, viewport-fit=cover' },
        { name: 'theme-color', content: '#07080D' },
      ],
      link: [
        { rel: 'icon', type: 'image/svg+xml', href: '/icons/cortex-app-icon.svg' },
        // Latin subsets cover Portuguese and English.
        ...['Inter-400-700-latin', 'Sora-500-700-latin'].map((font) => ({
          rel: 'preload' as const,
          as: 'font' as const,
          type: 'font/woff2',
          href: `/fonts/${font}.woff2`,
          crossorigin: '' as const,
        })),
      ],
    },
  },

  i18n: {
    strategy: 'no_prefix',
    defaultLocale: 'pt-BR',
    locales: [
      // No "file": the texts go inside the main bundle (app/plugins/messages.ts).
      { code: 'pt-BR', language: 'pt-BR', name: 'Português (Brasil)' },
      { code: 'en', language: 'en-US', name: 'English' },
    ],
    detectBrowserLanguage: { useCookie: true, cookieKey: 'cortex_locale', fallbackLocale: 'pt-BR' },
  },

  pwa: {
    registerType: 'autoUpdate',
    manifest: {
      name: 'Cortex',
      short_name: 'Cortex',
      lang: 'pt-BR',
      start_url: '/',
      display: 'standalone',
      theme_color: '#07080D',
      background_color: '#07080D',
      // PNG icons (192 and 512, plus maskable) still have to be exported from this SVG.
      icons: [{ src: '/icons/cortex-app-icon.svg', sizes: 'any', type: 'image/svg+xml', purpose: 'any' }],
    },
    generateSW: {
      globPatterns: ['**/*.{js,css,html,ico,png,svg,woff2,json}'],
      navigateFallback: '/',
      // The service worker never answers for the API.
      navigateFallbackDenylist: [/^\/api\//, /^\/sanctum\//, /^\/up$/],
    },
    devOptions: { enabled: false },
  },

  nitro: {
    // "/" and "/index.html" both write index.html, in parallel. Their contents differ in length, so the
    // file could end with the tail of the longer one. Only "/" is prerendered.
    prerender: { ignore: ['/index.html'] },
    devProxy: apiProxyTarget
      ? {
          '/api': { target: `${apiProxyTarget}/api` },
          '/sanctum': { target: `${apiProxyTarget}/sanctum` },
        }
      : {},
  },
})

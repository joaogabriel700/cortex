import en from '../../i18n/locales/en.json'
import ptBR from '../../i18n/locales/pt-BR.json'

// The texts are part of the main bundle on purpose. As separate files loaded at start, the
// request failed for some people after an update and the screen showed the keys.
export default defineNuxtPlugin((nuxtApp) => {
  const i18n = nuxtApp.$i18n as { mergeLocaleMessage: (locale: string, messages: object) => void }
  i18n.mergeLocaleMessage('pt-BR', ptBR)
  i18n.mergeLocaleMessage('en', en)
})

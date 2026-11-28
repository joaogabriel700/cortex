export function useSoon() {
  const { t } = useI18n()
  const { show } = useToast()

  return (name: string) => show(t('nav.soonMessage', { name }), { tone: 'info' })
}

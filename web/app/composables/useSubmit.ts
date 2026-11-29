import type { Failure } from '~/utils/failures'

/** Saving state of a form: one request at a time, errors by field. */
export function useSubmit() {
  const busy = ref(false)
  const failure = ref<Failure | null>(null)
  const errors = ref<Record<string, string>>({})
  const { t } = useI18n()

  function reset() {
    failure.value = null
    errors.value = {}
  }

  const message = (field: string) => (errors.value[field] ? t(`errors.${errors.value[field]}`) : undefined)

  async function focusInvalid() {
    await nextTick()
    document.querySelector<HTMLElement>('dialog[open] [aria-invalid="true"]')?.focus()
  }

  async function run(request: () => Promise<void>) {
    if (busy.value) return
    reset()
    busy.value = true
    try {
      await request()
    } catch (error) {
      failure.value = describeFailure(error)
      errors.value = { ...failure.value.fields }
    } finally {
      busy.value = false
    }
    if (Object.keys(errors.value).length) await focusInvalid()
  }

  /** Errors found before sending. Returns true when there is none. */
  function check(found: Record<string, string | false>) {
    reset()
    errors.value = Object.fromEntries(Object.entries(found).filter((entry): entry is [string, string] => !!entry[1]))
    if (!Object.keys(errors.value).length) return true
    void focusInvalid()
    return false
  }

  return { busy, failure, errors, message, run, check, reset }
}

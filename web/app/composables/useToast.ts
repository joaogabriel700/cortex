let nextId = 0

export function useToast() {
  const toasts = useState<Toast[]>('toasts', () => [])

  const { status } = useSessionState()

  function dismiss(id: number) {
    toasts.value = toasts.value.filter((item) => item.id !== id)
  }

  function show(message: string, options: { tone?: ToastTone; action?: ToastAction } = {}) {
    const id = ++nextId
    // An answer that arrives after the session ended must not leave a message behind.
    if (status.value === 'out') return id

    toasts.value = enqueueToast(toasts.value, { id, message, tone: options.tone ?? 'success', action: options.action })
    setTimeout(() => dismiss(id), options.action ? TOAST_WITH_ACTION_MS : TOAST_MS)

    return id
  }

  return { toasts, show, dismiss }
}

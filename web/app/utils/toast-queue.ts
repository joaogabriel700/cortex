export type ToastTone = 'success' | 'warning' | 'danger' | 'info'

export interface ToastAction {
  label: string
  run: () => void
}

export interface Toast {
  id: number
  message: string
  tone: ToastTone
  action?: ToastAction
}

export const MAX_TOASTS = 3
export const TOAST_MS = 3600
export const TOAST_WITH_ACTION_MS = 6000

/** At most three are shown: the oldest leaves first. */
export function enqueueToast(list: readonly Toast[], toast: Toast): Toast[] {
  return [...list, toast].slice(-MAX_TOASTS)
}

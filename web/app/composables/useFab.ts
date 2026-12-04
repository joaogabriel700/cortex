// On a phone, the "+" of the bottom bar creates whatever the current screen lists.
const action = shallowRef<(() => void) | null>(null)

export function useFab() {
  return action
}

// A creation asked from another screen (the command palette): runs once that screen is ready.
let asked = false

export function askFab() {
  asked = true
}

export function useFabAction(run: () => void) {
  onMounted(() => {
    action.value = run
    if (asked) {
      asked = false
      run()
    }
  })
  onBeforeUnmount(() => {
    if (action.value === run) action.value = null
  })
}

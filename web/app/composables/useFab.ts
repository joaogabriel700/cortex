// On a phone, the "+" of the bottom bar creates whatever the current screen lists.
const action = shallowRef<(() => void) | null>(null)

export function useFab() {
  return action
}

export function useFabAction(run: () => void) {
  onMounted(() => (action.value = run))
  onBeforeUnmount(() => {
    if (action.value === run) action.value = null
  })
}

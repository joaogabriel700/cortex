/** Which record the form is editing (null = a new one). The key remounts the form. */
export function useEditor<T extends { id: string }>() {
  const editing = shallowRef<{ record: T | null; parentId?: string; key: number } | null>(null)
  let key = 0

  return {
    editing,
    open: (record: T | null = null, parentId?: string) => (editing.value = { record, parentId, key: ++key }),
    close: () => (editing.value = null),
  }
}

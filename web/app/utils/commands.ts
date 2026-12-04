export interface Command {
  id: string
  label: string
  /** Screen to go to. */
  to: string
  /** After arriving, run what the "+" of that screen does. */
  create?: boolean
}

const plain = (text: string) => text.normalize('NFD').replace(/[\u0300-\u036f]/g, '').toLowerCase()

/** Every word typed must appear, accents and case aside; the order of the list is kept. */
export function matchCommands(commands: readonly Command[], query: string): Command[] {
  const words = plain(query).split(/\s+/).filter(Boolean)
  return commands.filter((command) => words.every((word) => plain(command.label).includes(word)))
}

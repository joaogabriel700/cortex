// UUIDv5 (SHA-1) in the namespace of the contract. Needs a secure context (https or localhost),
// which the session cookie already requires.
const NAMESPACE = 'bea5d7e4-d920-42eb-a455-3d5ac8f6abca'

export async function uuidv5(name: string, namespace: string = NAMESPACE): Promise<string> {
  const prefix = namespace.replaceAll('-', '').match(/../g)!.map((pair) => Number.parseInt(pair, 16))
  const text = new TextEncoder().encode(name)
  const input = new Uint8Array(prefix.length + text.length)
  input.set(prefix)
  input.set(text, prefix.length)
  const bytes = new Uint8Array(await crypto.subtle.digest('SHA-1', input)).slice(0, 16)
  bytes[6] = (bytes[6]! & 0x0f) | 0x50
  bytes[8] = (bytes[8]! & 0x3f) | 0x80
  const hex = Array.from(bytes, (byte) => byte.toString(16).padStart(2, '0')).join('')

  return `${hex.slice(0, 8)}-${hex.slice(8, 12)}-${hex.slice(12, 16)}-${hex.slice(16, 20)}-${hex.slice(20)}`
}

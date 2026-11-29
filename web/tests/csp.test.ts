import { spawnSync } from 'node:child_process'
import { mkdirSync, mkdtempSync, rmSync, writeFileSync } from 'node:fs'
import { tmpdir } from 'node:os'
import { join } from 'node:path'
import { fileURLToPath } from 'node:url'
import { describe, expect, it } from 'vitest'
// @ts-expect-error plain build script without type declarations
import { assertCompleteHtml, buildPolicy, inlineScriptHashes } from '../scripts/csp.mjs'

describe('content security policy', () => {
  it('hashes only executable inline scripts', () => {
    const html = [
      '<script src="/_nuxt/entry.js"></script>',
      '<script type="application/json" id="data">{}</script>',
      '<script>alert(1)</script>',
      '<script type="importmap">{"imports":{}}</script>',
    ].join('')

    expect(inlineScriptHashes(html)).toHaveLength(2)
    expect(inlineScriptHashes(html)[0]).toBe("'sha256-bhHHL3z2vDgxUt0W3dWQOrprscmda2Y5pLsLg4GF+pI='")
  })

  it("never allows 'unsafe-inline' or 'unsafe-eval' for scripts", () => {
    const scripts = buildPolicy(["'sha256-x'"]).split('; ').find((part: string) => part.startsWith('script-src'))

    expect(scripts).toBe("script-src 'self' 'sha256-x'")
  })
})

describe('complete pages', () => {
  const page = '<!DOCTYPE html><html><head></head><body></body></html>'

  it('accepts a page that ends at </html>, with or without a final newline', () => {
    expect(() => assertCompleteHtml('a.html', page)).not.toThrow()
    expect(() => assertCompleteHtml('a.html', page + '\n')).not.toThrow()
  })

  it('refuses the tail left by two writes of the same file, and a truncated page', () => {
    expect(() => assertCompleteHtml('index.html', page + 'enderedAt":1}]</script></body></html>')).toThrow(/index\.html: .* after <\/html>/)
    expect(() => assertCompleteHtml('index.html', '<html><body>')).toThrow(/truncated/)
  })

  // The command the Dockerfile runs: it must exit with an error, so the image is not built.
  it('stops the build when any page has a tail', () => {
    const root = mkdtempSync(join(tmpdir(), 'pages-'))
    const script = fileURLToPath(new URL('../scripts/csp.mjs', import.meta.url))
    const run = () => spawnSync(process.execPath, [script, root, join(root, 'csp.caddy')], { encoding: 'utf8' })
    try {
      mkdirSync(join(root, 'login'))
      writeFileSync(join(root, 'index.html'), page)
      writeFileSync(join(root, 'login', 'index.html'), page)
      expect(run().status).toBe(0)

      writeFileSync(join(root, 'login', 'index.html'), page + 'tail</html>')
      const failed = run()
      expect(failed.status).not.toBe(0)
      expect(failed.stderr).toContain('after </html>')
    } finally {
      rmSync(root, { recursive: true, force: true })
    }
  })
})

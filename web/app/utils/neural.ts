// The neural scene of the approved prototype (2D canvas, no library). Returns a function that stops it.
type Point = [number, number, number]

export function startNeuralScene(canvas: HTMLCanvasElement, { nodes = 90, progress = 0.55 } = {}): () => void {
  const context = canvas.getContext('2d')
  if (!context) return () => {}

  const golden = Math.PI * (3 - Math.sqrt(5))
  const points: Point[] = Array.from({ length: nodes }, (_, i) => {
    const y = 1 - (i / (nodes - 1)) * 2
    const radius = Math.sqrt(1 - y * y)
    return [Math.cos(golden * i) * radius, y, Math.sin(golden * i) * radius]
  })
  const edges: [number, number][] = []
  for (let i = 0; i < nodes; i++) {
    for (let j = i + 1; j < nodes; j++) {
      const a = points[i]!
      const b = points[j]!
      if (Math.hypot(a[0] - b[0], a[1] - b[1], a[2] - b[2]) < 1.15 * Math.sqrt((4 * Math.PI) / nodes)) edges.push([i, j])
    }
  }

  const root = document.documentElement
  // Heavy effects only at full motion and outside lite mode; otherwise a single still frame.
  const animated = () => root.dataset.motion === 'full' && root.dataset.lite !== 'true'
  const pulses: { edge: [number, number]; at: number; speed: number }[] = []
  const lit = (i: number) => (points[i]![1] + 1) / 2 > 1 - progress
  const rgba = (color: readonly number[], alpha: number) => `rgba(${color.join(',')},${alpha})`
  let rotation = 0
  let visible = true
  let last = 0
  let request = 0
  let width = 0
  let height = 0

  function draw(time: number) {
    request = 0
    const ctx = context!
    const delta = Math.min(50, time - (last || time))
    last = time
    if (animated()) rotation += delta * 0.00012
    ctx.clearRect(0, 0, width, height)

    const radius = Math.min(width, height) * 0.47
    const tilt = 0.38
    const projected: Point[] = points.map(([x, y, z]) => {
      const x1 = x * Math.cos(rotation) - z * Math.sin(rotation)
      const z1 = x * Math.sin(rotation) + z * Math.cos(rotation)
      const y1 = y * Math.cos(tilt) - z1 * Math.sin(tilt)
      const z2 = y * Math.sin(tilt) + z1 * Math.cos(tilt)
      const scale = 1 / (1.9 - z2 * 0.6)
      return [width / 2 + x1 * radius * scale * 1.3, height / 2 + y1 * radius * scale * 1.3, z2]
    })

    ctx.lineWidth = 1
    for (const [i, j] of edges) {
      const a = projected[i]!
      const b = projected[j]!
      const on = lit(i) && lit(j)
      const alpha = (0.06 + ((a[2] + b[2]) / 2 + 1) * 0.14) * (on ? 1.4 : 0.5)
      ctx.strokeStyle = rgba(on ? [94, 234, 212] : [120, 130, 170], alpha)
      ctx.beginPath()
      ctx.moveTo(a[0], a[1])
      ctx.lineTo(b[0], b[1])
      ctx.stroke()
    }
    projected.forEach(([x, y, z], i) => {
      const on = lit(i)
      const alpha = 0.35 + (z + 1) * 0.3
      const color = on ? (points[i]![0] > 0 ? [94, 234, 212] : [185, 140, 255]) : [140, 150, 190]
      ctx.fillStyle = rgba(color, on ? alpha : alpha * 0.5)
      ctx.beginPath()
      ctx.arc(x, y, (on ? 1.9 : 1.3) * (1 + z * 0.35), 0, 7)
      ctx.fill()
    })

    if (!animated()) return
    if (Math.random() < 0.08 && pulses.length < 14) {
      pulses.push({ edge: edges[Math.floor(Math.random() * edges.length)]!, at: 0, speed: 0.012 + Math.random() * 0.02 })
    }
    for (let i = pulses.length - 1; i >= 0; i--) {
      const pulse = pulses[i]!
      pulse.at += pulse.speed * (delta / 16)
      if (pulse.at >= 1) {
        pulses.splice(i, 1)
        continue
      }
      const a = projected[pulse.edge[0]]!
      const b = projected[pulse.edge[1]]!
      const x = a[0] + (b[0] - a[0]) * pulse.at
      const y = a[1] + (b[1] - a[1]) * pulse.at
      const glow = ctx.createRadialGradient(x, y, 0, x, y, 7)
      glow.addColorStop(0, 'rgba(255,255,255,.95)')
      glow.addColorStop(0.3, 'rgba(124,155,255,.6)')
      glow.addColorStop(1, 'rgba(124,155,255,0)')
      ctx.fillStyle = glow
      ctx.beginPath()
      ctx.arc(x, y, 7, 0, 7)
      ctx.fill()
    }
    // Pauses off screen and with the tab hidden.
    if (visible && !document.hidden) request = requestAnimationFrame(draw)
  }

  function start() {
    if (request) return
    last = 0
    if (animated()) request = requestAnimationFrame(draw)
    else draw(performance.now())
  }

  function resize() {
    const ratio = Math.min(1.5, window.devicePixelRatio || 1)
    width = canvas.clientWidth
    height = canvas.clientHeight
    canvas.width = width * ratio
    canvas.height = height * ratio
    context!.setTransform(ratio, 0, 0, ratio, 0, 0)
    cancelAnimationFrame(request)
    request = 0
    start()
  }

  const sizeObserver = new ResizeObserver(resize)
  const viewObserver = new IntersectionObserver(([entry]) => {
    visible = !!entry?.isIntersecting
    if (visible) start()
  })
  const motionObserver = new MutationObserver(resize)
  const onVisibility = () => {
    if (!document.hidden) start()
  }
  resize()
  sizeObserver.observe(canvas)
  viewObserver.observe(canvas)
  motionObserver.observe(root, { attributes: true, attributeFilter: ['data-motion', 'data-lite'] })
  document.addEventListener('visibilitychange', onVisibility)

  return () => {
    cancelAnimationFrame(request)
    visible = false
    sizeObserver.disconnect()
    viewObserver.disconnect()
    motionObserver.disconnect()
    document.removeEventListener('visibilitychange', onVisibility)
  }
}

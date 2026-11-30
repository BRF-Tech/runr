import { describe, expect, it } from 'vitest'
import { demoDomains, demoHost } from '@/utils/demoLinks'

// The regions of GET /settings: the demo region marks its function domain (demo_domain)
const REGIONS = [
  { id: 'r1', name: 'demo-region', is_demo: true, demo_domain: 'Demo-Region.runr.sh.' },
  { id: 'r2', name: 'eu-1', is_demo: false, demo_domain: null },
  { id: 'r3', name: 'demo-acme', is_demo: true, demo_domain: 'demo-acme.example.com' },
  // a synced copy without the field (an older API): no domain, no guard
  { id: 'r4', name: 'old-demo', is_demo: true },
]

describe('demoDomains', () => {
  it('lists the demo regions\' domains, lower-case and without the trailing dot', () => {
    expect(demoDomains(REGIONS)).toEqual(['demo-region.runr.sh', 'demo-acme.example.com'])
  })

  it('has none without demo regions', () => {
    expect(demoDomains([{ name: 'eu-1', is_demo: false, demo_domain: 'eu-1.example.com' }])).toEqual([])
    expect(demoDomains(undefined)).toEqual([])
  })
})

describe('demoHost', () => {
  const domains = demoDomains(REGIONS)

  it('matches a project URL, an environment or rollout host and the domain itself', () => {
    expect(demoHost('https://demo-xaas-http.demo-region.runr.sh', domains)).toBe('demo-xaas-http.demo-region.runr.sh')
    expect(demoHost('https://canary-demo-faas-http.demo-region.runr.sh/path?x=1', domains)).toBe('canary-demo-faas-http.demo-region.runr.sh')
    expect(demoHost('http://DEMO-REGION.runr.sh/', domains)).toBe('demo-region.runr.sh')
    expect(demoHost('https://shop.demo-acme.example.com', domains)).toBe('shop.demo-acme.example.com')
  })

  it('leaves every other link alone', () => {
    expect(demoHost('https://runr.sh/docs/', domains)).toBeNull()
    expect(demoHost('https://demo.runr.sh/projects', domains)).toBeNull()
    // whole labels only
    expect(demoHost('https://evil-demo-region.runr.sh', domains)).toBeNull()
    expect(demoHost('https://demo-region.runr.sh.evil.example', domains)).toBeNull()
    expect(demoHost('mailto:hello@demo-region.runr.sh', domains)).toBeNull()
    expect(demoHost('/projects/p1', domains)).toBeNull()
    expect(demoHost('https://demo-xaas-http.demo-region.runr.sh', [])).toBeNull()
    expect(demoHost('', domains)).toBeNull()
  })
})

// Links into a demo region (GET /settings regions[].demo_domain): the region has no cluster, so
// nothing answers at its projects' URLs (<slug>.<domain>, the environments' and rollouts' hosts).
// The console shows its demo screen for such a link instead of opening it (useDemoLinkGuard).

/** The demo regions' function domains, lower-case and without a trailing dot. */
export function demoDomains(regions) {
  return [...new Set((regions ?? [])
    .filter(r => r?.is_demo && typeof r.demo_domain === 'string' && r.demo_domain.trim() !== '')
    .map(r => r.demo_domain.trim().toLowerCase().replace(/\.$/, '')))]
}

/**
 * The host of an http(s) URL when it is one of the domains or a name under one, else null.
 * A domain only matches whole labels: "evil-demo-region.example" is not under "demo-region.example".
 */
export function demoHost(href, domains) {
  if (!href || !domains?.length) return null
  let url
  try {
    url = new URL(href, typeof window !== 'undefined' ? window.location.href : undefined)
  } catch {
    return null
  }
  if (url.protocol !== 'http:' && url.protocol !== 'https:') return null
  const host = url.hostname.toLowerCase().replace(/\.$/, '')
  return domains.some(d => host === d || host.endsWith(`.${d}`)) ? host : null
}

import { computed, ref } from 'vue'
import { useSettingsStore } from '@/stores/settings'
import { demoDomains, demoHost } from '@/utils/demoLinks'

// The link a visitor followed into a demo region: { url, host, region } while the demo screen
// (DemoLinkDialog) shows, else null. One for the whole console.
const current = ref(null)
let installed = null

/**
 * One guard for every link of the console, whichever page or component renders it: a click
 * (also a middle click, Ctrl/Cmd-click or Enter) on a link whose host belongs to a demo region
 * does not open it and shows the demo screen instead. Every other link opens as before.
 */
export function useDemoLinkGuard() {
  const settings = useSettingsStore()
  const domains = computed(() => demoDomains(settings.data.regions))

  function regionOf(host) {
    return (settings.data.regions ?? []).find(r => r?.is_demo && demoHost(`https://${host}`, demoDomains([r])))?.name ?? null
  }

  function onClick(event) {
    if (event.type === 'auxclick' && event.button !== 1) return
    const link = event.target?.closest?.('a[href]')
    if (!link) return
    const host = demoHost(link.getAttribute('href'), domains.value)
    if (!host) return
    event.preventDefault()
    current.value = { url: link.href, host, region: regionOf(host) }
  }

  /** Listens on the document (capture: before a component's own click handler stops the event). */
  function install(doc = document) {
    if (installed) return
    doc.addEventListener('click', onClick, true)
    doc.addEventListener('auxclick', onClick, true)
    installed = { doc, onClick }
  }

  function uninstall() {
    if (!installed) return
    installed.doc.removeEventListener('click', installed.onClick, true)
    installed.doc.removeEventListener('auxclick', installed.onClick, true)
    installed = null
  }

  function close() {
    current.value = null
  }

  return { current, domains, install, uninstall, close }
}

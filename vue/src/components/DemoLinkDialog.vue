<script setup>
import { onBeforeUnmount, onMounted, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { FlaskConical, X } from '@lucide/vue'
import { useDemoLinkGuard } from '@/composables/useDemoLinkGuard'
import { useAuthStore } from '@/stores/auth'
import { useSettingsStore } from '@/stores/settings'

// The demo screen: a link into a demo region (no cluster, nothing answers there) opens this
// instead of a browser error page. App.vue mounts it once; useDemoLinkGuard decides which links.
const { t } = useI18n()
const { current, install, uninstall, close } = useDemoLinkGuard()
const auth = useAuthStore()
const settings = useSettingsStore()

// The guard needs the regions (GET /settings) before the first click: loaded once signed in
function loadRegions() {
  if (auth.token && !settings.loaded) settings.fetch().catch(() => {})
}

function onKey(e) {
  if (e.key === 'Escape' && current.value) close()
}

onMounted(() => {
  install()
  loadRegions()
  document.addEventListener('keydown', onKey)
})
onBeforeUnmount(() => {
  close()
  uninstall()
  document.removeEventListener('keydown', onKey)
})
watch(() => auth.token, loadRegions)
</script>

<template>
  <Teleport to="body">
    <div v-if="current" class="fixed inset-0 flex items-center justify-center p-4" style="z-index: 70" data-test="demo-link-dialog">
      <div class="absolute inset-0 bg-black/70 backdrop-blur-xs" @click="close" />
      <div class="relative card w-full max-w-md" role="dialog" aria-modal="true" aria-labelledby="demo-link-title">
        <button
          type="button"
          class="absolute top-3 right-3 text-gray-400 hover:text-gray-100 transition-colors"
          :aria-label="t('demoLink.close')"
          @click="close"
        ><X class="w-4 h-4" /></button>
        <h2 id="demo-link-title" class="flex items-center gap-2 text-base font-semibold text-gray-100 mb-3 pr-6">
          <FlaskConical class="w-4 h-4 text-brand-400 shrink-0" />{{ t('demoLink.title') }}
        </h2>
        <p class="text-sm text-gray-400 mb-3">
          {{ current.region ? t('demoLink.body', { region: current.region }) : t('demoLink.bodyNoRegion') }}
        </p>
        <p class="text-xs font-mono text-brand-400 break-all rounded-md border border-gray-800 bg-gray-900/60 px-3 py-2 mb-3" data-test="demo-link-url">{{ current.url }}</p>
        <p class="text-sm text-gray-400 mb-6">{{ t('demoLink.own') }}</p>
        <div class="flex flex-wrap justify-end gap-2">
          <a class="btn-secondary" href="https://runr.sh" target="_blank" rel="noopener" data-test="demo-link-runr">{{ t('demoLink.install') }}</a>
          <button type="button" class="btn-primary" data-test="demo-link-close" @click="close">{{ t('demoLink.ok') }}</button>
        </div>
      </div>
    </div>
  </Teleport>
</template>

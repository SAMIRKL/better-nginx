<script setup lang="ts">
import { watch } from 'vue'
import { RouterView, useRoute } from 'vue-router'
import { useI18n } from 'vue-i18n'
import BnToasts from '@/components/ui/BnToasts.vue'
import BnConfirmDialog from '@/components/ui/BnConfirmDialog.vue'

const route = useRoute()
const { t, locale } = useI18n()

watch(
  [() => route.meta.section, locale],
  () => {
    const section = route.meta.section as string | undefined
    document.title = section ? `${t('nav.' + section)} · Better Nginx` : 'Better Nginx'
  },
  { immediate: true },
)
</script>

<template>
  <RouterView />
  <BnToasts />
  <BnConfirmDialog />
</template>

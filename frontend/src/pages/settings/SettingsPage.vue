<script setup lang="ts">
import { ref, computed } from 'vue'
import { useI18n } from 'vue-i18n'
import BnPageHeader from '@/components/ui/BnPageHeader.vue'
import BnTabs from '@/components/ui/BnTabs.vue'
import AccountSettings from './AccountSettings.vue'
import AppearanceSettings from './AppearanceSettings.vue'

const { t } = useI18n()
const tab = ref('account')
const tabs = computed(() => [
  { key: 'account', label: t('settings.tabs.account') },
  { key: 'appearance', label: t('settings.tabs.appearance') },
])
</script>

<template>
  <div>
    <BnPageHeader :title="$t('settings.title')" :subtitle="$t('settings.subtitle')" />
    <BnTabs v-model="tab" :tabs="tabs" />
    <AccountSettings v-if="tab === 'account'" />
    <AppearanceSettings v-else-if="tab === 'appearance'" />
  </div>
</template>

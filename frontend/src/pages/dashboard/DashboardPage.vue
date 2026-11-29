<script setup lang="ts">
import BnPageHeader from '@/components/ui/BnPageHeader.vue'
import BnStat from '@/components/ui/BnStat.vue'
import { useSystemStore } from '@/stores/system'

const system = useSystemStore()
</script>

<template>
  <div>
    <BnPageHeader :title="$t('nav.dashboard')" :subtitle="$t('app.tagline')" />
    <div class="grid gap-4 sm:grid-cols-3">
      <BnStat label="Agent" :value="system.health ? (system.health.agent.available ? 'online' : 'offline') : null" />
      <BnStat label="Nginx" :value="system.health?.nginx.version ?? null" :hint="system.health?.nginx.edition ?? undefined" />
      <BnStat label="Better Nginx" :value="system.health?.version ?? null" />
    </div>
  </div>
</template>

<script setup lang="ts">
import { computed } from 'vue'
import { Info, TriangleAlert, CircleX, OctagonAlert } from 'lucide-vue-next'
import BnBadge from '@/components/ui/BnBadge.vue'
import type { NotificationLevel } from '@/types/monitoring'

// icon + word + colour, never colour alone
const props = defineProps<{ level: NotificationLevel }>()
const map = {
  info: { tone: 'info', icon: Info },
  warning: { tone: 'warning', icon: TriangleAlert },
  error: { tone: 'danger', icon: CircleX },
  critical: { tone: 'danger', icon: OctagonAlert },
} as const
const v = computed(() => map[props.level] ?? map.info)
</script>

<template>
  <BnBadge :tone="v.tone">
    <component :is="v.icon" class="size-3" aria-hidden="true" />
    {{ $t('notifications.levels.' + level) }}
  </BnBadge>
</template>

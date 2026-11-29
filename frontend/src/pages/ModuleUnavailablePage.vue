<script setup lang="ts">
import { useRoute } from 'vue-router'
import { Construction } from 'lucide-vue-next'
import BnPageHeader from '@/components/ui/BnPageHeader.vue'
import BnCard from '@/components/ui/BnCard.vue'
import BnEmptyState from '@/components/ui/BnEmptyState.vue'

const route = useRoute()
</script>

<template>
  <div>
    <BnPageHeader :title="$t('nav.' + (route.meta.section as string))" />
    <BnCard>
      <BnEmptyState :icon="Construction" :title="$t('unavailable.title')" :text="$t('unavailable.text')" />
    </BnCard>
  </div>
</template>

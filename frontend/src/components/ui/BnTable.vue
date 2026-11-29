<script setup lang="ts">
// just consistent table styling; pages write their own <thead>/<tbody>
</script>

<template>
  <div class="scrollbar-thin overflow-x-auto">
    <table
      class="w-full text-sm [&_tbody_tr]:border-t [&_tbody_tr]:border-slate-100 [&_tbody_tr:hover]:bg-slate-50 dark:[&_tbody_tr]:border-slate-800 dark:[&_tbody_tr:hover]:bg-slate-800/40 [&_td]:px-4 [&_td]:py-3 [&_th]:px-4 [&_th]:py-2.5 [&_th]:text-start [&_th]:text-xs [&_th]:font-medium [&_th]:text-slate-500 dark:[&_th]:text-slate-400"
    >
      <slot />
    </table>
  </div>
</template>

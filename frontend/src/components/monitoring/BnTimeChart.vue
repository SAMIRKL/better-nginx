<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, ref } from 'vue'
import VChart from 'vue-echarts'
import { use } from 'echarts/core'
import { LineChart } from 'echarts/charts'
import { GridComponent, TooltipComponent, LegendComponent } from 'echarts/components'
import { CanvasRenderer } from 'echarts/renderers'
import { SERIES_DARK, SERIES_LIGHT, CHART_INK } from '@/lib/chartPalette'

use([LineChart, GridComponent, TooltipComponent, LegendComponent, CanvasRenderer])

export interface ChartSeries {
  name: string
  points: [number, number][]
}

const props = withDefaults(
  defineProps<{
    series: ChartSeries[]
    format?: (v: number) => string
    height?: number
    // fixed top for percentages, otherwise echarts picks one
    max?: number
    // the x axis always shows the whole range (seconds), so a lone sample isn't stretched over days
    range?: number
    // counts (connections, workers): no 0.25 ticks
    integer?: boolean
    label: string
  }>(),
  { format: (v: number) => String(Math.round(v * 100) / 100), height: 200, max: undefined, range: 3600 },
)

// follow the theme class the shell puts on <html>
const dark = ref(document.documentElement.classList.contains('dark'))
let observer: MutationObserver | null = null
onMounted(() => {
  observer = new MutationObserver(() => (dark.value = document.documentElement.classList.contains('dark')))
  observer.observe(document.documentElement, { attributes: true, attributeFilter: ['class'] })
})
onBeforeUnmount(() => observer?.disconnect())

// a hole in the samples (collector stopped, agent down) stays a hole in the line.
// The api averages into buckets of range/240 (at least a minute), same here.
function withGaps(points: [number, number][]): [number, number | null][] {
  const step = Math.max(60, props.range / 240) * 1000
  const out: [number, number | null][] = []
  points.forEach((p, i) => {
    if (i > 0 && p[0] - points[i - 1]![0] > step * 3) out.push([points[i - 1]![0] + step, null])
    out.push(p)
  })
  return out
}

const empty = computed(() => props.series.every((s) => s.points.length === 0))

const option = computed(() => {
  const ink = dark.value ? CHART_INK.dark : CHART_INK.light
  const colors = dark.value ? SERIES_DARK : SERIES_LIGHT
  const many = props.series.length > 1
  const now = Date.now()
  return {
    color: colors,
    animation: false,
    grid: { left: 8, right: 16, top: many ? 34 : 12, bottom: 8, containLabel: true },
    legend: many ? { top: 0, left: 0, icon: 'roundRect', itemWidth: 12, itemHeight: 4, textStyle: { color: ink.text, fontSize: 11 } } : undefined,
    tooltip: {
      trigger: 'axis',
      axisPointer: { type: 'line', lineStyle: { color: ink.axis } },
      backgroundColor: ink.tooltipBg,
      borderColor: ink.axis,
      textStyle: { color: ink.tooltipText, fontSize: 12 },
      valueFormatter: (v: number | null) => (v === null || v === undefined ? '—' : props.format(v)),
    },
    xAxis: {
      type: 'time',
      min: now - props.range * 1000,
      max: now,
      axisLine: { lineStyle: { color: ink.axis } },
      axisTick: { show: false },
      axisLabel: { color: ink.muted, fontSize: 11, hideOverlap: true },
      splitLine: { show: false },
    },
    yAxis: {
      type: 'value',
      min: 0,
      max: props.max,
      splitNumber: 3,
      minInterval: props.integer ? 1 : undefined,
      axisLabel: { color: ink.muted, fontSize: 11, formatter: (v: number) => props.format(v) },
      splitLine: { lineStyle: { color: ink.grid } },
    },
    series: props.series.map((s) => ({
      name: s.name,
      type: 'line',
      data: withGaps(s.points),
      // a dot when there's nothing to draw a line between
      // a dot where a sample has no neighbour to draw a line to
      showSymbol: s.points.length === 1,
      connectNulls: false,
      symbolSize: 8,
      lineStyle: { width: 2 },
      emphasis: { focus: 'series' },
    })),
  }
})

// the same numbers as text, for screen readers and for colours that are hard to tell apart
const summary = computed(() =>
  props.series.map((s) => {
    const v = s.points.map((p) => p[1])
    return {
      name: s.name,
      latest: v.length ? props.format(v[v.length - 1]!) : '—',
      min: v.length ? props.format(Math.min(...v)) : '—',
      avg: v.length ? props.format(v.reduce((a, b) => a + b, 0) / v.length) : '—',
      max: v.length ? props.format(Math.max(...v)) : '—',
    }
  }),
)
</script>

<template>
  <div>
    <div v-if="empty" class="flex items-center justify-center rounded-lg border border-dashed border-slate-200 text-xs text-slate-500 dark:border-slate-800" :style="{ height: height + 'px' }">
      {{ $t('monitoring.noSamples') }}
    </div>
    <div v-else dir="ltr" role="img" :aria-label="label" :style="{ height: height + 'px' }">
      <VChart :option="option" autoresize />
    </div>
    <details v-if="!empty" class="mt-2 text-xs">
      <summary class="cursor-pointer text-slate-500 select-none hover:text-slate-700 dark:hover:text-slate-300">{{ $t('monitoring.showValues') }}</summary>
      <table class="mt-2 w-full text-start tabular-nums">
        <thead class="text-slate-500">
          <tr>
            <th class="py-1 text-start font-medium">{{ $t('monitoring.series') }}</th>
            <th class="py-1 text-end font-medium">{{ $t('monitoring.latest') }}</th>
            <th class="py-1 text-end font-medium">{{ $t('monitoring.min') }}</th>
            <th class="py-1 text-end font-medium">{{ $t('monitoring.avg') }}</th>
            <th class="py-1 text-end font-medium">{{ $t('monitoring.max') }}</th>
          </tr>
        </thead>
        <tbody class="text-slate-700 dark:text-slate-300">
          <tr v-for="s in summary" :key="s.name" class="border-t border-slate-100 dark:border-slate-800">
            <td class="py-1">{{ s.name }}</td>
            <td class="py-1 text-end">{{ s.latest }}</td>
            <td class="py-1 text-end">{{ s.min }}</td>
            <td class="py-1 text-end">{{ s.avg }}</td>
            <td class="py-1 text-end">{{ s.max }}</td>
          </tr>
        </tbody>
      </table>
    </details>
  </div>
</template>

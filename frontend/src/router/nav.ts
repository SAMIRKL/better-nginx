import type { Component } from 'vue'
import {
  LayoutDashboard, Globe, ArrowLeftRight, ShieldCheck, FileCode2, ScrollText, Activity, Lock, Code2, Server, Archive, Settings, Radar, PackageCheck,
} from 'lucide-vue-next'

export interface NavItem {
  key: string // i18n key under nav.*
  to: string
  icon: Component
  group: 'overview' | 'sites' | 'server' | 'system'
  // shown in quick mode sidebar; the rest is still reachable via the command palette
  quick?: boolean
}

// order follows the spec's sidebar list
export const navItems: NavItem[] = [
  { key: 'dashboard', to: '/', icon: LayoutDashboard, group: 'overview', quick: true },
  { key: 'websites', to: '/websites', icon: Globe, group: 'sites', quick: true },
  { key: 'proxy', to: '/proxy', icon: ArrowLeftRight, group: 'sites', quick: true },
  { key: 'ssl', to: '/ssl', icon: ShieldCheck, group: 'sites', quick: true },
  { key: 'config', to: '/config', icon: FileCode2, group: 'server' },
  { key: 'logs', to: '/logs', icon: ScrollText, group: 'server', quick: true },
  { key: 'monitoring', to: '/monitoring', icon: Activity, group: 'server' },
  { key: 'security', to: '/security', icon: Lock, group: 'server' },
  { key: 'php', to: '/php', icon: Code2, group: 'server' },
  { key: 'services', to: '/services', icon: Server, group: 'system', quick: true },
  { key: 'backups', to: '/backups', icon: Archive, group: 'system' },
  { key: 'updates', to: '/updates', icon: PackageCheck, group: 'system' },
  { key: 'settings', to: '/settings', icon: Settings, group: 'system', quick: true },
  { key: 'discovery', to: '/discovery', icon: Radar, group: 'system' },
]

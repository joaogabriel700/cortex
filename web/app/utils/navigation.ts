import { BookOpen, Briefcase, Inbox, ListChecks, Sun, Target, Wallet } from '@lucide/vue'
import type { Component } from 'vue'

export interface NavItem {
  key: 'today' | 'finance' | 'tasks' | 'studies' | 'goals' | 'career' | 'ideas'
  icon: Component
  color?: string
  /** Absent while the screen does not exist: the item shows "coming soon". */
  to?: string
}

export const TODAY: NavItem = { key: 'today', icon: Sun, color: 'var(--axon-400)', to: '/' }
export const FINANCE: NavItem = { key: 'finance', icon: Wallet, color: 'var(--mod-financas)', to: '/financas' }
export const TASKS: NavItem = { key: 'tasks', icon: ListChecks, color: 'var(--mod-tarefas)', to: '/tarefas' }
export const LATER: NavItem[] = [
  { key: 'studies', icon: BookOpen, color: 'var(--mod-estudos)', to: '/estudos' },
  { key: 'goals', icon: Target, color: 'var(--mod-objetivos)', to: '/objetivos' },
  { key: 'career', icon: Briefcase, color: 'var(--mod-carreira)', to: '/carreira' },
]
export const MODULES: NavItem[] = [TODAY, FINANCE, TASKS, ...LATER]
export const IDEAS: NavItem = { key: 'ideas', icon: Inbox, to: '/ideias' }

/** Finance stays marked on its inner screens. */
export function isActive(item: NavItem, path: string): boolean {
  return !!item.to && (item.to === '/' ? path === '/' : path === item.to || path.startsWith(`${item.to}/`))
}

/** The finance screens, in the order of their menu; key is under finance. in the texts. */
export const FINANCE_SECTIONS = [
  { to: '/financas', key: 'month' },
  { to: '/financas/extrato', key: 'statement' },
  { to: '/financas/recorrentes', key: 'recurrences' },
  { to: '/financas/cartoes', key: 'cards' },
  { to: '/financas/investimentos', key: 'investments' },
  { to: '/financas/simulador', key: 'simulator' },
  { to: '/financas/importar', key: 'imports' },
  { to: '/financas/contas', key: 'accounts' },
  { to: '/financas/categorias', key: 'categories' },
] as const

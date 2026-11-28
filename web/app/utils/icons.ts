import {
  Banknote, Briefcase, Bus, CircleQuestionMark, Fuel, Gift, GraduationCap, HeartPulse, House, Landmark,
  PartyPopper, PiggyBank, Plane, Receipt, Repeat, ShoppingBag, Smartphone, Sparkles, Tag, Undo2,
  Utensils, Wallet,
} from '@lucide/vue'
import type { Component } from 'vue'
import type { AccountType } from './finance'

// Imported one by one, so only these go into the bundle. Keys are the names stored in categories.icon.
const CATEGORY: Record<string, Component> = {
  tag: Tag, house: House, utensils: Utensils, 'shopping-bag': ShoppingBag, bus: Bus, fuel: Fuel,
  plane: Plane, 'heart-pulse': HeartPulse, 'graduation-cap': GraduationCap, 'party-popper': PartyPopper,
  repeat: Repeat, receipt: Receipt, briefcase: Briefcase, sparkles: Sparkles, 'undo-2': Undo2, gift: Gift,
}

export function categoryIcon(name: string): Component {
  return Object.hasOwn(CATEGORY, name) ? CATEGORY[name]! : CircleQuestionMark
}

/** Accounts have no color in the API: it follows the type. */
export const ACCOUNT_LOOK: Record<AccountType, { icon: Component; color: string }> = {
  checking: { icon: Landmark, color: 'var(--axon-400)' },
  savings: { icon: PiggyBank, color: 'var(--signal-400)' },
  cash: { icon: Banknote, color: 'var(--mod-tarefas)' },
  digital_wallet: { icon: Smartphone, color: 'var(--dendrite-400)' },
  other: { icon: Wallet, color: 'var(--text-2)' },
}

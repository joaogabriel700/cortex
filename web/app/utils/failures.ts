// How a failed request is shown. Screens decide by status and code, never by the server's text.
import { ApiError } from './api-client'

export type FailureKind = 'conflict' | 'gone' | 'fields' | 'offline' | 'rate' | 'busy' | 'refused' | 'unknown'

export interface Failure {
  kind: FailureKind
  /** Translation key under "errors". */
  key: string
  /** Field name to translation key under "errors". */
  fields: Record<string, string>
}

const FIELD_CODES = new Set(['required', 'blank', 'max', 'date', 'out_of_range', 'same_account', 'currency', 'prohibited', 'password_policy', 'same_password', 'password_mismatch'])

// Problem codes that belong to one field of the form.
const CODE_FIELD: Record<string, string> = {
  category_depth: 'parent_id',
  current_password_invalid: 'current_password',
  currency_immutable: 'currency',
  currency_counter_amount: 'counter_account_id',
}

export function describeFailure(error: unknown): Failure {
  const failure = (kind: FailureKind, key: string, fields: Failure['fields'] = {}): Failure => ({ kind, key, fields })
  if (error instanceof Error && error.message === 'outbox_busy') return failure('refused', 'outbox_busy')
  if (!(error instanceof ApiError)) return failure('unknown', 'unknown')

  if (error.status === 412 || error.code === 'version_conflict') return failure('conflict', 'conflict')
  if (error.status === 404) return failure('gone', 'gone')
  if (error.status === 0 && error.code === 'network_error') return failure('offline', 'network')
  if (error.status === 429) return failure('rate', 'too_many_requests')
  if (error.code === 'demo_account_locked') return failure('refused', error.code)
  // The web server answers a too large body without a problem document: the status tells.
  if (error.status === 413) return failure('refused', 'payload_too_large')
  if (error.status === 503) return failure('busy', 'busy')

  const field = CODE_FIELD[error.code]
  if (field) return failure('fields', error.code, { [field]: error.code })

  if (error.code === 'validation_failed') {
    const fields = Object.fromEntries(
      error.errors.map((item) => [item.field, FIELD_CODES.has(item.code) ? item.code : 'invalid']),
    )

    return failure('fields', 'validation', fields)
  }
  if (['invalid_reference', 'write_rejected', 'identity_field_immutable', 'occurrence_already_confirmed', 'occurrence_skipped', 'has_live_children', 'goal_source_taken', 'card_has_history', 'nothing_to_anticipate', 'link_plan_item_twice', 'record_already_linked', 'link_plan_kind', 'link_plan_currency', 'link_plan_product', 'link_plan_item_mismatch', 'course_already_planned', 'course_without_price', 'unsupported_file', 'file_type_mismatch', 'too_many_attachments', 'simulation_too_large', 'paid_invoice_change'].includes(error.code)) {
    return failure('refused', error.code)
  }

  return failure('unknown', 'unknown')
}

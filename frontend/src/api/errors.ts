import type { FieldPath, FieldValues, UseFormSetError } from 'react-hook-form';
import { en } from '@/i18n/en';
import type { ApiErrorCode } from './types';

export interface ApiClientErrorOptions {
  status: number;
  code: ApiErrorCode | string;
  message: string;
  fieldErrors?: Record<string, string[]>;
  meta?: Record<string, unknown>;
  retryAfterSeconds?: number | null;
  isNetworkError?: boolean;
}

export class ApiClientError extends Error {
  readonly status: number;
  readonly code: ApiErrorCode | string;
  readonly fieldErrors: Record<string, string[]>;
  readonly meta?: Record<string, unknown>;
  readonly retryAfterSeconds: number | null;
  readonly isNetworkError: boolean;

  constructor(options: ApiClientErrorOptions) {
    super(options.message);
    this.name = 'ApiClientError';
    this.status = options.status;
    this.code = options.code;
    this.fieldErrors = options.fieldErrors ?? {};
    this.meta = options.meta;
    this.retryAfterSeconds = options.retryAfterSeconds ?? null;
    this.isNetworkError = options.isNetworkError ?? false;
  }
}

export function isApiClientError(error: unknown): error is ApiClientError {
  return error instanceof ApiClientError;
}

const KNOWN_ERROR_MESSAGES: Partial<Record<string, string>> = {
  validation_failed: en.errors.validation_failed,
  unauthenticated: en.errors.unauthenticated,
  forbidden: en.errors.forbidden,
  not_found: en.errors.not_found,
  conflict: en.errors.conflict,
  too_many_requests: en.errors.too_many_requests,
  account_pending_approval: en.errors.account_pending_approval,
  invalid_credentials: en.errors.invalid_credentials,
  invalid_token: en.errors.invalid_token,
  unverified_email: en.errors.unverified_email,
  account_exists_link_required: en.errors.account_exists_link_required,
  doctor_id_required: en.errors.doctor_id_required,
  email_change_not_allowed: en.errors.email_change_not_allowed,
  password_change_not_allowed: en.errors.password_change_not_allowed,
  idempotency_key_conflict: en.errors.idempotency_key_conflict,
  patient_has_clinical_updates: en.errors.patient_has_clinical_updates,
  cannot_deactivate_self: en.errors.cannot_deactivate_self,
  doctor_already_deactivated: en.errors.doctor_already_deactivated,
  doctor_not_deactivated: en.errors.doctor_not_deactivated,
  doctor_already_approved: en.errors.doctor_already_approved,
  doctor_is_deactivated: en.errors.doctor_is_deactivated,
  service_unavailable: en.errors.service_unavailable,
  server_error: en.errors.server_error,
  network_error: en.errors.network_error,
};

export function getErrorMessage(error: unknown): string {
  if (!isApiClientError(error)) {
    return en.errors.unknown_error;
  }

  if (error.isNetworkError) {
    return en.errors.network_error;
  }

  // Prefer server message for specific inactive/conflict details when available,
  // otherwise map from our localized dictionary.
  if (error.code === 'unauthenticated' && error.message && error.message !== 'Unauthenticated.') {
    return error.message;
  }

  return KNOWN_ERROR_MESSAGES[error.code] ?? error.message ?? en.errors.unknown_error;
}

export function applyServerValidationErrors<TFieldValues extends FieldValues>(
  error: ApiClientError,
  setError: UseFormSetError<TFieldValues>,
  allowedFields?: ReadonlyArray<FieldPath<TFieldValues>>,
): boolean {
  const entries = Object.entries(error.fieldErrors);
  if (entries.length === 0) {
    return false;
  }

  let mappedAny = false;
  for (const [field, messages] of entries) {
    const firstMessage = messages[0];
    if (!firstMessage) continue;

    if (!allowedFields || allowedFields.includes(field as FieldPath<TFieldValues>)) {
      setError(field as FieldPath<TFieldValues>, {
        type: 'server',
        message: firstMessage,
      });
      mappedAny = true;
    }
  }

  return mappedAny;
}

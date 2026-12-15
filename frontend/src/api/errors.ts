import type { FieldPath, FieldValues, UseFormSetError } from 'react-hook-form';
import { getCurrentDictionary } from '@/i18n/I18nContext';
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

export function getErrorMessage(error: unknown): string {
  const dict = getCurrentDictionary();

  if (!isApiClientError(error)) {
    return dict.errors.unknown_error;
  }

  if (error.isNetworkError) {
    return dict.errors.network_error;
  }

  // Prefer server message for specific inactive/conflict details when available,
  // otherwise map from our localized dictionary.
  if (error.code === 'unauthenticated' && error.message && error.message !== 'Unauthenticated.') {
    return error.message;
  }

  const errorsMap = dict.errors as Record<string, string>;
  return errorsMap[error.code] ?? error.message ?? dict.errors.unknown_error;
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

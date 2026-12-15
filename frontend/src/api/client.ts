import { getCurrentDictionary } from '@/i18n/I18nContext';
import { env } from '@/lib/env';
import { getAuthToken } from '@/lib/session';
import { ApiClientError } from './errors';
import type { ApiErrorEnvelope, ApiResponseResult, ApiSuccessEnvelope } from './types';

export interface ApiRequestOptions {
  method?: 'GET' | 'POST' | 'PUT' | 'PATCH' | 'DELETE';
  body?: unknown;
  query?: Record<string, string | number | boolean | null | undefined>;
  headers?: Record<string, string>;
  /** Set to false for public endpoints that should not attach Bearer tokens or trigger session-expired redirects. */
  auth?: boolean;
  signal?: AbortSignal;
}

type UnauthorizedHandler = () => void;
let unauthorizedHandler: UnauthorizedHandler | null = null;

export function registerUnauthorizedHandler(handler: UnauthorizedHandler | null): void {
  unauthorizedHandler = handler;
}

function parseRetryAfterSeconds(headerValue: string | null): number | null {
  if (!headerValue) {
    return null;
  }

  const trimmed = headerValue.trim();
  if (/^\d+$/.test(trimmed)) {
    const seconds = Number.parseInt(trimmed, 10);
    return Number.isFinite(seconds) && seconds > 0 ? seconds : null;
  }

  const parsedDate = Date.parse(trimmed);
  if (!Number.isNaN(parsedDate)) {
    const diffSeconds = Math.ceil((parsedDate - Date.now()) / 1000);
    return diffSeconds > 0 ? diffSeconds : 1;
  }

  return null;
}

function buildUrl(
  path: string,
  query?: Record<string, string | number | boolean | null | undefined>,
): string {
  const normalizedPath = path.startsWith('/') ? path : `/${path}`;
  const fullPath = `${env.apiBaseUrl}${normalizedPath}`;

  if (!query) {
    return fullPath;
  }

  const params = new URLSearchParams();
  for (const [key, value] of Object.entries(query)) {
    if (value !== undefined && value !== null && value !== '') {
      params.append(key, String(value));
    }
  }

  const qs = params.toString();
  return qs ? `${fullPath}?${qs}` : fullPath;
}

function defaultCodeForStatus(status: number): string {
  switch (status) {
    case 401:
      return 'unauthenticated';
    case 403:
      return 'forbidden';
    case 404:
      return 'not_found';
    case 409:
      return 'conflict';
    case 422:
      return 'validation_failed';
    case 426:
      return 'client_upgrade_required';
    case 429:
      return 'too_many_requests';
    case 503:
      return 'service_unavailable';
    default:
      return status >= 500 ? 'server_error' : 'http_error';
  }
}

export async function apiRequest<T, M = undefined>(
  path: string,
  options: ApiRequestOptions = {},
): Promise<ApiResponseResult<T, M>> {
  const {
    method = 'GET',
    body,
    query,
    headers: extraHeaders,
    auth = true,
    signal,
  } = options;

  const headers = new Headers({
    Accept: 'application/json',
    'X-Client-Capabilities': 'observation-only-updates',
  });

  if (body !== undefined) {
    headers.set('Content-Type', 'application/json');
  }

  let sentAuthToken = false;
  if (auth) {
    const token = getAuthToken();
    if (token) {
      headers.set('Authorization', `Bearer ${token}`);
      sentAuthToken = true;
    }
  }

  if (extraHeaders) {
    for (const [key, value] of Object.entries(extraHeaders)) {
      headers.set(key, value);
    }
  }

  let response: Response;
  try {
    response = await fetch(buildUrl(path, query), {
      method,
      headers,
      body: body !== undefined ? JSON.stringify(body) : undefined,
      signal,
    });
  } catch (err) {
    if (err instanceof DOMException && err.name === 'AbortError') {
      throw err;
    }

    throw new ApiClientError({
      status: 0,
      code: 'network_error',
      message: getCurrentDictionary().errors.network_error,
      isNetworkError: true,
    });
  }

  const retryAfterSeconds =
    response.status === 429
      ? (parseRetryAfterSeconds(response.headers.get('Retry-After')) ?? 60)
      : null;

  const idempotentReplayed =
    response.headers.get('Idempotent-Replayed')?.toLowerCase() === 'true';

  let parsedBody: unknown = null;
  const text = await response.text();
  if (text.length > 0) {
    try {
      parsedBody = JSON.parse(text) as unknown;
    } catch {
      parsedBody = null;
    }
  }

  if (!response.ok) {
    const envelope = (parsedBody && typeof parsedBody === 'object'
      ? parsedBody
      : {}) as Partial<ApiErrorEnvelope>;

    const code = envelope.error?.code ?? defaultCodeForStatus(response.status);
    const message = envelope.message ?? getCurrentDictionary().errors.unknown_error;
    const fieldErrors = envelope.errors ?? envelope.error?.details ?? {};
    const meta = envelope.meta;

    if (response.status === 401 && code === 'unauthenticated' && auth && sentAuthToken) {
      unauthorizedHandler?.();
    }

    throw new ApiClientError({
      status: response.status,
      code,
      message,
      fieldErrors,
      meta,
      retryAfterSeconds,
    });
  }

  const envelope = (parsedBody && typeof parsedBody === 'object'
    ? parsedBody
    : { success: true, message: null, data: null }) as ApiSuccessEnvelope<T, M>;

  return {
    data: envelope.data,
    message: envelope.message ?? null,
    meta: envelope.meta,
    status: response.status,
    idempotentReplayed,
  };
}

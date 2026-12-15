import { getCurrentDictionary } from '@/i18n/I18nContext';
import { env } from '@/lib/env';
import { getAuthToken } from '@/lib/session';
import { apiRequest } from './client';
import { ApiClientError } from './errors';
import type {
  ApiErrorEnvelope,
  ApiResponseResult,
  AuditLogEntry,
  AuditTargetType,
  PagePaginationMeta,
} from './types';

export interface ListAuditLogsParams {
  event?: string;
  actor_doctor_id?: string;
  target_type?: AuditTargetType | '';
  target_id?: string;
  from?: string;
  to?: string;
  per_page?: number;
  page?: number;
}

export function listAuditLogs(
  params: ListAuditLogsParams = {},
  signal?: AbortSignal,
): Promise<ApiResponseResult<AuditLogEntry[], PagePaginationMeta>> {
  return apiRequest<AuditLogEntry[], PagePaginationMeta>('/admin/audit-logs', {
    method: 'GET',
    query: {
      event: params.event?.trim() || undefined,
      actor_doctor_id: params.actor_doctor_id?.trim() || undefined,
      target_type: params.target_type || undefined,
      target_id: params.target_id?.trim() || undefined,
      from: params.from || undefined,
      to: params.to || undefined,
      per_page: params.per_page,
      page: params.page,
    },
    signal,
  });
}

export async function exportAuditLogsCsv(
  params: Omit<ListAuditLogsParams, 'per_page' | 'page'> = {},
): Promise<{ blob: Blob; filename: string }> {
  const query = new URLSearchParams();
  if (params.event?.trim()) query.set('event', params.event.trim());
  if (params.actor_doctor_id?.trim()) {
    query.set('actor_doctor_id', params.actor_doctor_id.trim());
  }
  if (params.target_type) query.set('target_type', params.target_type);
  if (params.target_id?.trim()) query.set('target_id', params.target_id.trim());
  if (params.from) query.set('from', params.from);
  if (params.to) query.set('to', params.to);

  const qs = query.toString();
  const url = `${env.apiBaseUrl}/admin/audit-logs/export${qs ? `?${qs}` : ''}`;

  const headers = new Headers({
    Accept: 'text/csv, application/json',
  });
  const token = getAuthToken();
  if (token) {
    headers.set('Authorization', `Bearer ${token}`);
  }

  let response: Response;
  try {
    response = await fetch(url, {
      method: 'GET',
      headers,
    });
  } catch {
    throw new ApiClientError({
      status: 0,
      code: 'network_error',
      message: getCurrentDictionary().errors.network_error,
      isNetworkError: true,
    });
  }

  if (!response.ok) {
    let envelope: Partial<ApiErrorEnvelope> = {};
    try {
      envelope = (await response.json()) as Partial<ApiErrorEnvelope>;
    } catch {
      envelope = {};
    }

    throw new ApiClientError({
      status: response.status,
      code: envelope.error?.code ?? 'http_error',
      message: envelope.message ?? getCurrentDictionary().errors.unknown_error,
      fieldErrors: envelope.errors ?? envelope.error?.details ?? {},
    });
  }

  const disposition = response.headers.get('Content-Disposition') ?? '';
  const match = /filename="?([^"]+)"?/i.exec(disposition);
  const filename = match?.[1] ?? 'audit-logs.csv';
  const blob = await response.blob();

  return { blob, filename };
}

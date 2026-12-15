import { apiRequest } from './client';
import type {
  ApiResponseResult,
  ClinicalUpdate,
  CursorPaginationMeta,
  RecentClinicalUpdate,
} from './types';

export interface ListClinicalUpdatesParams {
  per_page?: number;
  cursor?: string | null;
  since?: string;
  doctor_id?: string;
}

export interface ClinicalUpdateDetailResponseData {
  update: ClinicalUpdate;
}

export interface CreateClinicalUpdatePayload {
  content: string;
  corrects_update_id?: string;
}

export function listPatientUpdates(
  patientId: string,
  params: ListClinicalUpdatesParams = {},
  signal?: AbortSignal,
): Promise<ApiResponseResult<ClinicalUpdate[], CursorPaginationMeta>> {
  return apiRequest<ClinicalUpdate[], CursorPaginationMeta>(
    `/patients/${encodeURIComponent(patientId)}/updates`,
    {
      method: 'GET',
      query: {
        per_page: params.per_page,
        cursor: params.cursor ?? undefined,
        since: params.since || undefined,
        doctor_id: params.doctor_id?.trim() || undefined,
      },
      signal,
    },
  );
}

export function listRecentUpdates(
  params: ListClinicalUpdatesParams = {},
  signal?: AbortSignal,
): Promise<ApiResponseResult<RecentClinicalUpdate[], CursorPaginationMeta>> {
  return apiRequest<RecentClinicalUpdate[], CursorPaginationMeta>(
    '/updates/recent',
    {
      method: 'GET',
      query: {
        per_page: params.per_page,
        cursor: params.cursor ?? undefined,
        since: params.since || undefined,
        doctor_id: params.doctor_id?.trim() || undefined,
      },
      signal,
    },
  );
}

export function getClinicalUpdate(
  updateId: string,
  signal?: AbortSignal,
): Promise<ApiResponseResult<ClinicalUpdateDetailResponseData>> {
  return apiRequest<ClinicalUpdateDetailResponseData>(
    `/updates/${encodeURIComponent(updateId)}`,
    {
      method: 'GET',
      signal,
    },
  );
}

export function createClinicalUpdate(
  patientId: string,
  payload: CreateClinicalUpdatePayload,
  idempotencyKey: string,
): Promise<ApiResponseResult<ClinicalUpdateDetailResponseData>> {
  const body: CreateClinicalUpdatePayload = {
    content: payload.content,
    ...(payload.corrects_update_id
      ? { corrects_update_id: payload.corrects_update_id }
      : {}),
  };

  return apiRequest<ClinicalUpdateDetailResponseData>(
    `/patients/${encodeURIComponent(patientId)}/updates`,
    {
      method: 'POST',
      body,
      headers: {
        'Idempotency-Key': idempotencyKey,
      },
    },
  );
}

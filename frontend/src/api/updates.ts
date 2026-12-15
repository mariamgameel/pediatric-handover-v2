import { apiRequest } from './client';
import type {
  ApiResponseResult,
  ClinicalObservationInput,
  ClinicalUpdate,
  CursorPaginationMeta,
  RecentClinicalUpdate,
} from './types';

export interface ListClinicalUpdatesParams {
  per_page?: number;
  cursor?: string | null;
  since?: string;
  doctor_id?: string;
  urgent_only?: boolean;
}

export interface ClinicalUpdateDetailResponseData {
  update: ClinicalUpdate;
}

export interface CreateClinicalUpdatePayload {
  content: string | null;
  corrects_update_id?: string;
  is_urgent?: boolean;
  urgency_reason?: string | null;
  observations?: ClinicalObservationInput[];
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
        urgent_only: params.urgent_only ? true : undefined,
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
        urgent_only: params.urgent_only ? true : undefined,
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
  const body: Record<string, unknown> = {
    content: payload.content,
  };

  if (payload.corrects_update_id) {
    body.corrects_update_id = payload.corrects_update_id;
  }

  if (payload.is_urgent) {
    body.is_urgent = true;
    body.urgency_reason = payload.urgency_reason ?? '';
  }

  if (payload.observations && payload.observations.length > 0) {
    body.observations = payload.observations;
  }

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

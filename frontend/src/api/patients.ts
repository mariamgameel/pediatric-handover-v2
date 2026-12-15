import { apiRequest } from './client';
import type {
  ApiResponseResult,
  Gender,
  PagePaginationMeta,
  Patient,
} from './types';

export interface ListPatientsParams {
  search?: string;
  gender?: Gender | '';
  direction?: 'asc' | 'desc';
  per_page?: number;
  page?: number;
}

export interface PatientDetailResponseData {
  patient: Patient;
}

export function listPatients(
  params: ListPatientsParams = {},
  signal?: AbortSignal,
): Promise<ApiResponseResult<Patient[], PagePaginationMeta>> {
  return apiRequest<Patient[], PagePaginationMeta>('/patients', {
    method: 'GET',
    query: {
      search: params.search?.trim() || undefined,
      gender: params.gender || undefined,
      direction: params.direction,
      per_page: params.per_page,
      page: params.page,
    },
    signal,
  });
}

export function getPatient(
  patientId: string,
  signal?: AbortSignal,
): Promise<ApiResponseResult<PatientDetailResponseData>> {
  return apiRequest<PatientDetailResponseData>(
    `/patients/${encodeURIComponent(patientId)}`,
    {
      method: 'GET',
      signal,
    },
  );
}

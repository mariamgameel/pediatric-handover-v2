import { apiRequest } from './client';
import type {
  ApiResponseResult,
  Gender,
  PagePaginationMeta,
  Patient,
  PatientAdmissionStatus,
  PatientStatusEvent,
  PatientStatusHistoryMeta,
} from './types';

export interface ListPatientsParams {
  search?: string;
  gender?: Gender | '';
  status?: PatientAdmissionStatus | '';
  direction?: 'asc' | 'desc';
  per_page?: number;
  page?: number;
}

export interface PatientDetailResponseData {
  patient: Patient;
}

export interface CreatePatientPayload {
  patient_id: string;
  full_name: string;
  date_of_birth: string;
  gender: Gender;
  status?: PatientAdmissionStatus;
  admitted_at?: string | null;
  transfer_destination?: string | null;
  status_note?: string | null;
}

export interface ChangePatientStatusPayload {
  status: PatientAdmissionStatus;
  effective_at?: string | null;
  transfer_destination?: string | null;
  status_note?: string | null;
}

export interface ChangePatientStatusResponseData {
  patient: Patient;
  event: PatientStatusEvent;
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
      status: params.status || undefined,
      direction: params.direction,
      per_page: params.per_page,
      page: params.page,
    },
    signal,
  });
}

export function createPatient(
  payload: CreatePatientPayload,
): Promise<ApiResponseResult<PatientDetailResponseData>> {
  return apiRequest<PatientDetailResponseData>('/patients', {
    method: 'POST',
    body: {
      patient_id: payload.patient_id,
      full_name: payload.full_name,
      date_of_birth: payload.date_of_birth,
      gender: payload.gender,
      ...(payload.status ? { status: payload.status } : {}),
      ...(payload.admitted_at ? { admitted_at: payload.admitted_at } : {}),
      ...(payload.transfer_destination
        ? { transfer_destination: payload.transfer_destination }
        : {}),
      ...(payload.status_note ? { status_note: payload.status_note } : {}),
    },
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

export function changePatientStatus(
  patientId: string,
  payload: ChangePatientStatusPayload,
): Promise<ApiResponseResult<ChangePatientStatusResponseData>> {
  return apiRequest<ChangePatientStatusResponseData>(
    `/patients/${encodeURIComponent(patientId)}/status`,
    {
      method: 'POST',
      body: {
        status: payload.status,
        ...(payload.effective_at ? { effective_at: payload.effective_at } : {}),
        ...(payload.transfer_destination !== undefined
          ? { transfer_destination: payload.transfer_destination }
          : {}),
        ...(payload.status_note !== undefined
          ? { status_note: payload.status_note }
          : {}),
      },
    },
  );
}

export function getPatientStatusHistory(
  patientId: string,
  signal?: AbortSignal,
): Promise<ApiResponseResult<PatientStatusEvent[], PatientStatusHistoryMeta>> {
  return apiRequest<PatientStatusEvent[], PatientStatusHistoryMeta>(
    `/patients/${encodeURIComponent(patientId)}/status-history`,
    {
      method: 'GET',
      signal,
    },
  );
}

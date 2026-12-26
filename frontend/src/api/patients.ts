import { apiRequest } from './client';
import type {
  AllergyStatus,
  ApiResponseResult,
  Gender,
  PagePaginationMeta,
  Patient,
  PatientAdmissionStatus,
  PatientClinicalProfileEvent,
  PatientClinicalProfileHistoryMeta,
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
  file_number?: string | null;
  bed_number?: string | null;
  main_diagnosis?: string | null;
  associated_diagnoses?: string[];
  allergy_status?: AllergyStatus;
  allergies?: string[];
  responsible_doctor_id?: string | null;
}

export interface UpdatePatientClinicalProfilePayload {
  last_event_id: string | null;
  file_number?: string | null;
  bed_number?: string | null;
  main_diagnosis?: string | null;
  associated_diagnoses?: string[];
  allergy_status?: AllergyStatus;
  allergies?: string[];
  responsible_doctor_id?: string | null;
}

export interface UpdatePatientClinicalProfileResponseData {
  patient: Patient;
  event: PatientClinicalProfileEvent | null;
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
      ...(payload.file_number ? { file_number: payload.file_number } : {}),
      ...(payload.bed_number ? { bed_number: payload.bed_number } : {}),
      ...(payload.main_diagnosis
        ? { main_diagnosis: payload.main_diagnosis }
        : {}),
      ...(payload.associated_diagnoses && payload.associated_diagnoses.length > 0
        ? { associated_diagnoses: payload.associated_diagnoses }
        : {}),
      ...(payload.allergy_status && payload.allergy_status !== 'unknown'
        ? { allergy_status: payload.allergy_status }
        : {}),
      ...(payload.allergies && payload.allergies.length > 0
        ? { allergies: payload.allergies }
        : {}),
      ...(payload.responsible_doctor_id
        ? { responsible_doctor_id: payload.responsible_doctor_id }
        : {}),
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

export function updatePatientClinicalProfile(
  patientId: string,
  payload: UpdatePatientClinicalProfilePayload,
): Promise<ApiResponseResult<UpdatePatientClinicalProfileResponseData>> {
  const body: Record<string, unknown> = {
    last_event_id: payload.last_event_id,
  };

  if (payload.file_number !== undefined) body.file_number = payload.file_number;
  if (payload.bed_number !== undefined) body.bed_number = payload.bed_number;
  if (payload.main_diagnosis !== undefined) {
    body.main_diagnosis = payload.main_diagnosis;
  }
  if (payload.associated_diagnoses !== undefined) {
    body.associated_diagnoses = payload.associated_diagnoses;
  }
  if (payload.allergy_status !== undefined) {
    body.allergy_status = payload.allergy_status;
  }
  if (payload.allergies !== undefined) body.allergies = payload.allergies;
  if (payload.responsible_doctor_id !== undefined) {
    body.responsible_doctor_id = payload.responsible_doctor_id;
  }

  return apiRequest<UpdatePatientClinicalProfileResponseData>(
    `/patients/${encodeURIComponent(patientId)}/clinical-profile`,
    {
      method: 'PATCH',
      body,
    },
  );
}

export function getPatientClinicalProfileHistory(
  patientId: string,
  signal?: AbortSignal,
): Promise<
  ApiResponseResult<PatientClinicalProfileEvent[], PatientClinicalProfileHistoryMeta>
> {
  return apiRequest<
    PatientClinicalProfileEvent[],
    PatientClinicalProfileHistoryMeta
  >(`/patients/${encodeURIComponent(patientId)}/clinical-profile-history`, {
    method: 'GET',
    signal,
  });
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

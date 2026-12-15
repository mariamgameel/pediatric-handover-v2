import { apiRequest } from './client';
import type {
  ApiResponseResult,
  Gender,
  Patient,
  PatientAdmissionStatus,
} from './types';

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

export interface UpdatePatientPayload {
  full_name: string;
  date_of_birth: string;
  gender: Gender;
}

export interface AdminPatientResponseData {
  patient: Patient;
}

export function createPatient(
  payload: CreatePatientPayload,
): Promise<ApiResponseResult<AdminPatientResponseData>> {
  return apiRequest<AdminPatientResponseData>('/admin/patients', {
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

export function updatePatient(
  patientId: string,
  payload: UpdatePatientPayload,
): Promise<ApiResponseResult<AdminPatientResponseData>> {
  // patient_id is immutable and must NEVER be sent in the request body.
  return apiRequest<AdminPatientResponseData>(
    `/admin/patients/${encodeURIComponent(patientId)}`,
    {
      method: 'PUT',
      body: {
        full_name: payload.full_name,
        date_of_birth: payload.date_of_birth,
        gender: payload.gender,
      },
    },
  );
}

export function deletePatient(
  patientId: string,
): Promise<ApiResponseResult<null>> {
  return apiRequest<null>(
    `/admin/patients/${encodeURIComponent(patientId)}`,
    {
      method: 'DELETE',
    },
  );
}

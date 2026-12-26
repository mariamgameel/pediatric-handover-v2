import { apiRequest } from './client';
import type {
  AllergyStatus,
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
  file_number?: string | null;
  bed_number?: string | null;
  main_diagnosis?: string | null;
  associated_diagnoses?: string[];
  allergy_status?: AllergyStatus;
  allergies?: string[];
  responsible_doctor_id?: string | null;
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

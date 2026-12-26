export type ApiErrorCode =
  | 'validation_failed'
  | 'unauthenticated'
  | 'forbidden'
  | 'not_found'
  | 'conflict'
  | 'too_many_requests'
  | 'account_pending_approval'
  | 'invalid_credentials'
  | 'invalid_token'
  | 'unverified_email'
  | 'account_exists_link_required'
  | 'doctor_id_required'
  | 'email_change_not_allowed'
  | 'password_change_not_allowed'
  | 'idempotency_key_conflict'
  | 'patient_has_clinical_updates'
  | 'clinical_profile_conflict'
  | 'cannot_deactivate_self'
  | 'doctor_already_deactivated'
  | 'doctor_not_deactivated'
  | 'doctor_already_approved'
  | 'doctor_is_deactivated'
  | 'client_upgrade_required'
  | 'service_unavailable'
  | 'server_error'
  | 'method_not_allowed'
  | 'http_error'
  | 'network_error'
  | 'unknown_error';

export interface ApiSuccessEnvelope<T, M = undefined> {
  success: true;
  message: string | null;
  data: T;
  meta?: M;
}

export interface ApiErrorEnvelope {
  success: false;
  message: string;
  error?: {
    code?: string;
    details?: Record<string, string[]>;
  };
  errors?: Record<string, string[]>;
  meta?: Record<string, unknown>;
}

export interface ApiResponseResult<T, M = undefined> {
  data: T;
  message: string | null;
  meta: M | undefined;
  status: number;
  idempotentReplayed: boolean;
}

export interface Doctor {
  doctor_id: string;
  full_name: string;
  email: string;
  phone_number: string | null;
  is_admin: boolean;
  is_approved: boolean;
  is_google_linked: boolean;
  has_password: boolean;
  approved_at: string | null;
  last_login_at: string | null;
  created_at: string;
  updated_at: string;
}

export type AdminDoctorStatus = 'active' | 'pending' | 'deactivated';

export interface AdminDoctor {
  doctor_id: string;
  full_name: string;
  email: string;
  phone_number: string | null;
  is_admin: boolean;
  status: AdminDoctorStatus;
  has_password: boolean;
  has_google: boolean;
  approved_at: string | null;
  last_login_at: string | null;
  created_at: string;
  updated_at: string;
  deleted_at: string | null;
  clinical_updates_count: number;
}

export type Gender = 'male' | 'female';

export type PatientAdmissionStatus = 'admitted' | 'transferred' | 'discharged';

export type AllergyStatus = 'unknown' | 'none_known' | 'has_allergies';

export interface PatientResponsibleDoctor {
  doctor_id: string;
  full_name: string;
  is_active: boolean;
}

export interface PatientLatestWeight {
  observation_id: string;
  update_id: string;
  value: number;
  unit: string;
  observed_at: string;
  source_corrected: boolean;
}

export interface Patient {
  patient_id: string;
  full_name: string;
  date_of_birth: string;
  gender: Gender;
  status?: PatientAdmissionStatus;
  admitted_at?: string | null;
  status_changed_at?: string | null;
  transfer_destination?: string | null;
  status_note?: string | null;
  file_number?: string | null;
  bed_number?: string | null;
  main_diagnosis?: string | null;
  associated_diagnoses?: string[];
  allergy_status?: AllergyStatus;
  allergies?: string[];
  responsible_doctor_id?: string | null;
  responsible_doctor?: PatientResponsibleDoctor | null;
  latest_weight?: PatientLatestWeight | null;
  clinical_profile_last_event_id?: string | null;
  created_at: string;
  updated_at: string;
}

export interface PatientClinicalProfileEvent {
  event_id: string;
  patient_id: string;
  changed_fields: string[];
  old_values: Record<string, unknown>;
  new_values: Record<string, unknown>;
  changed_by: {
    doctor_id: string;
    full_name: string;
    is_deactivated: boolean;
  };
  created_at: string;
}

export interface PatientClinicalProfileHistoryMeta {
  total_events: number;
}

export interface PatientStatusEvent {
  event_id: string;
  patient_id: string;
  from_status: PatientAdmissionStatus | null;
  to_status: PatientAdmissionStatus;
  effective_at: string;
  destination: string | null;
  note: string | null;
  changed_by: {
    doctor_id: string;
    full_name: string;
    is_deactivated: boolean;
  };
  created_at: string;
}

export type ObservationType =
  | 'temperature'
  | 'heart_rate'
  | 'respiratory_rate'
  | 'oxygen_saturation'
  | 'blood_pressure_systolic'
  | 'blood_pressure_diastolic'
  | 'weight';

export interface ClinicalObservation {
  observation_id: string;
  type: ObservationType;
  value: number;
  unit: string;
  observed_at: string;
  created_at: string;
}

export interface ClinicalObservationInput {
  type: ObservationType;
  value: number;
  unit: string;
  observed_at?: string;
}

interface ClinicalUpdateAuthor {
  doctor_id: string;
  full_name: string;
  is_deactivated: boolean;
}

interface ClinicalUpdateCorrection {
  update_id: string;
  content?: string | null;
  is_urgent?: boolean;
  urgency_reason?: string | null;
  observations?: ClinicalObservation[];
  created_at: string;
  author: {
    doctor_id: string;
    full_name: string;
  };
}

export interface PatientStatusHistoryMeta {
  total_events: number;
  history_scope: string;
  coverage_note: string;
}

export interface ClinicalUpdate {
  update_id: string;
  patient_id: string;
  content: string | null;
  is_urgent?: boolean;
  urgency_reason?: string | null;
  observations?: ClinicalObservation[];
  author: ClinicalUpdateAuthor;
  corrects_update_id: string | null;
  created_at: string;
  corrections_count?: number;
  corrections?: ClinicalUpdateCorrection[];
}

export interface RecentClinicalUpdate extends ClinicalUpdate {
  patient: {
    patient_id: string;
    full_name: string;
  };
}

export interface DoctorDirectoryEntry {
  doctor_id: string;
  full_name: string;
  is_deactivated: boolean;
}

export type AuditTargetType =
  | 'doctor'
  | 'patient'
  | 'clinical_update'
  | 'audit_log'
  | 'doctor_shift';

export type ShiftType = 'morning' | 'evening' | 'night' | 'custom';

export interface ShiftPreset {
  start: string;
  end: string;
}

export interface DoctorShiftDoctor {
  doctor_id: string;
  full_name: string;
  is_deactivated: boolean;
  deleted_at: string | null;
}

export interface DoctorShift {
  id: string;
  doctor_id: string;
  doctor: DoctorShiftDoctor | null;
  starts_at: string;
  ends_at: string;
  duration_minutes: number;
  type: ShiftType;
  notes: string | null;
  series_id: string | null;
  created_by: string;
  created_at: string;
  updated_at: string;
}

export interface ShiftCoverageGap {
  starts_at: string;
  ends_at: string;
  duration_minutes: number;
}

export interface ShiftsListResponseData {
  shifts: DoctorShift[];
  coverage_gaps: ShiftCoverageGap[];
  range: {
    from: string;
    to: string;
    timezone: string;
  };
  presets: Record<'morning' | 'evening' | 'night', ShiftPreset>;
}

export interface OnNowShiftsResponseData {
  as_of: string;
  timezone: string;
  on_now: DoctorShift[];
  count: number;
}

export interface ShiftBulkConflict {
  id: string;
  doctor_id: string;
  doctor_name?: string;
  date?: string;
  candidate_starts_at?: string;
  candidate_ends_at?: string;
  starts_at: string;
  ends_at: string;
  type: string;
}

export interface RepeatShiftCandidate {
  date: string;
  starts_at: string;
  ends_at: string;
  duration_minutes: number;
  type: ShiftType;
  dst_note: string | null;
}

export interface RepeatShiftResponseData {
  dry_run: boolean;
  series_id?: string | null;
  occurrences_count: number;
  candidates?: RepeatShiftCandidate[];
  conflicts?: ShiftBulkConflict[];
  shifts?: DoctorShift[];
}

export interface CopyWeekCandidate {
  source_shift_id: string;
  doctor_id: string;
  doctor_name: string;
  date: string;
  starts_at: string;
  ends_at: string;
  duration_minutes: number;
  type: ShiftType;
  dst_note: string | null;
}

export interface CopyWeekResponseData {
  dry_run: boolean;
  source_week_start: string;
  target_week_start: string;
  copied_count: number;
  skipped_inactive_count: number;
  candidates?: CopyWeekCandidate[];
  conflicts?: ShiftBulkConflict[];
  shifts?: DoctorShift[];
}

export interface MonthlyShiftTypeBreakdown {
  shifts: number;
  minutes: number;
  hours: number;
}

export interface MonthlyShiftReportDoctorRow {
  doctor_id: string;
  full_name: string;
  is_deactivated: boolean;
  deleted_at: string | null;
  shifts_count: number;
  scheduled_minutes: number;
  scheduled_hours: number;
  by_type: Record<ShiftType, MonthlyShiftTypeBreakdown>;
}

export interface MonthlyShiftReportData {
  month: string;
  timezone: string;
  hours_basis: string;
  note: string;
  range: {
    from: string;
    to: string;
  };
  totals: {
    doctors_count: number;
    shifts_count: number;
    scheduled_minutes: number;
    scheduled_hours: number;
  };
  doctors: MonthlyShiftReportDoctorRow[];
}

export interface AuditLogEntry {
  audit_id: string;
  event: string;
  actor_doctor_id: string | null;
  actor_name: string | null;
  target_type: AuditTargetType | null;
  target_id: string | null;
  metadata: Record<string, unknown> | null;
  ip_address: string | null;
  request_id: string | null;
  created_at: string;
}

export interface PagePaginationMeta {
  current_page: number;
  per_page: number;
  total: number;
  last_page: number;
}

export interface CursorPaginationMeta {
  per_page: number;
  next_cursor: string | null;
  prev_cursor: string | null;
  has_more: boolean;
}

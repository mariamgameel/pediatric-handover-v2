import { apiRequest } from './client';
import type {
  ApiResponseResult,
  DoctorShift,
  ShiftsListResponseData,
  ShiftType,
} from './types';

export interface ListShiftsParams {
  from: string;
  to: string;
  doctor_id?: string;
}

export interface StoreShiftPayload {
  doctor_id: string;
  type: ShiftType;
  date?: string;
  starts_at?: string;
  ends_at?: string;
  local_starts_at?: string;
  local_ends_at?: string;
  notes?: string | null;
}

export interface UpdateShiftPayload {
  doctor_id?: string;
  type?: ShiftType;
  date?: string;
  starts_at?: string;
  ends_at?: string;
  local_starts_at?: string;
  local_ends_at?: string;
  notes?: string | null;
}

export function listShifts(
  params: ListShiftsParams,
  signal?: AbortSignal,
): Promise<ApiResponseResult<ShiftsListResponseData>> {
  return apiRequest<ShiftsListResponseData>('/admin/shifts', {
    method: 'GET',
    query: {
      from: params.from,
      to: params.to,
      doctor_id: params.doctor_id?.trim() || undefined,
    },
    signal,
  });
}

export function createShift(
  payload: StoreShiftPayload,
): Promise<ApiResponseResult<{ shift: DoctorShift }>> {
  return apiRequest<{ shift: DoctorShift }>('/admin/shifts', {
    method: 'POST',
    body: payload,
  });
}

export function updateShift(
  shiftId: string,
  payload: UpdateShiftPayload,
): Promise<ApiResponseResult<{ shift: DoctorShift }>> {
  return apiRequest<{ shift: DoctorShift }>(
    `/admin/shifts/${encodeURIComponent(shiftId)}`,
    {
      method: 'PATCH',
      body: payload,
    },
  );
}

export function deleteShift(
  shiftId: string,
): Promise<ApiResponseResult<null>> {
  return apiRequest<null>(`/admin/shifts/${encodeURIComponent(shiftId)}`, {
    method: 'DELETE',
  });
}

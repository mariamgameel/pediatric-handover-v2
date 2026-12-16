import { getCurrentDictionary } from '@/i18n/I18nContext';
import { env } from '@/lib/env';
import { getAuthToken } from '@/lib/session';
import { apiRequest } from './client';
import { ApiClientError } from './errors';
import type {
  ApiErrorEnvelope,
  ApiResponseResult,
  CopyWeekResponseData,
  DoctorShift,
  MonthlyShiftReportData,
  OnNowShiftsResponseData,
  RepeatShiftResponseData,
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

export interface RepeatShiftPayload {
  doctor_id: string;
  type: ShiftType;
  start_date: string;
  until_date: string;
  start_time?: string;
  end_time?: string;
  notes?: string | null;
  dry_run?: boolean;
}

export interface CopyWeekPayload {
  source_week_start: string;
  target_week_start: string;
  doctor_id?: string;
  dry_run?: boolean;
}

export interface SwapShiftsPayload {
  shift_a_id: string;
  shift_b_id: string;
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

export function getOnNowShifts(
  signal?: AbortSignal,
): Promise<ApiResponseResult<OnNowShiftsResponseData>> {
  return apiRequest<OnNowShiftsResponseData>('/admin/shifts/on-now', {
    method: 'GET',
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

export function repeatShifts(
  payload: RepeatShiftPayload,
): Promise<ApiResponseResult<RepeatShiftResponseData>> {
  return apiRequest<RepeatShiftResponseData>('/admin/shifts/repeat', {
    method: 'POST',
    body: payload,
  });
}

export function copyWeekShifts(
  payload: CopyWeekPayload,
): Promise<ApiResponseResult<CopyWeekResponseData>> {
  return apiRequest<CopyWeekResponseData>('/admin/shifts/copy-week', {
    method: 'POST',
    body: payload,
  });
}

export function swapShifts(
  payload: SwapShiftsPayload,
): Promise<ApiResponseResult<{ shifts: DoctorShift[] }>> {
  return apiRequest<{ shifts: DoctorShift[] }>('/admin/shifts/swap', {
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
  scope: 'single' | 'following' = 'single',
): Promise<
  ApiResponseResult<{
    deleted_count: number;
    kept_started_count: number;
    scope: 'single' | 'following';
  }>
> {
  return apiRequest<{
    deleted_count: number;
    kept_started_count: number;
    scope: 'single' | 'following';
  }>(`/admin/shifts/${encodeURIComponent(shiftId)}`, {
    method: 'DELETE',
    query: scope === 'following' ? { scope: 'following' } : undefined,
  });
}

export function getMonthlyShiftReport(
  month: string,
  signal?: AbortSignal,
): Promise<ApiResponseResult<MonthlyShiftReportData>> {
  return apiRequest<MonthlyShiftReportData>('/admin/shifts/reports/monthly', {
    method: 'GET',
    query: { month },
    signal,
  });
}

export async function exportMonthlyShiftReportCsv(
  month: string,
): Promise<{ blob: Blob; filename: string }> {
  const qs = new URLSearchParams({ month }).toString();
  const url = `${env.apiBaseUrl}/admin/shifts/reports/monthly/export?${qs}`;

  const headers = new Headers({
    Accept: 'text/csv, application/json',
  });
  const token = getAuthToken();
  if (token) {
    headers.set('Authorization', `Bearer ${token}`);
  }

  let response: Response;
  try {
    response = await fetch(url, { method: 'GET', headers });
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
  const filename = match?.[1] ?? `scheduled-hours-${month}.csv`;
  const blob = await response.blob();

  return { blob, filename };
}

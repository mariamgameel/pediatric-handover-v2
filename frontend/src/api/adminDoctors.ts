import { apiRequest } from './client';
import type {
  AdminDoctor,
  AdminDoctorStatus,
  ApiResponseResult,
  PagePaginationMeta,
} from './types';

export type AdminDoctorStatusFilter = AdminDoctorStatus | 'all';

export interface ListAdminDoctorsParams {
  search?: string;
  status?: AdminDoctorStatusFilter;
  direction?: 'asc' | 'desc';
  per_page?: number;
  page?: number;
}

export interface AdminDoctorDetailResponseData {
  doctor: AdminDoctor;
}

export function listAdminDoctors(
  params: ListAdminDoctorsParams = {},
): Promise<ApiResponseResult<AdminDoctor[], PagePaginationMeta>> {
  return apiRequest<AdminDoctor[], PagePaginationMeta>('/admin/doctors', {
    method: 'GET',
    query: {
      search: params.search?.trim() || undefined,
      status: params.status,
      direction: params.direction,
      per_page: params.per_page,
      page: params.page,
    },
  });
}

export async function getPendingDoctorsCount(): Promise<number> {
  const response = await listAdminDoctors({
    status: 'pending',
    per_page: 1,
  });
  return response.meta?.total ?? response.data.length;
}

export function getAdminDoctor(
  doctorId: string,
): Promise<ApiResponseResult<AdminDoctorDetailResponseData>> {
  return apiRequest<AdminDoctorDetailResponseData>(
    `/admin/doctors/${encodeURIComponent(doctorId)}`,
    {
      method: 'GET',
    },
  );
}

export function approveDoctor(
  doctorId: string,
): Promise<ApiResponseResult<AdminDoctorDetailResponseData>> {
  return apiRequest<AdminDoctorDetailResponseData>(
    `/admin/doctors/${encodeURIComponent(doctorId)}/approve`,
    {
      method: 'POST',
    },
  );
}

export function deactivateDoctor(
  doctorId: string,
): Promise<ApiResponseResult<null>> {
  return apiRequest<null>(
    `/admin/doctors/${encodeURIComponent(doctorId)}`,
    {
      method: 'DELETE',
    },
  );
}

export function restoreDoctor(
  doctorId: string,
): Promise<ApiResponseResult<AdminDoctorDetailResponseData>> {
  return apiRequest<AdminDoctorDetailResponseData>(
    `/admin/doctors/${encodeURIComponent(doctorId)}/restore`,
    {
      method: 'POST',
    },
  );
}

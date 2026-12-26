import { apiRequest } from './client';
import type {
  ApiResponseResult,
  DoctorDirectoryEntry,
  PagePaginationMeta,
} from './types';

export interface ListDoctorDirectoryParams {
  search?: string;
  active_only?: boolean;
  per_page?: number;
  page?: number;
}

export function listDoctorDirectory(
  params: ListDoctorDirectoryParams = {},
  signal?: AbortSignal,
): Promise<ApiResponseResult<DoctorDirectoryEntry[], PagePaginationMeta>> {
  return apiRequest<DoctorDirectoryEntry[], PagePaginationMeta>(
    '/doctors/directory',
    {
      method: 'GET',
      query: {
        search: params.search?.trim() || undefined,
        active_only: params.active_only ? 'true' : undefined,
        per_page: params.per_page,
        page: params.page,
      },
      signal,
    },
  );
}

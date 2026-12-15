import { apiRequest } from './client';
import type { ApiResponseResult, Doctor } from './types';

export interface UpdateProfilePayload {
  full_name?: string;
  email?: string;
  phone_number?: string | null;
  current_password?: string;
}

export interface ProfileDoctorResponseData {
  doctor: Doctor;
}

export interface ChangePasswordPayload {
  current_password: string;
  password: string;
  password_confirmation: string;
}

export interface LinkGooglePayload {
  id_token: string;
  current_password: string;
}

export function updateProfile(
  payload: UpdateProfilePayload,
): Promise<ApiResponseResult<ProfileDoctorResponseData>> {
  return apiRequest<ProfileDoctorResponseData>('/profile', {
    method: 'PATCH',
    body: payload,
  });
}

export function changePassword(
  payload: ChangePasswordPayload,
): Promise<ApiResponseResult<null>> {
  return apiRequest<null>('/profile/password', {
    method: 'PUT',
    body: payload,
  });
}

export function linkGoogle(
  payload: LinkGooglePayload,
): Promise<ApiResponseResult<ProfileDoctorResponseData>> {
  return apiRequest<ProfileDoctorResponseData>('/profile/link-google', {
    method: 'POST',
    body: payload,
  });
}

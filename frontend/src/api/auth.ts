import { apiRequest } from './client';
import type { ApiResponseResult, Doctor } from './types';

export interface LoginPayload {
  email: string;
  password: string;
  device_name?: string;
}

export interface LoginResponseData {
  token: string;
  token_type: 'Bearer';
  doctor: Doctor;
}

export interface RegisterPayload {
  doctor_id: string;
  full_name: string;
  email: string;
  password: string;
  password_confirmation: string;
  phone_number?: string | null;
  device_name?: string;
}

export interface RegisterResponseData {
  doctor: Doctor;
}

export interface GoogleAuthPayload {
  id_token: string;
  doctor_id?: string;
  device_name?: string;
}

export type GoogleAuthResponseData = LoginResponseData | RegisterResponseData;

export interface ForgotPasswordPayload {
  email: string;
}

export interface ResetPasswordPayload {
  email: string;
  code: string;
  password: string;
  password_confirmation: string;
}

export interface MeResponseData {
  doctor: Doctor;
}

export function isLoginResponseData(
  data: GoogleAuthResponseData,
): data is LoginResponseData {
  return 'token' in data && typeof data.token === 'string';
}

export function login(
  payload: LoginPayload,
): Promise<ApiResponseResult<LoginResponseData>> {
  return apiRequest<LoginResponseData>('/auth/login', {
    method: 'POST',
    body: payload,
    auth: false,
  });
}

export function register(
  payload: RegisterPayload,
): Promise<ApiResponseResult<RegisterResponseData>> {
  return apiRequest<RegisterResponseData>('/auth/register', {
    method: 'POST',
    body: payload,
    auth: false,
  });
}

export function googleAuth(
  payload: GoogleAuthPayload,
): Promise<ApiResponseResult<GoogleAuthResponseData>> {
  return apiRequest<GoogleAuthResponseData>('/auth/google', {
    method: 'POST',
    body: payload,
    auth: false,
  });
}

export function forgotPassword(
  payload: ForgotPasswordPayload,
): Promise<ApiResponseResult<null>> {
  return apiRequest<null>('/auth/forgot-password', {
    method: 'POST',
    body: payload,
    auth: false,
  });
}

export function resetPassword(
  payload: ResetPasswordPayload,
): Promise<ApiResponseResult<null>> {
  return apiRequest<null>('/auth/reset-password', {
    method: 'POST',
    body: payload,
    auth: false,
  });
}

export function getMe(signal?: AbortSignal): Promise<ApiResponseResult<MeResponseData>> {
  return apiRequest<MeResponseData>('/auth/me', {
    method: 'GET',
    auth: true,
    signal,
  });
}

export function logout(): Promise<ApiResponseResult<null>> {
  return apiRequest<null>('/auth/logout', {
    method: 'POST',
    auth: true,
  });
}

export function logoutAll(): Promise<ApiResponseResult<null>> {
  return apiRequest<null>('/auth/logout-all', {
    method: 'POST',
    auth: true,
  });
}

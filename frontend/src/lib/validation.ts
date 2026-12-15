import { z } from 'zod';
import { en } from '@/i18n/en';
import { getHospitalTodayIsoDate } from './datetime';

export const ID_REGEX = /^[A-Za-z0-9\-_]+$/;
export const RESET_CODE_REGEX = /^\d{6}$/;
export const PROFILE_PHONE_REGEX = /^[\d\s+\-()]*$/;

export const doctorIdSchema = z
  .string()
  .trim()
  .min(1, en.validation.doctorIdRequired)
  .max(64, en.validation.doctorIdMax)
  .regex(ID_REGEX, en.validation.doctorIdFormat);

export const patientIdSchema = z
  .string()
  .trim()
  .min(1, en.validation.patientIdRequired)
  .max(64, en.validation.patientIdMax)
  .regex(ID_REGEX, en.validation.patientIdFormat);

export const emailSchema = z
  .string()
  .trim()
  .min(1, en.validation.required)
  .max(255, en.validation.emailMax)
  .email(en.validation.emailInvalid);

export const fullNameSchema = z
  .string()
  .trim()
  .min(1, en.validation.fullNameRequired)
  .max(255, en.validation.fullNameMax);

export const optionalPhoneSchema = z
  .string()
  .trim()
  .max(30, en.validation.phoneMax)
  .optional()
  .or(z.literal(''));

export const profilePhoneSchema = z
  .string()
  .trim()
  .max(32, en.validation.profilePhoneMax)
  .regex(PROFILE_PHONE_REGEX, en.validation.profilePhoneFormat)
  .optional()
  .or(z.literal(''));

export const passwordSchema = z
  .string()
  .min(10, en.validation.passwordMin)
  .max(72, en.validation.passwordMax)
  .regex(/[A-Z]/, en.validation.passwordUppercase)
  .regex(/[a-z]/, en.validation.passwordLowercase)
  .regex(/[0-9]/, en.validation.passwordNumber);

export const resetCodeSchema = z
  .string()
  .trim()
  .regex(RESET_CODE_REGEX, en.validation.resetCodeFormat);

export const dateOfBirthSchema = z
  .string()
  .regex(/^\d{4}-\d{2}-\d{2}$/, en.validation.dobInvalid)
  .refine((val) => {
    const today = getHospitalTodayIsoDate();
    return val >= '1900-01-01' && val <= today;
  }, en.validation.dobRange);

export const clinicalUpdateContentSchema = z
  .string()
  .trim()
  .min(1, en.validation.updateContentRequired)
  .max(5000, en.validation.updateContentMax);

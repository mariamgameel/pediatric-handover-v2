import { z } from 'zod';
import { getCurrentDictionary } from '@/i18n/I18nContext';
import { getHospitalTodayIsoDate } from './datetime';

const ID_REGEX = /^[A-Za-z0-9\-_]+$/;
const RESET_CODE_REGEX = /^\d{6}$/;
const PROFILE_PHONE_REGEX = /^[\d\s+\-()]*$/;

export const doctorIdSchema = z
  .string()
  .trim()
  .min(1, { error: () => getCurrentDictionary().validation.doctorIdRequired })
  .max(64, { error: () => getCurrentDictionary().validation.doctorIdMax })
  .regex(ID_REGEX, { error: () => getCurrentDictionary().validation.doctorIdFormat });

export const patientIdSchema = z
  .string()
  .trim()
  .min(1, { error: () => getCurrentDictionary().validation.patientIdRequired })
  .max(64, { error: () => getCurrentDictionary().validation.patientIdMax })
  .regex(ID_REGEX, { error: () => getCurrentDictionary().validation.patientIdFormat });

export const emailSchema = z
  .string()
  .trim()
  .min(1, { error: () => getCurrentDictionary().validation.required })
  .max(255, { error: () => getCurrentDictionary().validation.emailMax })
  .email({ error: () => getCurrentDictionary().validation.emailInvalid });

export const fullNameSchema = z
  .string()
  .trim()
  .min(1, { error: () => getCurrentDictionary().validation.fullNameRequired })
  .max(255, { error: () => getCurrentDictionary().validation.fullNameMax });

export const optionalPhoneSchema = z
  .string()
  .trim()
  .max(30, { error: () => getCurrentDictionary().validation.phoneMax })
  .optional()
  .or(z.literal(''));

export const profilePhoneSchema = z
  .string()
  .trim()
  .max(32, { error: () => getCurrentDictionary().validation.profilePhoneMax })
  .regex(PROFILE_PHONE_REGEX, { error: () => getCurrentDictionary().validation.profilePhoneFormat })
  .optional()
  .or(z.literal(''));

export const passwordSchema = z
  .string()
  .min(10, { error: () => getCurrentDictionary().validation.passwordMin })
  .max(72, { error: () => getCurrentDictionary().validation.passwordMax })
  .regex(/[A-Z]/, { error: () => getCurrentDictionary().validation.passwordUppercase })
  .regex(/[a-z]/, { error: () => getCurrentDictionary().validation.passwordLowercase })
  .regex(/[0-9]/, { error: () => getCurrentDictionary().validation.passwordNumber });

export const resetCodeSchema = z
  .string()
  .trim()
  .regex(RESET_CODE_REGEX, { error: () => getCurrentDictionary().validation.resetCodeFormat });

export const dateOfBirthSchema = z
  .string()
  .regex(/^\d{4}-\d{2}-\d{2}$/, { error: () => getCurrentDictionary().validation.dobInvalid })
  .refine(
    (val) => {
      const today = getHospitalTodayIsoDate();
      return val >= '1900-01-01' && val <= today;
    },
    { error: () => getCurrentDictionary().validation.dobRange },
  );

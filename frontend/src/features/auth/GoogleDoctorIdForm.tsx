import { useState } from 'react';
import { useForm } from 'react-hook-form';
import { zodResolver } from '@hookform/resolvers/zod';
import { z } from 'zod';
import * as authApi from '@/api/auth';
import {
  applyServerValidationErrors,
  getErrorMessage,
  isApiClientError,
} from '@/api/errors';
import { Alert } from '@/components/Alert';
import { Button } from '@/components/Button';
import { FormField } from '@/components/FormField';
import { RateLimitBanner } from '@/components/RateLimitBanner';
import { useRateLimitCooldown } from '@/hooks/useRateLimitCooldown';
import { useI18n } from '@/i18n/I18nContext';
import { doctorIdSchema } from '@/lib/validation';

const googleDoctorIdFormSchema = z.object({
  doctor_id: doctorIdSchema,
});

type GoogleDoctorIdFormValues = z.infer<typeof googleDoctorIdFormSchema>;

export interface GoogleDoctorIdStepData {
  idToken: string;
  email: string;
  name: string;
}

export interface GoogleDoctorIdFormProps {
  pendingGoogle: GoogleDoctorIdStepData;
  onSuccessPending: (email: string, message?: string | null) => void;
  onCancel: () => void;
}

export function GoogleDoctorIdForm({
  pendingGoogle,
  onSuccessPending,
  onCancel,
}: GoogleDoctorIdFormProps) {
  const { t } = useI18n();
  const [formError, setFormError] = useState<string | null>(null);
  const cooldown = useRateLimitCooldown();

  const {
    register,
    handleSubmit,
    setError,
    formState: { errors, isSubmitting },
  } = useForm<GoogleDoctorIdFormValues>({
    resolver: zodResolver(googleDoctorIdFormSchema),
    defaultValues: { doctor_id: '' },
  });

  const onSubmit = async (values: GoogleDoctorIdFormValues) => {
    setFormError(null);
    try {
      const response = await authApi.googleAuth({
        id_token: pendingGoogle.idToken,
        doctor_id: values.doctor_id.trim(),
        device_name: t.auth.deviceName,
      });

      onSuccessPending(pendingGoogle.email, response.message);
    } catch (error) {
      if (isApiClientError(error)) {
        if (error.status === 429) {
          cooldown.startCooldown(error.retryAfterSeconds);
          return;
        }
        if (error.status === 422 && error.code === 'validation_failed') {
          const mapped = applyServerValidationErrors(error, setError, ['doctor_id']);
          if (mapped) return;
        }
      }
      setFormError(getErrorMessage(error));
    }
  };

  return (
    <form onSubmit={handleSubmit(onSubmit)} className="space-y-4" noValidate>
      <div className="rounded-lg border border-slate-200 bg-slate-50 px-4 py-3 text-sm dark:border-slate-700 dark:bg-slate-800/60">
        <p className="text-xs font-medium uppercase tracking-wide text-slate-500 dark:text-slate-400">
          {t.auth.google.googleAccountLabel}
        </p>
        {pendingGoogle.name && (
          <p className="mt-0.5 font-medium text-slate-900 dark:text-slate-100">
            {pendingGoogle.name}
          </p>
        )}
        <p className="text-slate-600 dark:text-slate-300">
          <bdi dir="ltr">{pendingGoogle.email}</bdi>
        </p>
      </div>

      <RateLimitBanner secondsRemaining={cooldown.secondsRemaining} />
      {formError && <Alert variant="error">{formError}</Alert>}

      <FormField
        label={t.auth.google.doctorIdLabel}
        dir="ltr"
        placeholder={t.auth.google.doctorIdPlaceholder}
        hint={t.auth.register.doctorIdHint}
        required
        autoComplete="off"
        error={errors.doctor_id?.message}
        {...register('doctor_id')}
      />

      <div className="space-y-2.5 pt-1">
        <Button
          type="submit"
          fullWidth
          isLoading={isSubmitting}
          loadingText={t.auth.google.submittingDoctorId}
          disabled={cooldown.isLocked}
        >
          {t.auth.google.submitDoctorId}
        </Button>

        <Button
          type="button"
          variant="ghost"
          fullWidth
          onClick={onCancel}
          disabled={isSubmitting}
        >
          {t.auth.google.cancelDoctorId}
        </Button>
      </div>
    </form>
  );
}

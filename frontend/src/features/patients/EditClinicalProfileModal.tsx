import { useCallback, useEffect, useRef, useState } from 'react';
import { useQueryClient } from '@tanstack/react-query';
import { AlertTriangle, HelpCircle, ShieldAlert, ShieldCheck } from 'lucide-react';
import { getErrorMessage, isApiClientError } from '@/api/errors';
import * as patientsApi from '@/api/patients';
import { queryKeys } from '@/api/queryKeys';
import type { AllergyStatus, Patient } from '@/api/types';
import { Alert } from '@/components/Alert';
import { Button } from '@/components/Button';
import { FormField } from '@/components/FormField';
import { Modal } from '@/components/Modal';
import { RateLimitBanner } from '@/components/RateLimitBanner';
import { useToast } from '@/components/ToastProvider';
import { useRateLimitCooldown } from '@/hooks/useRateLimitCooldown';
import { formatMessage } from '@/i18n/en';
import { useI18n } from '@/i18n/I18nContext';
import { ActiveDoctorSelect } from './ActiveDoctorSelect';
import { StringListInput } from './StringListInput';

export interface EditClinicalProfileModalProps {
  open: boolean;
  patient: Patient | null;
  onClose: () => void;
  onUpdated?: (patient: Patient) => void;
}

export function EditClinicalProfileModal({
  open,
  patient,
  onClose,
  onUpdated,
}: EditClinicalProfileModalProps) {
  const { t } = useI18n();
  const { showToast } = useToast();
  const queryClient = useQueryClient();
  const cooldown = useRateLimitCooldown();

  const [lastEventId, setLastEventId] = useState<string | null>(null);
  const [initialAllergyStatus, setInitialAllergyStatus] =
    useState<AllergyStatus>('unknown');
  const [initialAllergies, setInitialAllergies] = useState<string[]>([]);
  const [initialResponsibleDoctorId, setInitialResponsibleDoctorId] = useState<
    string | null
  >(null);
  const [initialResponsibleInactive, setInitialResponsibleInactive] =
    useState(false);

  const [fileNumber, setFileNumber] = useState('');
  const [bedNumber, setBedNumber] = useState('');
  const [mainDiagnosis, setMainDiagnosis] = useState('');
  const [associatedDiagnoses, setAssociatedDiagnoses] = useState<string[]>([]);
  const [allergyStatus, setAllergyStatus] = useState<AllergyStatus>('unknown');
  const [allergies, setAllergies] = useState<string[]>([]);
  const [confirmClearAllergies, setConfirmClearAllergies] = useState(false);
  const [responsibleDoctorId, setResponsibleDoctorId] = useState<string | null>(
    null,
  );
  const [responsibleDoctorName, setResponsibleDoctorName] = useState<
    string | null
  >(null);

  const [fieldErrors, setFieldErrors] = useState<Record<string, string>>({});
  const [formError, setFormError] = useState<string | null>(null);
  const [conflictBanner, setConflictBanner] = useState<string | null>(null);
  const [isSubmitting, setIsSubmitting] = useState(false);

  const syncFromPatient = useCallback((source: Patient) => {
    const srcStatus: AllergyStatus = source.allergy_status ?? 'unknown';
    const srcAllergies = Array.isArray(source.allergies) ? source.allergies : [];
    const srcRespId = source.responsible_doctor_id ?? null;
    const srcRespInactive = Boolean(
      source.responsible_doctor && !source.responsible_doctor.is_active,
    );

    setLastEventId(source.clinical_profile_last_event_id ?? null);
    setInitialAllergyStatus(srcStatus);
    setInitialAllergies(srcAllergies);
    setInitialResponsibleDoctorId(srcRespId);
    setInitialResponsibleInactive(srcRespInactive);

    setFileNumber(source.file_number ?? '');
    setBedNumber(source.bed_number ?? '');
    setMainDiagnosis(source.main_diagnosis ?? '');
    setAssociatedDiagnoses(
      Array.isArray(source.associated_diagnoses)
        ? source.associated_diagnoses
        : [],
    );
    setAllergyStatus(srcStatus);
    setAllergies(srcAllergies);
    setConfirmClearAllergies(false);
    setResponsibleDoctorId(srcRespId);
    setResponsibleDoctorName(source.responsible_doctor?.full_name ?? null);
    setFieldErrors({});
  }, []);

  const wasOpenRef = useRef(false);
  const lastOpenedPatientIdRef = useRef<string | null>(null);

  useEffect(() => {
    if (!open) {
      wasOpenRef.current = false;
      lastOpenedPatientIdRef.current = null;
      return;
    }

    if (
      patient &&
      (!wasOpenRef.current ||
        lastOpenedPatientIdRef.current !== patient.patient_id)
    ) {
      wasOpenRef.current = true;
      lastOpenedPatientIdRef.current = patient.patient_id;
      syncFromPatient(patient);
      setFormError(null);
      setConflictBanner(null);
      cooldown.resetCooldown();
    }
  }, [open, patient, syncFromPatient, cooldown.resetCooldown]);

  if (!patient) {
    return null;
  }

  const requiresAllergyClearConfirmation =
    initialAllergyStatus === 'has_allergies' &&
    allergyStatus !== 'has_allergies';

  const handleSubmit = async (e: React.FormEvent) => {
    e.preventDefault();
    setFormError(null);
    setFieldErrors({});

    const nextErrors: Record<string, string> = {};
    const trimmedFile = fileNumber.trim();
    const trimmedBed = bedNumber.trim();
    const trimmedMainDiag = mainDiagnosis.trim();

    if (trimmedFile.length > 64) {
      nextErrors.file_number = t.validation.fileNumberMax;
    }
    if (trimmedBed.length > 64) {
      nextErrors.bed_number = t.validation.bedNumberMax;
    }
    if (trimmedMainDiag.length > 500) {
      nextErrors.main_diagnosis = t.validation.mainDiagnosisMax;
    }

    if (allergyStatus === 'has_allergies' && allergies.length === 0) {
      nextErrors.allergies = t.validation.allergiesRequired;
    }

    if (requiresAllergyClearConfirmation && !confirmClearAllergies) {
      nextErrors.allergies_confirm = t.validation.allergiesClearConfirmRequired;
    }

    if (Object.keys(nextErrors).length > 0) {
      setFieldErrors(nextErrors);
      return;
    }

    const payload: patientsApi.UpdatePatientClinicalProfilePayload = {
      last_event_id: lastEventId,
      file_number: trimmedFile || null,
      bed_number: trimmedBed || null,
      main_diagnosis: trimmedMainDiag || null,
      associated_diagnoses: associatedDiagnoses,
      allergy_status: allergyStatus,
    };

    if (allergyStatus === 'has_allergies') {
      payload.allergies = allergies;
    } else if (requiresAllergyClearConfirmation) {
      // Explicit empty array required by backend when leaving has_allergies
      payload.allergies = [];
    }

    // If the currently assigned doctor is deactivated and unchanged, omit responsible_doctor_id
    // so editing other fields still succeeds without re-sending an inactive doctor ID.
    const unchangedInactiveDoctor =
      initialResponsibleInactive &&
      responsibleDoctorId === initialResponsibleDoctorId;
    if (!unchangedInactiveDoctor) {
      payload.responsible_doctor_id = responsibleDoctorId;
    }

    setIsSubmitting(true);
    try {
      const response = await patientsApi.updatePatientClinicalProfile(
        patient.patient_id,
        payload,
      );

      queryClient.setQueryData(queryKeys.patients.detail(patient.patient_id), {
        data: { patient: response.data.patient },
        message: null,
        meta: undefined,
        status: 200,
        idempotentReplayed: false,
      });

      void queryClient.invalidateQueries({ queryKey: queryKeys.patients.all });
      void queryClient.invalidateQueries({
        queryKey: queryKeys.patients.clinicalProfileHistory(patient.patient_id),
      });

      showToast(
        response.data.event
          ? t.patients.clinicalProfileUpdatedToast
          : t.patients.clinicalProfileUnchangedToast,
        response.data.event ? 'success' : 'info',
      );
      onUpdated?.(response.data.patient);
      onClose();
    } catch (error) {
      if (isApiClientError(error)) {
        if (error.status === 429) {
          cooldown.startCooldown(error.retryAfterSeconds);
          return;
        }

        if (error.status === 409) {
          // Concurrent edit conflict: reload the latest patient record and let the doctor re-apply changes.
          try {
            const latest = await patientsApi.getPatient(patient.patient_id);
            queryClient.setQueryData(
              queryKeys.patients.detail(patient.patient_id),
              latest,
            );
            void queryClient.invalidateQueries({
              queryKey: queryKeys.patients.all,
            });
            void queryClient.invalidateQueries({
              queryKey: queryKeys.patients.clinicalProfileHistory(
                patient.patient_id,
              ),
            });
            syncFromPatient(latest.data.patient);
          } catch {
            // Even if refetch fails, still notify about conflict
          }
          setConflictBanner(t.patients.clinicalProfileConflictBanner);
          return;
        }

        if (error.status === 422 && error.code === 'validation_failed') {
          const mapped: Record<string, string> = {};
          for (const key of [
            'file_number',
            'bed_number',
            'main_diagnosis',
            'associated_diagnoses',
            'allergy_status',
            'allergies',
            'responsible_doctor_id',
          ]) {
            const first = error.fieldErrors[key]?.[0];
            if (first) mapped[key] = first;
          }
          if (Object.keys(mapped).length > 0) {
            setFieldErrors(mapped);
            return;
          }
        }
      }

      setFormError(getErrorMessage(error));
    } finally {
      setIsSubmitting(false);
    }
  };

  return (
    <Modal
      open={open}
      onClose={onClose}
      title={t.patients.editClinicalProfileTitle}
      description={t.patients.editClinicalProfileSubtitle}
      preventClose={isSubmitting}
    >
      <div className="mb-4 rounded-lg border border-slate-200 bg-slate-50 px-3 py-2 text-xs text-slate-700 dark:border-slate-800 dark:bg-slate-800/50 dark:text-slate-300">
        <span className="font-semibold">{patient.full_name}</span>{' '}
        <span className="text-slate-500 dark:text-slate-400">
          (<bdi dir="ltr" className="font-mono">{patient.patient_id}</bdi>)
        </span>
      </div>

      <RateLimitBanner
        secondsRemaining={cooldown.secondsRemaining}
        className="mb-4"
      />

      {conflictBanner && (
        <Alert variant="warning" className="mb-4">
          {conflictBanner}
        </Alert>
      )}

      {formError && (
        <Alert variant="error" className="mb-4">
          {formError}
        </Alert>
      )}

      <form onSubmit={(e) => void handleSubmit(e)} className="space-y-4" noValidate>
        <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
          <FormField
            label={t.patients.fileNumberLabel}
            placeholder={t.patients.fileNumberPlaceholder}
            dir="ltr"
            maxLength={64}
            className="font-mono"
            value={fileNumber}
            onChange={(e) => setFileNumber(e.target.value)}
            error={fieldErrors.file_number}
          />

          <FormField
            label={t.patients.bedNumberLabel}
            placeholder={t.patients.bedNumberPlaceholder}
            maxLength={64}
            value={bedNumber}
            onChange={(e) => setBedNumber(e.target.value)}
            error={fieldErrors.bed_number}
          />
        </div>

        <ActiveDoctorSelect
          selectedDoctorId={responsibleDoctorId}
          selectedDoctorName={responsibleDoctorName}
          selectedDoctorInactive={
            initialResponsibleInactive &&
            responsibleDoctorId === initialResponsibleDoctorId
          }
          onSelect={(doc) => {
            setResponsibleDoctorId(doc?.doctor_id ?? null);
            setResponsibleDoctorName(doc?.full_name ?? null);
            setFieldErrors((prev) => {
              const next = { ...prev };
              delete next.responsible_doctor_id;
              return next;
            });
          }}
          error={fieldErrors.responsible_doctor_id}
        />

        <FormField
          label={t.patients.mainDiagnosisLabel}
          placeholder={t.patients.mainDiagnosisPlaceholder}
          maxLength={500}
          value={mainDiagnosis}
          onChange={(e) => setMainDiagnosis(e.target.value)}
          error={fieldErrors.main_diagnosis}
        />

        <StringListInput
          label={t.patients.associatedDiagnosesLabel}
          items={associatedDiagnoses}
          onChange={setAssociatedDiagnoses}
          placeholder={t.patients.associatedDiagnosesPlaceholder}
          addLabel={t.patients.associatedDiagnosesAdd}
          error={fieldErrors.associated_diagnoses}
        />

        {/* Allergy status selector with unmistakable distinction between Unknown, None Known, and Has Allergies */}
        <fieldset className="space-y-2">
          <legend className="block text-sm font-medium text-slate-800 dark:text-slate-200">
            {t.patients.allergyStatusLabel}
          </legend>

          <div className="grid grid-cols-1 gap-2 sm:grid-cols-3">
            {(
              [
                {
                  value: 'unknown' as AllergyStatus,
                  label: t.patients.allergyUnknownBadge,
                  icon: HelpCircle,
                  activeClass:
                    'border-amber-500 bg-amber-50 text-amber-950 ring-2 ring-amber-500/20 dark:border-amber-500 dark:bg-amber-950/50 dark:text-amber-100',
                },
                {
                  value: 'none_known' as AllergyStatus,
                  label: t.patients.allergyNoneKnownBadge,
                  icon: ShieldCheck,
                  activeClass:
                    'border-emerald-500 bg-emerald-50 text-emerald-950 ring-2 ring-emerald-500/20 dark:border-emerald-500 dark:bg-emerald-950/50 dark:text-emerald-100',
                },
                {
                  value: 'has_allergies' as AllergyStatus,
                  label: t.patients.allergyHasAllergiesTitle,
                  icon: ShieldAlert,
                  activeClass:
                    'border-red-500 bg-red-50 text-red-950 ring-2 ring-red-500/20 dark:border-red-500 dark:bg-red-950/50 dark:text-red-100',
                },
              ] as const
            ).map((option) => {
              const Icon = option.icon;
              const selected = allergyStatus === option.value;
              return (
                <label
                  key={option.value}
                  className={[
                    'flex min-h-[44px] cursor-pointer items-center gap-2 rounded-lg border px-3 py-2 text-xs font-semibold transition-colors',
                    selected
                      ? option.activeClass
                      : 'border-slate-300 bg-white text-slate-700 hover:bg-slate-50 dark:border-slate-700 dark:bg-slate-900 dark:text-slate-300 dark:hover:bg-slate-800',
                  ].join(' ')}
                >
                  <input
                    type="radio"
                    name="clinical-allergy-status"
                    value={option.value}
                    checked={selected}
                    onChange={() => {
                      setAllergyStatus(option.value);
                      setConfirmClearAllergies(false);
                      setFieldErrors((prev) => {
                        const next = { ...prev };
                        delete next.allergy_status;
                        delete next.allergies;
                        delete next.allergies_confirm;
                        return next;
                      });
                    }}
                    className="sr-only"
                  />
                  <Icon className="h-4 w-4 shrink-0" aria-hidden="true" />
                  <span>{option.label}</span>
                </label>
              );
            })}
          </div>
          {fieldErrors.allergy_status && (
            <p role="alert" className="text-xs font-medium text-red-700 dark:text-red-400">
              {fieldErrors.allergy_status}
            </p>
          )}
        </fieldset>

        {allergyStatus === 'has_allergies' && (
          <StringListInput
            label={t.patients.allergiesListLabel}
            items={allergies}
            onChange={(next) => {
              setAllergies(next);
              if (fieldErrors.allergies) {
                setFieldErrors((prev) => {
                  const updated = { ...prev };
                  delete updated.allergies;
                  return updated;
                });
              }
            }}
            placeholder={t.patients.allergiesPlaceholder}
            addLabel={t.patients.allergiesAdd}
            required
            chipVariant="danger"
            error={fieldErrors.allergies}
          />
        )}

        {requiresAllergyClearConfirmation && (
          <div
            role="alert"
            className="space-y-2.5 rounded-lg border-2 border-red-300 bg-red-50/90 p-3.5 text-xs text-red-950 dark:border-red-800 dark:bg-red-950/50 dark:text-red-100"
          >
            <div className="flex items-start gap-2">
              <AlertTriangle
                className="mt-0.5 h-4 w-4 shrink-0 text-red-600 dark:text-red-400"
                aria-hidden="true"
              />
              <div className="space-y-1">
                <p className="font-bold">{t.patients.allergiesClearConfirmTitle}</p>
                <p>
                  {formatMessage(t.patients.allergiesClearConfirmDescription, {
                    allergies: initialAllergies.join(', '),
                  })}
                </p>
              </div>
            </div>

            <label className="flex cursor-pointer items-start gap-2 pt-1 font-medium">
              <input
                type="checkbox"
                checked={confirmClearAllergies}
                onChange={(e) => {
                  setConfirmClearAllergies(e.target.checked);
                  if (e.target.checked && fieldErrors.allergies_confirm) {
                    setFieldErrors((prev) => {
                      const next = { ...prev };
                      delete next.allergies_confirm;
                      return next;
                    });
                  }
                }}
                className="mt-0.5 h-4 w-4 rounded border-red-400 text-red-600 focus:ring-red-500"
              />
              <span>{t.patients.allergiesClearConfirmCheckbox}</span>
            </label>

            {fieldErrors.allergies_confirm && (
              <p className="font-semibold text-red-700 dark:text-red-300">
                {fieldErrors.allergies_confirm}
              </p>
            )}
          </div>
        )}

        <div className="flex flex-wrap justify-end gap-3 pt-2">
          <Button
            type="button"
            variant="secondary"
            onClick={onClose}
            disabled={isSubmitting}
          >
            {t.app.cancel}
          </Button>
          <Button
            type="submit"
            isLoading={isSubmitting}
            loadingText={t.patients.editingClinicalProfileSubmit}
            disabled={cooldown.isLocked}
          >
            {t.patients.editClinicalProfileSubmit}
          </Button>
        </div>
      </form>
    </Modal>
  );
}

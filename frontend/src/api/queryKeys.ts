export const queryKeys = {
  auth: {
    all: ['auth'] as const,
    me: () => ['auth', 'me'] as const,
  },
  patients: {
    all: ['patients'] as const,
    list: (params: Record<string, unknown>) => ['patients', 'list', params] as const,
    detail: (patientId: string) => ['patients', 'detail', patientId] as const,
    statusHistory: (patientId: string) =>
      ['patients', 'status-history', patientId] as const,
    clinicalProfileHistory: (patientId: string) =>
      ['patients', 'clinical-profile-history', patientId] as const,
  },
  updates: {
    all: ['updates'] as const,
    recent: (params: Record<string, unknown>) =>
      ['updates', 'recent', params] as const,
    byPatient: (patientId: string, params: Record<string, unknown>) =>
      ['updates', 'patient', patientId, params] as const,
    detail: (updateId: string) => ['updates', 'detail', updateId] as const,
  },
  doctors: {
    all: ['doctors'] as const,
    directory: (params: Record<string, unknown>) =>
      ['doctors', 'directory', params] as const,
  },
  adminDoctors: {
    all: ['admin', 'doctors'] as const,
    list: (params: Record<string, unknown>) => ['admin', 'doctors', 'list', params] as const,
    pendingCount: () => ['admin', 'doctors', 'pending-count'] as const,
    detail: (doctorId: string) => ['admin', 'doctors', 'detail', doctorId] as const,
  },
  adminPatients: {
    all: ['admin', 'patients'] as const,
  },
  adminAuditLogs: {
    all: ['admin', 'audit-logs'] as const,
    list: (params: Record<string, unknown>) =>
      ['admin', 'audit-logs', 'list', params] as const,
  },
  adminShifts: {
    all: ['admin', 'shifts'] as const,
    list: (params: Record<string, unknown>) =>
      ['admin', 'shifts', 'list', params] as const,
    onNow: () => ['admin', 'shifts', 'on-now'] as const,
    monthlyReport: (month: string) =>
      ['admin', 'shifts', 'monthly-report', month] as const,
  },
} as const;

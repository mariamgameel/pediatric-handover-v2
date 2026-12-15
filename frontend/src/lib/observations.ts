import type { ObservationType } from '@/api/types';

export interface ObservationDefinition {
  type: ObservationType;
  unit: string;
  min: number;
  max: number;
  step: string;
  placeholder: string;
}

/**
 * Mirrors config/hospital.php `observation_types`.
 * Conservative pediatric ranges and explicit canonical units; never silently converts units.
 */
export const OBSERVATION_CATALOG: Record<ObservationType, ObservationDefinition> = {
  temperature: {
    type: 'temperature',
    unit: '°C',
    min: 30.0,
    max: 45.0,
    step: '0.1',
    placeholder: '37.2',
  },
  heart_rate: {
    type: 'heart_rate',
    unit: 'bpm',
    min: 20,
    max: 300,
    step: '1',
    placeholder: '110',
  },
  respiratory_rate: {
    type: 'respiratory_rate',
    unit: 'breaths/min',
    min: 5,
    max: 120,
    step: '1',
    placeholder: '28',
  },
  oxygen_saturation: {
    type: 'oxygen_saturation',
    unit: '%',
    min: 50,
    max: 100,
    step: '1',
    placeholder: '98',
  },
  blood_pressure_systolic: {
    type: 'blood_pressure_systolic',
    unit: 'mmHg',
    min: 30,
    max: 250,
    step: '1',
    placeholder: '95',
  },
  blood_pressure_diastolic: {
    type: 'blood_pressure_diastolic',
    unit: 'mmHg',
    min: 15,
    max: 180,
    step: '1',
    placeholder: '60',
  },
  weight: {
    type: 'weight',
    unit: 'kg',
    min: 0.2,
    max: 200.0,
    step: '0.05',
    placeholder: '8.5',
  },
};

export const OBSERVATION_TYPES = Object.keys(
  OBSERVATION_CATALOG,
) as ObservationType[];

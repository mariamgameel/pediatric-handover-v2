<?php

declare(strict_types=1);

namespace App\Http\Requests\Api\Admin\Shifts;

use App\Support\HospitalShiftTime;
use App\Support\IsoTimestamp;
use Carbon\Carbon;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

class ListShiftsRequest extends FormRequest
{
    private ?Carbon $resolvedFromUtc = null;

    private ?Carbon $resolvedToUtc = null;

    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $merged = [];
        foreach (['from', 'to', 'doctor_id'] as $field) {
            if (is_string($this->input($field))) {
                $trimmed = trim($this->input($field));
                $merged[$field] = $trimmed !== '' ? $trimmed : null;
            }
        }

        if ($merged !== []) {
            $this->merge($merged);
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $doctorIdLength = (int) config('hospital.doctor_id_max_length', 64);

        return [
            'from' => ['required', 'string', 'max:64'],
            'to' => ['required', 'string', 'max:64'],
            'doctor_id' => ['nullable', 'string', 'max:' . $doctorIdLength],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $v): void {
            if ($v->errors()->has('from') || $v->errors()->has('to')) {
                return;
            }

            $rawFrom = (string) $this->input('from');
            $rawTo = (string) $this->input('to');

            $fromUtc = $this->parseBoundary($rawFrom, false, $v, 'from');
            $toUtc = $this->parseBoundary($rawTo, true, $v, 'to');

            if ($fromUtc === null || $toUtc === null) {
                return;
            }

            if ($toUtc->lessThanOrEqualTo($fromUtc)) {
                $v->errors()->add('to', 'The end of the range must be after the start of the range.');

                return;
            }

            $maxDays = (int) config('hospital.shift_max_query_days', 62);
            // Allow 1 hour DST cushion on fall-back spans
            $maxSeconds = ($maxDays * 86400) + 3600;
            if (($toUtc->getTimestamp() - $fromUtc->getTimestamp()) > $maxSeconds) {
                $v->errors()->add('to', "The requested date range cannot exceed {$maxDays} days.");

                return;
            }

            $this->resolvedFromUtc = $fromUtc;
            $this->resolvedToUtc = $toUtc;
        });
    }

    public function resolvedFromUtc(): Carbon
    {
        return $this->resolvedFromUtc ?? IsoTimestamp::parseToUtcSecond((string) $this->validated('from'));
    }

    public function resolvedToUtc(): Carbon
    {
        return $this->resolvedToUtc ?? IsoTimestamp::parseToUtcSecond((string) $this->validated('to'));
    }

    private function parseBoundary(string $raw, bool $isEnd, Validator $v, string $field): ?Carbon
    {
        if (HospitalShiftTime::isIsoDate($raw)) {
            try {
                return $isEnd
                    ? HospitalShiftTime::endOfDayExclusiveUtc($raw)
                    : HospitalShiftTime::startOfDayUtc($raw);
            } catch (\Throwable) {
                $v->errors()->add($field, 'The date value is not a valid calendar date.');

                return null;
            }
        }

        if (IsoTimestamp::hasExplicitTimezone($raw)) {
            try {
                return IsoTimestamp::parseToUtcSecond($raw);
            } catch (\Throwable) {
                $v->errors()->add($field, IsoTimestamp::TIMEZONE_ERROR_MESSAGE);

                return null;
            }
        }

        $v->errors()->add($field, 'Provide either a YYYY-MM-DD calendar date or an ISO-8601 datetime with an explicit timezone offset (Z or ±HH:MM).');

        return null;
    }
}

<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * One incentive record for the app. Shape mirrors Naqi's record (section 4),
 * snake_cased, plus `is_approved` and the amount-visibility rule (section 11):
 *
 *  - approved_sar is shown only when status is final or paid.
 *  - incentive_sar (the expected amount, which keeps changing until month
 *    end) is shown before approval ONLY if the `incentives_show_unapproved`
 *    setting is true. When hidden, every SAR-unit field in `values` and
 *    every amount in the approval steps is hidden too, so the amount can't
 *    leak through a side field.
 *
 * Numbers are returned unrounded (Naqi's precision); rounding is the app's job.
 */
class IncentiveRecordResource extends JsonResource
{
    public const APPROVED_STATUSES = ['final', 'paid'];

    /** Set once per request by the controller. */
    public static bool $showUnapproved = false;

    /** Cached Naqi JSON Schema, used to know which `values` keys are SAR amounts. */
    public static ?array $schema = null;

    public function toArray(Request $request): array
    {
        $payload = $this->payload ?? [];
        $subject = $payload['subject'] ?? [];
        $approval = $payload['approval'] ?? [];
        $isApproved = in_array($this->approval_status, self::APPROVED_STATUSES, true);
        $amountsVisible = $isApproved || self::$showUnapproved;

        return [
            'record_id' => $this->record_id,
            'month' => $this->month,
            'program' => $this->program,
            'section' => $this->section,
            'report_key' => $this->report_key,
            'report_title' => $this->report_title,
            'track' => $this->track,
            'subject' => [
                'kind' => $subject['kind'] ?? null,
                'name' => $subject['name'] ?? null,
                'personnel_numbers' => $subject['personnelNumbers'] ?? [],
            ],
            'is_approved' => $isApproved,
            'amounts_visible' => $amountsVisible,
            'incentive_sar' => $amountsVisible ? $this->incentive_sar : null,
            'approved_sar' => $isApproved ? $this->approved_sar : null,
            'revenue_sar' => $amountsVisible ? $this->revenue_sar : null,
            'approval' => [
                'status' => $approval['status'] ?? $this->approval_status,
                'status_label' => $approval['statusLabel'] ?? null,
                'waiting_for' => $approval['waitingFor'] ?? null,
                // Naqi already strips approver names and reasons; amounts are
                // removed here too when they must not be visible yet.
                'details' => $amountsVisible ? $approval : $this->withoutAmounts($approval),
            ],
            'values' => $amountsVisible ? ($payload['values'] ?? []) : $this->valuesWithoutSar($payload['values'] ?? []),
            'content_hash' => $this->content_hash,
        ];
    }

    protected function valuesWithoutSar(array $values): array
    {
        $sarKeys = $this->sarKeys();

        // No schema cached yet -> we can't tell which keys are money, so show none.
        if ($sarKeys === null) {
            return [];
        }

        return array_diff_key($values, array_flip($sarKeys));
    }

    /** @return string[]|null keys whose unit is SAR for this record's report, or null if unknown. */
    protected function sarKeys(): ?array
    {
        $properties = data_get(self::$schema, '$defs.values_'.$this->report_key.'.properties');

        if (! is_array($properties)) {
            return null;
        }

        $keys = [];
        foreach ($properties as $key => $definition) {
            if (! is_array($definition)) {
                continue;
            }
            foreach ($definition as $attribute => $value) {
                if (is_string($value) && strtoupper($value) === 'SAR' && str_contains(strtolower((string) $attribute), 'unit')) {
                    $keys[] = $key;
                    break;
                }
            }
        }

        return $keys;
    }

    protected function withoutAmounts(array $data): array
    {
        $clean = [];
        foreach ($data as $key => $value) {
            $lower = strtolower((string) $key);
            if (str_contains($lower, 'amount') || str_ends_with($lower, 'sar')) {
                continue;
            }
            $clean[$key] = is_array($value) ? $this->withoutAmounts($value) : $value;
        }

        return $clean;
    }
}

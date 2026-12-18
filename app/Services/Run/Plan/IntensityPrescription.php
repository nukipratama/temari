<?php

declare(strict_types=1);

namespace App\Services\Run\Plan;

use App\Enums\PaceBand;
use App\Enums\PrescriptionReason;
use App\Enums\SessionType;
use App\Models\PlannedSession;

final readonly class IntensityPrescription
{
    /** @param array<string, int|float|string>|null $raceContext */
    public function __construct(
        public int $hardMinutes,
        public ?PaceBand $paceBand,
        public ?int $paceSecPerKm,
        public ?PrescriptionReason $reason,
        public ?array $raceContext = null,
    ) {
    }

    /** @return array{prescribed_hard_minutes: int, prescribed_pace_band: PaceBand|null, prescribed_pace_sec_per_km: int|null, prescription_reason: PrescriptionReason|null, prescription_race_context: array<string, int|float|string>|null} */
    public function toArray(): array
    {
        return [
            'prescribed_hard_minutes' => $this->hardMinutes,
            'prescribed_pace_band' => $this->paceBand,
            'prescribed_pace_sec_per_km' => $this->paceSecPerKm,
            'prescription_reason' => $this->reason,
            'prescription_race_context' => $this->raceContext,
        ];
    }

    public function isEasy(): bool
    {
        // A missing VDOT pace does not erase the hard-day decision. It only
        // means the display cannot attach a seconds-per-kilometre target yet.
        return $this->hardMinutes === 0 || !$this->paceBand instanceof PaceBand;
    }

    public static function isEasyQualityDay(PlannedSession $session, SessionType $type): bool
    {
        return in_array($type, [SessionType::Tempo, SessionType::Interval], true)
            && self::fromSession($session)?->isEasy() === true;
    }

    public static function runsAs(PlannedSession $session): SessionType
    {
        return self::isEasyQualityDay($session, $session->session_type) ? SessionType::Easy : $session->session_type;
    }

    public static function fromSession(PlannedSession $session): ?self
    {
        if ($session->prescribed_hard_minutes === null) {
            return null;
        }

        return new self(
            $session->prescribed_hard_minutes,
            $session->prescribed_pace_band,
            $session->prescribed_pace_sec_per_km,
            $session->prescription_reason,
            $session->prescription_race_context,
        );
    }
}

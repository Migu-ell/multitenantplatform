<?php

namespace App\ValueObjects\Reports;

use Carbon\CarbonImmutable;
use Illuminate\Validation\ValidationException;

final readonly class CalendarSalesPeriod
{
    public const TIME_ZONE = 'Asia/Manila';

    private function __construct(
        public string $unit,
        public string $value,
        public CarbonImmutable $start,
        public CarbonImmutable $end,
    ) {}

    public static function fromInput(array $input): self
    {
        $unit = $input['period'] ?? 'day';
        $field = match ($unit) {
            'day' => 'date',
            'month' => 'month',
            'year' => 'year',
            default => throw ValidationException::withMessages(['period' => 'Choose Day, Month, or Year.']),
        };
        $format = match ($unit) {
            'day' => 'Y-m-d', 'month' => 'Y-m', 'year' => 'Y',
        };
        $value = (string) ($input[$field] ?? CarbonImmutable::now(self::TIME_ZONE)->format($format));
        $date = CarbonImmutable::createFromFormat('!'.$format, $value, self::TIME_ZONE);

        if ($date === false || $date->format($format) !== $value || (int) $date->year < 2000 || (int) $date->year > 2100) {
            throw ValidationException::withMessages([$field => 'Choose a valid calendar '.$unit.' from 2000 to 2100.']);
        }

        $end = match ($unit) {
            'day' => $date->addDay(),
            'month' => $date->addMonth(),
            'year' => $date->addYear(),
        };

        return new self($unit, $value, $date, $end);
    }

    public function query(): array
    {
        return ['period' => $this->unit, match ($this->unit) {
            'day' => 'date', 'month' => 'month', 'year' => 'year',
        } => $this->value];
    }

    public function label(): string
    {
        return match ($this->unit) {
            'day' => $this->start->format('F j, Y'),
            'month' => $this->start->format('F Y'),
            'year' => $this->start->format('Y'),
        };
    }

    public function utcStart(): CarbonImmutable
    {
        return $this->start->utc();
    }

    public function utcEnd(): CarbonImmutable
    {
        return $this->end->utc();
    }
}

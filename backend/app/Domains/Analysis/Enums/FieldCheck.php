<?php

namespace App\Domains\Analysis\Enums;

use App\Support\Concerns\TranslatableEnum;
use Filament\Support\Contracts\HasLabel;

/** What a person can see of the soil's condition in the field, without a lab. */
enum FieldCheck: string implements HasLabel
{
    use TranslatableEnum;

    case Drainage = 'drainage';
    case Compaction = 'compaction';
    case Crust = 'crust';
    case SurfaceSalt = 'surface_salt';
    case Roots = 'roots';
    case Earthworms = 'earthworms';

    public static function translationKey(): string
    {
        return 'enums.field_check';
    }

    /** @return list<string> the answers to choose from, best first */
    public function answers(): array
    {
        return match ($this) {
            self::Drainage => ['fast', 'slow', 'standing_water'],
            self::Compaction => ['loose', 'firm', 'hard'],
            self::Crust, self::SurfaceSalt => ['none', 'some', 'widespread'],
            self::Roots => ['deep', 'shallow', 'damaged'],
            self::Earthworms => ['many', 'few', 'none'],
        };
    }

    public function answerLabel(string $answer): string
    {
        return __("enums.field_check_answer.{$this->value}.{$answer}");
    }

    /** @return array<string, string> */
    public function answerOptions(): array
    {
        $options = [];
        foreach ($this->answers() as $answer) {
            $options[$answer] = $this->answerLabel($answer);
        }

        return $options;
    }
}

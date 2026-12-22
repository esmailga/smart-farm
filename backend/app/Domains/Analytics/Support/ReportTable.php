<?php

namespace App\Domains\Analytics\Support;

/** One table of a report, ready for a PDF, an Excel sheet or an email. */
final readonly class ReportTable
{
    /**
     * @param  list<array{label: string, type: string}>  $columns  type: text | number | money | percent
     * @param  list<list<string|int|float|null>>  $rows
     * @param  list<string>  $notes
     */
    public function __construct(
        public string $title,
        public array $columns,
        public array $rows,
        public array $notes = [],
    ) {}
}

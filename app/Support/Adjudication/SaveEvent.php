<?php

declare(strict_types=1);

namespace App\Support\Adjudication;

/**
 * One Save Scores on the Adjudicate page, rebuilt from scores timestamps:
 * the categories of a judge's sheet for one Candidate first saved together.
 * Working by student, one save covers the whole rubric; working by
 * category, each category is its own save, often hours apart.
 */
final readonly class SaveEvent
{
    /**
     * @param  list<int>  $categoryIds
     */
    public function __construct(
        public int $at,
        public int $factors,
        public array $categoryIds,
    ) {}
}

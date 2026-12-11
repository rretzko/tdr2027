<?php

declare(strict_types=1);

namespace App\Support\Adjudication;

use Illuminate\Support\Carbon;

/**
 * One judge's scores for one Candidate, collapsed to a single save event —
 * see AdjudicationProgressService for why that's a fair reading of the
 * scores timestamps.
 */
final readonly class JudgeSave
{
    public function __construct(
        public int $judgeId,
        public int $candidateId,
        public int $factorsEntered,
        public Carbon $firstAt,
        public Carbon $lastAt,
        /** Sum of the scores entered, with no multiplier applied. */
        public int $total = 0,
        /**
         * The separate saves that built this sheet, ascending: one for a
         * judge working by student, one per category working by category.
         *
         * @var list<SaveEvent>
         */
        public array $saves = [],
    ) {}

    /** When the last part of this sheet was first saved. */
    public function lastSaveAt(): int
    {
        return $this->saves === [] ? $this->firstAt->getTimestamp() : $this->saves[count($this->saves) - 1]->at;
    }
}

<?php

namespace App\DataTransferObjects;

use App\Support\ReviewSuggestion;

final readonly class PlacedReviewComments
{
    /**
     * @param  list<array{path: string, line: int, body: string, start_line?: int, start_side?: string}>  $lineComments  GitHub review comment payloads
     * @param  list<ReviewFinding>  $lineCommentFindings  the finding behind each line comment
     * @param  list<ReviewSuggestion>  $suggestions  the resolved suggestion behind each line comment
     * @param  list<ReviewFinding>  $nitpicks  consider findings outside the diff
     * @param  list<ReviewFinding>  $outOfDiff  other findings outside the diff
     * @param  list<int>  $indexes  for each line comment, the index of its finding in the input list
     */
    public function __construct(
        public array $lineComments = [],
        public array $lineCommentFindings = [],
        public array $suggestions = [],
        public array $nitpicks = [],
        public array $outOfDiff = [],
        public array $indexes = [],
    ) {}
}

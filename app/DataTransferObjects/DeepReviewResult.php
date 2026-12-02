<?php

namespace App\DataTransferObjects;

use App\Exceptions\InvalidDeepReviewResult;
use JsonException;

final readonly class DeepReviewResult
{
    private const int MAX_BYTES = 2 * 1024 * 1024;

    /**
     * @param  list<array{name: string, run: int, candidates: int, note: string}>  $specialists
     * @param  list<DeepReviewCandidate>  $candidates
     */
    public function __construct(
        public string $summary,
        public array $specialists,
        public array $candidates,
    ) {}

    /**
     * Reads the result from the lead agent's final reply: the last fenced
     * json block, else everything between the first `{` and the last `}`.
     * Proof output inside the JSON often holds triple backticks, so a fenced
     * block is tried from its start up to each later fence, longest first.
     *
     * @throws InvalidDeepReviewResult
     */
    public static function fromAgentReply(string $reply): self
    {
        $candidates = [];

        if (preg_match_all('/```(?:json)?[ \t]*\R(?=\s*\{)/i', $reply, $fences, PREG_OFFSET_CAPTURE) > 0) {
            $fence = '';
            $offset = 0;
            foreach ($fences[0] as [$fence, $offset]) {
                // the last fence wins
            }
            $start = $offset + strlen($fence);
            $ends = [strlen($reply)];
            $position = $start;
            while (($found = strpos($reply, '```', $position)) !== false) {
                $ends[] = $found;
                $position = $found + 3;
            }
            rsort($ends);
            foreach ($ends as $end) {
                $candidates[] = trim(substr($reply, $start, $end - $start));
            }
        }

        $first = strpos($reply, '{');
        $last = strrpos($reply, '}');
        if ($first !== false && $last !== false && $last > $first) {
            $candidates[] = substr($reply, $first, $last - $first + 1);
        }

        if ($candidates === []) {
            throw new InvalidDeepReviewResult('The deep review reply did not contain a result.');
        }

        foreach ($candidates as $candidate) {
            if (is_array(json_decode($candidate, true))) {
                return self::fromJson($candidate);
            }
        }

        return self::fromJson($candidates[0]);
    }

    /**
     * @throws InvalidDeepReviewResult
     */
    public static function fromJson(string $json): self
    {
        if (strlen($json) > self::MAX_BYTES) {
            throw new InvalidDeepReviewResult('Deep review result is too large (limit 2 MB).');
        }

        try {
            $data = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new InvalidDeepReviewResult('Deep review result is not valid JSON: ' . $exception->getMessage(), 0, $exception);
        }

        if (! is_array($data)) {
            throw new InvalidDeepReviewResult('Deep review result must be a JSON object.');
        }

        if (($data['version'] ?? null) !== 1) {
            throw new InvalidDeepReviewResult('Unsupported deep review result version, expected 1.');
        }

        if (! is_string($data['summary'] ?? null)) {
            throw new InvalidDeepReviewResult('Deep review result "summary" must be a string.');
        }

        if (! is_array($data['candidates'] ?? null)) {
            throw new InvalidDeepReviewResult('Deep review result "candidates" must be an array.');
        }

        $candidates = [];
        foreach (array_values($data['candidates']) as $index => $raw) {
            if (! is_array($raw)) {
                throw new InvalidDeepReviewResult("Candidate {$index} must be an object.");
            }

            $candidates[] = DeepReviewCandidate::fromArray($raw, $index);
        }

        return new self($data['summary'], self::specialists($data['specialists'] ?? []), $candidates);
    }

    /**
     * @return list<DeepReviewCandidate>
     */
    public function findings(): array
    {
        return array_values(array_filter(
            $this->candidates,
            fn (DeepReviewCandidate $candidate): bool => $candidate->source === 'specialist'
                && in_array($candidate->outcome, ['reproduced', 'traced'], true),
        ));
    }

    /**
     * @return list<DeepReviewCandidate>
     */
    public function questions(): array
    {
        return array_values(array_filter(
            $this->candidates,
            fn (DeepReviewCandidate $candidate): bool => $candidate->outcome === 'unproven',
        ));
    }

    /**
     * @return list<DeepReviewCandidate>
     */
    public function fastOutcomes(): array
    {
        return array_values(array_filter(
            $this->candidates,
            fn (DeepReviewCandidate $candidate): bool => $candidate->source === 'fast',
        ));
    }

    /**
     * @return array<string, int>
     */
    public function counts(): array
    {
        $counts = array_fill_keys(DeepReviewCandidate::OUTCOMES, 0);

        foreach ($this->candidates as $candidate) {
            $counts[$candidate->outcome]++;
        }

        return $counts;
    }

    /**
     * @return list<array{name: string, run: int, candidates: int, note: string}>
     */
    private static function specialists(mixed $raw): array
    {
        if (! is_array($raw)) {
            return [];
        }

        $specialists = [];
        foreach ($raw as $entry) {
            if (! is_array($entry) || ! is_string($entry['name'] ?? null)) {
                continue;
            }

            $specialists[] = [
                'name' => $entry['name'],
                'run' => (int) ($entry['run'] ?? 1),
                'candidates' => (int) ($entry['candidates'] ?? 0),
                'note' => is_string($entry['note'] ?? null) ? $entry['note'] : '',
            ];
        }

        return $specialists;
    }
}

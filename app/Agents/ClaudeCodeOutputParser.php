<?php

namespace App\Agents;

use App\DataTransferObjects\AgentRunResult;
use App\DataTransferObjects\ClarificationQuestion;
use App\DataTransferObjects\RunUsage;
use App\Enums\PreviewRepairVerdict;
use App\Services\ClaudeAccounts\ClaudeApiError;
use App\Support\ReplyTrailers;

class ClaudeCodeOutputParser
{
    public static function parse(string $output): AgentRunResult
    {
        $decoded = json_decode($output, true);

        if (! is_array($decoded)) {
            return AgentRunResult::failure('Claude Code returned malformed output', $output);
        }

        $resultText = ReplyTrailers::strip((string) ($decoded['result'] ?? $decoded['result_summary'] ?? ''));

        $wrongRepository = self::extractWrongRepository($resultText);
        $ciDiagnosis = self::extractCiDiagnosis($resultText);
        $resultText = self::stripCiDiagnosisBlock($resultText);

        $isError = ($decoded['is_error'] ?? false) === true;
        $subtype = isset($decoded['subtype']) ? (string) $decoded['subtype'] : null;
        $denials = $decoded['permission_denials'] ?? [];

        return new AgentRunResult(
            sessionId: (string) ($decoded['session_id'] ?? ''),
            resultSummary: $resultText,
            costUsd: (float) ($decoded['total_cost_usd'] ?? $decoded['cost_usd'] ?? 0),
            numTurns: (int) ($decoded['num_turns'] ?? 0),
            durationMs: (int) ($decoded['duration_ms'] ?? 0),
            isError: $isError,
            rawOutput: $output,
            errorSubtype: $isError ? $subtype : null,
            usage: RunUsage::fromResultEvent($decoded),
            permissionDenials: is_array($denials) ? count($denials) : 0,
            synthesized: ($decoded['synthesized'] ?? false) === true,
            wrongRepository: $wrongRepository !== null,
            wrongRepositoryReason: $wrongRepository['reason'] ?? null,
            suggestedRepository: $wrongRepository['suggested_repository'] ?? null,
            clarificationQuestions: self::extractClarificationQuestions($resultText),
            ciDiagnosis: $ciDiagnosis,
            classifiedStop: ClaudeApiError::stopFor($decoded, $resultText),
        );
    }

    /**
     * Extract a preview manifest from a fenced preview_manifest code block in the result text.
     *
     * The agent emits the manifest as a fenced code block tagged `preview_manifest` at the
     * end of its response. Returns the decoded array, or null if absent or malformed.
     *
     * @return array<string, mixed>|null
     */
    public static function extractPreviewManifest(string $resultText): ?array
    {
        if (! preg_match('/```preview_manifest\s*\n(.+?)\n```/s', $resultText, $m)) {
            return null;
        }

        $decoded = json_decode(trim($m[1]), true);

        return is_array($decoded) ? $decoded : null;
    }

    /**
     * The reason a setup run reports it could not finish, from its fenced setup_result block,
     * or null when the block says ready, is missing, or is malformed. Prose alone never fails
     * a setup; only an explicit `"status": "failed"` does.
     */
    public static function extractSetupFailure(string $resultText): ?string
    {
        if (preg_match_all('/```setup_result\s*\n(.+?)\n```/s', $resultText, $matches) < 1) {
            return null;
        }

        $decoded = json_decode(trim((string) end($matches[1])), true);

        if (! is_array($decoded) || ($decoded['status'] ?? null) !== 'failed') {
            return null;
        }

        $reason = is_string($decoded['reason'] ?? null) ? trim($decoded['reason']) : '';

        return $reason !== '' ? mb_substr($reason, 0, 500) : 'The setup agent reported that it could not finish.';
    }

    /** A test command is safe to render into a prompt when it is at most 500 characters on a single line, without backticks or control characters. */
    public static function isSafeTestCommand(string $command): bool
    {
        return mb_strlen($command) <= 500 && preg_match('/[\x{0000}-\x{001F}\x{007F}\x{0085}\x{2028}\x{2029}`]/u', $command) === 0;
    }

    /**
     * Extract the command a ready setup used to run the tests from the last fenced setup_result block,
     * or null when the block is missing, malformed, failed, or names no command.
     */
    public static function extractTestCommand(string $resultText): ?string
    {
        if (preg_match_all('/```setup_result\s*\n(.+?)\n```/s', $resultText, $matches) < 1) {
            return null;
        }

        $decoded = json_decode(trim((string) end($matches[1])), true);

        if (! is_array($decoded) || ($decoded['status'] ?? null) === 'failed' || ! is_string($decoded['test_command'] ?? null)) {
            return null;
        }

        $command = trim($decoded['test_command']);

        return $command !== '' && self::isSafeTestCommand($command) ? $command : null;
    }

    /**
     * Extract a preview repair task's verdict from a fenced preview_repair code block.
     *
     * A missing block, invalid JSON, or a verdict that is not one of recipe,
     * branch, infrastructure or unknown counts as unknown, so a malformed
     * answer never opens a pull request.
     *
     * @return array{verdict: PreviewRepairVerdict, cause: string, introduced_by: string|null}
     */
    public static function extractPreviewRepairVerdict(string $resultText): array
    {
        $decoded = preg_match('/```preview_repair\s*\n(.+?)\n```/s', $resultText, $m) === 1
            ? json_decode(trim($m[1]), true)
            : null;

        $verdict = is_array($decoded) ? PreviewRepairVerdict::tryFrom((string) ($decoded['verdict'] ?? '')) : null;

        if ($verdict === null || $verdict === PreviewRepairVerdict::Pending) {
            return ['verdict' => PreviewRepairVerdict::Unknown, 'cause' => '', 'introduced_by' => null];
        }

        $introducedBy = $decoded['introduced_by'] ?? null;

        return [
            'verdict' => $verdict,
            'cause' => trim((string) ($decoded['cause'] ?? '')),
            'introduced_by' => is_string($introducedBy) && $introducedBy !== '' ? $introducedBy : null,
        ];
    }

    /**
     * Extract the wrong-repository verdict from a fenced wrong_repository code block.
     *
     * The agent emits the block when it concludes the requested change belongs in a
     * different repository than the checkout it was given. The JSON carries a short
     * `reason` and an optional `suggested_repository` slug. Returns null when the block
     * is absent or is not valid JSON.
     *
     * @return array{reason: string, suggested_repository: string|null}|null
     */
    public static function extractWrongRepository(string $resultText): ?array
    {
        if (! preg_match('/```wrong_repository\s*\n(.+?)\n```/s', $resultText, $m)) {
            return null;
        }

        $decoded = json_decode(trim($m[1]), true);

        if (! is_array($decoded)) {
            return null;
        }

        $suggested = $decoded['suggested_repository'] ?? null;

        return [
            'reason' => trim((string) ($decoded['reason'] ?? '')),
            'suggested_repository' => is_string($suggested) && trim($suggested) !== '' ? trim($suggested) : null,
        ];
    }

    /**
     * The `why` and `next` of a fenced `ci_diagnosis` block: why a check Claude left failing fails, and what a person can do.
     * Null when the block is absent, is not valid JSON or holds no `why`.
     *
     * @return array{why: string, next: string}|null
     */
    public static function extractCiDiagnosis(string $resultText): ?array
    {
        if (! preg_match('/```ci_diagnosis\s*\n(.+?)\n```/s', $resultText, $m)) {
            return null;
        }

        $decoded = json_decode(trim($m[1]), true);
        $why = is_array($decoded) ? trim((string) ($decoded['why'] ?? '')) : '';

        return $why === '' ? null : ['why' => $why, 'next' => trim((string) ($decoded['next'] ?? ''))];
    }

    /**
     * The result text without its `ci_diagnosis` block, so it never reaches the pull request body.
     */
    public static function stripCiDiagnosisBlock(string $resultText): string
    {
        return trim((string) preg_replace('/```ci_diagnosis\s*\n.+?\n```/s', '', $resultText));
    }

    /**
     * The result text with a valid `ci_diagnosis` block written out as readable Markdown, for the thread page.
     * A block that does not parse stays as it is.
     */
    public static function formatCiDiagnosisBlock(string $resultText): string
    {
        return (string) preg_replace_callback('/```ci_diagnosis\s*\n.+?\n```/s', function (array $match): string {
            $diagnosis = self::extractCiDiagnosis($match[0]);

            if ($diagnosis === null) {
                return $match[0];
            }

            return "**Why the check fails:** {$diagnosis['why']}" . ($diagnosis['next'] !== '' ? "\n\n**What to do:** {$diagnosis['next']}" : '');
        }, $resultText);
    }

    public const MAX_QUESTIONS = 6;

    /**
     * Questions from the last fenced `clarification` block in the result text.
     * Invalid questions and repeated ids are dropped; at most six are kept.
     *
     * @return list<ClarificationQuestion>
     */
    public static function extractClarificationQuestions(string $resultText): array
    {
        if (! preg_match_all('/```clarification\s*\n(.+?)\n```/s', $resultText, $matches) || $matches[1] === []) {
            return [];
        }

        $decoded = json_decode(trim((string) end($matches[1])), true);
        $raw = is_array($decoded) && is_array($decoded['questions'] ?? null) ? $decoded['questions'] : [];

        $questions = collect($raw)
            ->filter(fn (mixed $item): bool => is_array($item))
            ->map(fn (array $item): ?ClarificationQuestion => ClarificationQuestion::fromArray($item))
            ->filter()
            ->unique(fn (ClarificationQuestion $question): string => $question->id)
            ->take(self::MAX_QUESTIONS)
            ->all();

        return array_values($questions);
    }

    /**
     * The result text without its clarification block, for showing as prose.
     */
    public static function stripClarificationBlock(string $resultText): string
    {
        return trim((string) preg_replace('/```clarification\s*\n.+?\n```/s', '', $resultText));
    }
}
